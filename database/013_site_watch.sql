-- ============================================================
--  013 · Website watch -- what every brand's site says, weekly
--
--  The December audit's sharpest finding was about websites, not
--  posts: AI named Anwar Group in 98% of answers when it could
--  read one of our sites and 12% when it could not -- and
--  anwarispat.com showed a machine 30 characters while
--  anwarcementsheet.com showed 12,182 and won its category.
--
--  So the portal now reads every brand's public site once a week,
--  the way an AI crawler does, and keeps the history: how much a
--  machine can read, whether structured data exists, what the
--  headings say -- and what CHANGED since last week, because a
--  rival's new product line lands on their website before it
--  lands anywhere else.
--
--  One request per site per week. That is politer than any search
--  engine that already crawls them daily.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sl_site (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id   INT UNSIGNED NOT NULL,
  url        VARCHAR(300) NOT NULL,
  status     ENUM('ACTIVE','PAUSED') NOT NULL DEFAULT 'ACTIVE',
  note       VARCHAR(300) NOT NULL DEFAULT '',
  UNIQUE KEY uq_site (brand_id, url),
  CONSTRAINT fk_site_brand FOREIGN KEY (brand_id) REFERENCES sl_brand(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sl_site_snapshot (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id      INT UNSIGNED NOT NULL,
  fetched_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ok           TINYINT(1) NOT NULL DEFAULT 0,
  http_status  INT NOT NULL DEFAULT 0,
  title        VARCHAR(400) NOT NULL DEFAULT '',
  description  VARCHAR(400) NOT NULL DEFAULT '',
  -- Characters of text a machine can read without running
  -- JavaScript: the number the whole AI-visibility story turns on.
  text_chars   INT UNSIGNED NOT NULL DEFAULT 0,
  has_jsonld   TINYINT(1) NOT NULL DEFAULT 0,
  -- The page's own outline (h1/h2), one per line: what the brand
  -- says it sells, in its own order.
  headings     TEXT NULL,
  content_hash CHAR(40) NOT NULL DEFAULT '',
  -- Human-readable diff against the previous snapshot; '' when
  -- nothing moved, NULL on the first look.
  changes      TEXT NULL,
  source       ENUM('DIRECT','FIRECRAWL') NOT NULL DEFAULT 'DIRECT',
  error        VARCHAR(500) NOT NULL DEFAULT '',
  INDEX (site_id, fetched_at),
  CONSTRAINT fk_snap_site FOREIGN KEY (site_id) REFERENCES sl_site(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seeds: the sites named in the December audit plus the rivals'
-- obvious homes. INSERT...SELECT so a brand that does not exist in
-- this install is skipped rather than breaking the migration; a
-- wrong or missing URL is fixed on the Website watch screen.
INSERT IGNORE INTO sl_site (brand_id, url, note)
SELECT b.id, s.url, s.note FROM (
  SELECT 'Anwar Cement Sheet' nm, 'https://anwarcementsheet.com' url, 'the readable one: 12,182 chars in the audit' note
  UNION ALL SELECT 'Anwar Ispat',          'https://anwarispat.com',        'audit read 30 chars: the title only'
  UNION ALL SELECT 'A1 Polymer',           'https://a1polymer.com',         'audit read 45 chars: the title only'
  UNION ALL SELECT 'Anwar Cement',         'https://anwargroup.com',        'anwarcement.com is a parked GoDaddy page'
  UNION ALL SELECT 'Anwar Galvanizing (AGL)', 'https://anwargalvanizing.com', '1,044 chars in the audit'
  UNION ALL SELECT 'RFL',                  'https://rflbd.com',             ''
  UNION ALL SELECT 'BSRM',                 'https://bsrm.com',              'quoted in 15 AI answers in the audit'
  UNION ALL SELECT 'Crown Cement',         'https://crowncement.com',       'quoted in 15 AI answers in the audit'
  UNION ALL SELECT 'Shah Cement',          'https://shahcement.com',        ''
  UNION ALL SELECT 'Akij',                 'https://akijcement.com',        'quoted by Google AI Overviews in the audit'
  UNION ALL SELECT 'GPH Ispat',            'https://gphispat.com.bd',       ''
  UNION ALL SELECT 'KSRM',                 'https://ksrm.com.bd',           ''
  UNION ALL SELECT 'Premier Cement',       'https://premiercement.com',     ''
  UNION ALL SELECT 'National Polymer (NPOLY)', 'https://npoly.com',         ''
) s JOIN sl_brand b ON b.name = s.nm;
