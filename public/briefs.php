<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale. Nothing was saved.'; $tone = 'bad';
    } elseif (($_POST['do'] ?? '') === 'new') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') { $msg = 'A brief needs a name.'; $tone = 'bad'; }
        else {
            $plats = array_values(array_filter((array)($_POST['platforms'] ?? [])));
            Db::run("INSERT INTO sl_brief (sbu_id, name, topic, type, platforms, body, created_by)
                     VALUES (?,?,?,?,?,?,?)",
                [$scope[0] ?? null, $name, (string)($_POST['topic'] ?? ''),
                 (string)($_POST['type'] ?? 'CAMPAIGN'), implode(',', $plats),
                 (string)($_POST['body'] ?? ''), (string)(Auth::user()['full_name'] ?? '')]);
            $msg = 'Brief created.';
        }
    } elseif (($_POST['do'] ?? '') === 'delete') {
        Db::run("DELETE FROM sl_brief WHERE id = ?", [(int)($_POST['id'] ?? 0)]);
        $msg = 'Brief deleted.'; $tone = 'warn';
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$sql = "SELECT * FROM sl_brief WHERE 1=1";
$args = [];
if ($q !== '') { $sql .= " AND (name LIKE ? OR topic LIKE ?)"; $args[] = "%$q%"; $args[] = "%$q%"; }
if ($scope) { $sql .= ' AND (sbu_id IS NULL OR sbu_id IN (' . implode(',', array_map('intval', $scope)) . '))'; }
// The unit you are looking at, not merely the units you may look at.
// sbu_id IS NULL is a group-wide brief and belongs to all of them.
if (($unit = Unit::id()) > 0) { $sql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $args[] = $unit; }
$briefs = Db::rows($sql . " ORDER BY created_at DESC", $args);

$typeTone = ['CRISIS' => 'neg', 'CAMPAIGN' => 'neu', 'ADVOCACY' => 'pos', 'INFLUENCER' => 'warn', 'CONTENT' => ''];

shell_head('Briefs', 'briefs.php', ['Action']);
?>

<h1>Briefs</h1>
<p class="lede">
  A brief turns something the listening found into instructions somebody can act on —
  what happened, what we are saying about it, on which channels, and what not to say.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<div class="toolbar">
  <form method="get" style="display:flex;gap:7px">
    <input type="text" name="q" value="<?= e($q) ?>" placeholder="Search briefs…" style="width:220px">
    <button class="btn btn--ghost btn--sm" type="submit">Search</button>
  </form>
  <span class="toolbar__sp"></span>
  <details style="position:relative">
    <summary class="btn btn--dark" style="list-style:none;display:inline-block">+ New brief</summary>
    <div class="sidebox" style="position:absolute;right:0;top:calc(100% + 6px);width:420px;z-index:25;box-shadow:0 12px 34px rgba(0,0,0,.18)">
      <form method="post">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="do" value="new">
        <div class="field"><label for="bn">Name</label>
          <input type="text" id="bn" name="name" required placeholder="Rod availability response — Mirpur"></div>
        <div class="field"><label for="bt">Topic</label>
          <input type="text" id="bt" name="topic" placeholder="Crisis on Facebook"></div>
        <div class="field"><label for="by">Type</label>
          <select id="by" name="type">
            <?php foreach (['CRISIS','CAMPAIGN','ADVOCACY','INFLUENCER','CONTENT'] as $t): ?>
              <option value="<?= $t ?>"><?= ucfirst(strtolower($t)) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="field"><label>Platforms</label>
          <div style="display:flex;flex-wrap:wrap;gap:9px">
            <?php foreach (BrandRegistry::platforms() as $p): ?>
              <label style="display:flex;gap:5px;align-items:center;font-size:12px;text-transform:none;letter-spacing:0;color:var(--ink-2)">
                <input type="checkbox" name="platforms[]" value="<?= e((string)$p['code']) ?>" style="width:auto">
                <?= e((string)$p['name']) ?></label>
            <?php endforeach; ?>
          </div></div>
        <div class="field"><label for="bb">The brief</label>
          <textarea id="bb" name="body" placeholder="What happened, what we are saying, and what must not be said."></textarea></div>
        <button class="btn" type="submit">Create brief</button>
      </form>
    </div>
  </details>
</div>

<?php card_open(count($briefs) . ' brief(s)', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Name</th><th>Topic</th><th>Type</th><th>Created on</th><th>By</th><th>Platforms</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($briefs as $b): ?>
        <tr>
          <td><strong><?= e((string)$b['name']) ?></strong>
            <?php if ($b['body']): ?><br><span class="muted" style="font-size:11.5px"><?= e(mb_substr((string)$b['body'], 0, 130)) ?></span><?php endif; ?>
          </td>
          <td class="muted" style="font-size:12px"><?= e((string)$b['topic']) ?: '—' ?></td>
          <td><span class="pill pill--<?= $typeTone[(string)$b['type']] ?? '' ?>"><?= e(ucfirst(strtolower((string)$b['type']))) ?></span></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('M j, g:i A', strtotime((string)$b['created_at']))) ?></td>
          <td style="font-size:12px"><?= e((string)$b['created_by']) ?: '—' ?></td>
          <td style="font-size:11.5px">
            <?php foreach (array_filter(explode(',', (string)$b['platforms'])) as $p): ?>
              <span class="pill"><?= e($p) ?></span>
            <?php endforeach; ?>
          </td>
          <td>
            <form method="post" onsubmit="return confirm('Delete this brief?')">
              <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
              <input type="hidden" name="do" value="delete">
              <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
              <button class="btn btn--ghost btn--sm" type="submit">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$briefs): ?><tr><td colspan="7" class="muted">No briefs yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
