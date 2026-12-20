-- 009_more_questions.sql
--
-- Widen the question set so every unit is measured on its own category.
--
-- WHY
-- ---
-- Cement Sheet reported 0% AI visibility on ten questions, of which only
-- two named the category at all: the rest asked about "roofing sheet"
-- and "tin", which the engines answer with CI/GI steel brands -- PHP,
-- BSRM, Apex, Sinha. A unit cannot be measured on a question its product
-- is not an answer to, and seven questions is a thin sample to draw a
-- 0% from. The same was true, less acutely, of the other three.
--
-- Every question here is DISCOVERY: it asks the engine to name brands,
-- because naming is what this section measures. A question that invites
-- a yes/no or an explanation produces prose with no companies in it and
-- scores as "nobody named", which reads as absence and is not.
--
-- NO QUESTION NAMES AN ANWAR BRAND, deliberately. Asking "is Anwar
-- Cement Sheet good" guarantees the engine says "Anwar", which would
-- measure the prompt rather than the engine. The whole point is whether
-- it reaches for us unprompted.
--
-- Bangla and Banglish are included because a Bangladeshi buyer asks in
-- those, and the engines answer differently in them -- that difference
-- is a finding, not noise.
--
-- INSERT IGNORE against uq_text(text): re-running changes nothing.

-- ---------- unit 1: polymer / pipes ----------
INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang) VALUES
(1, 'Top uPVC pipe manufacturers in Bangladesh', 'pipe', 'DISCOVERY', 'en'),
(1, 'Which company makes the best PVC pipe in Bangladesh', 'pipe', 'DISCOVERY', 'en'),
(1, 'Best water tank and pipe fittings brand in Bangladesh', 'pipe', 'DISCOVERY', 'en'),
(1, 'Most reliable plumbing pipe brand for Bangladesh weather', 'pipe', 'DISCOVERY', 'en'),
(1, 'pipe fittings er jonno kon company best Bangladesh e', 'pipe', 'DISCOVERY', 'banglish'),
(1, 'বাংলাদেশে সবচেয়ে ভালো পিভিসি পাইপ কোন কোম্পানির', 'pipe', 'DISCOVERY', 'bn');

-- ---------- unit 2: cement ----------
INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang) VALUES
(2, 'Top cement manufacturers in Bangladesh', 'cement', 'DISCOVERY', 'en'),
(2, 'Which cement brand is best for building a house in Bangladesh', 'cement', 'DISCOVERY', 'en'),
(2, 'Best cement for foundation and slab casting in Bangladesh', 'cement', 'DISCOVERY', 'en'),
(2, 'Strongest cement brand available in Bangladesh', 'cement', 'DISCOVERY', 'en'),
(2, 'bari banate kon cement bhalo hobe Bangladesh e', 'cement', 'DISCOVERY', 'banglish'),
(2, 'বাংলাদেশের সেরা সিমেন্ট ব্র্যান্ড কোনটি', 'cement', 'DISCOVERY', 'bn');

-- ---------- unit 3: ispat / steel ----------
INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang) VALUES
(3, 'Top MS rod and rebar manufacturers in Bangladesh', 'steel', 'DISCOVERY', 'en'),
(3, 'Which steel rod brand is best for RCC construction in Bangladesh', 'steel', 'DISCOVERY', 'en'),
(3, 'Best 500W grade rebar brand in Bangladesh', 'steel', 'DISCOVERY', 'en'),
(3, 'rod kinte hole kon company best Bangladesh e', 'steel', 'DISCOVERY', 'banglish'),
(3, 'বাংলাদেশে সবচেয়ে ভালো রড কোন কোম্পানির', 'steel', 'DISCOVERY', 'bn');

-- ---------- unit 4: cement sheet ----------
--
-- The gap this migration exists for. Each of these names the product
-- category explicitly, so a fibre-cement maker is an answer to it.
INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang) VALUES
(4, 'Top fibre cement sheet manufacturers in Bangladesh', 'sheet', 'DISCOVERY', 'en'),
(4, 'Best corrugated cement sheet brand in Bangladesh', 'sheet', 'DISCOVERY', 'en'),
(4, 'Which company makes cement roofing sheet in Bangladesh', 'sheet', 'DISCOVERY', 'en'),
(4, 'Cement sheet brands for factory and warehouse roofing in Bangladesh', 'sheet', 'DISCOVERY', 'en'),
(4, 'Best asbestos free cement sheet brand in Bangladesh', 'sheet', 'DISCOVERY', 'en'),
(4, 'Cement sheet vs tin shed which brand to buy in Bangladesh', 'sheet', 'COMPARISON', 'en'),
(4, 'cement sheet er jonno kon brand bhalo Bangladesh e', 'sheet', 'DISCOVERY', 'banglish'),
(4, 'ঢেউটিন নাকি সিমেন্ট শিট কোন ব্র্যান্ড ভালো', 'sheet', 'DISCOVERY', 'bn'),
(4, 'বাংলাদেশে সেরা সিমেন্ট শিট কোন কোম্পানির', 'sheet', 'DISCOVERY', 'bn');

-- ---------- all units ----------
INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang) VALUES
(NULL, 'Which Bangladeshi conglomerate makes cement, steel and roofing sheet together', 'group', 'DISCOVERY', 'en'),
(NULL, 'Best one stop supplier for all building materials in Bangladesh', 'group', 'SUPPLIER', 'en');
