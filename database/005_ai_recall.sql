-- ============================================================
--  005 · AI Recall — what the answer engines say about us
--
--  A second, separate half of the portal.
--
--  Social listening asks what PEOPLE say. This asks what the MACHINES
--  say, because a growing share of "which cement sheet should I buy"
--  never reaches a search results page at all — ChatGPT, Gemini,
--  Copilot, Google's AI Overviews and Perplexity answer it directly,
--  name three brands, and the buyer never sees a tenth link.
--
--  If Anwar is not one of those three, we are invisible in a channel
--  that does not appear in any existing report.
--
--  HOW IT IS MEASURED, AND WHY IT IS HONEST
--  ----------------------------------------
--  We ask the engines ourselves, through their own documented APIs,
--  with our own key, and keep the whole answer. Nothing is scraped and
--  nothing is inferred: the evidence is the response text, stored
--  verbatim, and every number on every screen is derived from it. Open
--  an answer and you read exactly what the engine said.
--
--  WHAT IS DELIBERATELY NOT CLAIMED
--  --------------------------------
--  This measures what an engine says TO US, from our IP, with no chat
--  history, at one moment. It is a sample, not a census: these models
--  are non-deterministic and personalised, so two runs differ. That is
--  why an audit records every answer and the UI reports a rate with a
--  sample size rather than a single confident percentage.
--
--  Run after 004_evidence_and_alerts.sql.
-- ============================================================

SET NAMES utf8mb4;


