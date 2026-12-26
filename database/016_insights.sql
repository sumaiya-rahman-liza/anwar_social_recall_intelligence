-- ============================================================
--  016 · The findings ledger -- nothing stays unclarified
--
--  Every exception, gap, anomaly and projection the system can
--  see is written here as a row a person can read: what it is,
--  how severe, and -- in `method` -- exactly how it was derived,
--  because a finding whose reasoning is hidden is a rumour with
--  a user interface.
--
--  Rows are produced by Advisor::sweep() rules over the data
--  already collected, re-derived on every sweep. `dedupe` keeps
--  a recurring finding as ONE row that refreshes, so dismissing
--  it stays dismissed and the ledger never silts up with copies.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sl_insight (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  found_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sbu_id    TINYINT UNSIGNED NULL,              -- NULL = the whole group
  severity  ENUM('ACT','WATCH','INFO') NOT NULL DEFAULT 'INFO',
  kind      VARCHAR(40)  NOT NULL,              -- website, ai, social, coverage, config, projection
  title     VARCHAR(200) NOT NULL,
  detail    TEXT         NOT NULL,
  -- The clarification the owner demanded: how this was computed,
  -- what it does and does not mean. Shown with the finding, always.
  method    VARCHAR(400) NOT NULL DEFAULT '',
  href      VARCHAR(300) NOT NULL DEFAULT '',   -- where to act on it
  dedupe    CHAR(40)     NOT NULL,
  status    ENUM('OPEN','DONE','DISMISSED') NOT NULL DEFAULT 'OPEN',
  UNIQUE KEY uq_dedupe (dedupe),
  INDEX (sbu_id, status, severity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
