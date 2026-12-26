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
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $to = (string)($_POST['to'] ?? '');
        if ($id && in_array($to, ['NEEDS_ACTION', 'ACTION_TAKEN', 'COMPLETED'], true)) {
            Db::run("UPDATE sl_opportunity
                        SET status = ?,
                            acted_at     = IF(? IN ('ACTION_TAKEN','COMPLETED'), COALESCE(acted_at, NOW()), NULL),
                            completed_at = IF(? = 'COMPLETED', NOW(), NULL),
                            assigned_to  = IF(? = 'NEEDS_ACTION', '', COALESCE(NULLIF(assigned_to,''), ?))
                      WHERE id = ?",
                [$to, $to, $to, $to, (string)(Auth::user()['full_name'] ?? 'Unassigned'), $id]);
            $msg = 'Moved.';
        }
    }
}

$cols  = Insights::opportunities($scope);
$view  = ($_GET['view'] ?? 'board') === 'table' ? 'table' : 'board';
$token = Auth::token();

$meta = [
    'NEEDS_ACTION' => ['Needs action', 'var(--critical)'],
    'ACTION_TAKEN' => ['Action taken', 'var(--series-1)'],
    'COMPLETED'    => ['Completed',    'var(--good)'],
];

$arms = BrandRegistry::arms(Unit::id());
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
shell_head('Opportunities', 'opportunities.php', ['Action']);
?>

<h1>Opportunities</h1>
<p class="lede">
  Things worth doing that the listening data found — a trend moving against us, a question
  nobody answered, a customer story worth amplifying. Three columns, because that is how
  the work actually moves.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<div class="toolbar">
  <div class="tabs">
    <a href="opportunities.php?view=board" class="<?= $view === 'board' ? 'is-active' : '' ?>">Board</a>
    <a href="opportunities.php?view=table" class="<?= $view === 'table' ? 'is-active' : '' ?>">Table</a>
  </div>
  <span class="toolbar__sp"></span>
  <span class="muted" style="font-size:12px">
    <?= (int)count($cols['NEEDS_ACTION']) ?> waiting ·
    <?= (int)count($cols['ACTION_TAKEN']) ?> in hand ·
    <?= (int)count($cols['COMPLETED']) ?> done
  </span>
</div>

<?php if ($view === 'board'): ?>
<div class="kan">
  <?php foreach ($meta as $status => [$label, $colour]): ?>
    <div class="kan__col">
      <div class="kan__h"><i style="background:<?= $colour ?>"></i><?= e($label) ?><b><?= count($cols[$status]) ?></b></div>

      <?php foreach ($cols[$status] as $o): ?>
        <article class="kan__card">
          <div class="kan__kind"><?= e(ucfirst(strtolower((string)$o['kind']))) ?> on <?= e((string)$o['platform']) ?></div>
          <h3 class="kan__t"><?php if (!empty($o['source_url'])): ?><a href="<?= e((string)$o['source_url']) ?>" target="_blank" rel="noopener"><?= e((string)$o['title']) ?> ↗</a><?php else: ?><?= e((string)$o['title']) ?><?php endif; ?></h3>
          <p class="kan__b"><?= e((string)$o['body']) ?></p>
          <div class="kan__meta">
            <?php if ($o['brand_name']): ?><span class="pill"><?= e($bn($o['brand_id'] ?? 0, $o['brand_name'])) ?></span><?php endif; ?>
            <?= riskPill((string)$o['risk']) ?>
            <span class="pill pill--<?= $o['relevance'] === 'STRONG' ? 'pos' : 'neu' ?>">
              <?= e(ucfirst(strtolower((string)$o['relevance']))) ?> relevance</span>
            <?php if ($o['assigned_to']): ?><span class="pill"><?= e((string)$o['assigned_to']) ?></span><?php endif; ?>
            <?php if ((int)$o['comments_n']): ?><span class="pill"><?= (int)$o['comments_n'] ?> comments</span><?php endif; ?>
          </div>
          <div class="kan__meta" style="margin-top:8px">
            <span class="muted" style="font-size:10.5px">
              <?= $status === 'COMPLETED' && $o['completed_at'] ? 'Completed ' . e(date('M j, g:i A', strtotime((string)$o['completed_at'])))
                 : ($status === 'ACTION_TAKEN' && $o['acted_at'] ? 'Action taken ' . e(date('M j, g:i A', strtotime((string)$o['acted_at'])))
                 : 'Created ' . e(date('M j, g:i A', strtotime((string)$o['created_at'])))) ?>
            </span>
            <span style="flex:1"></span>
            <form method="post" style="display:flex;gap:4px">
              <input type="hidden" name="_t" value="<?= e($token) ?>">
              <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
              <?php foreach ($meta as $s2 => [$l2, $c2]): if ($s2 === $status) continue; ?>
                <button class="btn btn--ghost btn--sm" name="to" value="<?= $s2 ?>"
                        title="Move to <?= e($l2) ?>"><?= e($s2 === 'NEEDS_ACTION' ? 'Reopen' : ($s2 === 'ACTION_TAKEN' ? 'Take' : 'Done')) ?></button>
              <?php endforeach; ?>
            </form>
          </div>
        </article>
      <?php endforeach; ?>

      <?php if (!$cols[$status]): ?>
        <p class="muted" style="font-size:12px;padding:6px 2px">Nothing here.</p>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<?php else: ?>
<?php card_open('All opportunities', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Status</th><th>Kind</th><th>Opportunity</th><th>Brand</th>
                 <th>Risk</th><th>Relevance</th><th>Assigned</th><th>Created</th><th>Proof</th></tr></thead>
      <tbody>
      <?php foreach ($meta as $status => [$label, $colour]): ?>
        <?php foreach ($cols[$status] as $o): ?>
          <tr>
            <td><span class="pill" style="border-color:<?= $colour ?>;color:<?= $colour ?>"><?= e($label) ?></span></td>
            <td class="muted" style="font-size:11.5px"><?= e(ucfirst(strtolower((string)$o['kind']))) ?></td>
            <td style="max-width:52ch"><strong><?= e((string)$o['title']) ?></strong>
              <br><span class="muted" style="font-size:11.5px"><?= e(mb_substr((string)$o['body'], 0, 150)) ?></span></td>
            <td style="font-size:12px"><?= ($o['brand_name'] ?? null) === null ? '—' : e($bn($o['brand_id'] ?? 0, $o['brand_name'])) ?></td>
            <td><?= riskPill((string)$o['risk']) ?></td>
            <td><?= e(ucfirst(strtolower((string)$o['relevance']))) ?></td>
            <td style="font-size:12px"><?= e((string)$o['assigned_to']) ?: '—' ?></td>
            <td class="muted" style="font-size:11.5px"><?= e(date('d M', strtotime((string)$o['created_at']))) ?></td>
            <td><?= evidenceLink($o['source_url'] ?? null) ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>
<?php endif; ?>

<?php shell_foot();
