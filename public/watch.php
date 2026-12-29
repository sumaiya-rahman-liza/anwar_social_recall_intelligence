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
  description, size, and what changed, re-read every hour with a daily history. Group
  <em>posts</em> are unreadable by every app (Meta retired that API in 2024); rival Pages'
  posts unlock the day Meta grants Page Public Content Access<?= $ppca ? ' — which is ON' : '' ?>.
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
         . 'rival Pages, dealer groups, trade communities, anything on facebook.com.', 'info');
}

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
  <summary style="cursor:pointer;font-weight:600">Import rival posts from Fanpage Karma</summary>
  <p class="muted" style="font-size:11.5px;margin:8px 0 10px">
    The free Fanpage Karma account tracks rival Pages; its dashboard exports as CSV
    (Export → CSV, a zip of files). Unzip it and upload the post files here —
    <em>Best competitor posts</em>, <em>Weakest competitor posts</em>, or any file with a
    Post-ID column. Rival Facebook posts then appear under
    <a href="competitor-posts.php">Competitor posts</a>, next to the same rivals' YouTube
    videos, with the interaction rate carried in the title. Re-uploading the same file is
    safe — posts converge on their id. A weekly two-minute habit until Meta's PPCA approval
    makes it automatic.
  </p>
  <form method="post" enctype="multipart/form-data" class="toolbar" style="margin:0;gap:8px">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="do" value="fpk">
    <input type="file" name="csvs[]" accept=".csv" multiple required style="flex:1;min-width:260px">
    <button class="btn btn--dark">Import posts</button>
  </form>
</details>

<?php shell_foot();
