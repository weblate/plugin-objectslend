--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Deposit asked when an object is picked up, given back on return; never recorded as a contribution
ALTER TABLE galette_lend_objects ADD deposit numeric(15,3) NOT NULL DEFAULT 0;
