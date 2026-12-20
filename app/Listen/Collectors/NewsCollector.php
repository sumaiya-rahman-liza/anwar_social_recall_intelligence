<?php
declare(strict_types=1);

/**
 * Press and online coverage, from Google News RSS.
 *
 * WHY THIS ONE NEEDS NO KEY AND NO APPROVAL
 * -----------------------------------------
 * `news.google.com/rss/search?q=...` is a published RSS feed. Reading
 * a feed that a publisher deliberately offers is not scraping, needs
 * no credential, has no quota to exhaust, and breaches nothing. It is
 * the cheapest real evidence in the whole portal: every item arrives
 * with a headline, a timestamp, the outlet's name and a URL that
 * opens the actual article.
 *
 * It covers Bangladeshi outlets well -- The Daily Star, Prothom Alo,
 * The Business Standard, bdnews24, The Financial Express all syndicate
 * into it -- which is exactly the trade press that moves dealers.
 *
 * WHAT IT IS NOT
 * --------------
 * Not social. A newspaper story is not a mention in a contractor
 * group and must not be averaged with one, which is why these rows go
 * to sl_media_story rather than into sl_mention. The Media screen
 * reads them; share of voice does not.
 *
 * ON THE LINKS
 * ------------
 * Google News gives a redirecting news.google.com URL rather than the
 * publisher's own. It resolves in a browser, so it is honest evidence
 * -- but the outlet name is parsed out of the item so the table can
 * say who published it without following anything.
 */
final class NewsCollector extends Collector
{
    private const FEED = 'https://news.google.com/rss/search';

    public function platform(): string { return 'WEB'; }

    public function ready(): bool { return Env::bool('NEWS_ENABLED', true); }

    public function blockedReason(): string
    {
        return $this->ready() ? ''
            : 'Press monitoring is switched off (NEWS_ENABLED=false in .env). It needs no API key '
            . 'and no approval -- it reads a public RSS feed -- so there is rarely a reason to '
            . 'leave it off.';
    }

    public function collect(array $channel, int $days = 30): array
    {
        return ['ok' => false, 'items' => 0, 'error' => 'Use sweep().'];
    }

    /**
     * Search the feed for each tracked brand.
     *
     * @return array{ok:bool, terms:int, stories:int, errors:string[]}
     */
    public function sweep(?int $sbuId = null, int $maxTerms = 20, int $days = 30): array
    {
        $out = ['ok' => true, 'terms' => 0, 'stories' => 0, 'errors' => []];
        if (!$this->ready()) {
            return ['ok' => false, 'terms' => 0, 'stories' => 0, 'errors' => [$this->blockedReason()]];
        }

        $sql = "SELECT b.id, b.name, b.company, b.kind, b.sbu_id FROM sl_brand b WHERE b.status='ACTIVE'";
        $args = [];
        if ($sbuId !== null) {
            $sql .= " AND (b.sbu_id = ? OR EXISTS (
                        SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
            $args[] = $sbuId; $args[] = $sbuId;
        }
        // Our own brands first -- press about us matters more than
        // press about a competitor, and the loop may be cut short.
        $sql .= " ORDER BY FIELD(b.kind,'OWN','COMPETITOR'), b.name LIMIT " . max(1, $maxTerms);

        foreach (Db::rows($sql, $args) as $b) {
            $logId = $this->logStart(null);
            try {
                $n = $this->searchBrand((string)$b['name'], (string)$b['company'], (int)$b['id'], $days);
                $out['stories'] += $n;
                $out['terms']++;
                $this->logEnd($logId, true, $n);
            } catch (Throwable $e) {
                $out['errors'][] = $b['name'] . ': ' . $e->getMessage();
                $this->logEnd($logId, false, 0, $e->getMessage());
            }
        }
        return $out;
    }

