<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Entity;

use ArrayObject;
use Galette\Core\Db;

/**
 * Storage location of objects
 *
 * @author Mélissa Djebel <melissa.djebel@gmx.net>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendLocation
{
    public const string TABLE = 'locations';
    public const string PK = 'location_id';

    private ?int $location_id = null;
    private string $name = '';
    private bool $is_active = true;

    /**
     * Location constructor
     *
     * @param Db                                 $zdb  Database instance
     * @param int|ArrayObject<string,mixed>|null $args Can be null, an ID or a database row
     */
    public function __construct(private readonly Db $zdb, int|ArrayObject|null $args = null)
    {
        if (is_int($args)) {
            $select = $this->zdb->select(LEND_PREFIX . self::TABLE)
                    ->where([self::PK => $args]);
            $result = $this->zdb->execute($select);
            if ($result->count() == 1) {
                $this->loadFromRS($result->current());
            }
        } elseif (is_object($args)) {
            $this->loadFromRS($args);
        }
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string,mixed> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $this->location_id = (int)$r[self::PK];
        $this->name = (string)$r['name'];
        $this->is_active = $r['is_active'] == '1';
    }

    /**
     * Store current element
     */
    public function store(): void
    {
        $values = [
            'name' => $this->name,
            //Handle booleans for postgres ; bugs #18899 and #19354
            'is_active' => $this->is_active ? 1 : ($this->zdb->isPostgres() ? 'false' : 0)
        ];

        if ($this->location_id === null) {
            $insert = $this->zdb->insert(LEND_PREFIX . self::TABLE)
                    ->values($values);
            $result = $this->zdb->execute($insert);
            if ($result->count() > 0) {
                if ($this->zdb->isPostgres()) {
                    /** @phpstan-ignore-next-line */
                    $this->location_id = (int)$this->zdb->driver->getLastGeneratedValue(
                        PREFIX_DB . 'lend_locations_id_seq'
                    );
                } else {
                    $this->location_id = (int)$this->zdb->driver->getLastGeneratedValue();
                }
            } else {
                throw new \Exception(_T("Location has not been added :(", "objectslend"));
            }
        } else {
            $update = $this->zdb->update(LEND_PREFIX . self::TABLE)
                    ->set($values)
                    ->where([self::PK => $this->location_id]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Delete location; its objects are no longer stored anywhere
     */
    public function delete(): void
    {
        $delete = $this->zdb->delete(LEND_PREFIX . self::TABLE)
                ->where([self::PK => $this->location_id]);
        $this->zdb->execute($delete);
    }

    /**
     * Get ID
     */
    public function getId(): ?int
    {
        return $this->location_id;
    }

    /**
     * Get name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Set name
     *
     * @param string $name Location name
     */
    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Is location active?
     */
    public function isActive(): bool
    {
        return $this->is_active;
    }

    /**
     * Set active
     *
     * @param bool $active Active
     */
    public function setActive(bool $active): self
    {
        $this->is_active = $active;
        return $this;
    }
}
