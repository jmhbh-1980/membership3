<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Db;
use App\Support\Logger;

/**
 * Throttles POST /inscription, the one anonymous form that both queries
 * Balle Jaune and emails an arbitrary address. Same shape as the login
 * limiter (AuthService::createToken()): per email and per IP, plus a global
 * ceiling so rotating both still can't turn the club's SMTP account into a
 * mailer. Generous enough that a real applicant retrying a typo never hits it.
 */
class SignupRateLimiter
{
    private const int PER_EMAIL_PER_15_MIN = 3;
    private const int PER_IP_PER_HOUR = 10;
    private const int GLOBAL_PER_HOUR = 60;

    public function __construct(
        private readonly Db $db,
        private readonly Logger $logger,
    ) {
    }

    /** Records the attempt and says whether it may proceed. */
    public function attempt(string $email, string $ip): bool
    {
        $pdo = $this->db->pdo();
        $pdo->exec('DELETE FROM signup_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');

        $count = function (string $where, array $params, string $interval) use ($pdo): int {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM signup_attempts WHERE {$where} created_at > DATE_SUB(NOW(), INTERVAL {$interval})");
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        };

        $limited = $count('email = ? AND', [$email], '15 MINUTE') >= self::PER_EMAIL_PER_15_MIN
            || $count('ip = ? AND', [$ip], '1 HOUR') >= self::PER_IP_PER_HOUR
            || $count('', [], '1 HOUR') >= self::GLOBAL_PER_HOUR;
        if ($limited) {
            $this->logger->info('signup', 'Rate limit inscription', ['email' => $email, 'ip' => $ip]);
            return false;
        }

        $pdo->prepare('INSERT INTO signup_attempts (email, ip, created_at) VALUES (?, ?, NOW())')->execute([$email, $ip]);
        return true;
    }
}
