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
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Repository\Rents;
use GaletteObjectsLend\Repository\Locations;
use Throwable;

/**
 * Lends: take and give back
 *
 * This is the only place where rents are closed and opened, and where
 * the object current rent is set.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendService
{
    /**
     * Constructor
     *
     * @param Db              $zdb         Database instance
     * @param CorePreferences $preferences Preferences
     * @param Login           $login       Logged in instance
     * @param LendPreferences $lendsprefs  Plugin preferences
     * @param ObjectFactory   $factory     Object factory
     * @param AccessControl   $access      Access control
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly CorePreferences $preferences,
        private readonly Login $login,
        private readonly LendPreferences $lendsprefs,
        private readonly ObjectFactory $factory,
        private readonly AccessControl $access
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
        ?int $payment_type = null
    ): ?Contribution {
        if (!$this->canTake()) {
            $this->refuse(
                'Trying to borrow an object without appropriate rights!',
                $object,
                _T("You do not have rights to borrow objects!", "objectslend")
            );
        }

        if (!$this->isAvailable($object)) {
            $this->refuse(
                'Trying to borrow an unavailable object!',
                $object,
                _T("This object cannot be borrowed.", "objectslend")
            );
        }

        if ($member_id === null || !$this->isManager()) {
            $member_id = $this->login->id;
        }

        if (!$this->isManager()) {
            $amount = null;
        }

        return $this->inTransaction(function () use ($object, $member_id, $date_forecast, $amount, $payment_type) {
            $rent = $this->openRent(
                object: $object,
                member_id: $member_id,
                date_forecast: $date_forecast
            );

            $amount ??= $this->getAmount($object, $rent->getDays());
            if ($this->lendsprefs->isEnabled(LendPreferences::AUTO_GENERATE_CONTRIBUTION) && $amount > 0) {
                return $this->storeContribution(
                    object: $object,
                    rent: $rent,
                    amount: $amount,
                    payment_type: $payment_type
                );
            }
            return null;
        });
    }

    /**
     * Get amount to pay to borrow an object
     *
     * @param LendObject $object Object
     * @param int        $days   Number of rent days
     */
    public function getAmount(LendObject $object, int $days): float
    {
        return $object->isPricePerDay()
            ? round($object->getRentPrice() * max(1, $days), 2)
            : $object->getRentPrice();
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

        $this->inTransaction(function () use ($object, $location_id, $comments): void {
            $this->closeRent((int)$object->getId(), $comments, $location_id);
        });
    }

    /**
     * Give back objects held by a member who is being removed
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
            ->where(['r.adherent_id' => $member_id, 'r.date_end' => null]);

        $object_ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $object_ids[] = (int)$row[LendObject::PK];
        }
        if ($object_ids === []) {
            return;
        }

        $this->inTransaction(function () use ($object_ids): void {
            foreach ($object_ids as $object_id) {
                $this->closeRent($object_id, _T("Returned on member removal", "objectslend"));
            }
        });
    }

    /**
     * Close current rents, open a new one and set it as the object current one
     *
     * @param LendObject $object        Object
     * @param int        $member_id     Borrower
     * @param ?string    $date_forecast Expected return date
     */
    private function openRent(LendObject $object, int $member_id, ?string $date_forecast = null): LendRent
    {
        $object_id = (int)$object->getId();

        (new Rents($this->zdb))->closeAllForObject($object_id, '');

        $rent = new LendRent($this->zdb);
        $rent
            ->setObjectId($object_id)
            ->setAdherentId($member_id);
        if ($date_forecast !== null) {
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
     */
    private function closeRent(int $object_id, string $comments, ?int $location_id = null): void
    {
        (new Rents($this->zdb))->closeAllForObject($object_id, $comments);

        $values = [LendRent::PK => null];
        if ($location_id !== null) {
            $values[LendLocation::PK] = $location_id;
        }
        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set($values)
            ->where([LendObject::PK => $object_id]);
        $this->zdb->execute($update);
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
