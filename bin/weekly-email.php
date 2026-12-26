<?php
declare(strict_types=1);

/*
 * The Sunday-morning email: last week's numbers, no login needed.
 *
 *   php bin/weekly-email.php            send to REPORT_TO
 *   php bin/weekly-email.php --dry-run  print the HTML, send nothing
 *   php bin/weekly-email.php --to=a@b   override the recipient list
 *
 * Scheduled for Sunday morning, the day after the Saturday-night
 * scrape, so leaders read the finished week over breakfast without
 * opening the portal -- the one DeepDive habit worth copying ("no
 * login needed" is most of why executive reports get read).
 *
 * The email repeats weekly.php's week: Sunday to Saturday, named for
 * its Saturday. One block per business unit, group totals on top,
 * every number linking back to the portal for the detail.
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

$dry = isset($opt['dry-run']);
$to  = array_filter(array_map('trim',
    explode(',', (string)($opt['to'] ?? Env::get('REPORT_TO', '')))));

if (!$dry && !Mailer::configured()) { $say(Mailer::blockedReason()); exit(0); }
if (!$dry && !$to) { $say('REPORT_TO is empty — nobody to send to. Set it in the environment.'); exit(0); }

/* ---------------- the week just finished ---------------- */

$dow = (int)date('w');                                  // 0 Sun .. 6 Sat
$end = date('Y-m-d', time() - ($dow + 1) * 86400);      // the most recent FINISHED Saturday
$start = date('Y-m-d', strtotime($end . ' -6 days'));
$prevEnd = date('Y-m-d', strtotime($end . ' -7 days'));
$prevStart = date('Y-m-d', strtotime($end . ' -13 days'));

$units = Db::rows("SELECT id, name FROM aop_mkt.sbu ORDER BY id");
if (!$units) $units = [['id' => 0, 'name' => 'All units']];

$metricJoin = "LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2 WHERE m2.content_id = ct.id)";

