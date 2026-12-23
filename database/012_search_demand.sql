-- ============================================================
--  012 · Search demand -- what a question is worth in buyers
--
--  "A1 Polymer is not named for pipes" lands differently when the
--  next line is "and 390 people a month search 'upvc pipe price in
--  bangladesh'". Volume is what turns a gap into a priority.
--
--  Figures are entered by hand (or later by a keyword API) with
--  their source and date, because a search volume without a source
--  is a rumour. Seeded with the Semrush estimates published in the
--  Markopolo audit of Anwar Group, December 2026 -- real numbers,
--  honestly attributed, replaceable the day we measure our own.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sl_search_demand (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  keyword          VARCHAR(190) NOT NULL UNIQUE,
  monthly_searches INT UNSIGNED NOT NULL,
  topic            VARCHAR(60)  NOT NULL DEFAULT '',
  source           VARCHAR(160) NOT NULL DEFAULT '',
  noted_at         DATE         NOT NULL,
  INDEX (topic)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO sl_search_demand (keyword, monthly_searches, topic, source, noted_at) VALUES
 ('cement price in bangladesh',    2400, 'Cement',  'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('rod price in bangladesh',       1600, 'Steel',   'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('tin price in bangladesh',        590, 'Roofing', 'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('upvc pipe price in bangladesh',  390, 'Pipes',   'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('anwar cement',                   390, 'Cement',  'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('anwar cement sheet',             390, 'Roofing', 'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('anwar ispat',                    320, 'Steel',   'Semrush estimate, Markopolo audit', '2026-12-14'),
 ('a1 polymer',                     260, 'Pipes',   'Semrush estimate, Markopolo audit', '2026-12-14');
