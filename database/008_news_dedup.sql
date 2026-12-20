-- ============================================================
--  008 · News dedup and per-unit accuracy
--
--  sl_media_story had no unique key, so every re-sweep of the
--  Google News feed inserted the same story again and the Media
--  screen quietly multiplied its counts. The INSERT ... ON
--  DUPLICATE KEY UPDATE in NewsCollector was dead code without
--  this. Duplicates already on file are collapsed first, then the
--  key lands so they cannot come back.
-- ============================================================

SET NAMES utf8mb4;

-- Collapse existing duplicates: keep the lowest id per
-- (outlet, brand, url).
DELETE t1 FROM sl_media_story t1
INNER JOIN sl_media_story t2
        ON t2.outlet_id = t1.outlet_id
       AND t2.brand_id <=> t1.brand_id
       AND t2.url = t1.url
       AND t2.id < t1.id;

-- One story per outlet per brand per URL, forever.
ALTER TABLE sl_media_story
  ADD UNIQUE KEY uq_story (outlet_id, brand_id, url);
