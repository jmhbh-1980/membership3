<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Repository\AuditLogRepository;
use App\Repository\SettingsRepository;
use App\Service\BalleJaune\BalleJauneClient;
use App\Support\Db;
use App\Support\Logger;
use DateTimeImmutable;

/**
 * Passwordless authentication: the login identifier is the email, matched
 * against Balle Jaune users (source of truth). A single-use magic link,
 * valid 15 minutes, is emailed; tokens are stored hashed (SHA-256).
 */
class AuthService
{
    private const int TOKEN_TTL_MINUTES = 15;
    private const int MAX_REQUESTS_PER_WINDOW = 3;
    private const int MAX_CODE_ATTEMPTS = 5;

    public const string ROLE_ADMIN = 'admin';
    public const string ROLE_MEMBER = 'member';

    public function __construct(
        private readonly Db $db,
        private readonly BalleJauneClient $bj,
        private readonly Logger $logger,
        private readonly AuditLogRepository $auditLog,
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Finds every BJ user whose email or email2 matches exactly
     * (case-insensitive) — a shared family email (parent + kids, each their
     * own BJ profile) can return more than one row.
     *
     * @return array[]
     */
    public function findAllBjUsersByEmail(string $email): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        $data = $this->bj->get('users', ['search' => $email, 'limit' => 50]);
        return array_values(array_filter(
            $data['users'] ?? [],
            fn (array $user) => mb_strtolower($user['email'] ?? '') === $email || mb_strtolower($user['email2'] ?? '') === $email,
        ));
    }

