-- ============================================================
--  017 · A site knows which unit it is the face of
--
--  Sites hang off brands, and a conglomerate's brand sits in
--  several units' scopes -- so Akij's CEMENT site was turning up
--  in the ISPAT section, next to Akij's ispat site, both labelled
--  "Akij". The brand is shared; the websites are not.
--
--  sbu_id NULL means "this site speaks for the brand wherever it
--  competes" -- right for bsrm.com, wrong for akijcement.com.
--  Set, it pins the site to one unit's view.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_site
  ADD COLUMN sbu_id TINYINT UNSIGNED NULL
      COMMENT 'NULL = shows wherever the brand competes; set = the one unit this site is the face of';

-- The two Akij sites that prompted this, pinned where they belong
-- (sbu 2 Cement, 3 Ispat). Other conglomerate sites get pinned on
-- the Filing card, or automatically when added with a domain that
-- names the arm.
UPDATE sl_site SET sbu_id = 3 WHERE url LIKE '%akijispat%';
UPDATE sl_site SET sbu_id = 2 WHERE url LIKE '%akijcement%';
