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

/**
 * Main controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MainController extends GaletteRoutingTestCase
{
    protected int $seed = 20260924101512;
    protected bool $load_plugins = true;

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
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        foreach ($this->orig_prefs as $name => $value) {
            $this->preferences->setValue($name, $value, $this->login);
        }
        $this->login->logout();
        parent::tearDown();
    }

    /**
     * Preferences page shows stored values
     */
    public function testPreferences(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue(LendPreferences::UPLOAD_SIZE_IMAGES, 321, $this->login));

        $test_response = $this->app->handle($this->createRequest(route_name: 'objectslend_preferences'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="pref_objectslend_upload_size_images"', $body);
        $this->assertStringContainsString('value="321"', $body);
        $this->assertStringContainsString('name="pref_objectslend_terms"', $body);
        $this->assertStringContainsString('name="pref_objectslend_reminders_hour"', $body);
        $this->assertMatchesRegularExpression('/<option\\s+value="8"\\s+selected="selected"\\s*>\\s*08:00/', $body);
        //display preferences are gone
        $this->assertStringNotContainsString('pref_objectslend_view_', $body);
    }

    /**
     * Store preferences: unchecked boxes are off, unknown names are ignored
     */
    public function testStorePreferences(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(route_name: 'store_objectlend_preferences', method: 'POST')
            ->withParsedBody([
                LendPreferences::ENABLE_MEMBER_RENT_OBJECT => '1',
                LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID => '3',
                LendPreferences::GENERATED_CONTRIB_INFO_TEXT => ' Rent of {NAME} ',
                LendPreferences::TERMS => '<p>Handle with care</p>',
                LendPreferences::REMINDERS_HOUR => '10',
                'pref_nom' => 'Hijacked',
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(302, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_preferences')],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['success_detected' => ['Preferences have been successfully stored!']]);

        $lendsprefs = new LendPreferences($this->preferences);
        $this->assertTrue($lendsprefs->isEnabled(LendPreferences::ENABLE_MEMBER_RENT_OBJECT));
        //default on, but not posted
        $this->assertFalse($lendsprefs->isEnabled(LendPreferences::AUTO_GENERATE_CONTRIBUTION));
        $this->assertSame(3, $lendsprefs->getContributionTypeId());
        $this->assertSame('Rent of {NAME}', $lendsprefs->getContributionText());
        $this->assertSame('<p>Handle with care</p>', $lendsprefs->getTerms());
        $this->assertSame(10, $lendsprefs->getRemindersHour());
        //not posted: kept
        $this->assertSame(
            $this->orig_prefs[LendPreferences::UPLOAD_SIZE_IMAGES],
            $this->preferences->getPluginValue(LendPreferences::UPLOAD_SIZE_IMAGES)
        );
        $this->assertNotSame('Hijacked', $this->preferences->pref_nom);
    }

    /**
     * Invalid value is reported
     */
    public function testStoreInvalidPreference(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(route_name: 'store_objectlend_preferences', method: 'POST')
            ->withParsedBody([LendPreferences::UPLOAD_SIZE_IMAGES => '-1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(302, $test_response->getStatusCode());
        //an invalid value is not stored
        $this->preferences->load();
        $this->assertNotSame(-1, (int)$this->preferences->getPluginValue(LendPreferences::UPLOAD_SIZE_IMAGES));

        $flash = $this->flash_data['slimFlash'] ?? [];
        $this->assertArrayNotHasKey('success_detected', $flash);
        $this->assertArrayHasKey('error_detected', $flash);
        $this->flash_data = [];
    }

    /**
     * Generated contributions cannot be membership fees
     */
    public function testStoreMembershipFeeContributionType(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue(LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID, 5, $this->login));

        //only donation types are offered
        $test_response = $this->app->handle($this->createRequest(route_name: 'objectslend_preferences'));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('data-value="5"', $body);
        $this->assertStringNotContainsString('data-value="1"', $body);

        $request = $this->createRequest(route_name: 'store_objectlend_preferences', method: 'POST')
            ->withParsedBody([
                LendPreferences::AUTO_GENERATE_CONTRIBUTION => '1',
                LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID => '1',
                LendPreferences::UPLOAD_SIZE_IMAGES => '210',
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Generated contributions must be of a donation type.']]);

        $this->preferences->load();
        $lendsprefs = new LendPreferences($this->preferences);
        $this->assertSame(5, $lendsprefs->getContributionTypeId());
        //other values are stored
        $this->assertSame(210, $lendsprefs->getUploadSize());
    }

    /**
     * Preferences are for admins only
     */
    public function testStorePreferencesAsMember(): void
    {
        $mdata = $this->dataAdherentOne();
        $this->getMemberOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $request = $this->createRequest(route_name: 'store_objectlend_preferences', method: 'POST')
            ->withParsedBody([LendPreferences::UPLOAD_SIZE_IMAGES => '222']);
        $this->app->handle($request);
        $this->assertNotSame(222, (new LendPreferences($this->preferences))->getUploadSize());
    }

    /**
     * Sample data are offered and loaded on an empty catalog only
     */
    public function testLoadSampleData(): void
    {
        $this->zdb->execute($this->zdb->update(LEND_PREFIX . LendObject::TABLE)->set([LendRent::PK => null]));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendRent::TABLE));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendObject::TABLE));

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_preferences'))->getBody();
        $this->assertStringContainsString($this->routeparser->urlFor('objectslend_sample_data'), $body);

        $request = $this->createRequest(route_name: 'objectslend_sample_data', method: 'POST');
        $test_response = $this->app->handle($request);
        $this->assertSame(302, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_objects')],
            $test_response->getHeader('Location')
        );
        $flash = $this->flash_data['slimFlash'] ?? [];
        $this->flash_data = [];
        $this->assertArrayHasKey('success_detected', $flash);
        $this->assertStringStartsWith('Sample data loaded: 16 objects', $flash['success_detected'][0]);

        //no longer offered, and refused
        $body = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_preferences'))->getBody();
        $this->assertStringNotContainsString($this->routeparser->urlFor('objectslend_sample_data'), $body);

        $this->app->handle($this->createRequest(route_name: 'objectslend_sample_data', method: 'POST'));
        $this->expectFlashData(['error_detected' => ['Sample data can only be loaded into an empty catalog.']]);
    }
}
