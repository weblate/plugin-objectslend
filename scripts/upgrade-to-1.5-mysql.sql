--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Borrowings can be reserved ahead (1), ongoing (2), returned (3) or cancelled (4)
ALTER TABLE galette_lend_rents ADD state tinyint(1) NOT NULL DEFAULT 2;
UPDATE galette_lend_rents SET state = 3 WHERE date_end IS NOT NULL;
ALTER TABLE galette_lend_rents ADD KEY object_state (object_id, state);
