-- ============================================================
--  021 · The thread under a comment, kept fresh
--
--  A Facebook comment is not a message, it is a conversation: our
--  reply lands under it, the commenter may answer back, a colleague
--  may have replied by hand. Showing only the parent made a replied
--  comment look unanswered (Facebook folds reply threads away), and
--  made a customer's follow-up invisible to the queue.
--
--  So the agent now keeps the thread itself: thread_json holds what
--  Graph last returned for /{comment}/comments -- who said what,
--  when, whether it was the Page, whether Facebook hides it -- and
--  thread_at says how fresh that is. Refreshed by the hourly run for
--  every comment the agent has a task for.
--
--  Run after 003_listening.sql.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_mention
  ADD COLUMN thread_json MEDIUMTEXT NULL
      COMMENT 'replies under this comment, as last fetched from Graph',
  ADD COLUMN thread_at   DATETIME NULL
      COMMENT 'when the thread was last fetched';
