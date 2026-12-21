<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\IO\UploadSize;

/**
 * Plugin preferences
 *
 * They are stored by core preferences, which this class declares them to and
 * reads them from. Names are the former `lend_parameters` codes, lowercased
 * and prefixed; the upgrade script relies on it.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class LendPreferences
{
    public const string PREFIX = 'pref_objectslend_';

    /** Allow non staff members to rent objects */
    public const string ENABLE_MEMBER_RENT_OBJECT = self::PREFIX . 'enable_member_rent_object';
    /** Generate automatically a contribution when an object is rented */
    public const string AUTO_GENERATE_CONTRIBUTION = self::PREFIX . 'auto_generate_contribution';
    /** Type of the generated contribution */
    public const string GENERATED_CONTRIBUTION_TYPE_ID = self::PREFIX . 'generated_contribution_type_id';
    /** Information text of the generated contribution, with placeholders */
    public const string GENERATED_CONTRIB_INFO_TEXT = self::PREFIX . 'generated_contrib_info_text';
    /** Maximum size of an uploaded picture, in Ko; 0 follows core images one */
    public const string UPLOAD_SIZE_IMAGES = self::PREFIX . 'upload_size_images';
    /** Send emails to borrowers: borrowing, reservation, return reminders */
    public const string NOTIFY_BORROWERS = self::PREFIX . 'notify_borrowers';
    /** Members borrowings and reservations wait for staff to accept them */
    public const string VALIDATE_REQUESTS = self::PREFIX . 'validate_requests';
    /** Terms members accept when they borrow an object; none to ask nothing */
    public const string TERMS = self::PREFIX . 'terms';
    /** Hour of the day before which the cron command sends no return reminders */
    public const string REMINDERS_HOUR = self::PREFIX . 'reminders_hour';

    /**
     * Constructor
     *
     * @param Preferences $preferences Core preferences
     */
    public function __construct(private Preferences $preferences)
    {
    }

    /**
     * Get the preferences the plugin declares
     *
     * Defaults are the ones the former install scripts inserted; contribution
     * type 5 is the "donation in money" core installs.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getSchema(): array
    {
        $schema = [
            self::GENERATED_CONTRIBUTION_TYPE_ID => [
                'type' => PreferencesSchema::TYPE_INT,
                'default' => 5,
                'min' => 0,
                'error' => PreferencesSchema::ERR_POSITIVE_NUMBER,
            ],
            self::GENERATED_CONTRIB_INFO_TEXT => [
                'type' => PreferencesSchema::TYPE_STRING,
                'default' => 'Location de {NAME} {DESCRIPTION} {SERIAL_NUMBER}',
            ],
            self::UPLOAD_SIZE_IMAGES => [
                'type' => PreferencesSchema::TYPE_INT,
                'default' => 0,
                'min' => 0,
                'error' => PreferencesSchema::ERR_POSITIVE_NUMBER,
            ],
            self::REMINDERS_HOUR => [
                'type' => PreferencesSchema::TYPE_INT,
                'default' => 8,
                'min' => 0,
                'max' => 23,
                'error' => PreferencesSchema::ERR_POSITIVE_NUMBER,
            ],
            //markup, purified by core on the way in and out
            self::TERMS => [
                'type' => PreferencesSchema::TYPE_HTML,
                'default' => '',
            ],
        ];

        foreach (self::getBooleans() as $name => $default) {
            $schema[$name] = [
                'type' => PreferencesSchema::TYPE_BOOL,
                'default' => $default,
            ];
        }

        return $schema;
    }

    /**
     * Get yes/no preferences, with their default value
     *
     * A form does not post an unchecked box: this is the list to tell it
     * from a value that was not part of the form at all.
     *
     * @return array<string, bool>
     */
    public static function getBooleans(): array
    {
        return [
            self::ENABLE_MEMBER_RENT_OBJECT => true,
            self::AUTO_GENERATE_CONTRIBUTION => true,
            self::NOTIFY_BORROWERS => true,
            self::VALIDATE_REQUESTS => false,
        ];
    }

    /**
     * Is a yes/no preference on?
     *
     * @param string $name Preference name, one of the class constants
     */
    public function isEnabled(string $name): bool
    {
        return (bool)$this->preferences->getPluginValue($name);
    }

    /**
     * Get type of the generated contribution
     */
    public function getContributionTypeId(): int
    {
        return (int)$this->preferences->getPluginValue(self::GENERATED_CONTRIBUTION_TYPE_ID);
    }

    /**
     * Get information text of the generated contribution
     */
    public function getContributionText(): string
    {
        return (string)$this->preferences->getPluginValue(self::GENERATED_CONTRIB_INFO_TEXT);
    }

    /**
     * Get maximum size of an uploaded picture, in Ko
     *
     * Unless set, it is the one core applies to its own pictures.
     */
    public function getUploadSize(): int
    {
        $size = (int)$this->preferences->getPluginValue(self::UPLOAD_SIZE_IMAGES);
        return $size > 0 ? $size : UploadSize::Images->get($this->preferences);
    }

    /**
     * Get hour of the day from which the cron command sends return reminders
     *
     * The cron command of Galette usually runs every few minutes: without it,
     * reminders would leave at its first run after midnight.
     */
    public function getRemindersHour(): int
    {
        return (int)$this->preferences->getPluginValue(self::REMINDERS_HOUR);
    }

    /**
     * Get terms members accept when they borrow an object, as purified markup
     *
     * An empty string when there are none: nothing is then asked. The HTML
     * editor leaves markup behind once emptied, which counts as none.
     */
    public function getTerms(): string
    {
        $terms = trim((string)$this->preferences->getPluginValue(self::TERMS));
        //non-breaking spaces are not text either
        $text = str_replace("\u{a0}", '', html_entity_decode(strip_tags($terms)));
        return trim($text) === '' ? '' : $terms;
    }

    /**
     * Get every preference, named without its prefix, for templates
     *
     * @return array<string, bool|int|string>
     */
    public function toArray(): array
    {
        $values = [];
        foreach (self::getSchema() as $name => $entry) {
            //core hands a false boolean back as an empty string
            $values[substr($name, strlen(self::PREFIX))] = match ($entry['type']) {
                PreferencesSchema::TYPE_BOOL => $this->isEnabled($name),
                PreferencesSchema::TYPE_INT => (int)$this->preferences->getPluginValue($name),
                default => (string)$this->preferences->getPluginValue($name),
            };
        }
        return $values;
    }
}
