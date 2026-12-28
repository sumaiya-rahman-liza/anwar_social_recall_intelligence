-- ============================================================
--  020 · The reply agent leaves a paper trail
--
--  sl_reply_task was built for a queue a person works through, so
--  it had nowhere to record that a machine acted: which engine
--  wrote the words, what was posted, when, and under what rule.
--
--  mode says who answered the commenter:
--    HUMAN    nothing was posted by the agent; a person owns it
--    AUTO     the agent judged it safe and posted the real reply
--    HOLDING  the agent posted only the holding line ("thank you,
--             our team will get back to you") and the task stays
--             open for a person to post the real answer
--
--  posted_reply_id is Facebook's id for OUR reply comment -- the
--  one guarantee against replying to the same comment twice, and
--  the pointer a dispute gets re-checked against.
--
--  Run after 003_listening.sql.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_reply_task
  ADD COLUMN mode ENUM('HUMAN','AUTO','HOLDING') NOT NULL DEFAULT 'HUMAN' AFTER status,
  ADD COLUMN engine_code     VARCHAR(30)  NOT NULL DEFAULT ''
      COMMENT 'which AI engine wrote the draft; empty = untouched by the agent'
      AFTER draft_lang,
  ADD COLUMN posted_reply_id VARCHAR(80)  NOT NULL DEFAULT ''
      COMMENT 'Facebook id of our posted reply; empty = nothing posted'
      AFTER engine_code,
  ADD COLUMN posted_at       DATETIME     NULL AFTER posted_reply_id,
  ADD COLUMN post_error      VARCHAR(500) NOT NULL DEFAULT '' AFTER posted_at;
