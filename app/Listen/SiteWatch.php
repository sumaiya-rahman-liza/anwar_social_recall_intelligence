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