    /**
     * One brand's coverage.
     *
     * Takes the legal entity as well as the brand name, because for the
     * names that are ordinary English words the entity is the only thing
     * that identifies the company. isRelevant()'s own note said as much:
     * searching "Smart" and filtering afterwards is a losing game, and
     * where the register has "Smart Pipes Ltd" we should be asking about
     * that instead. Blank company falls back to the brand name, which is
     * the case for the thirteen competitors Sales has yet to confirm.
     */
    public function searchBrand(string $brand, string $company, int $brandId, int $days = 30): int
    {
        // Bangladesh is REQUIRED, not one option among several.
        //
        // This was `"brand" (Bangladesh OR cement OR steel OR ...)`, and
        // the OR is what let the rest of the world in: a headline
        // carrying the brand word and "construction" satisfied the
        // clause without ever mentioning Bangladesh. A1 Polymer's press
        // screen ended up holding a $345M Texas nuclear build, a Hong
        // Kong smart-construction briefing and a Gyeonggi school-safety
        // procurement -- none of them about a Bangladeshi pipe market,
        // all of them indistinguishable from real coverage in a table.
        //
        // hl/gl/ceid below localise Google's ranking; they do not
        // restrict the result set, so the restriction has to be in the
        // query itself.
        // For an ambiguous name, ask about the company instead of the
        // word. "Smart" returns government IT policy and Korean school
        // equipment; "Smart Pipes Ltd" returns the pipe maker.
        $term = $brand;
        $company = trim($company);
        if ($company !== '' && self::isAmbiguousName($brand)) $term = $company;

        // ONE QUERY, AND IT KEEPS THE COUNTRY ON IT.
        //
        // A fallback to a bare `"term"` when the Bangladesh query came
        // back empty undid the whole point: the brands that return
        // nothing domestically are precisely the ones whose names are
        // common words, so the fallback fired exactly where it did the
        // most damage and refilled the screen with foreign coverage.
        // An empty result for a brand is the honest answer -- that brand
        // was not in the Bangladeshi press this period.
        return $this->searchQuery('"' . $term . '" Bangladesh', $brand, $brandId, $days, $company);
    }

    /**
     * One query against the feed.
     *
     * The Bangladesh-pinned query still finds "BSRM okays 55pc cash
     * dividend", which never names the country, because Google ranks on
     * the whole article rather than the headline alone. Domesticity is
     * then confirmed per item by isRelevant(), which reads the outlet.
     */
    private function searchQuery(string $q, string $brand, int $brandId, int $days,
                                 string $company = ''): int
    {
        $url = Http::url(self::FEED, ['q' => $q, 'hl' => 'en-BD', 'gl' => 'BD', 'ceid' => 'BD:en']);
        $r = Http::get($url, ['Accept: application/rss+xml, application/xml, text/xml']);
        $this->apiCalls++;

        if ($r['status'] !== 200 || $r['body'] === '') {
            throw new RuntimeException($r['error'] ?: "feed HTTP {$r['status']}");
        }

        // libxml, with entity loading left off. An RSS feed is
        // third-party XML, and parsing third-party XML with external
        // entities enabled is how XXE happens.
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($r['body'], 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false || !isset($xml->channel->item)) return 0;

        $cutoff = strtotime("-$days days");
        $n = 0;

        foreach ($xml->channel->item as $item) {
            $title = trim((string)$item->title);
            $link  = trim((string)$item->link);
            $when  = strtotime((string)$item->pubDate);
            if ($title === '' || $link === '' || !$when || $when < $cutoff) continue;

            // Google formats the title as "Headline - Outlet Name".
            //
            // The suffix was only stripped when <source> was ABSENT, and
            // it almost never is -- so nearly every stored headline kept
            // "- New Age BD" or "- The Business Standard" on the end.
            // That is not cosmetic: isRelevant() then reads the outlet
            // name as part of the story, and "New Age BD" satisfies the
            // Bangladesh test on `bd\b` no matter what the headline is
            // about. "RFL launches eco-friendly kitchen sink - New Age
            // BD" passed as domestic pipe-market coverage on the strength
            // of the two letters at the end of the outlet's name.
            //
            // So take the outlet from <source> when it is there, and
            // strip the suffix either way.
            $outlet = trim((string)($item->source ?? ''));
            if (preg_match('/^(.*?)\s+[-–—]\s+([^-–—]{2,60})$/u', $title, $mm)) {
                $tail = trim($mm[2]);
                // Only a genuine outlet suffix, not a hyphenated headline:
                // it has to be what <source> said, or there has to be no
                // <source> to contradict it.
                if ($outlet === '' || mb_strtolower($tail) === mb_strtolower($outlet)) {
                    $title = trim($mm[1]);
                    if ($outlet === '') $outlet = $tail;
                }
            }
            if ($outlet === '') $outlet = 'Unknown outlet';
            if ($title === '') continue;

            if (!self::isRelevant($title, $brand, $outlet, $company)) continue;

            $outletId = $this->outlet($outlet);
            Db::run(
                "INSERT INTO sl_media_story (outlet_id, brand_id, headline, url, published_at, sentiment, is_seeded)
                 VALUES (?,?,?,?,?,?,0)
                 ON DUPLICATE KEY UPDATE headline = VALUES(headline), sentiment = VALUES(sentiment)",
                [$outletId, $brandId, mb_substr($title, 0, 400), mb_substr($link, 0, 600),
                 date('Y-m-d H:i:s', $when), self::toneOf($title)]);
            $n++;
        }
        return $n;
    }

