<?php

namespace App\Tests\Service;

use App\Service\MonthCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MonthCalendarTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function placements(): iterable
    {
        yield 'from the 1st: whole calendar months' => ['2026-09-01', 1, '2026-09-30'];
        yield 'from the 1st for three months' => ['2026-11-01', 3, '2027-01-31'];
        yield 'from the 15th: to the 14th' => ['2026-01-15', 1, '2026-02-14'];
        yield 'over the new year' => ['2026-12-20', 2, '2027-02-19'];
        yield 'from the 31st: February ends on its last day' => ['2026-01-31', 1, '2026-02-28'];
        yield 'from the 30th in a leap year' => ['2028-01-30', 1, '2028-02-29'];
        yield 'from the 2nd: to the 1st' => ['2026-03-02', 1, '2026-04-01'];
    }

    #[DataProvider('placements')]
    public function testMonthsEndAndCount(string $start, int $months, string $end): void
    {
        $from = new \DateTimeImmutable($start);
        self::assertSame($end, MonthCalendar::monthsEnd($from, $months)->format('Y-m-d'));
        self::assertSame($months, MonthCalendar::monthCount($from, new \DateTimeImmutable($end)));
    }

    public function testShorterThanAMonthCountsNoMonths(): void
    {
        self::assertSame(0, MonthCalendar::monthCount(new \DateTimeImmutable('2026-01-15'), new \DateTimeImmutable('2026-02-13')));
        self::assertSame(1, MonthCalendar::monthCount(new \DateTimeImmutable('2026-01-15'), new \DateTimeImmutable('2026-03-13')));
    }
}
