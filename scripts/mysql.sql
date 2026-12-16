--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS galette_lend_category;
CREATE TABLE galette_lend_category (
  category_id int(10) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  is_active tinyint(1) NOT NULL,
  rent_days int(10) unsigned NULL DEFAULT NULL,
  PRIMARY KEY (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_lend_locations;
CREATE TABLE galette_lend_locations (
  location_id int(10) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  is_active tinyint(1) NOT NULL,
  PRIMARY KEY (location_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_lend_rents;
CREATE TABLE galette_lend_rents (
  rent_id int(10) unsigned NOT NULL AUTO_INCREMENT,
  object_id int(10) unsigned NOT NULL,
  date_begin datetime NOT NULL,
  date_forecast DATETIME NULL DEFAULT NULL,
  date_end datetime DEFAULT NULL,
  adherent_id int(10) unsigned DEFAULT NULL,
  comments text NOT NULL,
  state tinyint(1) NOT NULL DEFAULT 2,
  date_reminder date NULL DEFAULT NULL,
  date_overdue_notice date NULL DEFAULT NULL,
  PRIMARY KEY (rent_id),
  KEY date_begin (date_begin),
  KEY object_state (object_id, state),
  CONSTRAINT galette_lend_rents_adherent_id_fkey FOREIGN KEY (adherent_id)
    REFERENCES galette_adherents (id_adh) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT galette_lend_rents_object_id_fkey FOREIGN KEY (object_id)
    REFERENCES galette_lend_objects (object_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

DROP TABLE IF EXISTS galette_lend_objects;
CREATE TABLE galette_lend_objects (
  object_id int(10) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  description text NOT NULL,
  serial_number varchar(30) NOT NULL,
  price decimal(15,3) NOT NULL,
  price_per_day tinyint(1) NOT NULL DEFAULT FALSE,
  dimension varchar(100) NOT NULL,
  weight decimal(15,3) NOT NULL,
  is_active tinyint(1) NOT NULL,
  category_id INT(10) UNSIGNED NULL,
  rent_price DECIMAL(15,3) NULL,
  deposit decimal(15,3) NOT NULL DEFAULT 0,
  rent_id int(10) unsigned NULL DEFAULT NULL,
  location_id int(10) unsigned NULL DEFAULT NULL,
  in_maintenance tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (object_id),
  CONSTRAINT galette_lend_objects_location_id_fkey FOREIGN KEY (location_id)
    REFERENCES galette_lend_locations (location_id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT galette_lend_objects_category_id_fkey FOREIGN KEY (category_id)
    REFERENCES galette_lend_category (category_id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT galette_lend_objects_rent_id_fkey FOREIGN KEY (rent_id)
    REFERENCES galette_lend_rents (rent_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

SET FOREIGN_KEY_CHECKS=1;
