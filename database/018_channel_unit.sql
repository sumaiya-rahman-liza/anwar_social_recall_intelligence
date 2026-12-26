-- ============================================================
--  018 · A channel knows which unit it is the face of
--
--  The same correction sites got in 017, applied to accounts: a
--  conglomerate's cement channel's videos must not count into the
--  Ispat unit's competitor numbers just because the brand fights
--  there too. NULL keeps today's behaviour -- the channel speaks
--  for the brand wherever it competes -- which is right for every
--  single-business rival. Pin it on the Channels screen when a
--  conglomerate's per-division account gets linked.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_channel
  ADD COLUMN sbu_id TINYINT UNSIGNED NULL
      COMMENT 'NULL = counts wherever the brand competes; set = only this unit sees its content';
