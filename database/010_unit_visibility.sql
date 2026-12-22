-- ============================================================
--  010 · Unit-scoped visibility, stored beside the group figure
--
--  sl_ai_audit.visibility is the share of answers naming ANY
--  Anwar brand -- the group's number. Useful, but it is not what
--  a unit's screen should lead with: A1 Polymer's section read
--  11.5% on an audit in which no Polymer brand was ever named,
--  because Anwar Ispat and Anwar Cement turned up in answers
--  about pipes. The one number a reader takes away was another
--  unit's.
--
--  visibility_unit is the share of answers naming THE AUDITED
--  UNIT'S OWN brands (sl_ai_brand_mention.is_ours, which is
--  already unit-scoped). Both are stored so the headline can be
--  strict while the group trend line keeps its history: changing
--  the meaning of the existing column mid-series would make the
--  Audits chart compare two different definitions.
--
--  NULL means "not yet computed" (an audit written before this
--  column existed); reclassify() backfills every audit on boot.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_ai_audit
  ADD COLUMN visibility_unit DECIMAL(5,2) NULL DEFAULT NULL
      COMMENT 'share of ok answers naming the audited unit''s own brands'
      AFTER visibility;
