<?php

declare(strict_types=1);

namespace App\Tests;

use App\Repository\AuditLogRepository;
use App\Repository\InstallmentPlanRepository;
use App\Repository\OrderRepository;
use App\Service\AdminNotifier;
use App\Service\FulfillmentService;
use App\Service\PaymentSettlementService;
use App\Service\SumUpService;
use App\Support\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests with mocked collaborators (OrderRepository/SumUpService/
 * FulfillmentService/AuditLogRepository aren't final, so createMock() works
 * without touching the real DB or SumUp/BJ — Logger is final, so a real
 * instance pointed at a throwaway file is used instead, matching
 * SettingsRepositoryTest's pattern.
 */
final class PaymentSettlementServiceTest extends TestCase
{
    private function service(OrderRepository $orders, SumUpService $sumup, FulfillmentService $fulfillment, ?AuditLogRepository $auditLog = null, ?AdminNotifier $notifier = null): PaymentSettlementService
    {
        return new PaymentSettlementService(
            $orders,
            $sumup,
            $fulfillment,
            new Logger(sys_get_temp_dir() . '/payment_settlement_test.log'),
            $auditLog ?? $this->createMock(AuditLogRepository::class),
            $this->createMock(InstallmentPlanRepository::class),
            $notifier ?? $this->createMock(AdminNotifier::class),
        );
    }

    public function testResumeIfOpenReturnsNullWhenNothingOpen(): void
    {
        $sumup = $this->createMock(SumUpService::class);
        $sumup->expects(self::never())->method('checkoutStatus');
        $service = $this->service($this->createMock(OrderRepository::class), $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->resumeIfOpen(null, 0.0));
    }

    public function testResumeIfOpenReturnsSumUpUrlWhenStillGenuinelyOpen(): void
    {
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->with($existing)->willReturn(['status' => 'PENDING', 'transactionCode' => null, 'url' => 'https://pay.sumup.com/abc']);
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::never())->method('transition');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertSame('https://pay.sumup.com/abc', $service->resumeIfOpen($existing, 169.0));
    }

    public function testResumeIfOpenTreatsSubCentFloatNoiseAsAMatch(): void
    {
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PENDING', 'transactionCode' => null, 'url' => 'https://pay.sumup.com/abc']);
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::never())->method('transition');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertSame('https://pay.sumup.com/abc', $service->resumeIfOpen($existing, 169.001));
    }

    public function testResumeIfOpenFallsBackToOurReturnPageWhenSumUpGivesNoUrl(): void
    {
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PENDING', 'transactionCode' => null, 'url' => null]);
        $service = $this->service($this->createMock(OrderRepository::class), $sumup, $this->createMock(FulfillmentService::class));

        self::assertSame('/paiement/retour/ref-42', $service->resumeIfOpen($existing, 169.0));
    }

    public function testResumeIfOpenClosesOutAFailedCheckoutAndAllowsAFreshOrder(): void
    {
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'FAILED', 'transactionCode' => null, 'url' => null]);
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::once())->method('transition')->with(42, 'pending', 'failed');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->resumeIfOpen($existing, 169.0));
    }

    public function testResumeIfOpenClosesOutAnUncheckableCheckoutRatherThanTrappingTheMember(): void
    {
        // A stale/expired checkout that SumUp itself now errors on looking up —
        // must not block a fresh attempt.
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willThrowException(new RuntimeException('Erreur SumUp (404).'));
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::once())->method('transition')->with(42, 'pending', 'failed');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->resumeIfOpen($existing, 169.0));
    }

    public function testResumeIfOpenSettlesAndRedirectsToConfirmationWhenAlreadyActuallyPaid(): void
    {
        // The exact incident this was built for: the hosted checkout page errored
        // back to the payer, but the underlying charge had actually succeeded.
        $existing = ['id' => 42, 'status' => 'pending', 'checkout_reference' => 'ref-42', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];
        $afterTransition = ['id' => 42, 'status' => 'paid', 'checkout_reference' => 'ref-42', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];

        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX1', 'url' => null]);

        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturnMap([
            [42, 'pending', 'paid', true],
            [42, 'paid', 'fulfilling', true],
        ]);
        $orders->method('findByReference')->with('ref-42')->willReturn($afterTransition);
        $orders->expects(self::atLeastOnce())->method('update');

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::once())->method('fulfill');

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->expects(self::once())->method('log')->with('system', 'order.fulfilled', 'order', '42', self::anything());

        $service = $this->service($orders, $sumup, $fulfillment, $auditLog);

        self::assertSame('/paiement/retour/ref-42', $service->resumeIfOpen($existing, 169.0));
    }

    public function testResumeIfOpenAbandonsAMismatchedAmountAndAllowsAFreshOrder(): void
    {
        // The exact incident this guards against: a member changes their
        // cart (a promo code, a different formula…) after opening a
        // checkout, then clicks "Payer" again — resuming the stale price
        // must never happen. Delegates to abandonForSwitch()'s same safety
        // check rather than blindly cancelling.
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PENDING', 'transactionCode' => null, 'url' => 'https://pay.sumup.com/abc']);
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::once())->method('transition')->with(42, 'pending', 'failed');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->resumeIfOpen($existing, 109.0));
    }

    public function testResumeIfOpenStillCapturesAMismatchedOrderIfItTurnsOutAlreadyPaid(): void
    {
        // Money safety: even though the cart has since changed, a payment
        // already captured on the old checkout must never be lost — it's
        // settled and fulfilled at its *original* amount, not silently
        // dropped just because today's cart total differs.
        $existing = ['id' => 42, 'status' => 'pending', 'checkout_reference' => 'ref-42', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];
        $afterTransition = ['id' => 42, 'status' => 'paid', 'checkout_reference' => 'ref-42', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];

        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX1', 'url' => null]);

        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturnMap([
            [42, 'pending', 'paid', true],
            [42, 'paid', 'fulfilling', true],
        ]);
        $orders->method('findByReference')->with('ref-42')->willReturn($afterTransition);
        $orders->expects(self::atLeastOnce())->method('update');

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::once())->method('fulfill');

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->expects(self::once())->method('log')->with('system', 'order.fulfilled', 'order', '42', self::anything());

        $service = $this->service($orders, $sumup, $fulfillment, $auditLog);

        self::assertSame('/paiement/retour/ref-42', $service->resumeIfOpen($existing, 109.0));
    }

    public function testSettleAuditsAFailedFulfillmentAttemptAndLeavesTheOrderRetryable(): void
    {
        $order = ['id' => 7, 'status' => 'pending', 'checkout_reference' => 'ref-7', 'meta' => '{}', 'kind' => 'join', 'amount' => 200.0];
        $afterTransition = $order + ['status' => 'paid'];

        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX7', 'url' => null]);

        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturnMap([
            [7, 'pending', 'paid', true],
            [7, 'paid', 'fulfilling', true],
            [7, 'fulfilling', 'paid', true],
        ]);
        $orders->method('findByReference')->with('ref-7')->willReturn($afterTransition);

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->method('fulfill')->willThrowException(new RuntimeException('BJ injoignable.'));

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->expects(self::once())->method('log')->with('system', 'order.fulfillment_failed', 'order', '7', self::anything());

        $service = $this->service($orders, $sumup, $fulfillment, $auditLog);
        $service->settle($order);
    }

    /** A paid order that won't fulfil: the club hears of it on the first failure, not on every retry. */
    public function testAFailedFulfillmentTellsTheClubOncePerOrder(): void
    {
        foreach (['{}' => 1, '{"fulfillmentFailureNotified":true}' => 0] as $meta => $expectedEmails) {
            $order = ['id' => 7, 'status' => 'pending', 'checkout_reference' => 'ref-7', 'meta' => $meta, 'kind' => 'join', 'amount' => 200.0];
            $sumup = $this->createMock(SumUpService::class);
            $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => null, 'url' => null]);

            $orders = $this->createMock(OrderRepository::class);
            $orders->method('transition')->willReturn(true);
            $orders->method('findByReference')->with('ref-7')->willReturn($order);
            $orders->expects(self::exactly($expectedEmails))->method('update')
                ->with(7, ['meta' => '{"fulfillmentFailureNotified":true}']);

            $fulfillment = $this->createMock(FulfillmentService::class);
            $fulfillment->method('fulfill')->willThrowException(new RuntimeException('BJ injoignable.'));

            $notifier = $this->createMock(AdminNotifier::class);
            $notifier->expects(self::exactly($expectedEmails))->method('fulfillmentFailed')->with($order, 'BJ injoignable.');

            $this->service($orders, $sumup, $fulfillment, null, $notifier)->settle($order);
        }
    }

    public function testSettleRecoversAnOrderPreviouslyMarkedFailedIfSumUpNowShowsPaid(): void
    {
        // The exact incident this guards against: a first card attempt was declined
        // and the order got marked 'failed', but SumUp's hosted checkout let the payer
        // retry with a different card on the *same* checkout, which then succeeded —
        // with only a pending→paid transition, that payment would never be picked back
        // up (Thibaud Zaban, order #4: declined, marked failed, paid on retry two
        // minutes later, order stuck at 'failed' with no fulfillment).
        $order = ['id' => 4, 'status' => 'failed', 'checkout_reference' => 'ref-4', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 458.0];
        $afterTransition = ['id' => 4, 'status' => 'paid', 'checkout_reference' => 'ref-4', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 458.0];

        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX4', 'url' => null]);

        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturnMap([
            [4, 'pending', 'paid', false], // not where it currently is — this leg fails
            [4, 'failed', 'paid', true],   // recovers from here instead
            [4, 'paid', 'fulfilling', true],
        ]);
        $orders->method('findByReference')->with('ref-4')->willReturn($afterTransition);
        $orders->expects(self::atLeastOnce())->method('update');

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::once())->method('fulfill');

        $service = $this->service($orders, $sumup, $fulfillment);
        $service->settle($order);
    }

    public function testAbandonForSwitchReturnsNullWhenNothingOpen(): void
    {
        $sumup = $this->createMock(SumUpService::class);
        $sumup->expects(self::never())->method('checkoutStatus');
        $service = $this->service($this->createMock(OrderRepository::class), $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->abandonForSwitch(null));
    }

    public function testAbandonForSwitchClosesOutAStillOpenCheckoutInsteadOfResumingIt(): void
    {
        // The exact bug this guards against: a member abandons an online
        // checkout, comes back and picks bank transfer instead — the old
        // checkout must not be silently resumed, overriding that choice.
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42'];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PENDING', 'transactionCode' => null, 'url' => 'https://pay.sumup.com/abc']);
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::once())->method('transition')->with(42, 'pending', 'failed');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->abandonForSwitch($existing));
    }

    public function testAbandonForSwitchClosesOutAFailedCheckoutTheSameWay(): void
    {
        $existing = ['id' => 42, 'checkout_reference' => 'ref-42'];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'FAILED', 'transactionCode' => null, 'url' => null]);
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::once())->method('transition')->with(42, 'pending', 'failed');
        $service = $this->service($orders, $sumup, $this->createMock(FulfillmentService::class));

        self::assertNull($service->abandonForSwitch($existing));
    }

    public function testAbandonForSwitchStillHonorsAnAlreadyPaidCheckout(): void
    {
        // If the abandoned checkout actually succeeded in the background,
        // switching methods doesn't apply — they already paid.
        $existing = ['id' => 42, 'status' => 'pending', 'checkout_reference' => 'ref-42', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];
        $afterTransition = ['id' => 42, 'status' => 'paid', 'checkout_reference' => 'ref-42', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];

        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX1', 'url' => null]);

        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturnMap([
            [42, 'pending', 'paid', true],
            [42, 'paid', 'fulfilling', true],
        ]);
        $orders->method('findByReference')->with('ref-42')->willReturn($afterTransition);

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::once())->method('fulfill');

        $service = $this->service($orders, $sumup, $fulfillment);

        self::assertSame('/paiement/retour/ref-42', $service->abandonForSwitch($existing));
    }

    public function testConfirmBankTransferFulfillsWithoutTouchingSumUp(): void
    {
        $order = ['id' => 9, 'status' => 'awaiting_bank_transfer', 'checkout_reference' => 'ref-9', 'meta' => '{}', 'kind' => 'join', 'amount' => 210.0];
        $afterTransition = $order + ['status' => 'paid'];

        $sumup = $this->createMock(SumUpService::class);
        $sumup->expects(self::never())->method('checkoutStatus');

        // Two distinct update() calls happen (confirmed_at, then fulfilled) —
        // capture both rather than constraining the mock to a single call.
        $updateCalls = [];
        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturnMap([
            [9, 'awaiting_bank_transfer', 'paid', true],
            [9, 'paid', 'fulfilling', true],
        ]);
        $orders->method('update')->willReturnCallback(function (int $id, array $fields) use (&$updateCalls): void {
            $updateCalls[] = [$id, $fields];
        });
        $orders->method('findByReference')->with('ref-9')->willReturn($afterTransition);

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::once())->method('fulfill');

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->expects(self::once())->method('log')->with('system', 'order.fulfilled', 'order', '9', self::anything());

        $service = $this->service($orders, $sumup, $fulfillment, $auditLog);

        self::assertTrue($service->confirmBankTransfer($order));
        self::assertCount(2, $updateCalls);
        self::assertSame([9, 'bank_transfer_confirmed_at'], [$updateCalls[0][0], array_key_first($updateCalls[0][1])]);
        self::assertSame('fulfilled', $updateCalls[1][1]['status']);
    }

    public function testConfirmBankTransferReturnsFalseWhenOrderIsNoLongerAwaitingConfirmation(): void
    {
        // Guards a stale/double submit of the admin form — e.g. already confirmed once.
        $order = ['id' => 9, 'status' => 'awaiting_bank_transfer', 'checkout_reference' => 'ref-9', 'meta' => '{}', 'kind' => 'join', 'amount' => 210.0];

        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->with(9, 'awaiting_bank_transfer', 'paid')->willReturn(false);
        $orders->expects(self::never())->method('update');

        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::never())->method('fulfill');

        $service = $this->service($orders, $this->createMock(SumUpService::class), $fulfillment);

        self::assertFalse($service->confirmBankTransfer($order));
    }
    public function testAPaymentOnAnOrderCanceledBeforeFulfillmentAlertsTheClubOnce(): void
    {
        // An admin canceled a pending order, the member paid the still-open
        // checkout anyway: nothing may be fulfilled, but the money must not
        // vanish silently either.
        $order = ['id' => 7, 'status' => 'canceled', 'fulfilled_at' => null, 'checkout_reference' => 'ref-7', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX7', 'url' => null]);
        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturn(false);
        $orders->method('findById')->with(7)->willReturn($order);
        $orders->expects(self::once())->method('update')->with(7, self::callback(
            fn (array $f) => (json_decode($f['meta'], true)['paidAfterClose'] ?? false) === true,
        ));
        $fulfillment = $this->createMock(FulfillmentService::class);
        $fulfillment->expects(self::never())->method('fulfill');
        $notifier = $this->createMock(AdminNotifier::class);
        $notifier->expects(self::once())->method('paidAfterClose');

        $this->service($orders, $sumup, $fulfillment, null, $notifier)->settle($order);
    }

    public function testAPaymentOnAClosedOrderIsOnlyAlertedOnce(): void
    {
        $order = ['id' => 7, 'status' => 'canceled', 'fulfilled_at' => null, 'checkout_reference' => 'ref-7', 'meta' => '{"paidAfterClose":true}', 'kind' => 'renewal', 'amount' => 169.0];
        $sumup = $this->createMock(SumUpService::class);
        $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX7', 'url' => null]);
        $orders = $this->createMock(OrderRepository::class);
        $orders->method('transition')->willReturn(false);
        $orders->method('findById')->willReturn($order);
        $orders->expects(self::never())->method('update');
        $notifier = $this->createMock(AdminNotifier::class);
        $notifier->expects(self::never())->method('paidAfterClose');

        $this->service($orders, $sumup, $this->createMock(FulfillmentService::class), null, $notifier)->settle($order);
    }

    public function testARefundedOrFulfilledThenCanceledOrderRaisesNoAlert(): void
    {
        // These were paid and fulfilled normally; SumUp still says PAID for them.
        foreach ([
            ['status' => 'refunded', 'fulfilled_at' => '2026-10-01 10:00:00'],
            ['status' => 'processed', 'fulfilled_at' => '2026-10-01 10:00:00'],
            ['status' => 'canceled', 'fulfilled_at' => '2026-10-01 10:00:00'],
        ] as $state) {
            $order = $state + ['id' => 8, 'checkout_reference' => 'ref-8', 'meta' => '{}', 'kind' => 'renewal', 'amount' => 169.0];
            $sumup = $this->createMock(SumUpService::class);
            $sumup->method('checkoutStatus')->willReturn(['status' => 'PAID', 'transactionCode' => 'TX8', 'url' => null]);
            $orders = $this->createMock(OrderRepository::class);
            $orders->method('transition')->willReturn(false);
            $orders->method('findById')->willReturn($order);
            $notifier = $this->createMock(AdminNotifier::class);
            $notifier->expects(self::never())->method('paidAfterClose');
            $fulfillment = $this->createMock(FulfillmentService::class);
            $fulfillment->expects(self::never())->method('fulfill');

            $this->service($orders, $sumup, $fulfillment, null, $notifier)->settle($order);
        }
    }
}
