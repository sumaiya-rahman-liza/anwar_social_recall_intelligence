-- ============================================================
--  022 · The Facebook watchlist: Pages and Groups by URL
--
--  The owner pastes any facebook.com URL -- a rival's Page, a
--  trade Group -- and the system keeps an eye on it from then on.
--
--  What "an eye" can mean is bounded by Facebook, and the bound is
--  recorded here so nobody rediscovers it the hard way:
--
--    - Group POSTS are unreadable by any app: Meta retired the
--      Groups API in April 2024. What remains public is the
--      group's face -- name, description, member size -- and that
--      is what gets watched, with history.
--    - Other Pages' POSTS need Page Public Content Access, the
--      same Meta approval FB_PPCA_APPROVED already waits for.
--      Until it is granted, Pages get the same face-watching;
--      the day it is granted they can be promoted to channels.
--
--  sl_watch is the list; sl_watch_snapshot is one row per target
--  per day, so "this group grew 2k members since November" is a
--  query, not a memory.
--
--  Run after 003_listening.sql.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE sl_watch (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('PAGE','GROUP') NOT NULL,
  url         VARCHAR(600) NOT NULL,
  slug        VARCHAR(190) NOT NULL DEFAULT ''
      COMMENT 'username or group id taken from the URL',
  external_id VARCHAR(60)  NOT NULL DEFAULT ''
      COMMENT 'numeric id when Graph could supply it',
  name        VARCHAR(300) NOT NULL DEFAULT '',
  about       TEXT NULL,
  pic_url     VARCHAR(600) NOT NULL DEFAULT '',
  size_label  VARCHAR(80)  NOT NULL DEFAULT ''
      COMMENT 'what the public face says: "1.2M followers", "45K members"',
  sbu_id      TINYINT UNSIGNED NULL,
  status      ENUM('ACTIVE','PAUSED') NOT NULL DEFAULT 'ACTIVE',
  added_by    VARCHAR(120) NOT NULL DEFAULT '',
  added_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_checked_at DATETIME NULL,
  last_change VARCHAR(500) NOT NULL DEFAULT ''
      COMMENT 'the most recent difference the sweep noticed, in words',
  last_error  VARCHAR(300) NOT NULL DEFAULT '',
  UNIQUE KEY uq_watch (kind, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sl_watch_snapshot (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  watch_id   INT UNSIGNED NOT NULL,
  snap_date  DATE NOT NULL,
  name       VARCHAR(300) NOT NULL DEFAULT '',
  size_label VARCHAR(80)  NOT NULL DEFAULT '',
  about_hash CHAR(32) NOT NULL DEFAULT ''
      COMMENT 'md5 of the description, so a reworded pitch is noticed',
  UNIQUE KEY uq_ws (watch_id, snap_date),
  CONSTRAINT fk_ws_watch FOREIGN KEY (watch_id) REFERENCES sl_watch(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
