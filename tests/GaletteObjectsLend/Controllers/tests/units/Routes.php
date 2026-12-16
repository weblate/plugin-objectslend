<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Galette\Tests\GaletteRoutingTestCase;

/**
 * Plugin routes tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Routes extends GaletteRoutingTestCase
{
    protected int $seed = 20261215231840;
    protected bool $load_plugins = true;

    /**
     * Routes are collected from controllers attributes
     */
    public function testRoutesFromAttributes(): void
    {
        $names = [];
        foreach ($this->app->getRouteCollector()->getRoutes() as $route) {
            $name = (string)$route->getName();
            if (str_starts_with($name, 'objectslend_') || $name === 'store_objectlend_preferences') {
                $names[] = $name;
            }
        }

        $expected = [
            'objectslend_preferences',
            'store_objectlend_preferences',
            'objectslend_sample_data',
            'objectslend_category_add',
            'objectslend_category_edit',
            'objectslend_category_action_add',
            'objectslend_category_action_edit',
            'objectslend_photo',
            'objectslend_categories',
            'objectslend_filter_categories',
            'objectslend_remove_category',
            'objectslend_doremove_category',
            'objectslend_location_add',
            'objectslend_location_edit',
            'objectslend_location_action_add',
            'objectslend_location_action_edit',
            'objectslend_locations',
            'objectslend_filter_locations',
            'objectslend_remove_location',
            'objectslend_doremove_location',
            'objectslend_object_add',
            'objectslend_object_edit',
            'objectslend_object_clone',
            'objectslend_object_doclone',
            'objectslend_object_action_add',
            'objectslend_object_action_edit',
            'objectslend_objects',
            'objectslend_filter_objects',
            'objectslend_remove_object',
            'objectslend_doremove_object',
            'objectslend_batch-objectslist',
            'objectslend_remove_objects',
            'objectslend_reservation_docancel',
            'objectslend_objects_print',
            'objectslend_objects_export',
            'objectslend_objects_overdue',
            'objectslend_object_print',
            'objectslend_object',
            'objectslend_objects_display',
            'objectslend_object_take',
            'objectslend_object_dotake',
            'objectslend_object_doreturn',
            'objectslend_object_donotify',
            'objectslend_requests',
            'objectslend_request_doaccept',
            'objectslend_request_dodecline',
            'objectslend_member_borrowings',
            'objectslend_statistics',
            'objectslend_filter_statistics',
            'objectslend_borrowings_export',
        ];
        sort($expected);
        sort($names);
        $this->assertSame($expected, $names);
    }
}
