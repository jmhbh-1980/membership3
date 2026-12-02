<?php

declare(strict_types=1);

namespace App\Tests;

use App\Repository\ApplicationRepository;
use App\Repository\AuditLogRepository;
use App\Repository\InstallmentPlanRepository;
use App\Repository\OrderRepository;
use App\Repository\ResidenceExceptionRepository;
use App\Service\AdminNotifier;
use App\Service\BalleJaune\BalleJauneClient;
use App\Service\BalleJaune\RoleResolver;
use App\Service\BalleJaune\SubscriptionResolver;
use App\Service\FulfillmentService;
use App\Service\InvoiceService;
use App\Service\JoinWelcome;
use App\Service\Mailer;
use App\Service\PricingService;
use App\Service\RenewalService;
use App\Support\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Installment 2+ of a couple plan must push both partners' end dates:
 * installment 1 set both to the next due date, so extending only the payer
 * made the partner lapse while the plan was still being paid.
 *
 * Pure: BJ is an in-memory stub, the plan a mock. The invoice step runs on an
 * unconstructed InvoiceService, fails, and is caught like any invoice error —
 * it is not what this covers.
 */
final class FulfillInstallmentCoupleTest extends TestCase
{
    /** @return array{0: FulfillmentService, 1: object} */
    private function service(array $renewalIntent): array
    {
        $logger = new Logger(sys_get_temp_dir() . '/fulfill_installment_test.log');
        $bj = new class ($logger) extends BalleJauneClient {
            public array $patches = [];
            public function __construct(Logger $logger)
            {
                parent::__construct('http://example.invalid', '', $logger);
            }
            public function get(string $path, array $query = []): array
            {
                return ['user' => ['subscription_paid_amount' => 100.0, 'subscription_notes' => 'older']];
            }
            public function patch(string $path, array $body): array
            {
                $this->patches[$path] = $body;
                return [];
            }
        };

        $plans = $this->createMock(InstallmentPlanRepository::class);
        $plans->method('findById')->willReturn([
            'id' => 3, 'installment_count' => 3, 'season_start_year' => 2026,
            'renewal_intent' => json_encode($renewalIntent),
            'schedule' => json_encode([
                ['number' => 2, 'amount' => 101.0, 'due_date' => '2026-11-15', 'extends_to' => '2026-12-15', 'status' => 'pending'],
                ['number' => 3, 'amount' => 101.0, 'due_date' => '2026-12-15', 'extends_to' => '2027-09-15', 'status' => 'pending'],
            ]),
        ]);

        $bare = fn (string $class) => (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $service = new FulfillmentService(
            $this->createMock(ApplicationRepository::class),
            $this->createMock(OrderRepository::class),
            $bj,
            $bare(SubscriptionResolver::class),
            $bare(RoleResolver::class),
            new PricingService(dirname(__DIR__, 2) . '/pricing_data'),
            $this->createMock(RenewalService::class),
            $this->createMock(Mailer::class),
            $logger,
            $bare(InvoiceService::class),
            $this->createMock(AuditLogRepository::class),
            $plans,
            $this->createMock(ResidenceExceptionRepository::class),
            $bare(JoinWelcome::class),
            $this->createMock(AdminNotifier::class),
        );
        return [$service, $bj];
    }

    private static function order(): array
    {
        return [
            'id' => 50, 'kind' => 'renewal', 'bj_user_id' => 11, 'email' => 'payer@example.invalid',
            'amount' => 101.01, 'installment_plan_id' => 3, 'installment_number' => 2,
            'meta' => '{}', 'residence' => 'garennois', 'pricing_residence' => 'garennois',
        ];
    }

    public function testACouplePlanExtendsBothPartnersAndSplitsTheAmount(): void
    {
        [$service, $bj] = $this->service(['subscriptionType' => 'heures-pleines', 'isCouple' => true, 'partnerBjUserId' => 22]);

        $service->fulfill(self::order());

        self::assertSame(['users/11', 'users/22'], array_keys($bj->patches));
        self::assertSame('2026-12-15', $bj->patches['users/11']['subscription_date_end']);
        self::assertSame('2026-12-15', $bj->patches['users/22']['subscription_date_end']);
        // 101.01 split like fulfillRenewal(): the share rounds up to 50.51,
        // the payer takes the remainder, and the two add up to the order.
        self::assertSame(150.5, $bj->patches['users/11']['subscription_paid_amount']);
        self::assertSame(150.51, $bj->patches['users/22']['subscription_paid_amount']);
        self::assertStringStartsWith('Versement 2/3', $bj->patches['users/22']['subscription_notes']);
    }

    public function testASinglePlanStillExtendsOnlyThePayer(): void
    {
        [$service, $bj] = $this->service(['subscriptionType' => 'heures-pleines', 'isCouple' => false, 'partnerBjUserId' => 0]);

        $service->fulfill(self::order());

        self::assertSame(['users/11'], array_keys($bj->patches));
        self::assertSame(201.01, $bj->patches['users/11']['subscription_paid_amount']);
    }
}