    /**
     * Is this headline really about this company?
     *
     * Three gates, each put here because the naive version shipped a
     * false positive that a reader would have spotted instantly:
     *
     *  1. WORD BOUNDARY, not substring. `stripos($title, 'Smart')`
     *     matched "Kenya eyes green finance to boost climate-SMART
     *     construction" and filed a Kenyan story as coverage of a
     *     Bangladeshi pipe brand. Short brand names -- Smart, Crown,
     *     Fresh, Lira, Scan, Aman, Tiger -- are ordinary English words
     *     and must match as whole words.
     *
     *  2. SPORT AND LISTINGS ARE NOT TRADE PRESS. Several of these
     *     companies sponsor cricket teams, so the feed returns
     *     "Acme vs Seven Rings Cement Cricket Prediction". The brand
     *     genuinely is in the headline; the story is still not
     *     industry news.
     *
     *  3. IT HAS TO BE ABOUT THE INDUSTRY OR ABOUT BANGLADESH. A
     *     company name alone is not enough context, so the headline
     *     must also carry a trade or business word, or name the
     *     country, or come from a recognisably Bangladeshi outlet.
     *
     * Erring toward rejection is deliberate. A missed story is a gap
     * somebody fills by reading the paper; a cricket fixture in the
     * competitive-intelligence feed is a reason to stop trusting the
     * whole screen.
     */
    public static function isRelevant(string $title, string $brand, string $outlet = '',
                                      string $company = ''): bool
    {
        $t = mb_strtolower($title);
        $b = mb_strtolower(trim($brand));
        if ($b === '') return false;

        // The legal entity settles it on its own.
        //
        // "PHP" needs an industry word to be believed, because it is a
        // programming language. "PHP Group" needs nothing -- a headline
        // naming the registered company is about the company, and
        // demanding "roofing" as well threw away the real coverage along
        // with the CVE reports. Checked before the ambiguity rule so the
        // entity can clear it.
        $co = mb_strtolower(trim($company));
        $entityNamed = $co !== '' && mb_strlen($co) >= 6 && str_contains($t, $co);

        // 1. whole-word match on the brand.
        //
        // A hyphen counts as part of the word, not as a boundary.
        // Without that, "climate-smart construction" matched the pipe
        // brand "Smart" and filed a Kenyan climate-finance story as
        // Bangladeshi competitor coverage. A hyphenated compound is one
        // word to a reader, so it has to be one word here too.
        $edge = '[\p{L}\p{N}\-\x{2010}-\x{2015}]';
        $pat = '/(?<!' . $edge . ')' . preg_quote($b, '/') . '(?!' . $edge . ')/u';
        if (!preg_match($pat, $t)) return false;

        // 2. obvious non-trade contexts
        if (preg_match('/\b(cricket|football|match prediction|vs\.?\s|fixture|tournament|'
                     . 'premier league|dream11|fantasy|horoscope|lottery|betting|highlights)\b/u', $t)) {
            return false;
        }

        // 3. industry, business or country context
        $industry = 'cement|steel|rod|rebar|construction|concrete|clinker|roofing|sheet|pipe|pvc|'
                  . 'polymer|building material|infrastructure|plant|factory|mill|ispat|sanitary';
        $business = 'dividend|share|profit|revenue|turnover|credit rating|loan|ipo|agm|bourse|'
                  . 'stock|export|import|tax|vat|acquisition|merger|board|brand award|award|'
                  . 'expansion|investment|capacity|default|fine|court|hc |high court';
        $country  = 'bangladesh|dhaka|chattogram|chittagong|sylhet|khulna|rajshahi|bd\b|bangladeshi';

        // 4. Brands whose name is an ordinary English word need more.
        //
        // "Smart" kept matching "Smart Bangladesh" (a government
        // programme) and "Smart Construction" (a Hong Kong story):
        // whole-word, and with both country and industry context, yet
        // nothing to do with the pipe brand. For these names the
        // country or a business word is not enough â€” the headline has
        // to be about the industry itself.
        //
        // Every name on this list is also one of the competitors the
        // brand register flags as having no confirmed legal entity.
        // Where the register DOES carry an entity, searchBrand() now
        // queries that instead, which is the real fix; this stays as the
        // guard for the ones still unconfirmed.
        if (!$entityNamed && self::isAmbiguousName($brand)
            && !preg_match('/' . $industry . '/u', $t)) {
            return false;
        }

        // 5. It has to be Bangladesh.
        //
        // The three tests below used to be alternatives -- industry OR
        // business OR country -- so a foreign story about the right
        // industry passed on the industry test alone. This portal
        // reports a Bangladeshi market to a Bangladeshi marketing
        // department; coverage from anywhere else is noise no matter how
        // on-topic it reads.
        //
        // Bangladesh is established either by the headline saying so or
        // by the story coming from a Bangladeshi outlet, which is itself
        // the claim that it is domestic news.
        $o = mb_strtolower($outlet);
        $bdOutlet = (bool)preg_match('/bangladesh|dhaka|prothom|daily star|bdnews|new age|financial express|'
                                   . 'business standard|tribune|new nation|observer|samakal|ittefaq|jugantor|'
                                   . 'bss|bangla|risingbd|dhakapost|jagonews|somoy|channel i|independent bd/u', $o);
        $bdHeadline = (bool)preg_match('/' . $country . '/u', $t);
        if (!$bdOutlet && !$bdHeadline) return false;

        // 6. And a named foreign place overrides a Bangladeshi outlet.
        //
        // Bangladeshi papers carry world news. "Hong Kong and Guangdong
        // Expand Collaboration on Smart Construction" is a real headline
        // that cleared every test above on the industry word alone.
        if (preg_match('/\b(texas|california|florida|hong kong|guangdong|gyeonggi|seoul|korea|'
                     . 'japan|china\b|vietnam|thailand|indonesia|malaysia|singapore|pakistan|'
                     . 'sri lanka|nepal|myanmar|kenya|nigeria|egypt|turkey|russia|ukraine|'
                     . 'australia|canada|brazil|mexico|europe|eu\b|uk\b|britain|london|'
                     . 'new york|dubai|saudi|qatar|uae)\b/u', $t)
            && !$bdHeadline) {
            return false;
        }

        if (preg_match('/' . $industry . '/u', $t)) return true;
        if (preg_match('/' . $business . '/u', $t)) return true;

        // Domestic, names the brand, and carries no industry or business
        // word: kept only when the headline itself places it in
        // Bangladesh, so an outlet's world-news page cannot sneak in.
        return $bdHeadline;
    }

