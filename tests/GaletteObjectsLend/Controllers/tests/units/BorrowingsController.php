<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Galette\Tests\GaletteRoutingTestCase;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\LendPreferences;
use Safe\DateTime;

/**
 * Borrowings controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class BorrowingsController extends GaletteRoutingTestCase
{
    protected int $seed = 20261216104512;
    protected bool $load_plugins = true;

    private mixed $orig_member_rent;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->orig_member_rent = $this->preferences->getPluginValue(LendPreferences::ENABLE_MEMBER_RENT_OBJECT);
        $this->assertTrue($this->preferences->setValue(LendPreferences::ENABLE_MEMBER_RENT_OBJECT, 1, $this->login));
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        $this->preferences->setValue(LendPreferences::ENABLE_MEMBER_RENT_OBJECT, $this->orig_member_rent, $this->login);

        $this->zdb->execute($this->zdb->update(LEND_PREFIX . LendObject::TABLE)->set([LendRent::PK => null]));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendRent::TABLE));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendObject::TABLE));
        $this->cleanMembers();

        parent::tearDown();
    }

    /**
     * Store an object borrowed by a member
     *
     * @param string  $name      Object name
     * @param int     $member_id Borrower
     * @param string  $forecast  Expected return day, relative to today
     * @param ?string $end       Return date, relative to today, for a returned object
     */
    private function borrow(string $name, int $member_id, string $forecast, ?string $end = null): int
    {
        $object = new LendObject($this->zdb);
        $object->setName($name);
        $object->setActive(active: true);
        $object->store();

        $rent = new LendRent($this->zdb);
        $rent->setObjectId($object->getId());
        $rent->setAdherentId($member_id);
        $rent->setDateBegin((new DateTime('-10 days'))->format('Y-m-d H:i:s'));
        $rent->setDateForecast((new DateTime($forecast))->format('Y-m-d'));
        if ($end !== null) {
            $rent->setDateEnd((new DateTime($end))->format('Y-m-d H:i:s'));
        }
        $rent->store();

        if ($end === null) {
            $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
                ->set([LendRent::PK => $rent->getId()])
                ->where([LendObject::PK => $object->getId()]);
            $this->zdb->execute($update);
        }
        return (int)$object->getId();
    }

    /**
     * Log in member one
     */
    private function logMemberOne(): void
    {
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
    }

    /**
     * Borrowings page of a member
     *
     * @param int $member_id Member ID
     */
    private function getPage(int $member_id): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle(
            $this->createRequest(route_name: 'objectslend_member_borrowings', route_args: ['id' => (string)$member_id])
        );
    }

    /**
     * Members see what they hold, and what they gave back
     */
    public function testOwnBorrowings(): void
    {
        $member_id = (int)$this->getMemberOne()->id;
        $late = $this->borrow('Late tent', $member_id, '-2 days');
        $this->borrow('Drill', $member_id, '+3 days');
        $this->borrow(name: 'Old ladder', member_id: $member_id, forecast: '-5 days', end: '-4 days');
        $other = (int)$this->getMemberTwo()->id;
        $this->borrow('Someone else bike', $other, '+1 day');

        $this->logMemberOne();
        $response = $this->getPage($member_id);
        $this->assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        $this->assertStringContainsString('My borrowings', $body);
        $this->assertStringContainsString('Late tent', $body);
        $this->assertStringContainsString('Drill', $body);
        $this->assertStringContainsString('Old ladder', $body);
        $this->assertStringNotContainsString('Someone else bike', $body);
        $this->assertSame(1, substr_count($body, '<span class="ui red label">Overdue</span>'));
        //late one first
        $this->assertLessThan(strpos($body, 'Drill'), strpos($body, 'Late tent'));

        //given back in one click
        $this->assertStringContainsString(
            'action="' . $this->routeparser->urlFor('objectslend_object_doreturn', ['id' => (string)$late]) . '"',
            $body
        );
        $request = $this->createRequest(
            route_name: 'objectslend_object_doreturn',
            route_args: ['id' => (string)$late],
            method: 'POST'
        )->withParsedBody(['borrowings_of' => (string)$member_id]);
        $response = $this->app->handle($request);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_member_borrowings', ['id' => (string)$member_id])],
            $response->getHeader('Location')
        );
        $this->assertNull((new LendObject($this->zdb, $late))->getRentId());

        $body = (string)$this->getPage($member_id)->getBody();
        $this->assertStringNotContainsString('<span class="ui red label">Overdue</span>', $body);

        //no give back when members may not borrow
        $this->assertTrue($this->preferences->setValue(LendPreferences::ENABLE_MEMBER_RENT_OBJECT, 0, $this->login));
        $body = (string)$this->getPage($member_id)->getBody();
        $this->assertStringContainsString('Drill', $body);
        $this->assertStringNotContainsString('Give back', $body);
    }

    /**
     * Members cannot see other members borrowings, nor unknown members ones
     */
    public function testOtherMemberBorrowings(): void
    {
        $this->getMemberOne();
        $other = (int)$this->getMemberTwo()->id;
        $this->borrow('Someone else bike', $other, '+1 day');

        $this->logMemberOne();
        $response = $this->getPage($other);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame([$this->routeparser->urlFor('objectslend_objects')], $response->getHeader('Location'));

        $this->login->logout();
        $this->logSuperAdmin();
        $response = $this->getPage($other + 1000);
        $this->assertSame(301, $response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No member #' . ($other + 1000));
    }

    /**
     * Staff see any member borrowings, and choose where returned objects go
     */
    public function testStaffBorrowings(): void
    {
        $member = $this->getMemberOne();
        $member_id = (int)$member->id;
        $object_id = $this->borrow('Late tent', $member_id, '-2 days');

        $this->logSuperAdmin();
        $response = $this->getPage($member_id);
        $this->assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        $this->assertStringContainsString('Borrowings of ' . $member->sfullname, $body);
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('objectslend_object_take', ['action' => 'return', 'id' => (string)$object_id]) . '"',
            $body
        );
        $this->assertStringNotContainsString('name="borrowings_of"', $body);
        //superadmin is no member
        $this->assertStringNotContainsString('My borrowings', $body);
    }

    /**
     * Borrowings are reached from the menu, the dashboard and the member card
     */
    public function testEntryPoints(): void
    {
        $member_id = (int)$this->getMemberOne()->id;
        $url = $this->routeparser->urlFor('objectslend_member_borrowings', ['id' => (string)$member_id]);

        $this->logMemberOne();
        $body = (string)$this->app->handle($this->createRequest(route_name: 'dashboard'))->getBody();
        $this->assertStringContainsString('href="' . $url . '"', $body);
        $this->assertStringContainsString('data-emoji="package"', $body);

        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('My borrowings', $body);
        $this->assertStringContainsString('href="' . $url . '"', $body);

        //staff, from the member card
        $this->login->logout();
        $this->logSuperAdmin();
        $body = (string)$this->app->handle(
            $this->createRequest(route_name: 'member', route_args: ['id' => (string)$member_id])
        )->getBody();
        $this->assertStringContainsString('Borrowed objects', $body);
        $this->assertStringContainsString('href="' . $url . '"', $body);
    }

    /**
     * Store a reservation
     *
     * @param string $name      Object name
     * @param int    $member_id Member who reserved
     * @param int    $begin     First day, from today
     * @param int    $end       Last day, from today
     */
    private function reserve(string $name, int $member_id, int $begin, int $end): LendRent
    {
        $object = new LendObject($this->zdb);
        $object->setName($name);
        $object->setActive(active: true);
        $object->store();

        $rent = new LendRent($this->zdb);
        $rent
            ->setObjectId((int)$object->getId())
            ->setAdherentId($member_id)
            ->setState(LendRent::STATE_RESERVED)
            ->setDateBegin((new DateTime(sprintf('%+d days', $begin)))->format('Y-m-d 00:00:00'))
            ->setDateForecast((new DateTime(sprintf('%+d days', $end)))->format('Y-m-d'));
        $rent->store();
        return $rent;
    }

    /**
     * Cancel request
     *
     * @param LendRent $rent Reservation
     */
    private function cancelRequest(LendRent $rent): \Slim\Psr7\Request
    {
        return $this->createRequest(
            route_name: 'objectslend_reservation_docancel',
            route_args: ['id' => (string)$rent->getId()],
            method: 'POST'
        )->withParsedBody([]);
    }

    /**
     * Members see their reservations, pick them up and cancel them
     */
    public function testReservations(): void
    {
        $member_id = (int)$this->getMemberOne()->id;
        $other = (int)$this->getMemberTwo()->id;
        $today = $this->reserve(name: 'Canoe', member_id: $member_id, begin: 0, end: 1);
        $later = $this->reserve(name: 'Tent', member_id: $member_id, begin: 5, end: 6);
        $someone_else = $this->reserve(name: 'Bike', member_id: $other, begin: 1, end: 2);

        $this->logMemberOne();
        $body = (string)$this->getPage($member_id)->getBody();
        $this->assertStringContainsString('Reservations', $body);
        $this->assertStringContainsString('Canoe', $body);
        $this->assertStringContainsString('Tent', $body);
        $this->assertStringNotContainsString('Bike', $body);
        $this->assertSame(1, substr_count($body, '?reservation='));
        $this->assertStringContainsString('?reservation=' . $today->getId(), $body);
        $this->assertStringContainsString('Borrow now', $body);
        $this->assertSame(2, substr_count($body, 'Cancel reservation'));

        //not someone else one
        $response = $this->app->handle($this->cancelRequest($someone_else));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_objects')]],
            $response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['This reservation cannot be cancelled.']]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'without appropriate rights');
        $this->assertTrue((new LendRent($this->zdb, (int)$someone_else->getId()))->isReserved());

        $response = $this->app->handle($this->cancelRequest($later));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_member_borrowings', ['id' => (string)$member_id])]],
            $response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Reservation of Tent has been cancelled.']]);
        $this->assertTrue((new LendRent($this->zdb, (int)$later->getId()))->isCancelled());
        $this->login->logout();

        //staff lend it, and cancel any
        $this->logSuperAdmin();
        $body = (string)$this->getPage($member_id)->getBody();
        $this->assertStringContainsString('Lend now', $body);
        $this->assertStringNotContainsString('Tent', $body);
        $this->app->handle($this->cancelRequest($someone_else));
        $this->expectFlashData(['success_detected' => ['Reservation of Bike has been cancelled.']]);
        $this->assertTrue((new LendRent($this->zdb, (int)$someone_else->getId()))->isCancelled());
    }
}