$content = static function (int $unit, string $from, string $to) use ($metricJoin): array {
    $rows = Db::rows(
        "SELECT b.kind, COUNT(DISTINCT ct.id) posts, SUM(m.engagement) eng
           FROM sl_content ct
           JOIN sl_channel c ON c.id = ct.channel_id
           JOIN sl_brand b   ON b.id = c.brand_id
           $metricJoin
          WHERE b.status = 'ACTIVE'
            AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
            AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)
            AND (? = 0 OR b.sbu_id = ? OR EXISTS (
                  SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                   WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
          GROUP BY b.kind", [$from, $to, $unit, $unit, $unit, $unit, $unit]);
    $out = ['OWN' => ['posts' => 0, 'eng' => 0], 'COMPETITOR' => ['posts' => 0, 'eng' => 0]];
    foreach ($rows as $r) {
        if (isset($out[(string)$r['kind']])) {
            $out[(string)$r['kind']] = ['posts' => (int)$r['posts'], 'eng' => (int)$r['eng']];
        }
    }
    return $out;
};

$aiVis = static function (int $unit, string $from, string $to): ?float {
    $v = Db::one("SELECT COALESCE(visibility_unit, visibility) FROM sl_ai_audit
                   WHERE state='MEASURED' AND answers_n > 0 AND sbu_id = ?
                     AND started_at >= ? AND started_at < (? + INTERVAL 1 DAY)
                   ORDER BY started_at DESC LIMIT 1", [$unit, $from, $to]);
    return $v === null || $v === false ? null : (float)$v;
};

$esc = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$chip = static function (int|float $now, int|float $before): string {
    if ($before == 0) return $now > 0 ? ' <span style="color:#16a34a">new</span>' : '';
    $pc = (int)round(100 * ($now - $before) / $before);
    if ($pc === 0) return '';
    return $pc > 0 ? " <span style=\"color:#16a34a\">+{$pc}%</span>"
                   : " <span style=\"color:#dc2626\">{$pc}%</span>";
};

$rowsHtml = '';
foreach ($units as $u) {
    $uid = (int)$u['id'];
    $cur = $content($uid, $start, $end);
    $prev = $content($uid, $prevStart, $prevEnd);
    $vis = $aiVis($uid, $start, $end);
    $visPrev = $aiVis($uid, $prevStart, $prevEnd);

    $share = $cur['OWN']['eng'] + $cur['COMPETITOR']['eng'] > 0
        ? round(100 * $cur['OWN']['eng'] / ($cur['OWN']['eng'] + $cur['COMPETITOR']['eng'])) . '%'
        : '—';

    $rowsHtml .= '<tr>'
        . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb"><strong>' . $esc($u['name']) . '</strong></td>'
        . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;text-align:right">'
            . (int)$cur['OWN']['posts'] . $chip($cur['OWN']['posts'], $prev['OWN']['posts']) . '</td>'
        . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;text-align:right">'
            . (int)$cur['COMPETITOR']['posts'] . $chip($cur['COMPETITOR']['posts'], $prev['COMPETITOR']['posts']) . '</td>'
        . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;text-align:right">'
            . number_format($cur['OWN']['eng']) . $chip($cur['OWN']['eng'], $prev['OWN']['eng']) . '</td>'
        . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;text-align:right">' . $share . '</td>'
        . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;text-align:right">'
            . ($vis === null ? '—' : number_format($vis, 1) . '%'
                . ($visPrev !== null ? $chip($vis, $visPrev) : '')) . '</td>'
        . '</tr>';
}

$label = date('j M Y', strtotime($end));
$portal = rtrim(Env::get('PORTAL_URL', 'https://174.138.29.159.nip.io'), '/');

$html = '<!doctype html><html><body style="margin:0;background:#f8fafc;font-family:Segoe UI,Arial,sans-serif;color:#111827">'
    . '<div style="max-width:680px;margin:0 auto;padding:24px">'
    . '<p style="font-size:12px;color:#6b7280;margin:0 0 4px">Anwar Social Listening · weekly report</p>'
    . '<h1 style="font-size:20px;margin:0 0 4px">Week ending Saturday ' . $esc($label) . '</h1>'
    . '<p style="font-size:13px;color:#4b5563;margin:0 0 18px">Collected in the Saturday-night batch. '
    . 'Posts and engagement are measured; AI visibility is the share of answer-engine replies naming '
    . 'the unit\'s own brands. Every figure can be opened in the portal.</p>'
    . '<table style="width:100%;border-collapse:collapse;background:#fff;border:1px solid #e5e7eb;font-size:13px">'
    . '<tr style="background:#f1f5f9">'
    . '<th style="padding:8px 10px;text-align:left">Business unit</th>'
    . '<th style="padding:8px 10px;text-align:right">Our posts</th>'
    . '<th style="padding:8px 10px;text-align:right">Rival posts</th>'
    . '<th style="padding:8px 10px;text-align:right">Our engagement</th>'
    . '<th style="padding:8px 10px;text-align:right">Share</th>'
    . '<th style="padding:8px 10px;text-align:right">AI visibility</th>'
    . '</tr>' . $rowsHtml . '</table>'
    . '<p style="font-size:13px;margin:18px 0 0"><a href="' . $esc($portal) . '/weekly.php" '
    . 'style="color:#2563eb">Open the full weekly report →</a> &nbsp;·&nbsp; '
    . '<a href="' . $esc($portal) . '/ai-gaps.php" style="color:#2563eb">Where we lose, and what it\'s worth →</a></p>'
    . '<p style="font-size:11px;color:#9ca3af;margin:18px 0 0">Change chips compare the week before. '
    . 'A dash means no measurement that week, not zero activity.</p>'
    . '</div></body></html>';

if ($dry) { echo $html . "\n"; $say('Dry run: nothing sent.'); exit(0); }

$r = Mailer::sendHtml($to, 'Weekly report — week ending ' . $label, $html);
if ($r['ok']) { $say('Sent to ' . implode(', ', $to) . '.'); exit(0); }
fwrite(STDERR, 'Not sent: ' . $r['error'] . "\n");
exit(1);
