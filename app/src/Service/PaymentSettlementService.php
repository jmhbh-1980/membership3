<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\AuditLogRepository;
use App\Repository\InstallmentPlanRepository;
use App\Repository\OrderRepository;
use App\Support\Logger;
use Throwable;

/**
 * Verifies a checkout with SumUp and fulfills exactly once. Split out of
 * PaymentController so the same settlement logic also backs resumeIfOpen()
 * below, called from startCheckout() in the join/renewal/credits/lessons
 * controllers before they create a new order.
 */
final class PaymentSettlementService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly SumUpService $sumup,
        private readonly FulfillmentService $fulfillment,
        private readonly Logger $logger,
        private readonly AuditLogRepository $auditLog,
        private readonly InstallmentPlanRepository $installmentPlans,
        private readonly AdminNotifier $notifier,
    ) {
    }

    /**
     * Verifies the checkout with SumUp and, if paid, fulfills exactly once
     * (atomic pending→paid then paid→fulfilling transitions).
     *
     * 'failed' is treated as recoverable, not terminal: SumUp's hosted
     * checkout lets a payer retry with a different card after a decline, on
     * the *same* checkout — a member can genuinely pay successfully after an
     * earlier attempt already got this order marked 'failed' (see the
     * Thibaud Zaban incident: declined at 20:15:38, marked failed at
     * 20:16:22, paid on retry at 20:18:40 — with only a pending→paid
     * transition, that payment could never be picked back up). So PAID is
     * checked first and can promote from either 'pending' or 'failed'.
     */
    public function settle(array $order): void
    {
        if (in_array($order['status'], ['fulfilled', 'fulfilling'], true)) {
            return;
        }

        $checkout = $this->sumup->checkoutStatus($order);
        if ($checkout['status'] === 'PAID') {
            if (!$this->orders->transition((int) $order['id'], 'pending', 'paid')
                && !$this->orders->transition((int) $order['id'], 'failed', 'paid')) {
                $current = $this->orders->findById((int) $order['id']) ?? $order;
                if ($current['status'] !== 'paid') {
                    // Canceled by an admin before it was ever fulfilled, and
                    // the member paid anyway: never silently swallow real
                    // money. (Refunded/processed/fulfilled-then-canceled
                    // orders were paid and fulfilled normally — nothing new.)
                    if ($current['status'] === 'canceled' && empty($current['fulfilled_at'])) {
                        $this->alertPaidAfterClose($current, $checkout['transactionCode']);
                    }
                    return;
                }
            }
        } elseif ($checkout['status'] === 'FAILED') {
            $this->orders->transition((int) $order['id'], 'pending', 'failed');
            return;
        } else {
            return;
        }

        $this->claimAndFulfill($order, function (array $o) use ($checkout): array {
            if ($checkout['transactionCode'] !== null) {
                $meta = json_decode((string) ($o['meta'] ?? '{}'), true) ?: [];
                $meta['transactionCode'] = $checkout['transactionCode'];
                $o['meta'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
                $this->orders->update((int) $o['id'], ['meta' => $o['meta']]);
            }
            // Installment 1 tokenizes the card as part of getting paid — capture
            // the saved-card token onto the plan so later installments can be
            // auto-charged (see bin/charge-installments.php).
            if (($checkout['paymentToken'] ?? null) !== null && ($o['installment_plan_id'] ?? null) !== null) {
                $this->installmentPlans->setToken((int) $o['installment_plan_id'], (string) $checkout['paymentToken']);
            }
            return $o;
        });
    }

    /**
     * SumUp reports PAID for an order we no longer treat as payable. Flagged
     * once in meta (settle() runs on every return/webhook hit), audited and
     * emailed to the club, which decides between refunding and fulfilling.
     */
    private function alertPaidAfterClose(array $order, ?string $transactionCode): void
    {
        $meta = json_decode((string) ($order['meta'] ?? '{}'), true) ?: [];
        if (!empty($meta['paidAfterClose'])) {
            return;
        }
        $meta['paidAfterClose'] = true;
        if ($transactionCode !== null) {
            $meta['transactionCode'] = $transactionCode;
        }
        $this->orders->update((int) $order['id'], ['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
        $this->logger->error('payment', 'Payment received on a closed order', ['order_id' => $order['id'], 'status' => $order['status']]);
        $this->auditLog->log('system', 'order.paid_after_close', 'order', (string) $order['id'], [
            'status' => $order['status'], 'amount' => $order['amount'],
        ]);
        $this->notifier->paidAfterClose($order);
    }

    /**
     * Admin's manual confirmation that the transfer landed in the club's
     * account IS the payment verification here — there's no SumUp checkout
     * to check against, unlike settle(). Only acts on an order actually
     * still awaiting that confirmation (guards against a stale/double
     * submit of the admin form).
     */
    public function confirmBankTransfer(array $order): bool
    {
        if (!$this->orders->transition((int) $order['id'], 'awaiting_bank_transfer', 'paid')) {
            return false;
        }
        $this->orders->update((int) $order['id'], ['bank_transfer_confirmed_at' => date('Y-m-d H:i:s')]);
        $this->claimAndFulfill($order);
        return true;
    }

    /**
     * Shared tail once an order is confirmed 'paid' by whatever means: claims
     * paid→fulfilling (the idempotency lock), fulfills, marks 'fulfilled', or
     * rolls back to 'paid' on failure so a retry can pick it up. $beforeFulfill
     * lets settle() attach SumUp's transactionCode to meta first — the one
     * SumUp-specific step in what's otherwise identical for both payment methods.
     * Every order has a checkout_reference regardless of payment method (set
     * at creation), so findByReference() works the same for both here.
     */
    private function claimAndFulfill(array $order, ?callable $beforeFulfill = null): void
    {
        if (!$this->orders->transition((int) $order['id'], 'paid', 'fulfilling')) {
            return; // another request is fulfilling or already done
        }

        try {
            $order = $this->orders->findByReference($order['checkout_reference']);
            if ($beforeFulfill !== null) {
                $order = $beforeFulfill($order);
            }
            $this->fulfillment->fulfill($order);
            $this->orders->update((int) $order['id'], ['status' => 'fulfilled', 'fulfilled_at' => date('Y-m-d H:i:s')]);
            $this->auditLog->log('system', 'order.fulfilled', 'order', (string) $order['id'], [
                'kind' => $order['kind'], 'amount' => $order['amount'],
            ]);
        } catch (Throwable $e) {
            $this->logger->error('payment', 'Fulfillment failed', [
                'order_id' => (int) $order['id'], 'error' => $e->getMessage(),
            ]);
            $this->auditLog->log('system', 'order.fulfillment_failed', 'order', (string) $order['id'], [
                'kind' => $order['kind'], 'error' => $e->getMessage(),
            ]);
            $this->notifyFailureOnce($order, $e->getMessage());
            // Back to 'paid' so the next webhook/return/retry retries fulfillment.
            $this->orders->transition((int) $order['id'], 'fulfilling', 'paid');
        }
    }

    /**
     * Tells the club a paid order didn't go through — once per order: every
     * webhook, return page and retry tries again and may fail the same way,
     * and one email is what it takes to go and look. The order's meta keeps
     * that it was said.
     */
    private function notifyFailureOnce(array $order, string $error): void
    {
        $current = $this->orders->findByReference((string) $order['checkout_reference']) ?? $order;
        $meta = json_decode((string) ($current['meta'] ?? '{}'), true) ?: [];
        if (!empty($meta['fulfillmentFailureNotified'])) {
            return;
        }
        $meta['fulfillmentFailureNotified'] = true;
        $this->orders->update((int) $current['id'], ['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
        $this->notifier->fulfillmentFailed($current, $error);
    }

    /**
     * Called from startCheckout() before creating a new order, when the
     * member/application might already have one open. Rather than assuming a
     * still-'pending' order was simply abandoned, this checks its real,
     * current status with SumUp — a hosted-checkout page can fail to confirm
     * back to the payer even though the underlying charge actually went
     * through, and treating that as "never paid" would risk both a genuine
     * double charge and, once the first checkout's webhook eventually
     * arrives, double-fulfilling it (a second BJ account, a second invoice —
     * see FulfillmentService's duplicate-payment guards, which are the
     * second line of defense if a duplicate is created anyway).
     *
     * $expectedAmount is what the payer's cart totals to *right now* —
     * required, not optional, because trusting an old order blindly is
     * exactly the bug this guards: a member who changes their cart (a promo
     * code, a different formula, added lessons…) after opening a checkout,
     * then clicks "Payer" again, must never be silently resumed into the
     * stale price. A mismatch here is handed to abandonForSwitch() — the
     * same safety check (verify with SumUp, capture it first if it turns
     * out already paid) already used for a payment-method switch, just
     * triggered by a changed cart instead.
     *
     * @return string|null a URL to redirect the payer to instead of creating
     *     a new order, or null when it's safe to proceed (nothing open, or
     *     the open one just got closed out as failed).
     */
    public function resumeIfOpen(?array $existing, float $expectedAmount): ?string
    {
        if ($existing === null) {
            return null;
        }

        if (abs((float) $existing['amount'] - $expectedAmount) > 0.005) {
            return $this->abandonForSwitch($existing);
        }

        try {
            $checkout = $this->sumup->checkoutStatus($existing);
        } catch (Throwable $e) {
            // A genuinely expired/unknown checkout (SumUp errors on the lookup
            // itself) shouldn't trap the member behind a stale order forever —
            // close it out locally and let a fresh one be created.
            $this->logger->error('payment', 'Could not verify existing checkout, closing it out', [
                'order_id' => (int) $existing['id'], 'error' => $e->getMessage(),
            ]);
            $this->orders->transition((int) $existing['id'], 'pending', 'failed');
            return null;
        }
        if ($checkout['status'] === 'FAILED') {
            $this->orders->transition((int) $existing['id'], 'pending', 'failed');
            return null;
        }
        if ($checkout['status'] === 'PAID') {
            $this->settle($existing);
            return '/paiement/retour/' . $existing['checkout_reference'];
        }

        // Still genuinely open — resume the same checkout rather than duplicating it.
        return $checkout['url'] ?? ('/paiement/retour/' . $existing['checkout_reference']);
    }

    /**
     * Like resumeIfOpen(), but for a caller about to create a fresh order
     * that $existing no longer represents — either a DIFFERENT payment
     * method than $existing was on (the member is actively switching away
     * from it, not returning to finish it), or resumeIfOpen() itself
     * delegating here because $existing's stored amount no longer matches
     * the payer's current cart. A checkout that turns out to have already
     * succeeded in the background still short-circuits to the confirmation
     * page (they already paid, nothing left to switch/replace); anything
     * else (still open, failed, uncheckable) is simply closed out so a
     * fresh order can be created cleanly, instead of resuming the old
     * checkout URL and silently overriding what the payer just chose.
     */
    public function abandonForSwitch(?array $existing): ?string
    {
        if ($existing === null) {
            return null;
        }

        try {
            $checkout = $this->sumup->checkoutStatus($existing);
        } catch (Throwable $e) {
            $this->logger->error('payment', 'Could not verify existing checkout while switching payment method, closing it out', [
                'order_id' => (int) $existing['id'], 'error' => $e->getMessage(),
            ]);
            $this->orders->transition((int) $existing['id'], 'pending', 'failed');
            return null;
        }
        if ($checkout['status'] === 'PAID') {
            $this->settle($existing);
            return '/paiement/retour/' . $existing['checkout_reference'];
        }

        $this->orders->transition((int) $existing['id'], 'pending', 'failed');
        return null;
    }
}
