<?php

declare(strict_types=1);

namespace App\Tests;

use App\Repository\OrderRepository;
use App\Support\Db;
use PHPUnit\Framework\TestCase;

/**
 * The set the Adhérents search filters "cours collectifs" on: who is
 * enrolled for one season, and nobody from another. Integration test against
 * the real dev DB, like the other repository tests.
 */
final class LessonEnrolledIdsTest extends TestCase
{
    private const int MEMBER = 900101;
    private const int OTHER_SEASON_MEMBER = 900102;
    private const int YEAR = 2091; // far from any real season, so real rows never interfere

    private OrderRepository $orders;
    private Db $db;

    protected function setUp(): void
    {
        $this->db = new Db(['host' => '127.0.0.1', 'port' => 3307, 'name' => 'membership', 'user' => 'membership', 'password' => 'membership']);
        $this->orders = new OrderRepository($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->pdo()->prepare('DELETE FROM lesson_enrollments WHERE bj_user_id IN (?, ?)')
            ->execute([self::MEMBER, self::OTHER_SEASON_MEMBER]);
    }

    public function testOnlyThatSeasonsEnrollmentsCount(): void
    {
        $this->orders->addLessonEnrollment(self::YEAR, self::MEMBER, 'Jean', 'DUPONT', 'jean@example.test', 1);
        $this->orders->addLessonEnrollment(self::YEAR - 1, self::OTHER_SEASON_MEMBER, 'Anne', 'MARTIN', 'anne@example.test', 2);

        self::assertSame([self::MEMBER => true], $this->orders->lessonEnrolledIds(self::YEAR));
        self::assertSame([self::OTHER_SEASON_MEMBER => true], $this->orders->lessonEnrolledIds(self::YEAR - 1));
    }

    public function testEnrolledTwiceStillCountsOnce(): void
    {
        $this->orders->addLessonEnrollment(self::YEAR, self::MEMBER, 'Jean', 'DUPONT', 'jean@example.test', 1);
        $this->orders->addLessonEnrollment(self::YEAR, self::MEMBER, 'Jean', 'DUPONT', 'jean@example.test', 3);

        self::assertSame([self::MEMBER => true], $this->orders->lessonEnrolledIds(self::YEAR));
    }
}
