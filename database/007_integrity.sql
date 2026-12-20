-- ============================================================
--  007 · Integrity constraints
--
--  Every rule below was already enforced in PHP. These make the
--  database enforce them too, because application-level correctness
--  survives exactly as long as nobody writes a second code path.
--
--  The specific failures these prevent were all found by running the
--  system, not by reading it.
-- ============================================================

SET NAMES utf8mb4;


-- ------------------------------------------------------------
--  One row per brand per answer
--
--  A brand named three times in one answer is still ONE answer that
--  named it. Without this key, a re-parse (or a retry that did not
--  clear first) silently doubles a brand's visibility, and the error
--  is invisible because every individual row looks correct.
--
--  INSERT IGNORE in the parser then makes a repeat parse idempotent
--  rather than additive.
-- ------------------------------------------------------------
ALTER TABLE sl_ai_brand_mention
  ADD UNIQUE KEY uq_answer_brand (answer_id, brand_id);


-- ------------------------------------------------------------
--  One row per URL per answer
--
--  Same reasoning. An engine that cites the same page twice in one
--  answer has cited one page, and counting it twice inflates that
--  domain's share of citations.
-- ------------------------------------------------------------
ALTER TABLE sl_ai_citation
  ADD COLUMN url_key VARCHAR(185) AS (LEFT(url, 185)) STORED,
  ADD UNIQUE KEY uq_answer_url (answer_id, url_key);


-- ------------------------------------------------------------
--  One answer per (audit, question, engine)
--
--  An audit asks each question of each engine once. A retry that
--  re-inserted instead of updating would count the same question
--  twice in the denominator and quietly move every percentage.
-- ------------------------------------------------------------
ALTER TABLE sl_ai_answer
  ADD UNIQUE KEY uq_audit_question_engine (audit_id, question_id, engine);


-- ------------------------------------------------------------
--  Brand slugs and keywords
--
--  sl_brand.slug is already UNIQUE. sl_keyword is keyed on
--  (term, brand_id), which allows the same term for two brands -- that
--  is deliberate and correct, because "Akij" genuinely is a keyword
--  for more than one Akij company. The AI matcher resolves that
--  ambiguity separately, by refusing an alias that points at more
--  than one brand.
-- ------------------------------------------------------------
