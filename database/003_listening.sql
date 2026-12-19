-- ============================================================
--  003 · Listening, intelligence and the action queues
--
--  001 answered "how do our channels and our rivals' channels
--  compare". This file answers the other half: what is being SAID,
--  by whom, where, about what -- and what somebody should do about
--  it.
--
--  The shape follows the DeepDive layout the business asked for:
--
--    Monitor       mentions · influencers · media
--    Intelligence  brand health · community · competitors · trends
--    Action        opportunities · reply agent · briefs
--
--  WHAT IS REAL AND WHAT IS SEEDED
--  -------------------------------
--  Most of this cannot be collected from Bangladesh today. Public
--  keyword search across Facebook died with CrowdTangle in 2024 and
--  its replacement is academics-only; TikTok has no commercial API.
--  So `is_seeded` is on sl_mention and every screen counts it: a
--  demo figure is never silently mixed with a measured one.
--
--  Real sources that DO fill these tables:
--    · comments on our own Pages (via aop_mkt.dm_comments, already
--      classified into QUESTION/LEAD/COMPLAINT/PRAISE in Bangla)
--    · YouTube comments on ours and any competitor's videos
--    · anything a licensed data vendor is later plugged into
--
--  Run after 001_schema.sql and 002_seed_brands.sql.
-- ============================================================

SET NAMES utf8mb4;


