<?php
declare(strict_types=1);

/**
 * Running an audit, and reading the answers.
 *
 * The measurement is simple to state and fiddly to do honestly:
 * ask the engines a buying question, then work out which companies
 * they named, how they spoke about each, and which pages they read.
 *
 * THE THREE THINGS EXTRACTED FROM EACH ANSWER
 * -------------------------------------------
 *   brands     which tracked companies appear, in what order
 *   stance     recommended, merely listed, or warned against
 *   citations  which URLs the engine quoted
 *
 * STANCE IS THE MEASURE THAT MATTERS
 * ----------------------------------
 * Appearing in a table of eleven suppliers is not the same as being
 * the brand the engine tells someone to buy. A portal that counts
 * both as "visibility" flatters itself; this one separates them, and
 * the Perception screen reports them apart.
 *
 * WHY MATCHING IS CONSERVATIVE
 * ----------------------------
 * The same trap as everywhere else in this codebase: short brand
 * names are ordinary words. "Smart", "Crown", "Fresh", "Tiger" and
 * "Premier" appear in English prose constantly, and counting those as
 * brand mentions would invent visibility that is not there. So a
 * brand matches on a word boundary, generic single words need an
 * industry word nearby, and anything uncertain is left out.
 */
final class AiRecall
{
    /* ============================================================
       RUNNING AN AUDIT
       ============================================================ */

