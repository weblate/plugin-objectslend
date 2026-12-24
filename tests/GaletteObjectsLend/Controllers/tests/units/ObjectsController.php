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
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\LendPreferences;
use Safe\DateTime;
use Safe\DateTimeImmutable;

use function Safe\json_encode;
use function Safe\strtotime;

/**
 * Objects controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ObjectsController extends GaletteRoutingTestCase
{
    protected int $seed = 20260922190512;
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

        $location = new LendLocation($this->zdb);
        $location->setName('Shed');
        $location->store();
        $this->location_id = (int)$location->getId();

        $object = new LendObject($this->zdb);
        $object->setName('Test object');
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

        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE);
        $update->set([LendRent::PK => null]);
        $this->zdb->execute($update);

        $delete = $this->zdb->delete(LEND_PREFIX . LendRent::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendObject::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendLocation::TABLE);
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
        //back to the borrow page, where it can be reserved for later
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$this->object_id])]],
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
     * An object in maintenance cannot be borrowed
     */
    public function testTakeInMaintenance(): void
    {
        $this->setPrefs(member_rent: false);
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setInMaintenance(in_maintenance: true);
        $object->store();

        $this->logSuperAdmin();
        $test_response = $this->app->handle(
            $this->takeRequest([\Galette\Entity\Adherent::PK => (string)$this->getMemberOne()->id])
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
        $this->assertCount(1, $rents);
        $this->assertNotSame('', $rents[0]->getDateEnd());
        $this->assertNull((new LendObject($this->zdb, $this->object_id))->getRentId());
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
        $this->assertCount(1, $this->getRents());
        $this->assertNotSame('', $this->getRents()[0]->getDateEnd());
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
     * Giving back requires a lent object, and an active location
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

        //unknown location
        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);
        $test_response = $this->app->handle(
            $this->returnRequest(['location_id' => '999999'])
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
     * Objects are removed from a valid selection only
     */
    public function testRemoveSelection(): void
    {
        $this->logSuperAdmin();
        $remove = fn(array $data) => $this->app->handle(
            $this->createRequest(route_name: 'objectslend_doremove_object', method: 'POST')
                ->withParsedBody($data + ['confirm' => '1'])
        );
        $no_selection = ['error_detected' => ['No object was selected, please check at least one.']];

        foreach ([[], ['id' => []], ['id' => [[(string)$this->object_id]]]] as $data) {
            $this->assertSame(301, $remove($data)->getStatusCode());
            $this->expectFlashData($no_selection);
            $this->assertSame(1, $this->countObjects());
        }

        $this->assertSame(301, $remove(['id' => [(string)$this->object_id]])->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
        $this->assertSame(0, $this->countObjects());
    }

    /**
     * Batch actions need a valid selection
     */
    public function testBatchSelection(): void
    {
        $this->logSuperAdmin();
        $batch = fn(array $selection) => $this->app->handle(
            $this->createRequest(route_name: 'objectslend_batch-objectslist', method: 'POST')
                ->withParsedBody(['entries_sel' => $selection, 'csv_export' => '1'])
        );

        $test_response = $batch([[(string)$this->object_id]]);
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_objects')],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['error_detected' => ['No object was selected, please check at least one.']]);

        $test_response = $batch([(string)$this->object_id]);
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_objects_export')],
            $test_response->getHeader('Location')
        );
        $this->assertSame([$this->object_id], $this->session->plugin_objectslend_objects_filter->selected);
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
     * @param array<string,string> $data Posted values, besides mandatory ones
     */
    private function addObject(array $data = []): LendObject
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(
            route_name: 'objectslend_object_action_add',
            method: 'POST'
        );
        $request = $request->withParsedBody($data + [
            'name' => 'New object',
            'description' => '',
            'serial' => '',
            'price' => '',
            'rent_price' => '',
            'dimension' => '',
            'weight' => '',
            'is_active' => '1'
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
     * A new object is available, stored nowhere
     */
    public function testAdd(): void
    {
        $object = $this->addObject();
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $this->assertTrue($object->isActive());
        $this->assertNull($object->getLocationId());
        $this->assertFalse($object->isInMaintenance());
        $this->assertNull($object->getRentId());
        $this->assertCount(0, (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getForObject((int)$object->getId()));
    }

    /**
     * A new object is stored in a location, possibly in maintenance
     */
    public function testAddWithLocation(): void
    {
        $object = $this->addObject(['location_id' => (string)$this->location_id, 'in_maintenance' => '1']);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $this->assertSame($this->location_id, $object->getLocationId());
        $this->assertTrue($object->isInMaintenance());

        //edit form offers locations, current one selected
        $request = $this->createRequest(
            route_name: 'objectslend_object_edit',
            route_args: ['id' => (string)$object->getId()]
        );
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertMatchesRegularExpression('/<option\s+value="' . $this->location_id . '"\s+selected="selected"\s*>\s*Shed\s*<\/option>/', $body);
        $this->assertStringContainsString('In maintenance', $body);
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
     * Borrowing keeps past rents, and the object points to the new one
     */
    public function testTakeKeepsHistory(): void
    {
        $this->setPrefs(member_rent: true);
        $member_two = $this->getMemberTwo();
        $rent = new LendRent($this->zdb);
        $rent->setObjectId($this->object_id);
        $rent->setAdherentId($member_two->id);
        $rent->setDateBegin((new DateTime('-10 days'))->format('Y-m-d H:i:s'));
        $rent->setDateEnd((new DateTime('-3 days'))->format('Y-m-d H:i:s'));
        $rent->store();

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
        $this->assertSame('', $rents[0]->getDateEnd());
        $this->assertStringStartsWith('2030-01-15', $rents[0]->getDateForecast());
        $this->assertSame($rents[0]->getId(), $this->getObjectRentId());
        //previous one is untouched
        $this->assertSame($rent->getId(), $rents[1]->getId());
        $this->assertSame($member_two->id, $rents[1]->getAdherentId());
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
     * Expected return is proposed from the object category borrow days
     */
    public function testTakePageProposesCategoryDays(): void
    {
        $this->setPrefs(member_rent: true);
        $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);
        $category->setName('Week loans')->setRentDays(7);
        $category->store();
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setCategoryId($category->getId());
        $object->store();

        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        try {
            $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
            //date is localized
            $expected = new DateTime('+6 days');
            $this->assertMatchesRegularExpression(
                '#value="(' . $expected->format('Y-m-d') . '|' . $expected->format('d/m/Y') . ')"#',
                $body
            );
            $this->assertStringNotContainsString('name="status"', $body);
        } finally {
            $object->setCategoryId(category_id: null);
            $object->store();
            $category->delete();
        }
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
        $this->assertCount(1, $rents);
        $this->assertNotSame('', $rents[0]->getDateEnd());
        $this->assertNull((new LendObject($this->zdb, $this->object_id))->getRentId());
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
        $this->assertCount(1, $this->getRents());
        $this->assertNotSame('', $this->getRents()[0]->getDateEnd());
    }

    /**
     * Edit page tells whether the object is available, with the matching action
     */
    public function testEditShowsAvailability(): void
    {
        $this->logSuperAdmin();
        $edit = fn() => (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object_edit', route_args: ['id' => (string)$this->object_id])
        )->getBody();
        $take_url = $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$this->object_id]);
        $return_url = $this->routeparser->urlFor('objectslend_object_take', ['action' => 'return', 'id' => (string)$this->object_id]);

        $body = $edit();
        $this->assertStringContainsString('>Available<', $body);
        $this->assertStringContainsString($take_url, $body);

        $member_one = $this->getMemberOne();
        $this->lendObject($member_one->id);
        $body = $edit();
        $this->assertStringContainsString('>Borrowed<', $body);
        $this->assertStringContainsString($return_url, $body);
        $this->assertStringContainsString('by ' . $member_one->name . ' ' . $member_one->surname . ' since ', $body);
        $this->assertStringNotContainsString($take_url, $body);

        //an inactive location is kept on the object
        $location = new LendLocation($this->zdb, $this->location_id);
        $location->setActive(active: false);
        $location->store();
        $this->assertMatchesRegularExpression('/<option\s+value="' . $this->location_id . '"\s+selected="selected"\s*>\s*Shed\s*<\/option>/', $edit());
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

        //a lent object can be reserved, from the day after its expected return
        $this->lendObject($this->getMemberOne()->id);
        $rent = new LendRent($this->zdb, (int)$this->getObjectRentId());
        $rent->setDateForecast((new DateTime('+3 days'))->format('Y-m-d'));
        $rent->store();
        $test_response = $this->app->handle($this->lendPageRequest('take'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        //taken days are greyed out on the calendar
        $this->assertStringContainsString('id="lend_range"', $body);
        $this->assertStringContainsString(
            htmlspecialchars('"' . (new DateTime('+3 days'))->format('Y-m-d') . '":"borrowed"'),
            $body
        );
        $this->assertStringContainsString('Reserve object', $body);
        $this->assertMatchesRegularExpression(
            '/id="date_begin"[^>]*value="' . preg_quote((new DateTime('+4 days'))->format('Y-m-d'), '/') . '"/',
            $body
        );

        //an inactive one cannot
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setActive(active: false);
        $object->store();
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
        $this->preferences->pref_currency = 'EUR';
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
        $this->assertStringContainsString('€150.50', $body);

        //buy price is for staff
        $this->login->logout();
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->app->handle($this->createRequest(route_name: 'objectslend_objects_display', route_args: ['display' => 'table']));
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('data-col-label="Serial"', $body);
        $this->assertStringNotContainsString('data-col-label="Price"', $body);
    }

    /**
     * Staff is told about objects not returned on time, and can list them
     */
    public function testOverdue(): void
    {
        $this->setPrefs(member_rent: true);
        $rent = new LendRent($this->zdb);
        $rent->setObjectId($this->object_id);
        $rent->setAdherentId($this->getMemberOne()->id);
        $rent->setDateBegin((new DateTime('-10 days'))->format('Y-m-d H:i:s'));
        $rent->setDateForecast((new DateTime('-2 days'))->format('Y-m-d'));
        $this->storeCurrentRent($rent);

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('1 object has not been returned on time', $body);
        $this->assertStringContainsString('<span class="ui red label">Overdue</span>', $body);
        $this->assertStringContainsString('Overdue borrowings (1)', $body);
        $overdue_url = $this->routeparser->urlFor('objectslend_objects_overdue');
        $this->assertStringContainsString('href="' . $overdue_url . '"', $body);

        //menu link filters the list, the warning is no longer needed
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects_overdue'))->getBody();
        $this->assertSame(
            \GaletteObjectsLend\Repository\Objects::AVAILABILITY_OVERDUE,
            $this->session->plugin_objectslend_objects_filter->availability_filter
        );
        $this->assertStringNotContainsString('has not been returned on time', $body);
        $this->assertStringContainsString('Test object', $body);

        //search form resets it
        $request = $this->createRequest(route_name: 'objectslend_filter_objects', method: 'POST')
            ->withParsedBody(['filter_str' => '', 'availability_filter' => '']);
        $this->assertSame(301, $this->app->handle($request)->getStatusCode());
        $this->assertNull($this->session->plugin_objectslend_objects_filter->availability_filter);

        //members are not told
        $this->login->logout();
        $this->logMember($this->dataAdherentOne());
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringNotContainsString('has not been returned on time', $body);
        $this->assertStringNotContainsString('Overdue borrowings', $body);
        $this->assertStringContainsString('<span class="ui red label">Overdue</span>', $body);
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
        $this->assertStringContainsString('/object/' . $this->object_id . '"', $body);
        $this->expectOK($handle('objectslend_object', $id));
        $this->assertStringNotContainsString('id="object_history"', (string)$handle('objectslend_object', $id)->getBody());
        foreach (['objectslend_object_edit', 'objectslend_remove_object'] as $route) {
            $this->expectAuthMiddlewareRefused($handle($route, $id));
        }
        foreach (['objectslend_object_add', 'objectslend_categories', 'objectslend_locations'] as $route) {
            $this->expectAuthMiddlewareRefused($handle($route));
        }

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:edit');
        $this->expectOK($handle('objectslend_object_add'));
        $this->expectOK($handle('objectslend_object_edit', $id));
        $body = (string)$handle('objectslend_objects')->getBody();
        $this->assertStringContainsString('/object/add', $body);
        $this->assertStringNotContainsString('/object/remove/', $body);
        $this->expectAuthMiddlewareRefused($handle('objectslend_categories'));

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:lend');
        $this->assertStringContainsString('id="object_history"', (string)$handle('objectslend_object', $id)->getBody());

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'objectslend:configure');
        $this->expectOK($handle('objectslend_categories'));
        $this->expectOK($handle('objectslend_locations'));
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
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Test object', $body);
        //the object summary card, as on its page
        $this->assertStringContainsString('id="object_card"', $body);
        $this->assertStringContainsString('Borrowed since ', $body);
        $this->login->logout();

        $this->getMemberTwo();
        $this->logMember($this->dataAdherentTwo());
        $test_response = $this->app->handle($this->lendPageRequest('return'));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have rights to return objects!']]);
        $this->expectLogEntry(Analog::WARNING, 'Trying to return an object without appropriate rights!');
    }

    /**
     * Test return page of an object that is not lent
     */
    public function testReturnPageNotLent(): void
    {
        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->lendPageRequest('return'));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['warning_detected' => ['This object cannot be returned.']]);
    }

    /**
     * Get a localized date, days from today
     *
     * @param int $days Number of days
     */
    private function localDay(int $days): string
    {
        return (new DateTimeImmutable('today'))->modify(sprintf('%+d days', $days))->format(__('Y-m-d'));
    }

    /**
     * Availability calendar, on the object page and the borrow page
     */
    public function testCalendar(): void
    {
        $this->setPrefs(member_rent: true);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->app->handle(
            $this->takeRequest(['date_begin' => $this->localDay(2), 'expected_return' => $this->localDay(3)])
        );
        $this->assertCount(1, $this->getRents());
        $raw = fn(int $days): string => (new DateTimeImmutable('today'))->modify(sprintf('%+d days', $days))->format('Y-m-d');
        $page = fn(array $query = []): string => (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object', route_args: ['id' => (string)$this->object_id])
                ->withQueryParams($query)
        )->getBody();

        //current month and the next one
        $month = date('Y-m');
        $next = (new DateTimeImmutable('first day of next month'))->format('Y-m');
        $body = $page();
        $this->assertStringContainsString('id="calendar_' . $month . '"', $body);
        $this->assertStringContainsString('id="calendar_' . $next . '"', $body);
        $this->assertStringNotContainsString('id="calendar_previous"', $body);
        $this->assertStringContainsString('month=' . $next . '#calendar', $body);
        $this->assertMatchesRegularExpression('/data-date="' . $raw(0) . '" data-state="free"[^>]*aria-current="date"/', $body);
        foreach ([2, 3] as $day) {
            $this->assertStringContainsString('data-date="' . $raw($day) . '" data-state="reserved"', $body);
        }
        $this->assertStringContainsString('data-date="' . $raw(4) . '" data-state="free"', $body);

        //months can be browsed, never before the current one
        $body = $page(['month' => $next]);
        $this->assertStringNotContainsString('id="calendar_' . $month . '"', $body);
        $this->assertStringContainsString('id="calendar_' . $next . '"', $body);
        $this->assertStringContainsString('month=' . $month . '#calendar', $body);
        $this->assertStringContainsString('id="calendar_' . $month . '"', $page(['month' => '2001-01']));
        $this->assertStringContainsString('id="calendar_' . $month . '"', $page(['month' => 'nonsense']));

        //taken days, with their state, cannot be chosen on the borrow page calendar
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString('id="lend_range"', $body);
        $this->assertStringContainsString(
            'data-busy-days="' . htmlspecialchars(json_encode([$raw(2) => 'reserved', $raw(3) => 'reserved']) ?: '') . '"',
            $body
        );
    }

    /**
     * Starting another day reserves the object; picking it up borrows it
     */
    public function testReserveFromTakePage(): void
    {
        $this->setPrefs(member_rent: true);
        $member_one = $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        $test_response = $this->app->handle(
            $this->takeRequest(['date_begin' => $this->localDay(2), 'expected_return' => $this->localDay(3)])
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_objects')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'success_detected' => [
                sprintf('Test object is reserved from %1$s to %2$s.', $this->localDay(2), $this->localDay(3))
            ]
        ]);
        $this->assertNull($this->getObjectRentId());
        $rents = $this->getRents();
        $this->assertCount(1, $rents);
        $this->assertTrue($rents[0]->isReserved());
        $this->assertSame($member_one->id, $rents[0]->getAdherentId());

        //taken days are refused, back to the borrow page
        $test_response = $this->app->handle(
            $this->takeRequest(['date_begin' => $this->localDay(3), 'expected_return' => $this->localDay(4)])
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$this->object_id])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'error_detected' => [
                sprintf('This object is already taken from %1$s to %2$s.', $this->localDay(2), $this->localDay(3))
            ]
        ]);
        $this->expectLogEntry(Analog::WARNING, 'already taken on these days');

        //borrow page proposes days right after
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString(htmlspecialchars('"' . date('Y-m-d', strtotime('+2 days')) . '":"reserved"'), $body);
        $this->assertMatchesRegularExpression(
            '/id="date_begin"[^>]*value="' . preg_quote($this->localDay(0), '/') . '"/',
            $body
        );

        //a reservation starting today is picked up from the borrow page
        $rent = $rents[0];
        $rent->setDateBegin(date('Y-m-d') . ' 00:00:00');
        $rent->store();
        $request = $this->lendPageRequest('take');
        $request = $request->withQueryParams(['reservation' => (string)$rent->getId()]);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString(
            sprintf('Reserved from %1$s to %2$s', $this->localDay(0), $this->localDay(3)),
            $body
        );
        $this->assertStringContainsString('data-busy-days="{}"', $body);

        $test_response = $this->app->handle(
            $this->takeRequest(['date_begin' => $this->localDay(0), 'expected_return' => $this->localDay(3)])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)']]);
        $this->assertSame($rent->getId(), $this->getObjectRentId());
        $this->assertCount(1, $this->getRents());
    }

    /**
     * A reservation is picked up by its borrower only, and paid from the day it is
     */
    public function testPickupPage(): void
    {
        $this->setPrefs(member_rent: true);
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setRentPrice(2.0)->setPricePerDay(price_per_day: true);
        $object->store();

        $rent = new LendRent($this->zdb);
        $rent
            ->setObjectId($this->object_id)
            ->setAdherentId($member_one->id)
            ->setState(LendRent::STATE_RESERVED)
            ->setDateBegin(date('Y-m-d', strtotime('-1 day')) . ' 00:00:00')
            ->setDateForecast(date('Y-m-d', strtotime('+1 day')));
        $rent->store();
        $request = $this->lendPageRequest('take')->withQueryParams(['reservation' => (string)$rent->getId()]);

        //staff: borrower is selected, two days are left out of three
        $this->logSuperAdmin();
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('Reserved from', $body);
        $this->assertMatchesRegularExpression('/<input[^>]*name="id_adh"[^>]*value="' . $member_one->id . '"/', $body);
        $this->assertMatchesRegularExpression('/<input[^>]*name="amount"[^>]*value="4(\.0+)?"/', $body);
        $this->login->logout();

        //another member does not see it, and its days are taken
        $this->logMember($this->dataAdherentTwo());
        $this->assertNotSame($member_one->id, $member_two->id);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringNotContainsString('Reserved from', $body);
        $this->assertStringContainsString(htmlspecialchars('"' . date('Y-m-d') . '":"reserved"'), $body);
        $this->expectNoLogEntry();
    }

    /**
     * An object in maintenance is reserved from tomorrow
     */
    public function testReservePageInMaintenance(): void
    {
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setInMaintenance(in_maintenance: true);
        $object->store();

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertMatchesRegularExpression(
            '/id="date_begin"[^>]*value="' . preg_quote($this->localDay(1), '/') . '"/',
            $body
        );
    }

    /**
     * An object comes back to its location, even if it is no longer active
     */
    public function testReturnToInactiveLocation(): void
    {
        $this->lendObject($this->getMemberOne()->id);
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setLocationId($this->location_id);
        $object->store();
        $location = new LendLocation($this->zdb, $this->location_id);
        $location->setActive(active: false)->store();

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->lendPageRequest('return'))->getBody();
        $this->assertMatchesRegularExpression('/<option\s+value="' . $this->location_id . '"[^>]*selected/', $body);

        $test_response = $this->app->handle($this->returnRequest(['location_id' => (string)$this->location_id]));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Test object has been returned :)']]);
        $this->assertNull($this->getObjectRentId());
        $this->assertSame($this->location_id, (new LendObject($this->zdb, $this->object_id))->getLocationId());
    }

    /**
     * Anything that is not an amount is refused, and an emptied one is none
     */
    public function testInvalidAmounts(): void
    {
        $object = $this->addObject(['deposit' => '1 012,50']);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $this->assertSame(1012.5, $object->getDeposit());

        $post = function (string $deposit) use ($object): float {
            $request = $this->createRequest(
                route_name: 'objectslend_object_action_edit',
                route_args: ['id' => (string)$object->getId()],
                method: 'POST'
            )->withParsedBody([
                'name' => 'New object',
                'description' => '',
                'serial' => '',
                'price' => '',
                'rent_price' => '',
                'deposit' => $deposit,
                'dimension' => '',
                'weight' => ''
            ]);
            $this->assertSame(301, $this->app->handle($request)->getStatusCode());
            return (new LendObject($this->zdb, (int)$object->getId()))->getDeposit();
        };
        foreach (['12,5,0', '-3', 'ten', '1e3'] as $invalid) {
            $this->assertSame(1012.5, $post($invalid));
            $this->expectFlashData(['error_detected' => ['Amount must be a positive number']]);
        }
        $this->assertSame(0.0, $post(''));
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
    }

    /**
     * Amounts are shown and entered with the currency of the instance
     */
    public function testCurrency(): void
    {
        $this->preferences->pref_currency = 'EUR';
        $object = $this->addObject(['price' => '1 250,5', 'rent_price' => '2,5', 'is_active' => '1']);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $this->assertSame(1250.5, $object->getPrice());
        $this->assertSame(2.5, $object->getRentPrice());

        $list = fn(): string => (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $edit = fn(): string => (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object_edit', route_args: ['id' => (string)$object->getId()])
        )->getBody();

        $body = $list();
        $this->assertStringContainsString('€1,250.50', $body);
        $this->assertStringContainsString('€2.50', $body);
        $body = $edit();
        $this->assertStringContainsString('id="rent_price" value="2.5" aria-describedby="rent_price-currency"/>', $body);
        $this->assertStringContainsString('id="rent_price-currency">€</div>', $body);

        $this->object_id = (int)$object->getId();
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString('data-currency="EUR"', $body);
        $this->assertStringContainsString('id="amount" value="2.5" aria-describedby="amount-currency"/>', $body);

        //no currency
        $this->preferences->pref_currency = '';
        $body = $list();
        $this->assertStringContainsString('1,250.50', $body);
        $this->assertStringNotContainsString('€', $body);
        $this->assertStringContainsString('id="rent_price" value="2.5"/>', $edit());
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString('data-currency=""', $body);
    }

    /**
     * Amounts have no more decimals than the currency, unless they already are stored
     */
    public function testAmountsDecimals(): void
    {
        $this->preferences->pref_currency = 'EUR';
        $object = $this->addObject(['price' => '12,5', 'rent_price' => '2,5', 'is_active' => '1']);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);

        $id = (string)$object->getId();
        $post = function (array $data) use ($id): string {
            $response = $this->app->handle(
                $this->createRequest(
                    route_name: 'objectslend_object_action_edit',
                    route_args: ['id' => $id],
                    method: 'POST'
                )->withParsedBody($data + [
                    'name' => 'Edited object',
                    'description' => '',
                    'serial' => '',
                    'price' => '12.5',
                    'rent_price' => '2.5',
                    'dimension' => '',
                    'weight' => '',
                    'is_active' => '1'
                ])
            );
            $this->assertSame(301, $response->getStatusCode());
            return $response->getHeaderLine('Location');
        };
        $edit_url = $this->routeparser->urlFor('objectslend_object_edit', ['id' => $id]);

        //nothing is stored, and the error is given once
        $this->assertSame($edit_url, $post(['price' => '12.345', 'deposit' => '1.234']));
        $this->expectFlashData(['error_detected' => ['Amount cannot have more than 2 decimals']]);
        $stored = new LendObject($this->zdb, (int)$id);
        $this->assertSame('New object', $stored->getName());
        $this->assertSame(12.5, $stored->getPrice());

        //posted values are proposed again
        $body = (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object_edit', route_args: ['id' => $id])
        )->getBody();
        $this->assertStringContainsString('id="price" value="12.345"', $body);

        //prices set with another currency are kept, new ones follow the current one
        $this->preferences->pref_currency = 'XPF';
        $this->assertSame($edit_url, $post(['deposit' => '7.5']));
        $this->expectFlashData(['error_detected' => ['Decimals are not allowed in amounts']]);
        $this->assertSame($this->routeparser->urlFor('objectslend_objects'), $post(['deposit' => '7']));
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $stored = new LendObject($this->zdb, (int)$id);
        $this->assertSame(12.5, $stored->getPrice());
        $this->assertSame(7.0, $stored->getDeposit());
    }

    /**
     * A deposit is set on objects, shown before borrowing and recalled on return, never paid
     */
    public function testDeposit(): void
    {
        $this->preferences->pref_currency = 'EUR';
        $object = $this->addObject(['deposit' => '1 50,5', 'rent_price' => '2', 'is_active' => '1']);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $this->assertSame(150.5, $object->getDeposit());
        $this->assertSame(2.0, $object->getRentPrice());

        //list shows it along with the borrow price
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $this->assertStringContainsString('Deposit: €150.50', $body);

        //staff ask for it
        $this->setPrefs(member_rent: true, auto_contrib: true);
        $this->object_id = (int)$object->getId();
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString(
            'Ask for a deposit of €150.50 when the object is picked up, and give it back on return.',
            $body
        );
        $this->login->logout();

        //members are told about it
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $body = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString(
            'A deposit of €150.50 is asked when you pick the object up, and given back on return.',
            $body
        );

        //only the borrow price is paid
        $this->app->handle($this->takeRequest([]));
        $this->expectFlashData([
            'success_detected' => ['Contribution has been successfully stored', 'You have just borrowed New object :)']
        ]);
        $contributions = $this->getContributions();
        $this->assertCount(1, $contributions);
        $this->assertEquals(2, $contributions[0]['montant_cotis']);
        $this->login->logout();

        //staff give it back on return
        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->lendPageRequest('return'))->getBody();
        $this->assertStringContainsString('Give the deposit of €150.50 back.', $body);

        //and it is cloned
        $object->clone();
        $this->assertSame(150.5, (new LendObject($this->zdb, (int)$object->getId()))->getDeposit());
    }

    /**
     * Members get a catalogue of cards, staff a table; each can switch
     */
    public function testCardsDisplay(): void
    {
        $this->setPrefs(member_rent: true);
        $list = fn() => (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects'))->getBody();
        $display = fn(string $display) => $this->app->handle(
            $this->createRequest(route_name: 'objectslend_objects_display', route_args: ['display' => $display])
        );
        $take_url = $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$this->object_id]);

        $this->logSuperAdmin();
        $body = $list();
        $this->assertStringContainsString('<table class="listing', $body);
        $this->assertStringNotContainsString('class="ui fluid card"', $body);

        $response = $display('cards');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($this->routeparser->urlFor('objectslend_objects'), $response->getHeaderLine('Location'));
        $body = $list();
        $this->assertStringContainsString('class="ui fluid card"', $body);
        $this->assertStringNotContainsString('<table class="listing', $body);
        //no batch actions without checkboxes
        $this->assertStringNotContainsString('batch-select-action', $body);
        $this->login->logout();

        //members borrow from cards, until they choose otherwise
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        unset($this->session->plugin_objectslend_objects_filter_display);
        $body = $list();
        $this->assertStringContainsString('class="ui fluid card"', $body);
        $this->assertStringContainsString('href="' . $take_url . '"', $body);
        $this->assertStringContainsString('>Available<', $body);

        //a borrowed object can be reserved
        $this->lendObject((int)$this->getMemberTwo()->id);
        $body = $list();
        $this->assertStringContainsString('Reserve for later', $body);
        $this->assertStringContainsString('>Borrowed<', $body);

        $display('table');
        $this->assertStringContainsString('<table class="listing', $list());
        $this->expectNoLogEntry();
    }

    /**
     * Categories filter the list from the search form
     */
    public function testCategoryFilter(): void
    {
        $list = fn(array $args = []) => (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_objects', route_args: $args)
        )->getBody();

        $categories = [];
        foreach (['Tools', 'Games'] as $name) {
            $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);
            $category->setName($name);
            $category->store();
            $categories[$name] = $category;
        }
        $tools = (int)$categories['Tools']->getId();
        $games = (int)$categories['Games']->getId();

        try {
            $this->logSuperAdmin();
            //no category to choose while a single one holds objects
            $object = new LendObject($this->zdb, $this->object_id);
            $object->setCategoryId($tools);
            $object->store();
            $this->assertStringNotContainsString('name="category_filter"', $list());

            //unless another object has none
            $other = new LendObject($this->zdb);
            $other->setName('Rope');
            $other->store();
            $this->assertStringContainsString('name="category_filter"', $list());

            $other = new LendObject($this->zdb);
            $other->setName('Board game');
            $other->setCategoryId($games);
            $other->store();

            $body = $list();
            $this->assertStringContainsString('name="category_filter"', $body);
            $this->assertStringContainsString('<option value="' . $tools . '">Tools (1)</option>', $body);
            $this->assertStringContainsString('<option value="' . $games . '">Games (1)</option>', $body);
            $this->assertStringContainsString('Board game', $body);

            $request = $this->createRequest(route_name: 'objectslend_filter_objects', method: 'POST')
                ->withParsedBody(['filter_str' => '', 'category_filter' => (string)$games]);
            $this->assertSame(301, $this->app->handle($request)->getStatusCode());
            $this->assertSame((string)$games, (string)$this->session->plugin_objectslend_objects_filter->category_filter);
            $body = $list();
            $this->assertStringContainsString('<option value="' . $games . '" selected="selected">Games (1)</option>', $body);
            //other categories are still offered
            $this->assertStringContainsString('<option value="' . $tools . '">Tools (1)</option>', $body);
            $this->assertStringContainsString('Board game', $body);
            $this->assertStringNotContainsString('Test object', $body);

            $list(['option' => 'category', 'value' => '0']);
            $this->assertNull($this->session->plugin_objectslend_objects_filter->category_filter);
        } finally {
            $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE);
            $update->set([\GaletteObjectsLend\Entity\LendCategory::PK => null]);
            $this->zdb->execute($update);
            foreach ($categories as $category) {
                $category->delete();
            }
        }
        $this->expectNoLogEntry();
    }

    /**
     * Object page shows details, days taken and history to staff
     */
    public function testObjectPage(): void
    {
        $this->setPrefs(member_rent: true);
        $page = fn(int $id) => $this->app->handle(
            $this->createRequest(route_name: 'objectslend_object', route_args: ['id' => (string)$id])
        );
        $take_url = $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$this->object_id]);
        $return_url = $this->routeparser->urlFor('objectslend_object_take', ['action' => 'return', 'id' => (string)$this->object_id]);
        $member_two = $this->getMemberTwo();
        $this->lendObject((int)$member_two->id);
        $member_two_name = $member_two->name . ' ' . $member_two->surname;

        $this->logSuperAdmin();
        $response = $page($this->object_id);
        $this->expectOK($response);
        $body = (string)$response->getBody();
        $this->assertStringContainsString('Test object', $body);
        $this->assertStringContainsString('id="busy_periods"', $body);
        $this->assertStringContainsString('id="object_history"', $body);
        $this->assertStringContainsString('id="object_statistics"', $body);
        $this->assertStringContainsString('by ' . $member_two_name . ' since ', $body);
        $this->assertStringContainsString($return_url, $body);
        $this->assertStringContainsString('Reserve for later', $body);
        //a QR code opens the page, as the label printed from the object card
        $this->assertStringContainsString('id="qrcode_object"', $body);
        $this->assertStringContainsString('<img src="data:image/svg+xml;base64,', $body);
        $this->login->logout();

        //members do not know who borrowed it
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $body = (string)$page($this->object_id)->getBody();
        $this->assertStringContainsString('id="busy_periods"', $body);
        $this->assertStringNotContainsString($member_two_name, $body);
        $this->assertStringNotContainsString('id="object_history"', $body);
        $this->assertStringNotContainsString('id="object_statistics"', $body);
        $this->assertStringNotContainsString($return_url, $body);
        $this->assertStringContainsString($take_url, $body);
        $this->assertStringContainsString('Reserve for later', $body);

        //nor inactive or missing objects
        $object = new LendObject($this->zdb, $this->object_id);
        $object->setActive(active: false);
        $object->store();
        foreach ([$this->object_id, 999999] as $id) {
            $response = $page($id);
            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame($this->routeparser->urlFor('objectslend_objects'), $response->getHeaderLine('Location'));
            $this->expectFlashData(['error_detected' => ['This object does not exist.']]);
        }
        $this->expectNoLogEntry();
    }

    /**
     * Borrowers are sent emails; staff tell them about late objects
     */
    public function testNotifications(): void
    {
        $this->setPrefs(member_rent: true);
        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 1, $this->login));
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $mailer = new \Galette\Tests\Fixtures\RecordingPHPMailer();
        \Galette\Core\GaletteMail::setMailerFactory(fn() => $mailer);
        $sent = 'An email has been sent to the borrower.';

        $member_one = $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->app->handle(
            $this->takeRequest(['date_begin' => $this->localDay(2), 'expected_return' => $this->localDay(3)])
        );
        $this->expectFlashData([
            'success_detected' => [
                sprintf('Test object is reserved from %1$s to %2$s.', $this->localDay(2), $this->localDay(3)),
                $sent
            ]
        ]);
        $this->assertCount(1, $mailer->sent);
        $this->assertStringContainsString('You reserved Test object', $mailer->sent[0]['subject']);
        $this->assertSame([$member_one->getEmail()], $mailer->sent[0]['recipients']);

        $this->app->handle($this->takeRequest([]));
        $this->expectFlashData(['success_detected' => ['You have just borrowed Test object :)', $sent]]);
        $this->assertCount(2, $mailer->sent);
        $this->assertStringContainsString('You borrowed Test object', $mailer->sent[1]['subject']);
        $this->login->logout();

        //late: staff can tell the borrower again
        $rent = new LendRent($this->zdb, (int)$this->getObjectRentId());
        $rent->setDateBegin((new DateTime('-10 days'))->format('Y-m-d H:i:s'));
        $rent->setDateForecast((new DateTime('-2 days'))->format('Y-m-d'));
        $rent->store();
        $page = fn() => (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object', route_args: ['id' => (string)$this->object_id])
        )->getBody();
        $notify = $this->createRequest(
            route_name: 'objectslend_object_donotify',
            route_args: ['id' => (string)$this->object_id],
            method: 'POST'
        );

        $this->logSuperAdmin();
        $this->assertStringContainsString('Send a late return notice', $page());
        $response = $this->app->handle($notify);
        $this->assertSame(
            $this->routeparser->urlFor('objectslend_object', ['id' => (string)$this->object_id]),
            $response->getHeaderLine('Location')
        );
        $this->expectFlashData(['success_detected' => ['A late return notice has been sent to the borrower.']]);
        $this->assertCount(3, $mailer->sent);
        $this->assertStringContainsString('should have been given back', $mailer->sent[2]['subject']);
        $this->assertStringContainsString('Late return notice sent on ' . date('Y-m-d'), $page());
        $this->login->logout();

        //not by members
        $this->logMember($this->dataAdherentOne());
        $this->assertStringNotContainsString('late_notice', $page());
        $this->assertSame(302, $this->app->handle($notify)->getStatusCode());
        $this->assertCount(3, $mailer->sent);
        $this->flash_data = [];
    }

    /**
     * Members send requests, staff accept or decline them from the requests page
     */
    public function testRequests(): void
    {
        $this->setPrefs(member_rent: true);
        $this->assertTrue($this->preferences->setValue(LendPreferences::VALIDATE_REQUESTS, 1, $this->login));
        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 1, $this->login));
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $mailer = new \Galette\Tests\Fixtures\RecordingPHPMailer();
        \Galette\Core\GaletteMail::setMailerFactory(fn() => $mailer);
        $requests_page = fn() => (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_requests')
        )->getBody();

        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $page = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString('id="request_button"', $page);
        $this->assertStringNotContainsString('id="take_now_button"', $page);

        $this->app->handle($this->takeRequest(['date_begin' => '', 'expected_return' => $this->localDay(1)]));
        $this->app->handle(
            $this->takeRequest(['date_begin' => $this->localDay(3), 'expected_return' => $this->localDay(4)])
        );
        $this->expectFlashData([
            'success_detected' => [
                sprintf(
                    'Your request to borrow Test object from %1$s to %2$s has been sent: you will be told once staff have answered.',
                    $this->localDay(0),
                    $this->localDay(1)
                ),
                sprintf(
                    'Your request to borrow Test object from %1$s to %2$s has been sent: you will be told once staff have answered.',
                    $this->localDay(3),
                    $this->localDay(4)
                )
            ]
        ]);
        $this->assertNull($this->getObjectRentId());
        $this->assertCount(0, $mailer->sent);
        $requests = (new \GaletteObjectsLend\Repository\Rents($this->zdb))->getRequests();
        $this->assertCount(2, $requests);

        //members do not answer requests
        $this->assertSame(302, $this->app->handle($this->createRequest(route_name: 'objectslend_requests'))->getStatusCode());
        $this->flash_data = [];
        $this->login->logout();

        $this->logSuperAdmin();
        $page = $requests_page();
        $this->assertStringContainsString('id="requests"', $page);
        $this->assertSame(2, substr_count($page, 'Accept'));

        $accept = $this->createRequest(
            route_name: 'objectslend_request_doaccept',
            route_args: ['id' => (string)$requests[0]->getId()],
            method: 'POST'
        );
        $response = $this->app->handle($accept);
        $this->assertSame($this->routeparser->urlFor('objectslend_requests'), $response->getHeaderLine('Location'));
        $this->expectFlashData([
            'success_detected' => [
                sprintf('Test object is reserved from %1$s to %2$s.', $this->localDay(0), $this->localDay(1)),
                'An email has been sent to the member.'
            ]
        ]);
        $this->assertCount(1, $mailer->sent);
        $this->assertStringContainsString('You reserved Test object', $mailer->sent[0]['subject']);

        //already accepted
        $this->app->handle($accept);
        $this->expectFlashData(['error_detected' => ['This request cannot be accepted.']]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'without appropriate rights, or not a request!');

        $decline = $this->createRequest(
            route_name: 'objectslend_request_dodecline',
            route_args: ['id' => (string)$requests[1]->getId()],
            method: 'POST'
        )->withParsedBody(['reason' => 'Booked for the summer fair']);
        $this->app->handle($decline);
        $this->expectFlashData([
            'success_detected' => [
                'Request for Test object has been declined.',
                'An email has been sent to the member.'
            ]
        ]);
        $this->assertCount(2, $mailer->sent);
        $this->assertStringContainsString('has been declined', $mailer->sent[1]['subject']);
        $this->assertStringContainsString('Booked for the summer fair', $mailer->sent[1]['body']);
        $this->assertStringContainsString('No request is waiting.', $requests_page());
        $this->login->logout();

        //accepted request is picked up from the take page
        $this->logMember($this->dataAdherentOne());
        $page = (string)$this->app->handle($this->lendPageRequest('take'))->getBody();
        $this->assertStringContainsString('id="take_now_button"', $page);
        $this->app->handle($this->takeRequest([]));
        $this->expectFlashData([
            'success_detected' => ['You have just borrowed Test object :)', 'An email has been sent to the borrower.']
        ]);
        $this->assertSame($requests[0]->getId(), $this->getObjectRentId());
    }
}
