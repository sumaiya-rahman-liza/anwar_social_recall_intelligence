<?php
declare(strict_types=1);

/**
 * Competitors the market names that our register does not.
 *
 * The brand register came from a spreadsheet somebody wrote. The
 * answer engines, the press feed and YouTube name whoever is actually
 * in the market — and the first live audit immediately produced
 * Bengal Plastic, Partex, Aftab, PHP and Eastern Steel, none of which
 * are in the register. Every one of those is a competitor nobody is
 * measuring.
 *
 * So this reads back over the evidence already collected and proposes
 * additions. It is deliberately a PROPOSAL and not an insertion: a
 * register that grows by itself, from text a machine wrote, would
 * fill up with misread fragments and nobody would trust it again.
 * Somebody confirms each one.
 *
 * HOW A CANDIDATE IS FOUND
 * ------------------------
 * Not by asking an engine "who are the competitors" -- that invents
 * plausible companies. Instead the ANSWERS WE ALREADY HAVE are mined
 * for the shapes a brand name takes in this market:
 *
 *   **Bold text**            the engines bold brand names when listing
 *   Capitalised runs         "Bengal Plastic", "Eastern Steel"
 *   followed by a marker     Group, Ltd, Industries, Cement, Steel
 *
 * Then everything already known is subtracted, generic phrases are
 * dropped, and what survives is ranked by how often it appeared.
 */
final class CompetitorDiscovery
{
    /**
     * Acronyms that are materials, standards or grades, not companies.
     *
     * The first run of this returned OPC, PPC, PVC, CPVC, HDPE, TMT,
     * SWR and PUF at the top of the list. Every one is a material or a
     * standard that appears in almost every answer, and proposing them
     * as competitors would bury the real finds -- PHP, RSRM, Bengal
     * Plastic -- under rubbish and teach the reader to ignore the
     * screen. An acronym has to not be one of these to be a candidate.
     */
    private const MATERIAL_ACRONYMS = [
        'opc', 'ppc', 'pcc', 'pvc', 'upvc', 'cpvc', 'ppr', 'hdpe', 'ldpe', 'swr', 'puf',
        'tmt', 'ms', 'gi', 'ci', 'ss', 'mpa', 'psi', 'astm', 'bsti', 'iso', 'bds', 'bss',
        'dwr', 'rcc', 'pet', 'abs', 'uv', 'bd', 'bdt', 'usd', 'sqft', 'kg', 'mm', 'cm',
        'dse', 'cse', 'vat', 'nid', 'ceo', 'faq', 'api', 'pdf', 'bmd',
    ];

    /** Words that look like a brand but are not one. */
    private const NOT_BRANDS = [
        'bangladesh', 'dhaka', 'chittagong', 'chattogram', 'sylhet', 'khulna', 'rajshahi',
        'the best', 'best choice', 'top brands', 'key points', 'quick comparison',
        'practical tips', 'bottom line', 'my recommendation', 'for a residential',
        'important note', 'what works', 'note that', 'in summary', 'final answer',
        'price range', 'quality control', 'portland cement', 'portland composite',
        'ordinary portland', 'fiber cement', 'fibre cement', 'cement sheet',
        'roofing sheet', 'water tank', 'building material', 'construction material',
        'tmt bar', 'mild steel', 'stainless steel', 'galvanised iron', 'galvanized iron',
        'south korea', 'united states', 'middle east', 'bsti', 'astm', 'iso', 'buet',
    ];

