--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- pictures are stored on disk only; those missing there have been written by the update script
DROP TABLE IF EXISTS galette_lend_pictures;
DROP TABLE IF EXISTS galette_lend_categories_pictures;
