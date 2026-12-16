<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Repository;

use Galette\Core\Db;
use Galette\Entity\Adherent;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;

use function Safe\strtotime;

/**
 * Rents repository
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Rents
{
    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private readonly Db $zdb)
    {
    }

    /**
     * Get rents history of an object, most recent first
     *
     * @param int  $object_id Object ID
     * @param bool $only_last Only retrieve last rent
     *
     * @return LendRent[]
     */
    public function getForObject(int $object_id, bool $only_last = false): array
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->join(
                name: ['a' => PREFIX_DB . Adherent::TABLE],
                on: 'a.' . Adherent::PK . ' = r.adherent_id',
                columns: ['prenom_adh', 'nom_adh'],
                type: Select::JOIN_LEFT
            )
            ->where(['r.object_id' => $object_id])
            ->order('r.date_begin desc');

        if ($only_last === true) {
            $select->offset(0)->limit(1);
        }

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Get objects a member has borrowed and returned, most recent first
     *
     * @param int $member_id Member ID
     *
     * @return LendRent[]
     */
    public function getReturnedBy(int $member_id): array
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->join(
                name: ['o' => PREFIX_DB . LEND_PREFIX . LendObject::TABLE],
                on: 'o.' . LendObject::PK . ' = r.object_id',
                columns: ['object_name' => 'name']
            )
            ->where(['r.adherent_id' => $member_id, 'r.state' => LendRent::STATE_RETURNED])
            ->order('r.date_begin desc');

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Get reservations and requests of an object not over yet, soonest first
     *
     * @param int  $object_id Object ID
     * @param ?int $except_id Reservation to leave out
     *
     * @return LendRent[]
     */
    public function getReservationsFor(int $object_id, ?int $except_id = null): array
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->join(
                name: ['a' => PREFIX_DB . Adherent::TABLE],
                on: 'a.' . Adherent::PK . ' = r.adherent_id',
                columns: ['prenom_adh', 'nom_adh'],
                type: Select::JOIN_LEFT
            )
            ->where(['r.object_id' => $object_id])
            ->order(['r.date_begin', 'r.rent_id']);
        $this->whereCurrentReservation($select);
        if ($except_id !== null) {
            $select->where->notEqualTo('r.' . LendRent::PK, $except_id);
        }

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Get reservations and requests of a member not over yet, soonest first
     *
     * @param int $member_id Member ID
     *
     * @return LendRent[]
     */
    public function getReservedBy(int $member_id): array
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->join(
                name: ['o' => PREFIX_DB . LEND_PREFIX . LendObject::TABLE],
                on: 'o.' . LendObject::PK . ' = r.object_id',
                columns: ['object_name' => 'name']
            )
            ->where(['r.adherent_id' => $member_id])
            ->order(['r.date_begin', 'r.rent_id']);
        $this->whereCurrentReservation($select);

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Get ongoing rents expected back tomorrow, whose borrower has not been reminded yet
     *
     * Rents started today are left out: their borrower knows.
     *
     * @return LendRent[]
     */
    public function getToRemind(): array
    {
        $today = date('Y-m-d');
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $after = date('Y-m-d', strtotime('+2 days'));

        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->where(['r.state' => LendRent::STATE_ONGOING]);
        $select->where
            ->isNull('r.date_end')
            ->isNull('r.date_reminder')
            ->lessThan('r.date_begin', $today)
            ->greaterThanOrEqualTo('r.date_forecast', $tomorrow)
            ->lessThan('r.date_forecast', $after);
        $select->order('r.' . LendRent::PK);

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Get ongoing rents not given back in time, whose borrower has to be told
     *
     * The expected return day is a borrow day: a rent is late from the next day
     * on. Its borrower is told once, then again every $interval days.
     *
     * @param int $interval Days between two notices
     *
     * @return LendRent[]
     */
    public function getOverdueToNotify(int $interval): array
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r')
            ->where(['r.state' => LendRent::STATE_ONGOING]);
        $select->where
            ->isNull('r.date_end')
            ->lessThan('r.date_forecast', date('Y-m-d'))
            ->nest()
                ->isNull('r.date_overdue_notice')
                ->or->lessThanOrEqualTo(
                    'r.date_overdue_notice',
                    date('Y-m-d', strtotime('-' . $interval . ' days'))
                )
            ->unnest();
        $select->order('r.' . LendRent::PK);

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Get requests waiting for staff, soonest first
     *
     * @return LendRent[]
     */
    public function getRequests(): array
    {
        $select = $this->selectRequests()
            ->join(
                name: ['a' => PREFIX_DB . Adherent::TABLE],
                on: 'a.' . Adherent::PK . ' = r.adherent_id',
                columns: ['prenom_adh', 'nom_adh'],
                type: Select::JOIN_LEFT
            )
            ->join(
                name: ['o' => PREFIX_DB . LEND_PREFIX . LendObject::TABLE],
                on: 'o.' . LendObject::PK . ' = r.object_id',
                columns: ['object_name' => 'name']
            )
            ->order(['r.date_begin', 'r.rent_id']);

        $rents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rents[] = new LendRent($this->zdb, $row);
        }
        return $rents;
    }

    /**
     * Count requests waiting for staff
     */
    public function countRequests(): int
    {
        $select = $this->selectRequests()
            ->columns(['count' => new Expression('COUNT(1)')]);
        return (int)$this->zdb->execute($select)->current()['count'];
    }

    /**
     * Select requests whose last day has not passed
     */
    private function selectRequests(): Select
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE, 'r');
        $this->whereCurrentReservation($select, [LendRent::STATE_REQUESTED]);
        return $select;
    }

    /**
     * Restrict to reservations and requests whose last day has not passed
     *
     * @param Select    $select Select on rents, aliased r
     * @param list<int> $states States to keep
     */
    private function whereCurrentReservation(
        Select $select,
        array $states = [LendRent::STATE_RESERVED, LendRent::STATE_REQUESTED]
    ): void {
        $select->where(['r.state' => $states]);
        $select->where->nest()
            ->isNull('r.date_forecast')
            ->or->greaterThanOrEqualTo('r.date_forecast', date('Y-m-d'))
            ->unnest();
    }

    /**
     * Close all ongoing rents of an object
     *
     * Reservations are left as they are.
     *
     * @param int    $object_id Object ID
     * @param string $comments  Comment added to the one of closed rents
     *
     * @return LendRent[] Closed rents
     */
    public function closeAllForObject(int $object_id, string $comments): array
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE)
            ->where(
                [
                    'object_id' => $object_id,
                    'state' => LendRent::STATE_ONGOING
                ]
            );

        $closed = [];
        foreach ($this->zdb->execute($select) as $row) {
            $rent = new LendRent($this->zdb, $row);
            $rent
                ->setDateEnd(date('Y-m-d H:i:s'))
                ->setState(LendRent::STATE_RETURNED);
            if ($comments !== '') {
                $rent->setComments(trim($rent->getComments() . "\n" . $comments));
            }
            $rent->store();
            $closed[] = $rent;
        }

        return $closed;
    }
}
