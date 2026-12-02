<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ApplicationRepository;
use App\Repository\CreditNoteRepository;
use App\Repository\InstallmentPlanRepository;
use App\Repository\InvoiceRepository;
use App\Repository\OrderRepository;
use App\Repository\ResidenceExceptionRepository;
use App\Service\AdminBoards;
use App\Service\BalleJaune\BalleJauneClient;
use App\Service\BalleJaune\BalleJauneException;
use App\Service\BalleJaune\RoleResolver;
use App\Service\BalleJaune\SubscriptionResolver;
use App\Service\CheckoutDescription;
use App\Service\CoupleLinks;
use App\Service\FederationLicenceExport;
use App\Service\InvoiceService;
use App\Service\LicenceKinds;
use App\Service\ManualOrderService;
use App\Service\Mailer;
use App\Service\OrderBreakdownService;
use App\Service\PaymentSettlementService;
use App\Service\PricingService;
use App\Service\RenewalService;
use App\Service\Season;
use App\Service\SumUpService;
use App\Service\UploadService;
use App\Support\Csrf;
use App\Support\Db;
use App\Support\DownloadToken;
use App\Support\Logger;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;
use Slim\Views\PhpRenderer;
use ZipArchive;

/**
 * Admin operational boards: members directory (live BJ search), group-lesson
 * subscribers, licence-flag board (flag=1 = licence not yet registered with
 * the federation), shoes-check board (Visiteur → Membre promotion), and
 * orders history.
 */
final class AdminOpsController
{
    public function __construct(
        private readonly BalleJauneClient $bj,
        private readonly SubscriptionResolver $subscriptions,
        private readonly RoleResolver $roles,
        private readonly PhpRenderer $renderer,
        private readonly Db $db,
        private readonly Logger $logger,
        private readonly RenewalService $renewals,
        private readonly OrderRepository $orders,
        private readonly OrderBreakdownService $breakdown,
        private readonly PricingService $pricing,
        private readonly ApplicationRepository $applications,
        private readonly InvoiceRepository $invoices,
        private readonly InvoiceService $invoiceService,
        private readonly UploadService $uploads,
        private readonly PaymentSettlementService $settlement,
        private readonly Mailer $mailer,
        private readonly SumUpService $sumup,
        private readonly CheckoutDescription $checkoutDescription,
        private readonly InstallmentPlanRepository $installmentPlans,
        private readonly ResidenceExceptionRepository $residenceExceptions,
        private readonly CreditNoteRepository $creditNotes,
        private readonly CoupleLinks $couples,
        private readonly LicenceKinds $licenceKinds,
        private readonly AdminBoards $boards,
        private readonly FederationLicenceExport $federationExport,
        private readonly ManualOrderService $manualOrders,
        private readonly \App\Support\PublicUrl $publicUrl,
    ) {
    }

    /**
     * Adds 'residence' ('garennois' | 'hors-commune', from the postcode) and
     * 'pricingResidence' (the grid they are actually billed at this season,
     * which differs only under an admin-granted exception) to each BJ user row.
     *
     * Sorting, campaign priority and the justificatif requirement all stay on
     * 'residence' — only money follows 'pricingResidence'. One batched query
     * for the whole list, not one per row.
     */
    private function withResidence(array $users): array
    {
        $overrides = $this->residenceExceptions->overridesForSeason(
            Season::fromDate(new DateTimeImmutable())->startYear,
            array_map(fn (array $u) => (int) ($u['user_id'] ?? 0), $users),
        );
        foreach ($users as &$u) {
            $u['residence'] = $this->pricing->residenceForZip((string) ($u['postalcode'] ?? ''));
            $u['pricingResidence'] = PricingService::pricingResidence(
                $u['residence'],
                (string) ($overrides[(int) ($u['user_id'] ?? 0)] ?? ''),
            );
        }
        unset($u);
        return $users;
    }

    /**
     * Adds 'couple' to each BJ user row: null when single, otherwise
     * ['partner' => ?person] — see CoupleLinks::forMembers(). One batched
     * lookup for every partner the list doesn't already contain.
     */
    private function withCouples(array $users): array
    {
        $partners = $this->couples->forMembers($users);
        foreach ($users as &$u) {
            $id = (int) ($u['user_id'] ?? 0);
            $u['couple'] = array_key_exists($id, $partners) ? ['partner' => $partners[$id]] : null;
        }
        unset($u);
        return $users;
    }

    /**
     * By last name, then first name, the way a French reader expects: case and
     * accents ignored ("DAGE" and "Dage" together, "Élodie" among the E's).
     * Falls back to a case-insensitive comparison where PHP has no intl.
     */
    private static function sortByName(array $rows): array
    {
        $key = static fn (array $u): string => mb_strtolower(trim(($u['lastname'] ?? '') . ' ' . ($u['firstname'] ?? '')));
        $collator = class_exists(\Collator::class) ? new \Collator('fr_FR') : null;
        usort($rows, static fn (array $a, array $b): int => (int) ($collator?->compare($key($a), $key($b)) ?? strcmp($key($a), $key($b))));
        return $rows;
    }

    // ── Members directory ────────────────────────────────────────────────

    /**
     * The directory: nothing until the admin searches, then every Balle Jaune
     * account the search matches — or every account at all when the search is
     * left empty — optionally only those covered for one season, by the same
     * rule as the "Saisons validées" column, and only one licence type.
     *
     * The licence type is always the season in progress's, the one the
     * federation file is for (LicenceKinds), whatever season is filtered on.
     * Its count per type is taken before that filter, so each choice in the
     * list says how many rows it would leave.
     */
    public function members(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $searched = array_key_exists('q', $query); // the form was sent, even with nothing typed
        $search = mb_substr(trim((string) ($query['q'] ?? '')), 0, 100);
        $seasons = $this->renewals->seasonsOnRecord();
        $seasonFilter = self::seasonFrom($seasons, (int) ($query['saison'] ?? 0));
        $licenceFilter = isset(LicenceKinds::LABELS[$query['licence'] ?? '']) ? (string) $query['licence'] : null;
        $lessonsOnly = !empty($query['cours']);
        $jeunesOnly = !empty($query['jeunes']);
        // Lessons and age both belong to a season: the one picked, or the one in progress.
        $filterSeason = $seasonFilter ?? Season::fromDate(new DateTimeImmutable());

        $users = [];
        $validSeasons = [];
        $kindCounts = null;
        $lessonsCount = null;
        $jeunesCount = null;
        if ($searched) {
            $users = $this->boards->directory($search);
            $validSeasons = $this->renewals->validSeasonLabelsFor($users);
            if ($seasonFilter !== null) {
                $users = array_values(array_filter(
                    $users,
                    static fn (array $u): bool => in_array($seasonFilter->label(), $validSeasons[(int) $u['user_id']]['seasons'] ?? [], true),
                ));
            }
            $users = $this->withFederationExport($users);
            $kindCounts = array_count_values(array_map(static fn (array $u): string => $u['licenceKind']['kind'], $users));
            $enrolled = $this->orders->lessonEnrolledIds($filterSeason->startYear);
            foreach ($users as &$u) {
                $u['inLessons'] = isset($enrolled[(int) $u['user_id']]);
                $u['isJeune'] = $this->isJeuneFor($u, $filterSeason);
            }
            unset($u);
            $lessonsCount = count(array_filter($users, static fn (array $u): bool => $u['inLessons']));
            $jeunesCount = count(array_filter($users, static fn (array $u): bool => $u['isJeune']));
            $users = array_values(array_filter($users, static fn (array $u): bool =>
                ($licenceFilter === null || $u['licenceKind']['kind'] === $licenceFilter)
                && (!$lessonsOnly || $u['inLessons'])
                && (!$jeunesOnly || $u['isJeune'])));
            $users = self::sortByName($this->withCouples($this->withResidence($users)));
        }
        $namesById = array_flip($this->subscriptions->map());

        // "Voir comme" (admin impersonation) is offered for non-admin rows
        // only — same acl_id comparison this resolver already does for
        // 'Visiteur' elsewhere in this controller.
        if ($users !== []) {
            $adminAclId = $this->roles->idForName('Administrateur');
            foreach ($users as &$u) {
                $u['isAdmin'] = (int) ($u['acl_id'] ?? 0) === $adminAclId;
            }
            unset($u);
        }

        return $this->renderer->render($response, 'pages/admin_members.php', [
            'title'        => 'Adhérents',
            'csrf'         => Csrf::token(),
            'searched'     => $searched,
            'search'       => $search,
            'seasons'      => $seasons,
            'seasonFilter' => $seasonFilter,
            'licenceFilter' => $licenceFilter,
            'kindCounts'   => $kindCounts,
            'lessonsOnly'  => $lessonsOnly,
            'jeunesOnly'   => $jeunesOnly,
            'filterSeason' => $filterSeason,
            'lessonsCount' => $lessonsCount,
            'jeunesCount'  => $jeunesCount,
            'users'        => $users,
            'namesById'    => $namesById,
            'validSeasons' => $validSeasons,
            'exportEmpty'  => isset($query['export-vide']),
            'season'       => Season::fromDate(new DateTimeImmutable()),
        ]);
    }

