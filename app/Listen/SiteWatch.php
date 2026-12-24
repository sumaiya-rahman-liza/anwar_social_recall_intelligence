<?php
declare(strict_types=1);

/**
 * Reads every brand's public website the way an AI crawler does,
 * once a week, and remembers what it saw.
 *
 * TWO QUESTIONS, ONE FETCH
 * ------------------------
 * 1. How much can a machine READ there? The December audit proved
 *    this is the lever: 98% of AI answers named Anwar Group when a
 *    readable Anwar site was in reach, 12% when it was not. The
 *    text_chars column is that lever as a number, tracked weekly,
 *    for our sites and every rival's.
 *
 * 2. What CHANGED? A rival's new product line, price page or
 *    campaign lands on their website before anywhere else. Diffing
 *    this week's outline against last week's turns their webmaster
 *    into our informant.
 *
 * TWO WAYS TO FETCH
 * -----------------
 * Plain HTTP first -- which is exactly how most AI crawlers read
 * pages, so what it sees is what matters. When FIRECRAWL_API_KEY is
 * set, Firecrawl renders the JavaScript too, and the gap between
 * the two is itself the finding ("the site has content but no
 * crawler sees it"). For honesty, text_chars is ALWAYS the plain
 * fetch's number; Firecrawl only enriches the outline and diff.
 *
 * One request per site per week (two with Firecrawl). Politer than
 * any search engine that crawls them daily.
 */
