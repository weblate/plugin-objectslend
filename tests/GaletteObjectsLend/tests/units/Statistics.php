<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\tests\units;

use GaletteObjectsLend\Entity\LendRent;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

/**
 * Lend statistics tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Statistics extends TestCase
{
    /**
     * Get statistics of year 2026, on june 15th
     */
    private function statistics(): \GaletteObjectsLend\Statistics
    {
        $objects = [
            ['id' => 1, 'name' => 'Drill', 'category_id' => 1, 'price' => 100.0, 'active' => true],
            ['id' => 2, 'name' => 'Saw', 'category_id' => 1, 'price' => 50.0, 'active' => true],
            ['id' => 3, 'name' => 'Chess', 'category_id' => null, 'price' => 20.0, 'active' => true],
            ['id' => 4, 'name' => 'Old game', 'category_id' => 2, 'price' => 10.0, 'active' => false],
            //retired, never borrowed: its category is left out
            ['id' => 5, 'name' => 'Broken bike', 'category_id' => 3, 'price' => 30.0, 'active' => false],
        ];
        $rents = [
            //begun the year before, given back late in january
            [
                'object_id' => 1,
                'adherent_id' => 10,
                'begin' => '2025-12-20',
                'forecast' => '2026-01-05',
                'end' => '2026-01-10',
                'state' => LendRent::STATE_RETURNED
            ],
            [
                'object_id' => 1,
                'adherent_id' => 11,
                'begin' => '2026-03-01',
                'forecast' => '2026-03-10',
                'end' => '2026-03-05',
                'state' => LendRent::STATE_RETURNED
            ],
            [
                'object_id' => 2,
                'adherent_id' => 10,
                'begin' => '2026-06-10',
                'forecast' => '2026-06-20',
                'end' => null,
                'state' => LendRent::STATE_ONGOING
            ],
            //borrower removed since
            [
                'object_id' => 4,
                'adherent_id' => null,
                'begin' => '2026-02-01',
                'forecast' => '2026-02-02',
                'end' => '2026-02-02',
                'state' => LendRent::STATE_RETURNED
            ],
        ];

        return new \GaletteObjectsLend\Statistics(
            objects: $objects,
            categories: [1 => 'Tools', 2 => 'Games', 3 => 'Bikes'],
            rents: $rents,
            from: new DateTimeImmutable('2026-01-01'),
            to: new DateTimeImmutable('2026-12-31'),
            locale: 'en_US',
            today: new DateTimeImmutable('2026-06-15')
        );
    }

    /**
     * An object given back and borrowed again the same day is used once that day
     */
    public function testDistinctDays(): void
    {
        $rent = ['object_id' => 1, 'adherent_id' => 10, 'state' => LendRent::STATE_RETURNED];
        $stats = new \GaletteObjectsLend\Statistics(
            objects: [['id' => 1, 'name' => 'Drill', 'category_id' => null, 'price' => 10.0, 'active' => true]],
            categories: [],
            rents: [
                $rent + ['begin' => '2026-01-04', 'forecast' => null, 'end' => '2026-01-06'],
                $rent + ['begin' => '2026-01-02', 'forecast' => null, 'end' => '2026-01-04'],
                $rent + ['begin' => '2026-01-04', 'forecast' => null, 'end' => '2026-01-04']
            ],
            from: new DateTimeImmutable('2026-01-01'),
            to: new DateTimeImmutable('2026-01-10'),
            locale: 'en_US',
            today: new DateTimeImmutable('2026-01-10')
        );
        $this->assertSame(50, $stats->getUsageRate());
        $top = $stats->getTopObjects();
        $this->assertSame(3, $top[0]['borrowings']);
        $this->assertSame(5, $top[0]['days']);
        //3, 3 and 1 days: each borrowing counts in the average
        $this->assertSame(2.3, $stats->getAverageDays());
    }

    /**
     * Key figures: borrowings begun in the period, returns in the period
     */
    public function testKeyFigures(): void
    {
        $stats = $this->statistics();
        $this->assertSame(3, $stats->getBorrowings());
        $this->assertSame(2, $stats->getBorrowers());
        //22, 5 and 2 days
        $this->assertSame(9.7, $stats->getAverageDays());
        $this->assertSame(1, $stats->getLate());
        $this->assertSame(33, $stats->getLateRate());
        //21 days of 3 active objects, over 166 days
        $this->assertSame(4, $stats->getUsageRate());
    }

    /**
     * Most borrowed and unused objects
     */
    public function testObjects(): void
    {
        $stats = $this->statistics();
        $this->assertSame(
            [
                ['id' => 1, 'name' => 'Drill', 'active' => true, 'borrowings' => 1, 'days' => 15, 'rate' => 9],
                ['id' => 2, 'name' => 'Saw', 'active' => true, 'borrowings' => 1, 'days' => 6, 'rate' => 4],
                ['id' => 4, 'name' => 'Old game', 'active' => false, 'borrowings' => 1, 'days' => 2, 'rate' => 1],
            ],
            $stats->getTopObjects()
        );
        $this->assertCount(2, $stats->getTopObjects(2));
        $this->assertSame([['id' => 3, 'name' => 'Chess']], $stats->getUnused());
    }

    /**
     * Categories: only active objects count and are valued, uncategorized ones last
     */
    public function testCategories(): void
    {
        $this->assertSame(
            [
                ['id' => 2, 'name' => 'Games', 'objects' => 0, 'value' => 0.0, 'borrowings' => 1, 'rate' => 0],
                ['id' => 1, 'name' => 'Tools', 'objects' => 2, 'value' => 150.0, 'borrowings' => 2, 'rate' => 6],
                ['id' => null, 'name' => null, 'objects' => 1, 'value' => 20.0, 'borrowings' => 0, 'rate' => 0],
            ],
            $this->statistics()->getCategories()
        );
    }

    /**
     * Timeline: months up to today, years for long periods
     */
    public function testTimeline(): void
    {
        $this->assertSame(
            [
                ['label' => 'Jan 2026', 'count' => 0, 'width' => 0],
                ['label' => 'Feb 2026', 'count' => 1, 'width' => 100],
                ['label' => 'Mar 2026', 'count' => 1, 'width' => 100],
                ['label' => 'Apr 2026', 'count' => 0, 'width' => 0],
                ['label' => 'May 2026', 'count' => 0, 'width' => 0],
                ['label' => 'Jun 2026', 'count' => 1, 'width' => 100],
            ],
            $this->statistics()->getTimeline()
        );

        $stats = new \GaletteObjectsLend\Statistics(
            objects: [],
            categories: [],
            rents: [
                [
                    'object_id' => 1,
                    'adherent_id' => 10,
                    'begin' => '2024-05-02',
                    'forecast' => '2024-05-03',
                    'end' => '2024-05-03',
                    'state' => LendRent::STATE_RETURNED
                ],
            ],
            from: new DateTimeImmutable('2024-05-02'),
            to: new DateTimeImmutable('2026-06-15'),
            locale: 'en_US',
            today: new DateTimeImmutable('2026-06-15')
        );
        $this->assertSame(
            [
                ['label' => '2024', 'count' => 1, 'width' => 100],
                ['label' => '2025', 'count' => 0, 'width' => 0],
                ['label' => '2026', 'count' => 0, 'width' => 0],
            ],
            $stats->getTimeline()
        );
        //no active object: no usage rate
        $this->assertNull($stats->getUsageRate());
    }

    /**
     * Periods to choose from, and their days
     */
    public function testPeriods(): void
    {
        $today = new DateTimeImmutable('2026-06-15 14:30');
        $this->assertSame(
            ['last', '2026', '2025', '2024', 'all'],
            \GaletteObjectsLend\Statistics::getPeriods('2024-05-02', $today)
        );
        $this->assertSame(['last', '2026', 'all'], \GaletteObjectsLend\Statistics::getPeriods(first_day: null, today: $today));

        $bounds = fn(string $period, ?string $first): array => array_map(
            fn(DateTimeImmutable $day): string => $day->format('Y-m-d H:i'),
            \GaletteObjectsLend\Statistics::getBounds($period, $first, $today)
        );
        $this->assertSame(['2025-07-01 00:00', '2026-06-15 00:00'], $bounds('last', null));
        $this->assertSame(['2025-01-01 00:00', '2025-12-31 00:00'], $bounds('2025', null));
        $this->assertSame(['2024-05-02 00:00', '2026-06-15 00:00'], $bounds('all', '2024-05-02'));
        $this->assertSame(['2026-06-15 00:00', '2026-06-15 00:00'], $bounds('all', null));
    }
}
