--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- never used
ALTER TABLE galette_lend_objects DROP COLUMN nb_available;

-- comments are no longer cut
ALTER TABLE galette_lend_rents ALTER COLUMN comments TYPE text;

-- display preferences are gone: filled fields are shown, thumbnails have a fixed size
DELETE FROM galette_preferences WHERE nom_pref IN (
    'pref_objectslend_thumb_max_width', 'pref_objectslend_thumb_max_height',
    'pref_objectslend_view_thumbnail', 'pref_objectslend_view_category',
    'pref_objectslend_view_date_forecast', 'pref_objectslend_view_description',
    'pref_objectslend_view_dimension', 'pref_objectslend_view_lend_price',
    'pref_objectslend_view_list_price_sum', 'pref_objectslend_view_price',
    'pref_objectslend_view_serial', 'pref_objectslend_view_weight'
);
