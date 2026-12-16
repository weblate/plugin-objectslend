<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Galette\Tests\GaletteRoutingTestCase;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;

use function Safe\strtotime;

/**
 * Statistics controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class StatisticsController extends GaletteRoutingTestCase
{
    protected int $seed = 20261216151023;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();

        $this->zdb->execute($this->zdb->update(LEND_PREFIX . LendObject::TABLE)->set([LendRent::PK => null]));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendRent::TABLE));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendObject::TABLE));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendCategory::TABLE));
        $this->cleanMembers();

        parent::tearDown();
    }

    /**
     * Store an object
     *
     * @param string $name        Object name
     * @param ?int   $category_id Category
     */
    private function object(string $name, ?int $category_id = null): int
    {
        $object = new LendObject($this->zdb);
        $object->setName($name);
        $object->setActive(active: true);
        $object->setPrice(80);
        if ($category_id !== null) {
            $object->setCategoryId($category_id);
        }
        $object->store();
        return (int)$object->getId();
    }

    /**
     * Store a borrowing
     *
     * @param int     $object_id Object
     * @param int     $member_id Borrower
     * @param string  $begin     First day
     * @param string  $forecast  Expected return day
     * @param ?string $end       Return day, for a returned object
     */
    private function rent(int $object_id, int $member_id, string $begin, string $forecast, ?string $end = null): void
    {
        $rent = new LendRent($this->zdb);
        $rent->setObjectId($object_id);
        $rent->setAdherentId($member_id);
        $rent->setDateBegin($begin . ' 10:00:00');
        $rent->setDateForecast($forecast);
        if ($end !== null) {
            $rent->setDateEnd($end . ' 18:00:00');
            $rent->setState(LendRent::STATE_RETURNED);
        }
        $rent->store();

        if ($end === null) {
            $this->zdb->execute(
                $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
                    ->set([LendRent::PK => $rent->getId()])
                    ->where([LendObject::PK => $object_id])
            );
        }
    }

    /**
     * Statistics page
     *
     * @param ?string $period Period
     */
    private function getPage(?string $period = null): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle(
            $this->createRequest(
                route_name: 'objectslend_statistics',
                route_args: $period === null ? [] : ['period' => $period]
            )
        );
    }

    /**
     * Staff see borrowings, most borrowed objects and categories of a period
     */
    public function testStatistics(): void
    {
        $member_id = (int)$this->getMemberOne()->id;
        $category = new LendCategory($this->zdb);
        $category->setName('Tools');
        $category->setActive(active: true);
        $category->store();

        $drill = $this->object('Drill', (int)$category->getId());
        $this->object('Unused ladder', (int)$category->getId());
        $chess = $this->object('Chess');

        //never among the last twelve months
        $old_year = (int)date('Y') - 2;
        $this->rent(
            object_id: $drill,
            member_id: $member_id,
            begin: $old_year . '-03-01',
            forecast: $old_year . '-03-05',
            end: $old_year . '-03-08'
        );
        $this->rent(
            object_id: $chess,
            member_id: $member_id,
            begin: date('Y-m-d', (int)strtotime('-5 days')),
            forecast: date('Y-m-d', (int)strtotime('-1 day'))
        );

        $this->logSuperAdmin();
        $response = $this->getPage();
        $this->assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        $this->assertStringContainsString('Lend statistics', $body);
        $this->assertStringContainsString('aria-current="page"', $body);
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('objectslend_statistics', ['period' => (string)$old_year]) . '"',
            $body
        );
        $this->assertStringContainsString('id="top_objects"', $body);
        $this->assertStringContainsString('2 objects were not borrowed', $body);
        $this->assertStringContainsString('No category', $body);
        //chess is late
        $this->assertMatchesRegularExpression('/red statistic">\s*<div class="value">\s*<a [^>]+>1<\/a>/', $body);

        //that year: drill only, given back late
        $body = (string)$this->getPage((string)$old_year)->getBody();
        $this->assertMatchesRegularExpression('/Drill<\/a>\s*<\/td>\s*<td [^>]+>1<\/td>\s*<td [^>]+>8<\/td>/', $body);
        $this->assertStringContainsString('100 %', $body);
        $this->assertStringContainsString('2 objects were not borrowed', $body);

        //unknown years fall back on the last twelve months
        $body = (string)$this->getPage('1999')->getBody();
        $this->assertStringContainsString('Last twelve months', $body);
        $this->assertMatchesRegularExpression('/class="active item" aria-current="page">\s*Last twelve months/', $body);
    }

    /**
     * Only staff lending objects see statistics
     */
    public function testAccess(): void
    {
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringNotContainsString('Lend statistics', $body);
        $this->assertNotSame(200, $this->getPage()->getStatusCode());

        $this->login->logout();
        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('objectslend_statistics') . '"',
            $body
        );
    }
}