    /**
     * Is this brand name an ordinary English word?
     *
     * Shared by the query builder and the relevance gate so the two
     * cannot disagree about which names need special handling.
     */
    public static function isAmbiguousName(string $brand): bool
    {
        static $ambiguous = [
            // ordinary English words
            'smart', 'crown', 'fresh', 'aman', 'tiger', 'lira', 'scan',
            'premier', 'diamond', 'woodland', 'import',
            // PLACE NAMES, which are worse than common words because the
            // country test cannot catch them -- they ARE Bangladesh.
            // Shyamoli is a Dhaka neighbourhood, so Cement Sheet's press
            // screen filled with "Bus catches fire in Dhaka's Shyamoli",
            // "Pvt car driver detained with four crude bombs in Dhaka's
            // Shyamoli" and two more of the same: domestic, correctly
            // brand-matched, from real papers, and nothing whatever to do
            // with roofing sheet. Madina and Mirpur collide the same way.
            'shyamoli', 'shymoli', 'madina', 'mirpur', 'hatim', 'matador',
            // And an initialism that belongs to something far more
            // newsworthy than a roofing company. PHP Group is a real
            // Chattogram conglomerate, but "PHP" is a programming
            // language, so a week when a CVE lands fills Cement Sheet's
            // press with "Bangladesh Bank website still offline over
            // global PHP security flaw" -- domestic, correctly matched,
            // from Prothom Alo and Bonik Barta, and about web servers.
            'php',
        ];
        return in_array(mb_strtolower(trim($brand)), $ambiguous, true);
    }

