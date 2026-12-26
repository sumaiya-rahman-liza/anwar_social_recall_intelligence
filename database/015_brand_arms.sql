-- ============================================================
--  015 · Conglomerate arms -- WHICH Akij, said out loud
--
--  "Akij" competes with A1 Polymer, Anwar Cement and Anwar Ispat
--  at once -- but it is three different businesses doing it:
--  Akij Plastics, Akij Cement, Akij Ispat. The register carried
--  one bare name, so the Ispat screens said a pipe maker's
--  conglomerate parent was the rival, and nobody could tell which
--  arm a number referred to.
--
--  The arm lives on sl_brand_market, because that is exactly what
--  it is: what this brand is called IN THIS MARKET. Mentions,
--  channels, history all stay attached to the one brand -- only
--  the per-unit display becomes honest. Blank arm = the plain
--  name is already unambiguous.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_brand_market
  ADD COLUMN arm VARCHAR(80) NOT NULL DEFAULT ''
      COMMENT 'what this brand is called in this market, when the bare name is ambiguous';

-- The arms, from the competitor mapping the business supplied
-- (sbu 1 Polymer, 2 Cement, 3 Ispat, 4 Cement Sheet).
UPDATE sl_brand_market bm
  JOIN sl_brand b  ON b.id  = bm.brand_id
  JOIN sl_market mk ON mk.id = bm.market_id
   SET bm.arm = CASE
     WHEN b.name = 'Akij' AND mk.sbu_id = 1 THEN 'Akij Plastics'
     WHEN b.name = 'Akij' AND mk.sbu_id = 2 THEN 'Akij Cement'
     WHEN b.name = 'Akij' AND mk.sbu_id = 3 THEN 'Akij Ispat'
     WHEN b.name = 'ACI'  AND mk.sbu_id = 1 THEN 'ACI Plastics'
     WHEN b.name = 'Gazi' AND mk.sbu_id = 1 THEN 'Gazi Pipes & Tanks'
     WHEN b.name = 'Aramit' AND mk.sbu_id = 4 THEN 'Aramit Cement (sheets)'
     ELSE bm.arm
   END
 WHERE b.name IN ('Akij', 'ACI', 'Gazi', 'Aramit');
