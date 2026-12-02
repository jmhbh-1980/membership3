<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ApplicationRepository;
use App\Repository\AuditLogRepository;
use App\Repository\InstallmentPlanRepository;
use App\Repository\OrderRepository;
use App\Repository\ResidenceExceptionRepository;
use App\Service\BalleJaune\BalleJauneClient;
use App\Service\BalleJaune\RoleResolver;
use App\Service\BalleJaune\SubscriptionResolver;
use App\Support\Logger;
use DateTimeImmutable;

/**
 * Turns a paid order into Balle Jaune reality. Runs behind the atomic
 * paid→fulfilling order transition, so it executes exactly once per order
 * even when the SumUp webhook and the return URL both fire.
 *
 * New members are created with the "Visiteur" ACL (booking-restricted): the
 * BJ API has no suspend field, so activation = promoting to "Membre", done
 * by an admin once the shoes check passes (payment already being confirmed).
 */
class FulfillmentService
{
    private const array LICENCE_LABELS = ['pass' => 'Pass', 'federale' => 'fédérale', 'jeune' => 'jeune', 'ete' => 'été'];

    public function __construct(
        private readonly ApplicationRepository $applications,
        private readonly OrderRepository $orders,
        private readonly BalleJauneClient $bj,
        private readonly SubscriptionResolver $subscriptions,
        private readonly RoleResolver $roles,
        private readonly PricingService $pricing,
        private readonly RenewalService $renewals,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
        private readonly InvoiceService $invoices,
        private readonly AuditLogRepository $auditLog,
        private readonly InstallmentPlanRepository $installmentPlans,
        private readonly ResidenceExceptionRepository $residenceExceptions,
        private readonly JoinWelcome $joinWelcome,
        private readonly AdminNotifier $notifier,
    ) {
    }

    /**
     * Fulfills a paid order. Caller must have won the paid→fulfilling
     * transition. Throws on hard failure (order is put back to 'paid' by
     * the caller so fulfillment can be retried).
     *
     * Installment 2+ is a much lighter path (fulfillInstallment()) than a
     * normal renewal — the season's formula/licence choice was already
     * established on installment 1, so it must not be redone. Installment 1
     * itself still goes through the normal fulfillRenewal() below, which
     * only special-cases the subscription_date_end it writes.
     */
    public function fulfill(array $order): void
    {
        if ((int) ($order['installment_number'] ?? 0) > 1) {
            $this->fulfillInstallment($order);
            return;
        }
        match ($order['kind']) {
            'join'    => $this->fulfillJoin($order),
            'renewal' => $this->fulfillRenewal($order),
            'credits' => $this->fulfillCredits($order),
            'lessons' => $this->fulfillLessonAddon($order),
            default   => throw new \RuntimeException("Type de commande non géré : {$order['kind']}"),
        };
    }

    private function fulfillLessonAddon(array $order): void
    {
        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        $bjUserId = (int) $order['bj_user_id'];
        $seasonStartYear = (int) ($meta['seasonStartYear'] ?? 0);

        if ($this->orders->isEnrolledInLessons($bjUserId, $seasonStartYear)) {
            return; // already enrolled by a concurrent/earlier order — nothing left to do
        }

        $this->orders->addLessonEnrollment(
            $seasonStartYear,
            $bjUserId,
            (string) ($meta['firstname'] ?? ''),
            (string) ($meta['lastname'] ?? ''),
            (string) ($meta['email'] ?? ''),
            (int) $order['id'],
        );
        $this->renewals->markLessonsTaken($seasonStartYear, $bjUserId);

        $this->logger->info('fulfillment', 'Lesson add-on enrolled', [
            'bj_user_id' => $bjUserId, 'season' => $seasonStartYear,
        ]);

        $this->mailer->send(
            $order['email'],
            'Inscription aux cours collectifs confirmée — Bad & Squash',
            '<p>Bonjour,</p><p>Votre paiement de ' . number_format((float) $order['amount'], 2, ',', ' ') . ' € a bien été reçu : '
            . 'vous êtes inscrit(e) aux cours collectifs pour le reste de la saison.</p>',
            'lessons_addon_fulfilled',
            $this->addOnInvoiceAttachments($order),
        );
    }

    private function fulfillCredits(array $order): void
    {
        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        $tickets = (int) ($meta['tickets'] ?? 0);
        if ($tickets <= 0) {
            throw new \RuntimeException('Commande crédits sans quantité (order ' . $order['id'] . ')');
        }

        $bjUserId = (int) $order['bj_user_id'];
        $user = $this->bj->get('users/' . $bjUserId)['user'];
        $newBalance = (float) ($user['book_card_tickets'] ?? 0) + $tickets;
        $this->bj->patch('users/' . $bjUserId, ['book_card_tickets' => $newBalance]);

        $this->logger->info('fulfillment', 'Credits added', [
            'bj_user_id' => $bjUserId, 'tickets' => $tickets, 'new_balance' => $newBalance,
        ]);

        $this->mailer->send(
            $order['email'],
            'Crédits ajoutés — Bad & Squash',
            '<p>Bonjour,</p><p>Votre paiement de ' . number_format((float) $order['amount'], 2, ',', ' ') . ' € a bien été reçu : '
            . $tickets . ' crédits ont été ajoutés à votre compte.</p>'
            . '<p>Nouveau solde : <strong>' . number_format($newBalance, 1, ',', ' ') . '</strong> crédit(s).</p>',
            'credits_fulfilled',
            $this->addOnInvoiceAttachments($order, $user),
        );
    }