    /** Find or create the outlet. */
    private function outlet(string $name): int
    {
        $name = mb_substr($name, 0, 160);
        $id = Db::one("SELECT id FROM sl_media_outlet WHERE name = ?", [$name]);
        if ($id !== null && $id !== false) return (int)$id;

        $kind = match (true) {
            (bool)preg_match('/\bTV\b|Television|Channel|News24/i', $name) => 'TV',
            (bool)preg_match('/Daily|Star|Alo|Tribune|Standard|Express|Observer|Age/i', $name) => 'NEWSPAPER',
            (bool)preg_match('/Cement|Construction|Steel|Trade|Industry/i', $name) => 'TRADE',
            default => 'ONLINE',
        };
        Db::run("INSERT INTO sl_media_outlet (name, kind, is_seeded) VALUES (?,?,0)", [$name, $kind]);
        return (int)Db::pdo()->lastInsertId();
    }

    /**
     * Tone from the headline alone.
     *
     * Headlines are short and loaded, so a keyword read is defensible
     * where it would not be on a paragraph. Anything unclear stays
     * NEU rather than being guessed -- a wrongly negative press item
     * is the kind of thing that starts a meeting.
     */
    public static function toneOf(string $headline): string
    {
        $h = mb_strtolower($headline);
        $bad = 'complaint|probe|fine|penalt|lawsuit|court|protest|allege|fraud|scam|defect|recall'
             . '|accident|fire|death|injur|loss|decline|fall|slump|crisis|shortage|adulterat|fake';
        $good = 'award|growth|profit|expand|launch|record|wins|best|invest|donat|relief|partnership'
              . '|rise|surge|boost|inaugurat|milestone|export';
        if (preg_match('/' . $bad . '/u', $h))  return 'NEG';
        if (preg_match('/' . $good . '/u', $h)) return 'POS';
        return 'NEU';
    }
}
