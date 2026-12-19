<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use Analog\Analog;
use Galette\Access\AccessControl;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences as CorePreferences;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Events\GaletteEvent;
use Galette\Util\Currency;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Repository\Rents;
use GaletteObjectsLend\Repository\Locations;
use League\Event\EventDispatcher;
use Throwable;
use Safe\DateTimeImmutable;

/**
 * Lends: take and give back
 *
 * This is the only place where rents are closed and opened, and where
 * the object current rent is set.
 *
 * Each change of a rent is emitted as an event, once stored, with the
 * rent (LendRent) as object; other plugins may listen to them.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendService
{
    /** A member asked staff to borrow an object */
    public const string EVENT_REQUESTED = 'objectslend.rent.requested';
    /** Staff accepted a request, which is now a reservation */
    public const string EVENT_ACCEPTED = 'objectslend.rent.accepted';
    /** Staff declined a request */
    public const string EVENT_DECLINED = 'objectslend.rent.declined';
    /** An object has been reserved */
    public const string EVENT_RESERVED = 'objectslend.rent.reserved';
    /** A reservation has been cancelled */
    public const string EVENT_CANCELLED = 'objectslend.rent.cancelled';
    /** An object has been borrowed, reserved or not */
    public const string EVENT_STARTED = 'objectslend.rent.started';
    /** A borrowed object has been returned */
    public const string EVENT_RETURNED = 'objectslend.rent.returned';

    /**
     * Constructor
     *
     * @param Db              $zdb         Database instance
     * @param CorePreferences $preferences Preferences
     * @param Login           $login       Logged in instance
     * @param LendPreferences $lendsprefs  Plugin preferences
     * @param ObjectFactory   $factory     Object factory
     * @param AccessControl   $access      Access control
     * @param EventDispatcher $emitter     Events dispatcher
     * @param Currency        $currency    Currency of the instance
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly CorePreferences $preferences,
        private readonly Login $login,
        private readonly LendPreferences $lendsprefs,
        private readonly ObjectFactory $factory,
        private readonly AccessControl $access,
        private readonly EventDispatcher $emitter,
        private readonly Currency $currency
    ) {
    }

    /**
     * Load an object with all information lend operations rely on
     *
     * @param int $id Object ID
     */
    public function getObject(int $id): LendObject
    {
        return (new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login
        ))->getWithCurrentRent($id);
    }

    /**
     * Can current user borrow objects?
     */
    public function canTake(): bool
    {
        return $this->isManager()
            || $this->lendsprefs->isEnabled(LendPreferences::ENABLE_MEMBER_RENT_OBJECT);
    }

    /**
     * Can current user give back an object?
     *
     * Staff and admins always can; members only when they are allowed
     * to borrow objects and hold the object.
     *
     * @param LendObject $object Object, loaded with getObject()
     */
    public function canGiveBack(LendObject $object): bool
    {
        if ($this->isManager()) {
            return true;
        }

        return $this->lendsprefs->isEnabled(LendPreferences::ENABLE_MEMBER_RENT_OBJECT)
            && $object->getIdAdh() !== null
            && $this->login->id == $object->getIdAdh();
    }

    /**
     * Is object available to be borrowed?
     *
     * @param LendObject $object Object, loaded with getObject()
     */
    public function isAvailable(LendObject $object): bool
    {
        return $object->getId() !== null
            && $object->isActive()
            && !$object->isInMaintenance()
            && $object->getRentId() === null;
    }

    /**
     * Is object currently lent?
     *
     * @param LendObject $object Object, loaded with getObject()
     */
    public function isLent(LendObject $object): bool
    {
        return $object->getId() !== null
            && $object->getRentId() !== null;
    }

    /**
     * Borrow an object
     *
     * When contribution generation is enabled and the rent is not free,
     * the contribution is stored along with the rent; if it cannot be,
     * nothing is stored.
     *
     * @param LendObject $object        Object, loaded with getObject()
     * @param ?string    $date_forecast Expected return date
     * @param ?int       $member_id     Borrower; only staff may lend to someone else
     * @param ?float     $amount        Amount to pay; only staff may change the one
     *                                  computed from the rent price and days
     * @param ?int       $payment_type  Payment type of the contribution
     * @param ?LendRent  $rent          Set to the borrowing once it is stored
     *
     * @return ?Contribution Generated contribution, if any
     *
     * @throws LendException
     */
    public function take(
        LendObject $object,
        ?string $date_forecast = null,
        ?int $member_id = null,
        ?float $amount = null,
        ?int $payment_type = null,
        ?LendRent &$rent = null
    ): ?Contribution {
        if (!$this->canTake()) {
            $this->refuse(
                'Trying to borrow an object without appropriate rights!',
                $object,
                _T("You do not have rights to borrow objects!", "objectslend")
            );
        }

        if ($member_id === null || !$this->isManager()) {
            $member_id = $this->login->id;
        }

        if (!$this->isManager()) {
            $amount = null;
        }
        $error = $amount === null ? null : $this->currency->checkDecimals($amount);
        if ($error !== null) {
            throw new LendException($error);
        }

        [$rent, $contribution] = $this->inTransaction(fn(): array => $this->start(
            object: $this->lock((int)$object->getId()),
            member_id: (int)$member_id,
            date_forecast: $date_forecast,
            amount: $amount,
            payment_type: $payment_type
        ));
        $this->emit(self::EVENT_STARTED, $rent);

        return $contribution;
    }

    /**
     * Start a borrowing, along with its contribution
     *
     * @param LendObject $object        Object, locked
     * @param int        $member_id     Borrower
     * @param ?string    $date_forecast Expected return date
     * @param ?float     $amount        Amount to pay, computed if null
     * @param ?int       $payment_type  Payment type of the contribution
     *
     * @return array{LendRent, ?Contribution}
     *
     * @throws LendException
     */
    private function start(
        LendObject $object,
        int $member_id,
        ?string $date_forecast,
        ?float $amount,
        ?int $payment_type
    ): array {
        if (!$this->isAvailable($object)) {
            $this->refuse(
                'Trying to borrow an unavailable object!',
                $object,
                _T("This object cannot be borrowed.", "objectslend")
            );
        }

        //a reservation of the borrower starting today, or before, is picked up
        $reservation = $this->getPickup($object, $member_id);
        //an accepted request is picked up as any reservation, for the days staff accepted
        if ($reservation === null) {
            $this->refuseUnrequested($object);
        } elseif ($this->mustRequest()) {
            $date_forecast = null;
        }

        $today = date('Y-m-d');
        $end = $reservation?->getRawDateForecast();
        if ($date_forecast !== null && trim($date_forecast) !== '') {
            $end = $this->parseDay($date_forecast);
            if ($end === null || $end < $today) {
                $this->refuse(
                    'Trying to borrow an object with an invalid expected return date!',
                    $object,
                    _T("Borrowing dates are not valid.", "objectslend")
                );
            }
            $date_forecast = $end;
        }
        $this->refuseConflict(
            object: $object,
            begin: $today,
            end: $end ?? $today,
            except_id: $reservation?->getId()
        );

        $rent = $this->openRent(
            object: $object,
            member_id: $member_id,
            date_forecast: $date_forecast,
            reservation: $reservation
        );

        $contribution = null;
        $amount ??= $this->getAmount($object, $rent->getDays());
        if ($this->lendsprefs->isEnabled(LendPreferences::AUTO_GENERATE_CONTRIBUTION) && $amount > 0) {
            $contribution = $this->storeContribution(
                object: $object,
                rent: $rent,
                amount: $amount,
                payment_type: $payment_type
            );
        }

        return [$rent, $contribution];
    }

    /**
     * Get the reservation of a member that can be picked up today, if any
     *
     * @param LendObject $object    Object, loaded with getObject()
     * @param int        $member_id Borrower
     */
    public function getPickup(LendObject $object, int $member_id): ?LendRent
    {
        foreach ((new Rents($this->zdb))->getReservationsFor((int)$object->getId()) as $candidate) {
            if ($candidate->getAdherentId() === $member_id && $candidate->isPickupDay()) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Can object be reserved?
     *
     * Objects in maintenance or currently borrowed can be, for later;
     * withdrawn ones cannot.
     *
     * @param LendObject $object Object, loaded with getObject()
     */
    public function isReservable(LendObject $object): bool
    {
        return $object->getId() !== null && $object->isActive();
    }

    /**
     * Reserve an object for later
     *
     * Nothing is paid yet: the contribution, if any, is generated when the
     * reservation is picked up.
     *
     * @param LendObject $object        Object, loaded with getObject()
     * @param string     $date_begin    First day, localized or not
     * @param string     $date_forecast Expected return day, localized or not
     * @param ?int       $member_id     Borrower; only staff may reserve for someone else
     *
     * @throws LendException
     */
    public function reserve(
        LendObject $object,
        string $date_begin,
        string $date_forecast,
        ?int $member_id = null
    ): LendRent {
        if (!$this->canTake()) {
            $this->refuse(
                'Trying to reserve an object without appropriate rights!',
                $object,
                _T("You do not have rights to borrow objects!", "objectslend")
            );
        }

        $this->refuseUnrequested($object);

        if ($member_id === null || !$this->isManager()) {
            $member_id = $this->login->id;
        }

        return $this->book(
            object: $object,
            date_begin: $date_begin,
            date_forecast: $date_forecast,
            member_id: (int)$member_id,
            state: LendRent::STATE_RESERVED
        );
    }

    /**
     * Must current user ask staff to borrow or reserve objects?
     *
     * Staff lending objects never have to.
     */
    public function mustRequest(): bool
    {
        return !$this->isManager()
            && $this->lendsprefs->isEnabled(LendPreferences::VALIDATE_REQUESTS);
    }

    /**
     * Ask staff to borrow an object
     *
     * Days asked for are kept for the member until staff accept or decline
     * the request; once accepted, it is a reservation.
     *
     * @param LendObject $object        Object, loaded with getObject()
     * @param string     $date_begin    First day, localized or not; today if empty
     * @param string     $date_forecast Expected return day, localized or not;
     *                                  from the object default rent days if empty
     *
     * @throws LendException
     */
    public function request(LendObject $object, string $date_begin, string $date_forecast): LendRent
    {
        if (!$this->canTake()) {
            $this->refuse(
                'Trying to request an object without appropriate rights!',
                $object,
                _T("You do not have rights to borrow objects!", "objectslend")
            );
        }

        if (trim($date_begin) === '') {
            $date_begin = date('Y-m-d');
        }
        if (trim($date_forecast) === '') {
            $date_forecast = $this->addDays(
                $this->parseDay($date_begin) ?? date('Y-m-d'),
                max(1, $this->getDefaultRentDays($object)) - 1
            );
        }

        return $this->book(
            object: $object,
            date_begin: $date_begin,
            date_forecast: $date_forecast,
            member_id: (int)$this->login->id,
            state: LendRent::STATE_REQUESTED
        );
    }

    /**
     * Can current user accept or decline a request?
     *
     * @param LendRent $rent Request
     */
    public function canValidate(LendRent $rent): bool
    {
        return $this->isManager() && $rent->isRequested();
    }

    /**
     * Accept a request: it becomes a reservation
     *
     * A request whose first day has passed starts today.
     *
     * @param LendRent $rent Request
     *
     * @throws LendException
     */
    public function accept(LendRent $rent): void
    {
        $this->inTransaction(function () use ($rent): void {
            $object = $this->lock((int)$rent->getObjectId());
            $rent->reload();
            if (!$this->canValidate($rent)) {
                $this->refuse(
                    'Trying to accept request #' . $rent->getId() . ' without appropriate rights, or not a request!',
                    $object,
                    _T("This request cannot be accepted.", "objectslend")
                );
            }

            $today = date('Y-m-d');
            $begin = max($today, $rent->getRawDateBegin());
            $end = $rent->getRawDateForecast() ?? $begin;
            if (!$this->isReservable($object) || $end < $today) {
                $this->refuse(
                    'Trying to accept a request for an inactive object, or over!',
                    $object,
                    _T("This request cannot be accepted.", "objectslend")
                );
            }
            $this->refuseConflict(object: $object, begin: $begin, end: $end, except_id: $rent->getId());

            $rent
                ->setState(LendRent::STATE_RESERVED)
                ->setDateBegin($begin . ' 00:00:00');
            $rent->store();
        });
        $this->emit(self::EVENT_ACCEPTED, $rent);
    }

    /**
     * Decline a request
     *
     * @param LendRent $rent   Request
     * @param string   $reason Why it is declined, told to the member
     *
     * @throws LendException
     */
    public function decline(LendRent $rent, string $reason = ''): void
    {
        $this->inTransaction(function () use ($rent, $reason): void {
            $this->lock((int)$rent->getObjectId());
            $rent->reload();
            if (!$this->canValidate($rent)) {
                Analog::log(
                    'Trying to decline request #' . $rent->getId() . ' without appropriate rights,'
                    . ' or not a request! (user ' . $this->login->login . ')',
                    Analog::WARNING
                );
                throw new LendException(_T("This request cannot be declined.", "objectslend"));
            }

            $this->cancelRent($rent, $reason);
        });
        $this->emit(self::EVENT_DECLINED, $rent);
    }

    /**
     * Keep days of an object for a member
     *
     * @param LendObject $object        Object
     * @param string     $date_begin    First day, localized or not
     * @param string     $date_forecast Expected return day, localized or not
     * @param int        $member_id     Borrower
     * @param int        $state         Reservation or request
     *
     * @throws LendException
     */
    private function book(
        LendObject $object,
        string $date_begin,
        string $date_forecast,
        int $member_id,
        int $state
    ): LendRent {
        $begin = $this->parseDay($date_begin);
        $end = $this->parseDay($date_forecast);

        $rent = new LendRent($this->zdb);
        $this->inTransaction(function () use ($rent, $object, $begin, $end, $member_id, $state): void {
            $object = $this->lock((int)$object->getId());
            if (!$this->isReservable($object)) {
                $this->refuse(
                    'Trying to reserve an inactive object!',
                    $object,
                    _T("This object cannot be borrowed.", "objectslend")
                );
            }

            if ($begin === null || $end === null || $begin < date('Y-m-d') || $end < $begin) {
                $this->refuse(
                    'Trying to reserve an object with invalid dates!',
                    $object,
                    _T("Reservation dates are not valid.", "objectslend")
                );
            }

            $this->refuseConflict($object, $begin, $end);

            $rent
                ->setObjectId((int)$object->getId())
                ->setAdherentId($member_id)
                ->setState($state)
                ->setDateBegin($begin . ' 00:00:00')
                ->setDateForecast($end);
            $rent->store();
        });
        $this->emit(
            $state === LendRent::STATE_REQUESTED ? self::EVENT_REQUESTED : self::EVENT_RESERVED,
            $rent
        );

        return $rent;
    }

    /**
     * Refuse to borrow or reserve directly what must be requested
     *
     * @param LendObject $object Object
     *
     * @throws LendException
     */
    private function refuseUnrequested(LendObject $object): void
    {
        if ($this->mustRequest()) {
            $this->refuse(
                'Trying to borrow or reserve an object without asking staff!',
                $object,
                _T("Staff have to accept your request first.", "objectslend")
            );
        }
    }

    /**
     * Can current user cancel a reservation, or a request?
     *
     * Staff lending objects can cancel any; members their own ones.
     *
     * @param LendRent $rent Reservation
     */
    public function canCancel(LendRent $rent): bool
    {
        return ($rent->isReserved() || $rent->isRequested())
            && (
                $this->isManager()
                || ($rent->getAdherentId() !== null && $this->login->id == $rent->getAdherentId())
            );
    }

    /**
     * Cancel a reservation
     *
     * @param LendRent $rent     Reservation
     * @param string   $comments Comment on the cancelled reservation
     *
     * @throws LendException
     */
    public function cancel(LendRent $rent, string $comments = ''): void
    {
        $this->inTransaction(function () use ($rent, $comments): void {
            $this->lock((int)$rent->getObjectId());
            $rent->reload();
            if (!$this->canCancel($rent)) {
                Analog::log(
                    'Trying to cancel reservation #' . $rent->getId() . ' without appropriate rights,'
                    . ' or not a reservation! (user ' . $this->login->login . ')',
                    Analog::WARNING
                );
                throw new LendException(_T("This reservation cannot be cancelled.", "objectslend"));
            }

            $this->cancelRent($rent, $comments);
        });
        $this->emit(self::EVENT_CANCELLED, $rent);
    }

    /**
     * Get first day an object can be borrowed from, for a number of days
     *
     * @param LendObject $object Object, loaded with getObject()
     * @param int        $days   Number of days, first one included
     *
     * @return string Raw date
     */
    public function getFirstFreeDay(LendObject $object, int $days): string
    {
        //an object in maintenance cannot be borrowed today, only reserved
        $begin = $this->isAvailable($object) ? date('Y-m-d') : $this->addDays(date('Y-m-d'), 1);
        foreach ($this->getBusyPeriods($object) as $period) {
            $end = $this->addDays($begin, max(1, $days) - 1);
            if ($period['begin'] <= $end && $begin <= $period['end']) {
                $begin = max($begin, $this->addDays($period['end'], 1));
            }
        }
        return $begin;
    }

    /**
     * Get days an object is borrowed or reserved, soonest first
     *
     * An overdue borrowing goes on until today at least.
     *
     * @param LendObject $object    Object, loaded with getObject()
     * @param ?int       $except_id Reservation to leave out
     *
     * @return array<int, array{begin: string, end: string, rent: LendRent}> Raw dates, both included
     */
    public function getBusyPeriods(LendObject $object, ?int $except_id = null): array
    {
        $periods = [];
        $today = date('Y-m-d');
        if ($object->getRentId() !== null) {
            $rent = new LendRent($this->zdb, $object->getRentId());
            $periods[] = [
                'begin' => $rent->getRawDateBegin(),
                'end' => max($today, $rent->getRawDateForecast() ?? $today),
                'rent' => $rent
            ];
        }
        foreach ((new Rents($this->zdb))->getReservationsFor((int)$object->getId(), $except_id) as $rent) {
            $periods[] = [
                'begin' => $rent->getRawDateBegin(),
                'end' => $rent->getRawDateForecast() ?? $rent->getRawDateBegin(),
                'rent' => $rent
            ];
        }
        usort($periods, fn(array $a, array $b): int => $a['begin'] <=> $b['begin']);
        return $periods;
    }

    /**
     * Get availability calendar of an object
     *
     * @param LendObject $object    Object
     * @param string     $locale    Locale names of months and days are given in
     * @param ?int       $except_id Reservation to leave out
     */
    public function getCalendar(LendObject $object, string $locale, ?int $except_id = null): Calendar
    {
        return new Calendar($this->getBusyPeriods($object, $except_id), $locale);
    }

    /**
     * Refuse when an object is borrowed or reserved some of the days
     *
     * @param LendObject $object    Object
     * @param string     $begin     First day, raw date
     * @param string     $end       Last day, raw date
     * @param ?int       $except_id Reservation to leave out
     *
     * @throws LendException
     */
    private function refuseConflict(LendObject $object, string $begin, string $end, ?int $except_id = null): void
    {
        foreach ($this->getBusyPeriods($object, $except_id) as $period) {
            if ($period['begin'] <= $end && $begin <= $period['end']) {
                $this->refuse(
                    'Trying to borrow or reserve an object already taken on these days!',
                    $object,
                    sprintf(
                        //TRANS: %1$s and %2$s are dates
                        _T('This object is already taken from %1$s to %2$s.', 'objectslend'),
                        $this->formatDay($period['begin']),
                        $this->formatDay($period['end'])
                    )
                );
            }
        }
    }

    /**
     * Parse a day, localized or not
     *
     * @param string $value Date
     *
     * @return ?string Raw date, null if it cannot be parsed
     */
    private function parseDay(string $value): ?string
    {
        foreach ([__('Y-m-d'), 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, trim($value));
            if ($date !== false && $date->format($format) === trim($value)) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }

    /**
     * Format a raw date for users
     *
     * @param string $date Raw date
     */
    private function formatDay(string $date): string
    {
        return (new DateTimeImmutable($date))->format(__('Y-m-d'));
    }

    /**
     * Add days to a raw date
     *
     * @param string $date Raw date
     * @param int    $days Number of days
     */
    private function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date))->modify('+' . $days . ' days')->format('Y-m-d');
    }

    /**
     * Get amount to pay to borrow an object
     *
     * It is rounded to what can be paid in the currency: the rent price may
     * have been set with another one.
     *
     * @param LendObject $object Object
     * @param int        $days   Number of rent days
     */
    public function getAmount(LendObject $object, int $days): float
    {
        return round(
            $object->getRentPrice() * ($object->isPricePerDay() ? max(1, $days) : 1),
            $this->currency->getInputDigits()
        );
    }

    /**
     * Get number of days an object is borrowed for when nothing else is said
     *
     * Days of its category, or two: until tomorrow, both days included.
     *
     * @param LendObject $object Object, loaded with getObject()
     */
    public function getDefaultRentDays(LendObject $object): int
    {
        return $object->getCategoryRentDays() ?? 2;
    }

    /**
     * Give back an object
     *
     * @param LendObject $object      Object, loaded with getObject()
     * @param ?int       $location_id Location the object is put back to, current one if null
     * @param string     $comments    Comment on the closed rent
     *
     * @throws LendException
     */
    public function giveBack(LendObject $object, ?int $location_id = null, string $comments = ''): void
    {
        $returned = $this->inTransaction(function () use ($object, $location_id, $comments): array {
            $object = $this->lock((int)$object->getId());
            if (!$this->canGiveBack($object)) {
                $this->refuse(
                    'Trying to return an object without appropriate rights!',
                    $object,
                    _T("You do not have rights to return objects!", "objectslend")
                );
            }

            if (
                !$this->isLent($object)
                || (
                    $location_id !== null
                    && $location_id !== $object->getLocationId()
                    && !$this->isActiveLocation($location_id)
                )
            ) {
                $this->refuse(
                    'Trying to return an object that is not lent or to an invalid location!',
                    $object,
                    _T("This object cannot be returned.", "objectslend")
                );
            }

            return $this->closeRent((int)$object->getId(), $comments, $location_id);
        });
        foreach ($returned as $rent) {
            $this->emit(self::EVENT_RETURNED, $rent);
        }
    }

    /**
     * Give back objects held by a member who is being removed, and cancel their reservations
     *
     * Objects stay where they are stored. Rights to remove the member have
     * already been checked.
     *
     * @param int $member_id Member ID
     */
    public function giveBackMemberObjects(int $member_id): void
    {
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE, 'o')
            ->columns([LendObject::PK])
            ->join(
                ['r' => PREFIX_DB . LEND_PREFIX . LendRent::TABLE],
                'o.' . LendRent::PK . ' = r.' . LendRent::PK,
                []
            )
            ->where(['r.adherent_id' => $member_id, 'r.state' => LendRent::STATE_ONGOING]);

        $object_ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $object_ids[] = (int)$row[LendObject::PK];
        }
        $reservations = (new Rents($this->zdb))->getReservedBy($member_id);
        if ($object_ids === [] && $reservations === []) {
            return;
        }

        $returned = $this->inTransaction(function () use ($object_ids, $reservations): array {
            $returned = [];
            foreach ($object_ids as $object_id) {
                $returned = [
                    ...$returned,
                    ...$this->closeRent($object_id, _T("Returned on member removal", "objectslend"))
                ];
            }
            foreach ($reservations as $reservation) {
                $this->cancelRent($reservation, _T("Cancelled on member removal", "objectslend"));
            }
            return $returned;
        });
        foreach ($returned as $rent) {
            $this->emit(self::EVENT_RETURNED, $rent);
        }
        foreach ($reservations as $reservation) {
            $this->emit(self::EVENT_CANCELLED, $reservation);
        }
    }

    /**
     * Close current rents, open a new one and set it as the object current one
     *
     * @param LendObject $object        Object
     * @param int        $member_id     Borrower
     * @param ?string    $date_forecast Expected return date
     * @param ?LendRent  $reservation   Reservation picked up, which becomes the new rent
     */
    private function openRent(
        LendObject $object,
        int $member_id,
        ?string $date_forecast = null,
        ?LendRent $reservation = null
    ): LendRent {
        $object_id = (int)$object->getId();

        (new Rents($this->zdb))->closeAllForObject($object_id, '');

        $rent = $reservation ?? new LendRent($this->zdb);
        $rent
            ->setObjectId($object_id)
            ->setAdherentId($member_id)
            ->setState(LendRent::STATE_ONGOING)
            ->setDateBegin(date('Y-m-d H:i:s'));
        if ($date_forecast !== null && $date_forecast !== '') {
            $rent->setDateForecast($date_forecast);
        }
        $rent->store();

        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set([LendRent::PK => $rent->getId()])
            ->where([LendObject::PK => $object_id]);
        $this->zdb->execute($update);

        return $rent;
    }

    /**
     * Close current rents of an object, which is no longer lent
     *
     * @param int    $object_id   Object ID
     * @param string $comments    Comment on closed rents
     * @param ?int   $location_id Location the object is put back to, current one if null
     *
     * @return LendRent[] Closed rents
     */
    private function closeRent(int $object_id, string $comments, ?int $location_id = null): array
    {
        $returned = (new Rents($this->zdb))->closeAllForObject($object_id, $comments);

        $values = [LendRent::PK => null];
        if ($location_id !== null) {
            $values[LendLocation::PK] = $location_id;
        }
        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set($values)
            ->where([LendObject::PK => $object_id]);
        $this->zdb->execute($update);

        return $returned;
    }

    /**
     * Cancel a reservation
     *
     * @param LendRent $rent     Reservation
     * @param string   $comments Comment on the cancelled reservation
     */
    private function cancelRent(LendRent $rent, string $comments): void
    {
        $rent
            ->setState(LendRent::STATE_CANCELLED)
            ->setDateEnd(date('Y-m-d H:i:s'));
        if ($comments !== '') {
            $rent->setComments(trim($rent->getComments() . "\n" . $comments));
        }
        $rent->store();
    }

    /**
     * Store contribution for a rent
     *
     * @param LendObject $object       Object
     * @param LendRent   $rent         Rent
     * @param float      $amount       Amount
     * @param ?int       $payment_type Payment type
     *
     * @throws LendException
     */
    private function storeContribution(
        LendObject $object,
        LendRent $rent,
        float $amount,
        ?int $payment_type
    ): Contribution {
        //a membership fee would extend the membership, and needs an end date
        $type_id = $this->lendsprefs->getContributionTypeId();
        $ctype = new ContributionsTypes($this->zdb);
        if (!$ctype->load($type_id) || $ctype->isExtension()) {
            Analog::log(
                'Unable to generate contribution for object #' . $object->getId()
                . ': contribution type #' . $type_id . ' is not a donation one.',
                Analog::ERROR
            );
            throw new LendException(
                _T("Generated contributions must be of a donation type, check plugin preferences.", "objectslend")
            );
        }

        $info = str_replace(
            [
                '{NAME}',
                '{DESCRIPTION}',
                '{SERIAL_NUMBER}',
                '{PRICE}',
                '{RENT_PRICE}',
                '{WEIGHT}',
                '{DIMENSION}'
            ],
            [
                $object->getName(),
                $object->getDescription(),
                $object->getSerialNumber(),
                number_format(
                    num: $object->getPrice(),
                    decimals: 2,
                    decimal_separator: ',',
                    thousands_separator: ' '
                ),
                number_format(
                    num: $object->getRentPrice(),
                    decimals: 2,
                    decimal_separator: ',',
                    thousands_separator: ' '
                ),
                number_format(
                    num: $object->getWeight(),
                    decimals: 3,
                    decimal_separator: ',',
                    thousands_separator: ' '
                ),
                $object->getDimension()
            ],
            $this->lendsprefs->getContributionText()
        );

        $values = [
            'montant_cotis'         => $amount,
            ContributionsTypes::PK  => $type_id,
            'date_enreg'            => date("Y-m-d"),
            'date_debut_cotis'      => date("Y-m-d"),
            'type_paiement_cotis'   => $payment_type,
            'info_cotis'            => $info,
            Adherent::PK            => $rent->getAdherentId()
        ];

        //borrower has already been checked: members can only borrow for themselves
        $contrib = $this->factory->make(Contribution::class);
        $contrib->setNoCheckLogin();
        $valid = $contrib->check($values, [], []);
        if ($valid !== true) {
            Analog::log(
                'Unable to generate contribution for object #' . $object->getId() . ': '
                . implode(' ', (array)$valid),
                Analog::ERROR
            );
            throw new LendException(
                _T("An error occurred while storing the contribution.", "objectslend")
            );
        }

        try {
            $contrib->store();
        } catch (Throwable $e) {
            Analog::log(
                'Unable to store contribution for object #' . $object->getId() . ': ' . $e->getMessage(),
                Analog::ERROR
            );
            throw new LendException(_T("An error occurred while storing the contribution.", "objectslend"), $e->getCode(), previous: $e);
        }

        return $contrib;
    }

    /**
     * Make other operations on an object wait for the end of the transaction
     *
     * What they rely on, its current rent and busy days, has to be read again
     * from there: another one may have just ended.
     *
     * @param int $object_id Object ID
     *
     * @return LendObject Object, as it is now
     */
    private function lock(int $object_id): LendObject
    {
        //an update locks the row, whatever the database is
        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set([LendObject::PK => $object_id])
            ->where([LendObject::PK => $object_id]);
        $this->zdb->execute($update);
        return $this->getObject($object_id);
    }

    /**
     * Run callback in a transaction
     *
     * When caller already runs a transaction, it is up to it to roll back
     * on failure.
     *
     * @template T
     *
     * @param callable(): T $callback Callback
     *
     * @return T
     */
    private function inTransaction(callable $callback): mixed
    {
        $own_transaction = !$this->zdb->inTransaction();
        if ($own_transaction) {
            $this->zdb->beginTransaction();
        }
        try {
            $result = $callback();
            if ($own_transaction) {
                $this->zdb->commit();
            }
            return $result;
        } catch (Throwable $e) {
            //contribution may already have rolled back
            if ($own_transaction && $this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            throw $e;
        }
    }

    /**
     * Emit an event on a rent change
     *
     * Once it is committed: nothing is emitted if the caller rolls back its
     * own transaction.
     *
     * @param string   $name Event name, one of the EVENT_* constants
     * @param LendRent $rent Rent
     */
    private function emit(string $name, LendRent $rent): void
    {
        $this->zdb->afterCommit(function () use ($name, $rent): void {
            $this->emitter->dispatch(new GaletteEvent($name, $rent));
        });
    }

    /**
     * Log and refuse operation
     *
     * @param string     $log     Log message
     * @param LendObject $object  Object
     * @param string     $message Message for the user
     *
     * @throws LendException
     */
    private function refuse(string $log, LendObject $object, string $message): never
    {
        Analog::log(
            $log . ' (Object ' . $object->getId() . ', user ' . $this->login->login . ')',
            Analog::WARNING
        );
        throw new LendException($message);
    }

    /**
     * Get active storage locations, sorted by name
     *
     * @return LendLocation[]
     */
    public function getLocations(): array
    {
        return (new Locations($this->zdb, $this->preferences, $this->login))->getActiveLocations();
    }

    /**
     * Can current user lend objects to members?
     */
    private function isManager(): bool
    {
        return $this->access->can('objectslend:lend');
    }

    /**
     * Is location an active one?
     *
     * @param int $location_id Location ID
     */
    private function isActiveLocation(int $location_id): bool
    {
        foreach ($this->getLocations() as $location) {
            if ($location->getId() === $location_id) {
                return true;
            }
        }
        return false;
    }
}
