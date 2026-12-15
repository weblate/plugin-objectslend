<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Analog\Analog;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendStatus;
use GaletteObjectsLend\LendPreferences;
use Safe\DateTime;

/**
 * Objects controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ObjectsController extends GaletteRoutingTestCase
{
    protected int $seed = 20260922190512;
    protected bool $load_plugins = true;

    private int $instock_status;
    private int $lent_status;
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

        //installation scripts add example statuses
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendStatus::TABLE));

        $status = new LendStatus($this->zdb);
        $status->setText('In stock');
        $status->setInStock(in_stock: true);
        $status->setActive(active: true);
        $status->store();
        $this->instock_status = $status->getId();

        $status = new LendStatus($this->zdb);
        $status->setText('Lent');
        $status->setInStock(in_stock: false);
        $status->setActive(active: true);
        $status->store();
        $this->lent_status = $status->getId();

        $object = new LendObject($this->zdb);
        $object->setName('Test object');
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

        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE);
        $update->set([LendRent::PK => null]);
        $this->zdb->execute($update);

        $delete = $this->zdb->delete(LEND_PREFIX . LendRent::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendObject::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendStatus::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(\Galette\Entity\Contribution::TABLE);
        $delete->where->like('info_cotis', 'Rent of %');
        $this->zdb->execute($delete);
        $this->cleanMembers();

        parent::tearDown();
    }

    /**
     * Set plugin preferences
     *
     * @param bool $member_rent  Allow members to borrow objects
     * @param bool $auto_contrib Generate a contribution on borrow
     */
    private function setPrefs(bool $member_rent, bool $auto_contrib = false): void
    {
        $values = [
            LendPreferences::ENABLE_MEMBER_RENT_OBJECT => (int)$member_rent,
            LendPreferences::AUTO_GENERATE_CONTRIBUTION => (int)$auto_contrib,
            LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID => 5,
            LendPreferences::GENERATED_CONTRIB_INFO_TEXT => 'Rent of {NAME} ({SERIAL_NUMBER})',
        ];
        foreach ($values as $name => $value) {
            $this->assertTrue($this->preferences->setValue($name, $value, $this->login));
        }
    }

    /**
     * Log in given member
     *
     * @param array<string,mixed> $mdata Member data
     */
    private function logMember(array $mdata): void
    {
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
    }

    /**
     * Get the rent the test object points to
     */
    private function getObjectRentId(): ?int
    {
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        $select->where([LendObject::PK => $this->object_id]);
        $rent_id = $this->zdb->execute($select)->current()[LendRent::PK];
        return $rent_id === null ? null : (int)$rent_id;
    }

    /**
     * Get stored contributions
     *
     * @return array<int, array<string, mixed>>
     */
    private function getContributions(): array
    {
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $contribs = [];
        foreach ($this->zdb->execute($select) as $row) {
            $contribs[] = $row->getArrayCopy();
        }
        return $contribs;
    }

    /**
     * Lend test object to a member, bypassing controller
     *
     * @param int $member_id Member ID
     */
    private function lendObject(int $member_id): void
    {
        $rent = new LendRent($this->zdb);
        $rent->setObjectId($this->object_id);
        $rent->setStatusId($this->lent_status);
        $rent->setAdherentId($member_id);
        //make sure the rent is older than the ones created from controller
        $rent->setDateBegin((new DateTime('-1 day'))->format('Y-m-d H:i:s'));
        $this->storeCurrentRent($rent);
    }

    /**
     * Store a rent as the test object current one, bypassing controller
     *
     * @param LendRent $rent Rent
     */
    private function storeCurrentRent(LendRent $rent): void
    {
        $rent->store();
        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set([LendRent::PK => $rent->getId()])
            ->where([LendObject::PK => $this->object_id]);
        $this->zdb->execute($update);
    }

    /**
     * Get rents of test object, most recent first
     *
     * @return LendRent[]
     */
    private function getRents(): array
    {
        return (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($this->object_id);
    }

    /**
     * Build a take request
     *
     * @param array<string,mixed> $data Posted data
     */
    private function takeRequest(array $data): \Slim\Psr7\Request
    {
        $request = $this->createRequest(
            route_name: 'objectslend_object_dotake',
            route_args: ['id' => (string)$this->object_id],
            method: 'POST'
        );
        return $request->withParsedBody(
            $data + [
                'status' => (string)$this->lent_status,
                'expected_return' => date('Y-m-d'),
                'mode' => ''
            ]
        );
    }

    /**
     * Build a return request
     *
     * @param array<string,mixed> $data Posted data
     */
    private function returnRequest(array $data = []): \Slim\Psr7\Request
    {
        $request = $this->createRequest(
            route_name: 'objectslend_object_doreturn',
            route_args: ['id' => (string)$this->object_id],
            method: 'POST'
        );
        return $request->withParsedBody(
            $data + [
                'status' => (string)$this->instock_status,
                'mode' => ''
            ]
        );
    }

    /**
     * A simple member cannot borrow in the name of someone else
     */
    public function testMemberCannotTakeForAnotherMember(): void
    {
        $this->setPrefs(member_rent: true);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => (string)$member_two->id])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);

        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());
    }

    /**
     * Staff can borrow in the name of a member
     */
    public function testAdminTakeForAMember(): void
    {
        $this->setPrefs(member_rent: false);
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => (string)$member_one->id])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);

        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());
    }

    /**
     * An object already lent cannot be borrowed again
     */
    public function testTakeLentObject(): void
    {
        $this->setPrefs(member_rent: true);
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $mdata = $this->dataAdherentTwo();
        $this->getMemberTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->takeRequest([]));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_objects')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['This object cannot be borrowed.']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to borrow an unavailable object');

        //current lend has not been closed
        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());
        $this->assertSame('', $rents[0]->getDateEnd());
    }

    /**
     * Borrowing requires a "not in stock" status
     */
    public function testTakeWithInStockStatus(): void
    {
        $this->setPrefs(member_rent: false);

        $this->logSuperAdmin();
        $test_response = $this->app->handle(
            $this->takeRequest(['status' => (string)$this->instock_status])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['This object cannot be borrowed.']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to borrow an unavailable object');
        $this->assertCount(0, $this->getRents());
    }

    /**
     * Staff can always give an object back
     */
    public function testAdminReturnWhenMemberRentDisabled(): void
    {
        $this->setPrefs(member_rent: false);
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->returnRequest());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Test object has been returned :)']]);

        $rents = $this->getRents();
        $this->assertCount(2, $rents);
        $this->assertTrue($rents[0]->isInStock());
    }

    /**
     * A member can only give back objects they hold
     */
    public function testMemberReturnObjectHeldByAnotherMember(): void
    {
        $this->setPrefs(member_rent: true);
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $mdata = $this->dataAdherentTwo();
        $this->getMemberTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->returnRequest());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have rights to return objects!']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object without appropriate rights!');
        $this->assertCount(1, $this->getRents());
    }

    /**
     * A member gives back an object they hold
     */
    public function testMemberReturnOwnObject(): void
    {
        $this->setPrefs(member_rent: true);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->returnRequest());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Test object has been returned :)']]);
        $this->assertCount(2, $this->getRents());
    }

    /**
     * Comment of the return form goes on the closed rent, whatever its length
     */
    public function testReturnComments(): void
    {
        $this->setPrefs(member_rent: true);
        $this->logSuperAdmin();
        $this->lendObject($this->getMemberOne()->id);

        $test_response = $this->app->handle($this->returnRequest(['comments' => ' Back, all good ']));
        $this->assertSame(301, $test_response->getStatusCode());
        $closed = array_values(array_filter($this->getRents(), fn($rent) => $rent->getDateEnd() !== ''));
        $this->assertCount(1, $closed);
        $this->assertSame('Back, all good', $closed[0]->getComments());

        $this->lendObject($this->getMemberOne()->id);
        $this->app->handle($this->returnRequest(['comments' => str_repeat('é', 250)]));
        $comments = array_map(fn($rent) => $rent->getComments(), $this->getRents());
        $this->assertContains(str_repeat('é', 250), $comments);
    }

    /**
     * Giving back requires an "in stock" status, and a lent object
     */
    public function testReturnInvalid(): void
    {
        $this->setPrefs(member_rent: false);
        $this->logSuperAdmin();

        //object is not lent
        $test_response = $this->app->handle($this->returnRequest());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['This object cannot be returned.']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object that is not lent');
        $this->assertCount(0, $this->getRents());

        //wrong status
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);
        $test_response = $this->app->handle(
            $this->returnRequest(['status' => (string)$this->lent_status])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['This object cannot be returned.']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object that is not lent');
        $this->assertCount(1, $this->getRents());
    }

    /**
     * Count stored objects
     */
    private function countObjects(): int
    {
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Opening the clone link only asks for a confirmation
     */
    public function testCloneAsksConfirmation(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(
            route_name: 'objectslend_object_clone',
            route_args: ['id' => (string)$this->object_id]
        );
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString(
            'action="' . $this->routeparser->urlFor('objectslend_object_doclone', ['id' => (string)$this->object_id])
                . '" method="post"',
            (string)$test_response->getBody()
        );
        $this->assertSame(1, $this->countObjects());
    }

    /**
     * Confirming the clone stores a copy
     */
    public function testDoClone(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(
            route_name: 'objectslend_object_doclone',
            route_args: ['id' => (string)$this->object_id],
            method: 'POST'
        );
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(2, $this->countObjects());
    }

    /**
     * Objects can be searched on another field than their name
     */
    public function testFilterOnField(): void
    {
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setSerialNumber('SN-4242');
        $object->store();

        $this->logSuperAdmin();
        $request = $this->createRequest(
            route_name: 'objectslend_filter_objects',
            method: 'POST'
        );
        $request = $request->withParsedBody([
            'filter_str' => '4242',
            'field_filter' => (string)\GaletteObjectsLend\Repository\Objects::FILTER_SERIAL
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());

        $filters = $this->session->plugin_objectslend_objects_filter;
        $this->assertSame(\GaletteObjectsLend\Repository\Objects::FILTER_SERIAL, $filters->field_filter);

        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $list = $objects->getObjectsList(as_objects: true);
        $this->assertCount(1, $list);
    }

    /**
     * Category is chosen from the search form, empty value for all
     */
    public function testFilterOnCategory(): void
    {
        $this->logSuperAdmin();
        foreach (['42' => 42, '' => null] as $posted => $expected) {
            $request = $this->createRequest(route_name: 'objectslend_filter_objects', method: 'POST')
                ->withParsedBody(['filter_str' => '', 'category_filter' => (string)$posted]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertSame($expected, $this->session->plugin_objectslend_objects_filter->category_filter);
        }
    }

    /**
     * Objects are ordered from columns headers
     */
    public function testOrder(): void
    {
        $this->logSuperAdmin();
        //serial numbers are in another order than names and ids
        foreach (['Drill' => 'SN-2', 'Canoe' => 'SN-3', 'Tent' => 'SN-1'] as $name => $serial_number) {
            $object = new LendObject($this->zdb);
            $object->setName($name)->setSerialNumber($serial_number);
            $object->store();
        }

        $args = ['option' => 'order', 'value' => (string)\GaletteObjectsLend\Repository\Objects::ORDERBY_SERIAL];
        $orders = [];
        for ($i = 0; $i < 2; ++$i) {
            $test_response = $this->app->handle($this->createRequest(route_name: 'objectslend_objects', route_args: $args));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            \Safe\preg_match_all('#<strong>(Drill|Canoe|Tent)</strong>#', (string)$test_response->getBody(), $matches);
            $orders[] = $matches[1];
        }

        //lowest first, then the other way round when the same header is used again
        $this->assertSame([['Tent', 'Drill', 'Canoe'], ['Canoe', 'Drill', 'Tent']], $orders);

        $this->session->plugin_objectslend_objects_filter->reinit();
    }

    /**
     * Add an object from the form
     *
     * @param string $first_status First status posted
     */
    private function addObject(string $first_status): LendObject
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(
            route_name: 'objectslend_object_action_add',
            method: 'POST'
        );
        $request = $request->withParsedBody([
            'name' => 'New object',
            'description' => '',
            'serial' => '',
            'price' => '',
            'rent_price' => '',
            'dimension' => '',
            'weight' => '',
            '1st_status' => $first_status
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());

        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        $select->where(['name' => 'New object']);
        $result = $this->zdb->execute($select);
        $this->assertSame(1, $result->count());
        return new LendObject($this->zdb, (int)$result->current()[LendObject::PK]);
    }

    /**
     * No rent is stored when no first status has been chosen
     */
    public function testAddWithoutFirstStatus(): void
    {
        $object = $this->addObject('0');
        $this->assertCount(0, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($object->getId()));
    }

    /**
     * A rent is stored with the chosen first status
     */
    public function testAddWithFirstStatus(): void
    {
        $object = $this->addObject((string)$this->instock_status);
        $rents = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($object->getId());
        $this->assertCount(1, $rents);
        $this->assertSame($this->instock_status, $rents[0]->getStatusId());
    }

    /**
     * On error, the edit form is displayed again with posted values
     */
    public function testAddWithInvalidFirstStatus(): void
    {
        $object = $this->addObject('999999');
        $this->expectFlashData(['error_detected' => ['This status cannot be set.']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to change an object status to an invalid one!');
        $this->assertCount(0, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject($object->getId()));
        $this->assertSame('New object', $this->session->{'form_values_objectslend_object_' . $object->getId()}['name']);

        //object has been stored: posted values go to its edit form
        $request = $this->createRequest(
            route_name: 'objectslend_object_edit',
            route_args: ['id' => (string)$object->getId()]
        );
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('value="New object"', (string)$test_response->getBody());
        $this->assertNull($this->session->objectslend_object_data ?? null);
    }

    /**
     * A simple member cannot borrow when members are not allowed to
     */
    public function testMemberCannotTakeWhenMemberRentDisabled(): void
    {
        $this->setPrefs(member_rent: false);
        $mdata = $this->dataAdherentOne();
        $this->getMemberOne();

        $this->logMember($mdata);
        $test_response = $this->app->handle($this->takeRequest([]));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_objects')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['You do not have rights to borrow objects!']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to borrow an object without appropriate rights!');
        $this->assertCount(0, $this->getRents());
    }

    /**
     * Staff can borrow in the name of a member, even when members are not allowed to
     */
    public function testStaffTakeForAMember(): void
    {
        $this->setPrefs(member_rent: false);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->getStaffMember($member_one);

        $this->logMember($mdata);
        $this->assertTrue($this->login->isStaff());
        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => (string)$member_two->id])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);

        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($member_two->id, $rents[0]->getAdherentId());
    }

    /**
     * Staff borrows for themselves when no member is chosen
     */
    public function testStaffTakeForThemselves(): void
    {
        $this->setPrefs(member_rent: false);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $this->getStaffMember($member_one);

        $this->logMember($mdata);
        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => ''])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);

        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());
    }

    /**
     * An inactive object cannot be borrowed
     */
    public function testTakeInactiveObject(): void
    {
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setActive(active: false);
        $object->store();
        $this->setPrefs(member_rent: false);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->takeRequest([]));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['This object cannot be borrowed.']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to borrow an unavailable object');
        $this->assertCount(0, $this->getRents());
    }

    /**
     * Borrowing closes the current rent, and the object points to the new one
     */
    public function testTakeClosesCurrentRent(): void
    {
        $this->setPrefs(member_rent: true);
        $rent = new LendRent($this->zdb);
        $rent->setObjectId($this->object_id);
        $rent->setStatusId($this->instock_status);
        $rent->setDateBegin((new \DateTime('-1 day'))->format('Y-m-d H:i:s'));
        $this->storeCurrentRent($rent);

        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $this->logMember($mdata);
        $test_response = $this->app->handle(
            $this->takeRequest(['expected_return' => '2030-01-15'])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);

        $rents = $this->getRents();
        $this->assertCount(2, $rents);
        //new rent
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());
        $this->assertSame($this->lent_status, $rents[0]->getStatusId());
        $this->assertFalse($rents[0]->isInStock());
        $this->assertSame('', $rents[0]->getDateEnd());
        $this->assertStringStartsWith('2030-01-15', $rents[0]->getDateForecast());
        $this->assertSame($rents[0]->getId(), $this->getObjectRentId());
        //previous one is closed
        $this->assertSame($rent->getId(), $rents[1]->getId());
        $this->assertNotSame('', $rents[1]->getDateEnd());
    }

    /**
     * An ajax borrow answers with JSON
     */
    public function testTakeAjax(): void
    {
        $this->setPrefs(member_rent: false);
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->takeRequest(['mode' => 'ajax']));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['success' => 'true'], json_decode((string)$test_response->getBody(), associative: true));
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);
        $this->assertCount(1, $this->getRents());
    }

    /**
     * Set test object prices
     *
     * @param float $rent_price Rent price
     */
    private function setRentPrice(float $rent_price): void
    {
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setRentPrice($rent_price);
        $object->setSerialNumber('SN-42');
        $object->store();
    }

    /**
     * Staff can set the price of the generated contribution
     */
    public function testTakeGeneratesContributionWithPostedPrice(): void
    {
        $this->setPrefs(member_rent: false, auto_contrib: true);
        $this->setRentPrice(3.5);
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $test_response = $this->app->handle(
            $this->takeRequest([
                \Galette\Entity\Adherent::PK => (string)$member_one->id,
                'amount' => '12,50',
                'payment_type' => (string)\Galette\Entity\PaymentType::CASH
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => [
            'Contribution has been successfully stored',
            'You have just borrowed Test object :)'
        ]]);

        $contribs = $this->getContributions();
        $this->assertCount(1, $contribs);
        $this->assertEquals(12.5, $contribs[0]['montant_cotis']);
        $this->assertSame($member_one->id, (int)$contribs[0][\Galette\Entity\Adherent::PK]);
        $this->assertSame(5, (int)$contribs[0][\Galette\Entity\ContributionsTypes::PK]);
        $this->assertSame(\Galette\Entity\PaymentType::CASH, (int)$contribs[0]['type_paiement_cotis']);
        $this->assertSame('Rent of Test object (SN-42)', $contribs[0]['info_cotis']);
    }

    /**
     * Test a member borrowing a paid object gets a contribution at the object price
     */
    public function testMemberTakeGeneratesContribution(): void
    {
        $this->setPrefs(member_rent: true, auto_contrib: true);
        $this->setRentPrice(3.5);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();

        $this->logMember($mdata);
        $test_response = $this->app->handle(
            $this->takeRequest([
                //members cannot change the amount
                'amount' => '0,01',
                'payment_type' => (string)\Galette\Entity\PaymentType::CASH
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => [
            'Contribution has been successfully stored',
            'You have just borrowed Test object :)'
        ]]);

        $contribs = $this->getContributions();
        $this->assertCount(1, $contribs);
        $this->assertEquals(3.5, $contribs[0]['montant_cotis']);
        $this->assertSame($member_one->id, (int)$contribs[0][\Galette\Entity\Adherent::PK]);
        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());
    }

    /**
     * A price per day is paid for each rent day, the expected return one included
     */
    public function testMemberTakePaysPerDay(): void
    {
        $this->setPrefs(member_rent: true, auto_contrib: true);
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setRentPrice(2.5)->setPricePerDay(price_per_day: true);
        $object->store();
        $this->getMemberOne();

        $this->logMember($this->dataAdherentOne());
        $return = (new DateTime())->add(new \DateInterval('P2D'));
        $test_response = $this->app->handle(
            $this->takeRequest([
                'expected_return' => $return->format('Y-m-d'),
                'payment_type' => (string)\Galette\Entity\PaymentType::CASH
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => [
            'Contribution has been successfully stored',
            'You have just borrowed Test object :)'
        ]]);

        $contribs = $this->getContributions();
        $this->assertCount(1, $contribs);
        $this->assertEquals(7.5, $contribs[0]['montant_cotis']);
    }

    /**
     * Members borrow with the default status when they are not offered a choice
     */
    public function testMemberTakeWithDefaultStatus(): void
    {
        $this->setPrefs(member_rent: true);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        //a single take away status: no choice is offered
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString(
            '<input type="hidden" name="status" id="status" value="' . $this->lent_status . '"/>',
            $body
        );

        $test_response = $this->app->handle($this->takeRequest(['status' => '']));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);
        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertSame($this->lent_status, $rents[0]->getStatusId());
    }

    /**
     * Test lend is refused when contribution cannot be stored
     *
     * Rollback itself is checked in LendService tests, this one runs in a transaction.
     */
    public function testTakeWithInvalidContribution(): void
    {
        $this->setPrefs(member_rent: false, auto_contrib: true);
        $this->setRentPrice(3.5);
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $test_response = $this->app->handle(
            $this->takeRequest([
                \Galette\Entity\Adherent::PK => (string)$member_one->id,
                'payment_type' => '999999'
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::WARNING, 'Unknown payment type 999999');
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');
        $this->expectLogEntry(Analog::ERROR, 'Unable to generate contribution for object #' . $this->object_id);
        $this->expectFlashData(['error_detected' => ['An error occurred while storing the contribution.']]);

        $this->assertCount(0, $this->getContributions());
    }

    /**
     * No contribution is generated for a free object
     */
    public function testTakeFreeObjectGeneratesNoContribution(): void
    {
        $this->setPrefs(member_rent: false, auto_contrib: true);
        $this->setRentPrice(0);
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $test_response = $this->app->handle(
            $this->takeRequest([
                \Galette\Entity\Adherent::PK => (string)$member_one->id,
                'amount' => '',
                'payment_type' => (string)\Galette\Entity\PaymentType::CASH
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);
        $this->assertCount(0, $this->getContributions());
        $this->assertCount(1, $this->getRents());
    }

    /**
     * Staff can give an object back when members are not allowed to borrow
     */
    public function testStaffReturnWhenMemberRentDisabled(): void
    {
        $this->setPrefs(member_rent: false);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->getStaffMember($member_one);
        $this->lendObject($member_two->id);

        $this->logMember($mdata);
        $test_response = $this->app->handle($this->returnRequest());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Test object has been returned :)']]);

        $rents = $this->getRents();
        $this->assertCount(2, $rents);
        $this->assertTrue($rents[0]->isInStock());
        //returned object is held by no one
        $this->assertNull($rents[0]->getAdherentId());
        $this->assertSame('', $rents[0]->getDateEnd());
        $this->assertSame($rents[0]->getId(), $this->getObjectRentId());
        $this->assertNotSame('', $rents[1]->getDateEnd());
    }

    /**
     * A member cannot give back an object they hold when members are not allowed to borrow
     */
    public function testMemberReturnOwnObjectWhenMemberRentDisabled(): void
    {
        $this->setPrefs(member_rent: false);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $this->logMember($mdata);
        $test_response = $this->app->handle($this->returnRequest());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have rights to return objects!']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object without appropriate rights!');
        $this->assertCount(1, $this->getRents());
    }

    /**
     * An ajax return answers with JSON
     */
    public function testReturnAjax(): void
    {
        $this->setPrefs(member_rent: false);
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->returnRequest(['mode' => 'ajax']));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['success' => 'true'], json_decode((string)$test_response->getBody(), associative: true));
        $this->expectFlashData(['success_detected' => ['Test object has been returned :)']]);
        $this->assertCount(2, $this->getRents());
    }

    /**
     * Build an update status request
     *
     * @param array<string,mixed> $data Posted data
     */
    private function updateStatusRequest(array $data): \Slim\Psr7\Request
    {
        $request = $this->createRequest(
            route_name: 'objectslend_object_updatestatus',
            route_args: ['id' => (string)$this->object_id],
            method: 'POST'
        );
        return $request->withParsedBody($data);
    }

    /**
     * Staff can change the status of an object, and who holds it
     */
    public function testStaffUpdateStatus(): void
    {
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->getStaffMember($member_one);
        $this->lendObject($member_one->id);

        $this->logMember($mdata);
        $test_response = $this->app->handle(
            $this->updateStatusRequest([
                'new_status' => (string)$this->lent_status,
                'new_adh' => (string)$member_two->id,
                'new_comment' => 'Handed over'
            ])
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_object_edit', ['id' => (string)$this->object_id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Status has been updated']]);

        $rents = $this->getRents();
        $this->assertCount(2, $rents);
        $this->assertSame($member_two->id, $rents[0]->getAdherentId());
        $this->assertSame($this->lent_status, $rents[0]->getStatusId());
        $this->assertSame('', $rents[0]->getDateEnd());
        $this->assertSame($rents[0]->getId(), $this->getObjectRentId());
        //comment goes to the closed rent
        $this->assertNotSame('', $rents[1]->getDateEnd());
        $this->assertSame('Handed over', $rents[1]->getComments());

        //no member: object is held by no one
        $test_response = $this->app->handle(
            $this->updateStatusRequest([
                'new_status' => (string)$this->instock_status,
                'new_adh' => '',
                'new_comment' => ''
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Status has been updated']]);
        $rents = $this->getRents();
        $this->assertCount(3, $rents);
        //rents have been created in the same second, their order is not reliable
        $current = array_values(array_filter(
            $rents,
            fn(LendRent $rent) => $rent->getId() === $this->getObjectRentId()
        ));
        $this->assertCount(1, $current);
        $this->assertNull($current[0]->getAdherentId());
        $this->assertTrue($current[0]->isInStock());
    }

    /**
     * Only staff can change the status of an object
     */
    public function testMemberCannotUpdateStatus(): void
    {
        $this->setPrefs(member_rent: true);
        $mdata = $this->dataAdherentOne();
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $this->logMember($mdata);
        $test_response = $this->app->handle(
            $this->updateStatusRequest([
                'new_status' => (string)$this->instock_status,
                'new_adh' => '',
                'new_comment' => ''
            ])
        );
        $this->expectAuthMiddlewareRefused($test_response);
        $this->assertCount(1, $this->getRents());
    }

    /**
     * Build a lend page request
     *
     * @param string $action Either take or return
     */
    private function lendPageRequest(string $action): \Slim\Psr7\Request
    {
        return $this->createRequest(
            route_name: 'objectslend_object_take',
            route_args: ['action' => $action, 'id' => (string)$this->object_id]
        );
    }

    /**
     * Take page is displayed for an available object, not for a lent one
     */
    public function testTakePage(): void
    {
        $this->setPrefs(member_rent: false);
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->lendPageRequest('take'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('Test object', (string)$test_response->getBody());

        $this->lendObject($this->getMemberOne()->id);
        $test_response = $this->app->handle($this->lendPageRequest('take'));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['warning_detected' => ['Test object is currently not available']]);
    }

    /**
     * Terms set in preferences are shown and must be accepted to borrow
     */
    public function testTakeRequiresTermsAgreement(): void
    {
        $this->setPrefs(member_rent: true);
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();

        //no terms, nothing to accept
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringNotContainsString('name="agreement"', $body);

        $this->assertTrue(
            $this->preferences->setValue(LendPreferences::TERMS, '<p>Bring it back clean</p>', $this->login)
        );
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString('<p>Bring it back clean</p>', $body);
        $this->assertStringContainsString('name="agreement"', $body);

        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => (string)$member_one->id])
        );
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$this->object_id])],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['error_detected' => ['You must accept the terms to borrow an object.']]);
        $this->assertCount(0, $this->getRents());

        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => (string)$member_one->id, 'agreement' => '1'])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);
        $this->assertCount(1, $this->getRents());
    }

    /**
     * Objects list shows optional columns only when one of the objects fills them
     */
    public function testListShowsFilledColumns(): void
    {
        $this->setPrefs(member_rent: true);
        $this->logSuperAdmin();

        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('Test object', $body);
        foreach (['Serial', 'Price', 'Borrow price', 'Dimensions', 'Weight', 'Return'] as $label) {
            $this->assertStringNotContainsString('data-col-label="' . $label . '"', $body);
        }

        $object = new LendObject($this->zdb, $this->object_id);
        $object
            ->setSerialNumber('SN-42')
            ->setPrice(150.5)
            ->setDimension('30 x 40 cm');
        $object->store();

        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('data-col-label="Serial"', $body);
        $this->assertStringContainsString('data-col-label="Price"', $body);
        $this->assertStringContainsString('data-col-label="Dimensions"', $body);
        $this->assertStringContainsString('30 x 40 cm', $body);
        $this->assertStringNotContainsString('data-col-label="Weight"', $body);
        $this->assertStringNotContainsString('€', $body);

        //buy price is for staff
        $this->login->logout();
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('data-col-label="Serial"', $body);
        $this->assertStringNotContainsString('data-col-label="Price"', $body);
    }

    /**
     * Members are granted management pages from the plugin permissions
     */
    public function testPermissions(): void
    {
        $this->setPrefs(member_rent: true);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $id = ['id' => (string)$this->object_id];
        $handle = fn(string $route, array $args = []) => $this->app->handle(
            $this->createRequest(route_name: $route, route_args: $args)
        );

        //borrowing only
        $test_response = $handle('objectslend_objects');
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('/object/take/' . $this->object_id, $body);
        $this->assertStringNotContainsString('/object/add', $body);
        $this->assertStringNotContainsString('/object/remove/', $body);
        $this->assertStringNotContainsString('/object/show/', $body);
        foreach (['objectslend_object_edit', 'objectslend_show_object_lend', 'objectslend_remove_object'] as $route) {
            $this->expectAuthMiddlewareRefused($handle($route, $id));
        }
        foreach (['objectslend_object_add', 'objectslend_categories', 'objectslend_statuses'] as $route) {
            $this->expectAuthMiddlewareRefused($handle($route));
        }

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:edit');
        $this->expectOK($handle('objectslend_object_add'));
        $this->expectOK($handle('objectslend_object_edit', $id));
        $body = (string)$handle('objectslend_objects')->getBody();
        $this->assertStringContainsString('/object/add', $body);
        $this->assertStringNotContainsString('/object/remove/', $body);
        $this->expectAuthMiddlewareRefused($handle('objectslend_show_object_lend', $id));
        $this->expectAuthMiddlewareRefused($handle('objectslend_categories'));

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:lend');
        $this->expectOK($handle('objectslend_show_object_lend', $id));
        $this->assertStringContainsString('/object/show/', (string)$handle('objectslend_objects')->getBody());

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:configure');
        $this->expectOK($handle('objectslend_categories'));
        $this->expectOK($handle('objectslend_statuses'));
        $this->expectAuthMiddlewareRefused($handle('objectslend_remove_object', $id));

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:remove');
        $this->expectOK($handle('objectslend_remove_object', $id));
        $this->assertStringContainsString('/object/remove/', (string)$handle('objectslend_objects')->getBody());

        //preferences stay for administrators
        $this->expectAuthMiddlewareRefused($handle('objectslend_preferences'));
        $this->expectNoLogEntry();
    }

    /**
     * Scripts of plugin pages carry the Content Security Policy nonce
     */
    public function testScriptsHaveNonce(): void
    {
        $this->logSuperAdmin();
        //requests set the current route when built: build each one before handling it
        $requests = [
            fn() => $this->createRequest(route_name: 'objectslend_objects'),
            fn() => $this->createRequest(route_name: 'objectslend_object_add'),
            fn() => $this->lendPageRequest('take')
        ];
        foreach ($requests as $request) {
            $test_response = $this->app->handle($request());
            $this->assertSame(200, $test_response->getStatusCode());
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('objectslend.js"', $body);
            preg_match_all('/<script\b[^>]*>/', $body, $matches);
            foreach ($matches[0] as $tag) {
                $this->assertMatchesRegularExpression('/\snonce="[^"]+"/', $tag);
            }
        }
        $this->expectNoLogEntry();
    }

    /**
     * Take page is refused to members when they cannot borrow
     */
    public function testTakePageRefusedToMember(): void
    {
        $this->setPrefs(member_rent: false);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        $test_response = $this->app->handle($this->lendPageRequest('take'));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have rights to borrow objects!']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to borrow an object without appropriate rights!');
    }

    /**
     * Return page is displayed to the holder only
     */
    public function testReturnPage(): void
    {
        $this->setPrefs(member_rent: true);
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);

        $this->logMember($this->dataAdherentOne());
        $test_response = $this->app->handle($this->lendPageRequest('return'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('Test object', (string)$test_response->getBody());
        $this->login->logout();

        $this->getMemberTwo();
        $this->logMember($this->dataAdherentTwo());
        $test_response = $this->app->handle($this->lendPageRequest('return'));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have rights to return objects!']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object without appropriate rights!');
    }
}
