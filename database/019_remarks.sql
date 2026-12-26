-- ============================================================
--  019 · Remarks -- the reader talks back
--
--  A portal that demands clarity from its data should accept it
--  from its users: anything confusing, wrong-looking or wished-for
--  gets written here, with who said it and which screen they were
--  on, so the Digital Transformation Team reads complaints with
--  their context attached.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sl_remark (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  staff_id   VARCHAR(50)  NOT NULL DEFAULT '',
  author     VARCHAR(150) NOT NULL DEFAULT '',
  page       VARCHAR(120) NOT NULL DEFAULT '',   -- the screen they came from
  body       TEXT NOT NULL,
  status     ENUM('OPEN','SEEN','DONE') NOT NULL DEFAULT 'OPEN',
  INDEX (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
