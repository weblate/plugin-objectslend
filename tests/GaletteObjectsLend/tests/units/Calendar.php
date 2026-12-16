<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\tests\units;

use ArrayObject;
use Galette\Tests\GaletteTestCase;
use GaletteObjectsLend\Entity\LendRent;
use Safe\DateTimeImmutable;

/**
 * Availability calendar tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Calendar extends GaletteTestCase
{
    protected int $seed = 20261216093512;

    /**
     * Get a rent
     *
     * @param int     $state         Rent state
     * @param string  $date_begin    First day
     * @param ?string $date_forecast Expected return
     */
    private function rent(int $state, string $date_begin, ?string $date_forecast): LendRent
    {
        return new LendRent($this->zdb, new ArrayObject([
            'rent_id' => 1,
            'object_id' => 1,
            'date_begin' => $date_begin,
            'date_forecast' => $date_forecast,
            'date_end' => null,
            'adherent_id' => null,
            'comments' => '',
            'state' => $state
        ]));
    }

    /**
     * Get a calendar of december 2026, on the 16th
     */
    private function calendar(): \GaletteObjectsLend\Calendar
    {
        return new \GaletteObjectsLend\Calendar(
            [
                [
                    'begin' => '2026-12-10',
                    'end' => '2026-12-18',
                    'rent' => $this->rent(LendRent::STATE_ONGOING, '2026-12-10', '2026-12-18')
                ],
                [
                    'begin' => '2026-12-24',
                    'end' => '2026-12-26',
                    'rent' => $this->rent(LendRent::STATE_RESERVED, '2026-12-24', '2026-12-26')
                ],
                [
                    'begin' => '2027-01-02',
                    'end' => '2027-01-03',
                    'rent' => $this->rent(LendRent::STATE_REQUESTED, '2027-01-02', '2027-01-03')
                ]
            ],
            'fr_FR',
            new DateTimeImmutable('2026-12-16 15:42:00')
        );
    }

    /**
     * Test months navigation
     */
    public function testNavigation(): void
    {
        $calendar = $this->calendar();
        $this->assertSame('2026-12', $calendar->getFirstMonth(month: null));
        $this->assertSame('2026-12', $calendar->getFirstMonth('nonsense'));
        $this->assertSame('2026-12', $calendar->getFirstMonth('2026-13'));
        //months over are not shown
        $this->assertSame('2026-12', $calendar->getFirstMonth('2025-06'));
        $this->assertSame('2027-03', $calendar->getFirstMonth('2027-03'));

        $this->assertNull($calendar->getPreviousMonth('2026-12'));
        $this->assertSame('2026-12', $calendar->getPreviousMonth('2027-01'));
        $this->assertSame('2027-01', $calendar->getNextMonth('2026-12'));
        $this->assertSame('2028-01', $calendar->getNextMonth('2027-12'));
    }

    /**
     * Test weeks and days of months
     */
    public function testMonths(): void
    {
        $calendar = $this->calendar();

        $weekdays = $calendar->getWeekDays();
        $this->assertCount(7, $weekdays);
        $this->assertSame('lundi', $weekdays[0]['long']);
        $this->assertSame('dimanche', $weekdays[6]['long']);

        $months = $calendar->getMonths('2026-12');
        $this->assertCount(2, $months);
        $this->assertSame(['2026-12', '2027-01'], array_column($months, 'id'));
        $this->assertSame('décembre 2026', $months[0]['label']);

        //december 2026 begins on a tuesday, and ends on a thursday
        $weeks = $months[0]['weeks'];
        $this->assertCount(5, $weeks);
        $this->assertNull($weeks[0][0]);
        $this->assertSame('2026-12-01', $weeks[0][1]['date'] ?? null);
        $this->assertSame('2026-12-31', $weeks[4][3]['date'] ?? null);
        $this->assertNull($weeks[4][4]);

        $days = [];
        foreach (array_merge(...array_column($months, 'weeks')) as $week) {
            foreach ($week as $day) {
                if ($day !== null) {
                    $days[$day['date']] = $day;
                }
            }
        }
        $this->assertCount(62, $days);

        //days over are not told, even when the object was borrowed
        $this->assertTrue($days['2026-12-15']['past']);
        $this->assertSame('free', $days['2026-12-15']['state']);
        $this->assertTrue($days['2026-12-16']['today']);
        $this->assertFalse($days['2026-12-16']['past']);
        $this->assertSame('mercredi 16 décembre 2026', $days['2026-12-16']['label']);

        $this->assertSame('borrowed', $days['2026-12-16']['state']);
        $this->assertSame('borrowed', $days['2026-12-18']['state']);
        $this->assertSame('free', $days['2026-12-19']['state']);
        $this->assertSame('reserved', $days['2026-12-24']['state']);
        $this->assertSame('reserved', $days['2026-12-26']['state']);
        $this->assertSame('requested', $days['2027-01-02']['state']);
        $this->assertSame('free', $days['2027-01-04']['state']);
    }

    /**
     * Test busy days, given to dates pickers
     */
    public function testBusyDays(): void
    {
        $this->assertSame(
            [
                '2026-12-16' => \GaletteObjectsLend\Calendar::BORROWED,
                '2026-12-17' => \GaletteObjectsLend\Calendar::BORROWED,
                '2026-12-18' => \GaletteObjectsLend\Calendar::BORROWED,
                '2026-12-24' => \GaletteObjectsLend\Calendar::RESERVED,
                '2026-12-25' => \GaletteObjectsLend\Calendar::RESERVED,
                '2026-12-26' => \GaletteObjectsLend\Calendar::RESERVED,
                '2027-01-02' => \GaletteObjectsLend\Calendar::REQUESTED,
                '2027-01-03' => \GaletteObjectsLend\Calendar::REQUESTED
            ],
            $this->calendar()->getBusyDays()
        );
    }
}
