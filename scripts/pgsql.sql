--
-- This file is part of Galette Objects Lend plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

DROP SEQUENCE IF EXISTS galette_lend_objects_id_seq;
CREATE SEQUENCE galette_lend_objects_id_seq
    START 1
    INCREMENT 1
    MAXVALUE 2147483647
    MINVALUE 1
    CACHE 1;

-- sequence for lend rents
DROP SEQUENCE IF EXISTS galette_lend_rents_id_seq;
CREATE SEQUENCE galette_lend_rents_id_seq
    START 1
    INCREMENT 1
    MAXVALUE 2147483647
    MINVALUE 1
    CACHE 1;

-- sequence for lend locations
DROP SEQUENCE IF EXISTS galette_lend_locations_id_seq;
CREATE SEQUENCE galette_lend_locations_id_seq
    START 1
    INCREMENT 1
    MAXVALUE 2147483647
    MINVALUE 1
    CACHE 1;

-- sequence for lend cetegories
DROP SEQUENCE IF EXISTS galette_lend_category_id_seq;
CREATE SEQUENCE galette_lend_category_id_seq
    START 1
    INCREMENT 1
    MAXVALUE 2147483647
    MINVALUE 1
    CACHE 1;


-- Schema
-- REMINDER: Create order IS important, dependencies first !!
DROP TABLE IF EXISTS galette_lend_category CASCADE;
CREATE TABLE galette_lend_category (
    category_id integer DEFAULT nextval('galette_lend_category_id_seq'::text) NOT NULL,
    name character varying(100) NOT NULL,
    is_active boolean NOT NULL,
    rent_days integer NULL DEFAULT NULL,
    PRIMARY KEY (category_id)
);


DROP TABLE IF EXISTS galette_lend_locations CASCADE;
CREATE TABLE galette_lend_locations (
    location_id integer DEFAULT nextval('galette_lend_locations_id_seq'::text) NOT NULL,
    name character varying(100) NOT NULL,
    is_active boolean NOT NULL,
    PRIMARY KEY (location_id)
);


DROP TABLE IF EXISTS galette_lend_rents CASCADE;
CREATE TABLE galette_lend_rents (
    rent_id integer DEFAULT nextval('galette_lend_rents_id_seq'::text) NOT NULL,
    object_id integer NOT NULL,
    date_begin timestamp NOT NULL,
    date_forecast timestamp NULL DEFAULT NULL,
    date_end timestamp DEFAULT NULL,
    adherent_id integer,
    comments text NOT NULL,
    state smallint NOT NULL DEFAULT 2,
    date_reminder date NULL DEFAULT NULL,
    date_overdue_notice date NULL DEFAULT NULL,
    PRIMARY KEY (rent_id),
    CONSTRAINT galette_lend_rents_adherent_id_fkey FOREIGN KEY (adherent_id)
      REFERENCES galette_adherents (id_adh) ON DELETE SET NULL ON UPDATE CASCADE
);
CREATE INDEX galette_lend_rents_date_begin_idx ON galette_lend_rents (date_begin);
CREATE INDEX galette_lend_rents_object_state_idx ON galette_lend_rents (object_id, state);



DROP TABLE IF EXISTS galette_lend_objects CASCADE;
CREATE TABLE galette_lend_objects (
    object_id integer DEFAULT nextval('galette_lend_objects_id_seq'::text) NOT NULL,
    name character varying(100) NOT NULL,
    description text NOT NULL,
    serial_number character varying(30) NOT NULL,
    price numeric(15,3) NOT NULL,
    price_per_day boolean NOT NULL DEFAULT FALSE,
    dimension character varying(100) NOT NULL,
    weight numeric(15,3) NOT NULL,
    is_active boolean NOT NULL,
    category_id integer,
    rent_price numeric(15,3) NULL,
    deposit numeric(15,3) NOT NULL DEFAULT 0,
    rent_id integer,
    location_id integer NULL DEFAULT NULL,
    in_maintenance boolean NOT NULL DEFAULT FALSE,
    PRIMARY KEY (object_id),
    CONSTRAINT galette_lend_objects_location_id_fkey FOREIGN KEY (location_id)
      REFERENCES galette_lend_locations (location_id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT galette_lend_objects_category_id_fkey FOREIGN KEY (category_id)
      REFERENCES galette_lend_category (category_id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT galette_lend_objects_rent_id_fkey FOREIGN KEY (rent_id)
      REFERENCES galette_lend_rents (rent_id) ON DELETE RESTRICT ON UPDATE CASCADE
);

ALTER TABLE galette_lend_rents ADD CONSTRAINT galette_lend_rents_object_id_fkey FOREIGN KEY (object_id)
  REFERENCES galette_lend_objects (object_id) ON DELETE RESTRICT ON UPDATE CASCADE;
