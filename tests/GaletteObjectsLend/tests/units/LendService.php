<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\tests\units;

use Analog\Analog;
use Galette\Tests\GaletteTestCase;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\LendPreferences;
use GaletteObjectsLend\LendException;
use Galette\Events\GaletteEvent;
use League\Event\EventDispatcher;
use Safe\DateTimeImmutable;

/**
 * Lend service tests
 *
 * Tests run outside a transaction, so the service ones are real.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendService extends GaletteTestCase
{
    protected int $seed = 20260923081245;
    protected bool $db_transactions = false;
    protected bool $load_plugins = true;

    private int $location_id;
    private int $object_id;
    /** @var array<string,mixed> */
    private array $orig_prefs;
    private EventDispatcher $emitter;
    /** @var list<array{string, int, int}> Emitted events: name, rent id and state */
    private array $events;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->events = [];
        $this->emitter = new EventDispatcher();
        foreach (
            [
                \GaletteObjectsLend\LendService::EVENT_REQUESTED,
                \GaletteObjectsLend\LendService::EVENT_ACCEPTED,
                \GaletteObjectsLend\LendService::EVENT_DECLINED,
                \GaletteObjectsLend\LendService::EVENT_RESERVED,
                \GaletteObjectsLend\LendService::EVENT_CANCELLED,
                \GaletteObjectsLend\LendService::EVENT_STARTED,
                \GaletteObjectsLend\LendService::EVENT_RETURNED,
            ] as $name
        ) {
            $this->emitter->subscribeTo(
                $name,
                function (GaletteEvent $event): void {
                    $rent = $event->getObject();
                    $this->assertInstanceOf(LendRent::class, $rent);
                    $this->events[] = [$event->eventName(), (int)$rent->getId(), $rent->getState()];
                }
            );
        }

        $this->orig_prefs = [];
        foreach (array_keys(LendPreferences::getSchema()) as $name) {
            $this->orig_prefs[$name] = $this->preferences->getPluginValue($name);
        }
        $values = [
            LendPreferences::ENABLE_MEMBER_RENT_OBJECT => 1,
            LendPreferences::AUTO_GENERATE_CONTRIBUTION => 1,
            LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID => 5,
            LendPreferences::GENERATED_CONTRIB_INFO_TEXT => 'Service rent of {NAME}',
        ];
        foreach ($values as $name => $value) {
            $this->assertTrue($this->preferences->setValue($name, $value, $this->login));
        }

        $location = new LendLocation($this->zdb);
        $location->setName('Shed');
        $location->store();
        $this->location_id = (int)$location->getId();

        $object = new LendObject($this->zdb);
        $object->setName('Service object');
        $object->setRentPrice(3.5);
        $object->setLocationId($this->location_id);
        $object->store();
        $this->object_id = $object->getId();
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();

        foreach ($this->orig_prefs as $name => $value) {
            $this->preferences->setValue($name, $value, $this->login);
        }

        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set([LendRent::PK => null]);
        $this->zdb->execute($update);

        $delete = $this->zdb->delete(LEND_PREFIX . LendRent::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendObject::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendLocation::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(\Galette\Entity\Contribution::TABLE);
        $delete->where->like('info_cotis', 'Service rent of %');
        $this->zdb->execute($delete);
        $this->cleanMembers();

        parent::tearDown();
    }

    /**
     * Get service instance
     */
    private function getService(): \GaletteObjectsLend\LendService
    {
        return new \GaletteObjectsLend\LendService(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            lendsprefs: new LendPreferences($this->preferences),
            factory: $this->container->get(\Galette\Core\ObjectFactory::class),
            access: $this->container->get(\Galette\Access\AccessControl::class),
            emitter: $this->emitter,
            currency: $this->container->get(\Galette\Util\Currency::class)
        );
    }

    /**
     * Count stored contributions from this test
     */
    private function countContributions(): int
    {
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $select->where->like('info_cotis', 'Service rent of %');
        return $this->zdb->execute($select)->count();
    }

    /**
     * Amount is the rent price, once or per rent day
     */
    public function testGetAmount(): void
    {
        $service = $this->getService();
        $object = new LendObject($this->zdb);
        $object->setRentPrice(2.5);
        $this->assertSame(2.5, $service->getAmount($object, 3));

        $object->setPricePerDay(price_per_day: true);
        $this->assertSame(7.5, $service->getAmount($object, 3));
        $this->assertSame(2.5, $service->getAmount($object, 0));
    }

    /**
     * Amount is what can be paid in the currency, whatever the decimals of the stored price are
     */
    public function testAmountCurrency(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $this->preferences->pref_currency = 'XPF';
        $service = $this->getService();

        $object = new LendObject($this->zdb);
        $object->setRentPrice(2.4);
        $this->assertSame(2.0, $service->getAmount($object, 3));
        //days are counted before rounding
        $object->setPricePerDay(price_per_day: true);
        $this->assertSame(7.0, $service->getAmount($object, 3));

        try {
            $service->take(
                object: $service->getObject($this->object_id),
                member_id: $member->id,
                amount: 12.5
            );
            $this->fail('Take should have failed');
        } catch (LendException $e) {
            $this->assertSame('Decimals are not allowed in amounts', $e->getMessage());
        }
        $this->assertSame(0, $this->countContributions());

        //object price is 3.5, set with another currency
        $contribution = $service->take($service->getObject($this->object_id), member_id: $member->id);
        $this->assertInstanceOf(\Galette\Entity\Contribution::class, $contribution);
        $this->assertSame(4.0, $contribution->amount);
    }

    /**
     * Objects are borrowed for their category days, or until tomorrow
     */
    public function testGetDefaultRentDays(): void
    {
        $service = $this->getService();
        $this->assertSame(2, $service->getDefaultRentDays($service->getObject($this->object_id)));

        $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);
        $category->setName('Week loans')->setRentDays(7);
        $category->store();
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setCategoryId($category->getId());
        $object->store();
        try {
            $this->assertSame(7, $service->getDefaultRentDays($service->getObject($this->object_id)));
        } finally {
            $category->delete();
        }
    }

    /**
     * Objects in maintenance or inactive cannot be borrowed
     */
    public function testTakeUnavailable(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();

        $object = new LendObject($this->zdb, $this->object_id);
        $object->setInMaintenance(in_maintenance: true);
        $object->store();
        $this->assertFalse($service->isAvailable($service->getObject($this->object_id)));
        try {
            $service->take($service->getObject($this->object_id), member_id: $member->id);
            $this->fail('Take should have failed');
        } catch (LendException $e) {
            $this->assertSame('This object cannot be borrowed.', $e->getMessage());
        }
        $this->expectLogEntry(Analog::WARNING, 'Trying to borrow an unavailable object!');

        $object->setInMaintenance(in_maintenance: false)->setActive(active: false);
        $object->store();
        $this->assertFalse($service->isAvailable($service->getObject($this->object_id)));
        $this->assertCount(0, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($this->object_id));
    }

    /**
     * Test take stores rent, current rent and contribution
     */
    public function testTake(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();

        $contribution = $service->take(
            $service->getObject($this->object_id),
            member_id: $member->id
        );
        $this->assertInstanceOf(\Galette\Entity\Contribution::class, $contribution);
        $this->assertSame(1, $this->countContributions());

        $object = $service->getObject($this->object_id);
        $this->assertTrue($service->isLent($object));
        $this->assertFalse($service->isAvailable($object));
        $this->assertSame($member->id, $object->getIdAdh());
    }

    /**
     * Test nothing is stored when contribution cannot be
     */
    public function testTakeRollsBackOnContributionError(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();

        try {
            $service->take(
                object: $service->getObject($this->object_id),
                member_id: $member->id,
                payment_type: 999999
            );
            $this->fail('Take should have failed');
        } catch (LendException $e) {
            $this->assertSame('An error occurred while storing the contribution.', $e->getMessage());
        }
        $this->expectLogEntry(Analog::WARNING, 'Unknown payment type 999999');
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');
        $this->expectLogEntry(Analog::ERROR, 'Unable to generate contribution for object #' . $this->object_id);

        $this->assertSame(0, $this->countContributions());
        $this->assertCount(0, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($this->object_id));
        $object = $service->getObject($this->object_id);
        $this->assertNull($object->getRentId());
        $this->assertTrue($service->isAvailable($object));
    }

    /**
     * Test nothing is stored when generated contribution would be a membership fee
     */
    public function testTakeRefusesMembershipFeeContributionType(): void
    {
        $this->assertTrue($this->preferences->setValue(LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID, 1, $this->login));
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();

        try {
            $service->take(
                $service->getObject($this->object_id),
                member_id: $member->id
            );
            $this->fail('Take should have failed');
        } catch (LendException $e) {
            $this->assertSame(
                'Generated contributions must be of a donation type, check plugin preferences.',
                $e->getMessage()
            );
        }
        $this->expectLogEntry(
            Analog::ERROR,
            'Unable to generate contribution for object #' . $this->object_id . ': contribution type #1 is not a donation one.'
        );

        $this->assertSame(0, $this->countContributions());
        $this->assertCount(0, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($this->object_id));
        $this->assertTrue($service->isAvailable($service->getObject($this->object_id)));
    }

    /**
     * Giving back closes the rent, and may move the object
     */
    public function testGiveBack(): void
    {
        $other = new LendLocation($this->zdb);
        $other->setName('Cellar');
        $other->store();
        $inactive = new LendLocation($this->zdb);
        $inactive->setName('Old garage')->setActive(active: false);
        $inactive->store();

        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();
        $service->take($service->getObject($this->object_id), member_id: $member->id);

        foreach ([(int)$inactive->getId(), 999999] as $location_id) {
            try {
                $service->giveBack($service->getObject($this->object_id), $location_id);
                $this->fail('Give back should have failed');
            } catch (LendException $e) {
                $this->assertSame('This object cannot be returned.', $e->getMessage());
            }
            $this->expectLogEntry(Analog::WARNING, 'Trying to return an object that is not lent or to an invalid location!');
        }

        $service->giveBack($service->getObject($this->object_id), (int)$other->getId(), 'All fine');
        $object = $service->getObject($this->object_id);
        $this->assertTrue($service->isAvailable($object));
        $this->assertNull($object->getRentId());
        $this->assertSame('Cellar', $object->getLocationName());

        $rents = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($this->object_id);
        $this->assertCount(1, $rents);
        $this->assertNotSame('', $rents[0]->getDateEnd());
        $this->assertSame('All fine', $rents[0]->getComments());

        //not lent anymore
        try {
            $service->giveBack($object);
            $this->fail('Give back should have failed');
        } catch (LendException $e) {
            $this->assertSame('This object cannot be returned.', $e->getMessage());
        }
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object that is not lent or to an invalid location!');

        //borrowed again, given back where it is
        $service->take($service->getObject($this->object_id), member_id: $member->id);
        $service->giveBack($service->getObject($this->object_id));
        $this->assertSame('Cellar', $service->getObject($this->object_id)->getLocationName());
    }

    /**
     * Objects held by a removed member are given back, and stay where they are stored
     */
    public function testMemberRemovalGivesBackObjects(): void
    {
        $other = new LendObject($this->zdb);
        $other->setName('Not lent');
        $other->store();

        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();
        $service->take($service->getObject($this->object_id), member_id: $member->id);

        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers($member->id));

        $object = $service->getObject($this->object_id);
        $this->assertNull($object->getIdAdh());
        $this->assertNull($object->getRentId());
        $this->assertTrue($service->isAvailable($object));
        $this->assertSame('Shed', $object->getLocationName());

        $rents = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($this->object_id);
        $this->assertCount(1, $rents);
        $this->assertNull($rents[0]->getAdherentId());
        $this->assertNotSame('', $rents[0]->getDateEnd());
        $this->assertSame('Returned on member removal', $rents[0]->getComments());

        $this->assertTrue($service->isAvailable($service->getObject((int)$other->getId())));
    }

    /**
     * Get a raw date, days from today
     *
     * @param int $days Number of days
     */
    private function day(int $days): string
    {
        return (new DateTimeImmutable('today'))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * Log a member in
     *
     * @param array<string,mixed> $mdata Member data
     */
    private function logMember(array $mdata): void
    {
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
    }

    /**
     * Assert reservation is refused
     *
     * @param callable $callback Reservation attempt
     * @param string   $message  Expected message
     * @param string   $log      Expected log entry
     */
    private function assertRefused(callable $callback, string $message, string $log): void
    {
        try {
            $callback();
            $this->fail('Operation has not been refused');
        } catch (LendException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->expectLogEntry(Analog::WARNING, $log);
    }

    /**
     * Members reserve objects for later, on days nobody else has
     */
    public function testReserve(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logMember($this->dataAdherentOne());
        $service = $this->getService();
        $object = $service->getObject($this->object_id);

        //only staff can reserve for someone else
        $rent = $service->reserve(
            object: $object,
            date_begin: $this->day(2),
            date_forecast: $this->day(4),
            member_id: $member_two->id
        );
        $this->assertTrue($rent->isReserved());
        $this->assertSame($member_one->id, $rent->getAdherentId());
        $this->assertSame($this->day(2), $rent->getRawDateBegin());
        $this->assertSame($this->day(4), $rent->getRawDateForecast());
        $this->assertSame(3, $rent->getDays());

        //nothing is paid, and the object is still there
        $this->assertSame(0, $this->countContributions());
        $object = $service->getObject($this->object_id);
        $this->assertTrue($service->isAvailable($object));
        $this->assertNull($object->getRentId());

        $this->login->logout();
        $this->logMember($this->dataAdherentTwo());
        $service = $this->getService();
        $taken = sprintf(
            'This object is already taken from %1$s to %2$s.',
            (new DateTimeImmutable($this->day(2)))->format(__('Y-m-d')),
            (new DateTimeImmutable($this->day(4)))->format(__('Y-m-d'))
        );
        $this->assertRefused(
            fn() => $service->reserve($object, $this->day(4), $this->day(6)),
            $taken,
            'Trying to borrow or reserve an object already taken on these days!'
        );
        $this->assertRefused(
            fn() => $service->reserve($object, $this->day(0), $this->day(10)),
            $taken,
            'Trying to borrow or reserve an object already taken on these days!'
        );

        //right after is fine, localized dates as well
        $rent = $service->reserve(
            $object,
            (new DateTimeImmutable($this->day(5)))->format(__('Y-m-d')),
            $this->day(6)
        );
        $this->assertSame($member_two->id, $rent->getAdherentId());

        $this->assertRefused(
            fn() => $service->reserve($object, $this->day(-1), $this->day(1)),
            'Reservation dates are not valid.',
            'Trying to reserve an object with invalid dates!'
        );
        $this->assertRefused(
            fn() => $service->reserve($object, $this->day(9), $this->day(8)),
            'Reservation dates are not valid.',
            'Trying to reserve an object with invalid dates!'
        );
        $this->assertRefused(
            fn() => $service->reserve($object, 'not a date', $this->day(8)),
            'Reservation dates are not valid.',
            'Trying to reserve an object with invalid dates!'
        );

        $reservations = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getReservationsFor($this->object_id);
        $this->assertCount(2, $reservations);
        $this->assertSame($this->day(2), $reservations[0]->getRawDateBegin());
        $this->assertSame($this->day(5), $reservations[1]->getRawDateBegin());

        //first free days are after both reservations, unless it fits before
        $this->assertSame($this->day(0), $service->getFirstFreeDay($object, 2));
        $this->assertSame($this->day(7), $service->getFirstFreeDay($object, 3));

        //withdrawn objects cannot be reserved
        $inactive = new LendObject($this->zdb, $this->object_id);
        $inactive->setActive(active: false);
        $inactive->store();
        $this->assertRefused(
            fn() => $service->reserve($service->getObject($this->object_id), $this->day(10), $this->day(11)),
            'This object cannot be borrowed.',
            'Trying to reserve an inactive object!'
        );
    }

    /**
     * Members cannot reserve when they cannot borrow
     */
    public function testReserveWhenMemberRentDisabled(): void
    {
        $this->assertTrue($this->preferences->setValue(LendPreferences::ENABLE_MEMBER_RENT_OBJECT, 0, $this->login));
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $service = $this->getService();
        $this->assertRefused(
            fn() => $service->reserve($service->getObject($this->object_id), $this->day(1), $this->day(2)),
            'You do not have rights to borrow objects!',
            'Trying to reserve an object without appropriate rights!'
        );
    }

    /**
     * A borrowed object, or one in maintenance, can be reserved after its expected return
     */
    public function testReserveBorrowedObject(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $service = $this->getService();
        $service->take($service->getObject($this->object_id), $this->day(3), member_id: $member_one->id);
        $object = $service->getObject($this->object_id);
        $this->assertSame($this->day(4), $service->getFirstFreeDay($object, 2));

        $this->assertRefused(
            fn() => $service->reserve(
                object: $object,
                date_begin: $this->day(3),
                date_forecast: $this->day(5),
                member_id: $member_two->id
            ),
            sprintf(
                'This object is already taken from %1$s to %2$s.',
                date(__('Y-m-d')),
                (new DateTimeImmutable($this->day(3)))->format(__('Y-m-d'))
            ),
            'Trying to borrow or reserve an object already taken on these days!'
        );
        $rent = $service->reserve(
            object: $object,
            date_begin: $this->day(4),
            date_forecast: $this->day(5),
            member_id: $member_two->id
        );
        $this->assertSame($member_two->id, $rent->getAdherentId());
        $this->assertSame($this->day(6), $service->getFirstFreeDay($object, 1));

        //giving it back leaves reservations alone
        $service->giveBack($object);
        $reservations = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getReservationsFor($this->object_id);
        $this->assertCount(1, $reservations);
        $this->assertSame($rent->getId(), $reservations[0]->getId());
        $this->assertSame('', $reservations[0]->getDateEnd());

        //an overdue borrowing goes on until it is given back
        $service->take($service->getObject($this->object_id), member_id: $member_one->id);
        $current = new LendRent($this->zdb, (int)$service->getObject($this->object_id)->getRentId());
        $current->setDateBegin($this->day(-5) . ' 10:00:00')->setDateForecast($this->day(-2));
        $current->store();
        $periods = $service->getBusyPeriods($service->getObject($this->object_id));
        $this->assertSame(['begin' => $this->day(-5), 'end' => $this->day(0)], array_slice($periods[0], 0, 2));

        //in maintenance
        $service->giveBack($service->getObject($this->object_id));
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setInMaintenance(in_maintenance: true);
        $object->store();
        $object = $service->getObject($this->object_id);
        $this->assertFalse($service->isAvailable($object));
        $this->assertTrue($service->isReservable($object));
        $service->reserve(
            object: $object,
            date_begin: $this->day(1),
            date_forecast: $this->day(2),
            member_id: $member_one->id
        );
    }

    /**
     * Borrowing is refused on days reserved by someone else, and picks the borrower reservation up
     */
    public function testTakeReservedObject(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $service = $this->getService();
        $object = $service->getObject($this->object_id);
        $rent = $service->reserve(
            object: $object,
            date_begin: $this->day(0),
            date_forecast: $this->day(1),
            member_id: $member_two->id
        );
        $later = $service->reserve(
            object: $object,
            date_begin: $this->day(5),
            date_forecast: $this->day(6),
            member_id: $member_one->id
        );

        //someone else cannot borrow on reserved days
        $this->assertRefused(
            fn() => $service->take($object, $this->day(2), member_id: $member_one->id),
            sprintf(
                'This object is already taken from %1$s to %2$s.',
                date(__('Y-m-d')),
                (new DateTimeImmutable($this->day(1)))->format(__('Y-m-d'))
            ),
            'Trying to borrow or reserve an object already taken on these days!'
        );
        //nor beyond the next reservation
        $this->assertRefused(
            fn() => $service->take($object, $this->day(5), member_id: $member_two->id),
            sprintf(
                'This object is already taken from %1$s to %2$s.',
                (new DateTimeImmutable($this->day(5)))->format(__('Y-m-d')),
                (new DateTimeImmutable($this->day(6)))->format(__('Y-m-d'))
            ),
            'Trying to borrow or reserve an object already taken on these days!'
        );
        $this->assertSame(0, $this->countContributions());

        //the one who reserved picks it up, and pays then
        $this->assertTrue($rent->isPickupDay());
        $this->assertFalse($later->isPickupDay());
        $service->take($object, member_id: $member_two->id);
        $this->assertSame(1, $this->countContributions());
        $object = $service->getObject($this->object_id);
        $this->assertSame($rent->getId(), $object->getRentId());
        $this->assertSame($member_two->id, $object->getIdAdh());

        $picked = new LendRent($this->zdb, (int)$rent->getId());
        $this->assertSame(LendRent::STATE_ONGOING, $picked->getState());
        $this->assertSame($this->day(1), $picked->getRawDateForecast());
        $this->assertCount(1, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getReservationsFor($this->object_id));

        //expired reservations are in nobody's way
        $service->giveBack($object);
        $expired = new LendRent($this->zdb);
        $expired
            ->setObjectId($this->object_id)
            ->setAdherentId($member_two->id)
            ->setState(LendRent::STATE_RESERVED)
            ->setDateBegin($this->day(-3) . ' 00:00:00')
            ->setDateForecast($this->day(-1));
        $expired->store();
        $this->assertFalse($expired->isPickupDay());
        $service->take($service->getObject($this->object_id), $this->day(1), member_id: $member_one->id);
        $this->assertTrue((new LendRent($this->zdb, (int)$expired->getId()))->isReserved());
    }

    /**
     * Members cancel their own reservations, staff any
     */
    public function testCancel(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $service = $this->getService();
        $object = $service->getObject($this->object_id);
        $first = $service->reserve(
            object: $object,
            date_begin: $this->day(1),
            date_forecast: $this->day(2),
            member_id: $member_one->id
        );
        $second = $service->reserve(
            object: $object,
            date_begin: $this->day(3),
            date_forecast: $this->day(4),
            member_id: $member_two->id
        );
        $this->login->logout();

        $this->logMember($this->dataAdherentOne());
        $service = $this->getService();
        $this->assertTrue($service->canCancel($first));
        $this->assertFalse($service->canCancel($second));
        try {
            $service->cancel($second);
            $this->fail('Cancelling someone else reservation has not been refused');
        } catch (LendException $e) {
            $this->assertSame('This reservation cannot be cancelled.', $e->getMessage());
        }
        $this->expectLogEntry(Analog::WARNING, 'without appropriate rights');

        $service->cancel($first);
        $cancelled = new LendRent($this->zdb, (int)$first->getId());
        $this->assertTrue($cancelled->isCancelled());
        $this->assertNotSame('', $cancelled->getDateEnd());
        $this->assertFalse($service->canCancel($cancelled));
        $this->login->logout();

        $this->logSuperAdmin();
        $service = $this->getService();
        $service->cancel($second);
        $this->assertSame([], (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getReservationsFor($this->object_id));
        //cancelled reservations are not returned borrowings
        $this->assertSame([], (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getReturnedBy($member_one->id));
    }

    /**
     * Reservations of a removed member are cancelled
     */
    public function testMemberRemovalCancelsReservations(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();
        $rent = $service->reserve(
            object: $service->getObject($this->object_id),
            date_begin: $this->day(1),
            date_forecast: $this->day(2),
            member_id: $member->id
        );

        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers($member->id));

        $cancelled = new LendRent($this->zdb, (int)$rent->getId());
        $this->assertTrue($cancelled->isCancelled());
        $this->assertNull($cancelled->getAdherentId());
        $this->assertSame('Cancelled on member removal', $cancelled->getComments());
    }

    /**
     * When staff accept requests, members ask, and staff accept or decline
     */
    public function testRequests(): void
    {
        $this->assertTrue($this->preferences->setValue(LendPreferences::VALIDATE_REQUESTS, 1, $this->login));
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $rents = new \GaletteObjectsLend\Repository\Rents($this->zdb);

        $this->logMember($this->dataAdherentOne());
        $service = $this->getService();
        $object = $service->getObject($this->object_id);
        $this->assertTrue($service->mustRequest());

        //borrowing and reserving directly is refused
        $this->assertRefused(
            fn() => $service->take($object, $this->day(1)),
            'Staff have to accept your request first.',
            'Trying to borrow or reserve an object without asking staff!'
        );
        $this->assertRefused(
            fn() => $service->reserve($object, $this->day(1), $this->day(2)),
            'Staff have to accept your request first.',
            'Trying to borrow or reserve an object without asking staff!'
        );

        //today, for the object default days, when no date is given
        $request = $service->request($object, '', '');
        $this->assertTrue($request->isRequested());
        $this->assertSame($member_one->id, $request->getAdherentId());
        $this->assertSame($this->day(0), $request->getRawDateBegin());
        $this->assertSame($this->day(1), $request->getRawDateForecast());
        $this->assertSame(0, $this->countContributions());
        $this->assertTrue($service->isAvailable($service->getObject($this->object_id)));
        $this->assertNull($service->getPickup($object, (int)$member_one->id));

        //requested days are kept
        $later = $service->request($object, $this->day(5), $this->day(6));
        $this->assertSame(2, $rents->countRequests());
        $this->assertRefused(
            fn() => $service->request($object, $this->day(6), $this->day(8)),
            sprintf(
                'This object is already taken from %1$s to %2$s.',
                (new DateTimeImmutable($this->day(5)))->format(__('Y-m-d')),
                (new DateTimeImmutable($this->day(6)))->format(__('Y-m-d'))
            ),
            'Trying to borrow or reserve an object already taken on these days!'
        );

        //members cannot accept their own requests, and can cancel them
        $this->assertFalse($service->canValidate($request));
        $this->assertTrue($service->canCancel($later));
        $this->assertRefused(
            fn() => $service->accept($request),
            'This request cannot be accepted.',
            'Trying to accept request #' . $request->getId() . ' without appropriate rights, or not a request!'
        );
        $this->login->logout();

        //staff never ask
        $this->logSuperAdmin();
        $service = $this->getService();
        $this->assertFalse($service->mustRequest());
        $requests = $rents->getRequests();
        $this->assertCount(2, $requests);
        $this->assertSame('Service object', $requests[0]->getObjectName());
        $this->assertSame(trim($member_one->name . ' ' . $member_one->surname), $requests[0]->getMemberName());

        $service->accept($request);
        $accepted = new LendRent($this->zdb, (int)$request->getId());
        $this->assertTrue($accepted->isReserved());
        $this->assertFalse($service->canValidate($accepted));
        $this->assertRefused(
            fn() => $service->decline($accepted),
            'This request cannot be declined.',
            'Trying to decline request #' . $accepted->getId() . ' without appropriate rights, or not a request!'
        );

        $service->decline($later, 'Under repair');
        $declined = new LendRent($this->zdb, (int)$later->getId());
        $this->assertTrue($declined->isCancelled());
        $this->assertSame('Under repair', $declined->getComments());
        $this->assertSame(0, $rents->countRequests());
        $this->login->logout();

        //an accepted request is picked up, for the days staff accepted
        $this->logMember($this->dataAdherentOne());
        $service = $this->getService();
        $object = $service->getObject($this->object_id);
        $this->assertSame($accepted->getId(), $service->getPickup($object, (int)$member_one->id)?->getId());
        $service->take($object, $this->day(9));
        $object = $service->getObject($this->object_id);
        $this->assertSame($accepted->getId(), $object->getRentId());
        $this->assertSame($this->day(1), (new LendRent($this->zdb, (int)$accepted->getId()))->getRawDateForecast());
        $this->login->logout();

        //a request over is not accepted; one which first day passed starts today
        $this->logMember($this->dataAdherentTwo());
        $service = $this->getService();
        $old = $service->request($object, $this->day(3), $this->day(4));
        $old->setDateBegin($this->day(-2) . ' 00:00:00')->store();
        $over = new LendRent($this->zdb);
        $over
            ->setObjectId($this->object_id)
            ->setAdherentId($member_two->id)
            ->setState(LendRent::STATE_REQUESTED)
            ->setDateBegin($this->day(-3) . ' 00:00:00')
            ->setDateForecast($this->day(-1));
        $over->store();
        $this->login->logout();

        $this->logSuperAdmin();
        $service = $this->getService();
        $this->assertRefused(
            fn() => $service->accept($over),
            'This request cannot be accepted.',
            'Trying to accept a request for an inactive object, or over!'
        );
        //object is borrowed until tomorrow
        $this->assertRefused(
            fn() => $service->accept(new LendRent($this->zdb, (int)$old->getId())),
            sprintf(
                'This object is already taken from %1$s to %2$s.',
                (new DateTimeImmutable($this->day(0)))->format(__('Y-m-d')),
                (new DateTimeImmutable($this->day(1)))->format(__('Y-m-d'))
            ),
            'Trying to borrow or reserve an object already taken on these days!'
        );
        $service->giveBack($service->getObject($this->object_id));
        $service->accept(new LendRent($this->zdb, (int)$old->getId()));
        $this->assertSame($this->day(0), (new LendRent($this->zdb, (int)$old->getId()))->getRawDateBegin());
    }

    /**
     * What changed since an object or a rent was loaded is taken into account
     */
    public function testStale(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();

        //picked up while its cancellation was on its way
        $reservation = $service->reserve(
            object: $service->getObject($this->object_id),
            date_begin: $this->day(0),
            date_forecast: $this->day(1),
            member_id: $member->id
        );
        $stale = new LendRent($this->zdb, (int)$reservation->getId());
        $stale_object = $service->getObject($this->object_id);
        $rent = null;
        $service->take(object: $stale_object, member_id: $member->id, rent: $rent);
        $this->assertInstanceOf(LendRent::class, $rent);
        $this->assertSame($reservation->getId(), $rent->getId());
        $this->events = [];
        $this->assertRefused(
            fn() => $service->cancel($stale),
            'This reservation cannot be cancelled.',
            'or not a reservation!'
        );
        $this->assertSame(LendRent::STATE_ONGOING, (new LendRent($this->zdb, (int)$rent->getId()))->getState());

        //borrowed since it was loaded
        $this->assertRefused(
            fn() => $service->take(object: $stale_object, member_id: $member->id),
            'This object cannot be borrowed.',
            'unavailable object'
        );

        //given back while an email was sent
        $late = new LendRent($this->zdb, (int)$rent->getId());
        $service->giveBack($service->getObject($this->object_id));
        $late->setDateOverdueNotice($this->day(0))->storeNotices();
        $late = new LendRent($this->zdb, (int)$rent->getId());
        $this->assertSame(LendRent::STATE_RETURNED, $late->getState());
        $this->assertNotNull($late->getDateOverdueNotice());
        $this->assertCount(1, $this->events);
    }

    /**
     * Expected return has to be a date, not over yet
     */
    public function testTakeInvalidReturnDate(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();
        foreach (['someday', $this->day(-1)] as $date) {
            $this->assertRefused(
                fn() => $service->take(
                    object: $service->getObject($this->object_id),
                    date_forecast: $date,
                    member_id: $member->id
                ),
                'Borrowing dates are not valid.',
                'invalid expected return date'
            );
        }
        $this->assertFalse($service->isLent($service->getObject($this->object_id)));
    }

    /**
     * Each rent change is emitted once stored, with the rent
     */
    public function testEvents(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $service = $this->getService();

        //nothing is emitted when nothing is stored
        try {
            $service->take(
                object: $service->getObject($this->object_id),
                member_id: $member->id,
                payment_type: 999999
            );
            $this->fail('Take should have failed');
        } catch (LendException) {
            $this->expectLogEntry(Analog::WARNING, 'Unknown payment type 999999');
            $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');
            $this->expectLogEntry(Analog::ERROR, 'Unable to generate contribution for object #' . $this->object_id);
        }
        $this->assertSame([], $this->events);

        $reserved = $service->reserve(
            object: $service->getObject($this->object_id),
            date_begin: $this->day(5),
            date_forecast: $this->day(6),
            member_id: $member->id
        );
        $service->cancel($reserved);

        $service->take($service->getObject($this->object_id), member_id: $member->id);
        $object = $service->getObject($this->object_id);
        $started = (int)$object->getRentId();
        $service->giveBack($object);

        $this->assertSame(
            [
                ['objectslend.rent.reserved', (int)$reserved->getId(), LendRent::STATE_RESERVED],
                ['objectslend.rent.cancelled', (int)$reserved->getId(), LendRent::STATE_CANCELLED],
                ['objectslend.rent.started', $started, LendRent::STATE_ONGOING],
                ['objectslend.rent.returned', $started, LendRent::STATE_RETURNED],
            ],
            $this->events
        );

        //requests
        $this->events = [];
        $this->assertTrue($this->preferences->setValue(LendPreferences::VALIDATE_REQUESTS, 1, $this->login));
        $this->login->logout();
        $this->logMember($this->dataAdherentOne());
        $service = $this->getService();
        $object = $service->getObject($this->object_id);
        $accepted = $service->request($object, $this->day(1), $this->day(2));
        $declined = $service->request($object, $this->day(4), $this->day(5));
        $this->login->logout();

        $this->logSuperAdmin();
        $service = $this->getService();
        $service->accept($accepted);
        $service->decline($declined, 'Not available');

        $this->assertSame(
            [
                ['objectslend.rent.requested', (int)$accepted->getId(), LendRent::STATE_REQUESTED],
                ['objectslend.rent.requested', (int)$declined->getId(), LendRent::STATE_REQUESTED],
                ['objectslend.rent.accepted', (int)$accepted->getId(), LendRent::STATE_RESERVED],
                ['objectslend.rent.declined', (int)$declined->getId(), LendRent::STATE_CANCELLED],
            ],
            $this->events
        );

        //member removal returns objects and cancels reservations
        $this->events = [];
        $service->take($service->getObject($this->object_id), member_id: $member->id);
        $started = (int)$service->getObject($this->object_id)->getRentId();
        $later = $service->reserve(
            object: $service->getObject($this->object_id),
            date_begin: $this->day(8),
            date_forecast: $this->day(9),
            member_id: $member->id
        );
        $this->events = [];
        $service->giveBackMemberObjects((int)$member->id);

        $this->assertSame(
            [
                ['objectslend.rent.returned', $started, LendRent::STATE_RETURNED],
                ['objectslend.rent.cancelled', (int)$accepted->getId(), LendRent::STATE_CANCELLED],
                ['objectslend.rent.cancelled', (int)$later->getId(), LendRent::STATE_CANCELLED],
            ],
            $this->events
        );
    }
}