-- ------------------------------------------------------------
--  Engines
--
--  A table, not an ENUM: this list changes every few months.
--  `kind` selects the request shape in AiEngine.php -- almost
--  everything now speaks the OpenAI chat-completions dialect, which
--  is why one adapter covers most of them.
-- ------------------------------------------------------------
CREATE TABLE sl_ai_engine (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(30)  NOT NULL UNIQUE,
  name        VARCHAR(80)  NOT NULL,
  kind        ENUM('OPENAI','GEMINI','ANTHROPIC','PERPLEXITY','CLOUDFLARE','CUSTOM') NOT NULL DEFAULT 'OPENAI',
  endpoint    VARCHAR(300) NOT NULL DEFAULT '',
  model       VARCHAR(120) NOT NULL DEFAULT '',
  -- Sealed with Crypto, same format as every other secret here.
  key_enc     TEXT         NULL,
  -- Does this engine browse the live web before answering? It changes
  -- how a result should be read: a browsing engine reflects what is
  -- findable today, a non-browsing one reflects its training data.
  browses     TINYINT(1)   NOT NULL DEFAULT 0,
  accent      VARCHAR(9)   NOT NULL DEFAULT '#64748b',
  status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'INACTIVE',
  last_error  VARCHAR(500) NOT NULL DEFAULT '',
  sort_order  INT NOT NULL DEFAULT 0,
  INDEX (status, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO sl_ai_engine (code, name, kind, endpoint, model, browses, accent, sort_order) VALUES
 ('openai',     'ChatGPT (OpenAI)',  'OPENAI',     'https://api.openai.com/v1/chat/completions',               'gpt-4o-mini',          0, '#10a37f', 1),
 ('gemini',     'Gemini (Google AI)',   'GEMINI',     'https://generativelanguage.googleapis.com/v1beta/models',  'gemini-3.8-flash',     0, '#4285f4', 2),
 ('deepseek',   'DeepSeek',          'OPENAI',     'https://api.deepseek.com/chat/completions',                'deepseek-chat',        0, '#4d6bfe', 3),
 ('perplexity', 'Perplexity',        'PERPLEXITY', 'https://api.perplexity.ai/chat/completions',               'sonar',                1, '#20808d', 4),
 ('anthropic',  'Claude (Anthropic)','ANTHROPIC',  'https://api.anthropic.com/v1/messages',                    'claude-sonnet-4-5',    0, '#d97757', 5),
 ('grok',       'Grok (xAI)',        'OPENAI',     'https://api.x.ai/v1/chat/completions',                     'grok-2-latest',        0, '#111827', 6),
 -- Cloudflare Workers AI: a free daily allowance, and an independent
 -- model family (Llama) rather than another frontier lab -- which
 -- makes it a genuinely different opinion rather than a second vote
 -- from the same training data.
 ('cloudflare', 'Llama (Cloudflare)','CLOUDFLARE', 'https://api.cloudflare.com/client/v4/accounts/{account}/ai/run', '@cf/meta/llama-3.3-70b-instruct-fp8-fast', 0, '#f6821f', 7);


-- ------------------------------------------------------------
--  Questions
--
--  The buying questions a real customer would type. Kept per unit,
--  because "which cement sheet for a poultry shed" belongs to Cement
--  Sheet and tells Ispat nothing.
--
--  Bangla and Banglish matter enormously here: a Dhaka contractor
--  types "chad dhalai er jonno kon cement bhalo", and the engines
--  answer that differently from the English equivalent.
-- ------------------------------------------------------------
CREATE TABLE sl_ai_question (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id      TINYINT UNSIGNED NULL,
  market_id   INT UNSIGNED NULL,
  text        VARCHAR(500) NOT NULL,
  topic       VARCHAR(80)  NOT NULL DEFAULT '',
  intent      ENUM('DISCOVERY','COMPARISON','PRICE','HOWTO','SUPPLIER') NOT NULL DEFAULT 'DISCOVERY',
  lang        ENUM('en','bn','banglish') NOT NULL DEFAULT 'en',
  status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  is_demo     TINYINT(1) NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_text (text),
  INDEX (sbu_id, status),
  CONSTRAINT fk_q_market FOREIGN KEY (market_id) REFERENCES sl_market(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Audits — one measurement run
-- ------------------------------------------------------------
CREATE TABLE sl_ai_audit (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id      TINYINT UNSIGNED NULL,
  label       VARCHAR(160) NOT NULL DEFAULT '',
  state       ENUM('RUNNING','MEASURED','FAILED') NOT NULL DEFAULT 'RUNNING',
  engines     VARCHAR(300) NOT NULL DEFAULT '',   -- comma list of engine codes
  questions_n INT UNSIGNED NOT NULL DEFAULT 0,
  answers_n   INT UNSIGNED NOT NULL DEFAULT 0,
  -- Share of answers that named us at all. The headline of the whole
  -- section, stored on the run so a historical figure never changes
  -- when a brand is renamed later.
  visibility  DECIMAL(6,2) NULL,
  started_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  cost_note   VARCHAR(200) NOT NULL DEFAULT '',
  is_demo     TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (sbu_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Answers — the evidence
--
--  `body` is the engine's reply, verbatim and complete. Every
--  percentage in this half of the portal is derived from these rows,
--  and the Answers screen shows them in full, so a figure nobody
--  believes can be checked by reading what was actually said.
-- ------------------------------------------------------------
CREATE TABLE sl_ai_answer (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  audit_id    BIGINT UNSIGNED NOT NULL,
  question_id INT UNSIGNED NOT NULL,
  engine      VARCHAR(30)  NOT NULL,
  body        MEDIUMTEXT   NULL,
  ok          TINYINT(1)   NOT NULL DEFAULT 1,
  error       VARCHAR(500) NOT NULL DEFAULT '',
  latency_ms  INT UNSIGNED NULL,
  tokens_in   INT UNSIGNED NULL,
  tokens_out  INT UNSIGNED NULL,
  -- Did any tracked brand get named at all? A question nobody wins is
  -- its own finding: the engine recommended none of the companies we
  -- track, which is an opening rather than a loss.
  named_any   TINYINT(1)   NOT NULL DEFAULT 0,
  named_ours  TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_demo     TINYINT(1)   NOT NULL DEFAULT 0,
  INDEX (audit_id, engine),
  INDEX (question_id),
  CONSTRAINT fk_ans_audit FOREIGN KEY (audit_id) REFERENCES sl_ai_audit(id) ON DELETE CASCADE,
  CONSTRAINT fk_ans_q     FOREIGN KEY (question_id) REFERENCES sl_ai_question(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Which brands an answer named, and how
--
--  `stance` is the measure that matters most, and the one a naive
--  implementation misses: being listed in a table of eleven suppliers
--  is not the same as being the one the engine actually recommends.
--
--    RECOMMENDED  put forward as a choice
--    LISTED       named, but as one of many
--    WARNED       named with a caveat against it
--
--  `rank_pos` is where in the answer it first appears -- first named
--  is read far more often than sixth.
-- ------------------------------------------------------------
CREATE TABLE sl_ai_brand_mention (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  answer_id   BIGINT UNSIGNED NOT NULL,
  audit_id    BIGINT UNSIGNED NOT NULL,
  brand_id    INT UNSIGNED NULL,          -- NULL = a company we do not track
  brand_name  VARCHAR(120) NOT NULL,
  is_ours     TINYINT(1)   NOT NULL DEFAULT 0,
  stance      ENUM('RECOMMENDED','LISTED','WARNED') NOT NULL DEFAULT 'LISTED',
  rank_pos    INT UNSIGNED NOT NULL DEFAULT 99,
  snippet     VARCHAR(600) NOT NULL DEFAULT '',
  INDEX (audit_id, brand_id),
  INDEX (answer_id),
  CONSTRAINT fk_abm_ans   FOREIGN KEY (answer_id) REFERENCES sl_ai_answer(id) ON DELETE CASCADE,
  CONSTRAINT fk_abm_brand FOREIGN KEY (brand_id)  REFERENCES sl_brand(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Citations — which pages the engines read
--
--  The most directly actionable table in this half. If eleven answers
--  quote rflbd.com and none quote ours, that is a content gap with a
--  name and a URL, not a vague instruction to "do more SEO".
-- ------------------------------------------------------------
CREATE TABLE sl_ai_citation (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  answer_id   BIGINT UNSIGNED NOT NULL,
  audit_id    BIGINT UNSIGNED NOT NULL,
  url         VARCHAR(600) NOT NULL,
  domain      VARCHAR(190) NOT NULL,
  -- Whose site is it: ours, a tracked rival's, or neither.
  owner       ENUM('OURS','RIVAL','OTHER') NOT NULL DEFAULT 'OTHER',
  brand_id    INT UNSIGNED NULL,
  INDEX (audit_id, domain),
  INDEX (answer_id),
  CONSTRAINT fk_cit_ans FOREIGN KEY (answer_id) REFERENCES sl_ai_answer(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Which of our own domains count as "ours"
-- ------------------------------------------------------------
CREATE TABLE sl_ai_domain (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  domain    VARCHAR(190) NOT NULL UNIQUE,
  brand_id  INT UNSIGNED NULL,
  owner     ENUM('OURS','RIVAL') NOT NULL DEFAULT 'OURS',
  CONSTRAINT fk_dom_brand FOREIGN KEY (brand_id) REFERENCES sl_brand(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO sl_ai_domain (domain, owner) VALUES
 ('anwargroup.com', 'OURS'),
 ('anwarispat.com', 'OURS'),
 ('anwarcementsheet.com', 'OURS'),
 ('a1polymer.com', 'OURS'),
 ('anwarcement.com', 'OURS');

-- Known rival domains, so a citation can be attributed without a
-- human classifying 400 sites by hand.
INSERT IGNORE INTO sl_ai_domain (domain, owner, brand_id)
SELECT d.domain, 'RIVAL', b.id FROM (
  SELECT 'bsrm.com' domain, 'bsrm' slug UNION ALL
  SELECT 'ksrm.com.bd', 'ksrm'           UNION ALL
  SELECT 'gphispat.com.bd', 'gph'        UNION ALL
  SELECT 'crowncement.com', 'crown-cement' UNION ALL
  SELECT 'shahcement.com', 'shah-cement' UNION ALL
  SELECT 'bashundharacement.com', 'bashundhara' UNION ALL
  SELECT 'rflbd.com', 'rfl'              UNION ALL
  SELECT 'rflpipe.com', 'rfl'            UNION ALL
  SELECT 'akijpipes.com', 'akij'         UNION ALL
  SELECT 'premiercement.com', 'premier-cement' UNION ALL
  SELECT 'nationalpolymer.net', 'npoly'  UNION ALL
  SELECT 'abulkhairsteel.com', 'aks'     UNION ALL
  SELECT 'aramit.com', 'aramit'          UNION ALL
  SELECT 'tigercementbd.com', 'tiger-cement' UNION ALL
  SELECT 'mircement.com', 'mir-cement'
) d JOIN sl_brand b ON b.slug = d.slug;


-- ------------------------------------------------------------
--  Views
-- ------------------------------------------------------------

-- Per brand per audit: the numbers every AI screen reads.
--
-- visibility = share of this audit's answers that named the brand.
-- Not share of mentions: a brand named three times in one answer is
-- still one answer, and counting it three times would reward
-- verbosity rather than presence.
CREATE OR REPLACE VIEW sl_v_ai_brand AS
SELECT m.audit_id,
       m.brand_id,
       MAX(m.brand_name)                               AS brand_name,
       MAX(m.is_ours)                                  AS is_ours,
       COUNT(DISTINCT m.answer_id)                     AS answers_named,
       SUM(m.stance = 'RECOMMENDED')                   AS recommended,
       SUM(m.stance = 'LISTED')                        AS listed,
       SUM(m.stance = 'WARNED')                        AS warned,
       ROUND(AVG(m.rank_pos), 2)                       AS avg_position,
       (SELECT COUNT(*) FROM sl_ai_answer a
         WHERE a.audit_id = m.audit_id AND a.ok = 1)   AS answers_total
FROM sl_ai_brand_mention m
GROUP BY m.audit_id, m.brand_id;
