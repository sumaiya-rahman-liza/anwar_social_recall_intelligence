-- ============================================================
--  011 · Google AI Overviews as an answer engine
--
--  The one AI surface a buyer hits WITHOUT choosing to: the answer
--  Google puts above the search results. Every chat engine here is
--  opt-in -- somebody opens an app -- but "cement price in
--  bangladesh" typed into Google is met by an AI Overview whether
--  the buyer wanted AI or not, which makes it the single most
--  important source this portal can measure.
--
--  There is no official API. The row points at SerpApi, which
--  fetches the live Google result from Bangladesh and hands over
--  the ai_overview block. Key: paste on Setup, or SERPAPI_KEY /
--  AI_KEY_GOOGLE_AIO in the environment. INACTIVE until a key
--  exists, like every engine.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE sl_ai_engine
  MODIFY kind ENUM('OPENAI','GEMINI','ANTHROPIC','PERPLEXITY','CLOUDFLARE','SERPAPI','CUSTOM')
         NOT NULL DEFAULT 'OPENAI';

-- sort_order 0: above every chat engine, because it is the surface
-- with the most buyers behind it.
INSERT IGNORE INTO sl_ai_engine (code, name, kind, endpoint, model, browses, accent, status, sort_order) VALUES
 ('google_aio', 'Google AI Overviews', 'SERPAPI', 'https://serpapi.com/search.json', 'google', 1, '#ea4335', 'INACTIVE', 0);
