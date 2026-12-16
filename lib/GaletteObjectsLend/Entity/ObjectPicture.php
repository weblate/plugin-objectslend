<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Entity;

/**
 * Picture for objects
 *
 * @author Mélissa Djebel <melissa.djebel@gmx.net>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ObjectPicture extends Picture
{
    private int $position = 0;

    /**
     * Default constructor.
     *
     * @param mixed|null $objectid Object id
     * @param int        $position Position in the object gallery; 0 for the main photo
     */
    public function __construct(mixed $objectid = null, int $position = 0)
    {
        $this->store_path = self::getStorePath();
        if ($position > 0 && !empty($objectid)) {
            $this->position = $position;
            //other photos are stored next to the main one, as {id}-{position}.{ext}
            $objectid = $objectid . '-' . $position;
        }
        parent::__construct($objectid);
    }

    /**
     * Get position in the object gallery; 0 for the main photo
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Get pictures storage path
     */
    public static function getStorePath(): string
    {
        return GALETTE_PHOTOS_PATH . 'objectslend/objects/';
    }
}
