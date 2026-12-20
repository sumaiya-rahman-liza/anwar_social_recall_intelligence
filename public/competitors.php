<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);
$prev  = Insights::previous($f);

$sov     = Insights::shareOfVoice($f);
$sovPrev = Insights::shareOfVoice($prev);
$overTime= Insights::sovOverTime($f, 7);
$demoN   = Insights::demoCount($f);

$total     = max(1, array_sum(array_column($sov, 'mentions')));
$totalPrev = max(1, array_sum(array_column($sovPrev, 'mentions')));
$prevById  = [];
foreach ($sovPrev as $b) $prevById[(int)$b['id']] = $b;

/* our aggregate share, and the gap to whoever leads */
$ourNow = 0; $ourWas = 0; $ourBest = null;
foreach ($sov as $b) if ($b['kind'] === 'OWN') { $ourNow += (int)$b['mentions']; $ourBest ??= $b; }
foreach ($sovPrev as $b) if ($b['kind'] === 'OWN') $ourWas += (int)$b['mentions'];
$ourShare  = round(100 * $ourNow / $total, 1);
$ourShareW = round(100 * $ourWas / $totalPrev, 1);

$leader = $sov[0] ?? null;
$next = null;
foreach ($sov as $b) { if ($b['kind'] !== 'OWN') { $next = $b; break; } }

/* share of POSITIVE conversation — who people actually like */
$posRank = $sov;
usort($posRank, static fn($a, $b) => (int)$b['pos'] <=> (int)$a['pos']);
$totalPos = max(1, array_sum(array_column($sov, 'pos')));
$ourPos = 0;
foreach ($sov as $b) if ($b['kind'] === 'OWN') $ourPos += (int)$b['pos'];
$ourPosShare = round(100 * $ourPos / $totalPos, 1);
$ourPosRank = 1;
foreach ($posRank as $i => $b) if ($b['kind'] === 'OWN') { $ourPosRank = $i + 1; break; }

/* biggest mover */
$mover = null;
foreach ($sov as $b) {
    $nowPct = 100 * (int)$b['mentions'] / $total;
    $wasPct = isset($prevById[(int)$b['id']]) ? 100 * (int)$prevById[(int)$b['id']]['mentions'] / $totalPrev : 0;
    $d = $nowPct - $wasPct;
    if ($mover === null || $d > $mover['d']) $mover = ['name' => $b['name'], 'd' => $d];
}

shell_head('Competitors', 'competitors.php', ['Intelligence']);
?>

<h1>Competitors — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Our share of the conversation against every brand in the register. Engagement and mention
  counts here are <strong>measured for everyone</strong> — they are public on every platform.
  Reach is the one figure that is not, and it is labelled wherever it appears.
</p>

<?php filterBar($f); ?>
<?php demoBanner($demoN, $f); ?>