    /**
     * Mine everything collected for company names we do not track.
     *
     * @return array<int, array{name:string, hits:int, sources:string, example:string}>
     */
    public static function candidates(?int $sbuId = null, int $limit = 40): array
    {
        $known = self::knownNames();
        $tally = [];

        $note = static function (string $name, string $source, string $example) use (&$tally, $known): void {
            $clean = self::tidy($name);
            if ($clean === '') return;
            $key = mb_strtolower($clean);
            if (isset($known[$key])) return;
            foreach ($known as $k => $_) {
                // "Akij Pipes" when "Akij" is already tracked.
                if (str_contains($key, $k) || str_contains($k, $key)) return;
            }
            $tally[$key] ??= ['name' => $clean, 'hits' => 0, 'src' => [], 'example' => ''];
            $tally[$key]['hits']++;
            $tally[$key]['src'][$source] = true;
            if ($tally[$key]['example'] === '') $tally[$key]['example'] = mb_substr($example, 0, 220);
        };

        // ---- AI answers: the richest source ----
        $sql = "SELECT a.body FROM sl_ai_answer a
                  JOIN sl_ai_audit au ON au.id = a.audit_id
                 WHERE a.ok = 1 AND a.body IS NOT NULL";
        $args = [];
        if ($sbuId !== null) { $sql .= ' AND (au.sbu_id IS NULL OR au.sbu_id = ?)'; $args[] = $sbuId; }
        foreach (Db::rows($sql . ' ORDER BY a.id DESC LIMIT 400', $args) as $row) {
            foreach (self::fromText((string)$row['body']) as $n) {
                $note($n, 'AI answers', (string)$row['body']);
            }
        }

        // ---- press headlines ----
        foreach (Db::rows("SELECT headline FROM sl_media_story WHERE is_seeded = 0 LIMIT 600") as $row) {
            foreach (self::fromText((string)$row['headline']) as $n) {
                $note($n, 'Press', (string)$row['headline']);
            }
        }

        $out = [];
        foreach ($tally as $t) {
            // Once is noise; twice is a pattern.
            if ($t['hits'] < 2) continue;
            $out[] = ['name' => $t['name'], 'hits' => $t['hits'],
                      'sources' => implode(', ', array_keys($t['src'])), 'example' => $t['example']];
        }
        usort($out, static fn($a, $b) => $b['hits'] <=> $a['hits']);
        return array_slice($out, 0, $limit);
    }

    /** Candidate names inside one piece of text. */
    public static function fromText(string $text): array
    {
        $found = [];

        // 1. **Bolded** -- how the engines mark a brand in a list.
        if (preg_match_all('/\*\*([^*\n]{3,48})\*\*/u', $text, $m)) {
            foreach ($m[1] as $x) $found[] = $x;
        }

        // 2. Capitalised run followed by an industry marker.
        if (preg_match_all(
            '/\b((?:[A-Z][A-Za-z0-9&.\-]{1,18}\s+){0,3}[A-Z][A-Za-z0-9&.\-]{1,18})\s+'
          . '(Group|Ltd\.?|Limited|PLC|Industries|Cement|Steel|Polymer|Plastics?|Pipes?|Ispat)\b/u',
            $text, $m2)) {
            foreach ($m2[0] as $x) $found[] = $x;
        }

        // 3. All-caps acronyms, 3-5 letters: PHP, AKS, NPOLY.
        if (preg_match_all('/\b([A-Z]{3,5})\b/u', $text, $m3)) {
            foreach ($m3[1] as $x) $found[] = $x;
        }

        return $found;
    }

    /** Strip decoration, reject what is plainly not a company. */
    private static function tidy(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? '');
        $s = trim($s, " \t\n\r*_–—-:•.,()[]\"'");
        // Drop a trailing parenthetical: "RFL (Rangpur Foundry)".
        $s = trim(preg_replace('/\s*[\(\[][^)\]]*[\)\]]\s*$/u', '', $s) ?? $s);

        if (mb_strlen($s) < 3 || mb_strlen($s) > 48) return '';
        // Must start with a letter and contain one.
        if (!preg_match('/^[A-Za-z]/u', $s) || !preg_match('/[A-Za-z]{2}/u', $s)) return '';
        // A sentence, not a name.
        if (str_word_count($s) > 5) return '';
        if (preg_match('/[:;!?]|\b(is|are|the|and|for|with|you|your|this|that|most|best|which|'
                     . 'use|used|good|better|price|quality|available)\b/iu', $s)) return '';

