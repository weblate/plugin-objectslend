<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Entity\tests\units;

use Galette\Tests\GaletteTestCase;

/**
 * Rent tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendRent extends GaletteTestCase
{
    protected int $seed = 20240524220704;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendRent::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendCategory::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $delete->where(['fingerprint' => 'FAKER' . $this->seed]);
        $this->zdb->execute($delete);

        parent::tearDown();
    }

    /**
     * Test empty
     */
    public function testEmpty(): void
    {
        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);
        $this->assertNull($rent->getId());
        $this->assertNull($rent->getObjectId());
        $this->assertNull($rent->getAdherentId());
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $rent->getDateBegin());
        $this->assertSame('', $rent->getDateForecast());
        $this->assertSame('', $rent->getDateEnd());
        $this->assertSame('', $rent->getComments());
    }

    /**
     * Test add and update
     */
    public function testCrud(): void
    {
        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('Test object');
        $object->store();
        $oid = $object->getId();

        $bdate = new \DateTime('2024-05-22 19:46:21');
        $rent->setDateBegin($bdate->format('Y-m-d H:i:s'));
        $rent->setObjectId($oid);
        $rent->setComments('Test comment');
        $rent->store();
        $rent_id = $rent->getId();

        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb, $rent_id);
        $this->assertNull($rent->getAdherentId());

        //update rent
        $member = $this->getMemberOne();
        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb, $rent_id);
        $rent->setAdherentId($member->id);
        $rent->store();

        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb, $rent_id);
        $this->assertSame($member->id, $rent->getAdherentId());

        //another (older) rent
        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);
        $bdate = new \DateTime('2024-05-22 19:46:21');
        $bdate->sub(new \DateInterval('P2Y'));
        $rent->setDateBegin($bdate->format('Y-m-d H:i:s'));
        $rent2_edate = clone $bdate;
        $rent2_edate->add(new \DateInterval('P1Y'));
        $rent->setDateEnd($rent2_edate->format('Y-m-d H:i:s'));
        $rent->setDateForecast($rent2_edate->format('Y-m-d'));
        $rent->setObjectId($oid);
        $rent->setComments('Test 2 comment');
        $rent->store();
        $rent2_id = $rent->getId();
        $this->assertNotEquals($rent_id, $rent2_id);
        $this->assertSame($rent2_edate->format('Y-m-d'), $rent->getDateForecast());
        //with an end date, it is no longer ongoing
        $this->assertSame(\GaletteObjectsLend\Entity\LendRent::STATE_RETURNED, $rent->getState());
        $this->assertSame(
            \GaletteObjectsLend\Entity\LendRent::STATE_RETURNED,
            (new \GaletteObjectsLend\Entity\LendRent($this->zdb, (int)$rent2_id))->getState()
        );

        $object_rents = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($oid);
        $this->assertCount(2, $object_rents);

        //only last
        $object_rents = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($oid, only_last: true);
        $this->assertCount(1, $object_rents);

        //close all rents
        (new \GaletteObjectsLend\Repository\Rents($this->zdb))->closeAllForObject($oid, 'Now closed.');

        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb, $rent_id);
        //comment is added to existing one
        $this->assertSame("Test comment\nNow closed.", $rent->getComments());

        //had an end_date, should not be modified
        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb, $rent2_id);
        $this->assertEquals($rent2_edate->format('Y-m-d H:i'), $rent->getDateEnd());
        $this->assertSame('Test 2 comment', $rent->getComments());

        //cleanup to avoid constraint errors
        $object->delete();
    }

    /**
     * Rent days run from begin to expected return, both included
     */
    public function testGetDays(): void
    {
        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);
        $this->assertSame(1, $rent->getDays());

        $days = function (string $forecast): int {
            $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);
            $rent->setDateBegin('2026-12-16 10:00:00');
            $rent->setDateForecast($forecast);
            return $rent->getDays();
        };
        $this->assertSame(3, $days('2026-12-18'));
        $this->assertSame(1, $days('2026-12-16'));
        //a return before the begin date still counts one day
        $this->assertSame(1, $days('2026-12-10'));
    }
}
