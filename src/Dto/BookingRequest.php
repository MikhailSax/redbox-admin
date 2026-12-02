<?php

namespace App\Dto;

use App\Entity\Booking;
use App\Entity\ProductSide;
use App\Entity\User;
use App\Enum\BookingKind;
use App\Enum\BookingMode;
use App\Service\MonthCalendar;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Data of the "new booking" form; turned into a Booking by BookingManager::hold().
 *
 * Whole sides (static) are booked from any day for whole months ($startDate + $months: 15 January for a month is
 * 15 January – 14 February), one month at least; airtime by days ($startDate … $endDate), two weeks at least.
 * Both may also be booked by calendar month (media plans): $startMonth + $months, $startDate left empty.
 * The mode is the chosen side's: a structure may have a screen on one side and a static poster on another,
 * so the form sends both sets of fields and only the side's set counts.
 */
final class BookingRequest
{
    /** Longest airtime booking by days */
    public const MAX_DAYS = 366;

    #[Assert\NotNull(message: 'Выберите сторону')]
    public ?ProductSide $side = null;

    /** "YYYY-MM" */
    public ?string $startMonth = null;

    public ?int $months = 1;

    /** First day: airtime by days, a whole side from any day */
    public ?\DateTimeImmutable $startDate = null;

    /** Last day (inclusive), airtime by days */
    public ?\DateTimeImmutable $endDate = null;

    /** Slots of the screen's block; airtime (video) sides only */
    public ?int $slots = 1;

    /** Seconds of each slot: the whole slot, or 5 of a 10-second slot; null = the whole slot */
    public ?int $slotSeconds = null;

    /** Whose the booking is; a side is never taken for nobody (see validateClient()) */
    public ?User $client = null;

    /** "Новый клиент" typed in the form instead of picking one: the controller makes the card (ClientCards) */
    public ?string $newClient = null;

    /** Contact person of this booking; the one from the client card when left empty */
    #[Assert\Length(max: 255)]
    public ?string $clientName = null;

    /** Contact phone of this booking; the client card's phone when left empty */
    #[Assert\Length(max: 50)]
    public ?string $clientPhone = null;

    public ?string $comment = null;

    /** Commercial (sold for money), social advertising, a certificate or a bonus */
    #[Assert\NotNull(message: 'Выберите, как размещается бронь')]
    public ?BookingKind $kind = BookingKind::Commercial;

    /** The certificate's sum, rubles; required for a certificate, ignored otherwise */
    public ?float $certificateAmount = null;

    /** What the booking is sold for, rubles with kopecks for the whole period; may be set later in the bookings list */
    #[Assert\PositiveOrZero(message: 'Сумма не может быть меньше нуля')]
    public ?float $soldPrice = null;

    /**
     * One-off services sold with the booking (layouts, printing, mounting); more may be added in the bookings list.
     *
     * @var list<ServiceLineInput>
     */
    #[Assert\Valid]
    public array $services = [];

    /**
     * The form of a booking being changed, filled with what it is now. Both sets of period fields are filled,
     * so switching to a side sold the other way still starts from the booking's own days.
     */
    public static function fromBooking(Booking $booking): self
    {
        $request = new self();
        $request->side = $booking->getSide();
        $request->startDate = $booking->getStartDate();
        $request->endDate = $booking->getEndDate();
        $request->startMonth = $booking->getStartDate()->format('Y-m');
        $request->months = min(12, max(1, $booking->getMonthCount()));
        $request->slots = $booking->getSlots() ?? 1;
        $request->slotSeconds = $booking->getSlotSeconds();
        $request->client = $booking->getClient();
        $request->clientName = $booking->getClientName();
        $request->clientPhone = '—' !== $booking->getClientPhone() ? $booking->getClientPhone() : null;
        $request->comment = $booking->getComment();
        $request->soldPrice = $booking->getSoldPrice();
        $request->kind = $booking->getKind();
        $request->certificateAmount = $booking->getCertificateAmount();

        return $request;
    }

    /** What goes into the booking: the typed-in contact, or the contact person of the client card */
    public function contactName(): string
    {
        return trim((string) $this->clientName) ?: (string) ($this->client?->getName() ?: $this->client?->getClientTitle());
    }