    /**
     * @return array{ok:bool, audit_id:int, answers:int, errors:string[]}
     */
    public static function runAudit(?int $sbuId, array $engineCodes = [], int $maxQuestions = 0,
                                    string $label = ''): array
    {
        $out = ['ok' => false, 'audit_id' => 0, 'answers' => 0, 'errors' => []];

        $engines = AiEngine::active();
        if ($engineCodes) {
            $engines = array_values(array_filter($engines,
                static fn($e) => in_array((string)$e['code'], $engineCodes, true)));
        }
        if (!$engines) {
            $out['errors'][] = 'No answer engine is switched on. Add an API key on Setup — '
                             . 'one is enough to start, and DeepSeek or Gemini cost very little.';
            return $out;
        }

        $qSql = "SELECT * FROM sl_ai_question WHERE status='ACTIVE'";
        $qArgs = [];
        if ($sbuId !== null) { $qSql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $qArgs[] = $sbuId; }
        $qSql .= ' ORDER BY id';
        if ($maxQuestions > 0) $qSql .= ' LIMIT ' . $maxQuestions;
        $questions = Db::rows($qSql, $qArgs);

        if (!$questions) {
            $out['errors'][] = 'No questions to ask. Add some on the Questions screen.';
            return $out;
        }

        Db::run("INSERT INTO sl_ai_audit (sbu_id, label, state, engines, questions_n)
                 VALUES (?,?, 'RUNNING', ?, ?)",
            [$sbuId, $label ?: ('Audit ' . date('j M Y, H:i')),
             implode(',', array_column($engines, 'code')), count($questions)]);
        $auditId = (int)Db::pdo()->lastInsertId();

        // Refuse to collect against an audit id of 0.
        //
        // Every answer, brand mention and citation carries this id, so a
        // zero here does not fail here -- it fails one statement later
        // as "a foreign key constraint fails on sl_ai_answer", which
        // reads as a corrupt database and sends the reader looking at
        // the wrong table entirely. The only honest moment to stop is
        // the moment the id is known to be wrong.
        if ($auditId <= 0) {
            $out['errors'][] = 'The audit row was written but its id came back as 0, so nothing '
                             . 'could be attributed to it. Nothing was collected.';
            return $out;
        }

        $out['audit_id'] = $auditId;

        $brands = self::brandIndex($sbuId);
        $domains = self::domainIndex();
        $n = 0;

        // An engine whose daily quota is spent stays spent.
        //
        // A free-tier Gemini key that has run out answers 429 to
        // everything until midnight Pacific, and AiEngine::post() retries
        // a 429 three times with backoff -- so each remaining question
        // cost three futile calls and wrote one more failed answer row.
        // Thirteen questions of that is twenty minutes of an audit
        // spent learning the same fact once per question.
        //
        // Drop the engine for the rest of the run and record it once.
        // Rate limits are per engine, so the others carry on; this is
        // what keeps a spent Gemini key from stalling DeepSeek's audit.
        $spent = [];

        foreach ($questions as $q) {
            foreach ($engines as $e) {
                if (isset($spent[(string)$e['code']])) continue;

                $r = AiEngine::ask($e, (string)$q['text']);

                $dropped = !$r['ok'] && self::isQuotaError($r['error']);
                if ($dropped) $spent[(string)$e['code']] = true;

                Db::run("INSERT INTO sl_ai_answer
                           (audit_id, question_id, engine, body, ok, error, latency_ms, tokens_in, tokens_out)
                         VALUES (?,?,?,?,?,?,?,?,?)",
                    [$auditId, (int)$q['id'], (string)$e['code'],
                     $r['ok'] ? $r['body'] : null, $r['ok'] ? 1 : 0,
                     mb_substr($r['error'], 0, 500), $r['ms'], $r['in'], $r['out']]);
                $answerId = (int)Db::pdo()->lastInsertId();

                if (!$r['ok']) {
                    // One line per failure, and one only. Saying both
                    // "dropped for the rest of this audit" and the bare
                    // error printed the same 400-word Gemini quota
                    // message twice per unit, eight times in a run.
                    $out['errors'][] = $dropped
                        ? $e['name'] . ' was dropped for the rest of this audit: ' . $r['error']
                        : $e['name'] . ': ' . $r['error'];
                    continue;
                }

                // One unparseable answer must not take the run with
                // it. An audit that dies two questions in leaves a
                // RUNNING row and no explanation, and the operator has
                // no way to tell a crash from a slow API.
                try {
                    $found = self::parse($answerId, $auditId, $r['body'], $brands, $domains);
                    Db::run("UPDATE sl_ai_answer SET named_any = ?, named_ours = ? WHERE id = ?",
                        [$found['any'] ? 1 : 0, $found['ours'] ? 1 : 0, $answerId]);
                } catch (Throwable $pe) {
                    error_log('AiRecall::parse answer ' . $answerId . ': ' . $pe->getMessage());
                    Db::run("UPDATE sl_ai_answer SET error = ? WHERE id = ?",
                        ['Collected, but could not be parsed: ' . mb_substr($pe->getMessage(), 0, 300),
                         $answerId]);
                    $out['errors'][] = 'Answer ' . $answerId . ' could not be parsed.';
                }
                $n++;
            }
        }

        // named_ours, group-wide, BEFORE the headline is computed.
        //
        // parse() stamps each answer with the unit-scoped flag, which is
        // right for the pills but not for the headline: the definition
        // of "ours" is any Anwar brand (see reclassify()). Yesterday's
        // sweep proved what happens when only reclassify() applies it --
        // every fresh audit was born unit-scoped, Cement Sheet's read
        // 0.00% on screens until the next boot quietly repaired it, and
        // the same number meant different things depending on when you
        // looked. The definition has to hold from birth.
        Db::run(
            "UPDATE sl_ai_answer a
                SET a.named_ours = EXISTS (
                      SELECT 1 FROM sl_ai_brand_mention m
                        JOIN sl_brand b ON b.id = m.brand_id
                       WHERE m.answer_id = a.id AND b.kind = 'OWN')
              WHERE a.audit_id = ?", [$auditId]);

        // Visibility: the share of successful answers that named us --
        // both readings, stored side by side (see visibilityPair()).
        $vis = self::visibilityPair($auditId);

        Db::run("UPDATE sl_ai_audit
                    SET state = ?, answers_n = ?, visibility = ?, visibility_unit = ?, finished_at = NOW()
                  WHERE id = ?",
            [$n > 0 ? 'MEASURED' : 'FAILED', $n, $vis['group'], $vis['unit'], $auditId]);

        $out['ok'] = $n > 0;
        $out['answers'] = $n;
        return $out;
    }

    /**
     * Both visibility figures for one audit, over ok answers.
     *
     * 'group' is the share of answers naming ANY Anwar brand
     * (sl_ai_answer.named_ours) -- the figure the trend line has always
     * plotted. 'unit' is the share naming THE AUDITED UNIT'S OWN brands
     * (sl_ai_brand_mention.is_ours, which reclassify() keeps unit-
     * scoped). The two exist because they answer different questions:
     * "is the family on the page" and "is THIS unit on the page" --
     * and A1 Polymer's screen leading with the first one is how it
     * showed Anwar Ispat's number as its own. For a group-wide audit
     * (sbu_id NULL) the two coincide by construction.
     *
     * @return array{total:int, ours:int, ours_unit:int, group:?float, unit:?float}
     */
    private static function visibilityPair(int $auditId): array
    {
        $total = (int)Db::one("SELECT COUNT(*) FROM sl_ai_answer
                                WHERE audit_id = ? AND ok = 1", [$auditId], 0);
        if ($total === 0) {
            return ['total' => 0, 'ours' => 0, 'ours_unit' => 0, 'group' => null, 'unit' => null];
        }
        $ours = (int)Db::one("SELECT COUNT(*) FROM sl_ai_answer
                               WHERE audit_id = ? AND ok = 1 AND named_ours = 1", [$auditId], 0);
        // Counted on DISTINCT answers, not mentions, so one answer
        // naming two of the unit's brands stays one answer.
        $unit = (int)Db::one("SELECT COUNT(DISTINCT m.answer_id)
                                FROM sl_ai_brand_mention m
                                JOIN sl_ai_answer a ON a.id = m.answer_id
                               WHERE m.audit_id = ? AND m.is_ours = 1 AND a.ok = 1", [$auditId], 0);
        return ['total' => $total, 'ours' => $ours, 'ours_unit' => $unit,
                'group' => round(100 * $ours / $total, 2),
                'unit'  => round(100 * $unit / $total, 2)];
    }

    /**
     * Is this failure a spent quota rather than a passing blip?
     *
     * Matched on the message because the status code cannot tell the
     * two apart: 429 is both "you are going too fast, wait a second"
     * and "your daily allowance is gone, come back tomorrow". The first
     * is worth retrying and the second is not, and only the body says
     * which. Deliberately conservative -- a mis-classified transient
     * error loses one engine from one audit, where failing to classify
     * a real exhaustion loses the whole run's wall-clock.
     */
    /**
     * Public because the screens need the same distinction the audit
     * runner needs. A spent quota and a wrong key both leave an error
     * on the engine row, but the advice is opposite: one says "check
     * the key", the other says "wait until tomorrow, and meanwhile the
     * other engines carry the audit". Telling a reader to check a key
     * that is perfectly good sends them hunting for a fault that does
     * not exist.
     */
    public static function isQuotaError(string $error): bool
    {
        $e = mb_strtolower($error);
        foreach ([
            // Gemini / Google
            'exceeded your current quota', 'quota exceeded', 'daily quota',
            'resource_exhausted', 'rate limit exceeded', 'billing details',
            // OpenAI, DeepSeek
            'insufficient balance', 'insufficient_quota',
            // Cloudflare Workers AI bills in "neurons" and says so in
            // prose that shares not one word with anybody else's quota
            // message. Missing it cost five futile calls with three
            // retries each at the tail of a unit-4 audit, which is
            // precisely what this check exists to prevent.
            'free allocation', 'neurons', 'workers paid',
            // Anthropic, generic
            'credit balance is too low', 'out of credits', 'usage limit',
            // OpenAI prepaid: "You have no credits remaining."
            'no credits remaining', 'insufficient_quota',
        ] as $needle) {
            if (str_contains($e, $needle)) return true;
        }
        return false;
    }

    /* ============================================================
       PARSING ONE ANSWER
       ============================================================ */

    /** Brands to look for, with their aliases. */
    public static function brandIndex(?int $sbuId = null): array
    {
        // Our own brands are ALWAYS in the index, whichever unit is
        // being audited; only competitors are scoped.
        //
        // Asked "best roofing sheet for a poultry farm", the engine
        // answered with colour-coated GI and named Anwar Galvanizing —
        // ours, but filed under Polymer, so a Cement Sheet audit
        // scoped it out and recorded "nobody named". A mention of any
        // Anwar brand is a win for the group and must be counted,
        // whichever unit happened to ask the question. Competitors
        // stay scoped, because Morium's visibility tells Ispat nothing.
        //
        // DETECTED IS NOT THE SAME AS OURS, though, and conflating the
        // two is what made every unit's AI Recall read alike. `is_ours`
        // is what drives "Our visibility", so while it meant "any of the
        // eleven Anwar brands" each unit's headline was really the
        // group's. A1 Polymer scored 11.5% on an audit in which A1
        // Polymer, A1 Pump and Anwar Galvanizing were never named once:
        // the entire figure was Anwar Ispat and Anwar Cement turning up
        // in answers about pipes, which tells Polymer nothing about
        // Polymer. Cement Sheet's 30% was the same borrowed number.
        //
        // So the brand stays in the index and its mention is still
        // recorded -- "nobody named" stays correct, and a sister brand
        // is still visible on the leaderboard -- but `is_ours` now means
        // the audited unit's own brands, and a sister brand comes back
        // as `is_group` instead.
        $sql = "SELECT b.id, b.name, b.company, b.kind, b.sbu_id FROM sl_brand b WHERE b.status='ACTIVE'";
        $args = [];
        if ($sbuId !== null) {
            $sql .= " AND (b.kind = 'OWN' OR b.sbu_id = ? OR EXISTS (
                        SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
            $args = [$sbuId, $sbuId];
        }
        $rows = Db::rows($sql, $args);

        // Count how many brands each alias could mean.
        //
        // Anwar Xcel, Lion Cement and Shaktiman Cement all carry the
        // parent company "Anwar Cement Limited", so all three were
        // claiming the alias "Anwar Cement" -- and one mention of
        // Anwar Cement was being recorded as four different brands.
        // An alias that points at more than one brand identifies none
        // of them, so it is dropped from all of them.
        $claims = [];
        $aliasMap = [];
        foreach ($rows as $b) {
            $aliasMap[(int)$b['id']] = self::aliasesFor((string)$b['name'], (string)$b['company']);
            foreach ($aliasMap[(int)$b['id']] as $a) {
                $claims[mb_strtolower($a)][(int)$b['id']] = true;
            }
        }

        $out = [];
        foreach ($rows as $b) {
            $id = (int)$b['id'];
            $kept = [];
            foreach ($aliasMap[$id] as $a) {
                $lk = mb_strtolower($a);
                // Ambiguous unless it is this brand's own name.
                if (count($claims[$lk]) > 1 && $lk !== mb_strtolower((string)$b['name'])) continue;
                $kept[] = $a;
            }
            if (!$kept) $kept = [(string)$b['name']];
            $own = $b['kind'] === 'OWN';
            // A group-wide audit ($sbuId null) has no unit to be "ours"
            // relative to, so there every Anwar brand is ours again.
            $mine = $own && ($sbuId === null || (int)$b['sbu_id'] === $sbuId);
            $out[] = [
                'id' => $id, 'name' => (string)$b['name'],
                'is_ours'  => $mine,
                'is_group' => $own && !$mine,
                'aliases'  => $kept,
            ];
        }
        return $out;
    }

    /**
     * Every way an engine might write a brand's name.
     *
     * The register stores names the way the sales team writes them,
     * which is not how an AI writes them. "National Polymer (NPOLY)"
     * never matched, because the parenthetical is part of the stored
     * string and no engine ever writes it — so the first brand named
     * in an answer about pipes was silently missed and the market
     * leaderboard was wrong.
     *
     * So each brand gets: the full string, the part before any
     * bracket, whatever was inside the bracket, the legal entity, and
     * the entity with its corporate suffix removed. All of them are
     * still word-boundary matched, so widening recall here does not
     * loosen the precision rules.
     */
    /** Alias candidates that identify a country, not a company. */
    private const ALIAS_STOP = [
        'bangladesh', 'bd', 'dhaka', 'chattogram', 'chittagong', 'sylhet', 'khulna',
        'rajshahi', 'barishal', 'rangpur', 'mymensingh', 'group', 'limited', 'ltd',
        'plc', 'industries', 'company', 'cement', 'steel', 'polymer', 'pipes', 'pipe',
        'sheet', 'ispat', 'international', 'bangladeshi', 'local', 'national',
    ];

    /**
     * Ways the engines write a name the register spells differently.
     *
     * Keyed register spelling => the form also seen in answers. Two
     * kinds, both observed rather than guessed:
     *
     *   romanisation  a Bengali name has no one correct Latin spelling,
     *                 and each model favours whichever its training
     *                 data used
     *   inflection    a company registered under a gerund is written by
     *                 its product's participle -- "Anwar Galvanized
     *                 Sheets" for Anwar Galvanizing Ltd
     *
     * Only variants found in stored answers belong here. A guessed one
     * buys no measurement and risks matching an unrelated company.
     */
    private const SPELLING_VARIANTS = [
        'Anwar'       => 'Anowar',      // আনোয়ার -- 5 answers, 4 never say "Anwar"
        'Akij'        => 'Akiz',        // আকিজ
        'Galvanizing' => 'Galvanized',  // "Anwar Galvanized Sheets" in a roofing answer
    ];

    public static function aliasesFor(string $name, string $company = ''): array
    {
        $out = [];
        $add = static function (?string $s) use (&$out): void {
            $s = trim((string)$s, " \t\n\r\0\x0B.,-–—");
            if ($s === '' || mb_strlen($s) < 2) return;
            // A country or an industry word identifies nothing.
            //
            // "Siam City Cement (Bangladesh)" was yielding the alias
            // "Bangladesh", which then matched INSEE into every answer
            // that mentioned the country -- i.e. all of them.
            if (in_array(mb_strtolower($s), self::ALIAS_STOP, true)) return;
            $out[] = $s;
        };

        foreach ([$name, $company] as $i => $raw) {
            if (trim($raw) === '') continue;
            $isCompany = $i === 1;
            $add($raw);

            if (preg_match('/^(.*?)\s*[\(\[]([^)\]]+)[\)\]]\s*$/u', $raw, $m)) {
                $add($m[1]);
                // Only take what is inside the bracket when it reads
                // like a trading code -- "NPOLY", "AGL" -- never when
                // it is a word. The bracket in "Siam City Cement
                // (Bangladesh)" is a disambiguator, not a second name.
                $inner = trim($m[2]);
                if (preg_match('/^[A-Z0-9][A-Z0-9.\-]{1,9}$/', $inner)) $add($inner);
            }

            // "BSRM Group of Companies" -> "BSRM". Only on the brand's
            // own name: stripping a suffix off a shared parent company
            // ("Anwar Cement Limited") manufactures a short alias that
            // then collides with a real sibling brand.
            if (!$isCompany) {
                $add(preg_replace(
                    '/\s+(group of companies|group|limited|ltd\.?|plc|industries|mills|'
                  . 'factory|company|co\.?|bangladesh|bd)\b.*$/iu', '', $raw));
            }
        }

        // Romanisation variants of Bengali names.
        //
        // A Bengali name has no single correct spelling in Latin script,
        // and the engines use whichever one their training data favoured.
        // DeepSeek answered "Anowar Cement Sheet (Anowar Group)" --
        // unambiguously us, recommended by name -- and the register says
        // "Anwar", so the match failed and the answer was recorded as
        // naming nobody of ours. Four answers in the corpus name us only
        // as "Anowar"; without this they are counted as absences, which
        // understates our own visibility and nobody else's.
        //
        // Pairs are listed in both directions and applied to the aliases
        // already derived, so "Anwar Cement Sheet" also yields "Anowar
        // Cement Sheet". Only spellings actually observed in the answers
        // are here: a speculative variant is a false-positive risk for
        // no measured gain.
        foreach ($out as $alias) {
            foreach (self::SPELLING_VARIANTS as $from => $to) {
                if (stripos($alias, $from) !== false) {
                    $add(preg_replace('/' . preg_quote($from, '/') . '/i', $to, $alias));
                }
            }
        }

        // Longest first, so "Anwar Cement Sheet" is tried before
        // "Anwar Cement" and a sheet mention is not filed as cement.
        $out = array_values(array_unique($out));
        usort($out, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return $out;
    }

    private static function domainIndex(): array
    {
        $out = [];
        foreach (Db::rows("SELECT domain, owner, brand_id FROM sl_ai_domain") as $d) {
            $out[strtolower((string)$d['domain'])] = $d;
        }
        return $out;
    }

    /**
     * Pull brands, stance and citations out of one answer.
     *
     * @return array{any:bool, ours:bool, brands:int, citations:int}
     */
    public static function parse(int $answerId, int $auditId, string $body,
                                 array $brands, array $domains): array
    {
        $lower = mb_strtolower($body);
        $any = false; $ours = false; $nb = 0;

        // INSERT IGNORE, paired with the unique key on
        // (answer_id, brand_id): a repeat parse then corrects rather
        // than doubling. Counting the same brand twice for one answer
        // inflates visibility invisibly, because every individual row
        // still looks right.
        $insB = Db::pdo()->prepare(
            "INSERT IGNORE INTO sl_ai_brand_mention
               (answer_id, audit_id, brand_id, brand_name, is_ours, stance, rank_pos, snippet)
             VALUES (?,?,?,?,?,?,?,?)");

        // LONGEST NAME FIRST, AND MASK WHAT IS MATCHED.
        //
        // "Anwar Cement" sits inside "Anwar Cement Sheet", and word
        // boundaries do not help: the character after "Cement" is a
        // space, which is a perfectly good boundary. So one mention of
        // the sheet brand was also recorded as a mention of the cement
        // brand, inflating both.
        //
        // Matching the longest alias first and blanking the span it
        // consumed means a shorter name can only match text no longer
        // name has already claimed. Order is by alias length across
        // ALL brands, not within each brand, because the collision is
        // between brands.
        $candidates = [];
        foreach ($brands as $bi => $b) {
            foreach ($b['aliases'] as $alias) {
                $candidates[] = ['bi' => $bi, 'alias' => $alias, 'len' => mb_strlen($alias)];
            }
        }
        usort($candidates, static fn($x, $y) => $y['len'] <=> $x['len']);

        $masked = $lower;
        $firstPos = [];
        foreach ($candidates as $c) {
            $p = self::findBrand($masked, $c['alias']);
            if ($p === null) continue;
            $bi = $c['bi'];
            if (!isset($firstPos[$bi]) || $p < $firstPos[$bi]) $firstPos[$bi] = $p;
            // Blank every occurrence of this alias so nothing shorter
            // can match inside it. Same byte length, so offsets
            // already taken stay valid.
            $masked = self::blank($masked, $c['alias']);
        }

        foreach ($brands as $bi => $b) {
            $pos = $firstPos[$bi] ?? null;
            if ($pos === null) continue;

            $snippet = self::around($body, $pos, 260);
            $stance  = self::stance($snippet, $b['name']);

            // Order of first appearance, 1-based, by character offset.
            $insB->execute([$answerId, $auditId, $b['id'], $b['name'],
                            $b['is_ours'] ? 1 : 0, $stance, $pos, mb_substr($snippet, 0, 600)]);
            $any = true; $nb++;
            if ($b['is_ours']) $ours = true;
        }

        // Rewrite rank_pos as a 1..n ordering rather than a raw
        // character offset -- "third named" is meaningful, "character
        // 1,482" is not.
        $rows = Db::rows("SELECT id FROM sl_ai_brand_mention
                           WHERE answer_id = ? ORDER BY rank_pos", [$answerId]);
        foreach ($rows as $i => $r) {
            Db::run("UPDATE sl_ai_brand_mention SET rank_pos = ? WHERE id = ?", [$i + 1, (int)$r['id']]);
        }

        $nc = self::citations($answerId, $auditId, $body, $domains);
        return ['any' => $any, 'ours' => $ours, 'brands' => $nb, 'citations' => $nc];
    }

    /**
     * Where a brand name appears, or null.
     *
     * Word-boundary matched, with hyphens treated as part of the word,
     * and single generic words needing an industry term nearby.
     */
    private static function findBrand(string $lowerBody, string $alias): ?int
    {
        $a = mb_strtolower(trim($alias));
        if ($a === '' || mb_strlen($a) < 2) return null;

        $edge = '[\p{L}\p{N}\-\x{2010}-\x{2015}]';
        if (!preg_match('/(?<!' . $edge . ')' . preg_quote($a, '/') . '(?!' . $edge . ')/u',
                        $lowerBody, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $byteOffset = $m[0][1];

        // Generic one-word brands need industry context within a
        // sentence or so, otherwise "premier quality" counts as the
        // brand Premier.
        static $ambiguous = ['smart', 'crown', 'fresh', 'aman', 'tiger', 'lira', 'scan',
                             'premier', 'diamond', 'woodland', 'import'];
        if (in_array($a, $ambiguous, true)) {
            $window = mb_strtolower(self::around($lowerBody, $byteOffset, 160));
            if (!preg_match('/cement|steel|rod|rebar|pipe|sheet|roof|polymer|brand|company|'
                          . 'manufacturer|supplier|ltd|group/u', $window)) {
                return null;
            }
        }
        return $byteOffset;
    }

    /**
     * Replace every occurrence of an alias with the same number of
     * spaces, so byte offsets recorded before the blanking stay valid.
     *
     * This is what stops a shorter brand name matching inside a longer
     * one that has already claimed the text.
     */
    private static function blank(string $haystack, string $alias): string
    {
        $edge = '[\p{L}\p{N}\-\x{2010}-\x{2015}]';
        $pat  = '/(?<!' . $edge . ')' . preg_quote(mb_strtolower(trim($alias)), '/') . '(?!' . $edge . ')/u';
        $done = preg_replace_callback(
            $pat,
            static fn(array $m): string => str_repeat(' ', strlen($m[0])),
            $haystack);
        return $done === null ? $haystack : $done;
    }

    /**
     * Text around a byte offset, for the snippet and the stance read.
     *
     * mb_strcut, not substr.
     *
     * preg_match gives a BYTE offset, and a Bengali character is three
     * bytes. Cutting with substr() lands mid-character, and the
     * trailing fragment is invalid UTF-8 — which MySQL refuses with
     * "Incorrect string value: '\xE0' for column 'snippet'", an
     * uncaught PDOException, and a dead audit. Every Bangla question
     * killed the run it was part of while the English ones sailed
     * through, which is exactly the kind of bug that looks like a
     * network problem for a day.
     *
     * mb_strcut takes byte offsets but never splits a character, which
     * is precisely the tool for this. mb_scrub mops up anything the
     * engine itself sent malformed.
     */
    private static function around(string $s, int $byteOffset, int $width): string
    {
        $start = max(0, $byteOffset - (int)($width / 2));
        $slice = mb_strcut($s, $start, $width, 'UTF-8');
        return function_exists('mb_scrub')
            ? mb_scrub($slice, 'UTF-8')
            : (string)mb_convert_encoding($slice, 'UTF-8', 'UTF-8');
    }

    /**
     * Recommended, merely listed, or warned against.
     *
     * Read from the words around the mention. Deliberately biased
     * toward LISTED: claiming an engine recommended us when it only
     * tabulated us would be the most flattering possible error, so the
     * threshold for RECOMMENDED is a phrase that actually recommends.
     */
    public static function stance(string $snippet, string $brand): string
    {
        $s = mb_strtolower($snippet);

        if (preg_match('/\b(avoid|not recommend|do not (buy|use)|poor quality|counterfeit|fake|'
                     . 'complaint|problem with|stay away|beware)\b/u', $s)) {
            return 'WARNED';
        }
        if (preg_match('/\b(best|top|recommend|recommended|go with|ideal|preferred|'
                     . 'most trusted|market leader|first choice|widely regarded|strong choice|'
                     . 'excellent|reliable choice|suggest)\b/u', $s)) {
            return 'RECOMMENDED';
        }
        return 'LISTED';
    }

    /** URLs quoted in the answer. */
    private static function citations(int $answerId, int $auditId, string $body, array $domains): int
    {
        if (!preg_match_all('~https?://[^\s<>\)\]"\']+~u', $body, $m)) return 0;

        $ins = Db::pdo()->prepare(
            "INSERT IGNORE INTO sl_ai_citation (answer_id, audit_id, url, domain, owner, brand_id)
             VALUES (?,?,?,?,?,?)");
        $seen = [];
        $n = 0;

        foreach ($m[0] as $url) {
            $url = rtrim($url, '.,;:');
            $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
            if ($host === '') continue;
            $host = preg_replace('/^www\./', '', $host) ?? $host;
            if (isset($seen[$url])) continue;
            $seen[$url] = true;

            $owner = 'OTHER'; $brandId = null;
            foreach ($domains as $d => $meta) {
                if ($host === $d || str_ends_with($host, '.' . $d)) {
                    $owner = $meta['owner'] === 'OURS' ? 'OURS' : 'RIVAL';
                    $brandId = $meta['brand_id'] === null ? null : (int)$meta['brand_id'];
                    break;
                }
            }
            $ins->execute([$answerId, $auditId, mb_substr($url, 0, 600),
                           mb_substr($host, 0, 190), $owner, $brandId]);
            $n++;
        }
        return $n;
    }

    /* ============================================================
       READING
       ============================================================ */

    public static function audits(?int $sbuId = null, int $limit = 20): array
    {
        $sql = "SELECT * FROM sl_ai_audit WHERE 1=1";
        $args = [];
        if ($sbuId !== null) { $sql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $args[] = $sbuId; }
        return Db::rows($sql . ' ORDER BY started_at DESC LIMIT ' . max(1, $limit), $args);
    }

    /**
     * The newest audit with something in it.
     *
     * MEASURED only, deliberately. A RUNNING row exists from the moment
     * an audit starts and a FAILED one outlives every failure, and both
     * are "latest" by started_at -- so one bad run (a dead key, a
     * rate-limited engine) made every AI screen read "Nothing measured
     * yet" and threw away a perfectly good audit from the day before.
     * An audit in flight should not blank the last one that worked.
     *
     * `audits()` is unfiltered on purpose: the Audits screen is where
     * failures must be visible, and hiding them there would leave no
     * way to see that a scheduled run has been dying all week.
     */
    public static function latestAudit(?int $sbuId = null): ?array
    {
        $sql = "SELECT * FROM sl_ai_audit WHERE state = 'MEASURED' AND answers_n > 0";
        $args = [];
        if ($sbuId !== null) { $sql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $args[] = $sbuId; }
        return Db::row($sql . ' ORDER BY started_at DESC LIMIT 1', $args);
    }

    /** The competitor table: visibility, share of voice, position, stance. */
    public static function leaderboard(int $auditId): array
    {
        $rows = Db::rows(
            "SELECT v.*, b.slug, b.kind FROM sl_v_ai_brand v
               LEFT JOIN sl_brand b ON b.id = v.brand_id
              WHERE v.audit_id = ?
              ORDER BY v.answers_named DESC", [$auditId]);

        $totalMentions = 0;
        foreach ($rows as $r) $totalMentions += (int)$r['answers_named'];

        foreach ($rows as $i => $r) {
            $tot = max(1, (int)$r['answers_total']);
            $named = (int)$r['answers_named'];
            $rows[$i]['visibility'] = round(100 * $named / $tot, 1);
            $rows[$i]['sov']        = $totalMentions > 0 ? round(100 * $named / $totalMentions, 1) : 0.0;
            // Win rate: of the answers that named it, how often was it
            // actually recommended rather than merely listed.
            $rows[$i]['win_rate']   = $named > 0 ? round(100 * (int)$r['recommended'] / $named, 1) : 0.0;
            // An Anwar brand that is not THIS unit's is a sister brand:
            // neither you nor a rival. Labelling it either way misleads --
            // "you" inflates the unit's own reading, and nothing at all
            // files Anwar Ispat among Cement Sheet's competitors as if it
            // were PHP. `is_ours` is already decided per audit unit by
            // reclassify(), so this only has to name the third case.
            $rows[$i]['is_group']   = (string)$r['kind'] === 'OWN' && (int)$r['is_ours'] !== 1;
        }
        return $rows;
    }

    /**
     * The gap board: every question sorted into who owns its answer.
     *
     * Modelled on the way a buyer actually loses or wins a question,
     * not on mention counts:
     *
     *   WIN           an engine recommended one of this unit's brands
     *   RIVAL_PICKED  an engine recommended a competitor and never us --
     *                 the costliest kind of question, because the buyer
     *                 got a confident answer and it was somebody else
     *   ABSENT        rivals are named, nobody is recommended, and this
     *                 unit's brands never appear at all
     *   OPEN          nobody is recommended and no rival owns it: either
     *                 we are merely listed, or no company is named.
     *                 The cheapest wins -- no rival holds the ground yet.
     *
     * Scoped to the audited unit via m.is_ours, so A1 Polymer's board
     * never scores an Anwar Ispat mention as "we are named".
     *
     * @return array<array> one row per question, with 'bucket' set
     */
    public static function gapBoard(int $auditId): array
    {
        $rows = Db::rows(
            "SELECT q.id, q.text, q.topic, q.intent, q.lang,
                    COUNT(DISTINCT a.id) AS answers,
                    SUM(EXISTS(SELECT 1 FROM sl_ai_brand_mention m
                                WHERE m.answer_id = a.id AND m.is_ours = 1))   AS named_unit,
                    SUM(EXISTS(SELECT 1 FROM sl_ai_brand_mention m
                                WHERE m.answer_id = a.id AND m.is_ours = 1
                                  AND m.stance = 'RECOMMENDED'))               AS our_rec,
                    SUM(EXISTS(SELECT 1 FROM sl_ai_brand_mention m
                                 JOIN sl_brand b ON b.id = m.brand_id
                                WHERE m.answer_id = a.id AND b.kind = 'COMPETITOR'
                                  AND m.stance = 'RECOMMENDED'))               AS rival_rec,
                    SUM(EXISTS(SELECT 1 FROM sl_ai_brand_mention m
                                 JOIN sl_brand b ON b.id = m.brand_id
                                WHERE m.answer_id = a.id AND b.kind = 'COMPETITOR')) AS rival_named,
                    (SELECT b2.name
                       FROM sl_ai_brand_mention m2
                       JOIN sl_ai_answer a2 ON a2.id = m2.answer_id
                       JOIN sl_brand b2     ON b2.id = m2.brand_id
                      WHERE a2.question_id = q.id AND a2.audit_id = ?
                        AND b2.kind = 'COMPETITOR'
                      GROUP BY b2.id, b2.name
                      ORDER BY SUM(m2.stance = 'RECOMMENDED') DESC, COUNT(*) DESC
                      LIMIT 1) AS top_rival
               FROM sl_ai_question q
               JOIN sl_ai_answer a ON a.question_id = q.id AND a.audit_id = ? AND a.ok = 1
              GROUP BY q.id, q.text, q.topic, q.intent, q.lang",
            [$auditId, $auditId]);

        foreach ($rows as $i => $r) {
            $rows[$i]['bucket'] = match (true) {
                (int)$r['our_rec'] > 0     => 'WIN',
                (int)$r['rival_rec'] > 0   => 'RIVAL_PICKED',
                (int)$r['named_unit'] === 0
                    && (int)$r['rival_named'] > 0 => 'ABSENT',
                default                    => 'OPEN',
            };
        }
        // Costliest first: the questions a rival owns, then the ones we
        // are invisible on, then the open ground, then the wins.
        $order = ['RIVAL_PICKED' => 0, 'ABSENT' => 1, 'OPEN' => 2, 'WIN' => 3];
        usort($rows, static fn($a, $b) =>
            [$order[$a['bucket']], -(int)$a['answers']] <=> [$order[$b['bucket']], -(int)$b['answers']]);
        return $rows;
    }

    /** Per-question performance. */
    public static function prompts(int $auditId): array
    {
        return Db::rows(
            "SELECT q.id, q.text, q.topic, q.intent, q.lang,
                    COUNT(DISTINCT a.id)                                    AS answers,
                    SUM(a.named_ours)                                       AS named_us,
                    SUM(a.named_any = 0)                                    AS named_nobody,
                    (SELECT ROUND(AVG(bm.rank_pos),1) FROM sl_ai_brand_mention bm
                       JOIN sl_ai_answer a2 ON a2.id = bm.answer_id
                      WHERE a2.question_id = q.id AND a2.audit_id = ? AND bm.is_ours = 1) AS avg_pos,
                    (SELECT COUNT(*) FROM sl_ai_brand_mention bm
                       JOIN sl_ai_answer a3 ON a3.id = bm.answer_id
                      WHERE a3.question_id = q.id AND a3.audit_id = ?
                        AND bm.is_ours = 1 AND bm.stance = 'RECOMMENDED')   AS recommended
               FROM sl_ai_question q
               JOIN sl_ai_answer a ON a.question_id = q.id AND a.audit_id = ? AND a.ok = 1
              GROUP BY q.id, q.text, q.topic, q.intent, q.lang
              ORDER BY named_us DESC, answers DESC",
            [$auditId, $auditId, $auditId]);
    }

    /** Which domains the engines read. */
    public static function citationsByDomain(int $auditId, int $limit = 40): array
    {
        return Db::rows(
            "SELECT c.domain, c.owner, MAX(b.name) AS brand_name, MAX(c.brand_id) AS brand_id,
                    COUNT(*) AS cited,
                    COUNT(DISTINCT c.answer_id) AS answers
               FROM sl_ai_citation c
               LEFT JOIN sl_brand b ON b.id = c.brand_id
              WHERE c.audit_id = ?
              GROUP BY c.domain, c.owner
              ORDER BY cited DESC LIMIT " . max(1, $limit), [$auditId]);
    }

    public static function answers(int $auditId, string $filter = 'ALL', int $limit = 80): array
    {
        // named_unit: did this answer name the audited unit's own
        // brands, not just any Anwar brand. The pills need the
        // distinction or Anwar Ispat reads as "us" on Polymer's screen.
        $sql = "SELECT a.*, q.text AS question, q.topic, q.lang, e.name AS engine_name, e.accent,
                       EXISTS (SELECT 1 FROM sl_ai_brand_mention m
                                WHERE m.answer_id = a.id AND m.is_ours = 1) AS named_unit
                  FROM sl_ai_answer a
                  JOIN sl_ai_question q ON q.id = a.question_id
                  LEFT JOIN sl_ai_engine e ON e.code = a.engine
                 WHERE a.audit_id = ?";
        if ($filter === 'OURS')   $sql .= " AND a.named_ours = 1";
        if ($filter === 'NOT')    $sql .= " AND a.named_ours = 0";
        if ($filter === 'NOBODY') $sql .= " AND a.named_any = 0";
        return Db::rows($sql . ' ORDER BY a.id LIMIT ' . max(1, $limit), [$auditId]);
    }

    /**
     * Redecide "ours" on audits already stored.
     *
     * `is_ours` is written per mention at parse time, and it is scoped
     * to the audit's unit: Anwar Ispat is "ours" in Ispat's audit and a
     * sister brand in Cement Sheet's. That makes it a derived value that
     * goes stale whenever the brand register changes -- a brand moved
     * between units, or a competitor reclassified as ours -- and a
     * stale flag is a wrong visibility figure on the dashboard.
     *
     * This reattributes every stored mention, then rolls the change up
     * through sl_ai_answer.named_ours to sl_ai_audit.visibility, so the
     * three stay in step. It needs no API key: nothing is re-asked, only
     * re-read, which is why bin/ai-audit.php runs it before the engine
     * check.
     *
     * Idempotent -- running it twice changes nothing the second time,
     * and the counts returned are rows actually altered, so "0" is a
     * meaningful answer rather than a silent no-op.
     *
     * @return array{mentions:int,answers:int,audits:int}
     */
    public static function reclassify(): array
    {
        $touched = ['mentions' => 0, 'answers' => 0, 'audits' => 0];

        foreach (Db::rows("SELECT id, sbu_id FROM sl_ai_audit ORDER BY id") as $a) {
            $auditId = (int)$a['id'];
            $unit    = $a['sbu_id'] === null ? null : (int)$a['sbu_id'];

            // A group-wide audit (sbu_id NULL) has no single owner, so
            // every Anwar brand counts as ours in it. A unit's audit
            // counts only that unit's own brands.
            if ($unit === null) {
                $touched['mentions'] += Db::run(
                    "UPDATE sl_ai_brand_mention m
                       JOIN sl_brand b ON b.id = m.brand_id
                        SET m.is_ours = IF(b.kind = 'OWN', 1, 0)
                      WHERE m.audit_id = ?
                        AND m.is_ours <> IF(b.kind = 'OWN', 1, 0)", [$auditId]);
            } else {
                $touched['mentions'] += Db::run(
                    "UPDATE sl_ai_brand_mention m
                       JOIN sl_brand b ON b.id = m.brand_id
                        SET m.is_ours = IF(b.kind = 'OWN' AND b.sbu_id = ?, 1, 0)
                      WHERE m.audit_id = ?
                        AND m.is_ours <> IF(b.kind = 'OWN' AND b.sbu_id = ?, 1, 0)",
                    [$unit, $auditId, $unit]);
            }

            // named_ours is "did this answer name ANY Anwar brand" --
            // group-wide, not unit-scoped, and this is a decision, not
            // an accident. Cement Sheet's roofing audit had six answers
            // naming Anwar companies -- Galvanizing, Ispat, Cement --
            // and a unit-scoped definition scored every one as an
            // absence, so the unit read 0% while the group was plainly
            // on the page. The per-brand split stays visible on the
            // Competitors tab (the "you"/"Anwar Group" pills come from
            // m.is_ours, which stays unit-scoped); only the headline
            // counts the family.
            $touched['answers'] += Db::run(
                "UPDATE sl_ai_answer a
                    SET a.named_ours = EXISTS (
                          SELECT 1 FROM sl_ai_brand_mention m
                            JOIN sl_brand b ON b.id = m.brand_id
                           WHERE m.answer_id = a.id AND b.kind = 'OWN')
                  WHERE a.audit_id = ?
                    AND a.named_ours <> EXISTS (
                          SELECT 1 FROM sl_ai_brand_mention m
                            JOIN sl_brand b ON b.id = m.brand_id
                           WHERE m.answer_id = a.id AND b.kind = 'OWN')", [$auditId]);

            // The headline figures: answers naming us over answers that
            // came back at all, in both readings (see visibilityPair()).
            $vis = self::visibilityPair($auditId);

            // `<=>` rather than `<>`: visibility is NULL for an audit
            // with no answers, and `NULL <> 0.00` is NULL, not true, so
            // a plain inequality would never update such a row -- nor
            // ever stop updating one once it had a value.
            $touched['audits'] += Db::run(
                "UPDATE sl_ai_audit SET visibility = ?, visibility_unit = ?
                  WHERE id = ? AND NOT (visibility <=> ? AND visibility_unit <=> ?)",
                [$vis['group'], $vis['unit'], $auditId, $vis['group'], $vis['unit']]);
        }

        return $touched;
    }

    /**
     * Re-read answers already collected, against today's register.
     *
     * What a brand is called, and which brands exist at all, are both
     * register facts -- and they change. Adding a competitor the engines
     * kept naming, or a spelling they kept using, used to improve only
     * the NEXT audit, leaving every stored answer scored against a
     * register that no longer exists. Visibility then moved for two
     * different reasons at once and the trend could not be read.
     *
     * Re-reading costs nothing: the answers are on file and no engine is
     * asked anything. parse() writes through INSERT IGNORE on a unique
     * (answer_id, brand_id), so a second pass adds what the register can
     * now see and never doubles what it already saw.
     *
     * It cannot RETRACT a match. A brand deleted from the register
     * keeps its stored mentions, because deleting measurement evidence
     * to make a chart agree with a decision taken later is the one thing
     * this portal must never do.
     *
     * @return array{answers:int, brands_added:int, audits:int}
     */
    public static function reparse(?int $sbuId = null): array
    {
        $sql = "SELECT id, sbu_id FROM sl_ai_audit WHERE state = 'MEASURED'";
        $args = [];
        if ($sbuId !== null) { $sql .= ' AND sbu_id = ?'; $args[] = $sbuId; }

        $out = ['answers' => 0, 'brands_added' => 0, 'audits' => 0];
        $domains = self::domainIndex();

        foreach (Db::rows($sql . ' ORDER BY id', $args) as $a) {
            $auditId = (int)$a['id'];
            // The index is rebuilt per audit because competitors are
            // scoped by unit: Cement Sheet's rivals are not Polymer's.
            $brands  = self::brandIndex($a['sbu_id'] === null ? null : (int)$a['sbu_id']);
            $before  = (int)Db::one("SELECT COUNT(*) FROM sl_ai_brand_mention WHERE audit_id = ?",
                [$auditId], 0);

            foreach (Db::rows("SELECT id, body FROM sl_ai_answer
                                WHERE audit_id = ? AND ok = 1 AND body IS NOT NULL", [$auditId]) as $ans) {
                try {
                    $found = self::parse((int)$ans['id'], $auditId, (string)$ans['body'],
                        $brands, $domains);
                    Db::run("UPDATE sl_ai_answer SET named_any = ?, named_ours = ? WHERE id = ?",
                        [$found['any'] ? 1 : 0, $found['ours'] ? 1 : 0, (int)$ans['id']]);
                    $out['answers']++;
                } catch (Throwable $e) {
                    // One unreadable answer must not stop the sweep, for
                    // the same reason it must not stop an audit.
                    error_log('AiRecall::reparse answer ' . (int)$ans['id'] . ': ' . $e->getMessage());
                }
            }

            $after = (int)Db::one("SELECT COUNT(*) FROM sl_ai_brand_mention WHERE audit_id = ?",
                [$auditId], 0);
            $out['brands_added'] += max(0, $after - $before);
            $out['audits']++;
        }

        // named_ours has just been rewritten from a unit-blind parse, so
        // ownership has to be re-decided after it, never before.
        self::reclassify();
        return $out;
    }

    /**
     * One row per engine: us against the rest, per answer engine.
     *
     * "How much does OpenAI suggest us versus Gemini" is a different
     * question from the audit total, and the engines genuinely diverge
     * -- DeepSeek named Anwar Ispat in five of six rebar answers while
     * Cloudflare's Llama never did once. Divergence is a finding: it
     * says which engine's training data knows the brand, and therefore
     * where GEO effort lands first.
     *
     * `ours` is group-wide (any Anwar brand), matching the headline;
     * `ours_unit` is the audited unit's own brands alone, kept beside
     * it so the stricter figure never disappears into the kinder one.
     *
     * @return array<array{engine:string, name:string, answers:int, ours:int,
     *                     ours_unit:int, ours_rec:int, top_rival:?string, top_rival_n:int}>
     */
    public static function byEngine(int $auditId): array
    {
        $answered = [];
        foreach (Db::rows(
            "SELECT a.engine,
                    COUNT(*) AS answers,
                    SUM(a.named_ours) AS ours,
                    SUM(EXISTS (SELECT 1 FROM sl_ai_brand_mention m
                                 WHERE m.answer_id = a.id AND m.is_ours = 1)) AS ours_unit,
                    SUM(EXISTS (SELECT 1 FROM sl_ai_brand_mention m
                                  JOIN sl_brand b ON b.id = m.brand_id
                                 WHERE m.answer_id = a.id AND b.kind = 'OWN'
                                   AND m.stance = 'RECOMMENDED')) AS ours_rec
               FROM sl_ai_answer a
              WHERE a.audit_id = ? AND a.ok = 1
              GROUP BY a.engine", [$auditId]) as $r) {
            $answered[(string)$r['engine']] = $r;
        }

        // EVERY engine on file is a row, answered or not. "Why is this
        // only DeepSeek?" is a question the table itself has to answer:
        // an engine with no key, a spent quota, or no answers in this
        // audit says so in its own row instead of silently not existing.
        $out = [];
        foreach (AiEngine::all() as $e) {
            $code = (string)$e['code'];
            $r = $answered[$code] ?? null;
            $note = '';
            if ($r === null) {
                $hasKey = AiEngine::key($e) !== null;
                $err = trim((string)$e['last_error']);
                if ((string)$e['status'] !== 'ACTIVE' || !$hasKey) {
                    $note = 'No API key — add one on Setup to include this engine.';
                } elseif ($err !== '' && self::isQuotaError($err)) {
                    $note = 'Out of quota or credit — it rejoins once the free quota resets '
                          . 'or the account is topped up.';
                } else {
                    $note = 'Connected, but gave no usable answer in this audit.';
                }
            }
            $out[] = [
                'engine'      => $code,
                'name'        => (string)$e['name'],
                'answers'     => (int)($r['answers'] ?? 0),
                'ours'        => (int)($r['ours'] ?? 0),
                'ours_unit'   => (int)($r['ours_unit'] ?? 0),
                'ours_rec'    => (int)($r['ours_rec'] ?? 0),
                'top_rival'   => null,
                'top_rival_n' => 0,
                'note'        => $note,
            ];
        }

        foreach ($out as $i => $r) {
            if ($r['answers'] === 0) continue;
            $top = Db::row(
                "SELECT m.brand_name, COUNT(DISTINCT m.answer_id) n
                   FROM sl_ai_brand_mention m
                   JOIN sl_ai_answer a ON a.id = m.answer_id
                   JOIN sl_brand b ON b.id = m.brand_id
                  WHERE m.audit_id = ? AND a.engine = ? AND b.kind = 'COMPETITOR'
                  GROUP BY m.brand_id, m.brand_name
                  ORDER BY n DESC LIMIT 1", [$auditId, (string)$r['engine']]);
            $out[$i]['top_rival']   = $top['brand_name'] ?? null;
            $out[$i]['top_rival_n'] = (int)($top['n'] ?? 0);
        }

        // Engines that answered first, then the absent ones in a stable
        // order, so the table reads results-then-reasons.
        usort($out, static fn($a, $b) => [$b['answers'] > 0, $a['name']] <=> [$a['answers'] > 0, $b['name']]);
        return $out;
    }

    /** Brands named in one answer. */
    public static function answerBrands(int $answerId): array
    {
        return Db::rows("SELECT * FROM sl_ai_brand_mention WHERE answer_id = ? ORDER BY rank_pos",
            [$answerId]);
    }

    /**
     * What to do about it.
     *
     * Derived, not written: each action points at a specific gap the
     * audit found, with the number behind it, so it can be argued with.
     */
    public static function actions(int $auditId, int $limit = 25): array
    {
        $out = [];

        // Domains quoted for rivals and never for us.
        foreach (Db::rows(
            "SELECT c.domain, COUNT(*) cited,
                    GROUP_CONCAT(DISTINCT b.name ORDER BY b.name SEPARATOR ', ') rivals
               FROM sl_ai_citation c
               LEFT JOIN sl_brand b ON b.id = c.brand_id
              WHERE c.audit_id = ? AND c.owner <> 'OURS'
              GROUP BY c.domain
             HAVING cited >= 2
              ORDER BY cited DESC LIMIT 12", [$auditId]) as $d) {
            $out[] = [
                'priority' => (int)$d['cited'] >= 8 ? 'High' : ((int)$d['cited'] >= 4 ? 'Medium' : 'Low'),
                'title' => 'Get listed on ' . $d['domain'],
                'why'   => sprintf('Quoted in %d answer(s)%s, never yours.', (int)$d['cited'],
                            $d['rivals'] ? ' naming ' . $d['rivals'] : ''),
                'team'  => 'PR', 'effort' => '1–2 weeks',
            ];
        }

        // Questions where the engines recommended nobody we track.
        $none = (int)Db::one("SELECT COUNT(*) FROM sl_ai_answer
                               WHERE audit_id = ? AND ok = 1 AND named_any = 0", [$auditId], 0);
        if ($none > 0) {
            $out[] = ['priority' => 'High',
                'title' => 'Answer the questions where no company is recommended',
                'why'   => sprintf('%d answer(s) named none of the companies tracked — an open '
                                 . 'field rather than a loss.', $none),
                'team'  => 'Content team', 'effort' => '1–2 weeks'];
        }

        // Named but never recommended.
        $weak = Db::row("SELECT COUNT(*) named, SUM(stance='RECOMMENDED') rec
                           FROM sl_ai_brand_mention WHERE audit_id = ? AND is_ours = 1", [$auditId]);
        if ((int)($weak['named'] ?? 0) > 0 && (int)($weak['rec'] ?? 0) === 0) {
            $out[] = ['priority' => 'High',
                'title' => 'We are listed but never recommended',
                'why'   => sprintf('Named in %d answer(s) and recommended in none. Being in the '
                                 . 'table is not being the choice.', (int)$weak['named']),
                'team'  => 'Content team', 'effort' => '2–4 weeks'];
        }

        usort($out, static fn($a, $b) =>
            ['High' => 0, 'Medium' => 1, 'Low' => 2][$a['priority']] <=>
            ['High' => 0, 'Medium' => 1, 'Low' => 2][$b['priority']]);
        return array_slice($out, 0, $limit);
    }

    /**
     * Headline figures for the Visibility screen.
     *
     * "OURS" IS THE BRAND SET, NOT THE BEST BRAND
     * -------------------------------------------
     * This used to take the first is_ours row off the leaderboard --
     * which is sorted by answers_named -- and call that figure "Our
     * visibility". A unit has several own brands, so that reported
     * whichever one happened to score highest, as though it were the
     * unit's.
     *
     * On A1 Polymer's audit it was worse than imprecise. A1 Polymer was
     * never named; Anwar Ispat was, twice, because it competes in one
     * of Polymer's markets. So the Polymer screen's headline read 7.7%
     * and that 7.7% was Anwar Ispat's -- another unit's brand, in the
     * one number a reader takes away.
     *
     * It also disagreed with the Audits screen, which plots the stored
     * audit figure: 11.54% against 7.7% for the same audit, both
     * labelled visibility. Two numbers for one word is the specific
     * failure this codebase treats as worse than showing neither.
     *
     * Visibility now comes back in both readings: `visibility` is the
     * share of answers that named ANY Anwar brand -- the definition the
     * stored trend line has always plotted -- and `visibility_unit` is
     * the share naming the audited unit's own brands alone, which is
     * what a unit's screen must lead with. The stance counts are summed
     * across our brands rather than taken from one of them.
     *
     * `rank` stays our best-placed brand's standing, which is what a
     * rank can mean for a set, and `top_brand` names it so the screen
     * can say which brand that is instead of implying it is all of us.
     */
    public static function summary(int $auditId): array
    {
        $a = Db::row("SELECT * FROM sl_ai_audit WHERE id = ?", [$auditId]) ?: [];
        $board = self::leaderboard($auditId);

        $best = null; $rank = 0;
        $recommended = 0; $listed = 0; $warned = 0;
        foreach ($board as $i => $r) {
            if ((int)$r['is_ours'] !== 1) continue;
            if ($best === null) { $best = $r; $rank = $i + 1; }
            $recommended += (int)$r['recommended'];
            $listed      += (int)$r['listed'];
            $warned      += (int)$r['warned'];
        }

        // The audit's own figures: answers naming us over answers that
        // came back at all, in both readings. Recomputed rather than
        // read off sl_ai_audit so they are still right for an audit
        // written before the columns existed, and for one still running.
        $v = self::visibilityPair($auditId);
        $visibility     = $v['group'] === null ? 0.0 : round($v['group'], 1);
        $visibilityUnit = $v['unit']  === null ? 0.0 : round($v['unit'], 1);
        $named     = $v['ours'];
        $namedUnit = $v['ours_unit'];

        // Win rate: of the answers that named THIS unit, how many
        // recommended it. Both sides unit-scoped -- the wins were always
        // counted on is_ours mentions, so dividing them by the group's
        // named count understated every unit that shares a page with a
        // sister brand.
        $won = (int)Db::one("SELECT COUNT(DISTINCT m.answer_id)
                               FROM sl_ai_brand_mention m
                              WHERE m.audit_id = ? AND m.is_ours = 1
                                AND m.stance = 'RECOMMENDED'", [$auditId], 0);

        $cit = Db::row("SELECT COUNT(*) total, SUM(owner='OURS') ours
                          FROM sl_ai_citation WHERE audit_id = ?", [$auditId]) ?: [];

        return [
            'audit'       => $a,
            'visibility'  => $visibility,       // any Anwar brand (group)
            'visibility_unit' => $visibilityUnit, // this unit's brands only
            'answers'     => $v['total'],
            'named'       => $named,
            'named_unit'  => $namedUnit,
            'rank'        => $rank,
            'brands'      => count($board),
            'top_brand'   => $best['brand_name'] ?? null,
            'recommended' => $recommended,
            'listed'      => $listed,
            'warned'      => $warned,
            'avg_pos'     => $best['avg_position'] ?? null,
            'win_rate'    => $namedUnit > 0 ? round(100 * $won / $namedUnit, 1) : 0.0,
            'leader'      => $board[0] ?? null,
            'cit_total'   => (int)($cit['total'] ?? 0),
            'cit_ours'    => (int)($cit['ours'] ?? 0),
            'cit_share'   => (int)($cit['total'] ?? 0) > 0
                             ? round(100 * (int)$cit['ours'] / (int)$cit['total'], 1) : 0.0,
        ];
    }
}