    /**
     * The invoice for a lesson or credits order, as the confirmation email's
     * attachment. Failure-isolated like every invoice step here, the Balle
     * Jaune read for the billing address included: by now the member has what
     * they paid for, and a retry would skip straight past it.
     */
    private function addOnInvoiceAttachments(array $order, ?array $billingUser = null): array
    {
        try {
            $billingUser ??= $this->bj->get('users/' . (int) $order['bj_user_id'])['user'] ?? [];
            $invoice = $this->invoices->generateForOrder($order, InvoiceService::addOnContext($order, $billingUser));
            return $invoice !== null ? [$this->invoices->attachmentFor($invoice)] : [];
        } catch (\Throwable $e) {
            $this->logger->error('fulfillment', 'Invoice step failed, continuing without attachment', [
                'order_id' => $order['id'], 'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    private function fulfillRenewal(array $order): void
    {
        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        $season = new Season((int) $meta['seasonStartYear']);

        // Guards against double-fulfilling the same renewal from a second order —
        // e.g. an abandoned checkout whose webhook arrives late, after a retry
        // already completed. Local-only check (see hasFulfilledFormula()'s
        // docblock): this order genuinely got paid, so it's still marked
        // 'fulfilled' by the caller rather than retried forever, just without
        // redoing the BJ writes/invoice/email — flagged in meta for admin
        // review (a refund is very likely owed).
        if ($this->renewals->hasFulfilledFormula($season->startYear, (int) $order['bj_user_id'], (int) $order['id'])) {
            $this->logger->error('fulfillment', 'Duplicate payment: member already renewed this season by another order', [
                'order_id' => $order['id'], 'bj_user_id' => $order['bj_user_id'], 'season' => $season->label(),
            ]);
            $this->auditLog->log('system', 'order.duplicate_payment', 'order', (string) $order['id'], [
                'kind' => 'renewal', 'bj_user_id' => $order['bj_user_id'], 'season' => $season->label(), 'amount' => $order['amount'],
            ]);
            $meta['duplicateFulfillment'] = true;
            $this->orders->update((int) $order['id'], ['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
            $this->notifier->duplicatePayment($order);
            return;
        }

        $subscription = $this->pricing->subscription($meta['subscriptionType'], $season);
        $subscriptionId = $this->subscriptions->idForName($subscription['bj_subscription']);
        $isCouple = (bool) ($meta['isCouple'] ?? false);

        $userIds = [(int) $order['bj_user_id']];
        if ($isCouple && (int) ($meta['partnerBjUserId'] ?? 0) > 0) {
            $userIds[] = (int) $meta['partnerBjUserId'];
        }

        $count = count($userIds);
        $shareCents = (int) round($order['amount'] * 100 / $count);
        $billingUser = null; // captured at $i === 0, for the invoice's billing address

        // Installment 1 of a payment plan: access starts now, but the season
        // isn't granted in full yet — subscription_date_end only reaches the
        // due date of the *next* installment (schedule[0]'s due_date, not
        // its extends_to — that's what applies once installment 2 itself is
        // paid, see fulfillInstallment()), and is pushed further as each
        // later installment is actually paid.
        $subscriptionDateEnd = $season->next()->sept15()->format('Y-m-d');
        if (($order['installment_plan_id'] ?? null) !== null) {
            $plan = $this->installmentPlans->findById((int) $order['installment_plan_id']);
            $schedule = $plan !== null ? (json_decode((string) $plan['schedule'], true) ?: []) : [];
            $subscriptionDateEnd = $schedule[0]['due_date'] ?? $subscriptionDateEnd;
        }

        // Whether an exception applied is read off what this order was charged
        // at checkout (frozen on the order), not off the live grant — one
        // revoked between checkout and fulfillment still priced this order.
        // The reason is looked up on the payer; for a couple the exception
        // priced both halves, so both members' notes carry it. find() rather
        // than findActive() for the same revoked-in-between reason.
        $exceptionNote = self::residenceExceptionNote(
            self::residenceOf($order, (string) ($meta['residence'] ?? '')),
            self::pricingResidenceOf($order, (string) ($meta['residence'] ?? '')),
            (string) ($this->residenceExceptions->find($season->startYear, (int) $order['bj_user_id'])['reason'] ?? ''),
        );

        foreach ($userIds as $i => $bjUserId) {
            $amountShare = $i === 0
                ? ($order['amount'] * 100 - $shareCents * ($count - 1)) / 100
                : $shareCents / 100;

            $competitor = (bool) ($i === 0 ? ($meta['competitor'] ?? false) : ($meta['partnerCompetitor'] ?? false));
            $licenceRemoved = (bool) ($i === 0 ? ($meta['licenceRemoved'] ?? false) : ($meta['partnerLicenceRemoved'] ?? false));
            $licenceRemovalReason = (string) ($i === 0 ? ($meta['licenceRemovalReason'] ?? '') : ($meta['partnerLicenceRemovalReason'] ?? ''));

            $licenceKind = !empty($meta['lateSettlement']) ? 'ete' : $this->pricing->licenceKindFor($subscription['audience'], $competitor);
            $notes = 'Renouvellement en ligne #' . $order['id']
                . (!empty($meta['transactionCode']) ? ' (' . $meta['transactionCode'] . ')' : '')
                . ' — ' . $subscription['label']
                . ' | saison ' . $season->label()
                . ($count > 1 ? ' | Couple — total réglé ' . number_format((float) $order['amount'], 2, ',', ' ') . ' € pour 2' : '')
                . ((int) ($meta['lessons'] ?? 0) > 0 ? ' | Cours collectifs × ' . (int) $meta['lessons'] : '')
                . ($licenceRemoved
                    ? ' | Licence retirée — motif : ' . $licenceRemovalReason
                    : ' | Licence : ' . self::LICENCE_LABELS[$licenceKind])
                . ($exceptionNote !== '' ? ' | ' . $exceptionNote : '');
            $ticketsCredited = $i === 0 && !empty($meta['ticketUpgrade']) ? (float) ($meta['ticketsLeft'] ?? 0) : 0.0;
            if ($ticketsCredited > 0) {
                $notes .= ' | Passage Formule Tickets → adhésion : ' . self::ticketCount($ticketsCredited) . ' crédit(s) repris sur le prix';
            }

            $partnerOf = $count > 1 ? $userIds[1 - $i] : 0;

            $currentUser = $this->bj->get('users/' . $bjUserId)['user'];
            if ($i === 0) {
                $billingUser = $currentUser;
            }

            // Cumulate onto whatever's already in subscription_notes rather than
            // overwriting it — this field can hold a member's whole renewal
            // history (and anything staff typed in by hand there), which every
            // renewal used to silently wipe. Newest note first, oldest trimmed
            // off the tail if the combined text exceeds BJ's field length.
            $existingNotes = trim((string) ($currentUser['subscription_notes'] ?? ''));
            $combinedNotes = $existingNotes !== '' ? $notes . "\n" . $existingNotes : $notes;

            $patch = [
                'subscription_id'          => $subscriptionId,
                'subscription_date_end'    => $subscriptionDateEnd,
                'subscription_paid'        => true,
                'subscription_paid_date'   => date('Y-m-d'),
                'subscription_paid_amount' => round($amountShare, 2),
                'subscription_notes'       => mb_substr($combinedNotes, 0, 1000),
                'flag'                     => true, // licence to (re-)register for the new season
                // custom2/custom3: BJ is the couple-status/partner-linkage source of
                // truth (see RenewalService::resolveCoupleStatus()) — every renewal
                // re-asserts it here, self-healing any drift from the local cache.
                'custom2'                  => $isCouple ? '1' : '',
                'custom3'                  => $partnerOf > 0 ? (string) $partnerOf : '',
            ];

            // A member coming from the Formule Tickets was credited their unused
            // tickets on this payment (RenewalController::withTicketCredit()):
            // those tickets are spent now. Exactly those, so credits bought
            // since stay; if some were played meanwhile, the balance stops at 0
            // and the order says so, the club having refunded tickets used since.
            if ($ticketsCredited > 0) {
                $balance = (float) ($currentUser['book_card_tickets'] ?? 0);
                [$patch['book_card_tickets'], $shortfall] = self::ticketsAfterUpgrade($balance, $ticketsCredited);
                if ($shortfall > 0) {
                    $this->logger->error('fulfillment', 'Ticket upgrade: fewer tickets left than credited', [
                        'order_id' => $order['id'], 'bj_user_id' => $bjUserId, 'credited' => $ticketsCredited, 'balance' => $balance,
                    ]);
                    $meta['ticketsShortfall'] = $shortfall;
                    $this->orders->update((int) $order['id'], ['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
                }
            }

            // subscription_date_start tracks tenure, not the current formula: only
            // backfill it when BJ has no prior value, and never write a future date.
            $currentStart = (string) ($currentUser['subscription_date_start'] ?? '');
            if ($currentStart === '' || $currentStart === '0000-00-00') {
                $patch['subscription_date_start'] = $season->startCappedAt(new DateTimeImmutable())->format('Y-m-d');
            }

            $this->bj->patch('users/' . $bjUserId, $patch);

            $this->renewals->recordFormula(
                $season->startYear,
                $bjUserId,
                $meta['subscriptionType'],
                $isCouple,
                $competitor,
                (int) ($meta['lessons'] ?? 0),
                $partnerOf,
                (int) $order['id'],
                self::pricingResidenceOf($order),
            );

            $this->logger->info('fulfillment', 'BJ user renewed', ['bj_user_id' => $bjUserId, 'season' => $season->label()]);
        }

        // Lessons: first user when lessons >= 1, partner when 2 (adults only).
        $lessons = (int) ($meta['lessons'] ?? 0);
        foreach ($userIds as $i => $bjUserId) {
            if ($lessons >= $i + 1 && $subscription['audience'] !== 'jeune') {
                $user = $this->bj->get('users/' . $bjUserId)['user'] ?? [];
                $this->orders->addLessonEnrollment(
                    $season->startYear,
                    $bjUserId,
                    (string) ($user['firstname'] ?? ''),
                    (string) ($user['lastname'] ?? ''),
                    (string) ($user['email'] ?? ''),
                    (int) $order['id'],
                );
            }
        }

        // An exception belongs to the couple, never to one partner. When the
        // payer's grant priced this couple's order, the partner — who may only
        // just have become their partner — gets the same grant for the season,
        // as a couple join does; otherwise the next renewal's price would depend
        // on which of them pays. Nothing to do if the grant was revoked between
        // checkout and now: extendTo() only copies an active one.
        if ($count > 1
            && self::pricingResidenceOf($order, (string) ($meta['residence'] ?? '')) !== self::residenceOf($order, (string) ($meta['residence'] ?? ''))
            && $this->residenceExceptions->extendTo($season->startYear, $userIds[0], $userIds[1])
        ) {
            $this->auditLog->log('system', 'residence_exception.grant', 'bj_user', (string) $userIds[1], [
                'season' => $season->startYear, 'couple_with' => $userIds[0], 'order' => (int) $order['id'],
            ]);
        }

        if (!empty($meta['changeRequestId'])) {
            $this->renewals->completeChangeRequest((int) $meta['changeRequestId']);
        }

        $invoiceAttachments = [];
        try {
            $contextPeople = $isCouple
                ? [
                    ['competitor' => (bool) ($meta['competitor'] ?? false), 'licenceRemoved' => (bool) ($meta['licenceRemoved'] ?? false)],
                    ['competitor' => (bool) ($meta['partnerCompetitor'] ?? false), 'licenceRemoved' => (bool) ($meta['partnerLicenceRemoved'] ?? false)],
                ]
                : [['competitor' => (bool) ($meta['competitor'] ?? false), 'licenceRemoved' => (bool) ($meta['licenceRemoved'] ?? false)]];
            $context = [
                'subscription'    => $subscription,
                'subscriptionKey' => $meta['subscriptionType'],
                'season'          => $season,
                'residence'       => self::residenceOf($order, (string) ($meta['residence'] ?? '')),
                'pricingResidence' => self::pricingResidenceOf($order, (string) ($meta['residence'] ?? '')),
                'summerPack'      => !empty($meta['lateSettlement']),
                'people'          => $contextPeople,
                'billingName'     => trim(($billingUser['firstname'] ?? '') . ' ' . ($billingUser['lastname'] ?? '')),
                'billingAddress'  => [
                    'address'    => $billingUser['address'] ?? '',
                    'postalcode' => $billingUser['postalcode'] ?? '',
                    'city'       => $billingUser['city'] ?? '',
                ],
            ];
            $invoice = $this->invoices->generateForOrder($order, $context);
            if ($invoice !== null) {
                $invoiceAttachments[] = $this->invoices->attachmentFor($invoice);
            }
        } catch (\Throwable $e) {
            $this->logger->error('fulfillment', 'Invoice step failed, continuing without attachment', [
                'order_id' => $order['id'], 'error' => $e->getMessage(),
            ]);
        }

        $this->mailer->send(
            $order['email'],
            'Renouvellement confirmé — Bad & Squash',
            '<p>Bonjour,</p><p>Votre renouvellement pour la saison ' . $season->label() . ' est confirmé '
            . '(' . number_format((float) $order['amount'], 2, ',', ' ') . ' € réglés). Bonne saison !</p>',
            'renewal_fulfilled',
            $invoiceAttachments,
        );
    }

    /**
     * Installment 2+ of a payment plan — deliberately not a "light mode"
     * bolted onto fulfillRenewal() above, since most of that method's work
     * (formula recording, licence, the BJ flag) was already done once, on
     * installment 1, and must not repeat. Just pushes subscription_date_end
     * to this step's target, records the cumulative amount paid, invoices
     * this installment, and tells the member.
     */
    private function fulfillInstallment(array $order): void
    {
        $plan = $this->installmentPlans->findById((int) $order['installment_plan_id']);
        if ($plan === null) {
            throw new \RuntimeException('Plan de paiement échelonné introuvable pour la commande ' . $order['id']);
        }
        $schedule = json_decode((string) $plan['schedule'], true) ?: [];
        $number = (int) $order['installment_number'];
        $entryIndex = null;
        foreach ($schedule as $i => $entry) {
            if ((int) $entry['number'] === $number) {
                $entryIndex = $i;
                break;
            }
        }
        if ($entryIndex === null) {
            throw new \RuntimeException("Échéance {$number} introuvable dans le plan #{$plan['id']}");
        }
        $entry = $schedule[$entryIndex];
        $bjUserId = (int) $order['bj_user_id'];
        $installmentCount = (int) $plan['installment_count'];
        $renewalIntent = json_decode((string) $plan['renewal_intent'], true) ?: [];

        // A couple plan covers both partners: installment 1 (fulfillRenewal())
        // set both end dates to the next due date, so every later installment
        // must push both, or the partner lapses while the plan is being paid.
        // The amount is split the same way fulfillRenewal() splits it.
        $userIds = [$bjUserId];
        if (!empty($renewalIntent['isCouple']) && (int) ($renewalIntent['partnerBjUserId'] ?? 0) > 0) {
            $userIds[] = (int) $renewalIntent['partnerBjUserId'];
        }
        $count = count($userIds);
        $shareCents = (int) round($order['amount'] * 100 / $count);

        // Short form, no reason: installment 1 went through fulfillRenewal()
        // and already recorded it in full; repeating it on every installment
        // would only push older history out of BJ's 1000-character field.
        $exceptionNote = self::residenceExceptionNote(self::residenceOf($order), self::pricingResidenceOf($order), '');
        $notes = 'Versement ' . $number . '/' . $installmentCount . ' — Renouvellement en ligne #' . $order['id']
            . ($exceptionNote !== '' ? ' | ' . $exceptionNote : '');

        $user = [];
        foreach ($userIds as $i => $userId) {
            $amountShare = $i === 0
                ? ($order['amount'] * 100 - $shareCents * ($count - 1)) / 100
                : $shareCents / 100;
            $bjUser = $this->bj->get('users/' . $userId)['user'];
            if ($i === 0) {
                $user = $bjUser; // the payer: invoice billing address below
            }
            $existingNotes = trim((string) ($bjUser['subscription_notes'] ?? ''));
            $combinedNotes = $existingNotes !== '' ? $notes . "\n" . $existingNotes : $notes;
            $this->bj->patch('users/' . $userId, [
                'subscription_date_end'    => $entry['extends_to'],
                'subscription_paid_amount' => round((float) ($bjUser['subscription_paid_amount'] ?? 0) + $amountShare, 2),
                'subscription_notes'       => mb_substr($combinedNotes, 0, 1000),
            ]);
        }

        $schedule[$entryIndex]['status'] = 'charged';
        $this->installmentPlans->updateSchedule((int) $plan['id'], $schedule);
        $isLast = $number === $installmentCount;
        if ($isLast) {
            $this->installmentPlans->markStatus((int) $plan['id'], 'completed');
        }

        $this->logger->info('fulfillment', 'Installment charged', [
            'plan_id' => $plan['id'], 'order_id' => $order['id'], 'number' => $number, 'bj_user_id' => $bjUserId,
        ]);

        $invoiceAttachments = [];
        try {
            $season = new Season((int) $plan['season_start_year']);
            $subscription = $this->pricing->subscription((string) $renewalIntent['subscriptionType'], $season);
            $context = [
                'subscription'    => $subscription,
                'subscriptionKey' => $renewalIntent['subscriptionType'],
                'season'          => $season,
                'residence'       => self::residenceOf($order, (string) ($renewalIntent['residence'] ?? '')),
                'pricingResidence' => self::pricingResidenceOf($order, (string) ($renewalIntent['residence'] ?? '')),
                'summerPack'      => false,
                'people'          => [['competitor' => (bool) ($renewalIntent['competitor'] ?? false), 'licenceRemoved' => true]],
                'billingName'     => trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')),
                'billingAddress'  => [
                    'address'    => $user['address'] ?? '',
                    'postalcode' => $user['postalcode'] ?? '',
                    'city'       => $user['city'] ?? '',
                ],
            ];
            $invoice = $this->invoices->generateForOrder($order, $context);
            if ($invoice !== null) {
                $invoiceAttachments[] = $this->invoices->attachmentFor($invoice);
            }
        } catch (\Throwable $e) {
            $this->logger->error('fulfillment', 'Invoice step failed for installment, continuing without attachment', [
                'order_id' => $order['id'], 'error' => $e->getMessage(),
            ]);
        }

        $this->mailer->send(
            $order['email'],
            'Versement ' . $number . '/' . $installmentCount . ' reçu — Bad & Squash',
            '<p>Bonjour,</p><p>Votre versement de ' . number_format((float) $order['amount'], 2, ',', ' ') . ' € a bien été reçu'
            . ($isLast ? ' — votre renouvellement est maintenant réglé en totalité, bonne saison !' : ', merci.') . '</p>',
            'installment_fulfilled',
            $invoiceAttachments,
        );
    }

    private function fulfillJoin(array $order): void
    {
        $app = $this->applications->findById((int) $order['application_id']);
        if ($app === null) {
            throw new \RuntimeException('Application introuvable pour la commande ' . $order['id']);
        }

        // Guards against double-fulfilling the same application from a second
        // order — see the matching check in fulfillRenewal(). This order
        // genuinely got paid, so it's still marked 'fulfilled' by the caller,
        // just without creating a second BJ account/invoice/welcome email —
        // flagged in meta for admin review (a refund is very likely owed).
        if ($app['status'] === 'fulfilled') {
            $this->logger->error('fulfillment', 'Duplicate payment: application already fulfilled by another order', [
                'order_id' => $order['id'], 'application_id' => $app['id'],
            ]);
            $this->auditLog->log('system', 'order.duplicate_payment', 'order', (string) $order['id'], [
                'kind' => 'join', 'application_id' => $app['id'], 'amount' => $order['amount'],
            ]);
            $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
            $meta['duplicateFulfillment'] = true;
            $this->orders->update((int) $order['id'], ['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
            $this->notifier->duplicatePayment($order);
            return;
        }

        // Group lessons are what the order paid for, frozen at checkout (see
        // PaymentController::startCheckout()) — never the application's live
        // lessons_count, which the applicant can still raise from the cart
        // after the checkout was priced. Orders that predate the freeze fall
        // back to the application.
        $orderMeta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        if (array_key_exists('lessonsCount', $orderMeta)) {
            $app['lessons_count'] = (int) $orderMeta['lessonsCount'];
        }

        $people = $this->applications->people((int) $app['id']);
        $attestations = $this->applications->attestations((int) $app['id']);
        $season = new Season((int) $app['season_start_year']);
        $subscription = $this->pricing->joinFormula($app['subscription_type'], $season);
        $isTickets = $app['subscription_type'] === PricingService::TICKETS;
        // Frozen on the order at checkout (see PaymentController::startCheckout()),
        // with the catalogue only as a fallback for an order that predates that.
        $tickets = $isTickets
            ? (int) ((json_decode((string) ($order['meta'] ?? '{}'), true) ?: [])['tickets'] ?? $this->pricing->ticketPack($season)['tickets'])
            : 0;

        $subscriptionId = $this->subscriptions->idForName($subscription['bj_subscription']);
        $visitorAclId = $this->roles->idForName('Visiteur');

        $count = count($people);
        $shareCents = (int) round($order['amount'] * 100 / $count);

        foreach ($people as $position => $person) {
            $amountShare = $position === 1
                ? ($order['amount'] * 100 - $shareCents * ($count - 1)) / 100
                : $shareCents / 100;

            $notes = $isTickets
                ? 'Adhésion en ligne #' . $order['id'] . ' — ' . $subscription['label'] . ' | ' . $tickets . ' crédits | Sans licence'
                : $this->buildNotes($app, $subscription, $order, $person, $count);

            $payload = [
                'firstname'               => $person['firstname'],
                'lastname'                => $person['lastname'],
                'email'                   => $person['email'] !== '' ? $person['email'] : $app['email'],
                'sex'                     => $person['sex'],
                'birthday'                => $person['birthdate'],
                'lang'                    => 'fr_FR',
                'phone1'                  => $person['phone'],
                'address'                 => $person['address'],
                'postalcode'              => $person['postalcode'],
                'city'                    => $person['city'],
                'country'                 => 'FR',
                'acl_id'                  => $visitorAclId,
                'subscription_id'         => $subscriptionId,
                'subscription_paid'       => true,
                'subscription_paid_date'  => date('Y-m-d'),
                'subscription_paid_amount' => round($amountShare, 2),
                'subscription_notes'      => mb_substr($notes, 0, 1000),
                'flag'                    => !$isTickets, // licence to register with the federation — tickets come without one
            ];
            if ($isTickets) {
                // Valid without limit: no membership dates at all, which is how
                // Balle Jaune holds every ticket member the club set up by hand.
                $payload['book_card_tickets'] = $tickets;
            } else {
                $payload['subscription_date_start'] = $season->startFlooredAt(new DateTimeImmutable())->format('Y-m-d');
                $payload['subscription_date_end'] = $season->next()->sept15()->format('Y-m-d');
            }

            if (!empty($person['is_minor'])) {
                $payload['custom1'] = GuardianContact::format($person['guardian_fullname'], $person['guardian_email'], $person['guardian_phone']);
                if (isset($attestations[$position])) {
                    $attestation = $attestations[$position];
                    $payload['medical_certificate'] = date('Y-m-d');
                    $payload['medical_certificate_comment'] = $attestation['outcome'] === 'all_negative'
                        ? 'Attestation QS-Sport signée en ligne le ' . date('d/m/Y', strtotime($attestation['signed_at']))
                        : 'Certificat médical fourni à l\'inscription (voir dossier)';
                }
            }

            $created = $this->bj->post('users', $payload);
            $bjUserId = (int) ($created['user']['user_id'] ?? 0);
            if ($bjUserId <= 0) {
                throw new \RuntimeException('Création Balle Jaune échouée pour ' . $person['firstname'] . ' ' . $person['lastname']);
            }

            $this->applications->setPersonBjUserId((int) $app['id'], (int) $position, $bjUserId);

            $this->logger->info('fulfillment', 'BJ user created', [
                'application_id' => (int) $app['id'], 'position' => $position, 'bj_user_id' => $bjUserId,
            ]);

            // Group lessons: applicant when lessons_count >= 1, partner when 2.
            if ((int) $app['lessons_count'] >= (int) $position && $subscription['audience'] !== 'jeune') {
                $this->orders->addLessonEnrollment(
                    (int) $app['season_start_year'],
                    $bjUserId,
                    $person['firstname'],
                    $person['lastname'],
                    $person['email'] !== '' ? $person['email'] : $app['email'],
                    (int) $order['id'],
                );
            }
        }

        // Record each member's subscription app-side (used by future renewals).
        // Not for tickets: there is no season formula to renew, and no tariff
        // grid for a residence exception to have priced.
        $people = $this->applications->people((int) $app['id']);
        foreach ($people as $position => $person) {
            $partnerOf = count($people) > 1 ? (int) ($people[3 - $position]['bj_user_id'] ?? 0) : 0;
            if ((int) $person['bj_user_id'] > 0 && !$isTickets) {
                // custom2/custom3: BJ is the couple-status/partner-linkage source of
                // truth (see RenewalService::resolveCoupleStatus()). Both people's BJ
                // ids only exist once this loop runs, so this is a follow-up PATCH
                // rather than part of the POST above. Nothing to clear for singles —
                // a brand-new BJ user already has blank custom fields.
                if ($partnerOf > 0) {
                    $this->bj->patch('users/' . $person['bj_user_id'], ['custom2' => '1', 'custom3' => (string) $partnerOf]);
                }
                $this->renewals->recordFormula(
                    (int) $app['season_start_year'],
                    (int) $person['bj_user_id'],
                    $app['subscription_type'],
                    (bool) $app['is_couple'],
                    (bool) $person['competitor'],
                    (int) $app['lessons_count'],
                    $partnerOf,
                    (int) $order['id'],
                    self::pricingResidenceOf($order, (string) $app['residence']),
                );

                // The applicant had no BJ user when the exception was granted,
                // so carry the application's grant over to the member now that
                // one exists — this season only, like every other grant. Both
                // halves of a couple are covered: the cotisation is one line off
                // the couple grid, so the exception priced both.
                if ((string) $app['pricing_residence'] !== '') {
                    $this->residenceExceptions->grant(
                        (int) $app['season_start_year'],
                        (int) $person['bj_user_id'],
                        (string) $app['pricing_residence'],
                        (string) $app['pricing_residence_reason'],
                        (string) $app['pricing_residence_by'],
                    );
                }
            }
        }

        $this->applications->setStatus((int) $app['id'], 'fulfilled');

        $invoiceAttachments = [];
        try {
            $isCouple = (bool) $app['is_couple'];
            $contextPeople = $isCouple
                ? [
                    ['competitor' => (bool) $people[1]['competitor'], 'licenceRemoved' => (bool) $people[1]['licence_removed']],
                    ['competitor' => (bool) ($people[2]['competitor'] ?? false), 'licenceRemoved' => (bool) ($people[2]['licence_removed'] ?? false)],
                ]
                : [['competitor' => (bool) $people[1]['competitor'], 'licenceRemoved' => (bool) $people[1]['licence_removed']]];
            // Billing name/address come from Balle Jaune (the just-created account),
            // not the application form — BJ is the source of truth for member data.
            $billingUser = $this->bj->get('users/' . $people[1]['bj_user_id'])['user'];
            $context = [
                'subscription'    => $subscription,
                'subscriptionKey' => $app['subscription_type'],
                'season'          => $season,
                'residence'       => self::residenceOf($order, (string) $app['residence']),
                'pricingResidence' => self::pricingResidenceOf($order, (string) $app['residence']),
                'summerPack'      => (bool) $app['summer_pack'],
                'people'          => $contextPeople,
                'billingName'     => trim(($billingUser['firstname'] ?? '') . ' ' . ($billingUser['lastname'] ?? '')),
                'billingAddress'  => [
                    'address'    => $billingUser['address'] ?? '',
                    'postalcode' => $billingUser['postalcode'] ?? '',
                    'city'       => $billingUser['city'] ?? '',
                ],
            ];
            $invoice = $this->invoices->generateForOrder($order, $context);
            if ($invoice !== null) {
                $invoiceAttachments[] = $this->invoices->attachmentFor($invoice);
            }
        } catch (\Throwable $e) {
            $this->logger->error('fulfillment', 'Invoice step failed, continuing without attachment', [
                'order_id' => $order['id'], 'error' => $e->getMessage(),
            ]);
        }

        $this->mailer->send(
            $app['email'],
            'Bienvenue au club ! — Bad & Squash',
            // Says the invoice is attached only when it is: the invoice step above can fail and carry on without one.
            $this->joinWelcome->emailHtml((float) $order['amount'], $isTickets ? $tickets : null, $invoiceAttachments !== []),
            'join_fulfilled',
            $invoiceAttachments,
        );
    }

    /**
     * Where the member lives, for an order being fulfilled. The order's own
     * snapshot wins: it was written at checkout and cannot drift, whereas the
     * application row or frozen renewal intent it falls back to is only there
     * for orders created before that column existed.
     */
    private static function residenceOf(array $order, string $fallback = ''): string
    {
        return (string) ($order['residence'] ?? '') !== '' ? (string) $order['residence'] : $fallback;
    }

    /** The grid actually charged — same precedence, defaulting to the factual residence. */
    private static function pricingResidenceOf(array $order, string $fallback = ''): string
    {
        $pricing = (string) ($order['pricing_residence'] ?? '');
        return $pricing !== '' ? $pricing : self::residenceOf($order, $fallback);
    }

    /**
     * The fragment recorded in Balle Jaune's subscription_notes when an order
     * was charged under a residence exception — '' when it wasn't, including
     * for orders from before orders.residence existed (both sides then fall
     * back to the same value). Shared by joins, renewals and installments so
     * all three say it the same way: an admin reading a member's BJ history
     * should see at a glance that a tariff was a favour, not the rule, and why.
     *
     * The reason is capped because the newest note is prepended to the
     * member's whole BJ history inside a 1000-character field — a long reason
     * would push genuine history off the end.
     */
    public static function residenceExceptionNote(string $residence, string $pricingResidence, string $reason): string
    {
        if ($residence === '' || $pricingResidence === '' || $pricingResidence === $residence) {
            return '';
        }
        $label = static fn (string $r): string => $r === PricingService::RESIDENCE_GARENNOIS ? 'Garennois' : 'Hors commune';
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        return 'Tarif ' . $label($pricingResidence) . ' accordé à titre exceptionnel (résidence : ' . $label($residence) . ')'
            . ($reason !== '' ? ' — motif : ' . mb_substr($reason, 0, 150) : '');
    }

    private function buildNotes(array $app, array $subscription, array $order, array $person, int $count): string
    {
        $pricingResidence = self::pricingResidenceOf($order, (string) $app['residence']);
        $parts = [
            'Adhésion en ligne #' . $order['id'] . ' — ' . $subscription['label'],
            'Tarif ' . $pricingResidence . ', 1ère inscription, saison ' . $app['season_start_year'] . '-' . ((int) $app['season_start_year'] + 1),
        ];
        $exceptionNote = self::residenceExceptionNote(
            self::residenceOf($order, (string) $app['residence']),
            $pricingResidence,
            (string) ($app['pricing_residence_reason'] ?? ''),
        );
        if ($exceptionNote !== '') {
            $parts[] = $exceptionNote;
        }
        if ($count > 1) {
            $parts[] = 'Couple — total réglé ' . number_format((float) $order['amount'], 2, ',', ' ') . ' € pour 2 personnes';
        }
        if ((int) $app['lessons_count'] > 0) {
            $parts[] = 'Cours collectifs × ' . (int) $app['lessons_count'];
        }
        if (!empty($person['licence_removed'])) {
            $parts[] = 'Licence retirée du panier — motif : ' . $person['licence_removal_reason'];
        } else {
            $kind = !empty($app['summer_pack']) ? 'ete' : $this->pricing->licenceKindFor($subscription['audience'], (bool) $person['competitor']);
            $parts[] = 'Licence : ' . self::LICENCE_LABELS[$kind];
        }
        return implode(' | ', $parts);
    }

    /**
     * A ticket member's balance once the tickets credited on their membership
     * are spent — and how many of those they had already played since the
     * cart was priced (the shortfall), the balance never going below 0.
     *
     * @return array{0: float, 1: float} new balance, shortfall
     */
    public static function ticketsAfterUpgrade(float $balance, float $credited): array
    {
        return [max(0.0, round($balance - $credited, 1)), max(0.0, round($credited - $balance, 1))];
    }

    /** "5", or "2,5" for a half credit — same wording as the cart line. */
    private static function ticketCount(float $tickets): string
    {
        return rtrim(rtrim(number_format($tickets, 1, ',', ''), '0'), ',');
    }
}
