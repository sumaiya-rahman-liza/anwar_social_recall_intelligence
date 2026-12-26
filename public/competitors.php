<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);
// "Akij" alone does not say WHICH Akij fights this unit; the arm map
// does ('Akij Plastics' here, 'Akij Cement' next door). Every brand
// name printed on this per-unit screen passes through it.
$arms = BrandRegistry::arms((int)($f['unit'] ?? 0));
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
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
<?php emptyHint($f, 'mentions', count($sov)); ?>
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
        $slices[] = ['label' => $bn($b['id'], $b['name']), 'value' => (int)$b['mentions'],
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
          miniStat('Leader', e($bn($posRank[0]['id'], $posRank[0]['name'])),
              '<span class="chip chip--flat">' . pct(round(100 * (int)$posRank[0]['pos'] / $totalPos, 1)) . '</span>');
      }
      ?>
    </div>
    <?= Chart::rankBars(array_map(static fn($b) => [
        'label' => $bn($b['id'], $b['name']),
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
  <?= Chart::line($overTime['labels'], $overTime['series'], ['height' => 360, 'min' => 0]) ?>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    Each line is that brand's percentage of the day's total conversation, so they sum to 100%
    on any given day. A day nobody posted is a break in the line, not a zero.
  </p>
<?php card_close(); ?>

<div class="grid g2">

  <?php card_open('Competitor sentiment comparison', 'hover a bar for the detail'); ?>
    <?php
    /* Ranked by NEGATIVE share, lowest first: the brand the market
       complains about least is the one to beat, and that is not the
       same brand as the one with the most mentions. */
    $sent = array_values(array_filter($sov, static fn($b) => (int)$b['mentions'] >= 3));
    foreach ($sent as $i => $b) {
        $m = max(1, (int)$b['mentions']);
        $pos = (int)$b['pos'];
        $neg = (int)Db::one("SELECT COUNT(*) FROM sl_mention m WHERE m.brand_id = ?
                              AND m.said_at >= ? AND m.said_at < (? + INTERVAL 1 DAY)
                              AND m.sentiment = 'NEG'",
                            [(int)$b['id'], $f['from'], $f['to']], 0);
        $sent[$i]['neg']     = $neg;
        $sent[$i]['neu']     = max(0, $m - $pos - $neg);
        $sent[$i]['neg_pct'] = round(100 * $neg / $m, 1);
        $sent[$i]['pos_pct'] = round(100 * $pos / $m, 1);
        $sent[$i]['neu_pct'] = round(100 * $sent[$i]['neu'] / $m, 1);
    }
    usort($sent, static fn($a, $b) => $a['neg_pct'] <=> $b['neg_pct']);

    $best = $sent[0] ?? null;
    $ourRow = null; $ourRank = 0;
    foreach ($sent as $i => $b) if ($b['kind'] === 'OWN') { $ourRow = $b; $ourRank = $i + 1; break; }
    ?>
    <?php if ($ourRow && $best): ?>
      <div class="strip">
        <?php
        miniStat('Your negative share', pct($ourRow['neg_pct']),
            '<span class="chip chip--flat">rank ' . $ourRank . ' of ' . count($sent) . '</span>');
        miniStat('Best in category', e((string)$best['name']),
            '<span class="chip chip--up">' . pct($best['neg_pct']) . '</span>');
        miniStat('Your gap to best',
            ($ourRow['neg_pct'] - $best['neg_pct'] <= 0 ? 'you are best' :
              '−' . number_format($ourRow['neg_pct'] - $best['neg_pct'], 1) . ' pts'),
            $ourRow['neg_pct'] - $best['neg_pct'] <= 0 ? ''
              : '<span class="chip chip--down">behind ' . e((string)$best['name']) . '</span>');
        ?>
      </div>
    <?php endif; ?>

    <ul class="hbars">
      <?php foreach ($sent as $b):
        $own = $b['kind'] === 'OWN'; ?>
        <li class="hbars__row<?= $own ? ' is-own' : '' ?> hov" tabindex="0">
          <span class="hbars__label"><?= e($bn($b['id'], $b['name'])) ?></span>
          <span class="hbars__track">
            <span class="hbars__seg" style="width:<?= $b['pos_pct'] ?>%;background:<?= Chart::POS ?>"></span>
            <span class="hbars__seg" style="width:<?= $b['neu_pct'] ?>%;background:<?= Chart::NEU ?>"></span>
            <span class="hbars__seg" style="width:<?= $b['neg_pct'] ?>%;background:<?= Chart::NEG ?>"></span>
          </span>
          <span class="hbars__value"><?= pct($b['neg_pct']) ?></span>

          <div class="hov__pop">
            <p class="hov__t"><?= e((string)$b['name']) ?></p>
            <div class="hov__r">
              <?php foreach ([
                  ['Positive', $b['pos'], $b['pos_pct'], $best['pos_pct'] ?? 0, Chart::POS, true],
                  ['Neutral',  $b['neu'], $b['neu_pct'], $best['neu_pct'] ?? 0, Chart::NEU, null],
                  ['Negative', $b['neg'], $b['neg_pct'], $best['neg_pct'] ?? 0, Chart::NEG, false],
              ] as [$lbl, $n, $p, $vs, $col, $up]):
                $d = round($p - $vs, 1); ?>
                <i style="background:<?= $col ?>"></i>
                <span><?= $lbl ?></span>
                <b><?= pct($p, 0) ?></b>
                <span><?= (int)$n ?> vs <?= pct($vs, 0) ?>
                  <?= $up === null ? '' : pointsChip($d, (bool)$up) ?></span>
              <?php endforeach; ?>
            </div>
            <p class="hov__hint">Compared with <?= e((string)($best['name'] ?? '—')) ?>,
               the lowest negative share in this market.</p>
          </div>
        </li>
      <?php endforeach; ?>
      <?php if (!$sent): ?><li class="muted" style="font-size:12.5px">Not enough mentions to compare.</li><?php endif; ?>
    </ul>
    <?= Chart::legend([['name'=>'Positive','colour'=>Chart::POS],['name'=>'Neutral','colour'=>Chart::NEU],['name'=>'Negative','colour'=>Chart::NEG]]) ?>
  <?php card_close(); ?>

  <?php card_open('Topic sentiment split', 'where the complaints actually are'); ?>
    <?php
    $tops = Insights::byTaxonomy($f, 'TOPIC');
    $tops = array_values(array_filter($tops, static fn($t) => (int)$t['mentions'] >= 3));
    $worstRate = null; $biggestNeg = null;
    foreach ($tops as $t) {
        $m = max(1, (int)$t['mentions']);
        $rate = 100 * (int)$t['neg'] / $m;
        if ($worstRate === null || $rate > $worstRate['rate']) $worstRate = ['name' => $t['name'], 'rate' => $rate];
        if ($biggestNeg === null || (int)$t['neg'] > $biggestNeg['n']) $biggestNeg = ['name' => $t['name'], 'n' => (int)$t['neg']];
    }
    usort($tops, static fn($a, $b) => (int)$b['neg'] <=> (int)$a['neg']);
    ?>
    <?php if ($worstRate && $biggestNeg): ?>
      <div class="strip">
        <?php
        miniStat('Largest negative topic', e((string)$biggestNeg['name']),
            '<span class="chip chip--down">' . (int)$biggestNeg['n'] . '</span>');
        miniStat('Worst rate', e((string)$worstRate['name']),
            '<span class="chip chip--down">' . pct(round($worstRate['rate'], 0), 0) . '</span>');
        ?>
      </div>
    <?php endif; ?>
    <?= Chart::stackedBars(array_map(static fn($t) => [
        'label' => $t['name'],
        'segments' => [
            [(int)$t['pos'], Chart::POS, 'Positive'],
            [(int)$t['neu'], Chart::NEU, 'Neutral'],
            [(int)$t['neg'], Chart::NEG, 'Negative'],
        ],
        'note' => num($t['mentions']),
    ], array_slice($tops, 0, 9)), ['percent' => true]) ?>
    <?= Chart::legend([['name'=>'Positive','colour'=>Chart::POS],['name'=>'Neutral','colour'=>Chart::NEU],['name'=>'Negative','colour'=>Chart::NEG]]) ?>
    <p class="muted" style="font-size:11.5px;margin-top:10px">
      Ranked by negative <em>count</em>; the "worst rate" figure above names the topic with the
      highest proportion, which is usually a smaller and more urgent one.
    </p>
  <?php card_close(); ?>
</div>

<?php
// Social and AI side by side on the one table that claims to show the
// whole standing. The engines' numbers come from the unit's latest
// audit; a brand the audit never saw shows a dash, not a zero, because
// "not asked" and "never named" are different findings.
$aiVis = [];
$aiAudit = AiRecall::latestAudit(Unit::id() ?: null);
if ($aiAudit) {
    foreach (AiRecall::leaderboard((int)$aiAudit['id']) as $r) {
        if (!empty($r['brand_id'])) $aiVis[(int)$r['brand_id']] = (float)$r['visibility'];
    }
}
?>
<?php card_open('Competitive standing', 'every brand, this period — social and AI together'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Brand</th><th>Company</th><th class="n">Mentions</th><th class="n">Share</th>
        <th class="n">Change</th><th class="n">Positive</th><th class="n">Engagement</th>
        <th class="n">Avg. eng.</th><th class="n">Est. reach</th><th>Reach is</th>
        <th class="n">AI visibility</th>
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
          <td><a href="brand.php?id=<?= (int)$b['id'] ?>&<?= e(fq($f)) ?>"><?= e($bn($b['id'], $b['name'])) ?></a></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)($full['company'] ?? '')) ?: '—' ?></td>
          <td class="n"><?= num($b['mentions']) ?></td>
          <td class="n"><strong><?= pct($nowPct) ?></strong></td>
          <td class="n"><?= $wasPct === null ? '—' : pointsChip(round($nowPct - $wasPct, 1)) ?></td>
          <td class="n"><?= pct(round(100 * (int)$b['pos'] / $m, 1)) ?></td>
          <td class="n"><?= num($b['engagement']) ?></td>
          <td class="n"><?= number_format((int)$b['engagement'] / $m, 1) ?></td>
          <td class="n"><?= num($b['reach']) ?></td>
          <td><?= $own ? provenance('MEASURED') : provenance('ESTIMATED') ?></td>
          <td class="n"><?= isset($aiVis[(int)$b['id']])
              ? '<a href="ai-competitors.php">' . pct($aiVis[(int)$b['id']]) . '</a>'
              : '<span class="muted">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$sov): ?><tr><td colspan="11" class="muted">No data in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php notice('<strong>AI visibility</strong> is the share of answer-engine replies naming the '
    . 'brand in the unit’s latest audit — a dash means the audit never saw it, which is not the '
    . 'same as being named zero times. Click through for the per-engine detail.', 'info'); ?>
  <?php notice('<strong>Why the reach columns differ.</strong> Mentions, engagement and '
    . 'positive share are measured for every brand on this table, ours and theirs — that data is '
    . 'public. Reach is not: no platform reports a competitor\'s reach to anyone. '
    . ReachModel::caveat('FACEBOOK'), 'info'); ?>
<?php card_close(); ?>

<?php shell_foot();
