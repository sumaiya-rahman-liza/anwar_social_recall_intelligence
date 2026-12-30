<?php
declare(strict_types=1);

/*
 * The Facebook watchlist. Paste a Page or Group URL in the box at
 * the top; the system fetches its public face and keeps re-fetching
 * it every hour from then on -- name, description, size, and what
 * changed, with a daily snapshot behind each row.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale. Nothing was saved.'; $tone = 'bad';
    } elseif (!FbWatch::ready()) {
        $msg = 'The watchlist tables are missing — redeploy applies database/022_fb_watch.sql.'; $tone = 'bad';
    } else {
        $do = (string)($_POST['do'] ?? '');
        $id = (int)($_POST['id'] ?? 0);

        if ($do === 'add') {
            $r = FbWatch::add((string)($_POST['url'] ?? ''), $unit ?: null,
                (string)(Auth::user()['full_name'] ?? ''), (string)($_POST['name'] ?? ''));
            if ($r['ok']) {
                $msg = ($r['kind'] === 'GROUP' ? 'Group' : 'Page') . ' <strong>'
                     . e($r['name']) . '</strong> is on the watchlist'
                     . ($r['error'] !== '' ? ' — ' . e($r['error']) : ' and was read just now.');
                $tone = $r['error'] !== '' ? 'warn' : 'good';
            } else {
                $msg = e($r['error']); $tone = 'bad';
            }
        } elseif ($id && $do === 'check') {
            $w = Db::row("SELECT * FROM sl_watch WHERE id = ?", [$id]);
            if ($w) {
                $f = FbWatch::face((string)$w['url']);
                if ($f['ok']) {
                    Db::run("UPDATE sl_watch SET name=?, about=?, pic_url=?, size_label=?,
                                    last_checked_at=NOW(), last_error='' WHERE id=?",
                        [$f['name'] ?: $w['name'], $f['about'] ?: $w['about'],
                         $f['pic'] ?: $w['pic_url'], $f['size'] ?: $w['size_label'], $id]);
                    $msg = 'Read just now: <strong>' . e($f['name']) . '</strong>'
                         . ($f['size'] !== '' ? ' · ' . e($f['size']) : '');
                } else {
                    Db::run("UPDATE sl_watch SET last_checked_at=NOW(), last_error=? WHERE id=?",
                        [mb_substr($f['error'], 0, 300), $id]);
                    $msg = e($f['error']); $tone = 'warn';
                }
            }
        } elseif ($id && $do === 'log') {
            $r = FbWatch::logPost($id, [
                'url'       => (string)($_POST['purl'] ?? ''),
                'text'      => (string)($_POST['ptext'] ?? ''),
                'author'    => (string)($_POST['pauthor'] ?? ''),
                'said'      => (string)($_POST['psaid'] ?? ''),
                'brand_id'  => (int)($_POST['pbrand'] ?? 0),
                'sentiment' => (string)($_POST['psent'] ?? ''),
                'tag'       => (string)($_POST['ptag'] ?? ''),
            ], (string)(Auth::user()['full_name'] ?? ''));
            if ($r['ok']) {
                $msg = 'Logged. It is a mention now — see it under <a href="mentions.php">Mentions</a>, '
                     . 'carrying the group\'s name.';
            } else {
                $msg = e($r['error']); $tone = 'bad';
            }
        } elseif ($do === 'fpk') {
            $stats = ['posts' => 0, 'followers' => 0, 'skipped' => 0, 'unmatched' => []];
            foreach ((array)($_FILES['csvs']['tmp_name'] ?? []) as $k => $tmp) {
                if (!is_uploaded_file($tmp)) continue;
                $r = FbWatch::importFpkCsv((string)file_get_contents($tmp));
                $stats['posts'] += $r['posts'];
                $stats['followers'] += $r['followers'] ?? 0;
                $stats['skipped'] += $r['skipped'];
                $stats['unmatched'] = array_unique(array_merge($stats['unmatched'], $r['unmatched']));
            }
            if ($stats['posts'] > 0 || $stats['followers'] > 0) {
                $bits = [];
                if ($stats['posts'])     $bits[] = $stats['posts'] . ' rival post(s) → <a href="competitor-posts.php">Competitor posts</a>';
                if ($stats['followers']) $bits[] = $stats['followers'] . ' follower snapshot(s) → <a href="competitors.php">Competitors</a>';
                $msg = 'Imported: ' . implode('; ', $bits) . '.'
                     . ($stats['unmatched'] ? ' Unmatched profiles skipped: ' . e(implode(', ', $stats['unmatched']))
                        . ' — add them as brands first.' : '');
            } else {
                $msg = 'Nothing imported.' . ($stats['unmatched']
                    ? ' ' . e(implode(' ', $stats['unmatched']))
                    : ' Upload CSVs from a Fanpage Karma dashboard export (posts or followers files).');
                $tone = 'warn';
            }
        } elseif ($id && $do === 'pause') {
            Db::run("UPDATE sl_watch SET status = IF(status='ACTIVE','PAUSED','ACTIVE') WHERE id = ?", [$id]);
            $msg = 'Done.';
        } elseif ($id && $do === 'remove') {
            Db::run("DELETE FROM sl_watch WHERE id = ?", [$id]);
            $msg = 'Removed from the watchlist, history and all.';
        }
    }
}

$rows = FbWatch::ready()
    ? Db::rows("SELECT * FROM sl_watch" . ($unit ? " WHERE (sbu_id IS NULL OR sbu_id = " . (int)$unit . ")" : "")
             . " ORDER BY FIELD(kind,'GROUP','PAGE'), name")
    : [];
$groups = array_values(array_filter($rows, static fn($r) => $r['kind'] === 'GROUP'));
$pages  = array_values(array_filter($rows, static fn($r) => $r['kind'] === 'PAGE'));

$ppca = Env::bool('FB_PPCA_APPROVED', false);

shell_head('FB watchlist', 'watch.php', ['Social · Monitor']);
?>

<h1>Facebook watchlist</h1>
<p class="lede">
  Paste any facebook.com Page or Group link and the system watches it from then on — name,
  description, size, and what changed, re-read every hour with a daily history. Rival Pages'
  <em>posts</em> arrive through the Fanpage Karma / Metricool imports below and are listed on
  this page with their interaction rates; Group posts stay human-logged (Meta retired that API
  in 2024). Direct API collection of rival posts unlocks the day Meta grants Page Public
  Content Access<?= $ppca ? ' — which is ON' : '' ?>.
</p>

<?php notice($msg === '' ? '' : $msg, $tone); ?>

<!-- the box -->
<div class="post" style="padding:14px 16px;margin:0 0 18px">
  <form method="post" class="toolbar" style="margin:0;gap:8px">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="do" value="add">
    <input type="url" name="url" required style="flex:1;min-width:280px"
           placeholder="https://www.facebook.com/groups/…  or  https://www.facebook.com/SomePage">
    <input type="text" name="name" style="width:200px"
           placeholder="Name (optional)" title="Facebook often refuses to tell machines a page's name — type it here and the list stays readable either way">
    <button class="btn btn--dark">Watch it</button>
  </form>
  <p class="muted" style="font-size:11.5px;margin:8px 0 0">
    The link is read once immediately, then every hour. Added under
    <strong><?= e(Unit::name()) ?></strong><?= $unit ? '' : ' (all units)' ?>.
  </p>
</div>

<?php
$table = static function (array $list, string $title) {
    if (!$list) return;
    ?>
    <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-3);margin:18px 0 8px">
      <?= e($title) ?> · <?= count($list) ?></h3>
    <table class="tbl">
      <thead><tr>
        <th></th><th>Name</th><th>Size</th><th>Last change noticed</th><th>Checked</th><th style="width:220px"></th>
      </tr></thead>
      <tbody>
      <?php foreach ($list as $w): ?>
        <tr>
          <td style="width:40px">
            <?php if ($w['pic_url'] !== ''): ?>
              <img src="<?= e((string)$w['pic_url']) ?>" alt="" style="width:30px;height:30px;border-radius:6px;object-fit:cover">
            <?php endif; ?>
          </td>
          <td style="max-width:280px">
            <a href="<?= e((string)$w['url']) ?>" target="_blank" rel="noopener"
               style="font-weight:600"><?= e((string)($w['name'] ?: $w['slug'])) ?> ↗</a>
            <?php if ($w['status'] === 'PAUSED'): ?><span class="pill pill--neu">paused</span><?php endif; ?>
            <?php if ((string)$w['last_error'] !== ''): ?>
              <div class="muted" style="font-size:11px"><?= e((string)$w['last_error']) ?></div>
            <?php elseif ((string)$w['about'] !== ''): ?>
              <div class="muted" style="font-size:11px"><?= e(mb_substr((string)$w['about'], 0, 90)) ?></div>
            <?php endif; ?>
          </td>
          <td><?= e((string)$w['size_label'] ?: '—') ?></td>
          <td class="muted" style="font-size:11.5px;max-width:220px">
            <?= $w['last_change'] !== '' ? e((string)$w['last_change']) : 'nothing yet' ?></td>
          <td class="muted" style="font-size:11.5px">
            <?= $w['last_checked_at'] ? e(date('M j, g:i A', strtotime((string)$w['last_checked_at']))) : 'never' ?></td>
          <td>
            <form method="post" style="display:inline-flex;gap:5px">
              <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
              <input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
              <button class="btn btn--ghost" name="do" value="check">Read now</button>
              <button class="btn btn--ghost" name="do" value="pause"><?= $w['status'] === 'ACTIVE' ? 'Pause' : 'Resume' ?></button>
              <button class="btn btn--ghost" name="do" value="remove"
                      onclick="return confirm('Remove and forget its history?')">Remove</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php
};

$table($groups, 'Groups');
$table($pages, 'Pages');

if (!$rows) {
    notice('<strong>Nothing watched yet.</strong> Paste the first Page or Group link above — '
         . 'rival Pages, dealer groups, trade communities, anything on facebook.com. '
         . 'Importing a rival-posts CSV below fills this list by itself.', 'info');
}

/* ------------------------------------------------------------
   The posts themselves: what the Fanpage Karma / Metricool
   imports brought in. They live in sl_content under each rival's
   FACEBOOK channel (the same rows Competitor posts ranks); this
   page shows them next to the watchlist because this is where
   Facebook rivals are watched.
   ------------------------------------------------------------ */