    /**
     * Creates a magic-link token (and a paired short code — an alternative
     * for whoever can't tap the link: an iOS home-screen shortcut opens the
     * link in Safari instead of the shortcut itself, and a corporate mail
     * gateway that prefetches links can't "type" a code into a form) for a
     * BJ user. $bjUserId is 0 when the email matched more than one BJ
     * profile — the choice is deferred to a picker screen at verify time
     * instead (see AuthController::verify()). Returns null when the rate
     * limit is hit.
     *
     * @return null|array{token: string, code: string}
     */
    public function createToken(string $email, int $bjUserId, string $ip): ?array
    {
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM magic_tokens
             WHERE (email = ? OR created_ip = ?) AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
        );
        $stmt->execute([$email, $ip]);
        if ((int) $stmt->fetchColumn() >= self::MAX_REQUESTS_PER_WINDOW) {
            $this->logger->info('auth', 'Rate limit magic link', ['email' => $email, 'ip' => $ip]);
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $stmt = $pdo->prepare(
            'INSERT INTO magic_tokens (email, token_hash, code_hash, bj_user_id, purpose, created_ip, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . self::TOKEN_TTL_MINUTES . ' MINUTE), NOW())'
        );
        $stmt->execute([$email, hash('sha256', $token), hash('sha256', $code), $bjUserId, 'login', $ip]);

        return ['token' => $token, 'code' => $code];
    }

    /**
     * Consumes a magic-link token. Returns the token row when valid
     * (unused, unexpired), null otherwise. Single use: marked used atomically.
     */
    public function consumeToken(string $token): ?array
    {
        $pdo = $this->db->pdo();
        $hash = hash('sha256', $token);

        $stmt = $pdo->prepare(
            'UPDATE magic_tokens SET used_at = NOW()
             WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()'
        );
        $stmt->execute([$hash]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }

        $stmt = $pdo->prepare('SELECT * FROM magic_tokens WHERE token_hash = ?');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Consumes a magic-code (the alternative to consumeToken() sharing the
     * same row — using either invalidates both). A code has only 1-in-a-
     * million odds, so guessing is capped at MAX_CODE_ATTEMPTS per email
     * across every currently pending token for it; once locked, further
     * attempts return null without touching used_at, so a wrong guess can
     * never burn the still-valid link for that same row.
     */
    public function consumeCode(string $email, string $code): ?array
    {
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare(
            'SELECT * FROM magic_tokens WHERE email = ? AND used_at IS NULL AND expires_at > NOW()'
        );
        $stmt->execute([$email]);
        $pending = $stmt->fetchAll();

        foreach ($pending as $row) {
            if ((int) $row['code_attempts'] >= self::MAX_CODE_ATTEMPTS) {
                return null;
            }
        }

        $hash = hash('sha256', $code);
        foreach ($pending as $row) {
            if ($row['code_hash'] !== null && hash_equals($row['code_hash'], $hash)) {
                $stmt = $pdo->prepare('UPDATE magic_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL');
                $stmt->execute([$row['id']]);
                return $stmt->rowCount() === 1 ? $row : null;
            }
        }

        $stmt = $pdo->prepare(
            'UPDATE magic_tokens SET code_attempts = code_attempts + 1
             WHERE email = ? AND used_at IS NULL AND expires_at > NOW()'
        );
        $stmt->execute([$email]);
        return null;
    }

    /**
     * True when BJ carries a real suspension for this user — set only by club
     * staff directly in Balle Jaune's own UI (the API has no write access to
     * this field, so this app can only read and react to it, never clear it).
     * A suspended member is blocked from self-service entirely: no login, no
     * renewal, regardless of what their subscription_date_end otherwise says.
     */
    public function isSuspended(array $bjUser): bool
    {
        $suspendDate = (string) ($bjUser['suspend_date'] ?? '');
        return $suspendDate !== '' && $suspendDate !== '0000-00-00 00:00:00' && $suspendDate !== '0000-00-00';
    }

    /**
     * Resolves the app role of a BJ user from its acl_id (Administrateur →
     * admin, everything else → member).
     */
    public function roleForUser(array $bjUser): string
    {
        static $rolesById = null;
        if ($rolesById === null) {
            $rolesById = [];
            foreach ($this->bj->get('roles')['roles'] ?? [] as $role) {
                $rolesById[(int) $role['acl_id']] = (string) $role['name'];
            }
        }
        $name = $rolesById[(int) ($bjUser['acl_id'] ?? 0)] ?? '';
        return strcasecmp($name, 'Administrateur') === 0 ? self::ROLE_ADMIN : self::ROLE_MEMBER;
    }

    /** Opens the session for a BJ user. */
    public function login(array $bjUser): void
    {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'bj_user_id' => (int) $bjUser['user_id'],
            'email'      => (string) ($bjUser['email'] ?? ''),
            'firstname'  => (string) ($bjUser['firstname'] ?? ''),
            'lastname'   => (string) ($bjUser['lastname'] ?? ''),
            'role'       => $this->roleForUser($bjUser),
            'login_at'   => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            'role_checked_at' => time(),
        ];
        $this->logger->info('auth', 'Login', ['bj_user_id' => $_SESSION['user']['bj_user_id'], 'role' => $_SESSION['user']['role']]);
        // Member logins aren't audited — too high-volume to be a meaningful signal
        // there — but who accessed /admin and when is exactly what this trail is for.
        if ($_SESSION['user']['role'] === self::ROLE_ADMIN) {
            $this->auditLog->log($_SESSION['user']['email'], 'auth.admin_login', 'bj_user', (string) $_SESSION['user']['bj_user_id']);
        }
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * Admin-only "view as member": stashes the admin's own identity so
     * stopImpersonation() can restore it, then opens the session as the
     * target member via the same login() used everywhere else (same
     * session_regenerate_id() protection, for free).
     */
    public function startImpersonation(array $adminUser, array $targetBjUser): void
    {
        $_SESSION['impersonator'] = [
            'bj_user_id' => (int) $adminUser['bj_user_id'],
            'email'      => (string) $adminUser['email'],
            'firstname'  => (string) $adminUser['firstname'],
            'lastname'   => (string) $adminUser['lastname'],
        ];
        $this->login($targetBjUser);
        $this->auditLog->log(
            $_SESSION['impersonator']['email'],
            'auth.impersonate_start',
            'bj_user',
            (string) $_SESSION['user']['bj_user_id'],
            ['as_email' => $_SESSION['user']['email']],
        );
    }

    /**
     * Restores the admin's own session after startImpersonation() — a no-op
     * if not currently impersonating, so it's safe to call from a route any
     * real member could technically reach.
     */
    public function stopImpersonation(): void
    {
        $impersonator = $_SESSION['impersonator'] ?? null;
        if ($impersonator === null) {
            return;
        }

        $impersonatedId = (string) ($_SESSION['user']['bj_user_id'] ?? '');
        $adminBjUser = $this->bj->get('users/' . (int) $impersonator['bj_user_id'])['user'] ?? null;
        unset($_SESSION['impersonator']);

        if ($adminBjUser === null) {
            // The admin's own BJ account vanished mid-impersonation (very
            // unlikely) — a clean logout beats leaving a broken half-state.
            $this->logout();
            return;
        }

        $this->login($adminBjUser);
        $this->auditLog->log($_SESSION['user']['email'], 'auth.impersonate_stop', 'bj_user', $impersonatedId);
    }

    /**
     * Force-logout hook for maintenance deploys (see bin/maintenance.php):
     * a session opened before the `sessions_invalidated_at` setting is
     * treated as stale and cleared, so RequireRole bounces the visitor back
     * to the login page instead of trusting a pre-deploy cookie. Checked on
     * every guarded request (RequireRole), not just at login time, since the
     * whole point is to catch sessions that were already open.
     */
    public function clearIfInvalidated(): void
    {
        $user = $_SESSION['user'] ?? null;
        if ($user === null) {
            return;
        }

        $invalidatedAt = $this->settings->get('sessions_invalidated_at');
        if ($invalidatedAt !== null && ($user['login_at'] ?? '') < $invalidatedAt) {
            $this->logout();
        }
    }

    /** How long an admin session trusts its cached role before asking BJ again. */
    public const int ADMIN_ROLE_RECHECK_SECONDS = 300;

    /**
     * The role is resolved once at login and the session lives 30 days, so
     * without this an admin demoted (or a non-admin suspended) in Balle Jaune
     * would keep backups, exports, refunds and impersonation until the cookie
     * expired. Every ADMIN_ROLE_RECHECK_SECONDS an admin session re-reads its
     * BJ user: no longer Administrateur → downgraded to member (and logged out
     * if BJ suspends them, the same rule login applies); user gone → logged
     * out. A BJ outage keeps the session as it was and retries on the next
     * request, so admins are never locked out by BJ being down.
     */
    public function revalidateAdmin(): void
    {
        $user = $_SESSION['user'] ?? null;
        if ($user === null || ($user['role'] ?? '') !== self::ROLE_ADMIN) {
            return;
        }
        $checkedAt = (int) ($user['role_checked_at'] ?? 0);
        if (time() - $checkedAt < self::ADMIN_ROLE_RECHECK_SECONDS) {
            return;
        }

        try {
            $bjUser = $this->bj->get('users/' . (int) $user['bj_user_id'])['user'] ?? null;
            $role = $bjUser === null ? null : $this->roleForUser($bjUser);
        } catch (\Throwable $e) {
            $this->logger->error('auth', 'Admin role recheck failed, will retry', ['bj_user_id' => $user['bj_user_id'], 'error' => $e->getMessage()]);
            return;
        }

        if ($role === self::ROLE_ADMIN) {
            $_SESSION['user']['role_checked_at'] = time();
            return;
        }

        $this->auditLog->log((string) $user['email'], 'auth.admin_revoked', 'bj_user', (string) $user['bj_user_id']);
        $this->logger->info('auth', 'Admin role no longer granted by BJ', ['bj_user_id' => $user['bj_user_id']]);
        if ($bjUser === null || $this->isSuspended($bjUser)) {
            $this->logout();
            return;
        }
        $_SESSION['user']['role'] = self::ROLE_MEMBER;
    }

    public static function currentUser(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    /** Session key: the page an anonymous visitor was headed for when sent to log in. */
    private const string RETURN_TO = 'after_login';

    /** How long that page is worth returning to: a login finished the next day was for something else. */
    private const int RETURN_TO_TTL_SECONDS = 3600;

    /**
     * Remembers the page an anonymous visitor asked for (RequireRole), so
     * logging in lands them there instead of on their home page — what makes
     * a link in an "[Action requise]" email open the right page even after a
     * deploy has signed everyone out. That sign-out (clearIfInvalidated())
     * destroys the session in this very request, so one is reopened to hold
     * the page.
     */
    public static function rememberTarget(string $pathAndQuery): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            session_start();
        }
        $_SESSION[self::RETURN_TO] = ['path' => $pathAndQuery, 'at' => time()];
    }

    /**
     * Where someone who just logged in goes: the page rememberTarget() kept,
     * when it is recent, a path on this site, and theirs to see — never an
     * admin page for a member — otherwise their home. Read once.
     */
    public static function landingAfterLogin(): string
    {
        $role = $_SESSION['user']['role'] ?? self::ROLE_MEMBER;
        $home = $role === self::ROLE_ADMIN ? '/admin' : '/espace';
        $kept = $_SESSION[self::RETURN_TO] ?? null;
        unset($_SESSION[self::RETURN_TO]);

        $path = is_array($kept) ? ($kept['path'] ?? null) : null;
        if (!is_string($path) || !self::isOwnPath($path) || time() - (int) ($kept['at'] ?? 0) > self::RETURN_TO_TTL_SECONDS) {
            return $home;
        }
        if ($role !== self::ROLE_ADMIN && preg_match('~^/admin(?:[/?#]|$)~', $path) === 1) {
            return $home;
        }
        return $path;
    }

    /**
     * A path on this site and nothing else: "/…", never "//host" or a
     * backslash (both read as another host by browsers), and no control
     * character to split a header with.
     */
    private static function isOwnPath(string $path): bool
    {
        return strlen($path) <= 2000
            && str_starts_with($path, '/')
            && !str_starts_with($path, '//')
            && !str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }
}
