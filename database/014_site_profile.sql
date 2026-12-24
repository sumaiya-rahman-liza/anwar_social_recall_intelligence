-- ============================================================
--  014 · Site profiles -- the A-to-Z of every tracked website
--
--  The snapshot table says how much a machine can read and what
--  changed. The profile says what the site actually IS: what it
--  is built with, how organised and resourceful it is, and what
--  the company says about itself -- products, customers,
--  strengths, strategy, certifications, projects.
--
--  Two kinds of fact, kept honest in two ways. Stack, scores,
--  logo, links and contacts are DETECTED deterministically from
--  the page's own code. The narrative fields are EXTRACTED by an
--  answer engine from the site's own text, under instruction to
--  invent nothing -- and the row carries which engine read it,
--  because an extraction without a reader named is a rumour.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sl_site_profile (
  site_id         INT UNSIGNED NOT NULL PRIMARY KEY,
  analyzed_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  engine          VARCHAR(30)  NOT NULL DEFAULT '',   -- who extracted the narrative
  stack           VARCHAR(400) NOT NULL DEFAULT '',   -- detected tech, comma-joined
  score_structure TINYINT UNSIGNED NOT NULL DEFAULT 0, -- 0-100: organised?
  score_resource  TINYINT UNSIGNED NOT NULL DEFAULT 0, -- 0-100: resourceful?
  score_coverage  TINYINT UNSIGNED NOT NULL DEFAULT 0, -- 0-100: information covered?
  sitemap_urls    INT UNSIGNED NULL,                   -- pages the site itself declares
  logo_url        VARCHAR(600) NOT NULL DEFAULT '',
  socials         TEXT NULL,                           -- related FB/YT/LinkedIn..., one per line
  contacts        TEXT NULL,                           -- phones and emails found on the page
  profile         JSON NULL,                           -- products/customers/strengths/strategy/certifications/projects
  note            VARCHAR(500) NOT NULL DEFAULT '',
  CONSTRAINT fk_profile_site FOREIGN KEY (site_id) REFERENCES sl_site(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
