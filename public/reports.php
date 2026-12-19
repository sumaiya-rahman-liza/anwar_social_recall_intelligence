<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale.'; $tone = 'bad';
    } elseif (($_POST['do'] ?? '') === 'new') {
        $name = trim((string)($_POST['name'] ?? ''));
        $widgets = array_values(array_filter((array)($_POST['widgets'] ?? [])));
        if ($name === '') { $msg = 'A report needs a name.'; $tone = 'bad'; }
        else {
            Db::run("INSERT INTO sl_report (sbu_id, name, created_by, widgets, spec) VALUES (?,?,?,?,?)",
                [$scope[0] ?? null, $name, (string)(Auth::user()['full_name'] ?? ''), count($widgets),
                 json_encode(['widgets' => $widgets], JSON_UNESCAPED_SLASHES)]);
            $msg = 'Report saved.';
        }
    } elseif (($_POST['do'] ?? '') === 'delete') {
        Db::run("DELETE FROM sl_report WHERE id = ?", [(int)($_POST['id'] ?? 0)]);
        $msg = 'Report deleted.'; $tone = 'warn';
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$sql = "SELECT * FROM sl_report WHERE 1=1";
$args = [];
if ($q !== '') { $sql .= " AND name LIKE ?"; $args[] = "%$q%"; }
if ($scope) $sql .= ' AND (sbu_id IS NULL OR sbu_id IN (' . implode(',', array_map('intval', $scope)) . '))';
$reports = Db::rows($sql . " ORDER BY created_at DESC", $args);

/* The widgets a report may be built from. Each maps to a screen that
   already exists, so a report is a saved selection, not a second
   implementation of the same chart. */
$catalogue = [
    'headline'    => ['Headline figures', 'Mentions, share of voice, reach, negative volume'],
    'nps'         => ['Net sentiment (NPS)', 'Positive minus negative, over time'],
    'sov_donut'   => ['Share of voice', 'Donut against every tracked competitor'],
    'sov_time'    => ['Share of voice over time', 'Daily lines, top 7 brands'],
    'sentiment'   => ['Sentiment over time', 'Positive / neutral / negative daily'],
    'platforms'   => ['Channel breakdown', 'Mentions and sentiment per platform'],
    'topics'      => ['Topics by engagement', 'Stacked columns'],
    'keywords'    => ['Trending keywords', 'Word cloud, Bangla and English'],
    'communities' => ['Top communities', 'Groups carrying the conversation'],
    'voices'      => ['Top voices', 'People driving mentions'],
    'media'       => ['Press coverage', 'Outlets and tone'],
    'coverage'    => ['Tracking coverage', 'How much of each market we can actually see'],
];

shell_head('Custom reports', 'reports.php');
?>

<h1>Custom reports</h1>
<p class="lede">
  A saved selection of the widgets on the other screens, so the same view can be pulled up
  each week without re-applying filters. Reports read live data — they are a saved question,
  not a frozen answer.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<div class="toolbar">
  <form method="get" style="display:flex;gap:7px">
    <input type="text" name="q" value="<?= e($q) ?>" placeholder="Search reports…" style="width:220px">
    <button class="btn btn--ghost btn--sm" type="submit">Search</button>
  </form>
  <span class="toolbar__sp"></span>
  <details style="position:relative">
    <summary class="btn btn--dark" style="list-style:none;display:inline-block">+ Create a report</summary>
    <div class="sidebox" style="position:absolute;right:0;top:calc(100% + 6px);width:460px;z-index:25;max-height:70vh;overflow:auto;box-shadow:0 12px 34px rgba(0,0,0,.18)">
      <form method="post">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="do" value="new">
        <div class="field"><label for="rn">Report name</label>
          <input type="text" id="rn" name="name" required placeholder="Executive summary"></div>
        <div class="field"><label>Widgets</label>
          <div style="display:flex;flex-direction:column;gap:6px">
            <?php foreach ($catalogue as $k => [$t, $d]): ?>
              <label style="display:flex;gap:8px;align-items:flex-start;font-size:12.5px;text-transform:none;letter-spacing:0;color:var(--ink-2)">
                <input type="checkbox" name="widgets[]" value="<?= e($k) ?>" style="width:auto;margin-top:2px">
                <span><strong style="color:var(--ink)"><?= e($t) ?></strong><br>
                  <span class="muted" style="font-size:11.5px"><?= e($d) ?></span></span>
              </label>
            <?php endforeach; ?>
          </div></div>
        <button class="btn" type="submit">Save report</button>
      </form>
    </div>
  </details>
</div>

<?php card_open(count($reports) . ' report(s)', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Name</th><th>Created by</th><th>Date created</th><th>Last modified</th>
                 <th class="n">Widgets</th><th>Contents</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($reports as $r):
        $spec = $r['spec'] ? json_decode((string)$r['spec'], true) : null;
        $ws = $spec['widgets'] ?? []; ?>
        <tr>
          <td><strong><?= e((string)$r['name']) ?></strong></td>
          <td><span class="pill"><?= e((string)$r['created_by']) ?: '—' ?></span></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('D, M j, g:i A', strtotime((string)$r['created_at']))) ?></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('D, M j, g:i A', strtotime((string)$r['updated_at']))) ?></td>
          <td class="n"><?= (int)$r['widgets'] ?></td>
          <td style="font-size:11.5px;max-width:34ch">
            <?php if ($ws): foreach (array_slice($ws, 0, 4) as $wk): ?>
              <span class="pill"><?= e($catalogue[$wk][0] ?? $wk) ?></span>
            <?php endforeach; if (count($ws) > 4): ?>
              <span class="muted">+<?= count($ws) - 4 ?> more</span>
            <?php endif; else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td style="white-space:nowrap">
            <a class="btn btn--ghost btn--sm" href="index.php">View</a>
            <form method="post" style="display:inline" onsubmit="return confirm('Delete this report?')">
              <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
              <input type="hidden" name="do" value="delete">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button class="btn btn--ghost btn--sm" type="submit">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$reports): ?><tr><td colspan="7" class="muted">No reports saved yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php card_open('What a report can contain', 'every widget is live on one of the screens'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Widget</th><th>What it shows</th><th>Lives on</th></tr></thead>
      <tbody>
      <?php
      $where = ['headline' => 'Overview', 'nps' => 'Brand health', 'sov_donut' => 'Competitors',
                'sov_time' => 'Competitors', 'sentiment' => 'Brand health', 'platforms' => 'Mentions',
                'topics' => 'Overview', 'keywords' => 'Trends', 'communities' => 'Community',
                'voices' => 'Community', 'media' => 'Media', 'coverage' => 'Setup'];
      $page = ['Overview' => 'index.php', 'Brand health' => 'brand-health.php', 'Competitors' => 'competitors.php',
               'Mentions' => 'mentions.php', 'Trends' => 'trends.php', 'Community' => 'community.php',
               'Media' => 'media.php', 'Setup' => 'setup.php'];
      foreach ($catalogue as $k => [$t, $d]): $w = $where[$k] ?? ''; ?>
        <tr>
          <td><strong><?= e($t) ?></strong></td>
          <td class="muted"><?= e($d) ?></td>
          <td><a href="<?= e($page[$w] ?? 'index.php') ?>"><?= e($w) ?> →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