    /**
     * Young enough for the Jeune formula that season — under 19 on 1 September
     * (PricingService::isJeune()), from the BJ birthday. A member with no
     * birthday on file (BJ answers the zero date) is not counted as one.
     */
    private function isJeuneFor(array $user, Season $season): bool
    {
        $birthday = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($user['birthday'] ?? ''));
        return $birthday !== false && (int) $birthday->format('Y') >= 1900 && $this->pricing->isJeune($birthday, $season);
    }

    /** @param Season[] $seasons the choices offered; null when $startYear isn't one of them ("Toutes les saisons") */
    private static function seasonFrom(array $seasons, int $startYear): ?Season
    {
        foreach ($seasons as $s) {
            if ($s->startYear === $startYear) {
                return $s;
            }
        }
        return null;
    }

    // ── Group lessons ────────────────────────────────────────────────────

    public function lessons(Request $request, Response $response): Response
    {
        $stmt = $this->db->pdo()->query(
            'SELECT * FROM lesson_enrollments ORDER BY season_start_year DESC, lastname, firstname'
        );
        $rows = $stmt->fetchAll();

        // lesson_enrollments has no postalcode of its own — one batched BJ
        // call for every distinct member avoids an N+1 lookup per row.
        $residenceById = [];
        $partners = [];
        $bjUserIds = array_unique(array_column($rows, 'bj_user_id'));
        if ($bjUserIds !== []) {
            $data = $this->bj->get('users', ['user_id' => array_map('intval', $bjUserIds), 'limit' => 500]);
            foreach ($data['users'] ?? [] as $u) {
                $residenceById[(int) $u['user_id']] = $this->pricing->residenceForZip((string) ($u['postalcode'] ?? ''));
            }
            $partners = $this->couples->forMembers($data['users'] ?? []);
        }

        $bySeason = [];
        foreach ($rows as $row) {
            $row['residence'] = $residenceById[(int) $row['bj_user_id']] ?? '';
            $row['couple'] = array_key_exists((int) $row['bj_user_id'], $partners) ? ['partner' => $partners[(int) $row['bj_user_id']]] : null;
            $bySeason[(int) $row['season_start_year']][] = $row;
        }

        return $this->renderer->render($response, 'pages/admin_lessons.php', [
            'title'    => 'Cours collectifs',
            'bySeason' => $bySeason,
        ]);
    }

    // ── Licence flags ────────────────────────────────────────────────────

    /** Filter keys the licences board accepts in its query string, with their allowed values. */
    private const array LICENCE_FILTERS = [
        'licence'  => ['pass', 'federale', 'jeune', 'ete', 'retiree', 'inconnue'],
        'demarche' => ['creation', 'renouvellement'],
    ];

    public function licences(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        return $this->renderer->render($response, 'pages/admin_licences.php', [
            'title'      => 'Licences à enregistrer',
            'csrf'       => Csrf::token(),
            'users'      => self::sortByName($this->withCouples($this->withResidence($this->licenceBoardUsers()))),
            'filters'    => self::licenceFilters($query),
            'registered' => isset($query['enregistrees']) ? (int) $query['enregistrees'] : null,
            'failed'     => (int) ($query['echecs'] ?? 0),
            'exportEmpty' => isset($query['export-vide']),
            'season'     => Season::fromDate(new DateTimeImmutable()),
        ]);
    }

    /**
     * The checked members as the files the FFSquash extranet imports: one CSV
     * per licence kind, split every 100 lines, zipped when there is more than
     * one. Only members still on the board are exported, whatever ids the form
     * posts, and the flags are left alone — the admin clears them once the
     * extranet has taken the file.
     */
    public function exportLicences(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        if (!Csrf::validate($body['csrf'] ?? null)) {
            return $response->withStatus(302)->withHeader('Location', '/admin/licences');
        }

        $selected = array_flip(array_filter(array_map('intval', (array) ($body['ids'] ?? []))));
        $users = array_values(array_filter(
            self::sortByName($this->licenceBoardUsers()),
            static fn (array $u): bool => isset($selected[(int) $u['user_id']]) && $u['federationExportable'],
        ));
        $download = $this->federationDownload($request, $response, $users, $body);
        if ($download === null) {
            parse_str((string) ($body['filters'] ?? ''), $filterQuery);
            $query = array_filter(array_map(static fn (array $v): string => implode(',', $v), self::licenceFilters($filterQuery)));
            return $response->withStatus(302)->withHeader('Location', '/admin/licences?' . http_build_query($query + ['export-vide' => 1]));
        }
        return $download;
    }

    /**
     * The same federation files for any member, found from the Adhérents
     * search or opened from a member's own page — the licences board only
     * lists members still flagged, which leaves out anyone whose flag was
     * cleared before the extranet took the file, or never set at all.
     *
     * The posted ids are only a selection: each member is read back from
     * Balle Jaune and held to the same rules as on the board (a member this
     * season, an exportable licence kind, nothing the extranet requires
     * missing), so a tampered form cannot export more than the board could.
     * Nothing is cleared or written — this never touches a member's flag.
     */
    public function exportMembers(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        if (!Csrf::validate($body['csrf'] ?? null)) {
            return $response->withStatus(302)->withHeader('Location', '/admin/membres');
        }

        // A whole season can be ticked at once: read back 200 at a time, Balle Jaune's page size.
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($body['ids'] ?? [])))));
        $fetched = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $fetched = [...$fetched, ...($this->bj->get('users', ['user_id' => $chunk, 'limit' => 200])['users'] ?? [])];
        }
        $candidates = self::sortByName($this->withFederationExport($fetched));
        $users = array_values(array_filter($candidates, static fn (array $u): bool => $u['federationExportable']));

        $download = $this->federationDownload($request, $response, $users, $body);
        if ($download !== null) {
            return $download;
        }

        // Nothing to send: back where it was asked, rebuilt from plain values, never a posted URL.
        // The member page names the one reason; the search page shows each row's own.
        $memberId = (int) ($body['member'] ?? 0);
        if ($memberId > 0) {
            $member = array_values(array_filter($candidates, static fn (array $u): bool => (int) $u['user_id'] === $memberId))[0] ?? null;
            $reason = $member['federationBlocker'] ?? 'saison'; // BJ didn't return them: not a member we can vouch for
            return $response->withStatus(302)->withHeader('Location', '/admin/membres/' . $memberId . '?export-vide=' . $reason);
        }
        // 'q' stays even when empty: an empty search is the full list, and its presence is what shows results.
        return $response->withStatus(302)->withHeader('Location', '/admin/membres?' . http_build_query([
            'q'           => mb_substr(trim((string) ($body['q'] ?? '')), 0, 100),
            'saison'      => (int) ($body['saison'] ?? 0) ?: null,
            'licence'     => isset(LicenceKinds::LABELS[$body['licence'] ?? '']) ? (string) $body['licence'] : null,
            'cours'       => !empty($body['cours']) ? 1 : null,
            'jeunes'      => !empty($body['jeunes']) ? 1 : null,
            'export-vide' => 1,
        ]));
    }

    /**
     * The federation files for these members as one download: the CSV itself,
     * or a zip when there is more than one file. Null when there is nothing to
     * send, for the caller to report where its own page is.
     *
     * @param array[] $users already restricted to federationExportable rows
     */
    private function federationDownload(Request $request, Response $response, array $users, array $body): ?Response
    {
        $files = $this->federationExport->files($users, Season::fromDate(new DateTimeImmutable()));
        if ($files === []) {
            return null;
        }

        // One entry per member, like licence.unflag: the file carries their personal data off the app.
        $admin = $request->getAttribute('user');
        foreach ($users as $u) {
            $this->audit((string) $admin['email'], 'licence.export', (int) $u['user_id'], ['licence' => $u['licenceKind']['kind']]);
        }

        // The file never leaves the page it was asked from, so this tells the page it can unlock (assets/action-guard.js).
        $response = DownloadToken::confirm($response, $body);

        if (count($files) === 1) {
            $response->getBody()->write((string) reset($files));
            return $response
                ->withHeader('Content-Type', 'text/csv; charset=windows-1252') // FederationLicenceExport::csv()
                ->withHeader('Content-Disposition', 'attachment; filename="' . array_key_first($files) . '"');
        }

        $path = tempnam(sys_get_temp_dir(), 'ffsquash-');
        $zip = new ZipArchive();
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Archive des licences impossible à créer');
        }
        foreach ($files as $name => $csv) {
            $zip->addFromString($name, $csv);
        }
        $zip->close();
        $response->getBody()->write((string) file_get_contents($path));
        unlink($path);
        return $response
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="ffsquash-licences-' . date('Y-m-d') . '.zip"');
    }

    /**
     * Flagged members of the season, each with the licence kind and démarche
     * the board shows, and whether the federation file can carry them.
     */
    private function licenceBoardUsers(): array
    {
        $users = $this->withFederationExport($this->boards->licencesToRegister());
        foreach ($users as &$u) {
            $u['demarche'] = ($u['license_number'] ?? '') !== '' ? 'renouvellement' : 'creation';
        }
        unset($u);
        return $users;
    }

    /**
     * Adds what the federation file needs to know about each BJ user row:
     * 'licenceKind' ({kind, detail}), 'federationMissing' (what the extranet
     * requires and Balle Jaune lacks), 'federationBlocker' (why they stay out
     * of the file — see FederationLicenceExport::blocker()) and
     * 'federationExportable'. Shared by the licences board and every other
     * page that offers the export, so they can never disagree about who goes
     * in the file.
     *
     * Season coverage is the board's own rule (AdminBoards::currentSeasonOnly()),
     * so board rows always pass it; elsewhere it keeps out anyone the file
     * isn't for. The licence type is this season's too: LicenceKinds never
     * reads it off a past season's record.
     */
    private function withFederationExport(array $users): array
    {
        $kinds = $this->licenceKinds->forMembers($users, array_flip($this->subscriptions->map()));
        $season = Season::fromDate(new DateTimeImmutable());
        foreach ($users as &$u) {
            $u['licenceKind'] = $kinds[(int) $u['user_id']] ?? ['kind' => 'inconnue', 'detail' => ''];
            $u['federationMissing'] = $this->federationExport->missingFields($u);
            $u['federationBlocker'] = $this->federationExport->blocker(
                $u,
                $this->renewals->subscriptionCovers((string) ($u['subscription_date_end'] ?? ''), $season),
            );
            $u['federationExportable'] = $u['federationBlocker'] === null;
        }
        unset($u);
        return $users;
    }

    /** Clears BJ's flag=1 ("licence not registered yet") — the licence itself is created/tracked in BJ directly, this board is only a to-do list for that. */
    public function clearLicenceFlag(Request $request, Response $response, array $args): Response
    {
        $body = (array) $request->getParsedBody();
        if (!Csrf::validate($body['csrf'] ?? null)) {
            return $response->withStatus(302)->withHeader('Location', '/admin/licences');
        }

        $admin = $request->getAttribute('user');
        $ok = $this->unflagLicence((int) $args['id'], (string) $admin['email']);

        return $response->withStatus(302)->withHeader('Location', $this->licencesUrl($body, $ok ? 1 : 0, $ok ? 0 : 1));
    }

    /**
     * The board's group action: clears the flag on every selected member, one
     * BJ write each (BJ has no batch update). One failure doesn't stop the
     * rest — each write is independent and audited on its own — and the
     * count of failures is reported back so nothing fails silently.
     */
    public function bulkClearLicenceFlags(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        if (!Csrf::validate($body['csrf'] ?? null)) {
            return $response->withStatus(302)->withHeader('Location', '/admin/licences');
        }

        set_time_limit(300); // a few hundred sequential BJ writes
        $admin = $request->getAttribute('user');
        $registered = 0;
        $failed = 0;
        foreach (array_unique(array_filter(array_map('intval', (array) ($body['ids'] ?? [])))) as $bjUserId) {
            $this->unflagLicence($bjUserId, (string) $admin['email']) ? $registered++ : $failed++;
        }

        return $response->withStatus(302)->withHeader('Location', $this->licencesUrl($body, $registered, $failed));
    }

    private function unflagLicence(int $bjUserId, string $adminEmail): bool
    {
        try {
            $this->bj->patch('users/' . $bjUserId, ['flag' => false]);
        } catch (BalleJauneException $e) {
            $this->logger->error('admin', 'Licence flag not cleared', ['bj_user_id' => $bjUserId, 'error' => $e->getMessage()]);
            return false;
        }
        $this->audit($adminEmail, 'licence.unflag', $bjUserId);
        return true;
    }

    /**
     * Back to the board with the admin's filters intact (the page posts its
     * current query in a hidden field) and the outcome of the action.
     */
    private function licencesUrl(array $body, int $registered, int $failed): string
    {
        parse_str((string) ($body['filters'] ?? ''), $filterQuery);
        $query = array_filter(array_map(
            static fn (array $values): string => implode(',', $values),
            self::licenceFilters($filterQuery),
        ));
        $query['enregistrees'] = $registered;
        if ($failed > 0) {
            $query['echecs'] = $failed;
        }
        return '/admin/licences?' . http_build_query($query);
    }

    /**
     * ?licence=pass,federale&demarche=creation, validated against the allow-list.
     *
     * @return array{licence: string[], demarche: string[]}
     */
    private static function licenceFilters(array $query): array
    {
        $filters = [];
        foreach (self::LICENCE_FILTERS as $key => $allowed) {
            $filters[$key] = array_values(array_intersect($allowed, explode(',', (string) ($query[$key] ?? ''))));
        }
        return $filters;
    }

    // ── Shoes check ──────────────────────────────────────────────────────

    public function shoes(Request $request, Response $response): Response
    {
        return $this->renderer->render($response, 'pages/admin_shoes.php', [
            'title'  => 'Contrôle des semelles',
            'csrf'   => Csrf::token(),
            'users'  => self::sortByName($this->withCouples($this->withResidence($this->boards->awaitingShoesCheck()))),
            'season' => Season::fromDate(new DateTimeImmutable()),
        ]);
    }

    public function approveShoes(Request $request, Response $response, array $args): Response
    {
        $body = (array) $request->getParsedBody();
        if (!Csrf::validate($body['csrf'] ?? null)) {
            return $response->withStatus(302)->withHeader('Location', '/admin/semelles');
        }

        $bjUserId = (int) $args['id'];
        $user = $this->bj->get('users/' . $bjUserId)['user'];
        // Promote only when payment is confirmed — the board already filters
        // on paid members, this guards direct POSTs.
        if ((int) ($user['subscription_paid'] ?? 0) !== 1) {
            return $response->withStatus(302)->withHeader('Location', '/admin/semelles');
        }

        $admin = $request->getAttribute('user');
        $this->bj->patch('users/' . $bjUserId, ['acl_id' => $this->roles->idForName('Membre')]);
        $this->audit($admin['email'], 'shoes.approve', $bjUserId);
        $this->logger->info('admin', 'Member activated after shoes check', ['bj_user_id' => $bjUserId]);

        return $response->withStatus(302)->withHeader('Location', '/admin/semelles');
    }

    // ── Orders history ───────────────────────────────────────────────────

    private const array ARCHIVED_STATUSES = ['canceled', 'refunded', 'processed'];
    private const array ACTIVE_STATUSES = [
        'pending', 'paid', 'fulfilling', 'fulfilled', 'failed',
        'awaiting_promo_approval', 'awaiting_bank_transfer', 'awaiting_student_approval',
    ];
    private const array FILTERABLE_KINDS = ['join', 'renewal', 'credits', 'lessons'];
    /**
     * ?items[] values → the substring each proves is present in cart_lines
     * (wrapped in LIKE '%...%' by the caller). App\Service\CartLine's own
     * type union covers the plain-type entries (cotisation/lessons/tickets/
     * discount — bare 'licence' deliberately isn't offered on its own: the
     * 4 licence-kind entries below already cover every possible licence
     * line between them, so a coarse "any licence" option would just be
     * redundant with checking all four). The licence-kind label prefixes
     * are the same ones PricingService::quote() actually writes into each
     * line — confirmed against both pricing_data/pricing.*.php and real
     * order rows — anchored right after the JSON label key so a cotisation
     * line that happens to mention e.g. "Jeune" in its own label (a real
     * catalogue entry name) can never cross-match.
     */
    private const array ITEM_FILTER_PATTERNS = [
        'cotisation'       => '"type":"cotisation"',
        'lessons'          => '"type":"lessons"',
        'tickets'          => '"type":"tickets"',
        'discount'         => '"type":"discount"',
        'credit'           => '"type":"credit"',
        'licence-pass'     => '"type":"licence","label":"Licence Pass',
        'licence-federale' => '"type":"licence","label":"Licence fédérale',
        'licence-jeune'    => '"type":"licence","label":"Licence jeune',
        'licence-ete'      => '"type":"licence","label":"Licence été',
    ];
    /** Column names accepted in ?sort=, mapped to the SQL each is safe to interpolate as (never the raw param). */
    private const array SORTABLE_COLUMNS = [
        'id' => 'o.id', 'kind' => 'o.kind', 'amount' => 'o.amount',
        'status' => 'o.status', 'fulfilled_at' => 'o.fulfilled_at',
    ];

    public function ordersHistory(Request $request, Response $response): Response
    {
        $filter = $this->ordersFilterClause($request, self::ACTIVE_STATUSES);
        $order = $this->ordersOrderClause($request, 'created_at', 'desc');
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.*, a.residence AS app_residence, ap.firstname AS app_firstname, ap.lastname AS app_lastname, ap.bj_user_id AS app_bj_user_id
             FROM orders o
             LEFT JOIN applications a ON a.id = o.application_id
             LEFT JOIN application_people ap ON ap.application_id = o.application_id AND ap.position = 1
             WHERE o.status NOT IN ('canceled', 'refunded', 'processed') {$filter['sql']} {$order['sql']} LIMIT 200"
        );
        $stmt->execute($filter['params']);
        $archivedCount = (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM orders WHERE status IN ('canceled', 'refunded', 'processed')"
        )->fetchColumn();

        return $this->renderer->render($response, 'pages/admin_orders.php', [
            'title'         => 'Commandes',
            'orders'        => $this->withOrderResidenceAndName($stmt->fetchAll()),
            'matchCount'    => $this->countOrders("o.status NOT IN ('canceled', 'refunded', 'processed')", $filter),
            'archived'      => false,
            'archivedCount' => $archivedCount,
            'filters'       => $filter['filters'],
            'sort'          => $order['sort'],
            'dir'           => $order['dir'],
            'csrf'          => Csrf::token(),
        ]);
    }

    public function archivedOrders(Request $request, Response $response): Response
    {
        $filter = $this->ordersFilterClause($request, self::ARCHIVED_STATUSES);
        $order = $this->ordersOrderClause($request, 'updated_at', 'desc');
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.*, a.residence AS app_residence, ap.firstname AS app_firstname, ap.lastname AS app_lastname, ap.bj_user_id AS app_bj_user_id
             FROM orders o
             LEFT JOIN applications a ON a.id = o.application_id
             LEFT JOIN application_people ap ON ap.application_id = o.application_id AND ap.position = 1
             WHERE o.status IN ('canceled', 'refunded', 'processed') {$filter['sql']} {$order['sql']} LIMIT 200"
        );
        $stmt->execute($filter['params']);

        return $this->renderer->render($response, 'pages/admin_orders.php', [
            'title'      => 'Commandes archivées',
            'orders'     => $this->withOrderResidenceAndName($stmt->fetchAll()),
            'matchCount' => $this->countOrders("o.status IN ('canceled', 'refunded', 'processed')", $filter),
            'archived'   => true,
            'filters'  => $filter['filters'],
            'sort'     => $order['sort'],
            'dir'      => $order['dir'],
            'csrf'     => Csrf::token(),
        ]);
    }

    /**
     * How many orders match, past the list's LIMIT 200 — so the page can say
     * "340 commandes" rather than let the 200 rows shown pass for all of them.
     * The filter clause only touches orders columns, so no joins are needed.
     *
     * @param array{sql: string, params: array} $filter from ordersFilterClause()
     */
    private function countOrders(string $baseWhere, array $filter): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM orders o WHERE {$baseWhere} {$filter['sql']}");
        $stmt->execute($filter['params']);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Shared kind/status/date-range filter for both orders views — the base
     * archived-vs-active WHERE differs per caller, but this parsing doesn't,
     * so it's split out rather than duplicated. Everything is validated
     * against a fixed allow-list or a strict date format; anything that
     * doesn't validate is simply omitted, never interpolated.
     *
     * @param string[] $allowedStatuses the status values selectable on this view
     * @return array{sql: string, params: array, filters: array{kind: ?string, status: ?string, dateFrom: ?string, dateTo: ?string, items: string[]}}
     */
    private function ordersFilterClause(Request $request, array $allowedStatuses): array
    {
        $query = $request->getQueryParams();
        $sql = '';
        $params = [];

        $kind = (string) ($query['kind'] ?? '');
        $kind = in_array($kind, self::FILTERABLE_KINDS, true) ? $kind : null;
        if ($kind !== null) {
            $sql .= ' AND o.kind = ?';
            $params[] = $kind;
        }

        // Checked non-exclusively (OR, not AND): cart_lines can hold several
        // matching lines on one order (e.g. a renewal's cotisation +
        // licence-pass together, or a couple's licence-pass + licence-
        // federale side by side), so checking more boxes broadens the match
        // rather than narrowing it — an order matches as soon as one
        // checked pattern is present anywhere in its cart. No JSON column/
        // functions needed: cart_lines is always machine-written with a
        // predictable key order (see CartLine, PaymentController/
        // RenewalController/LessonSignupController/CreditsController), so a
        // plain LIKE on each ITEM_FILTER_PATTERNS substring is reliable and
        // MySQL-5.7-safe.
        $itemKeys = array_values(array_intersect((array) ($query['items'] ?? []), array_keys(self::ITEM_FILTER_PATTERNS)));
        if ($itemKeys !== []) {
            $sql .= ' AND (' . implode(' OR ', array_fill(0, count($itemKeys), 'o.cart_lines LIKE ?')) . ')';
            foreach ($itemKeys as $itemKey) {
                $params[] = '%' . self::ITEM_FILTER_PATTERNS[$itemKey] . '%';
            }
        }

        $status = (string) ($query['status'] ?? '');
        $status = in_array($status, $allowedStatuses, true) ? $status : null;
        if ($status !== null) {
            $sql .= ' AND o.status = ?';
            $params[] = $status;
        }

        $dateFrom = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($query['date_from'] ?? '')) ?: null;
        if ($dateFrom !== null) {
            $sql .= ' AND o.fulfilled_at >= ?';
            $params[] = $dateFrom->format('Y-m-d 00:00:00');
        }
        $dateTo = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($query['date_to'] ?? '')) ?: null;
        if ($dateTo !== null) {
            $sql .= ' AND o.fulfilled_at <= ?';
            $params[] = $dateTo->format('Y-m-d 23:59:59');
        }

        return [
            'sql'     => $sql,
            'params'  => $params,
            'filters' => [
                'kind'     => $kind,
                'status'   => $status,
                'dateFrom' => $dateFrom?->format('Y-m-d'),
                'dateTo'   => $dateTo?->format('Y-m-d'),
                'items'    => $itemKeys,
            ],
        ];
    }

    /**
     * $defaultColumn/$defaultDir reproduce today's exact default order
     * (created_at desc / updated_at desc) when nothing is clicked — neither
     * is itself a sortable header, so "no ?sort=" always falls back here.
     * With an explicit but unrecognized/missing ?dir=, a newly-clicked
     * column starts ascending; the template is what actually drives the
     * asc→desc→asc toggle by always emitting the opposite dir in each
     * header's own link once it's the active column.
     *
     * @return array{sql: string, sort: string, dir: string}
     */
    private function ordersOrderClause(Request $request, string $defaultColumn, string $defaultDir): array
    {
        $query = $request->getQueryParams();
        $sortParam = (string) ($query['sort'] ?? '');
        $hasExplicitSort = array_key_exists($sortParam, self::SORTABLE_COLUMNS);
        $sort = $hasExplicitSort ? $sortParam : $defaultColumn;

        $dirParam = strtolower((string) ($query['dir'] ?? ''));
        $dir = in_array($dirParam, ['asc', 'desc'], true) ? $dirParam : ($hasExplicitSort ? 'asc' : $defaultDir);

        $column = self::SORTABLE_COLUMNS[$sort] ?? ('o.' . $defaultColumn);

        return ['sql' => "ORDER BY {$column} " . strtoupper($dir), 'sort' => $sort, 'dir' => $dir];
    }

    public function orderDetail(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }
        $pricingResidence = $this->pricingResidenceForOrder($order);
        $order['residence'] = $this->residenceForOrder($order);
        $order['pricingResidence'] = $pricingResidence;
        $order['name'] = $this->nameForOrder($order);
        $order['memberId'] = $this->memberIdForOrder($order);
        $order['couple'] = $this->couples->forOrder($order);

        return $this->renderer->render($response, 'pages/admin_order_detail.php', [
            'title'          => 'Commande #' . $order['id'],
            'order'          => $order,
            'breakdown'      => $this->breakdown->forOrder($order),
            'invoice'        => $this->invoices->findByOrderId((int) $order['id']),
            'invoiceEligible' => $this->invoiceService->isEligible($order) && in_array($order['status'], self::INVOICEABLE_STATUSES, true),
            'creditNote'     => $this->creditNotes->findByOrderId((int) $order['id']),
            'attestation'    => $this->renewalAttestationFor($order),
            'manualDeletable' => $order['payment_method'] === 'manual' && $this->manualOrders->deletable($order),
            'justRecorded'   => isset($request->getQueryParams()['enregistree']),
            'csrf'           => Csrf::token(),
        ]);
    }

    /** The minor's health-questionnaire attestation for this renewal's season, if any (renewal orders only). */
    private function renewalAttestationFor(array $order): ?array
    {
        if ($order['kind'] !== 'renewal') {
            return null;
        }
        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        $seasonStartYear = (int) ($meta['seasonStartYear'] ?? 0);
        if ($seasonStartYear === 0 || (int) $order['bj_user_id'] <= 0) {
            return null;
        }
        return $this->renewals->attestationFor($seasonStartYear, (int) $order['bj_user_id']);
    }

    /** Streams the invoice PDF (staff view/re-download). */
    public function invoiceDocument(Request $request, Response $response, array $args): Response
    {
        $invoice = $this->invoices->findByOrderId((int) $args['id']);
        if ($invoice === null) {
            return $response->withStatus(404);
        }
        $attachment = $this->invoiceService->attachmentFor($invoice);
        $response->getBody()->write($attachment['content']);
        return $response
            ->withHeader('Content-Type', $attachment['mime'])
            ->withHeader('Content-Disposition', 'inline; filename="' . $attachment['filename'] . '"');
    }

    /** Streams a renewal's health-questionnaire document (generated attestation PDF, or an uploaded certificate). */
    public function attestationDocument(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        $attestation = $order !== null ? $this->renewalAttestationFor($order) : null;
        if ($attestation === null || $attestation['document_stored_name'] === '') {
            return $response->withStatus(404);
        }

        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        $storedName = basename($attestation['document_stored_name']); // basename() blocks any traversal
        $path = $this->uploads->dirForRenewal((int) $meta['seasonStartYear'], (int) $order['bj_user_id']) . '/' . $storedName;
        if (!is_file($path)) {
            return $response->withStatus(404);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'inline; filename="' . $storedName . '"')
            ->withBody(new Stream(fopen($path, 'rb')));
    }

    /**
     * Manual recovery for an eligible order paid without an invoice: automatic
     * generation failed during fulfillment (see FulfillmentService's
     * failure-isolation), or a lesson/credits order paid before those kinds
     * were invoiced. Restricted to post-cutoff orders that went through
     * fulfillment (archived ones included) and have none yet — never a
     * retroactive backfill for older orders.
     */
    public function generateInvoice(Request $request, Response $response, array $args): Response
    {
        $body = (array) $request->getParsedBody();
        $order = $this->orders->findById((int) $args['id']);
        if (!Csrf::validate($body['csrf'] ?? null) || $order === null) {
            return $response->withStatus(302)->withHeader('Location', '/admin/commandes');
        }
        if (in_array($order['status'], self::INVOICEABLE_STATUSES, true) && $this->invoiceService->isEligible($order)) {
            $context = $this->invoiceContextFor($order);
            if ($context !== null) {
                $this->invoiceService->generateForOrder($order, $context);
            }
        }
        return $response->withStatus(302)->withHeader('Location', '/admin/commandes/' . $order['id']);
    }

    /** An order that went through fulfillment, whether or not an admin has archived it since ("traitée"). */
    private const array INVOICEABLE_STATUSES = ['fulfilled', 'processed'];

    /** Rebuilds the same context FulfillmentService uses at fulfillment time, for the manual-recovery button above. */
    private function invoiceContextFor(array $order): ?array
    {
        if (in_array($order['kind'], ['lessons', 'credits'], true)) {
            return InvoiceService::addOnContext($order, (int) $order['bj_user_id'] > 0 ? $this->bj->get('users/' . $order['bj_user_id'])['user'] : []);
        }

        if ($order['kind'] === 'join') {
            $app = $this->applications->findById((int) $order['application_id']);
            if ($app === null) {
                return null;
            }
            $people = $this->applications->people((int) $app['id']);
            $season = new Season((int) $app['season_start_year']);
            $isCouple = (bool) $app['is_couple'];
            $contextPeople = $isCouple
                ? [
                    ['competitor' => (bool) $people[1]['competitor'], 'licenceRemoved' => (bool) $people[1]['licence_removed']],
                    ['competitor' => (bool) ($people[2]['competitor'] ?? false), 'licenceRemoved' => (bool) ($people[2]['licence_removed'] ?? false)],
                ]
                : [['competitor' => (bool) $people[1]['competitor'], 'licenceRemoved' => (bool) $people[1]['licence_removed']]];
            // Billing name/address come from Balle Jaune, not the application form.
            $billingUser = (int) ($people[1]['bj_user_id'] ?? 0) > 0
                ? $this->bj->get('users/' . $people[1]['bj_user_id'])['user']
                : [];
            return [
                'subscription'    => $this->pricing->joinFormula($app['subscription_type'], $season),
                'subscriptionKey' => $app['subscription_type'],
                'season'          => $season,
                'residence'       => $this->residenceForOrder($order) ?: (string) $app['residence'],
                'pricingResidence' => $this->pricingResidenceForOrder($order) ?: (string) $app['residence'],
                'summerPack'      => (bool) $app['summer_pack'],
                'people'          => $contextPeople,
                'billingName'     => trim(($billingUser['firstname'] ?? '') . ' ' . ($billingUser['lastname'] ?? '')),
                'billingAddress'  => [
                    'address'    => $billingUser['address'] ?? '',
                    'postalcode' => $billingUser['postalcode'] ?? '',
                    'city'       => $billingUser['city'] ?? '',
                ],
            ];
        }

        if ($order['kind'] === 'renewal') {
            $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
            $season = new Season((int) $meta['seasonStartYear']);
            $isCouple = (bool) ($meta['isCouple'] ?? false);
            $billingUser = (int) $order['bj_user_id'] > 0 ? $this->bj->get('users/' . $order['bj_user_id'])['user'] : [];
            $contextPeople = $isCouple
                ? [
                    ['competitor' => (bool) ($meta['competitor'] ?? false), 'licenceRemoved' => (bool) ($meta['licenceRemoved'] ?? false)],
                    ['competitor' => (bool) ($meta['partnerCompetitor'] ?? false), 'licenceRemoved' => (bool) ($meta['partnerLicenceRemoved'] ?? false)],
                ]
                : [['competitor' => (bool) ($meta['competitor'] ?? false), 'licenceRemoved' => (bool) ($meta['licenceRemoved'] ?? false)]];
            return [
                'subscription'    => $this->pricing->subscription($meta['subscriptionType'], $season),
                'subscriptionKey' => $meta['subscriptionType'],
                'season'          => $season,
                'residence'       => $this->residenceForOrder($order) ?: (string) ($meta['residence'] ?? ''),
                'pricingResidence' => $this->pricingResidenceForOrder($order) ?: (string) ($meta['residence'] ?? ''),
                'summerPack'      => !empty($meta['lateSettlement']),
                'people'          => $contextPeople,
                'billingName'     => trim(($billingUser['firstname'] ?? '') . ' ' . ($billingUser['lastname'] ?? '')),
                'billingAddress'  => [
                    'address'    => $billingUser['address'] ?? '',
                    'postalcode' => $billingUser['postalcode'] ?? '',
                    'city'       => $billingUser['city'] ?? '',
                ],
            ];
        }

        return null;
    }

    /**
     * Join orders carry residence and applicant name via their application
     * (LEFT JOINed as app_residence/app_firstname/app_lastname); renewal/credits
     * orders have no local source for either, so their bj_user_id's are
     * resolved in one batched BJ call rather than one lookup per row.
     */
    private function withOrderResidenceAndName(array $orders): array
    {
        $bjUserIds = [];
        foreach ($orders as $o) {
            if ($o['application_id'] === null && (int) $o['bj_user_id'] > 0) {
                $bjUserIds[(int) $o['bj_user_id']] = true;
            }
        }
        $residenceByBjUser = [];
        $firstnameByBjUser = [];
        $lastnameByBjUser = [];
        if ($bjUserIds !== []) {
            $data = $this->bj->get('users', ['user_id' => array_keys($bjUserIds), 'limit' => 500]);
            foreach ($data['users'] ?? [] as $u) {
                $residenceByBjUser[(int) $u['user_id']] = $this->pricing->residenceForZip((string) ($u['postalcode'] ?? ''));
                $firstnameByBjUser[(int) $u['user_id']] = (string) ($u['firstname'] ?? '');
                $lastnameByBjUser[(int) $u['user_id']] = (string) ($u['lastname'] ?? '');
            }
        }
        foreach ($orders as &$o) {
            // The order's own snapshot first — see residenceForOrder(). The
            // application/BJ fallbacks are only for rows predating those columns.
            $o['residence'] = (string) ($o['residence'] ?? '') !== ''
                ? (string) $o['residence']
                : ($o['application_id'] !== null
                    ? (string) $o['app_residence']
                    : ($residenceByBjUser[(int) $o['bj_user_id']] ?? ''));
            $o['pricingResidence'] = (string) ($o['pricing_residence'] ?? '') !== ''
                ? (string) $o['pricing_residence']
                : $o['residence'];
            $o['firstname'] = $o['application_id'] !== null
                ? (string) ($o['app_firstname'] ?? '')
                : ($firstnameByBjUser[(int) $o['bj_user_id']] ?? '');
            $o['lastname'] = $o['application_id'] !== null
                ? (string) ($o['app_lastname'] ?? '')
                : ($lastnameByBjUser[(int) $o['bj_user_id']] ?? '');
            // For a join order this is null until fulfillment writes the BJ id onto
            // application_people — before that the applicant isn't a member yet, so
            // there's no profile page to link the name to.
            $o['memberId'] = $o['application_id'] !== null
                ? (int) ($o['app_bj_user_id'] ?? 0)
                : (int) $o['bj_user_id'];
        }
        unset($o);

        // The row is filed under the payer; a couple order names the partner it
        // also covered, so an admin scanning for either finds the order.
        $knownNames = [];
        foreach ($firstnameByBjUser as $id => $firstname) {
            $knownNames[$id] = trim(($lastnameByBjUser[$id] ?? '') . ' ' . $firstname);
        }
        $couples = $this->couples->forOrders($orders, $knownNames);
        foreach ($orders as &$o) {
            $o['couple'] = $couples[(int) $o['id']] ?? null;
        }
        unset($o);
        return $orders;
    }

    /**
     * The existing member this order belongs to, for linking the name shown on
     * the order to their profile page — 0 when there isn't one yet, e.g. a join
     * order whose applicant hasn't been fulfilled into a BJ account.
     */
    private function memberIdForOrder(array $order): int
    {
        if ($order['application_id'] !== null) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT bj_user_id FROM application_people WHERE application_id = ? AND position = 1'
            );
            $stmt->execute([$order['application_id']]);
            return (int) ($stmt->fetchColumn() ?: 0);
        }
        return (int) $order['bj_user_id'];
    }

    private function nameForOrder(array $order): string
    {
        if ($order['application_id'] !== null) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT firstname, lastname FROM application_people WHERE application_id = ? AND position = 1'
            );
            $stmt->execute([$order['application_id']]);
            $person = $stmt->fetch();
            return $person !== false ? trim($person['lastname'] . ' ' . $person['firstname']) : '';
        }
        if ((int) $order['bj_user_id'] > 0) {
            try {
                $bjUser = $this->bj->get('users/' . $order['bj_user_id'])['user'];
                return trim(($bjUser['lastname'] ?? '') . ' ' . ($bjUser['firstname'] ?? ''));
            } catch (BalleJauneException) {
                return '';
            }
        }
        return '';
    }

    /**
     * Where the member lived when this order was placed. The order's own
     * snapshot wins over anything re-derived: BJ's postcode is live data that
     * can change after the fact, and an order is a historical record.
     */
    private function residenceForOrder(array $order): string
    {
        if ((string) ($order['residence'] ?? '') !== '') {
            return (string) $order['residence'];
        }
        if ($order['application_id'] !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT residence FROM applications WHERE id = ?');
            $stmt->execute([$order['application_id']]);
            return (string) ($stmt->fetchColumn() ?: '');
        }
        if ((int) $order['bj_user_id'] > 0) {
            try {
                $bjUser = $this->bj->get('users/' . $order['bj_user_id'])['user'];
                return $this->pricing->residenceForZip((string) ($bjUser['postalcode'] ?? ''));
            } catch (BalleJauneException) {
                return '';
            }
        }
        return '';
    }

    /** The grid actually charged on this order — differs from residenceForOrder() only under an exception. */
    private function pricingResidenceForOrder(array $order): string
    {
        $pricing = (string) ($order['pricing_residence'] ?? '');
        return $pricing !== '' ? $pricing : $this->residenceForOrder($order);
    }

    // ── Bank transfer confirmations ──────────────────────────────────────

    public function pendingBankTransfers(Request $request, Response $response): Response
    {
        $awaiting = $this->orders->awaitingBankTransfer();
        $couples = $this->couples->forOrders($awaiting);
        $orders = array_map(
            fn (array $o) => $o + [
                'name'      => $this->nameForOrder($o),
                'breakdown' => $this->breakdown->forOrder($o),
                'couple'    => $couples[(int) $o['id']] ?? null,
            ],
            $awaiting,
        );

        return $this->renderer->render($response, 'pages/admin_bank_transfers.php', [
            'title'  => 'Virements en attente',
            'csrf'   => Csrf::token(),
            'orders' => $orders,
        ]);
    }

    public function decideBankTransfer(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $body = (array) $request->getParsedBody();
        $order = $this->orders->findById($id);
        if (!Csrf::validate($body['csrf'] ?? null) || $order === null || $order['status'] !== 'awaiting_bank_transfer') {
            return $response->withStatus(302)->withHeader('Location', '/admin/virements');
        }

        $admin = $request->getAttribute('user');
        $decision = (string) ($body['decision'] ?? '');
        // 'adhésion' is feminine, 'renouvellement' is masculine — agreement
        // on the two participles below has to follow which one is in play.
        $kindLabel = $order['kind'] === 'join' ? 'adhésion' : 'renouvellement';
        $agreed = fn (string $masculine, string $feminine) => $order['kind'] === 'join' ? $feminine : $masculine;

        if ($decision === 'confirm') {
            $this->settlement->confirmBankTransfer($order);
            $this->mailer->send(
                $order['email'],
                'Virement reçu — votre ' . $kindLabel . ' est ' . $agreed('confirmé', 'confirmée'),
                '<p>Bonjour,</p><p>Nous avons bien reçu votre virement. Votre ' . $kindLabel . ' est maintenant ' . $agreed('finalisé', 'finalisée') . '.</p>',
                'bank_transfer_confirmed',
            );
            $this->audit($admin['email'], 'bank_transfer.confirm', $id, [], 'order');
        } elseif ($decision === 'reject') {
            $this->orders->transition($id, 'awaiting_bank_transfer', 'canceled');
            $resumeUrl = $this->baseUrl($request) . ($order['kind'] === 'join'
                ? '/paiement/' . $this->applications->findById((int) $order['application_id'])['token']
                : '/espace/renouvellement');
            $this->mailer->send(
                $order['email'],
                'Virement non reçu — ' . ucfirst($kindLabel),
                '<p>Bonjour,</p><p>Nous n\'avons pas (encore) constaté la réception de votre virement pour votre ' . $kindLabel . '.</p>'
                . '<p>Vous pouvez réessayer, ou choisir de payer en ligne :</p>'
                . '<p><a href="' . htmlspecialchars($resumeUrl, ENT_QUOTES) . '">Continuer</a></p>',
                'bank_transfer_rejected',
            );
            $this->audit($admin['email'], 'bank_transfer.reject', $id, [], 'order');
        }

        return $response->withStatus(302)->withHeader('Location', '/admin/virements');
    }

    private function baseUrl(Request $request): string
    {
        return $this->publicUrl->base();
    }

    // ── Student-discount approvals ────────────────────────────────────────

    public function pendingStudentDiscounts(Request $request, Response $response): Response
    {
        $orders = array_map(
            fn (array $o) => $o + [
                'name'      => $this->nameForOrder($o),
                'breakdown' => $this->breakdown->forOrder($o),
            ],
            $this->orders->awaitingStudentApproval(),
        );

        return $this->renderer->render($response, 'pages/admin_student_discounts.php', [
            'title'  => 'Réductions étudiant en attente',
            'csrf'   => Csrf::token(),
            'orders' => $orders,
        ]);
    }

    public function decideStudentDiscount(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $body = (array) $request->getParsedBody();
        $order = $this->orders->findById($id);
        if (!Csrf::validate($body['csrf'] ?? null) || $order === null || $order['status'] !== 'awaiting_student_approval') {
            return $response->withStatus(302)->withHeader('Location', '/admin/reduction-etudiant');
        }

        $admin = $request->getAttribute('user');
        $decision = (string) ($body['decision'] ?? '');
        $reason = trim((string) ($body['reason'] ?? ''));
        $kindLabel = $order['kind'] === 'join' ? 'adhésion' : 'renouvellement';
        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];

        if ($decision === 'approve') {
            $this->orders->transition($id, 'awaiting_student_approval', 'pending');
            $returnUrl = $this->baseUrl($request) . '/paiement/retour/' . $order['checkout_reference'];
            try {
                $checkout = $this->sumup->createCheckout(
                    $order['checkout_reference'],
                    (float) $order['amount'],
                    $this->checkoutDescription->forOrder($order, ucfirst($kindLabel) . ' Bad & Squash — statut étudiant validé'),
                    $returnUrl,
                );
            } catch (\RuntimeException $e) {
                $this->orders->transition($id, 'pending', 'awaiting_student_approval');
                $this->logger->error('admin', 'Student discount approval: SumUp checkout creation failed', ['order_id' => $id, 'error' => $e->getMessage()]);
                return $response->withStatus(302)->withHeader('Location', '/admin/reduction-etudiant');
            }
            $this->orders->update($id, ['checkout_id' => $checkout['checkout_id']]);
            if ($order['kind'] === 'join' && $order['application_id'] !== null) {
                $this->applications->update((int) $order['application_id'], ['student_discount_approved' => 1]);
            } elseif ($order['kind'] === 'renewal') {
                $this->renewals->decideStudentCertificate((int) ($meta['seasonStartYear'] ?? 0), (int) $order['bj_user_id'], 'approved', (string) $admin['email']);
            }
            $this->mailer->send(
                $order['email'],
                'Votre statut étudiant a été validé — passez au paiement',
                '<p>Bonjour,</p><p>Votre certificat de scolarité a été validé par le club.</p>'
                . '<p>Pour finaliser votre ' . $kindLabel . ', procédez au paiement en ligne :</p>'
                . '<p><a href="' . htmlspecialchars($checkout['url'], ENT_QUOTES) . '">Payer</a></p>',
                'student_discount_approved',
            );
            $this->audit($admin['email'], 'student_discount.confirm', $id, ['reason' => $reason], 'order');
        } elseif ($decision === 'refuse') {
            $this->orders->transition($id, 'awaiting_student_approval', 'canceled');
            if ($order['kind'] === 'join' && $order['application_id'] !== null) {
                $this->applications->update((int) $order['application_id'], [
                    'student_discount_requested'      => 0,
                    'student_discount_refused_at'     => date('Y-m-d H:i:s'),
                    'student_discount_refusal_reason' => mb_substr($reason, 0, 500),
                ]);
            } elseif ($order['kind'] === 'renewal') {
                $this->renewals->decideStudentCertificate((int) ($meta['seasonStartYear'] ?? 0), (int) $order['bj_user_id'], 'refused', (string) $admin['email'], mb_substr($reason, 0, 500));
            }
            $resumeUrl = $this->baseUrl($request) . ($order['kind'] === 'join'
                ? '/paiement/' . $this->applications->findById((int) $order['application_id'])['token']
                : '/espace/renouvellement');
            $this->mailer->send(
                $order['email'],
                'À propos de votre statut étudiant — ' . ucfirst($kindLabel),
                '<p>Bonjour,</p><p>Le certificat transmis pour votre ' . $kindLabel . ' n\'a pas été validé par le club'
                . ($reason !== '' ? ' (' . htmlspecialchars($reason, ENT_QUOTES) . ')' : '') . '.</p>'
                . '<p>Vous pouvez poursuivre au tarif plein, ou transmettre un nouveau certificat :</p>'
                . '<p><a href="' . htmlspecialchars($resumeUrl, ENT_QUOTES) . '">Continuer</a></p>',
                'student_discount_refused',
            );
            $this->audit($admin['email'], 'student_discount.reject', $id, ['reason' => $reason], 'order');
        }

        return $response->withStatus(302)->withHeader('Location', '/admin/reduction-etudiant');
    }

    /** Streams the uploaded certificat de scolarité for a pending order — join reads from the documents table, renewal from renewal_student_certificates. */
    public function studentCertificateDocument(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        if ($order['kind'] === 'join' && $order['application_id'] !== null) {
            $doc = $this->applications->documents((int) $order['application_id'])['1:student_certificate'] ?? null;
            $path = $doc !== null ? $this->uploads->dirFor((int) $order['application_id']) . '/' . $doc['stored_name'] : '';
        } else {
            $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
            $cert = $this->renewals->studentCertificateFor((int) ($meta['seasonStartYear'] ?? 0), (int) $order['bj_user_id']);
            $path = $cert !== null ? $this->uploads->dirForRenewal((int) ($meta['seasonStartYear'] ?? 0), (int) $order['bj_user_id']) . '/' . $cert['stored_name'] : '';
        }

        if ($path === '' || !is_file($path)) {
            return $response->withStatus(404);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'inline; filename="' . basename($path) . '"')
            ->withBody(new Stream(fopen($path, 'rb')));
    }

    // ── Installment plans (visibility only — no admin decision to make;
    //    approval already happened when installment 1's card was charged) ──

    public function installmentPlansList(Request $request, Response $response): Response
    {
        $active = $this->installmentPlans->allActive();
        // A couple's plan is filed under the payer, but every installment
        // keeps both partners' membership alive — the frozen intent says who.
        $intents = [];
        foreach ($active as $p) {
            $intents[(int) $p['id']] = json_decode((string) $p['renewal_intent'], true) ?: [];
        }
        $partnerNames = $this->couples->names(array_map(
            static fn (array $intent): int => !empty($intent['isCouple']) ? (int) ($intent['partnerBjUserId'] ?? 0) : 0,
            $intents,
        ));

        $plans = array_map(function (array $p) use ($intents, $partnerNames) {
            $user = $this->bj->get('users/' . $p['bj_user_id'])['user'] ?? [];
            $schedule = json_decode((string) $p['schedule'], true) ?: [];
            $nextDue = null;
            foreach ($schedule as $entry) {
                if ($entry['status'] === 'pending') {
                    $nextDue = $entry;
                    break;
                }
            }
            $intent = $intents[(int) $p['id']];
            $partnerId = (int) ($intent['partnerBjUserId'] ?? 0);
            return $p + [
                'name'     => trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')),
                'nextDue'  => $nextDue,
                'isCouple' => !empty($intent['isCouple']),
                'partner'  => !empty($intent['isCouple']) && $partnerId > 0
                    ? ['name' => $partnerNames[$partnerId] ?? 'adhérent #' . $partnerId, 'bjUserId' => $partnerId]
                    : null,
            ];
        }, $active);

        return $this->renderer->render($response, 'pages/admin_installment_plans.php', [
            'title' => 'Paiements échelonnés en cours',
            'plans' => $plans,
        ]);
    }

    public function cancelOrder(Request $request, Response $response, array $args): Response
    {
        return $this->setOrderStatus($request, $response, (int) $args['id'], 'canceled', 'order.cancel');
    }

    public function refundOrder(Request $request, Response $response, array $args): Response
    {
        return $this->setOrderStatus($request, $response, (int) $args['id'], 'refunded', 'order.refund', requireFulfilled: true);
    }

    public function processOrder(Request $request, Response $response, array $args): Response
    {
        return $this->setOrderStatus($request, $response, (int) $args['id'], 'processed', 'order.process', requireFulfilled: true);
    }

    public function bulkCancelOrders(Request $request, Response $response): Response
    {
        return $this->bulkSetOrderStatus($request, $response, 'canceled', 'order.cancel');
    }

    public function bulkRefundOrders(Request $request, Response $response): Response
    {
        return $this->bulkSetOrderStatus($request, $response, 'refunded', 'order.refund', requireFulfilled: true);
    }

    public function bulkProcessOrders(Request $request, Response $response): Response
    {
        return $this->bulkSetOrderStatus($request, $response, 'processed', 'order.process', requireFulfilled: true);
    }

    private function setOrderStatus(Request $request, Response $response, int $orderId, string $status, string $auditAction, bool $requireFulfilled = false): Response
    {
        $body = (array) $request->getParsedBody();
        $order = $this->orders->findById($orderId);
        if (!Csrf::validate($body['csrf'] ?? null) || $order === null) {
            return $response->withStatus(302)->withHeader('Location', '/admin/commandes');
        }

        $admin = $request->getAttribute('user');
        $this->applyOrderStatus($order, $status, $auditAction, (string) $admin['email'], $requireFulfilled);

        return $response->withStatus(302)->withHeader('Location', '/admin/commandes');
    }

    /**
     * Group-action counterpart of setOrderStatus() — same CSRF check once,
     * then the same per-order eligibility rule applied to a checked
     * selection instead of a single id. Ids that don't resolve to a real
     * order, or fail applyOrderStatus()'s own eligibility check, are
     * silently skipped rather than failing the whole batch — same
     * philosophy as AdminApplicationController::draftsFromIds(): a
     * checkbox left stale from a page the admin had open a while shouldn't
     * block acting on the rest of the selection.
     */
    private function bulkSetOrderStatus(Request $request, Response $response, string $status, string $auditAction, bool $requireFulfilled = false): Response
    {
        $body = (array) $request->getParsedBody();
        if (!Csrf::validate($body['csrf'] ?? null)) {
            return $response->withStatus(302)->withHeader('Location', '/admin/commandes');
        }

        $admin = $request->getAttribute('user');
        foreach (array_map('intval', (array) ($body['ids'] ?? [])) as $orderId) {
            $order = $this->orders->findById($orderId);
            if ($order !== null) {
                $this->applyOrderStatus($order, $status, $auditAction, (string) $admin['email'], $requireFulfilled);
            }
        }

        return $response->withStatus(302)->withHeader('Location', '/admin/commandes');
    }

    /**
     * Admin-only disposition reflecting reality that BJ has no signal for at
     * all (cancellation/refund made directly in BJ, or admin follow-up being
     * done) — recorded by hand rather than derived. Not part of the payment/
     * fulfillment state machine transitions in PaymentController.
     *
     * One-way: canceled/refunded/processed orders are archived and locked —
     * rejected here regardless of target, so a crafted POST can't reopen one
     * even though the UI already hides the buttons. refunded/processed also
     * require the order to currently be fulfilled (Paid) — you can't refund
     * or finish processing something never paid.
     *
     * @return bool whether the transition was actually applied
     */
    private function applyOrderStatus(array $order, string $status, string $auditAction, string $adminEmail, bool $requireFulfilled): bool
    {
        $archived = in_array($order['status'], self::ARCHIVED_STATUSES, true);
        // Orders awaiting a promo-code decision must go through
        // AdminPromoCodeController::decidePendingOrder() (approve/refuse),
        // not this generic action — refusing there emails the member and
        // marks promo_refused_at; a plain cancel here would silently block
        // the member from ever reusing that code with no notice sent.
        $awaitingPromo = $order['status'] === 'awaiting_promo_approval';
        // Same reasoning for a pending bank transfer — decideBankTransfer()
        // is the only path that emails the member and actually fulfills on
        // confirmation; a plain cancel here would silently strand the order.
        $awaitingBankTransfer = $order['status'] === 'awaiting_bank_transfer';
        if ($archived || $awaitingPromo || $awaitingBankTransfer || ($requireFulfilled && $order['status'] !== 'fulfilled')) {
            return false;
        }

        $orderId = (int) $order['id'];

        // An online order still pending (or 'failed', which SumUp lets the
        // payer retry on the same checkout) can be paid after we cancel it.
        // Settle it first — if the member did pay, it gets fulfilled and the
        // cancel below is refused — then deactivate the checkout so it can't
        // be paid afterwards. If SumUp can't be reached, refuse the cancel
        // rather than strand a payment that may already be in flight.
        $liveCheckout = $status === 'canceled'
            && in_array($order['status'], ['pending', 'failed'], true)
            && (string) ($order['checkout_id'] ?? '') !== '';
        if ($liveCheckout) {
            try {
                $this->settlement->settle($order);
            } catch (\Throwable $e) {
                $this->logger->error('admin', 'Cancel refused: checkout status unknown', ['order_id' => $orderId, 'error' => $e->getMessage()]);
                return false;
            }
            $order = $this->orders->findById($orderId) ?? $order;
            if (!in_array($order['status'], ['pending', 'failed'], true)) {
                return false;
            }
        }

        // Compare-and-set: a webhook settling the order between the read and
        // this write must win, not be overwritten by the admin's label.
        if (!$this->orders->transition($orderId, (string) $order['status'], $status)) {
            return false;
        }
        $this->audit($adminEmail, $auditAction, $orderId, ['from' => $order['status']], 'order');

        if ($liveCheckout) {
            $this->sumup->deactivateCheckout((string) $order['checkout_id']);
        }

        // Cancelling or refunding any order of an installment plan stops the
        // plan, or bin/charge-installments.php would keep charging the card.
        if (in_array($status, ['canceled', 'refunded'], true) && ($order['installment_plan_id'] ?? null) !== null) {
            $plan = $this->installmentPlans->findById((int) $order['installment_plan_id']);
            if ($plan !== null && $plan['status'] === 'active') {
                $this->installmentPlans->markStatus((int) $plan['id'], 'canceled');
                $this->audit($adminEmail, 'installment_plan.canceled', (int) $plan['id'], ['order_id' => $orderId, 'order_status' => $status], 'installment_plan');
            }
        }

        return true;
    }

    private function audit(string $actor, string $action, int $entityId, array $details = [], string $entity = 'bj_user'): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO audit_log (actor, action, entity, entity_id, details, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([$actor, $action, $entity, (string) $entityId, $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE)]);
    }
}
