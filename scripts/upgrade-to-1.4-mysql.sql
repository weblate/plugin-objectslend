--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Statuses mixed up storage locations, borrow durations and objects condition.
-- In stock statuses some rent used become locations, but a single one is no location at all;
-- unused ones, like examples installed with the plugin, are left out.
CREATE TABLE galette_lend_locations (
  location_id int(10) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  is_active tinyint(1) NOT NULL,
  PRIMARY KEY (location_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

INSERT INTO galette_lend_locations (location_id, name, is_active)
  SELECT s.status_id, s.status_text, s.is_active FROM galette_lend_status s
  WHERE s.in_stock = 1
    AND EXISTS (SELECT 1 FROM galette_lend_rents r WHERE r.status_id = s.status_id)
    AND (SELECT COUNT(*) FROM (
      SELECT u.status_id FROM galette_lend_status u
      WHERE u.in_stock = 1
        AND EXISTS (SELECT 1 FROM galette_lend_rents r WHERE r.status_id = u.status_id)
    ) AS stock) > 1;

ALTER TABLE galette_lend_objects ADD location_id int(10) unsigned NULL DEFAULT NULL;
ALTER TABLE galette_lend_objects ADD in_maintenance tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE galette_lend_objects ADD CONSTRAINT galette_lend_objects_location_id_fkey FOREIGN KEY (location_id)
  REFERENCES galette_lend_locations (location_id) ON DELETE SET NULL ON UPDATE CASCADE;
ALTER TABLE galette_lend_category ADD rent_days int(10) unsigned NULL DEFAULT NULL;

-- Objects are stored where they last were in stock
UPDATE galette_lend_objects SET location_id = (
  SELECT r.status_id FROM galette_lend_rents r
  INNER JOIN galette_lend_locations l ON l.location_id = r.status_id
  WHERE r.object_id = galette_lend_objects.object_id
  ORDER BY r.date_begin DESC, r.rent_id DESC LIMIT 1
);

-- Out of stock without a borrower (repair, out of order, lost...): in maintenance,
-- for the administrator to tell whether they are back or withdrawn
UPDATE galette_lend_objects SET in_maintenance = 1 WHERE rent_id IN (
  SELECT r.rent_id FROM galette_lend_rents r
  INNER JOIN galette_lend_status s ON s.status_id = r.status_id
  WHERE s.in_stock = 0 AND r.adherent_id IS NULL
);

-- Borrow duration moves to categories, when members borrowed its objects with a single one
UPDATE galette_lend_category c SET rent_days = (
  SELECT MIN(s.rent_day_number) FROM galette_lend_rents r
  INNER JOIN galette_lend_status s ON s.status_id = r.status_id
  INNER JOIN galette_lend_objects o ON o.object_id = r.object_id
  WHERE o.category_id = c.category_id AND s.in_stock = 0
    AND s.rent_day_number > 0 AND r.adherent_id IS NOT NULL
  HAVING COUNT(DISTINCT s.rent_day_number) = 1
);

-- An object in stock has no current rent
UPDATE galette_lend_objects SET rent_id = NULL WHERE rent_id IN (
  SELECT r.rent_id FROM galette_lend_rents r
  INNER JOIN galette_lend_status s ON s.status_id = r.status_id
  WHERE s.in_stock = 1
);

-- Rents left open that are no longer current ended when the next one began
UPDATE galette_lend_rents r
  LEFT JOIN galette_lend_objects o ON o.rent_id = r.rent_id
  SET r.date_end = COALESCE(
    (SELECT MIN(n.date_begin) FROM (SELECT rent_id, object_id, date_begin FROM galette_lend_rents) AS n
      WHERE n.object_id = r.object_id
        AND (n.date_begin > r.date_begin OR (n.date_begin = r.date_begin AND n.rent_id > r.rent_id))),
    r.date_begin
  )
  WHERE r.date_end IS NULL AND o.object_id IS NULL;

-- Neither has an object in maintenance: what is left open without a member ends now
UPDATE galette_lend_rents SET date_end = CURRENT_TIMESTAMP WHERE date_end IS NULL AND adherent_id IS NULL;
UPDATE galette_lend_objects SET rent_id = NULL WHERE rent_id IN (
  SELECT rent_id FROM galette_lend_rents WHERE adherent_id IS NULL
);

-- Without a member, rents in stock were stock moves.
-- Others are kept: nothing tells repairs from borrowings of members removed since.
DELETE FROM galette_lend_rents WHERE adherent_id IS NULL
  AND status_id IN (SELECT status_id FROM galette_lend_status WHERE in_stock = 1);

ALTER TABLE galette_lend_rents DROP FOREIGN KEY galette_lend_rents_status_id_fkey;
ALTER TABLE galette_lend_rents DROP COLUMN status_id;
DROP TABLE galette_lend_status;
