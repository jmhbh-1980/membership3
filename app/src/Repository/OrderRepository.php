<?php

declare(strict_types=1);

namespace App\Repository;

use App\Support\Db;

/**
 * Orders and their payment/fulfillment state machine:
 * pending → paid → fulfilling → fulfilled (failed/canceled aside).
 * The paid→fulfilling transition is the idempotency claim: whichever of the
 * webhook or the return URL wins it performs fulfillment exactly once.
 *
 * A promo-code order instead starts at awaiting_promo_approval → pending
 * (admin approves, only then is a SumUp checkout even created) or →
 * canceled (admin refuses, checkout_id stays empty since SumUp was never
 * involved — see hasRefusedPromoUsage()).
 *
 * A bank-transfer order starts at awaiting_bank_transfer → paid (admin
 * confirms the money actually landed — no SumUp checkout ever exists for
 * these) or → canceled (admin doesn't find the transfer). payment_method
 * records which path an order took regardless of where its status ends up.
 *
 * A student-discount order starts at awaiting_student_approval → pending
 * (admin approves the uploaded certificat de scolarité, only then is a
 * SumUp checkout created) or → canceled (admin refuses) — same shape as
 * promo-code approval, its own status rather than reusing that one.
 */
class OrderRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param array  $lines cart lines (serialized as JSON)
     * @param array  $meta  kind-specific fulfillment data (serialized as JSON)
     * @param string $residence        where the member lives, snapshotted so the order stays
     *                                 self-describing (BJ's postcode can change afterwards)
     * @param string $pricingResidence grid actually charged — equal to $residence unless an
     *                                 admin granted a residence exception. Both are empty for
     *                                 the kinds that have no residence dimension (credits, lessons).
     */
    public function create(
        string $kind,
        ?int $applicationId,
        int $bjUserId,
        string $email,
        float $amount,
        array $lines,
        array $meta = [],
        ?int $promoCodeId = null,
        float $discountAmount = 0.0,
        string $paymentMethod = 'online',
        bool $studentDiscount = false,
        string $residence = '',
        string $pricingResidence = '',
    ): array {
        $reference = self::uuid();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO orders (kind, payment_method, application_id, bj_user_id, email, amount, cart_lines, meta, promo_code_id, discount_amount, student_discount, residence, pricing_residence, checkout_reference, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([
            $kind,
            $paymentMethod,
            $applicationId,
            $bjUserId,
            $email,
            $amount,
            json_encode($lines, JSON_UNESCAPED_UNICODE),
            json_encode($meta, JSON_UNESCAPED_UNICODE),
            $promoCodeId,
            $discountAmount,
            (int) $studentDiscount,
            $residence,
            $pricingResidence,
            $reference,
        ]);

        return $this->findByReference($reference);
    }

    public function findByReference(string $reference): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM orders WHERE checkout_reference = ?');
        $stmt->execute([$reference]);
        return $stmt->fetch() ?: null;
    }

    public function findByCheckoutId(string $checkoutId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM orders WHERE checkout_id = ?');
        $stmt->execute([$checkoutId]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM orders WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Most recent fulfilled join/renewal order for a member — used to show the exact
     * payment date/time. Join orders carry bj_user_id = 0 (the BJ account doesn't exist
     * yet when the order is created), so that side is matched via application_people,
     * populated by fulfillment once the account is created.
     */
    public function latestFulfilledForBjUser(int $bjUserId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.* FROM orders o
             WHERE o.kind = 'renewal' AND o.bj_user_id = ? AND o.status = 'fulfilled'
             UNION ALL
             SELECT o.* FROM orders o
             JOIN application_people ap ON ap.application_id = o.application_id
             WHERE o.kind = 'join' AND ap.bj_user_id = ? AND o.status = 'fulfilled'
             ORDER BY fulfilled_at DESC LIMIT 1"
        );
        $stmt->execute([$bjUserId, $bjUserId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * The order that actually settled this member's season, if any.
     *
     * member_formulas is the join rather than a date range on `orders`: it is
     * the one table that records which order fulfilled which (season, member),
     * covering a join and a renewal alike, and it is written by fulfillment
     * itself. 'processed' counts as settled — it is a post-fulfilment
     * bookkeeping state, not a reversal.
     */
    public function findFulfilledForSeason(int $seasonStartYear, int $bjUserId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.* FROM orders o
             JOIN member_formulas mf ON mf.order_id = o.id
             WHERE mf.season_start_year = ? AND mf.bj_user_id = ?
               AND o.status IN ('fulfilled', 'processed')
             ORDER BY o.id DESC LIMIT 1"
        );
        $stmt->execute([$seasonStartYear, $bjUserId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Every order this member has ever had, newest first — the same join/renewal
     * linkage InvoiceRepository::findForBjUser() uses: a renewal, credits or
     * lessons order matches bj_user_id directly, a join order through
     * application_people (its own bj_user_id is 0, the BJ account not existing
     * when it was created).
     *
     * @return array[]
     */
    public function allForBjUser(int $bjUserId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.* FROM orders o
             WHERE o.kind != 'join' AND o.bj_user_id = ?
             UNION
             SELECT o.* FROM orders o
             JOIN application_people ap ON ap.application_id = o.application_id
             WHERE o.kind = 'join' AND ap.bj_user_id = ?
             ORDER BY created_at DESC, id DESC"
        );
        $stmt->execute([$bjUserId, $bjUserId]);
        return $stmt->fetchAll();
    }

    /**
     * Couple renewals the *other* partner placed that covered this member — the
     * half allForBjUser() can't see, because a renewal order carries only the
     * payer's bj_user_id. (A couple join order needs nothing extra: both people
     * are on its application.) Two links, either sufficient: the partner id
     * frozen in the order's meta at checkout, which is there from the start so an
     * order still awaiting payment shows up too; and the member_formulas row
     * fulfillment writes for the partner, pointing at the payer's order.
     *
     * @return array[]
     */
    public function placedByPartnerFor(int $bjUserId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.* FROM orders o
             WHERE o.kind = 'renewal' AND o.bj_user_id != ? AND o.meta REGEXP ?
             UNION
             SELECT o.* FROM orders o
             JOIN member_formulas mf ON mf.order_id = o.id
             WHERE o.kind = 'renewal' AND o.bj_user_id != ? AND mf.bj_user_id = ?
             ORDER BY created_at DESC, id DESC"
        );
        // meta is machine-written JSON, so the key/value shape is predictable;
        // the optional quotes tolerate an id ever having been stored as a string.
        $stmt->execute([$bjUserId, '"partnerBjUserId":"?' . $bjUserId . '"?[,}]', $bjUserId, $bjUserId]);
        return $stmt->fetchAll();
    }

    /** Existing awaiting-approval join order for this application, if any — avoids creating a duplicate approval request. */
    public function findAwaitingPromoApprovalByApplication(int $applicationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE application_id = ? AND status = 'awaiting_promo_approval' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetch() ?: null;
    }

    /** Existing awaiting-approval renewal order for this member, if any — avoids creating a duplicate approval request. */
    public function findAwaitingPromoApprovalByBjUser(int $bjUserId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE bj_user_id = ? AND kind = 'renewal' AND status = 'awaiting_promo_approval' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$bjUserId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Whether this member already had a renewal promo-code order refused for
     * this exact code. promo_refused_at is set only by decidePendingOrder()'s
     * refuse branch — a deliberate club decision — so it can't be confused
     * with an admin cancelling an unrelated stale/duplicate order via the
     * generic "Annuler" action. Join doesn't need this check —
     * applications.promo_code is cleared directly on refusal, so a refused
     * code simply isn't present to re-resolve on the next attempt.
     */
    public function hasRefusedPromoUsage(int $bjUserId, int $promoCodeId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM orders WHERE bj_user_id = ? AND kind = 'renewal' AND promo_code_id = ? AND promo_refused_at IS NOT NULL LIMIT 1"
        );
        $stmt->execute([$bjUserId, $promoCodeId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Existing still-open join order for this application — 'pending' with a
     * real checkout already attached (i.e. actually reachable on SumUp, not
     * an awaiting_promo_approval one). Callers resume it instead of creating
     * a duplicate order/checkout when the applicant comes back to pay again.
     */
    public function findOpenOrderByApplication(int $applicationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE application_id = ? AND kind = 'join' AND status = 'pending' AND checkout_id != '' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * The latest not-yet-settled join order for this application, whatever is
     * blocking it — a plain pending checkout, or one of the approval/transfer
     * holds. Wider than findOpenOrderByApplication() on purpose: that one asks
     * "is there a checkout worth resuming", this one asks "why hasn't this
     * applicant paid yet", which the awaiting-payment queue needs in order to
     * tell an admin whether the ball is in their own court.
     */
    public function latestUnsettledForApplication(int $applicationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders
              WHERE application_id = ? AND kind = 'join'
                AND status IN ('pending', 'awaiting_promo_approval', 'awaiting_student_approval', 'awaiting_bank_transfer')
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetch() ?: null;
    }

    /** Same as findOpenOrderByApplication(), for the renewal/credits/lessons flows, which key off bj_user_id instead. */
    public function findOpenOrderByBjUser(int $bjUserId, string $kind): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE bj_user_id = ? AND kind = ? AND status = 'pending' AND checkout_id != '' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$bjUserId, $kind]);
        return $stmt->fetch() ?: null;
    }

    /** @return array[] orders currently awaiting a promo-code approval decision, oldest first */
    public function awaitingPromoApproval(): array
    {
        $stmt = $this->db->pdo()->query("SELECT * FROM orders WHERE status = 'awaiting_promo_approval' ORDER BY created_at ASC");
        return $stmt->fetchAll();
    }

    /** Existing awaiting-bank-transfer join order for this application, if any — avoids creating a duplicate waiting order. */
    public function findAwaitingBankTransferByApplication(int $applicationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE application_id = ? AND status = 'awaiting_bank_transfer' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetch() ?: null;
    }

    /** Existing awaiting-bank-transfer order for this member/kind, if any — avoids creating a duplicate waiting order. */
    public function findAwaitingBankTransferByBjUser(int $bjUserId, string $kind): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE bj_user_id = ? AND kind = ? AND status = 'awaiting_bank_transfer' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$bjUserId, $kind]);
        return $stmt->fetch() ?: null;
    }

    /** @return array[] orders currently awaiting a bank-transfer confirmation, oldest first */
    public function awaitingBankTransfer(): array
    {
        $stmt = $this->db->pdo()->query("SELECT * FROM orders WHERE status = 'awaiting_bank_transfer' ORDER BY created_at ASC");
        return $stmt->fetchAll();
    }

    /** Existing awaiting-approval join order for this application, if any — avoids creating a duplicate approval request. */
    public function findAwaitingStudentApprovalByApplication(int $applicationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE application_id = ? AND status = 'awaiting_student_approval' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetch() ?: null;
    }

    /** Existing awaiting-approval renewal order for this member, if any — avoids creating a duplicate approval request. */
    public function findAwaitingStudentApprovalByBjUser(int $bjUserId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM orders WHERE bj_user_id = ? AND kind = 'renewal' AND status = 'awaiting_student_approval' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$bjUserId]);
        return $stmt->fetch() ?: null;
    }

    /** @return array[] orders currently awaiting a student-discount approval decision, oldest first */
    public function awaitingStudentApproval(): array
    {
        $stmt = $this->db->pdo()->query("SELECT * FROM orders WHERE status = 'awaiting_student_approval' ORDER BY created_at ASC");
        return $stmt->fetchAll();
    }

    /** Reference the payer is asked to write on a bank transfer, so an admin can match it to this order on the statement. */
    public static function bankTransferReference(array $order): string
    {
        return 'BS-' . (int) $order['id'];
    }

    public function update(int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $sets = implode(', ', array_map(fn (string $k) => "`$k` = ?", array_keys($fields)));
        $stmt = $this->db->pdo()->prepare("UPDATE orders SET {$sets}, updated_at = NOW() WHERE id = ?");
        $stmt->execute([...array_values($fields), $id]);
    }

    /** Atomically transitions status; returns true when this call won the transition. */
    public function transition(int $id, string $from, string $to): bool
    {
        $stmt = $this->db->pdo()->prepare('UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ? AND status = ?');
        $stmt->execute([$to, $id, $from]);
        return $stmt->rowCount() === 1;
    }

    public function addLessonEnrollment(int $seasonStartYear, int $bjUserId, string $firstname, string $lastname, string $email, int $orderId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO lesson_enrollments (season_start_year, bj_user_id, firstname, lastname, email, order_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([$seasonStartYear, $bjUserId, $firstname, $lastname, $email, $orderId]);
    }

    /**
     * Everyone enrolled in group lessons for a season, as a set — the
     * Adhérents search filters on it. Jeune members are never in it: their
     * formula includes the lessons, so no enrollment is ever written for them.
     *
     * @return array<int, true> keyed by bj_user_id
     */
    public function lessonEnrolledIds(int $seasonStartYear): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT bj_user_id FROM lesson_enrollments WHERE season_start_year = ? AND bj_user_id > 0'
        );
        $stmt->execute([$seasonStartYear]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), true);
    }

    public function isEnrolledInLessons(int $bjUserId, int $seasonStartYear): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM lesson_enrollments WHERE bj_user_id = ? AND season_start_year = ? LIMIT 1'
        );
        $stmt->execute([$bjUserId, $seasonStartYear]);
        return $stmt->fetchColumn() !== false;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
