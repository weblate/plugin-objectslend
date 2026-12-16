<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\IO;

use ArrayObject;
use DateTimeImmutable;
use Galette\Core\Db;
use Galette\Entity\Adherent;
use Galette\IO\CsvOut;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use Laminas\Db\Sql\Select;

use function Safe\preg_replace;

/**
 * Objects inventory and borrowings history CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendCsv extends CsvOut
{
    public const string OBJECTS_FILE = 'objectslend_objects.csv';
    public const string RENTS_FILE = 'objectslend_borrowings.csv';

    /**
     * Default constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private readonly Db $zdb)
    {
        parent::__construct();
    }

    /**
     * Export objects inventory
     *
     * @param LendObject[] $objects Objects, with their current rent
     */
    public function exportObjects(array $objects): void
    {
        $this->setExportFileName(self::OBJECTS_FILE);

        $labels = [
            _T("Name", "objectslend"),
            _T("Description", "objectslend"),
            _T("Category", "objectslend"),
            _T("Serial number", "objectslend"),
            _T("Location", "objectslend"),
            _T("Price", "objectslend"),
            _T("Borrow price", "objectslend"),
            _T("Price per day", "objectslend"),
            _T("Deposit", "objectslend"),
            _T("Dimensions", "objectslend"),
            _T("Weight", "objectslend"),
            _T("Active", "objectslend"),
            _T("In maintenance", "objectslend"),
            _T("Borrowed by", "objectslend"),
            _T("Borrowed since", "objectslend"),
            _T("Return", "objectslend")
        ];

        //members names as in other exports
        $borrowers = [];
        foreach ($objects as $object) {
            if ($object->getRentId() !== null && $object->getIdAdh() !== null) {
                $borrowers[] = $object->getIdAdh();
            }
        }
        $names = Adherent::getSNames($this->zdb, $borrowers);

        $rows = [];
        foreach ($objects as $object) {
            $borrowed = $object->getRentId() !== null;
            $rows[] = [
                $object->getName(),
                $this->toText($object->getDescription()),
                $object->getCategoryName() ?? '',
                $object->getSerialNumber(),
                $object->getLocationName() ?? '',
                $object->getPrice(),
                $object->getRentPrice(),
                $this->yesNo($object->isPricePerDay()),
                $object->getDeposit(),
                $object->getDimension(),
                $object->getWeight(),
                $this->yesNo($object->isObjectActive()),
                $this->yesNo($object->isInMaintenance()),
                $borrowed ? ($names[(int)$object->getIdAdh()] ?? '') : '',
                $borrowed ? $object->getDateBegin() : '',
                $borrowed ? $object->getDateForecast() : ''
            ];
        }

        $this->writeExport($rows, $labels, 'lend objects');
    }

    /**
     * Export borrowings history: rents that begin in a period, whatever their state
     *
     * @param DateTimeImmutable $from First day
     * @param DateTimeImmutable $to   Last day
     */
    public function exportRents(DateTimeImmutable $from, DateTimeImmutable $to): void
    {
        $this->setExportFileName(self::RENTS_FILE);

        $labels = [
            _T("Object", "objectslend"),
            _T("Serial number", "objectslend"),
            _T("Category", "objectslend"),
            _T("Member", "objectslend"),
            _T("State", "objectslend"),
            _T("Begin", "objectslend"),
            _T("Expected return", "objectslend"),
            _T("End", "objectslend"),
            _T("Comments", "objectslend")
        ];

        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->columns([Adherent::PK => 'adherent_id', 'state', 'date_begin', 'date_forecast', 'date_end', 'comments'])
            ->join(
                ['o' => PREFIX_DB . LEND_PREFIX . LendObject::TABLE],
                'o.' . LendObject::PK . ' = r.' . LendObject::PK,
                ['object' => 'name', 'serial_number']
            )
            ->join(
                name: ['c' => PREFIX_DB . LEND_PREFIX . LendCategory::TABLE],
                on: 'c.' . LendCategory::PK . ' = o.' . LendCategory::PK,
                columns: ['category' => 'name'],
                type: Select::JOIN_LEFT
            )
            ->order(['r.date_begin', 'r.' . LendRent::PK]);
        $select->where
            ->greaterThanOrEqualTo('r.date_begin', $from->format('Y-m-d'))
            ->lessThan('r.date_begin', $to->modify('+1 day')->format('Y-m-d'));

        $rows = [];
        foreach ($this->zdb->execute($select) as $rent) {
            $rows[] = new ArrayObject(
                [
                    'object' => $rent['object'],
                    'serial_number' => $rent['serial_number'],
                    'category' => $rent['category'] ?? '',
                    Adherent::PK => $rent[Adherent::PK],
                    'state' => $this->getStateName((int)$rent['state']),
                    'begin' => $this->getExportedDate($rent['date_begin']),
                    'forecast' => $this->getExportedDate($rent['date_forecast'] ?? ''),
                    'end' => $this->getExportedDate($rent['date_end'] ?? ''),
                    'comments' => $rent['comments']
                ],
                ArrayObject::ARRAY_AS_PROPS
            );
        }
        $this->setMembersNames($this->zdb, $rows);

        $this->writeExport($rows, $labels, 'lend borrowings');
    }

    /**
     * Get the name of a rent state
     *
     * @param int $state Rent state
     */
    private function getStateName(int $state): string
    {
        return match ($state) {
            LendRent::STATE_RESERVED => _T("Reserved", "objectslend"),
            LendRent::STATE_ONGOING => _T("Borrowed", "objectslend"),
            LendRent::STATE_RETURNED => _T("Returned", "objectslend"),
            LendRent::STATE_CANCELLED => _T("Cancelled", "objectslend"),
            LendRent::STATE_REQUESTED => _T("Awaiting acceptance", "objectslend"),
            default => (string)$state
        };
    }

    /**
     * Plain text of an HTML value
     *
     * @param string $html HTML value
     */
    private function toText(string $html): string
    {
        $text = preg_replace('#<br\s*/?>|</(p|li|h\d|blockquote)>#i', "\n", $html);
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Yes or No
     *
     * @param bool $value Value
     */
    private function yesNo(bool $value): string
    {
        return $value ? _T("Yes") : _T("No");
    }
}
