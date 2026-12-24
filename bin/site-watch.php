<?php
declare(strict_types=1);

/*
 * Read every tracked brand website once, from the command line.
 *
 *   php bin/site-watch.php            sweep every ACTIVE site
 *   php bin/site-watch.php --site=3   one site, by id
 *
 * Scheduled in the Saturday batch (20:15 Dhaka, after the social
 * sync), so website changes land in the same weekly rhythm as
 * everything else. Needs no key; FIRECRAWL_API_KEY enriches the
 * outline on JavaScript-heavy sites when present.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) { fwrite(STDERR, "Schema missing.\n"); exit(1); }
if (!Db::one("SELECT COUNT(*) FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'sl_site'", [], 0)) {
    fwrite(STDERR, "Run database/013_site_watch.sql first.\n");
    exit(1);
}

if (isset($opt['site'])) {
    $site = Db::row("SELECT s.*, b.name AS brand_name FROM sl_site s
                       JOIN sl_brand b ON b.id = s.brand_id WHERE s.id = ?", [(int)$opt['site']]);
    if (!$site) { fwrite(STDERR, "No site with that id.\n"); exit(1); }
    $r = SiteWatch::look($site);
    $say($site['brand_name'] . ': ' . ($r['ok'] ? 'read' : $r['error']));
    if (($r['changes'] ?? '') !== '' && $r['changes'] !== null) $say('Changed: ' . $r['changes']);
    exit($r['ok'] ? 0 : 1);
}

$r = SiteWatch::sweep();
$say(sprintf('%d site(s): %d read, %d changed since last look.', $r['sites'], $r['ok'], $r['changed']));
foreach ($r['errors'] as $e) $say('  ! ' . $e);

// Profiles: build the missing, rebuild the changed. A site that did
// not move keeps last week's profile and costs no engine tokens.
$a = SiteWatch::analyzeStale();
$say(sprintf('%d profile(s) built or refreshed.', $a['analyzed']));
foreach ($a['errors'] as $e) $say('  ! ' . $e);
exit(0);
