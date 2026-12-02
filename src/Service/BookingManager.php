<?php

namespace App\Service;

use App\Dto\BookingRequest;
use App\Dto\ServiceLineInput;
use App\Entity\Booking;
use App\Entity\BookingServiceLine;
use App\Entity\Product;
use App\Entity\ProductSide;
use App\Entity\User;
use App\Enum\BookingKind;
use App\Enum\BookingMode;
use App\Enum\BookingStatus;
use App\Repository\BookingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Booking rules:
 *  - every booking is made for a client card (BookingRequest::$client): that's who the side is taken by;
 *  - the side's type decides (sides of one structure may differ: a screen and a static poster);
 *  - whole sides (static): booked from any day for whole months (15 January – 14 February), one month at least,
 *    one active booking at a time;
 *  - airtime sides (video): sold by days; the screen's block has a number of slots (ProductSide::$slotCount,
 *    12 by default) and a booking takes one or more of them on every day, each whole or in part (5 seconds of
 *    a 10-second slot, the other 5 go to another client). The load is counted in seconds of the block:
 *    a slot is taken when all its time is, the screen when the whole block is;
 *  - nothing is placed for less than two weeks (BookingMode::MIN_DAYS);
 *  - a new booking is a hold that blocks the slot for 24 hours; holds not confirmed by then stop
 *    blocking at the deadline and are marked Expired by the scheduled cleanup;
 *  - a confirmed booking keeps the side whether it's paid or not (post-paying clients pay later):
 *    payment is a mark of its own (markPaid() / markUnpaid()).
 */
class BookingManager
{
    public const HOLD_TTL = '+24 hours';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BookingRepository $bookings,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Creates a 24h hold if the side is free for the whole period. $backdate lets the period start in the past
     * (a manager entering a placement afterwards); otherwise days are booked from today on.
     *
     * @throws BookingException when the side or the airtime is already taken
     */
    public function hold(BookingRequest $request, ?User $createdBy = null, bool $backdate = false): Booking
    {
        $side = $request->side;
        if (null === $request->client) {
            throw new BookingException('Выберите клиента — бронь закрепляется за карточкой клиента.');
        }
        if (!$side->isWorking()) {
            throw new BookingException(\sprintf('Не работает: %s — новые брони на эту сторону не принимаются.', $side->getNotWorkingLabel()));
        }
        [$start, $end] = $request->period();
        $slots = $this->isAirtime($side) ? $request->slots : null;
        $seconds = null !== $slots ? $side->secondsPerSlot($request->slotSeconds) : null;
        if ($this->isAirtime($side) && (null === $slots || $slots < 1 || $slots > $side->getSlotCount())) {
            // e.g. a media plan item added before the side became a screen: without slots it would take the whole block
            throw new BookingException(\sprintf('Сторона %s продаётся эфиром — укажите число слотов: от 1 до %d.', $side->getName(), $side->getSlotCount()));
        }
        if (MonthCalendar::days($start, $end) < BookingMode::MIN_DAYS) {
            throw new BookingException(\sprintf('Минимальное размещение — %d дней.', BookingMode::MIN_DAYS));
        }
        if (!$this->isAirtime($side) && MonthCalendar::monthCount($start, $end) < 1) {
            throw new BookingException('Статика размещается минимум на 1 месяц.');
        }

        // Serialises bookings of the same side, so two managers can't take the last slot at once.
        $lock = $this->lockFactory->createLock('booking-side-'.$side->getId(), 30);
        $lock->acquire(true);

        try {
            $now = $this->clock->now();
            if (!$backdate && $request->startsOnChosenDay() && $start < $now->setTime(0, 0)) {
                throw new BookingException('Первый день брони уже прошёл — выберите сегодня или позже.');
            }
            $this->assertAvailable($side, $start, $end, $slots, $seconds, $now);

            $booking = new Booking($side, $start, $end, $slots, $request->client, $request->contactName(), $request->contactPhone(), $request->comment, $createdBy, $seconds);
            $booking->setSoldPrice($request->soldPrice);
            $booking->changeKind($request->kind ?? BookingKind::Commercial, $request->certificateAmount);
            foreach ($request->services as $service) {
                $booking->addServiceLine(self::serviceLine($service));
            }
            $booking->hold($now->modify(self::HOLD_TTL));

            $this->entityManager->persist($booking);
            $this->entityManager->flush();

            return $booking;
        } finally {
            $lock->release();
        }
    }