-- ------------------------------------------------------------
--  Dimensions the whole system slices by
--
--  Tables, not ENUMs -- the taxonomy will grow, and an ENUM needs
--  an ALTER on a live table to add "Monsoon leakage" as a topic.
-- ------------------------------------------------------------
CREATE TABLE sl_topic (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code       VARCHAR(40)  NOT NULL UNIQUE,
  name       VARCHAR(120) NOT NULL,
  kind       ENUM('TOPIC','INTENT') NOT NULL DEFAULT 'TOPIC',
  accent     VARCHAR(9)   NOT NULL DEFAULT '#64748b',
  sort_order INT NOT NULL DEFAULT 0,
  INDEX (kind, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Topics are what the construction market actually argues about.
-- Taken from the comment themes already in aop_mkt.dm_comments plus
-- the product categories in the brand register.
INSERT INTO sl_topic (code, name, kind, sort_order) VALUES
 ('PRICE',        'Price and rate',        'TOPIC', 10),
 ('QUALITY',      'Product quality',       'TOPIC', 20),
 ('AVAILABILITY', 'Availability and stock','TOPIC', 30),
 ('DEALER',       'Dealer and distribution','TOPIC',40),
 ('DELIVERY',     'Delivery and transport','TOPIC', 50),
 ('STRENGTH',     'Strength and grade',    'TOPIC', 60),
 ('CONSTRUCTION', 'Construction advice',   'TOPIC', 70),
 ('WARRANTY',     'Warranty and service',  'TOPIC', 80),
 ('BRAND',        'Brand and general',     'TOPIC', 90),
 ('OFFER',        'Offers and promotions', 'TOPIC',100),
 ('CSR',          'CSR and community',     'TOPIC',110),
 ('JOBS',         'Jobs and careers',      'TOPIC',120);

INSERT INTO sl_topic (code, name, kind, sort_order) VALUES
 ('PRAISE',    'Praise',            'INTENT', 10),
 ('INQUIRY',   'Inquiry',           'INTENT', 20),
 ('LEAD',      'Buying intent',     'INTENT', 30),
 ('COMPLAINT', 'Complaint',         'INTENT', 40),
 ('COMPARISON','Comparing brands',  'INTENT', 50),
 ('INFO',      'Information sharing','INTENT',60),
 ('PROMO',     'Official promo',    'INTENT', 70),
 ('SPAM',      'Spam',              'INTENT', 80);


-- ------------------------------------------------------------
--  Communities -- the groups and pages the conversation lives in
--
--  In Bangladesh most building-materials talk happens in Facebook
--  groups (contractors, engineers, homeowners), not on brand pages.
--  Knowing WHICH group a complaint came from is usually more
--  actionable than the complaint itself.
-- ------------------------------------------------------------
CREATE TABLE sl_community (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  platform    VARCHAR(20)  NOT NULL,
  name        VARCHAR(160) NOT NULL,
  handle      VARCHAR(160) NOT NULL DEFAULT '',
  url         VARCHAR(400) NOT NULL DEFAULT '',
  members     BIGINT UNSIGNED NULL,
  kind        ENUM('GROUP','PAGE','FORUM','CHANNEL') NOT NULL DEFAULT 'GROUP',
  is_seeded   TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_plat_name (platform, name),
  CONSTRAINT fk_comm_plat FOREIGN KEY (platform) REFERENCES sl_platform(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Influencers / top voices
--
--  Not celebrities -- the accounts that actually move this market:
--  rod-and-cement dealers, site engineers, home-build vloggers.
-- ------------------------------------------------------------
CREATE TABLE sl_influencer (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  platform     VARCHAR(20)  NOT NULL,
  handle       VARCHAR(160) NOT NULL,
  name         VARCHAR(160) NOT NULL DEFAULT '',
  url          VARCHAR(400) NOT NULL DEFAULT '',
  followers    BIGINT UNSIGNED NULL,
  tier         ENUM('NANO','MICRO','MID','MACRO') NOT NULL DEFAULT 'MICRO',
  -- Which way they lean about us. Derived from their mentions, but
  -- stored so the table can be sorted on it without a subquery.
  sentiment    ENUM('POS','NEU','NEG','UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
  is_seeded    TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_plat_handle (platform, handle),
  CONSTRAINT fk_infl_plat FOREIGN KEY (platform) REFERENCES sl_platform(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Press and online media
-- ------------------------------------------------------------
CREATE TABLE sl_media_outlet (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name      VARCHAR(160) NOT NULL UNIQUE,
  kind      ENUM('NEWSPAPER','ONLINE','TV','TRADE') NOT NULL DEFAULT 'ONLINE',
  url       VARCHAR(400) NOT NULL DEFAULT '',
  is_seeded TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sl_media_story (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  outlet_id  INT UNSIGNED NOT NULL,
  brand_id   INT UNSIGNED NULL,
  headline   VARCHAR(400) NOT NULL,
  url        VARCHAR(600) NOT NULL DEFAULT '',
  published_at DATETIME NOT NULL,
  sentiment  ENUM('POS','NEU','NEG','UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
  is_seeded  TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (published_at),
  INDEX (outlet_id, published_at),
  CONSTRAINT fk_story_outlet FOREIGN KEY (outlet_id) REFERENCES sl_media_outlet(id) ON DELETE CASCADE,
  CONSTRAINT fk_story_brand  FOREIGN KEY (brand_id)  REFERENCES sl_brand(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  sl_mention grows up
--
--  001 created it thin -- a pointer plus enough text to judge.
--  Every screen in Monitor and Intelligence slices mentions by a
--  dimension, so the dimensions go on the row rather than being
--  joined out of a dozen lookup tables on every page load.
--
--  Additive. Nothing already in the table changes meaning.
--  Running this twice answers #1060 Duplicate column; read that as
--  the all-clear.
-- ------------------------------------------------------------
ALTER TABLE sl_mention
  ADD COLUMN author_handle    VARCHAR(160) NOT NULL DEFAULT '',
  ADD COLUMN author_followers BIGINT UNSIGNED NULL,
  ADD COLUMN community_id     INT UNSIGNED NULL,
  ADD COLUMN influencer_id    INT UNSIGNED NULL,
  ADD COLUMN topic_code       VARCHAR(40)  NOT NULL DEFAULT '',
  ADD COLUMN intent_code      VARCHAR(40)  NOT NULL DEFAULT '',
  ADD COLUMN lang             VARCHAR(10)  NOT NULL DEFAULT '',
  ADD COLUMN hashtags         VARCHAR(400) NOT NULL DEFAULT '',
  ADD COLUMN likes            INT UNSIGNED NULL,
  ADD COLUMN comments_n       INT UNSIGNED NULL,
  ADD COLUMN shares_n         INT UNSIGNED NULL,
  ADD COLUMN engagement       INT UNSIGNED NULL,
  ADD COLUMN est_reach        BIGINT UNSIGNED NULL,
  -- Posted by the brand itself (or a paid seeder) rather than by a
  -- member of the public. Brand health is meaningless if your own
  -- marketing posts count as positive sentiment about you.
  ADD COLUMN is_seeded        TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN is_demo          TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN risk             ENUM('LOW','MEDIUM','HIGH') NOT NULL DEFAULT 'LOW';

ALTER TABLE sl_mention
  ADD INDEX ix_said (said_at),
  ADD INDEX ix_brand_said (brand_id, said_at),
  ADD INDEX ix_plat_said (platform, said_at),
  ADD INDEX ix_topic (topic_code),
  ADD INDEX ix_intent (intent_code),
  ADD INDEX ix_demo (is_demo);


-- ------------------------------------------------------------
--  ACTION · Opportunities
--
--  A kanban of things worth doing, found in the listening data.
--  Three columns, because that is how a marketing team actually
--  works a list: it needs doing, somebody is on it, it is done.
-- ------------------------------------------------------------
CREATE TABLE sl_opportunity (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id      TINYINT UNSIGNED NULL,
  brand_id    INT UNSIGNED NULL,
  platform    VARCHAR(20)  NOT NULL DEFAULT 'FACEBOOK',
  kind        VARCHAR(40)  NOT NULL DEFAULT 'ENGAGE',   -- TREND / ENGAGE / CONTENT / INFLUENCER / ADVOCACY / CRISIS
  title       VARCHAR(300) NOT NULL,
  body        TEXT NULL,
  status      ENUM('NEEDS_ACTION','ACTION_TAKEN','COMPLETED') NOT NULL DEFAULT 'NEEDS_ACTION',
  risk        ENUM('LOW','MEDIUM','HIGH') NOT NULL DEFAULT 'LOW',
  relevance   ENUM('WEAK','MEDIUM','STRONG') NOT NULL DEFAULT 'MEDIUM',
  assigned_to VARCHAR(120) NOT NULL DEFAULT '',
  comments_n  INT UNSIGNED NOT NULL DEFAULT 0,
  source_url  VARCHAR(600) NOT NULL DEFAULT '',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  acted_at    DATETIME NULL,
  completed_at DATETIME NULL,
  is_demo     TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (status, created_at),
  INDEX (sbu_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  ACTION · Reply agent
--
--  The queue of comments waiting on a human. `guardrails` is the
--  important column: a drafted reply about a building material can
--  create a warranty obligation, so what the drafter may and may
--  not say travels with the task rather than living in somebody's
--  head.
-- ------------------------------------------------------------
CREATE TABLE sl_reply_task (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  mention_id  BIGINT UNSIGNED NULL,
  sbu_id      TINYINT UNSIGNED NULL,
  brand_id    INT UNSIGNED NULL,
  status      ENUM('NEEDS_REPLY','NEEDS_APPROVAL','DONE') NOT NULL DEFAULT 'NEEDS_REPLY',
  risk        ENUM('LOW','MEDIUM','HIGH') NOT NULL DEFAULT 'LOW',
  category    VARCHAR(60)  NOT NULL DEFAULT '',
  draft       TEXT NULL,
  draft_lang  VARCHAR(20)  NOT NULL DEFAULT 'Bangla',
  assigned_to VARCHAR(120) NOT NULL DEFAULT '',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  done_at     DATETIME NULL,
  is_demo     TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (status, created_at),
  CONSTRAINT fk_rt_mention FOREIGN KEY (mention_id) REFERENCES sl_mention(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  ACTION · Briefs  ·  and custom reports
-- ------------------------------------------------------------
CREATE TABLE sl_brief (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id     TINYINT UNSIGNED NULL,
  name       VARCHAR(300) NOT NULL,
  topic      VARCHAR(200) NOT NULL DEFAULT '',
  type       ENUM('CRISIS','CAMPAIGN','ADVOCACY','INFLUENCER','CONTENT') NOT NULL DEFAULT 'CAMPAIGN',
  platforms  VARCHAR(200) NOT NULL DEFAULT '',   -- comma list of platform codes
  body       TEXT NULL,
  created_by VARCHAR(120) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_demo    TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sl_report (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id      TINYINT UNSIGNED NULL,
  name        VARCHAR(200) NOT NULL,
  created_by  VARCHAR(120) NOT NULL DEFAULT '',
  widgets     INT UNSIGNED NOT NULL DEFAULT 0,
  spec        JSON NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  is_demo     TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Quick search history
--
--  Kept because the same five searches get re-run every week, and
--  because a search that returned nothing is itself a finding about
--  what we cannot see.
-- ------------------------------------------------------------
CREATE TABLE sl_search_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id    BIGINT UNSIGNED NULL,
  platform   VARCHAR(20)  NOT NULL DEFAULT '',
  terms      VARCHAR(600) NOT NULL,
  date_from  DATE NULL,
  date_to    DATE NULL,
  max_results INT UNSIGNED NOT NULL DEFAULT 100,
  hits       INT NOT NULL DEFAULT 0,
  ran_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  note       VARCHAR(500) NOT NULL DEFAULT '',
  INDEX (ran_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Views
-- ------------------------------------------------------------

-- One row per day per brand: the spine of brand health, NPS and
-- every sentiment chart. Built as a view rather than a rollup table
-- because the volumes here are thousands of rows, not millions, and
-- a stale rollup is worse than a slightly slower query.
CREATE OR REPLACE VIEW sl_v_mention_daily AS
SELECT DATE(m.said_at)                                      AS d,
       m.brand_id,
       m.platform,
       COUNT(*)                                             AS mentions,
       SUM(m.sentiment = 'POS')                             AS pos,
       SUM(m.sentiment = 'NEU')                             AS neu,
       SUM(m.sentiment = 'NEG')                             AS neg,
       SUM(COALESCE(m.engagement, 0))                       AS engagement,
       SUM(COALESCE(m.est_reach, 0))                        AS reach,
       SUM(m.is_seeded = 1)                                 AS seeded,
       COUNT(DISTINCT m.author_handle)                      AS authors
FROM sl_mention m
GROUP BY DATE(m.said_at), m.brand_id, m.platform;
