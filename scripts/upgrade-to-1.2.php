<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Updates;

use Galette\Updater\AbstractUpdater;

/**
 * Galette Objects Lend 1.2 upgrade script: pictures on disk only
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo12 extends AbstractUpdater
{
    protected ?string $db_version = '1.2';

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts($this->db_version);
    }

    /**
     * Update instructions
     *
     * Pictures are no longer stored in the database, whose tables are dropped by the SQL script:
     * write those missing on disk first. On failure, tables are kept and update can be run again.
     */
    protected function update(): bool
    {
        return $this->restorePictures(
            LEND_PREFIX . 'pictures',
            'object_id',
            GALETTE_PHOTOS_PATH . 'objectslend/objects/'
        ) && $this->restorePictures(
            LEND_PREFIX . 'categories_pictures',
            'category_id',
            GALETTE_PHOTOS_PATH . 'objectslend/categories/'
        );
    }
}
