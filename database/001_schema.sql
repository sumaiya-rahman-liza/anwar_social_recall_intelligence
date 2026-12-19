-- ============================================================
--  001 · Anwar Social Listening -- the whole schema
--
--  A separate database from aop_mkt. The marketing app owns the
--  five Anwar Facebook Pages and everything we PUBLISH; this one
--  owns what we and our competitors LOOK LIKE in public, across
--  every platform. The two meet in exactly one place: app/Listen/
--  Collectors/FacebookOwnCollector.php reads aop_mkt.dm_page_stats
--  rather than asking Facebook a second time for numbers the
--  marketing app already has.
--
--  Prefix sl_ so that if this is ever folded into aop_mkt no table
--  name collides with dm_, mi_ or the core tables.
--
--  The one idea the schema is built around
--  ---------------------------------------
--  REACH IS NOT PUBLIC. No platform -- and no paid tool either --
--  will tell you how many people saw a competitor's post. Reach and
--  impressions exist only for accounts you hold a token for.
--  Everything public is ENGAGEMENT: followers, reactions, comments,
--  shares, views.
--
--  So every metric column in here carries a `source` saying how the
--  number was come by, and reach is split in two:
--
--      reach           measured. Only ever set for our own
--                      channels, from the platform's own insights.
--      est_reach       modelled, from engagement, using a multiplier
--                      calibrated on our own channels where we can
--                      see both numbers (sl_reach_model).
--
--  A screen that mixes the two without saying which is which is
--  lying, so the UI always labels est_reach as an estimate and
--  sl_reach_model keeps the sample size behind it.
--
--  Run order: 001_schema.sql then 002_seed_brands.sql.
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+06:00';


