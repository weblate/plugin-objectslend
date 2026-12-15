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

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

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
            access: $this->container->get(\Galette\Access\AccessControl::class)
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
}