    /** The typed-in phone, the client card's phone, or a dash when neither is known */
    public function contactPhone(): string
    {
        return trim((string) $this->clientPhone) ?: (string) $this->client?->getPhone() ?: '—';
    }

    public function isAirtime(): bool
    {
        return $this->side?->isAirtime() ?? false;
    }

    public function isByDays(): bool
    {
        return $this->isAirtime() && null !== $this->startDate;
    }

    /** The first day is a chosen day (not the 1st of $startMonth): it can't be in the past unless back-dated */
    public function startsOnChosenDay(): bool
    {
        return null !== $this->startDate;
    }

    /**
     * The booked days: the given dates, or the whole months.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public function period(): array
    {
        if ($this->isByDays()) {
            return [$this->startDate->setTime(0, 0), ($this->endDate ?? $this->startDate)->setTime(0, 0)];
        }

        $start = null !== $this->startDate ? $this->startDate->setTime(0, 0) : MonthCalendar::parse((string) $this->startMonth);

        return [$start, MonthCalendar::monthsEnd($start, max(1, (int) $this->months))];
    }

    /** Same rule as media plans and payments: an account that hasn't confirmed its e-mail isn't a client yet */
    #[Assert\Callback]
    public function validateClient(ExecutionContextInterface $context): void
    {
        if (null === $this->client && '' === trim((string) $this->newClient)) {
            $context->buildViolation('Выберите клиента или впишите нового')->atPath('client')->addViolation();
        }
        if (null !== $this->client && !$this->client->isEmailVerified()) {
            $context->buildViolation(User::UNVERIFIED_MESSAGE)->atPath('client')->addViolation();
        }
    }

    /** A certificate is placed against its sum: it has to be typed in */
    #[Assert\Callback]
    public function validateKind(ExecutionContextInterface $context): void
    {
        if (BookingKind::Certificate === $this->kind && (null === $this->certificateAmount || $this->certificateAmount <= 0)) {
            $context->buildViolation('Укажите сумму сертификата')->atPath('certificateAmount')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validatePeriod(ExecutionContextInterface $context): void
    {
        if ($this->isAirtime() && (null === $this->slots || $this->slots < 1 || $this->slots > $this->side->getSlotCount())) {
            $context->buildViolation(\sprintf('Слотов — от 1 до %d', $this->side->getSlotCount()))->atPath('slots')->addViolation();
        }
        if ($this->isAirtime() && null !== $this->slotSeconds && !\in_array($this->slotSeconds, $this->side->getSlotSecondsChoices(), true)) {
            $context->buildViolation(\sprintf('Слот этой стороны — %d сек: можно взять %s сек', $this->side->getSlotSeconds(), implode(' или ', $this->side->getSlotSecondsChoices())))->atPath('slotSeconds')->addViolation();
        }

        if ($this->isAirtime() && ($this->isByDays() || null === $this->startMonth)) {
            if (null === $this->startDate) {
                $context->buildViolation('Укажите первый день')->atPath('startDate')->addViolation();
            } elseif (null === $this->endDate) {
                $context->buildViolation('Укажите последний день')->atPath('endDate')->addViolation();
            } elseif ($this->endDate < $this->startDate) {
                $context->buildViolation('Последний день не может быть раньше первого')->atPath('endDate')->addViolation();
            } elseif (MonthCalendar::days($this->startDate, $this->endDate) < BookingMode::MIN_DAYS) {
                $context->buildViolation(\sprintf('Минимальное размещение — %d дней', BookingMode::MIN_DAYS))->atPath('endDate')->addViolation();
            } elseif (MonthCalendar::days($this->startDate, $this->endDate) > self::MAX_DAYS) {
                $context->buildViolation(\sprintf('Не больше %d дней за одну бронь', self::MAX_DAYS))->atPath('endDate')->addViolation();
            }

            return;
        }

        // a whole side: from any day (the form) or from the 1st of a month (media plans)
        if (null === $this->startDate && (null === $this->startMonth || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->startMonth))) {
            $context->buildViolation('Укажите первый день')->atPath('startDate')->addViolation();
        }
        if (null === $this->months || $this->months < 1 || $this->months > 12) {
            $context->buildViolation('Срок — от 1 до 12 месяцев: статика размещается минимум на месяц')->atPath('months')->addViolation();
        }
    }
}
