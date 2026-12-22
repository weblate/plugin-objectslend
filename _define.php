<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Plugins\PluginDefinition;

return new PluginDefinition(
    name: 'Galette Objects Lend',               //Name
    desc: 'Manage rent/lend of object',         //Short description
    author: 'Mélissa Djebel, Johan Cwiklinski', //Author
    version: '2.3.0',                           //Version
    compver: '2.0.0',                           //Galette version compatibility
    route: 'objectslend',                       //routing name and translation domain
    date: '2026-10-03',                         //Date
    acls: [
        'objectslend_preferences'           => 'admin',
        'store_objectlend_preferences'      => 'admin',
        'objectslend_sample_data'           => 'admin',
        //exact names: Galette catches routes containing "remove", "print" and more in regular expressions
        'objectslend_categories'            => 'objectslend:configure',
        'objectslend_filter_categories'     => 'objectslend:configure',
        'objectslend_category_add'          => 'objectslend:configure',
        'objectslend_category_edit'         => 'objectslend:configure',
        'objectslend_category_action_add'   => 'objectslend:configure',
        'objectslend_category_action_edit'  => 'objectslend:configure',
        'objectslend_locations'             => 'objectslend:configure',
        'objectslend_filter_locations'      => 'objectslend:configure',
        'objectslend_location_add'          => 'objectslend:configure',
        'objectslend_location_edit'         => 'objectslend:configure',
        'objectslend_location_action_add'   => 'objectslend:configure',
        'objectslend_location_action_edit'  => 'objectslend:configure',
        'objectslend_remove_category'       => 'objectslend:remove',
        'objectslend_doremove_category'     => 'objectslend:remove',
        'objectslend_remove_location'       => 'objectslend:remove',
        'objectslend_doremove_location'     => 'objectslend:remove',
        'objectslend_object_add'            => 'objectslend:edit',
        'objectslend_object_edit'           => 'objectslend:edit',
        'objectslend_object_action_add'     => 'objectslend:edit',
        'objectslend_object_action_edit'    => 'objectslend:edit',
        'objectslend_object_clone'          => 'objectslend:edit',
        'objectslend_object_doclone'        => 'objectslend:edit',
        'objectslend_batch-objectslist'     => 'objectslend:edit',
        'objectslend_objects_print'         => 'objectslend:edit',
        'objectslend_objects_export'        => 'objectslend:edit',
        'objectslend_object_print'          => 'objectslend:edit',
        'objectslend_remove_object'         => 'objectslend:remove',
        'objectslend_doremove_object'       => 'objectslend:remove',
        'objectslend_remove_objects'        => 'objectslend:remove',
        'objectslend_object_donotify'       => 'objectslend:lend',
        'objectslend_requests'              => 'objectslend:lend',
        'objectslend_request_doaccept'      => 'objectslend:lend',
        'objectslend_request_dodecline'     => 'objectslend:lend',
        'objectslend_objects_overdue'       => 'objectslend:lend',
        'objectslend_statistics'            => 'objectslend:lend',
        'objectslend_filter_statistics'     => 'objectslend:lend',
        'objectslend_borrowings_export'     => 'objectslend:lend',
        //members borrow and give back objects, as plugin preferences allow
        'objectslend_objects'               => 'member',
        'objectslend_filter_objects'        => 'member',
        'objectslend_objects_display'       => 'member',
        'objectslend_object'                => 'member',
        'objectslend_object_take'           => 'member',
        'objectslend_object_dotake'         => 'member',
        'objectslend_object_doreturn'       => 'member',
        //own ones, or any member ones for staff lending objects
        'objectslend_member_borrowings'     => 'member',
        'objectslend_reservation_docancel'  => 'member'
    ],
    dbver: 1.7
);
