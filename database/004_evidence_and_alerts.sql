-- ============================================================
--  004 · Evidence, per-unit scoping, and the alarm system
--
--  Three things this file exists for.
--
--  1. EVERY MENTION MUST BE PROVABLE
--     A figure nobody can click through to is an assertion, not a
--     measurement. From here on a mention carries the URL of the real
--     post it came from, and `evidence` records whether that URL was
--     actually resolvable. A row with no working permalink is
--     UNVERIFIED and can be excluded from every screen with one
--     filter, so a report can be made entirely of things a sceptic
--     could open in a browser.
--
--  2. SEPARATION BY BUSINESS UNIT
--     Cement must show cement. The link already exists -- a mention
--     belongs to a brand, a brand fights in markets, a market belongs
--     to an SBU -- but it took a three-table join on every query and
--     competitor mentions were group-wide. sl_mention.sbu_id resolves
--     it once, at write time.
--
--  3. ALARMS
--     The portal is only worth opening if it tells you when something
--     needs you. sl_alert_rule holds what counts as "something", and
--     sl_alert holds what fired -- each alert carrying the mention ids
--     that caused it, so the first question ("show me") is one click.
--
--  Run after 003_listening.sql.
-- ============================================================

SET NAMES utf8mb4;


-- ------------------------------------------------------------
--  Evidence on every mention
--
--  source_kind says HOW this row was obtained, in the specific. The
--  coarser `source` on metric tables says measured/public/modelled;
--  this says which endpoint, so a disputed number can be re-fetched
--  by hand from the same place.
--
--  evidence:
--    VERIFIED    we hold a permalink to the live item
--    NO_LINK     collected, but the source gives no public URL
--                (a Page-level daily total has no single post)
--    DEMO        illustrative; never counted as evidence
--
--  Additive. A second run answers #1060 and changes nothing.
-- ------------------------------------------------------------
ALTER TABLE sl_mention
  ADD COLUMN sbu_id      TINYINT UNSIGNED NULL,
  ADD COLUMN source_kind VARCHAR(30) NOT NULL DEFAULT '',
  ADD COLUMN evidence    ENUM('VERIFIED','NO_LINK','DEMO') NOT NULL DEFAULT 'NO_LINK',
  ADD COLUMN parent_url  VARCHAR(600) NOT NULL DEFAULT '',
  -- The video/post a comment sits under. A comment permalink is far
  -- more useful with the thing it is replying to one click away.
  ADD COLUMN parent_title VARCHAR(400) NOT NULL DEFAULT '',
  ADD COLUMN collected_run CHAR(32) NOT NULL DEFAULT '';

ALTER TABLE sl_mention
  ADD INDEX ix_sbu_said (sbu_id, said_at),
  ADD INDEX ix_evidence (evidence),
  ADD INDEX ix_source_kind (source_kind);

-- Backfill the unit from the brand's markets. A competitor that
-- fights in more than one unit's market gets the lowest sbu_id; the
-- per-unit screens read through sl_brand_market anyway, and this
-- column is a fast path, not the authority.
UPDATE sl_mention m
  JOIN sl_brand b ON b.id = m.brand_id
   SET m.sbu_id = COALESCE(
        b.sbu_id,
        (SELECT MIN(mk.sbu_id) FROM sl_brand_market bm
           JOIN sl_market mk ON mk.id = bm.market_id
          WHERE bm.brand_id = b.id))
 WHERE m.sbu_id IS NULL;

-- Anything already on file that came from the demo generator is
-- demo evidence, whatever else it says.
UPDATE sl_mention SET evidence = 'DEMO' WHERE is_demo = 1;
UPDATE sl_mention SET evidence = 'VERIFIED'
 WHERE is_demo = 0 AND url <> '' AND evidence <> 'VERIFIED';


-- ------------------------------------------------------------
--  Tracked keywords get a unit too, so a search sweep can be run
--  per business unit rather than for the whole group at once.
-- ------------------------------------------------------------
ALTER TABLE sl_keyword
  ADD COLUMN sbu_id   TINYINT UNSIGNED NULL,
  ADD COLUMN priority TINYINT NOT NULL DEFAULT 5,
  -- 1 is swept every run, 9 only on a full sweep. YouTube search
  -- costs 100 quota units a term, so the order matters.
  ADD COLUMN last_swept_at DATETIME NULL,
  ADD INDEX ix_kw_sbu (sbu_id, status, priority);

UPDATE sl_keyword k JOIN sl_brand b ON b.id = k.brand_id
   SET k.sbu_id = b.sbu_id,
       k.priority = CASE WHEN b.kind = 'OWN' THEN 1 ELSE 4 END
 WHERE k.sbu_id IS NULL;


-- ------------------------------------------------------------
--  Press stories need a natural key
--
--  NewsCollector re-reads the same feed every run and relies on
--  ON DUPLICATE KEY UPDATE to skip what it already has. Without a
--  unique key that clause never fires, and every sweep would append
--  the same headlines again -- the Media screen would show the same
--  story forty times by the end of the week.
--
--  Keyed on the URL prefix rather than the headline: publishers edit
--  headlines after posting, and 191 characters is the longest a
--  utf8mb4 index can carry.
--
--  NULLIF is doing real work. A plain LEFT(url,191) turns every story
--  with no URL into the same empty string, and the unique key then
--  refuses the second one -- which is exactly what happened on the
--  first run, because the demo seeder writes stories with no link.
--  NULL is exempt from uniqueness in MySQL, so linkless stories
--  coexist while real URLs still deduplicate.
-- ------------------------------------------------------------
ALTER TABLE sl_media_story
  ADD COLUMN url_key VARCHAR(191)
      AS (NULLIF(LEFT(url, 191), '')) STORED,
  ADD UNIQUE KEY uq_story_url (url_key);


