<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use Galette\Core\Db;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use IntlDateFormatter;
use Laminas\Db\Sql\Expression;
use Safe\DateTimeImmutable;

use function Safe\preg_match;

/**
 * Lend statistics over a period
 *
 * Borrowings count in the period they began in; borrowed days count
 * in the period, up to today. Usage rate is the share of days active
 * objects were borrowed.
 *
 * @phpstan-type ObjectRow array{id: int, name: string, category_id: ?int, price: float, active: bool}
 * @phpstan-type RentRow array{object_id: int, adherent_id: ?int, begin: string, forecast: ?string, end: ?string, state: int}
 * @phpstan-type ObjectStats array{id: int, name: string, active: bool, borrowings: int, days: int, rate: int}
 * @phpstan-type CategoryStats array{id: ?int, name: ?string, objects: int, value: float, borrowings: int, rate: int}
 * @phpstan-type Bar array{label: string, count: int, width: int}
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Statistics
{
    public const string LAST_MONTHS = 'last';
    public const string ALL = 'all';

    /** Periods longer than this number of months are shown year by year */
    private const int MAX_MONTHS = 24;

    private readonly DateTimeImmutable $today;
    private readonly DateTimeImmutable $last;
    private readonly int $period_days;

    private int $borrowings = 0;
    /** @var array<int, true> */
    private array $borrowers = [];
    private int $returned = 0;
    private int $late = 0;
    private int $returned_days = 0;
    /** @var array<int, array{borrowings: int, days: int}> */
    private array $by_object = [];
    /** @var array<int, list<array{DateTimeImmutable, DateTimeImmutable}>> First and last days of borrowings, by object */
    private array $spans = [];
    /** @var array<string, int> */
    private array $by_month = [];

    /**
     * Main constructor
     *
     * @param list<ObjectRow>    $objects    Objects, retired ones included
     * @param array<int, string> $categories Categories names, by ID
     * @param list<RentRow>      $rents      Borrowings in the period, raw dates
     * @param DateTimeImmutable  $from       First day of the period
     * @param DateTimeImmutable  $to         Last day of the period
     * @param string             $locale     Locale months are named in
     * @param ?DateTimeImmutable $today      Current day, for tests
     */
    public function __construct(
        private readonly array $objects,
        private readonly array $categories,
        array $rents,
        private readonly DateTimeImmutable $from,
        private readonly DateTimeImmutable $to,
        private readonly string $locale,
        ?DateTimeImmutable $today = null
    ) {
        $this->today = ($today ?? new DateTimeImmutable())->setTime(0, 0);
        $this->last = min($this->to, $this->today);
        $this->period_days = max(0, $this->days($this->from, $this->last));

        foreach ($rents as $rent) {
            $this->count($rent);
        }
        foreach ($this->spans as $object_id => $spans) {
            $this->by_object[$object_id]['days'] = $this->distinctDays($spans);
        }
    }

    /**
     * Load statistics of a period from database
     *
     * @param Db                 $zdb    Database instance
     * @param string             $period Period, see getPeriods()
     * @param string             $locale Locale months are named in
     * @param ?DateTimeImmutable $today  Current day, for tests
     * @param ?int               $object Only this object, for its own page
     */
    public static function load(
        Db $zdb,
        string $period,
        string $locale,
        ?DateTimeImmutable $today = null,
        ?int $object = null
    ): self {
        $today = ($today ?? new DateTimeImmutable())->setTime(0, 0);
        [$from, $to] = self::getBounds($period, self::getFirstDay($zdb), $today);

        $categories = [];
        $active = [];
        $select = $zdb->select(LEND_PREFIX . LendCategory::TABLE)
            ->columns([LendCategory::PK, 'name', 'is_active']);
        foreach ($zdb->execute($select) as $row) {
            $categories[(int)$row[LendCategory::PK]] = (string)$row['name'];
            $active[(int)$row[LendCategory::PK]] = (bool)$row['is_active'];
        }

        $objects = [];
        $select = $zdb->select(LEND_PREFIX . LendObject::TABLE)
            ->columns([LendObject::PK, 'name', LendCategory::PK, 'price', 'is_active'])
            ->order('name');
        if ($object !== null) {
            $select->where([LendObject::PK => $object]);
        }
        foreach ($zdb->execute($select) as $row) {
            $objects[] = [
                'id' => (int)$row[LendObject::PK],
                'name' => (string)$row['name'],
                'category_id' => $row[LendCategory::PK] === null ? null : (int)$row[LendCategory::PK],
                'price' => (float)$row['price'],
                //as objects are: inactive when their category is
                'active' => $row['is_active'] && ($active[(int)$row[LendCategory::PK]] ?? true)
            ];
        }

        $rents = [];
        $select = $zdb->select(LEND_PREFIX . LendRent::TABLE)
            ->columns(['object_id', 'adherent_id', 'date_begin', 'date_forecast', 'date_end', 'state'])
            ->where(['state' => [LendRent::STATE_ONGOING, LendRent::STATE_RETURNED]]);
        if ($object !== null) {
            $select->where(['object_id' => $object]);
        }
        $select->where
            ->lessThan('date_begin', $to->modify('+1 day')->format('Y-m-d'))
            ->nest()
                ->isNull('date_end')
                ->or->greaterThanOrEqualTo('date_end', $from->format('Y-m-d'))
            ->unnest();
        foreach ($zdb->execute($select) as $row) {
            $rents[] = [
                'object_id' => (int)$row['object_id'],
                'adherent_id' => $row['adherent_id'] === null ? null : (int)$row['adherent_id'],
                'begin' => substr((string)$row['date_begin'], 0, 10),
                'forecast' => $row['date_forecast'] === null ? null : substr((string)$row['date_forecast'], 0, 10),
                'end' => $row['date_end'] === null ? null : substr((string)$row['date_end'], 0, 10),
                'state' => (int)$row['state']
            ];
        }

        return new self(
            objects: $objects,
            categories: $categories,
            rents: $rents,
            from: $from,
            to: $to,
            locale: $locale,
            today: $today
        );
    }

    /**
     * Get first day an object was borrowed, if any
     *
     * @param Db   $zdb      Database instance
     * @param bool $borrowed Leave out reservations and requests, cancelled ones included
     */
    public static function getFirstDay(Db $zdb, bool $borrowed = true): ?string
    {
        $select = $zdb->select(LEND_PREFIX . LendRent::TABLE)
            ->columns(['first' => new Expression('MIN(date_begin)')]);
        if ($borrowed) {
            $select->where(['state' => [LendRent::STATE_ONGOING, LendRent::STATE_RETURNED]]);
        }
        $first = $zdb->execute($select)->current()['first'] ?? null;
        return $first === null ? null : substr((string)$first, 0, 10);
    }

    /**
     * Get periods to choose from: last twelve months, each year objects were borrowed in, and all
     *
     * @param ?string           $first_day First day an object was borrowed
     * @param DateTimeImmutable $today     Current day
     *
     * @return list<string>
     */
    public static function getPeriods(?string $first_day, DateTimeImmutable $today): array
    {
        $periods = [self::LAST_MONTHS];
        $current = (int)$today->format('Y');
        $first = $first_day === null ? $current : min($current, (int)substr($first_day, 0, 4));
        for ($year = $current; $year >= $first; --$year) {
            $periods[] = (string)$year;
        }
        $periods[] = self::ALL;
        return $periods;
    }

    /**
     * Get first and last days of a period
     *
     * @param string            $period    Period, see getPeriods(); anything else means last twelve months
     * @param ?string           $first_day First day an object was borrowed
     * @param DateTimeImmutable $today     Current day
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    public static function getBounds(string $period, ?string $first_day, DateTimeImmutable $today): array
    {
        $today = $today->setTime(0, 0);
        if (preg_match('/^\d{4}$/', $period) === 1) {
            $year = (int)$period;
            return [$today->setDate($year, 1, 1), $today->setDate($year, 12, 31)];
        }
        if ($period === self::ALL) {
            $first = $first_day === null ? $today : new DateTimeImmutable($first_day);
            return [min($first, $today), $today];
        }
        return [$today->modify('first day of this month')->modify('-11 months'), $today];
    }

    /**
     * Get first day of the period
     */
    public function getFrom(): DateTimeImmutable
    {
        return $this->from;
    }

    /**
     * Get last day of the period
     */
    public function getTo(): DateTimeImmutable
    {
        return $this->to;
    }

    /**
     * Get number of borrowings begun in the period
     */
    public function getBorrowings(): int
    {
        return $this->borrowings;
    }

    /**
     * Get number of members who borrowed objects in the period
     */
    public function getBorrowers(): int
    {
        return count($this->borrowers);
    }

    /**
     * Get average number of days of borrowings returned in the period
     */
    public function getAverageDays(): ?float
    {
        return $this->returned === 0 ? null : round($this->returned_days / $this->returned, 1);
    }

    /**
     * Get share of borrowings returned in the period after their expected day, in percent
     */
    public function getLateRate(): ?int
    {
        return $this->returned === 0 ? null : (int)round(100 * $this->late / $this->returned);
    }

    /**
     * Get number of borrowings returned in the period after their expected day
     */
    public function getLate(): int
    {
        return $this->late;
    }

    /**
     * Get share of days active objects were borrowed, in percent
     */
    public function getUsageRate(): ?int
    {
        $days = 0;
        $nb = 0;
        foreach ($this->objects as $object) {
            if ($object['active']) {
                $days += $this->by_object[$object['id']]['days'] ?? 0;
                ++$nb;
            }
        }
        return $this->rate($days, $nb);
    }

    /**
     * Get most borrowed objects of the period
     *
     * @param int $limit Number of objects
     *
     * @return list<ObjectStats>
     */
    public function getTopObjects(int $limit = 10): array
    {
        $top = [];
        foreach ($this->objects as $object) {
            $counts = $this->by_object[$object['id']] ?? null;
            if ($counts === null || $counts['borrowings'] === 0) {
                continue;
            }
            $top[] = [
                'id' => $object['id'],
                'name' => $object['name'],
                'active' => $object['active'],
                'borrowings' => $counts['borrowings'],
                'days' => $counts['days'],
                'rate' => (int)$this->rate($counts['days'], 1)
            ];
        }
        usort(
            $top,
            fn(array $a, array $b): int => [$b['borrowings'], $b['days']] <=> [$a['borrowings'], $a['days']]
        );
        return array_slice($top, 0, $limit);
    }

    /**
     * Get active objects not borrowed at all in the period
     *
     * @return list<array{id: int, name: string}>
     */
    public function getUnused(): array
    {
        $unused = [];
        foreach ($this->objects as $object) {
            $counts = $this->by_object[$object['id']] ?? ['borrowings' => 0, 'days' => 0];
            if ($object['active'] && $counts['borrowings'] === 0 && $counts['days'] === 0) {
                $unused[] = ['id' => $object['id'], 'name' => $object['name']];
            }
        }
        return $unused;
    }

    /**
     * Get active objects, value, borrowings and usage rate by category, uncategorized objects last
     *
     * @return list<CategoryStats>
     */
    public function getCategories(): array
    {
        $stats = [];
        $days = [];
        foreach ($this->objects as $object) {
            $key = $object['category_id'] !== null && isset($this->categories[$object['category_id']])
                ? $object['category_id']
                : 0;
            $stats[$key] ??= [
                'id' => $key === 0 ? null : $key,
                'name' => $key === 0 ? null : $this->categories[$key],
                'objects' => 0,
                'value' => 0.0,
                'borrowings' => 0,
                'rate' => 0
            ];
            $days[$key] ??= 0;
            $stats[$key]['borrowings'] += $this->by_object[$object['id']]['borrowings'] ?? 0;
            if ($object['active']) {
                ++$stats[$key]['objects'];
                $stats[$key]['value'] += $object['price'];
                $days[$key] += $this->by_object[$object['id']]['days'] ?? 0;
            }
        }

        foreach ($stats as $key => $category) {
            //categories of retired objects only, not borrowed in the period
            if ($category['objects'] === 0 && $category['borrowings'] === 0) {
                unset($stats[$key]);
                continue;
            }
            $stats[$key]['rate'] = (int)$this->rate($days[$key], $category['objects']);
        }
        uasort(
            $stats,
            fn(array $a, array $b): int => [$a['name'] === null, $a['name']] <=> [$b['name'] === null, $b['name']]
        );
        return array_values($stats);
    }

    /**
     * Get borrowings begun each month of the period, or each year for long ones
     *
     * @return list<Bar>
     */
    public function getTimeline(): array
    {
        $by_year = $this->monthsNumber() > self::MAX_MONTHS;
        $counts = [];
        $month = $this->from->modify('first day of this month');
        while ($month <= $this->last) {
            $key = $month->format($by_year ? 'Y' : 'Y-m');
            $counts[$key] = ($counts[$key] ?? 0) + ($this->by_month[$month->format('Y-m')] ?? 0);
            $month = $month->modify('+1 month');
        }

        $max = max([1, ...array_values($counts)]);
        $formatter = new IntlDateFormatter(
            locale: $this->locale,
            dateType: IntlDateFormatter::NONE,
            timeType: IntlDateFormatter::NONE,
            timezone: null,
            calendar: null,
            pattern: 'MMM y'
        );
        $bars = [];
        foreach ($counts as $key => $count) {
            $bars[] = [
                'label' => $by_year
                    ? (string)$key
                    : (string)$formatter->format(new DateTimeImmutable($key . '-01')),
                'count' => $count,
                'width' => (int)round(100 * $count / $max)
            ];
        }
        return $bars;
    }

    /**
     * Count a borrowing
     *
     * @param RentRow $rent Borrowing
     */
    private function count(array $rent): void
    {
        $begin = new DateTimeImmutable($rent['begin']);
        $end = match (true) {
            $rent['end'] !== null => new DateTimeImmutable($rent['end']),
            $rent['state'] === LendRent::STATE_ONGOING => $this->today,
            default => new DateTimeImmutable($rent['forecast'] ?? $rent['begin'])
        };

        $this->by_object[$rent['object_id']] ??= ['borrowings' => 0, 'days' => 0];
        $this->spans[$rent['object_id']][] = [max($begin, $this->from), min($end, $this->last)];

        if ($begin >= $this->from && $begin <= $this->to) {
            ++$this->borrowings;
            ++$this->by_object[$rent['object_id']]['borrowings'];
            $month = $begin->format('Y-m');
            $this->by_month[$month] = ($this->by_month[$month] ?? 0) + 1;
            if ($rent['adherent_id'] !== null) {
                $this->borrowers[$rent['adherent_id']] = true;
            }
        }

        //returns count in the period objects come back in
        if ($rent['state'] === LendRent::STATE_RETURNED && $rent['end'] !== null && $end >= $this->from && $end <= $this->to) {
            ++$this->returned;
            $this->returned_days += $this->days($begin, $end);
            if ($rent['forecast'] !== null && $rent['end'] > $rent['forecast']) {
                ++$this->late;
            }
        }
    }

    /**
     * Number of days an object was borrowed: one given back and borrowed again the same day counts once
     *
     * @param list<array{DateTimeImmutable, DateTimeImmutable}> $spans First and last days of borrowings
     */
    private function distinctDays(array $spans): int
    {
        usort($spans, fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $days = 0;
        $counted = null;
        foreach ($spans as [$first, $last]) {
            if ($counted !== null && $first <= $counted) {
                $first = $counted->modify('+1 day');
            }
            if ($last >= $first) {
                $days += $this->days($first, $last);
                $counted = $last;
            }
        }
        return $days;
    }

    /**
     * Number of days from a day to another, both included; 0 when the second is before the first
     *
     * @param DateTimeImmutable $first First day
     * @param DateTimeImmutable $last  Last day
     */
    private function days(DateTimeImmutable $first, DateTimeImmutable $last): int
    {
        if ($last < $first) {
            return 0;
        }
        return (int)$first->diff($last)->days + 1;
    }

    /**
     * Share of the period some objects were borrowed, in percent
     *
     * @param int $days    Borrowed days
     * @param int $objects Number of objects
     */
    private function rate(int $days, int $objects): ?int
    {
        if ($objects === 0 || $this->period_days === 0) {
            return null;
        }
        return (int)min(100, round(100 * $days / ($objects * $this->period_days)));
    }

    /**
     * Number of months of the period, up to today
     */
    private function monthsNumber(): int
    {
        $diff = $this->from->modify('first day of this month')->diff($this->last);
        return (int)$diff->y * 12 + (int)$diff->m + 1;
    }
}