    /**
     * Changes a booking in force: the client and the contact, the comment, the price, and the side (of the same
     * structure), the period or the slots — those only while the new ones are free (the booking's own days don't count).
     * The status, the hold's deadline, the payment mark and the services stay as they are.
     * $backdate lets the period be moved into the past, as in hold().
     *
     * @throws BookingException
     */
    public function update(Booking $booking, BookingRequest $request, bool $backdate = false): void
    {
        $now = $this->clock->now();
        $this->assertHoldLive($booking, $now);
        if (!$booking->isActiveAt($now)) {
            throw new BookingException('Эта бронь уже не действует — её не изменить. Создайте новую.');
        }
        if (null === $request->client) {
            throw new BookingException('Выберите клиента — бронь закрепляется за карточкой клиента.');
        }

        $side = $request->side;
        if ($side->getProduct() !== $booking->getProduct()) {
            throw new BookingException('Сторону можно выбрать только у той же конструкции.');
        }
        if ($side !== $booking->getSide() && !$side->isWorking()) {
            throw new BookingException(\sprintf('Не работает: %s — новые брони на эту сторону не принимаются.', $side->getNotWorkingLabel()));
        }
        [$start, $end] = $request->period();
        $slots = $this->isAirtime($side) ? $request->slots : null;
        $seconds = null !== $slots ? $side->secondsPerSlot($request->slotSeconds) : null;
        if ($this->isAirtime($side) && (null === $slots || $slots < 1 || $slots > $side->getSlotCount())) {
            throw new BookingException(\sprintf('Сторона %s продаётся эфиром — укажите число слотов: от 1 до %d.', $side->getName(), $side->getSlotCount()));
        }
        if (MonthCalendar::days($start, $end) < BookingMode::MIN_DAYS) {
            throw new BookingException(\sprintf('Минимальное размещение — %d дней.', BookingMode::MIN_DAYS));
        }
        if (!$this->isAirtime($side) && MonthCalendar::monthCount($start, $end) < 1) {
            throw new BookingException('Статика размещается минимум на 1 месяц.');
        }
        // a running booking keeps its first day; a moved one can't start in the past
        if (!$backdate && $request->startsOnChosenDay() && $start->format('Y-m-d') !== $booking->getStartDate()->format('Y-m-d') && $start < $now->setTime(0, 0)) {
            throw new BookingException('Первый день брони уже прошёл — выберите сегодня или позже.');
        }

        $lock = $this->lockFactory->createLock('booking-side-'.$side->getId(), 30);
        $lock->acquire(true);

        try {
            $this->assertAvailable($side, $start, $end, $slots, $seconds, $now, $booking);
            $booking->reschedule($side, $start, $end, $slots, $seconds);
            $booking->changeClient($request->client, $request->contactName(), $request->contactPhone(), '' !== trim((string) $request->comment) ? trim((string) $request->comment) : null);
            $booking->setSoldPrice($request->soldPrice);
            $booking->changeKind($request->kind ?? BookingKind::Commercial, $request->certificateAmount);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
    }

    /**
     * The hold becomes the client's for good, paid or not (post-paying clients pay later).
     *
     * @throws BookingException
     */
    public function confirm(Booking $booking): void
    {
        $now = $this->clock->now();
        $this->assertHoldLive($booking, $now);
        if (BookingStatus::Hold !== $booking->getStatus()) {
            throw new BookingException('Подтвердить можно только бронь, которая ждёт подтверждения.');
        }

        $booking->confirm($now);
        $this->entityManager->flush();
    }

    /**
     * Marks the booking paid; a hold paid for is confirmed at the same time. The payments of its schedule
     * still waiting are marked paid too: the client has paid for the whole booking.
     *
     * @throws BookingException
     */
    public function markPaid(Booking $booking): void
    {
        $now = $this->clock->now();
        $this->assertHoldLive($booking, $now);
        if (!$booking->isActiveAt($now)) {
            throw new BookingException('Эта бронь уже не действует.');
        }
        if ($booking->isPaid()) {
            throw new BookingException('Бронь уже отмечена оплаченной.');
        }

        $booking->markPaid($now);
        foreach ($booking->getPayments() as $payment) {
            if (!$payment->isPaid()) {
                $payment->markPaid($now);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * Takes the payment mark back (marked by mistake); the booking stays confirmed.
     *
     * @throws BookingException
     */
    public function markUnpaid(Booking $booking): void
    {
        if (!$booking->isPaid()) {
            throw new BookingException('Бронь и так не оплачена.');
        }

        $booking->markUnpaid();
        $this->entityManager->flush();
    }

    /**
     * @throws BookingException
     */
    /** Name, unit and prices are copied: the booking keeps its numbers if the catalog changes */
    private static function serviceLine(ServiceLineInput $input): BookingServiceLine
    {
        return new BookingServiceLine(trim((string) $input->name), (string) $input->unit, (string) $input->quantity, (string) $input->unitPrice, $input->service?->getCostPrice(), $input->service);
    }

    private function assertHoldLive(Booking $booking, \DateTimeImmutable $now): void
    {
        if ($booking->isHoldOverdue($now)) {
            throw new BookingException('Срок брони истёк — место могли занять. Создайте новую бронь.');
        }
    }

    /**
     * @throws BookingException
     */
    public function cancel(Booking $booking): void
    {
        if (!$booking->isActiveAt($this->clock->now())) {
            throw new BookingException('Эта бронь уже не действует.');
        }

        $booking->cancel();
        $this->entityManager->flush();
    }

    /**
     * Marks unconfirmed holds past their deadline as Expired. Run every few minutes by the scheduler.
     *
     * @return int number of expired holds
     */
    public function expireOverdueHolds(): int
    {
        $overdue = $this->bookings->findOverdueHolds($this->clock->now());
        foreach ($overdue as $booking) {
            $booking->expire();
        }
        $this->entityManager->flush();

        return \count($overdue);
    }

    /**
     * Occupancy of each side of the product per column (a month or a day of the grid).
     * "used" is the seconds of the block taken on the busiest day of the column.
     *
     * @param array<string, array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $columns key => [first day, last day]
     *
     * @return array<int, array<string, array{bookings: list<Booking>, used: int}>> [sideId][column key]
     */
    public function occupancy(Product $product, array $columns): array
    {
        $grid = [];
        foreach ($product->getSides() as $side) {
            foreach ($columns as $key => $period) {
                $grid[$side->getId()][$key] = ['bookings' => [], 'used' => 0];
            }
        }
        if ([] === $columns) {
            return $grid;
        }

        $first = reset($columns)[0];
        $last = end($columns)[1];
        $active = $this->bookings->findActiveForProduct($product, $first, $last, $this->clock->now());
        foreach ($product->getSides() as $side) {
            $sideBookings = array_values(array_filter($active, static fn (Booking $b) => $b->getSide() === $side));
            foreach ($columns as $key => [$from, $to]) {
                $inColumn = array_values(array_filter($sideBookings, static fn (Booking $b) => $b->overlaps($from, $to)));
                $grid[$side->getId()][$key] = ['bookings' => $inColumn, 'used' => self::peak($inColumn, $from, $to)['used']];
            }
        }

        return $grid;
    }

    /**
     * The busiest day of [$from, $to]: seconds of the block taken by $bookings on it
     * (a whole-side booking takes the whole block).
     *
     * @param list<Booking> $bookings
     *
     * @return array{day: \DateTimeImmutable, used: int}
     */
    public static function peak(array $bookings, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $peak = ['day' => $from, 'used' => 0];
        foreach (self::load($bookings, $from, $to) as $day => $used) {
            if ($used > $peak['used']) {
                $peak = ['day' => new \DateTimeImmutable($day), 'used' => $used];
            }
        }

        return $peak;
    }

    /**
     * Periods within [$from, $to] when the side's whole block is taken: what a client sees as "busy".
     *
     * @param list<Booking> $bookings active bookings of the side
     *
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> [first day, last day]
     */
    public static function fullPeriods(ProductSide $side, array $bookings, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $periods = [];
        $start = null;
        foreach (self::load($bookings, $from, $to) as $day => $used) {
            $day = new \DateTimeImmutable($day);
            if ($used >= $side->getBlockSeconds()) {
                $start ??= $day;
            } elseif (null !== $start) {
                $periods[] = [$start, $day->modify('-1 day')];
                $start = null;
            }
        }

        // the load drops back to 0 the day after the last booking (clipped to $to), which closes every period
        return $periods;
    }

    /**
     * Seconds of the block taken from each day on where the load changes: +seconds on the first day,
     * -seconds the day after the last one.
     *
     * @param list<Booking> $bookings
     *
     * @return array<string, int> "Y-m-d" => seconds taken from that day on, in date order
     */
    private static function load(array $bookings, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $changes = [];
        foreach ($bookings as $booking) {
            $slots = $booking->getSide()->secondsTakenBy($booking);
            $start = max($booking->getStartDate(), $from)->format('Y-m-d');
            $end = min($booking->getEndDate(), $to)->modify('+1 day')->format('Y-m-d');
            if ($start < $end) {
                $changes[$start] = ($changes[$start] ?? 0) + $slots;
                $changes[$end] = ($changes[$end] ?? 0) - $slots;
            }
        }
        ksort($changes);

        $load = [];
        $used = 0;
        foreach ($changes as $day => $change) {
            $load[$day] = $used += $change;
        }

        return $load;
    }

    /**
     * Why the side can't be booked for the days [$start, $end] right now, or null when it can.
     * A read-only check (no lock): the real booking re-checks under the lock.
     */
    public function availabilityProblem(ProductSide $side, \DateTimeImmutable $start, \DateTimeImmutable $end, ?int $slots, ?int $slotSeconds = null): ?string
    {
        try {
            $airtime = $this->isAirtime($side);
            $this->assertAvailable($side, $start, $end, $airtime ? max(1, (int) $slots) : null, $airtime ? $side->secondsPerSlot($slotSeconds) : null, $this->clock->now());

            return null;
        } catch (BookingException $e) {
            return $e->getMessage();
        }
    }

    /**
     * The client takes another number of slots on the same days; more of them only while they are free.
     *
     * @throws BookingException
     */
    /** The final price of the booking; null clears it. Kept on cancelled and expired bookings too: it is history */
    public function setSoldPrice(Booking $booking, ?float $price): void
    {
        if (null !== $price && $price < 0) {
            throw new BookingException('Сумма продажи не может быть меньше нуля.');
        }
        if (null !== $price && !$booking->getKind()->isSold()) {
            throw new BookingException(\sprintf('Бронь размещена как «%s» — она не продаётся за деньги. Поменяйте вид брони в «Изменить».', $booking->getKind()->label()));
        }

        $booking->setSoldPrice($price);
        $this->entityManager->flush();
    }

    /**
     * A one-off service (layout, printing, mounting…) sold with a booking in force.
     *
     * @throws BookingException
     */
    public function addService(Booking $booking, ServiceLineInput $input): BookingServiceLine
    {
        if (!$booking->isActiveAt($this->clock->now())) {
            throw new BookingException('Эта бронь уже не действует — услуги к ней не добавляются.');
        }

        $line = self::serviceLine($input);
        $booking->addServiceLine($line);
        $this->entityManager->persist($line);
        $this->entityManager->flush();

        return $line;
    }

    public function removeService(Booking $booking, BookingServiceLine $line): void
    {
        $booking->removeServiceLine($line);
        $this->entityManager->flush();
    }

    public function changeSlots(Booking $booking, int $slots): void
    {
        $side = $booking->getSide();
        $now = $this->clock->now();
        if (!$booking->isActiveAt($now)) {
            throw new BookingException('Эта бронь уже не действует.');
        }
        if (null === $booking->getSlots() || !$this->isAirtime($side)) {
            throw new BookingException(\sprintf('Сторона %s бронируется целиком — слотов у брони нет.', $side->getName()));
        }
        if ($slots < 1 || $slots > $side->getSlotCount()) {
            throw new BookingException(\sprintf('Слотов — от 1 до %d.', $side->getSlotCount()));
        }

        $lock = $this->lockFactory->createLock('booking-side-'.$side->getId(), 30);
        $lock->acquire(true);

        try {
            $this->assertAvailable($side, $booking->getStartDate(), $booking->getEndDate(), $slots, $booking->getSlotSeconds(), $now, $booking);
            $booking->changeSlots($slots);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
    }

    public function isAirtime(ProductSide $side): bool
    {
        return $side->isAirtime();
    }

    /**
     * @param Booking|null $except a booking being changed: its own airtime doesn't stand in its way
     *
     * @throws BookingException
     */
    private function assertAvailable(ProductSide $side, \DateTimeImmutable $start, \DateTimeImmutable $end, ?int $slots, ?int $slotSeconds, \DateTimeImmutable $now, ?Booking $except = null): void
    {
        $existing = array_values(array_filter($this->bookings->findActiveOverlapping($side, $start, $end, $now), static fn (Booking $b) => $b !== $except));

        if (null === $slots) {
            if ([] !== $existing) {
                $taken = $existing[0];
                throw new BookingException(\sprintf('Сторона %s уже забронирована: %s (%s).', $side->getName(), MonthCalendar::periodLabel($taken->getStartDate(), $taken->getEndDate()), $taken->getClientTitle()));
            }

            return;
        }

        // Every day of the period must have room for the airtime; checking the busiest one is enough.
        // A whole-side booking on an airtime side (e.g. type switched later) takes the whole block.
        $peak = self::peak($existing, $start, $end);
        $needed = $side->airtimeSeconds($slots, $slotSeconds);
        if ($peak['used'] + $needed > $side->getBlockSeconds()) {
            $free = max(0, $side->getBlockSeconds() - $peak['used']);
            throw new BookingException(\sprintf(
                'На %s у стороны %s свободно слотов: %s из %d, а нужно %s (свободно %d из %d сек эфира).',
                MonthCalendar::periodLabel($peak['day'], $peak['day']), $side->getName(),
                BookingMode::slotsLabel($free, $side->getSlotSeconds()), $side->getSlotCount(),
                BookingMode::slotsLabel($needed, $side->getSlotSeconds()), $free, $side->getBlockSeconds(),
            ));
        }
    }
}