        $low = mb_strtolower($s);

        // A material or standard, not a company.
        if (in_array($low, self::MATERIAL_ACRONYMS, true)) return '';

        // Prose the engines use to introduce a list. These arrive
        // **bolded**, which is exactly how brand names arrive, so the
        // bold rule alone cannot tell them apart.
        //
        // A plain first-word lookup rather than one long alternation:
        // the concatenated regex this replaced silently matched
        // nothing in context while testing fine in isolation, and an
        // explicit list is both obvious and impossible to get subtly
        // wrong.
        static $proseStarts = [
            'practical', 'important', 'note', 'notes', 'why', 'how', 'what', 'brand',
            'brands', 'option', 'options', 'summary', 'recommendation', 'recommendations',
            'advice', 'tip', 'tips', 'comparison', 'conclusion', 'verdict', 'caution',
            'warning', 'budget', 'durability', 'availability', 'maintenance', 'cost',
            'pros', 'cons', 'overall', 'example', 'examples', 'step', 'steps',
        ];
        $first = mb_strtolower((string)(preg_split('/\s+/u', $low)[0] ?? ''));
        if (in_array($first, $proseStarts, true)) return '';

        foreach (self::NOT_BRANDS as $bad) {
            if ($low === $bad || str_contains($low, $bad)) return '';
        }
        return $s;
    }

    /** Everything already in the register, lowercased, with aliases. */
    private static function knownNames(): array
    {
        $out = [];
        foreach (Db::rows("SELECT name, company FROM sl_brand WHERE status='ACTIVE'") as $b) {
            foreach (AiRecall::aliasesFor((string)$b['name'], (string)$b['company']) as $a) {
                $out[mb_strtolower($a)] = true;
            }
        }
        return $out;
    }

    /**
     * Accept a candidate into the register.
     *
     * Added as a COMPETITOR with tier UNCLASSIFIED and a note saying
     * where it came from, in keeping with the workbook's own rule:
     * do not classify until the market confirms.
     */
    public static function accept(string $name, array $marketIds, string $source = ''): array
    {
        $name = trim($name);
        if ($name === '') return ['ok' => false, 'error' => 'No name.'];

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-',
            mb_strtolower($name)) ?? '', '-');
        if ($slug === '') return ['ok' => false, 'error' => 'Could not make a slug from that name.'];

        if (Db::one("SELECT id FROM sl_brand WHERE slug = ?", [$slug])) {
            return ['ok' => false, 'error' => 'That brand is already in the register.'];
        }

        Db::run("INSERT INTO sl_brand (kind, slug, name, company, tier, notes)
                 VALUES ('COMPETITOR', ?, ?, '', 'UNCLASSIFIED', ?)",
            [$slug, mb_substr($name, 0, 120),
             mb_substr('Discovered from ' . ($source ?: 'collected evidence')
                     . ' on ' . date('j M Y') . '. Confirm the legal entity before anyone '
                     . 'searches for its accounts.', 0, 600)]);
        $brandId = (int)Db::pdo()->lastInsertId();

        foreach ($marketIds as $mid) {
            Db::run("INSERT IGNORE INTO sl_brand_market (brand_id, market_id) VALUES (?,?)",
                [$brandId, (int)$mid]);
        }

        // Give it the same empty channel worklist every brand gets.
        Db::run("INSERT IGNORE INTO sl_channel (brand_id, platform, access)
                 SELECT ?, p.code, 'UNRESOLVED' FROM sl_platform p
                  WHERE p.code IN ('FACEBOOK','YOUTUBE','INSTAGRAM','TIKTOK')", [$brandId]);
        Db::run("INSERT IGNORE INTO sl_keyword (brand_id, term, lang, priority) VALUES (?,?,'en',5)",
            [$brandId, mb_substr($name, 0, 160)]);

        return ['ok' => true, 'brand_id' => $brandId, 'error' => ''];
    }
}
