<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$audit  = aiAudit();
$audits = AiRecall::audits(Unit::id() ?: null, 40);
$engines = [];
foreach (AiEngine::all() as $e) $engines[(string)$e['code']] = $e;

/* Visibility over time — the figure worth watching, because a single
   run is a sample and a trend is a measurement. Two lines: the unit's
   own brands (strict, the headline) and any Anwar brand (the family
   read the series has always plotted). */
$labels = []; $points = []; $unitPoints = []; $haveUnit = false;
foreach (array_reverse($audits) as $a) {
    if ($a['visibility'] === null) continue;
    $labels[] = date('j M', strtotime((string)$a['started_at']));
    $points[] = (float)$a['visibility'];
    $u = $a['visibility_unit'] ?? null;
    if ($u !== null) $haveUnit = true;
    $unitPoints[] = $u === null ? (float)$a['visibility'] : (float)$u;
}

shell_head('Audits', 'ai-audits.php', ['AI Recall']);
aiNav('ai-audits.php', $audit);
?>

<h1>Audits — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Every measurement run, newest first. These engines are non-deterministic: two runs of the
  same questions differ. <strong>A trend across audits is worth far more than any single
  run</strong>, which is why they are all kept.
</p>

<?php aiReadiness($audit); ?>

<?php if (count($points) >= 2): ?>
  <?php card_open('Our visibility over time', 'share of answers naming us, per audit'); ?>
    <?= Chart::line($labels, $haveUnit ? [[
        'name' => Unit::name() . ' %', 'points' => $unitPoints, 'colour' => Chart::SERIES[0],
    ], [
        'name' => 'Any Anwar brand %', 'points' => $points, 'colour' => Chart::SERIES[1],
    ]] : [[
        'name' => 'Visibility %', 'points' => $points, 'colour' => Chart::SERIES[0],
    ]], ['height' => 280, 'min' => 0]) ?>
  <?php card_close(); ?>
<?php endif; ?>

<?php card_open(count($audits) . ' audit(s)', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Audit</th><th>State</th><th>Run</th><th>Engines</th>
        <th class="n">Questions</th><th class="n">Answers</th>
        <th class="n">Named <?= e(Unit::name()) ?></th><th class="n">Any Anwar</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($audits as $a):
        $isCur = $audit && (int)$a['id'] === (int)$audit['id'];
        $codes = array_filter(explode(',', (string)$a['engines'])); ?>
        <tr<?= $isCur ? ' class="is-own"' : '' ?>>
          <td><strong><?= e((string)$a['label']) ?></strong></td>
          <td><?php
            echo match ((string)$a['state']) {
                'MEASURED' => '<span class="pill pill--pos">Measured</span>',
                'RUNNING'  => '<span class="pill pill--neu">Running</span>',
                default    => '<span class="pill pill--neg">Failed</span>',
            }; ?></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(ago((string)$a['started_at'])) ?></td>
          <td style="font-size:11.5px">
            <?php foreach ($codes as $c): ?>
              <span class="pill"><?= e((string)($engines[$c]['name'] ?? $c)) ?></span>
            <?php endforeach; ?>
            <?php if (!$codes): ?><span class="muted">not asked yet</span><?php endif; ?>
          </td>
          <td class="n"><?= (int)$a['questions_n'] ?></td>
          <td class="n"><?= (int)$a['answers_n'] ?: '<span class="muted">none yet</span>' ?></td>
          <td class="n">
            <?php if (($a['visibility_unit'] ?? null) === null): ?>
              <span class="muted"><?= $a['visibility'] === null ? 'not measured' : 'older audit' ?></span>
            <?php else: ?>
              <strong><?= pct($a['visibility_unit']) ?></strong>
            <?php endif; ?>
          </td>
          <td class="n">
            <?= $a['visibility'] === null ? '<span class="muted">not measured</span>' : pct($a['visibility']) ?>
          </td>
          <td><a href="ai.php?audit=<?= (int)$a['id'] ?>">Open →</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$audits): ?>
        <tr><td colspan="9" class="muted">No audit has been run yet.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:11px">
    These shares pool a whole audit into one figure. Open an audit for the rate per question
    and per engine, which is where the useful detail is.
  </p>
<?php card_close(); ?>

<?php card_open('Engines', 'what is connected'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Engine</th><th>Model</th><th>Browses the web</th><th>State</th><th>Last error</th></tr></thead>
      <tbody>
      <?php foreach (AiEngine::all() as $e): ?>
        <tr>
          <td><strong><?= e((string)$e['name']) ?></strong></td>
          <td class="muted" style="font-family:var(--mono);font-size:11.5px"><?= e((string)$e['model']) ?></td>
          <td><?= (int)$e['browses'] === 1
                 ? '<span class="pill pill--pos">Yes — cites sources</span>'
                 : '<span class="pill">No — answers from training</span>' ?></td>
          <td><?= $e['status'] === 'ACTIVE'
                 ? '<span class="pill pill--pos">Connected</span>'
                 : '<span class="pill">No key</span>' ?></td>
          <td class="muted" style="font-size:11.5px;max-width:44ch"><?= e((string)$e['last_error']) ?: '—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:11px">
    Keys are added on <a href="setup.php">Setup</a>. <strong>Browsing engines are the valuable
    ones for Citations</strong> — the rest name brands without telling you where they read about
    them.
  </p>
<?php card_close(); ?>

<?php shell_foot();