<div class="grid g2">

  <?php card_open('Share of voice', 'by mention volume'); ?>
    <div class="strip">
      <?php
      miniStat('Your share', pct($ourShare), pointsChip($ourShare - $ourShareW));
      if ($leader && $ourBest && (int)$leader['id'] === (int)$ourBest['id'] && $next) {
          miniStat('Lead over next', '+' . number_format($ourShare - 100 * (int)$next['mentions'] / $total, 1) . ' pts',
              '<span class="chip chip--flat">' . e((string)$next['name']) . '</span>');
      } elseif ($leader) {
          miniStat('Behind', e((string)$leader['name']),
              '<span class="chip chip--down">−' . number_format(100 * (int)$leader['mentions'] / $total - $ourShare, 1) . ' pts</span>');
      }
      miniStat('Brands tracked', (string)count($sov));
      ?>
    </div>
    <?php
    $slices = [];
    foreach (array_slice($sov, 0, 7) as $i => $b) {
        $slices[] = ['label' => $b['name'], 'value' => (int)$b['mentions'],
                     'colour' => $b['kind'] === 'OWN' ? Chart::SERIES[0] : Chart::colour($i + 1)];
    }
    $rest = array_slice($sov, 7);
    if ($rest) $slices[] = ['label' => 'Other (' . count($rest) . ')',
                            'value' => array_sum(array_column($rest, 'mentions')), 'colour' => Chart::NEUTRAL];
    echo Chart::donut($slices, 'your share of voice', pct($ourShare));
    echo Chart::legend(array_map(static fn($s) => ['name' => $s['label'], 'colour' => $s['colour']], $slices));
    ?>
  <?php card_close(); ?>

  <?php card_open('Share of positive conversation', 'who the market actually likes'); ?>
    <div class="strip">
      <?php
      miniStat('Your share of positive', pct($ourPosShare));
      miniStat('Rank', $ourPosRank . ' of ' . count($sov));
      if (($posRank[0] ?? null) && $posRank[0]['kind'] !== 'OWN') {
          miniStat('Leader', e((string)$posRank[0]['name']),
              '<span class="chip chip--flat">' . pct(round(100 * (int)$posRank[0]['pos'] / $totalPos, 1)) . '</span>');
      }
      ?>
    </div>
    <?= Chart::rankBars(array_map(static fn($b) => [
        'label' => $b['name'],
        'value' => round(100 * (int)$b['pos'] / $totalPos, 1),
        'is_own' => $b['kind'] === 'OWN',
        'sub' => num($b['pos']) . ' positive of ' . num($b['mentions']),
        'href' => 'brand.php?id=' . (int)$b['id'] . '&' . fq($f),
    ], array_slice($posRank, 0, 9)), ['format' => 'pct']) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      Being loudest and being best-liked are different things. A brand above us here is
      winning goodwill we are not.
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('Share of voice over time', 'daily, top 7 brands'); ?>
  <div class="strip">
    <?php
    miniStat('Your share', pct($ourShare), pointsChip($ourShare - $ourShareW));
    if ($mover) miniStat('Biggest gain', e((string)$mover['name']), pointsChip(round($mover['d'], 1)));
    miniStat('Brands on chart', (string)count($overTime['series']));
    ?>
  </div>
  <?= Chart::line($overTime['labels'], $overTime['series'], ['height' => 260, 'min' => 0]) ?>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    Each line is that brand's percentage of the day's total conversation, so they sum to 100%
    on any given day. A day nobody posted is a break in the line, not a zero.
  </p>
<?php card_close(); ?>

<?php card_open('Competitive standing', 'every brand, this period'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Brand</th><th>Company</th><th class="n">Mentions</th><th class="n">Share</th>
        <th class="n">Change</th><th class="n">Positive</th><th class="n">Engagement</th>
        <th class="n">Avg. eng.</th><th class="n">Est. reach</th><th>Reach is</th>
      </tr></thead>
      <tbody>
      <?php foreach ($sov as $b):
        $own = $b['kind'] === 'OWN';
        $m = max(1, (int)$b['mentions']);
        $nowPct = round(100 * (int)$b['mentions'] / $total, 1);
        $wasPct = isset($prevById[(int)$b['id']])
            ? round(100 * (int)$prevById[(int)$b['id']]['mentions'] / $totalPrev, 1) : null;
        $full = BrandRegistry::brand((int)$b['id']);
      ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td><a href="brand.php?id=<?= (int)$b['id'] ?>&<?= e(fq($f)) ?>"><?= e((string)$b['name']) ?></a></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)($full['company'] ?? '')) ?: '—' ?></td>
          <td class="n"><?= num($b['mentions']) ?></td>
          <td class="n"><strong><?= pct($nowPct) ?></strong></td>
          <td class="n"><?= $wasPct === null ? '—' : pointsChip(round($nowPct - $wasPct, 1)) ?></td>
          <td class="n"><?= pct(round(100 * (int)$b['pos'] / $m, 1)) ?></td>
          <td class="n"><?= num($b['engagement']) ?></td>
          <td class="n"><?= number_format((int)$b['engagement'] / $m, 1) ?></td>
          <td class="n"><?= num($b['reach']) ?></td>
          <td><?= $own ? provenance('MEASURED') : provenance('ESTIMATED') ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$sov): ?><tr><td colspan="10" class="muted">No data in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php notice('<strong>Why the last two columns differ.</strong> Mentions, engagement and '
    . 'positive share are measured for every brand on this table, ours and theirs — that data is '
    . 'public. Reach is not: no platform reports a competitor\'s reach to anyone. '
    . ReachModel::caveat('FACEBOOK'), 'info'); ?>
<?php card_close(); ?>

<?php shell_foot();
