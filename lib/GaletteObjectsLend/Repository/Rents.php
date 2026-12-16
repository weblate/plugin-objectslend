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
use Laminas\Db\Sql\Select;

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
     * Get reservations of an object not over yet, soonest first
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
     * Get reservations of a member not over yet, soonest first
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
     * Restrict to reservations whose last day has not passed
     *
     * @param Select $select Select on rents, aliased r
     */
    private function whereCurrentReservation(Select $select): void
    {
        $select->where(['r.state' => LendRent::STATE_RESERVED]);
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
     */
    public function closeAllForObject(int $object_id, string $comments): void
    {
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE)
            ->where(
                [
                    'object_id' => $object_id,
                    'state' => LendRent::STATE_ONGOING
                ]
            );

        foreach ($this->zdb->execute($select) as $row) {
            $rent = new LendRent($this->zdb, $row);
            $rent
                ->setDateEnd(date('Y-m-d H:i:s'))
                ->setState(LendRent::STATE_RETURNED);
            if ($comments !== '') {
                $rent->setComments(trim($rent->getComments() . "\n" . $comments));
            }
            $rent->store();
        }
    }
}