-- ------------------------------------------------------------
--  Alarm rules
--
--  Deliberately a small set of kinds rather than a query language.
--  Each maps to one thing a marketing team actually needs waking up
--  for, and each is computed from mentions that carry evidence.
--
--    NEGATIVE_SPIKE     negative mentions above a multiple of normal
--    COMPLAINT_VOLUME   raw count of complaints in a window
--    UNANSWERED_LEAD    buying intent nobody has handled
--    COMPETITOR_SURGE   a rival's share of voice jumping
--    SHARE_DROP         our share of voice falling
--    CRISIS_KEYWORD     a specific phrase appearing at all
--    SILENCE            a tracked channel stopped returning data
-- ------------------------------------------------------------
CREATE TABLE sl_alert_rule (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id       TINYINT UNSIGNED NULL,          -- NULL = every unit
  name         VARCHAR(160) NOT NULL,
  kind         ENUM('NEGATIVE_SPIKE','COMPLAINT_VOLUME','UNANSWERED_LEAD',
                    'COMPETITOR_SURGE','SHARE_DROP','CRISIS_KEYWORD','SILENCE')
               NOT NULL,
  threshold    DECIMAL(10,2) NOT NULL DEFAULT 0,
  window_hours INT UNSIGNED NOT NULL DEFAULT 24,
  platform     VARCHAR(20)  NOT NULL DEFAULT '',   -- '' = any
  term         VARCHAR(200) NOT NULL DEFAULT '',   -- CRISIS_KEYWORD only
  severity     ENUM('INFO','WARNING','CRITICAL') NOT NULL DEFAULT 'WARNING',
  -- Stops the same condition alerting hourly for a week.
  cooldown_hours INT UNSIGNED NOT NULL DEFAULT 12,
  status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  last_fired_at DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (status, kind),
  INDEX (sbu_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- What fired, and the proof.
--
-- evidence_ids is the list of sl_mention ids behind the number. It is
-- the difference between "negative mentions are up 300%" and a screen
-- that shows you the eleven posts, each one clickable.
CREATE TABLE sl_alert (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  rule_id     INT UNSIGNED NULL,
  sbu_id      TINYINT UNSIGNED NULL,
  brand_id    INT UNSIGNED NULL,
  kind        VARCHAR(30)  NOT NULL,
  severity    ENUM('INFO','WARNING','CRITICAL') NOT NULL DEFAULT 'WARNING',
  title       VARCHAR(300) NOT NULL,
  body        TEXT NULL,
  observed    DECIMAL(14,2) NULL,
  expected    DECIMAL(14,2) NULL,
  evidence_ids JSON NULL,
  evidence_n  INT UNSIGNED NOT NULL DEFAULT 0,
  fired_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  acked_at    DATETIME NULL,
  acked_by    BIGINT UNSIGNED NULL,
  INDEX (sbu_id, fired_at),
  INDEX (acked_at, severity),
  CONSTRAINT fk_alert_rule  FOREIGN KEY (rule_id)  REFERENCES sl_alert_rule(id) ON DELETE SET NULL,
  CONSTRAINT fk_alert_brand FOREIGN KEY (brand_id) REFERENCES sl_brand(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Default rules, one set per unit via sbu_id = NULL. Thresholds are
-- starting points a manager is expected to tune once they have seen a
-- fortnight of real traffic -- which is why they live in a table.
INSERT INTO sl_alert_rule (sbu_id, name, kind, threshold, window_hours, severity, cooldown_hours) VALUES
 (NULL, 'Negative mentions spiking',        'NEGATIVE_SPIKE',   2.50, 24, 'CRITICAL', 12),
 (NULL, 'Complaints above normal',          'COMPLAINT_VOLUME', 5.00, 24, 'WARNING',  12),
 (NULL, 'Buyers waiting for an answer',     'UNANSWERED_LEAD',  3.00, 48, 'WARNING',  24),
 (NULL, 'A competitor is surging',          'COMPETITOR_SURGE', 8.00, 168,'WARNING',  48),
 (NULL, 'Our share of voice is falling',    'SHARE_DROP',       5.00, 168,'WARNING',  48),
 (NULL, 'A tracked channel went quiet',     'SILENCE',         72.00, 72, 'INFO',     48);


-- ------------------------------------------------------------
--  Views
-- ------------------------------------------------------------

-- Only what can be proved. Every screen that claims to be evidence
-- reads this, not sl_mention.
CREATE OR REPLACE VIEW sl_v_evidence AS
SELECT m.*, b.name AS brand_name, b.kind AS brand_kind, b.slug AS brand_slug
FROM sl_mention m
JOIN sl_brand b ON b.id = m.brand_id
WHERE m.evidence = 'VERIFIED' AND m.url <> '';


-- Which unit each brand belongs to for reporting, competitors
-- included. A competitor can appear under more than one unit -- Akij
-- sells pipe, cement and steel -- and that is correct, not a bug.
CREATE OR REPLACE VIEW sl_v_brand_unit AS
SELECT DISTINCT
       b.id   AS brand_id,
       b.name AS brand_name,
       b.kind,
       COALESCE(b.sbu_id, mk.sbu_id) AS sbu_id
FROM sl_brand b
LEFT JOIN sl_brand_market bm ON bm.brand_id = b.id
LEFT JOIN sl_market mk       ON mk.id = bm.market_id
WHERE b.status = 'ACTIVE'
  AND COALESCE(b.sbu_id, mk.sbu_id) IS NOT NULL;
