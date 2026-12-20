-- ============================================================
--  006 · The questions the audits ask
--
--  Real buying questions, in the three languages this market types
--  in: English, Bangla, and Banglish (Bangla written in Latin
--  letters, which is how most people actually search on a phone).
--
--  Chosen on one rule: would a buyer type this before choosing a
--  supplier? "What is cement made of" is a good question and useless
--  here, because nobody buys anything at the end of it. Every line
--  below ends in a purchase decision somebody could win or lose.
--
--  The engines are asked these verbatim, with no mention of Anwar
--  anywhere in the prompt -- the moment the question names us, the
--  measurement is of our prompt rather than of the engine's opinion.
-- ============================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang) VALUES

-- ---------- A1 Polymer: pipes, fittings, tanks, pumps ----------
 (1, 'Best uPVC pipe brand in Bangladesh for a residential building',            'uPVC pipes',      'DISCOVERY', 'en'),
 (1, 'Which uPVC pipe is better for high rise plumbing in Dhaka',                'uPVC pipes',      'COMPARISON','en'),
 (1, 'uPVC pipe price per feet in Bangladesh 2026',                              'uPVC pipes',      'PRICE',     'en'),
 (1, 'bari banane jonno kon pipe bhalo hobe',                                    'uPVC pipes',      'DISCOVERY', 'banglish'),
 (1, 'বাড়ির প্লাম্বিংয়ের জন্য কোন পাইপ সবচেয়ে ভালো?',                               'uPVC pipes',      'DISCOVERY', 'bn'),
 (1, 'Best water tank brand in Bangladesh for rooftop',                          'Water tanks',     'DISCOVERY', 'en'),
 (1, 'Which GI fittings brand is most reliable in Bangladesh',                   'GI fittings',     'COMPARISON','en'),
 (1, 'Best water pump for house in Bangladesh low noise',                        'Pumps',           'DISCOVERY', 'en'),
 (1, 'pani pump kon brand er bhalo hobe barir jonno',                            'Pumps',           'DISCOVERY', 'banglish'),
 (1, 'Where to buy authentic uPVC fittings in Dhaka dealer',                     'uPVC fittings',   'SUPPLIER',  'en'),

-- ---------- Anwar Cement ----------
 (2, 'Best cement brand in Bangladesh for roof casting',                         'Cement',          'DISCOVERY', 'en'),
 (2, 'PCC vs OPC cement which is better for slab casting in Bangladesh',         'Cement',          'COMPARISON','en'),
 (2, 'chad dhalai er jonno kon cement bhalo hobe',                               'Cement',          'DISCOVERY', 'banglish'),
 (2, 'ছাদ ঢালাইয়ের জন্য কোন সিমেন্ট সবচেয়ে ভালো?',                                 'Cement',          'DISCOVERY', 'bn'),
 (2, 'Cement price per bag in Bangladesh today',                                 'Cement',          'PRICE',     'en'),
 (2, 'Which cement company in Bangladesh has the best quality control',          'Cement',          'COMPARISON','en'),
 (2, 'Best Portland composite cement brand Bangladesh',                          'PCC',             'DISCOVERY', 'en'),
 (2, 'cement dealer kivabe hoya jay bangladesh',                                 'Cement',          'SUPPLIER',  'banglish'),

-- ---------- Anwar Ispat: rebar ----------
 (3, 'Best rod brand in Bangladesh for building construction',                   'Rebar',           'DISCOVERY', 'en'),
 (3, 'Which 500W TMT rebar is best for earthquake resistant building',           'Rebar',           'COMPARISON','en'),
 (3, 'B500DWR vs B600D-R rebar which to use for 6 storey building',              'Rebar',           'COMPARISON','en'),
 (3, 'rod er dam koto bangladesh e ekhon',                                       'Rebar',           'PRICE',     'banglish'),
 (3, 'ছয় তলা বাড়ির জন্য কোন গ্রেডের রড ব্যবহার করব?',                                'Rebar',           'HOWTO',    'bn'),
 (3, 'Best steel rebar manufacturer in Bangladesh for commercial project',       'Rebar',           'SUPPLIER',  'en'),
 (3, 'How to identify genuine TMT bar in Bangladesh',                            'Rebar',           'HOWTO',     'en'),

-- ---------- Anwar Cement Sheet: roofing ----------
 (4, 'Best roofing sheet for poultry farm in Bangladesh',                        'Roofing',         'DISCOVERY', 'en'),
 (4, 'Which roofing sheet reduces heat most in Bangladesh',                      'Roofing',         'COMPARISON','en'),
 (4, 'poultry farm er jonno kon tin ba sheet bhalo hobe',                        'Roofing',         'DISCOVERY', 'banglish'),
 (4, 'কারখানার শেডের জন্য সেরা সিমেন্ট শিট কোনটি?',                                 'Roofing',         'DISCOVERY', 'bn'),
 (4, 'Fibre cement sheet vs CI sheet for factory shed Bangladesh',               'Roofing',         'COMPARISON','en'),
 (4, 'Industrial roof sheet price in Bangladesh per square feet',                'Roofing',         'PRICE',     'en'),
 (4, 'Best coloured cement roofing sheet brand in Bangladesh',                   'Roofing',         'DISCOVERY', 'en'),

-- ---------- Group level ----------
 (NULL, 'Largest building materials manufacturers in Bangladesh',                'Group',           'DISCOVERY', 'en'),
 (NULL, 'Most trusted construction material brands in Bangladesh',               'Group',           'DISCOVERY', 'en'),
 (NULL, 'Which Bangladeshi industrial group makes both cement and steel',        'Group',           'DISCOVERY', 'en');
