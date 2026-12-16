--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Days borrowers were last reminded of an expected return, and told about a late one
ALTER TABLE galette_lend_rents ADD date_reminder date NULL DEFAULT NULL;
ALTER TABLE galette_lend_rents ADD date_overdue_notice date NULL DEFAULT NULL;
