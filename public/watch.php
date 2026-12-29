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
?>

<?php shell_foot();
