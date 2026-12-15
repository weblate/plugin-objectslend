--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Statuses mixed up storage locations, borrow durations and objects condition.
-- In stock statuses some rent used become locations, but a single one is no location at all;
-- unused ones, like examples installed with the plugin, are left out.
CREATE SEQUENCE galette_lend_locations_id_seq
    START 1
    INCREMENT 1
    MAXVALUE 2147483647
    MINVALUE 1
    CACHE 1;

CREATE TABLE galette_lend_locations (
    location_id integer DEFAULT nextval('galette_lend_locations_id_seq'::text) NOT NULL,
    name character varying(100) NOT NULL,
    is_active boolean NOT NULL,
    PRIMARY KEY (location_id)
);

INSERT INTO galette_lend_locations (location_id, name, is_active)
  SELECT s.status_id, s.status_text, s.is_active FROM galette_lend_status s
  WHERE s.in_stock = TRUE
    AND EXISTS (SELECT 1 FROM galette_lend_rents r WHERE r.status_id = s.status_id)
    AND (SELECT COUNT(*) FROM galette_lend_status u
      WHERE u.in_stock = TRUE
        AND EXISTS (SELECT 1 FROM galette_lend_rents r WHERE r.status_id = u.status_id)) > 1;
SELECT setval('galette_lend_locations_id_seq', COALESCE((SELECT MAX(location_id) FROM galette_lend_locations), 0) + 1, false);

ALTER TABLE galette_lend_objects ADD COLUMN location_id integer NULL DEFAULT NULL;
ALTER TABLE galette_lend_objects ADD COLUMN in_maintenance boolean NOT NULL DEFAULT FALSE;
ALTER TABLE galette_lend_objects ADD CONSTRAINT galette_lend_objects_location_id_fkey FOREIGN KEY (location_id)
  REFERENCES galette_lend_locations (location_id) ON DELETE SET NULL ON UPDATE CASCADE;
ALTER TABLE galette_lend_category ADD COLUMN rent_days integer NULL DEFAULT NULL;

-- Objects are stored where they last were in stock
UPDATE galette_lend_objects SET location_id = (
  SELECT r.status_id FROM galette_lend_rents r
  INNER JOIN galette_lend_locations l ON l.location_id = r.status_id
  WHERE r.object_id = galette_lend_objects.object_id
  ORDER BY r.date_begin DESC, r.rent_id DESC LIMIT 1
);

-- Out of stock without a borrower (repair, out of order, lost...): in maintenance,
-- for the administrator to tell whether they are back or withdrawn
UPDATE galette_lend_objects SET in_maintenance = TRUE WHERE rent_id IN (
  SELECT r.rent_id FROM galette_lend_rents r
  INNER JOIN galette_lend_status s ON s.status_id = r.status_id
  WHERE s.in_stock = FALSE AND r.adherent_id IS NULL
);

-- Borrow duration moves to categories, when members borrowed its objects with a single one
UPDATE galette_lend_category c SET rent_days = (
  SELECT MIN(s.rent_day_number) FROM galette_lend_rents r
  INNER JOIN galette_lend_status s ON s.status_id = r.status_id
  INNER JOIN galette_lend_objects o ON o.object_id = r.object_id
  WHERE o.category_id = c.category_id AND s.in_stock = FALSE
    AND s.rent_day_number > 0 AND r.adherent_id IS NOT NULL
  HAVING COUNT(DISTINCT s.rent_day_number) = 1
);

-- An object in stock has no current rent
UPDATE galette_lend_objects SET rent_id = NULL WHERE rent_id IN (
  SELECT r.rent_id FROM galette_lend_rents r
  INNER JOIN galette_lend_status s ON s.status_id = r.status_id
  WHERE s.in_stock = TRUE
);

-- Rents left open that are no longer current ended when the next one began
UPDATE galette_lend_rents SET date_end = COALESCE(
    (SELECT MIN(n.date_begin) FROM galette_lend_rents n
      WHERE n.object_id = galette_lend_rents.object_id
        AND (n.date_begin > galette_lend_rents.date_begin
          OR (n.date_begin = galette_lend_rents.date_begin AND n.rent_id > galette_lend_rents.rent_id))),
    date_begin
  )
  WHERE date_end IS NULL
    AND rent_id NOT IN (SELECT rent_id FROM galette_lend_objects WHERE rent_id IS NOT NULL);

-- Neither has an object in maintenance: what is left open without a member ends now
UPDATE galette_lend_rents SET date_end = CURRENT_TIMESTAMP WHERE date_end IS NULL AND adherent_id IS NULL;
UPDATE galette_lend_objects SET rent_id = NULL WHERE rent_id IN (
  SELECT rent_id FROM galette_lend_rents WHERE adherent_id IS NULL
);

-- Without a member, rents in stock were stock moves.
-- Others are kept: nothing tells repairs from borrowings of members removed since.
DELETE FROM galette_lend_rents WHERE adherent_id IS NULL
  AND status_id IN (SELECT status_id FROM galette_lend_status WHERE in_stock = TRUE);

ALTER TABLE galette_lend_rents DROP COLUMN status_id;
DROP TABLE galette_lend_status;
DROP SEQUENCE galette_lend_status_id_seq;
