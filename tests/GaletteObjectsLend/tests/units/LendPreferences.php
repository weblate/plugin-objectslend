<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\tests\units;

use Galette\Core\PreferencesSchema;
use Galette\Tests\GaletteTestCase;

/**
 * Plugin preferences tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendPreferences extends GaletteTestCase
{
    protected int $seed = 20240519131740;
    protected bool $load_plugins = true;

    /**
     * Preferences are declared to core, with their defaults
     */
    public function testDefaults(): void
    {
        $schema = \GaletteObjectsLend\LendPreferences::getSchema();
        $this->assertCount(9, $schema);
        foreach (array_keys($schema) as $name) {
            $this->assertStringStartsWith(\GaletteObjectsLend\LendPreferences::PREFIX, $name);
            $this->assertSame('objectslend', PreferencesSchema::getOwner($name));
        }

        $prefs = new \GaletteObjectsLend\LendPreferences($this->preferences);
        $this->assertTrue($prefs->isEnabled(\GaletteObjectsLend\LendPreferences::ENABLE_MEMBER_RENT_OBJECT));
        $this->assertSame('', $prefs->getTerms());
        $this->assertSame(5, $prefs->getContributionTypeId());
        $this->assertSame('Location de {NAME} {DESCRIPTION} {SERIAL_NUMBER}', $prefs->getContributionText());

        $values = $prefs->toArray();
        $this->assertCount(9, $values);
        $this->assertTrue($values['notify_borrowers']);
        $this->assertFalse($values['validate_requests']);
        $this->assertSame(0, $values['upload_size_images']);
        $this->assertSame('', $values['terms']);
        $this->assertSame(8, $values['reminders_hour']);
        $this->assertSame(8, $prefs->getRemindersHour());
    }

    /**
     * Reminders hour is an hour of the day
     */
    public function testRemindersHour(): void
    {
        $prefs = new \GaletteObjectsLend\LendPreferences($this->preferences);
        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::REMINDERS_HOUR, 0, $this->login)
        );
        $this->preferences->load();
        $this->assertSame(0, $prefs->getRemindersHour());

        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::REMINDERS_HOUR, 23, $this->login)
        );
        $this->assertFalse(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::REMINDERS_HOUR, 24, $this->login)
        );
        $this->preferences->load();
        $this->assertSame(23, $prefs->getRemindersHour());

        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::REMINDERS_HOUR, 8, $this->login)
        );
    }

    /**
     * Values are read from core preferences
     */
    public function testChange(): void
    {
        $prefs = new \GaletteObjectsLend\LendPreferences($this->preferences);
        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID, 3, $this->login)
        );
        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::ENABLE_MEMBER_RENT_OBJECT, 0, $this->login)
        );
        $this->assertSame(3, $prefs->getContributionTypeId());
        $this->assertFalse($prefs->isEnabled(\GaletteObjectsLend\LendPreferences::ENABLE_MEMBER_RENT_OBJECT));

        $this->assertFalse(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::GENERATED_CONTRIBUTION_TYPE_ID, -3, $this->login)
        );
        //an invalid value is not stored
        $this->preferences->load();
        $this->assertSame(3, $prefs->getContributionTypeId());
    }

    /**
     * Pictures follow core images size unless the plugin sets its own
     */
    public function testUploadSize(): void
    {
        $prefs = new \GaletteObjectsLend\LendPreferences($this->preferences);
        $this->assertSame(\Galette\IO\File::MAX_FILE_SIZE, $prefs->getUploadSize());

        $this->assertTrue($this->preferences->setValue('pref_upload_size_images', 4096, $this->login));
        $this->assertSame(4096, $prefs->getUploadSize());

        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::UPLOAD_SIZE_IMAGES, 512, $this->login)
        );
        $this->assertSame(512, $prefs->getUploadSize());

        $picture = (new \GaletteObjectsLend\Entity\ObjectPicture())->setMaxLength($prefs->getUploadSize());
        $this->assertSame(512, $picture->getMaxLength());
    }

    /**
     * Terms are purified markup; an emptied editor means there are none
     */
    public function testTerms(): void
    {
        $prefs = new \GaletteObjectsLend\LendPreferences($this->preferences);

        $this->assertTrue(
            $this->preferences->setValue(
                \GaletteObjectsLend\LendPreferences::TERMS,
                '<p>Bring it back <strong>clean</strong></p><script>alert(1)</script>',
                $this->login
            )
        );
        $this->assertSame('<p>Bring it back <strong>clean</strong></p>', $prefs->getTerms());

        $this->assertTrue(
            $this->preferences->setValue(\GaletteObjectsLend\LendPreferences::TERMS, '<p><br></p>', $this->login)
        );
        $this->assertSame('', $prefs->getTerms());
    }
}