-- ------------------------------------------------------------
--  Reference: platforms
--
--  A table, not an ENUM, for the reason the stock system learned
--  the hard way -- an ENUM needs an ALTER to grow, and this list
--  will grow (Threads, WhatsApp Channels). `access_note` is shown
--  in the UI next to any zero so nobody reads "no data" as "no
--  presence" when the real answer is "this platform does not
--  publish that".
-- ------------------------------------------------------------
CREATE TABLE sl_platform (
  code         VARCHAR(20)  NOT NULL PRIMARY KEY,
  name         VARCHAR(40)  NOT NULL,
  -- can we get competitor data at all, and how good is it
  rival_grade  ENUM('FULL','PARTIAL','NONE') NOT NULL DEFAULT 'NONE',
  -- can we get OUR OWN true reach
  own_reach    TINYINT(1)   NOT NULL DEFAULT 0,
  accent       VARCHAR(9)   NOT NULL DEFAULT '#64748b',
  sort_order   INT          NOT NULL DEFAULT 0,
  access_note  VARCHAR(400) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO sl_platform (code, name, rival_grade, own_reach, accent, sort_order, access_note) VALUES
 ('YOUTUBE',  'YouTube',   'FULL',    1, '#ff0033', 1,
  'Data API v3 returns subscribers, total views, and per-video views/likes/comments for ANY public channel. The one platform where competitor numbers are complete, official and free.'),
 ('FACEBOOK', 'Facebook',  'PARTIAL', 1, '#1877f2', 2,
  'Our own Pages: full insights incl. true reach, via the Page tokens already in aop_mkt. Competitor Pages: followers plus per-post reactions/comments/shares, but only once Page Public Content Access is approved. Never reach.'),
 ('INSTAGRAM','Instagram', 'PARTIAL', 1, '#e1306c', 3,
  'Our own: full insights. Competitors: business_discovery gives followers, post count and per-post likes/comments for an exact username on a Business/Creator account. No reach, no demographics, ~200 calls/hour.'),
 ('TIKTOK',   'TikTok',    'NONE',    0, '#010101', 4,
  'No commercial route exists. The Research API is academic/non-profit only and the ad library covers EU ads. Competitor TikTok is entered by hand or imported from a CSV.'),
 ('LINKEDIN', 'LinkedIn',  'NONE',    1, '#0a66c2', 5,
  'Own Page analytics via the Marketing API. Nothing for other companies'' pages.'),
 ('X',        'X / Twitter','NONE',   0, '#111827', 6,
  'Public read access is now paid and metered. Off by default.'),
 ('WEB',      'Web / News','PARTIAL', 0, '#0f766e', 7,
  'Brand mentions found by search, not a social account. Feeds sl_mention only.');


-- ------------------------------------------------------------
--  Markets -- the segment a brand is fought in
--
--  Straight out of the Products Category column of
--  Anwar_Group_Brand_Profile_and_Competitor final.xlsx. Share of
--  voice is only meaningful inside one of these: Anwar Ispat's
--  share against BSRM means something, its share against Morium
--  does not.
-- ------------------------------------------------------------
CREATE TABLE sl_market (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sbu_id      TINYINT UNSIGNED NULL,          -- aop_mkt.sbu.id; the unit that owns this fight
  code        VARCHAR(40)  NOT NULL UNIQUE,
  name        VARCHAR(120) NOT NULL,
  category    VARCHAR(80)  NOT NULL DEFAULT '',
  sort_order  INT NOT NULL DEFAULT 0,
  status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  INDEX (sbu_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Brands -- ours and theirs in one table
--
--  One table rather than brands + competitors, because a share-of-
--  voice query has to rank them against each other and a UNION of
--  two tables to do it is how that kind of report goes wrong. `kind`
--  tells them apart; `sbu_id` is set only on ours.
--
--  `company` is the legal entity (RFL Group) and `name` the brand
--  as the market says it (RFL). The Excel mixes the two in one
--  column; the Data Dictionary sheet asks for them split, so they
--  are split here.
-- ------------------------------------------------------------
CREATE TABLE sl_brand (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('OWN','COMPETITOR') NOT NULL,
  sbu_id      TINYINT UNSIGNED NULL,          -- ours only; NULL for every competitor
  slug        VARCHAR(60)  NOT NULL UNIQUE,
  name        VARCHAR(120) NOT NULL,
  company     VARCHAR(160) NOT NULL DEFAULT '',
  country     CHAR(2)      NOT NULL DEFAULT 'BD',
  tier        ENUM('KEY','OTHER','UNCLASSIFIED') NOT NULL DEFAULT 'UNCLASSIFIED',
  -- The workbook's Data Dictionary is explicit: "Do not classify
  -- until market/management confirms." So the default is honest.
  notes       VARCHAR(600) NOT NULL DEFAULT '',
  status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (kind, status),
  INDEX (sbu_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- A brand fights in several markets; a market holds many brands.
CREATE TABLE sl_brand_market (
  brand_id    INT UNSIGNED NOT NULL,
  market_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (brand_id, market_id),
  INDEX (market_id),
  CONSTRAINT fk_sbm_brand  FOREIGN KEY (brand_id)  REFERENCES sl_brand(id)  ON DELETE CASCADE,
  CONSTRAINT fk_sbm_market FOREIGN KEY (market_id) REFERENCES sl_market(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Channels -- one account, on one platform, for one brand
--
--  `access` is the load-bearing column. It says how this channel's
--  numbers are come by, and the collectors dispatch on it:
--
--    OWNED       we hold a token. Full insights, true reach.
--                Facebook/Instagram read through aop_mkt.
--    PUBLIC_API  an official API answers about it without a token
--                of its own -- YouTube for anyone, Instagram
--                business_discovery, Facebook once PPCA is live.
--    MANUAL      no API will answer. Somebody types the numbers in
--                or uploads a CSV. TikTok, mostly.
--    UNRESOLVED  we know the brand has a presence but do not yet
--                know the handle. Seeded this way on purpose -- see
--                bin/resolve-channels.php. Collectors skip these,
--                and the UI counts them so "0 followers" is never
--                confused with "we never looked".
--
--  external_id is the platform's own id (UCxxxx for YouTube, the
--  numeric Page id for Facebook). handle is the human one. We key
--  on external_id when we have it because handles get renamed.
-- ------------------------------------------------------------
CREATE TABLE sl_channel (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id     INT UNSIGNED NOT NULL,
  platform     VARCHAR(20)  NOT NULL,
  access       ENUM('OWNED','PUBLIC_API','MANUAL','UNRESOLVED') NOT NULL DEFAULT 'UNRESOLVED',
  handle       VARCHAR(160) NOT NULL DEFAULT '',
  external_id  VARCHAR(120) NOT NULL DEFAULT '',
  url          VARCHAR(400) NOT NULL DEFAULT '',
  -- Where OWNED channels get their numbers: the dm_pages row in
  -- aop_mkt that already holds the token. NULL for everything else.
  dm_page_ref  BIGINT UNSIGNED NULL,
  verified     TINYINT(1)   NOT NULL DEFAULT 0,
  -- Set when a human has confirmed this handle really is this
  -- brand. A resolver guess stays 0, and the UI marks it.
  status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  last_sync_at DATETIME     NULL,
  last_ok_at   DATETIME     NULL,
  last_error   VARCHAR(500) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_brand_platform (brand_id, platform),
  INDEX (platform, access, status),
  INDEX (external_id),
  CONSTRAINT fk_ch_brand    FOREIGN KEY (brand_id) REFERENCES sl_brand(id) ON DELETE CASCADE,
  CONSTRAINT fk_ch_platform FOREIGN KEY (platform) REFERENCES sl_platform(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- One channel per brand per platform. A brand with two Pages for
-- one platform is a data problem to fix at the source, not
-- something to average over silently.


-- ------------------------------------------------------------
--  Channel snapshots -- the account's own numbers, once a day
--
--  Followers is a running total, so a snapshot per day gives growth
--  by subtraction and nothing is lost if a day is missed.
--
--  reach/impressions/engagements are the DAY's figures and only
--  ever arrive for OWNED channels. For everyone else they stay
--  NULL -- not 0. A zero would average into a share-of-voice
--  denominator and quietly halve somebody's share.
-- ------------------------------------------------------------
CREATE TABLE sl_channel_snapshot (
  channel_id   INT UNSIGNED NOT NULL,
  snap_date    DATE         NOT NULL,
  followers    BIGINT UNSIGNED NULL,
  following    BIGINT UNSIGNED NULL,
  content_count BIGINT UNSIGNED NULL,         -- videos / posts the account has published, lifetime
  lifetime_views BIGINT UNSIGNED NULL,        -- YouTube gives this; nobody else does
  reach        BIGINT UNSIGNED NULL,          -- MEASURED. owned channels only
  impressions  BIGINT UNSIGNED NULL,          -- MEASURED. owned channels only
  engagements  BIGINT UNSIGNED NULL,
  follows      BIGINT UNSIGNED NULL,
  unfollows    BIGINT UNSIGNED NULL,
  source       ENUM('API','OWN_INSIGHTS','MANUAL','IMPORT','MODELLED') NOT NULL DEFAULT 'API',
  raw          JSON NULL,
  fetched_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (channel_id, snap_date),
  CONSTRAINT fk_cs_channel FOREIGN KEY (channel_id) REFERENCES sl_channel(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Content -- one post / video / reel
--
--  Kept for competitors as well as for us: counting how often a
--  rival posts is half of share of voice, and it is the half that
--  needs no API privileges beyond reading their feed.
-- ------------------------------------------------------------
CREATE TABLE sl_content (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  channel_id    INT UNSIGNED NOT NULL,
  platform      VARCHAR(20)  NOT NULL,
  ext_id        VARCHAR(160) NOT NULL,        -- the platform's post/video id
  published_at  DATETIME     NOT NULL,
  kind          VARCHAR(30)  NOT NULL DEFAULT '',   -- video, reel, photo, link, short...
  title         VARCHAR(400) NOT NULL DEFAULT '',
  body          TEXT         NULL,
  permalink     VARCHAR(600) NOT NULL DEFAULT '',
  thumb_url     VARCHAR(600) NOT NULL DEFAULT '',
  duration_s    INT UNSIGNED NULL,
  lang          VARCHAR(10)  NOT NULL DEFAULT '',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_platform_ext (platform, ext_id),
  INDEX (channel_id, published_at),
  CONSTRAINT fk_ct_channel FOREIGN KEY (channel_id) REFERENCES sl_channel(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Content metrics -- what one post had done by one date
--
--  Same shape as aop_mkt.dm_post_stats on purpose, so the Facebook
--  figures the marketing app already collects can be copied across
--  column for column with no mapping layer to get wrong.
--
--  engagement is stored, not computed in the view, because what
--  counts as engagement differs per platform (YouTube has no
--  shares figure in the API) and the definition has to travel with
--  the row.
-- ------------------------------------------------------------
CREATE TABLE sl_content_metric (
  content_id   BIGINT UNSIGNED NOT NULL,
  snap_date    DATE         NOT NULL,
  views        BIGINT UNSIGNED NULL,
  reach        BIGINT UNSIGNED NULL,          -- MEASURED, owned only
  likes        BIGINT UNSIGNED NULL,
  comments     BIGINT UNSIGNED NULL,
  shares       BIGINT UNSIGNED NULL,
  saves        BIGINT UNSIGNED NULL,
  clicks       BIGINT UNSIGNED NULL,
  video_views  BIGINT UNSIGNED NULL,
  engagement   BIGINT UNSIGNED NULL,          -- the sum we actually compare on
  est_reach    BIGINT UNSIGNED NULL,          -- MODELLED by ReachModel; never measured
  source       ENUM('API','OWN_INSIGHTS','MANUAL','IMPORT') NOT NULL DEFAULT 'API',
  raw          JSON NULL,
  fetched_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (content_id, snap_date),
  CONSTRAINT fk_cm_content FOREIGN KEY (content_id) REFERENCES sl_content(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  The reach model
--
--  How est_reach is allowed to exist at all.
--
--  On our own channels we can see both engagement and true reach.
--  Their ratio, per platform, is the multiplier we then apply to a
--  competitor's public engagement. It is an estimate and the table
--  is built to admit it: sample_n and r2 travel with the number, so
--  a screen can refuse to show an estimate built on four posts.
--
--  Recalibrated by bin/sync.php --calibrate. Rows are kept, never
--  updated in place, so a figure shown last month can be explained
--  by the model that was current then.
-- ------------------------------------------------------------
CREATE TABLE sl_reach_model (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  platform        VARCHAR(20) NOT NULL,
  -- reach ≈ engagement * k_engagement + followers * k_follower
  k_engagement    DECIMAL(10,4) NOT NULL DEFAULT 0,
  k_follower      DECIMAL(10,6) NOT NULL DEFAULT 0,
  sample_n        INT UNSIGNED  NOT NULL DEFAULT 0,
  r2              DECIMAL(6,4)  NULL,
  window_from     DATE NULL,
  window_to       DATE NULL,
  calibrated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_current      TINYINT(1) NOT NULL DEFAULT 1,
  note            VARCHAR(400) NOT NULL DEFAULT '',
  INDEX (platform, is_current, calibrated_at),
  CONSTRAINT fk_rm_platform FOREIGN KEY (platform) REFERENCES sl_platform(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Starting multipliers, so the portal says something before it has
-- ever calibrated. These are industry rules of thumb, NOT measured
-- on Anwar data -- sample_n = 0 is what makes the UI call them
-- provisional, and the first --calibrate run replaces them.
INSERT INTO sl_reach_model (platform, k_engagement, k_follower, sample_n, note) VALUES
 ('FACEBOOK',  18.0000, 0.050000, 0, 'Provisional. Organic Page posts commonly reach 15-25x their engagement. Replace by calibrating on our five Pages.'),
 ('INSTAGRAM', 14.0000, 0.080000, 0, 'Provisional. Replace by calibrating on our own IG accounts.'),
 ('YOUTUBE',    1.0000, 0.000000, 0, 'YouTube publishes real view counts, so reach needs no model -- views ARE the reach. k_engagement applies to views, not engagement.'),
 ('TIKTOK',     1.0000, 0.000000, 0, 'Play count is public on the page itself; treat it as reach when somebody enters it.'),
 ('LINKEDIN',  12.0000, 0.040000, 0, 'Provisional.');


-- ------------------------------------------------------------
--  Share of voice -- a cache, not a source
--
--  Everything here is derivable from the tables above. It is stored
--  because the dashboard asks for it on every page load and the
--  derivation is a four-way join over a month of posts.
--
--  Safe to TRUNCATE and rebuild; bin/sync.php does exactly that at
--  the end of a run.
-- ------------------------------------------------------------
CREATE TABLE sl_sov (
  period_kind  ENUM('DAY','WEEK','MONTH') NOT NULL,
  period_start DATE         NOT NULL,
  market_id    INT UNSIGNED NOT NULL,
  brand_id     INT UNSIGNED NOT NULL,
  platform     VARCHAR(20)  NOT NULL,        -- 'ALL' rows are written too
  posts        INT UNSIGNED NOT NULL DEFAULT 0,
  followers    BIGINT UNSIGNED NULL,
  engagement   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  views        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  reach_known  BIGINT UNSIGNED NULL,          -- measured, ours
  reach_est    BIGINT UNSIGNED NULL,          -- modelled, theirs
  sov_pct      DECIMAL(6,2) NULL,             -- share of the market's engagement
  reach_sov_pct DECIMAL(6,2) NULL,            -- share of the market's (est) reach
  -- How much of this market we could actually see when the number
  -- was computed. 60% coverage and a flattering share are the same
  -- sentence, so they are stored together.
  coverage_pct DECIMAL(6,2) NULL,
  computed_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (period_kind, period_start, market_id, brand_id, platform),
  INDEX (market_id, period_start),
  INDEX (brand_id, period_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Listening proper -- what people say, not what we published
--
--  sl_keyword holds the strings that mean a brand: "Anwar Ispat",
--  the Bangla spelling, and the misspellings people actually type.
--  Matching is done in PHP, so a keyword can be a plain string or
--  a /regex/.
-- ------------------------------------------------------------
CREATE TABLE sl_keyword (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id    INT UNSIGNED NULL,              -- NULL = a category term, not a brand
  term        VARCHAR(160) NOT NULL,
  is_regex    TINYINT(1) NOT NULL DEFAULT 0,
  lang        VARCHAR(10) NOT NULL DEFAULT '',
  status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  UNIQUE KEY uq_term (term, brand_id),
  CONSTRAINT fk_kw_brand FOREIGN KEY (brand_id) REFERENCES sl_brand(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- One thing somebody said somewhere. Deliberately thin: a mention
-- is a pointer plus enough text to judge it, never a copy of a
-- stranger's profile.
CREATE TABLE sl_mention (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id    INT UNSIGNED NULL,
  platform    VARCHAR(20)  NOT NULL,
  ext_id      VARCHAR(190) NOT NULL,
  found_at    DATETIME NOT NULL,
  said_at     DATETIME NULL,
  author      VARCHAR(190) NOT NULL DEFAULT '',
  body        TEXT NULL,
  url         VARCHAR(600) NOT NULL DEFAULT '',
  sentiment   ENUM('POS','NEU','NEG','UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
  tag         VARCHAR(30) NOT NULL DEFAULT '',   -- QUESTION / LEAD / COMPLAINT / PRAISE, as dm_comments uses
  on_content  BIGINT UNSIGNED NULL,              -- if it was a comment on a tracked post
  handled     TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_platform_ext (platform, ext_id),
  INDEX (brand_id, said_at),
  INDEX (sentiment, handled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Operations
-- ------------------------------------------------------------

-- One row per channel per sync attempt. The first thing to read
-- when a number looks wrong: it says whether we asked, what came
-- back, and how long it took.
CREATE TABLE sl_sync_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  run_id      CHAR(32)     NOT NULL,
  platform    VARCHAR(20)  NOT NULL,
  channel_id  INT UNSIGNED NULL,
  started_at  DATETIME     NOT NULL,
  finished_at DATETIME     NULL,
  ok          TINYINT(1)   NOT NULL DEFAULT 0,
  items       INT          NOT NULL DEFAULT 0,
  api_calls   INT          NOT NULL DEFAULT 0,
  quota_used  INT          NOT NULL DEFAULT 0,   -- YouTube bills in units, not calls
  error       VARCHAR(800) NOT NULL DEFAULT '',
  INDEX (run_id),
  INDEX (platform, started_at),
  INDEX (channel_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Hand-entered and CSV-imported numbers, kept apart from API ones
-- so a disputed figure can be traced to the person who typed it.
CREATE TABLE sl_manual_entry (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  channel_id  INT UNSIGNED NOT NULL,
  snap_date   DATE NOT NULL,
  followers   BIGINT UNSIGNED NULL,
  posts_30d   INT UNSIGNED NULL,
  engagement_30d BIGINT UNSIGNED NULL,
  views_30d   BIGINT UNSIGNED NULL,
  note        VARCHAR(400) NOT NULL DEFAULT '',
  entered_by  BIGINT UNSIGNED NULL,            -- aop_mkt.users.id
  entered_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_channel_date (channel_id, snap_date),
  CONSTRAINT fk_me_channel FOREIGN KEY (channel_id) REFERENCES sl_channel(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Sign-in attempts, for throttling only.
--
-- Logins themselves live in aop_mkt.users and this portal only reads
-- them, so the counter that decides "too many tries" has to be kept
-- here -- writing to that app's auth_attempts would put rows in its
-- records for sessions it never had.
CREATE TABLE sl_auth_attempt (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  staff_id   VARCHAR(50) NOT NULL,
  ip         VARCHAR(45) NOT NULL DEFAULT '',
  ok         TINYINT(1)  NOT NULL DEFAULT 0,
  tried_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (staff_id, ok, tried_at),
  INDEX (tried_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- API keys/tokens for this portal. Facebook and Instagram tokens
-- are NOT duplicated here -- those stay in aop_mkt.dm_pages where
-- they already are, encrypted, and this portal reads through that
-- app rather than holding a second copy of a credential.
CREATE TABLE sl_credential (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  platform    VARCHAR(20)  NOT NULL,
  label       VARCHAR(80)  NOT NULL,
  secret_enc  TEXT         NULL,               -- 'v1:' + base64(iv.tag.cipher), as FacebookGraph writes
  quota_daily INT          NOT NULL DEFAULT 0,
  quota_used  INT          NOT NULL DEFAULT 0,
  quota_date  DATE         NULL,
  status      ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  last_error  VARCHAR(500) NOT NULL DEFAULT '',
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (platform, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ------------------------------------------------------------
--  Views the UI reads
-- ------------------------------------------------------------

-- Latest snapshot per channel, which is what every "where do we
-- stand" screen wants and what a GROUP BY gets wrong often enough
-- to be worth naming once.
CREATE OR REPLACE VIEW sl_v_channel_now AS
SELECT c.id              AS channel_id,
       c.brand_id,
       c.platform,
       c.access,
       c.handle,
       c.url,
       c.verified,
       b.name            AS brand_name,
       b.kind            AS brand_kind,
       b.sbu_id,
       s.snap_date,
       s.followers,
       s.content_count,
       s.lifetime_views,
       s.reach,
       s.engagements,
       c.last_sync_at,
       c.last_error
FROM sl_channel c
JOIN sl_brand b ON b.id = c.brand_id
LEFT JOIN sl_channel_snapshot s
       ON s.channel_id = c.id
      AND s.snap_date = (SELECT MAX(snap_date) FROM sl_channel_snapshot WHERE channel_id = c.id)
WHERE c.status = 'ACTIVE' AND b.status = 'ACTIVE';


-- Latest metric per post. Content metrics are snapshotted
-- repeatedly as a post ages, and "the post's numbers" always means
-- the most recent read.
CREATE OR REPLACE VIEW sl_v_content_now AS
SELECT ct.id            AS content_id,
       ct.channel_id,
       ct.platform,
       ct.published_at,
       ct.kind,
       ct.title,
       ct.permalink,
       ct.thumb_url,
       m.snap_date,
       m.views, m.reach, m.est_reach,
       m.likes, m.comments, m.shares, m.engagement,
       m.source
FROM sl_content ct
LEFT JOIN sl_content_metric m
       ON m.content_id = ct.id
      AND m.snap_date = (SELECT MAX(snap_date) FROM sl_content_metric WHERE content_id = ct.id);


-- How much of each market we can actually see. Read this before
-- believing any share-of-voice number: a market where half the
-- brands are UNRESOLVED cannot produce an honest share.
CREATE OR REPLACE VIEW sl_v_coverage AS
-- A brand counts as tracked when it has AT LEAST ONE resolved channel
-- on any platform, and blind only when it has NONE. So brands_blind is
-- the difference, not its own count: nearly every brand has some
-- resolved and some unresolved channels (A1 Polymer has a Facebook Page
-- and no YouTube), and counting those conditions separately put such a
-- brand in both columns -- making brands_tracked + brands_blind come to
-- more than brands, which is visibly wrong on screen.
SELECT m.id                        AS market_id,
       m.name                      AS market_name,
       m.sbu_id,
       COUNT(DISTINCT bm.brand_id) AS brands,
       COUNT(DISTINCT CASE WHEN ch.access IN ('OWNED','PUBLIC_API','MANUAL') THEN bm.brand_id END) AS brands_tracked,
       COUNT(DISTINCT bm.brand_id)
         - COUNT(DISTINCT CASE WHEN ch.access IN ('OWNED','PUBLIC_API','MANUAL') THEN bm.brand_id END) AS brands_blind,
       ROUND(100 * COUNT(DISTINCT CASE WHEN ch.access IN ('OWNED','PUBLIC_API','MANUAL') THEN bm.brand_id END)
                 / NULLIF(COUNT(DISTINCT bm.brand_id), 0), 1) AS coverage_pct
FROM sl_market m
LEFT JOIN sl_brand_market bm ON bm.market_id = m.id
LEFT JOIN sl_brand       b  ON b.id = bm.brand_id AND b.status = 'ACTIVE'
LEFT JOIN sl_channel     ch ON ch.brand_id = b.id AND ch.status = 'ACTIVE'
WHERE m.status = 'ACTIVE'
GROUP BY m.id, m.name, m.sbu_id;
