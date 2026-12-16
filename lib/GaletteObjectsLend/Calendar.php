<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use GaletteObjectsLend\Entity\LendRent;
use IntlDateFormatter;
use Safe\DateTimeImmutable;

use function Safe\preg_match;

/**
 * Monthly availability calendar of an object
 *
 * Built from busy periods (see LendService::getBusyPeriods()): each day
 * is free, borrowed, reserved or requested. Weeks begin on monday.
 *
 * @phpstan-type Period array{begin: string, end: string, rent: LendRent}
 * @phpstan-type Day array{date: string, day: int, state: string, past: bool, today: bool, label: string}
 * @phpstan-type Month array{id: string, label: string, weeks: list<list<Day|null>>}
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Calendar
{
    public const string FREE = 'free';
    public const string BORROWED = 'borrowed';
    public const string RESERVED = 'reserved';
    public const string REQUESTED = 'requested';

    private DateTimeImmutable $today;

    /**
     * Main constructor
     *
     * @param list<Period>       $periods Busy periods, raw dates
     * @param string             $locale  Locale names of months and days are given in
     * @param ?DateTimeImmutable $today   Current day, for tests
     */
    public function __construct(
        private array $periods,
        private string $locale,
        ?DateTimeImmutable $today = null
    ) {
        $this->today = ($today ?? new DateTimeImmutable())->setTime(0, 0);
    }

    /**
     * Get first month to show: the requested one, never before the current one
     *
     * @param ?string $month Requested month, as YYYY-MM
     */
    public function getFirstMonth(?string $month): string
    {
        $current = $this->today->format('Y-m');
        if ($month === null || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            return $current;
        }
        return max($current, $month);
    }

    /**
     * Get month before the given one, if it is not over
     *
     * @param string $month Month, as YYYY-MM
     */
    public function getPreviousMonth(string $month): ?string
    {
        $previous = $this->month($month)->modify('-1 month')->format('Y-m');
        return $previous < $this->today->format('Y-m') ? null : $previous;
    }

    /**
     * Get month after the given one
     *
     * @param string $month Month, as YYYY-MM
     */
    public function getNextMonth(string $month): string
    {
        return $this->month($month)->modify('+1 month')->format('Y-m');
    }

    /**
     * Get days names, from monday
     *
     * @return list<array{short: string, long: string}>
     */
    public function getWeekDays(): array
    {
        $short = $this->formatter('EEE');
        $long = $this->formatter('EEEE');
        $days = [];
        //2024-01-01 was a monday
        $day = new DateTimeImmutable('2024-01-01');
        for ($i = 0; $i < 7; $i++) {
            $days[] = [
                'short' => (string)$short->format($day),
                'long' => (string)$long->format($day)
            ];
            $day = $day->modify('+1 day');
        }
        return $days;
    }

    /**
     * Get months, one after the other
     *
     * @param string $first First month, as YYYY-MM
     * @param int    $count How many months
     *
     * @return list<Month>
     */
    public function getMonths(string $first, int $count = 2): array
    {
        $title = $this->formatter('LLLL y');
        $months = [];
        $month = $this->month($first);
        for ($i = 0; $i < $count; $i++) {
            $months[] = [
                'id' => $month->format('Y-m'),
                'label' => (string)$title->format($month),
                'weeks' => $this->getWeeks($month)
            ];
            $month = $month->modify('+1 month');
        }
        return $months;
    }

    /**
     * Get days that are not free, from today, with their state
     *
     * Next two years only: a period may have any length.
     *
     * @return array<string, string> States, by raw date
     */
    public function getBusyDays(): array
    {
        $days = [];
        $today = $this->today->format('Y-m-d');
        $last = $this->today->modify('+2 years')->format('Y-m-d');
        foreach ($this->periods as $period) {
            $day = new DateTimeImmutable(max($today, $period['begin']));
            $end = min($last, $period['end']);
            while ($day->format('Y-m-d') <= $end) {
                $date = $day->format('Y-m-d');
                $days[$date] ??= $this->getState($date);
                $day = $day->modify('+1 day');
            }
        }
        return $days;
    }

    /**
     * Get state of a day
     *
     * @param string $date Raw date
     */
    public function getState(string $date): string
    {
        foreach ($this->periods as $period) {
            if ($period['begin'] <= $date && $date <= $period['end']) {
                return match (true) {
                    $period['rent']->isRequested() => self::REQUESTED,
                    $period['rent']->isReserved() => self::RESERVED,
                    default => self::BORROWED
                };
            }
        }
        return self::FREE;
    }

    /**
     * Get weeks of a month, completed with null days
     *
     * @param DateTimeImmutable $month First day of the month
     *
     * @return list<list<Day|null>>
     */
    private function getWeeks(DateTimeImmutable $month): array
    {
        $label = $this->formatter(pattern: null);
        $today = $this->today->format('Y-m-d');
        $weeks = [];
        $week = array_fill(0, (int)$month->format('N') - 1, value: null);
        $day = $month;
        while ($day->format('m') === $month->format('m')) {
            $date = $day->format('Y-m-d');
            $week[] = [
                'date' => $date,
                'day' => (int)$day->format('j'),
                'state' => $date < $today ? self::FREE : $this->getState($date),
                'past' => $date < $today,
                'today' => $date === $today,
                'label' => (string)$label->format($day)
            ];
            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }
            $day = $day->modify('+1 day');
        }
        if ($week !== []) {
            $weeks[] = array_pad($week, 7, value: null);
        }
        return $weeks;
    }

    /**
     * Get first day of a month
     *
     * @param string $month Month, as YYYY-MM
     */
    private function month(string $month): DateTimeImmutable
    {
        return new DateTimeImmutable($month . '-01');
    }

    /**
     * Get a dates formatter
     *
     * @param ?string $pattern ICU pattern, null for a full date
     */
    private function formatter(?string $pattern): IntlDateFormatter
    {
        return new IntlDateFormatter(
            locale: $this->locale,
            dateType: $pattern === null ? IntlDateFormatter::FULL : IntlDateFormatter::NONE,
            timeType: IntlDateFormatter::NONE,
            timezone: null,
            calendar: null,
            pattern: $pattern ?? ''
        );
    }
}