// Unit scope, exactly as Competitor posts: a cement rival's Facebook
// posts and follower history stay out of the Polymer unit's watch page.
// $unit is Unit::id(), an int cast here, so it is safe to inline. Unit 0
// (head office, all units) sees every rival.
$u = (int)$unit;
$uScope = $u === 0 ? '1=1'
    : "((b.sbu_id = $u OR EXISTS (
            SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
             WHERE bm.brand_id = b.id AND mk.sbu_id = $u))
        AND (c.sbu_id IS NULL OR c.sbu_id = $u))";

$fbPosts = []; $fbAgg = null; $fbTop = null; $fol = [];
try {
    $rivalFb = "FROM sl_content ct
                JOIN sl_channel c ON c.id = ct.channel_id
                JOIN sl_brand b   ON b.id = c.brand_id
               WHERE ct.platform = 'FACEBOOK' AND b.kind = 'COMPETITOR'
                 AND b.status = 'ACTIVE' AND ct.ext_id NOT LIKE 'demo%'
                 AND $uScope";
    $fbPosts = Db::rows("SELECT ct.published_at, ct.title, ct.permalink, b.name AS brand $rivalFb
                          ORDER BY ct.published_at DESC LIMIT 40");
    $fbAgg = Db::row("SELECT COUNT(*) n, COUNT(DISTINCT b.id) rivals, MAX(ct.published_at) latest
                      $rivalFb AND ct.published_at >= CURDATE() - INTERVAL 30 DAY");
    $fbTop = Db::row("SELECT b.name, COUNT(*) n $rivalFb
                       AND ct.published_at >= CURDATE() - INTERVAL 30 DAY
                      GROUP BY b.id, b.name ORDER BY n DESC LIMIT 1");
    $fol = Db::rows(
        "SELECT b.name, s.followers, s.snap_date,
                (SELECT s2.followers FROM sl_channel_snapshot s2
                  WHERE s2.channel_id = s.channel_id
                    AND s2.snap_date <= s.snap_date - INTERVAL 28 DAY
                  ORDER BY s2.snap_date DESC LIMIT 1) AS was
           FROM sl_channel_snapshot s
           JOIN sl_channel c ON c.id = s.channel_id
           JOIN sl_brand b   ON b.id = c.brand_id
          WHERE c.platform = 'FACEBOOK' AND b.kind = 'COMPETITOR' AND s.followers IS NOT NULL
            AND $uScope
            AND s.snap_date = (SELECT MAX(s3.snap_date) FROM sl_channel_snapshot s3
                                WHERE s3.channel_id = s.channel_id)
          ORDER BY s.followers DESC LIMIT 12");
} catch (Throwable) {}

// The interaction rate rides inside the title ("… · interaction 5.69%");
// pull it back out so it can be its own column.
$rateOf = static function (string $title): array {
    if (preg_match('~^(.*?)(?:\s*·\s*)?interaction\s+([\d.]+%)\s*$~us', $title, $m)) {
        return [trim($m[1]), $m[2]];
    }
    return [trim($title), ''];
};
?>

<?php if ($fbPosts || ($fbAgg && (int)$fbAgg['n'] > 0)): ?>
  <div class="grid g4" style="margin:18px 0 0">
    <?php
    kpi('Rival FB posts · 30 days', num((int)($fbAgg['n'] ?? 0)), '',
        (int)($fbAgg['rivals'] ?? 0) . ' rival Page(s) published');
    kpi('Most active rival', $fbTop ? e((string)$fbTop['name']) : '—', '',
        $fbTop ? num((int)$fbTop['n']) . ' post(s) in 30 days' : 'nothing imported this month');
    kpi('Latest post on file', ($fbAgg && $fbAgg['latest']) ? e(date('M j', strtotime((string)$fbAgg['latest']))) : '—', '',
        'newest rival Facebook post imported');
    kpi('Pages with follower history', (string)count($fol), '',
        'daily snapshots from the imports and the hourly sweep');
    ?>
  </div>

  <?php card_open('Rival Facebook posts', 'brought in by the Fanpage Karma / Metricool imports — full ranking on <a href="competitor-posts.php?platform%5B%5D=FACEBOOK">Competitor posts</a>'); ?>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr>
          <th>Published</th><th>Rival</th><th>Post</th><th class="n">Interaction</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($fbPosts as $p): [$pt, $pr] = $rateOf((string)$p['title']); ?>
          <tr>
            <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M, H:i', strtotime((string)$p['published_at']))) ?></td>
            <td style="font-size:12px"><strong><?= e((string)$p['brand']) ?></strong></td>
            <td style="max-width:52ch"><?= e(mb_substr($pt !== '' ? $pt : '(photo / video post)', 0, 140)) ?></td>
            <td class="n"><?= $pr !== '' ? e($pr) : '—' ?></td>
            <td><?php if ((string)$p['permalink'] !== ''): ?><a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener">Open ↗</a><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php card_close(); ?>

  <?php if ($fol): ?>
  <?php card_open('Rival Page followers', 'latest figure per Page, with the ~4-week change where history exists'); ?>
    <table class="tbl">
      <thead><tr><th>Rival Page</th><th class="n">Followers</th><th class="n">vs ~4 weeks ago</th><th>As of</th></tr></thead>
      <tbody>
      <?php foreach ($fol as $r): $d = $r['was'] !== null ? (int)$r['followers'] - (int)$r['was'] : null; ?>
        <tr>
          <td><strong><?= e((string)$r['name']) ?></strong></td>
          <td class="n"><?= num((int)$r['followers']) ?></td>
          <td class="n"><?= $d === null ? '<span class="muted">no history yet</span>'
                : (($d >= 0 ? '+' : '−') . num(abs($d))) ?></td>
          <td class="muted" style="font-size:11.5px"><?= e(date('M j', strtotime((string)$r['snap_date']))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php card_close(); ?>
  <?php endif; ?>

<?php else: ?>
  <?php notice('<strong>No rival Facebook posts on file yet.</strong> They arrive through the '
      . 'import below (or the scheduled morning courier): export the competitor dashboard from '
      . 'Fanpage Karma or Metricool as CSV and upload the post files. Each import also adds the '
      . 'rival Pages to the watchlist above automatically.', 'info'); ?>
<?php endif; ?>

<?php

/* The human half of group monitoring. Meta retired the Groups API in
   2024, so for group POSTS a member's eyes are the only collector
   there is -- this form turns thirty seconds of pasting into a real
   mention with the group's name on it. */
$brands = [];
try { $brands = Db::rows("SELECT id, name FROM sl_brand WHERE status='ACTIVE' ORDER BY name"); }
catch (Throwable) {}
?>

<?php if ($rows): ?>
<details class="post" style="padding:14px 16px;margin:18px 0 0" <?= isset($_POST['do']) && $_POST['do'] === 'log' ? 'open' : '' ?>>
  <summary style="cursor:pointer;font-weight:600">Log a post you saw in a watched group or Page</summary>
  <p class="muted" style="font-size:11.5px;margin:8px 0 10px">
    Group posts are invisible to every app (Meta retired that API in 2024) — a member's eyes are
    the collector. Paste what you saw; it becomes a mention: on the Mentions screen, in brand
    health, traceable to the group and to you.
  </p>
  <form method="post">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="do" value="log">
    <div class="toolbar" style="gap:8px;flex-wrap:wrap;margin:0 0 8px">
      <select name="id" required style="width:auto">
        <?php foreach ($rows as $w): ?>
          <option value="<?= (int)$w['id'] ?>"><?= e(($w['kind'] === 'GROUP' ? 'Group · ' : 'Page · ')
            . ($w['name'] !== '' ? $w['name'] : $w['slug'])) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="url" name="purl" placeholder="Post link (optional)" style="flex:1;min-width:220px">
      <input type="date" name="psaid" style="width:auto" title="When it was posted (optional)">
    </div>
    <div class="field" style="margin:0 0 8px">
      <textarea name="ptext" rows="3" required placeholder="The post's text — paste it as you saw it"></textarea>
    </div>
    <div class="toolbar" style="gap:8px;flex-wrap:wrap;margin:0">
      <input type="text" name="pauthor" placeholder="Who posted (optional)" style="width:180px">
      <select name="pbrand" style="width:auto">
        <option value="0">About which brand? (optional)</option>
        <?php foreach ($brands as $b): ?>
          <option value="<?= (int)$b['id'] ?>"><?= e((string)$b['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="psent" style="width:auto">
        <option value="">Sentiment?</option>
        <option value="POS">Positive</option><option value="NEU">Neutral</option><option value="NEG">Negative</option>
      </select>
      <select name="ptag" style="width:auto">
        <option value="">Type?</option>
        <?php foreach (['COMPLAINT' => 'Complaint', 'LEAD' => 'Buyer', 'QUESTION' => 'Question',
                        'PRAISE' => 'Praise', 'OTHER' => 'Other'] as $v => $t): ?>
          <option value="<?= $v ?>"><?= $t ?></option>
        <?php endforeach; ?>
      </select>
      <span class="toolbar__sp"></span>
      <button class="btn btn--dark">Log it as a mention</button>
    </div>
  </form>
</details>
<?php endif; ?>

<details class="post" style="padding:14px 16px;margin:18px 0 0">
  <summary style="cursor:pointer;font-weight:600">Import rival posts from Fanpage Karma or Metricool</summary>
  <p class="muted" style="font-size:11.5px;margin:8px 0 10px">
    The free Fanpage Karma account tracks rival Pages; its dashboard exports as CSV
    (Export → CSV, a zip of files). Unzip it and upload the post files here —
    <em>Best competitor posts</em>, <em>Weakest competitor posts</em>, or any file with a
    Post-ID column. Metricool's competitor CSV export is understood too. Rival Facebook posts
    then appear in the list above and under <a href="competitor-posts.php">Competitor posts</a>,
    next to the same rivals' YouTube videos, with the interaction rate carried in the title;
    each import also puts the rival Pages on the watchlist automatically. Re-uploading the
    same file is safe — posts converge on their id. A weekly two-minute habit until Meta's
    PPCA approval makes it automatic.
  </p>
  <form method="post" enctype="multipart/form-data" class="toolbar" style="margin:0;gap:8px">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="do" value="fpk">
    <input type="file" name="csvs[]" accept=".csv" multiple required style="flex:1;min-width:260px">
    <button class="btn btn--dark">Import posts</button>
  </form>
</details>

<?php shell_foot();