final class SiteWatch
{
    /** @return array{sites:int, ok:int, changed:int, errors:string[]} */
    public static function sweep(): array
    {
        $out = ['sites' => 0, 'ok' => 0, 'changed' => 0, 'errors' => []];
        foreach (Db::rows("SELECT s.*, b.name AS brand_name FROM sl_site s
                             JOIN sl_brand b ON b.id = s.brand_id
                            WHERE s.status = 'ACTIVE' ORDER BY b.kind = 'OWN' DESC, b.name") as $site) {
            $out['sites']++;
            try {
                $r = self::look($site);
                if ($r['ok']) $out['ok']++;
                if (($r['changes'] ?? '') !== '' && $r['changes'] !== null) $out['changed']++;
                if (!$r['ok']) $out['errors'][] = $site['brand_name'] . ': ' . $r['error'];
            } catch (Throwable $e) {
                // One unreachable site must not stop the sweep.
                $out['errors'][] = $site['brand_name'] . ': ' . $e->getMessage();
                error_log('SiteWatch ' . $site['url'] . ': ' . $e->getMessage());
            }
            // A breath between sites: this is a weekly courtesy call,
            // not a crawl.
            sleep(1);
        }
        return $out;
    }

    /** @return array{ok:bool, error:string, changes:?string} */
    public static function look(array $site): array
    {
        $url = (string)$site['url'];
        $siteId = (int)$site['id'];

        $r = Http::get($url, ['Accept: text/html,application/xhtml+xml']);
        $html = (string)$r['body'];
        $status = (int)$r['status'];

        if ($status !== 200 || $html === '') {
            Db::run("INSERT INTO sl_site_snapshot (site_id, ok, http_status, error)
                     VALUES (?,0,?,?)",
                [$siteId, $status, mb_substr((string)($r['error'] ?: "HTTP $status"), 0, 500)]);
            return ['ok' => false, 'error' => $r['error'] ?: "HTTP $status", 'changes' => null];
        }

        $title = self::between($html, '<title', '</title>');
        $title = trim(html_entity_decode((string)preg_replace('/^[^>]*>/', '', $title)));
        $desc  = '';
        if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)/iu', $html, $m)
         || preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]+name=["\']description["\']/iu', $html, $m)) {
            $desc = trim(html_entity_decode($m[1]));
        }
        $jsonld = stripos($html, 'application/ld+json') !== false ? 1 : 0;

        // What a non-rendering crawler reads: the HTML minus scripts,
        // styles and tags, whitespace collapsed. This definition
        // matches the audit's ("read without running JavaScript") so
        // the two sets of numbers can sit in one sentence.
        $text = (string)preg_replace('/<(script|style|noscript)\b.*?<\/\1>/is', ' ', $html);
        $text = html_entity_decode(strip_tags($text));
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        $chars = mb_strlen($text);

        $headings = self::headings($html);
        $source = 'DIRECT';

        // Firecrawl, when a key exists: the rendered page's outline is
        // richer on JS-heavy sites, and the diff is better for it. The
        // readability number above stays the plain fetch's on purpose.
        if (($fc = Env::get('FIRECRAWL_API_KEY', '')) !== '') {
            $md = self::firecrawl($url, $fc);
            if ($md !== null) {
                $fcHeadings = [];
                foreach (preg_split('/\R/', $md) ?: [] as $line) {
                    if (preg_match('/^#{1,3}\s+(.{2,120})/u', trim($line), $m)) {
                        $fcHeadings[] = trim($m[1]);
                    }
                }
                if (count($fcHeadings) > count($headings)) {
                    $headings = array_slice($fcHeadings, 0, 40);
                    $source = 'FIRECRAWL';
                }
            }
        }

        $hash = sha1($title . '|' . $desc . '|' . implode('|', $headings));

        $prev = Db::row("SELECT * FROM sl_site_snapshot
                          WHERE site_id = ? AND ok = 1 ORDER BY fetched_at DESC LIMIT 1", [$siteId]);
        $changes = $prev ? self::diff($prev, $title, $desc, $chars, $jsonld, $headings, $hash) : null;

        Db::run("INSERT INTO sl_site_snapshot
                   (site_id, ok, http_status, title, description, text_chars, has_jsonld,
                    headings, content_hash, changes, source)
                 VALUES (?,1,?,?,?,?,?,?,?,?,?)",
            [$siteId, $status, mb_substr($title, 0, 400), mb_substr($desc, 0, 400),
             $chars, $jsonld, implode("\n", array_slice($headings, 0, 40)), $hash, $changes, $source]);

        return ['ok' => true, 'error' => '', 'changes' => $changes];
    }

    /* ============================================================
       THE PROFILE -- what the site IS, A to Z
       ============================================================ */

    /**
     * Build or rebuild one site's full profile.
     *
     * Deterministic facts first -- stack fingerprints, scores, logo,
     * social links, contacts, sitemap size -- read straight off the
     * page's own code, no opinion involved. Then the narrative
     * (products, customers, strengths, strategy, certifications,
     * projects) is extracted from the site's own text by whichever
     * answer engine is awake, under instruction to invent nothing.
     * No engine awake: the deterministic half still lands, and the
     * note says what is missing and why.
     *
     * @return array{ok:bool, error:string}
     */
    public static function analyze(array $site): array
    {
        $url = (string)$site['url'];
        $siteId = (int)$site['id'];

        [$html, $headers, $status] = self::fetchWithHeaders($url);
        if ($status !== 200 || $html === '') {
            return ['ok' => false, 'error' => "The site did not answer (HTTP $status)."];
        }

        $stack   = self::stack($html, $headers);
        $logo    = self::logo($html, $url);
        $socials = self::socials($html);
        $contacts = self::contacts($html);

        $text = (string)preg_replace('/<(script|style|noscript)\b.*?<\/\1>/is', ' ', $html);
        $text = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text))));
        $headings = self::headings($html);

        // How many pages the site itself declares. One extra request.
        $sitemapUrls = null;
        $sm = Http::get(rtrim((string)preg_replace('~^(https?://[^/]+).*~', '$1', $url), '/') . '/sitemap.xml');
        if ($sm['status'] === 200 && stripos((string)$sm['body'], '<urlset') !== false) {
            $sitemapUrls = substr_count((string)$sm['body'], '<loc>');
        } elseif ($sm['status'] === 200 && stripos((string)$sm['body'], '<sitemapindex') !== false) {
            // An index of sitemaps: count the sitemaps, not the pages --
            // chasing every child would stop being a courtesy call.
            $sitemapUrls = substr_count((string)$sm['body'], '<loc>') * 10;
        }

        $scores = self::scores($html, $text, $headings, $sitemapUrls, $sm['status'] === 200);

        // The narrative, from the site's own words. Engines are tried
        // in turn until one answers -- a spent ChatGPT key must not
        // leave every profile blank while DeepSeek sits there working.
        // Healthy engines (no standing error) go first.
        $profileJson = null; $engineCode = ''; $note = '';
        $candidates = array_filter(AiEngine::active(),
            static fn($e) => (string)$e['kind'] !== 'SERPAPI');
        usort($candidates, static fn($a, $b) =>
            [trim((string)$a['last_error']) !== '', (int)$a['sort_order']]
            <=> [trim((string)$b['last_error']) !== '', (int)$b['sort_order']]);

        if (!$candidates) {
            $note = 'No answer engine was awake to extract the narrative. The detected facts are here; '
                  . 'run Analyze again when an engine has quota.';
        } else {
            $system = 'You read the text of one company website and return ONLY a JSON object -- '
                    . 'no prose, no markdown fences. Keys: products, customers, strengths, strategy, '
                    . 'certifications, projects. Each is an array of short strings. Use ONLY what the '
                    . 'text supports; an empty array is the correct answer when the text does not say. '
                    . 'Never invent, never pad.';
            $user = "Website: $url\nTitle: " . self::titleOf($html)
                  . "\nHeadings:\n- " . implode("\n- ", array_slice($headings, 0, 25))
                  . "\n\nText:\n" . mb_substr($text, 0, 6000);
            foreach (array_slice($candidates, 0, 3) as $engine) {
                $r = AiEngine::ask($engine, $user, $system);
                if (!$r['ok']) {
                    $note = $engine['name'] . ' could not read it: ' . mb_substr($r['error'], 0, 300);
                    continue;
                }
                $profileJson = self::jsonOut($r['body']);
                if ($profileJson === null) {
                    $note = $engine['name'] . ' answered, but not with readable JSON. Try Analyze again.';
                    continue;
                }
                $engineCode = (string)$engine['code'];
                $note = '';
                break;
            }
        }

        Db::run(
            "INSERT INTO sl_site_profile
               (site_id, analyzed_at, engine, stack, score_structure, score_resource,
                score_coverage, sitemap_urls, logo_url, socials, contacts, profile, note)
             VALUES (?,NOW(),?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               analyzed_at = NOW(), engine = VALUES(engine), stack = VALUES(stack),
               score_structure = VALUES(score_structure), score_resource = VALUES(score_resource),
               score_coverage = VALUES(score_coverage), sitemap_urls = VALUES(sitemap_urls),
               logo_url = VALUES(logo_url), socials = VALUES(socials), contacts = VALUES(contacts),
               profile = COALESCE(VALUES(profile), profile), note = VALUES(note)",
            [$siteId, $engineCode, implode(', ', $stack),
             $scores['structure'], $scores['resource'], $scores['coverage'], $sitemapUrls,
             mb_substr($logo, 0, 600),
             $socials ? implode("\n", $socials) : null,
             $contacts ? implode("\n", $contacts) : null,
             $profileJson === null ? null : json_encode($profileJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
             mb_substr($note, 0, 500)]);

        return ['ok' => true, 'error' => ''];
    }

    /** Profiles for every site missing one, or whose last look changed. */
    public static function analyzeStale(): array
    {
        $out = ['analyzed' => 0, 'errors' => []];
        $rows = Db::rows(
            "SELECT s.*, b.name AS brand_name FROM sl_site s
               JOIN sl_brand b ON b.id = s.brand_id
               LEFT JOIN sl_site_profile p ON p.site_id = s.id
              WHERE s.status = 'ACTIVE' AND (
                    p.site_id IS NULL
                 OR EXISTS (SELECT 1 FROM sl_site_snapshot sn
                             WHERE sn.site_id = s.id AND sn.fetched_at > p.analyzed_at
                               AND sn.changes IS NOT NULL AND sn.changes <> ''))");
        foreach ($rows as $site) {
            $r = self::analyze($site);
            if ($r['ok']) $out['analyzed']++;
            else $out['errors'][] = $site['brand_name'] . ': ' . $r['error'];
            sleep(1);
        }
        return $out;
    }

    private static function fetchWithHeaders(string $url): array
    {
        $ch = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 4,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_USERAGENT      => Http::UA,
            CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$headers): int {
                $p = strpos($line, ':');
                if ($p !== false) $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [is_string($body) ? $body : '', $headers, $status];
    }

    /** Fingerprints: what the site is built with, from its own code. */
    private static function stack(string $html, array $headers): array
    {
        $out = [];
        $h = strtolower($html);
        $tests = [
            'WordPress'    => str_contains($h, 'wp-content') || str_contains($h, 'wp-includes'),
            'WooCommerce'  => str_contains($h, 'woocommerce'),
            'Elementor'    => str_contains($h, 'elementor'),
            'Shopify'      => str_contains($h, 'cdn.shopify'),
            'Wix'          => str_contains($h, 'wix.com') || str_contains($h, 'wixstatic'),
            'Joomla'       => str_contains($h, '/media/jui/') || str_contains($h, 'joomla'),
            'Drupal'       => str_contains($h, 'drupal'),
            'Next.js'      => str_contains($h, '__next_data__') || str_contains($h, '/_next/'),
            'React'        => str_contains($h, 'react') && (str_contains($h, 'id="root"') || str_contains($h, '/_next/')),
            'Vue'          => str_contains($h, 'data-v-app') || preg_match('/\sdata-v-[0-9a-f]{8}/', $h) === 1,
            'Angular'      => str_contains($h, 'ng-version'),
            'Laravel'      => str_contains(strtolower($headers['set-cookie'] ?? ''), 'laravel_session'),
            'jQuery'       => str_contains($h, 'jquery'),
            'Bootstrap'    => str_contains($h, 'bootstrap'),
            'Tailwind CSS' => str_contains($h, 'tailwind'),
            'Google Analytics' => str_contains($h, 'gtag(') || str_contains($h, 'googletagmanager'),
            'Facebook Pixel'   => str_contains($h, 'fbq('),
        ];
        if (preg_match('/<meta[^>]+name=["\']generator["\'][^>]+content=["\']([^"\']{2,60})/i', $html, $m)) {
            $out[] = trim($m[1]);
        }
        foreach ($tests as $name => $hit) if ($hit) $out[] = $name;
        if (($srv = $headers['server'] ?? '') !== '') {
            $out[] = 'Server: ' . trim((string)preg_replace('/[\s(].*$/', '', $srv));
        }
        if (($xp = $headers['x-powered-by'] ?? '') !== '') $out[] = trim($xp);
        if (isset($headers['cf-ray'])) $out[] = 'Cloudflare';
        return array_values(array_unique($out));
    }

    private static function logo(string $html, string $base): string
    {
        $pick = '';
        if (preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)/i', $html, $m)
         || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/i', $html, $m)) {
            $pick = $m[1];
        } elseif (preg_match('/<img[^>]+src=["\']([^"\']*logo[^"\']*)["\']/i', $html, $m)) {
            $pick = $m[1];
        } elseif (preg_match('/<link[^>]+rel=["\'][^"\']*icon[^"\']*["\'][^>]+href=["\']([^"\']+)/i', $html, $m)) {
            $pick = $m[1];
        }
        if ($pick === '') return '';
        if (preg_match('~^https?://~i', $pick)) return $pick;
        $root = (string)preg_replace('~^(https?://[^/]+).*~', '$1', $base);
        return $pick[0] === '/' ? $root . $pick : rtrim($base, '/') . '/' . $pick;
    }

    /** Related places: the site's own links to its social presences. */
    private static function socials(string $html): array
    {
        $out = [];
        if (preg_match_all('~https?://(?:www\.)?(facebook\.com|youtube\.com|youtu\.be|linkedin\.com|instagram\.com|tiktok\.com|x\.com|twitter\.com|wa\.me|t\.me)/[^\s"\'<>)]{1,120}~i', $html, $m)) {
            foreach ($m[0] as $u) {
                $u = rtrim(html_entity_decode($u), '/.,;');
                // Share-this links point at the platform, not at a presence.
                if (stripos($u, 'sharer') !== false || stripos($u, '/share') !== false
                 || stripos($u, 'intent') !== false) continue;
                $out[$u] = true;
            }
        }
        return array_slice(array_keys($out), 0, 12);
    }

    private static function contacts(string $html): array
    {
        $text = html_entity_decode(strip_tags($html));
        $out = [];
        if (preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $text, $m)) {
            foreach ($m[0] as $e) {
                if (!preg_match('/\.(png|jpg|svg|webp|gif|css|js)$/i', $e)) $out[strtolower($e)] = true;
            }
        }
        if (preg_match_all('/(?:\+?88)?0?1[3-9]\d{2}[-\s]?\d{6}|\+?880[-\s]?\d[-\s]?\d{3,4}[-\s]?\d{4,6}|09\d{3}[-\s]?\d{5,6}/', $text, $m)) {
            foreach ($m[0] as $p) $out[trim((string)preg_replace('/\s+/', ' ', $p))] = true;
        }
        return array_slice(array_keys($out), 0, 10);
    }

    /**
     * Three 0-100 marks, each from checkable facts, so two sites can
     * be compared with a straight face:
     *   structure -- is the page organised the way crawlers reward
     *   resource  -- how much is actually there
     *   coverage  -- does it answer a buyer's questions
     */
    private static function scores(string $html, string $text, array $headings,
                                   ?int $sitemapUrls, bool $hasSitemap): array
    {
        $title = self::titleOf($html);
        $hasDesc = (bool)preg_match('/<meta[^>]+name=["\']description["\']/i', $html);
        $h1 = (bool)preg_match('/<h1\b/i', $html);
        $navLinks = preg_match_all('/<a\s[^>]*href=/i', $html);
        $jsonld = stripos($html, 'application/ld+json') !== false;

        $structure = ($title !== '' ? 15 : 0) + ($hasDesc ? 15 : 0) + ($h1 ? 15 : 0)
                   + (count($headings) >= 5 ? 15 : (count($headings) >= 2 ? 8 : 0))
                   + ($navLinks >= 15 ? 10 : 0) + ($hasSitemap ? 15 : 0) + ($jsonld ? 15 : 0);

        $chars = mb_strlen($text);
        $imgs = preg_match_all('/<img\s/i', $html);
        $resource = (int)min(50, round($chars / 160))             // 8,000 chars = full marks
                  + ($imgs >= 10 ? 10 : (int)$imgs)
                  + ($navLinks >= 30 ? 15 : (int)round($navLinks / 2))
                  + (int)min(25, (int)(($sitemapUrls ?? 0) / 4)); // 100 declared pages = full marks

        $lc = mb_strtolower($text);
        $coverage = 0;
        foreach ([
            [15, ['product', 'পণ্য', 'items']],
            [15, ['price', 'দাম', 'মূল্য', 'tk ', '৳']],
            [10, ['dealer', 'distributor', 'ডিলার']],
            [10, ['contact', 'যোগাযোগ']],
            [10, ['about', 'আমাদের সম্পর্কে', 'who we are']],
            [10, ['certification', 'certified', 'iso ', 'bsti']],
            [10, ['project', 'প্রকল্প', 'portfolio']],
            [10, ['warranty', 'guarantee', 'ওয়ারেন্টি']],
            [10, ['news', 'blog', 'media']],
        ] as [$pts, $words]) {
            foreach ($words as $w) {
                if (str_contains($lc, $w)) { $coverage += $pts; break; }
            }
        }

        return ['structure' => min(100, $structure),
                'resource'  => min(100, max(0, $resource)),
                'coverage'  => min(100, $coverage)];
    }

    private static function titleOf(string $html): string
    {
        $t = self::between($html, '<title', '</title>');
        return trim(html_entity_decode((string)preg_replace('/^[^>]*>/', '', $t)));
    }

    /** The first JSON object inside an engine's reply, or null. */
    private static function jsonOut(string $body): ?array
    {
        $a = strpos($body, '{');
        $b = strrpos($body, '}');
        if ($a === false || $b === false || $b <= $a) return null;
        $j = json_decode(substr($body, $a, $b - $a + 1), true);
        if (!is_array($j)) return null;
        $out = [];
        foreach (['products', 'customers', 'strengths', 'strategy', 'certifications', 'projects'] as $k) {
            $v = $j[$k] ?? [];
            $out[$k] = array_values(array_filter(array_map(
                static fn($x) => is_string($x) ? trim($x) : '', is_array($v) ? $v : []),
                static fn($x) => $x !== ''));
        }
        return $out;
    }

    /** One rendered-markdown fetch from Firecrawl, or null on any trouble. */
    private static function firecrawl(string $url, string $key): ?string
    {
        $ch = curl_init('https://api.firecrawl.dev/v1/scrape');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['url' => $url, 'formats' => ['markdown']]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_USERAGENT      => Http::UA,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($raw) || $status !== 200) return null;
        $j = json_decode($raw, true);
        $md = $j['data']['markdown'] ?? null;
        return is_string($md) && $md !== '' ? $md : null;
    }

    /** The page's own outline: h1 and h2 text, in page order. */
    private static function headings(string $html): array
    {
        $out = [];
        if (preg_match_all('/<h([12])\b[^>]*>(.*?)<\/h\1>/isu', $html, $m)) {
            foreach ($m[2] as $h) {
                $h = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h))));
                if ($h !== '' && mb_strlen($h) <= 120) $out[] = $h;
            }
        }
        return array_values(array_unique($out));
    }

    /** What moved since last week, said in sentences. '' means nothing did. */
    private static function diff(array $prev, string $title, string $desc, int $chars,
                                 int $jsonld, array $headings, string $hash): string
    {
        if ($hash === (string)$prev['content_hash']
            && abs($chars - (int)$prev['text_chars']) < max(200, (int)$prev['text_chars'] * 0.05)) {
            return '';
        }

        $lines = [];
        if ($title !== (string)$prev['title'] && $title !== '') {
            $lines[] = 'Title changed to "' . $title . '".';
        }
        $prevChars = (int)$prev['text_chars'];
        if ($prevChars > 0 && abs($chars - $prevChars) >= max(200, $prevChars * 0.05)) {
            $pc = (int)round(100 * ($chars - $prevChars) / $prevChars);
            $lines[] = sprintf('Readable text %s %d%% (%s → %s characters).',
                $pc > 0 ? 'grew' : 'shrank', abs($pc),
                number_format($prevChars), number_format($chars));
        }
        if ($jsonld !== (int)$prev['has_jsonld']) {
            $lines[] = $jsonld ? 'Structured data (JSON-LD) appeared.' : 'Structured data (JSON-LD) was removed.';
        }

        $old = array_filter(array_map('trim', explode("\n", (string)($prev['headings'] ?? ''))));
        $added   = array_diff($headings, $old);
        $removed = array_diff($old, $headings);
        if ($added)   $lines[] = 'New sections: ' . implode(' · ', array_slice($added, 0, 6)) . '.';
        if ($removed) $lines[] = 'Gone: ' . implode(' · ', array_slice($removed, 0, 6)) . '.';

        return implode("\n", $lines);
    }

    private static function between(string $hay, string $open, string $close): string
    {
        $a = stripos($hay, $open);
        if ($a === false) return '';
        $b = stripos($hay, $close, $a);
        if ($b === false) return '';
        return substr($hay, $a, $b - $a);
    }
}
