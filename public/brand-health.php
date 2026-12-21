<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope, 365);   // same default as the dashboard, same numbers
// This screen is about Anwar, not about the market. Without this it
// counted every brand in the unit, so a bad week for Shah Cement read
// as a bad week for us.
$f['own'] = true;
$prev  = Insights::previous($f);

$now   = Insights::headline($f);
$was   = Insights::headline($prev);
$daily = Insights::daily($f);
$nps   = Insights::npsDaily($f);
$split = Insights::seededSplit($f);
$plats = Insights::byPlatform($f);
$topics= Insights::byTaxonomy($f, 'TOPIC');
$demoN = Insights::demoCount($f);

$labels = array_map(static fn($r) => date('M j', strtotime((string)$r['d'])), $daily);
$engRate = (int)$now['mentions'] > 0 ? round((int)$now['engagement'] / (int)$now['mentions'], 1) : 0;
$engRateW = (int)$was['mentions'] > 0 ? round((int)$was['engagement'] / (int)$was['mentions'], 1) : 0;

/* most valuable engagement type and leading channel */
$leadPlat = $plats[0] ?? null;

shell_head('Brand health', 'brand-health.php', ['Intelligence']);
?>

<h1>Brand health — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Whether sentiment about Anwar brands is improving, how much of the good news we paid for,
  and where the engagement is coming from.
</p>

<?php filterBar($f); ?>
<?php emptyHint($f, 'mentions', (int)$now['mentions']); ?>
<?php demoBanner($demoN, $f); ?>

<div class="grid g2">

  <?php card_open('Net sentiment (NPS)', 'positive share minus negative share'); ?>
    <div class="strip">
      <?php
      miniStat('Positive share', pct($now['pos_pct']), pointsChip($now['pos_pct'] - (float)$was['pos_pct']));
      miniStat('Score now', number_format((float)$now['nps'], 1), pointsChip((float)$now['nps'] - (float)$was['nps']));
      miniStat('Negative share', pct($now['neg_pct']), pointsChip($now['neg_pct'] - (float)$was['neg_pct'], false));
      ?>
    </div>
    <?= Chart::line($labels, [['name' => 'NPS', 'points' => $nps, 'colour' => Chart::SERIES[0]]], ['height' => 280]) ?>
    <p class="muted" style="font-size:11.5px;margin:9px 0 0">
      Scale is −100 to +100. Around zero means the market is talking about us without strong
      feeling either way, which for building materials is normal and not a problem.
    </p>
  <?php card_close(); ?>

  <?php card_open('Organic vs seeded', 'how much of this we paid for or posted ourselves'); ?>
    <div class="strip">
      <?php
      miniStat('Organic volume', num($split['organic']));
      miniStat('Seeded volume', num($split['seeded']));
      ?>
    </div>
    <?= Chart::donut([
        ['label' => 'Organic', 'value' => $split['organic'], 'colour' => Chart::SERIES[0]],
        ['label' => 'Seeded',  'value' => $split['seeded'],  'colour' => Chart::SERIES[3]],
    ], 'organic', $split['organic_pct'] . '%') ?>
    <?= Chart::legend([
        ['name' => 'Organic', 'colour' => Chart::SERIES[0]],
        ['name' => 'Seeded',  'colour' => Chart::SERIES[3]],
    ]) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      Seeded means the brand or a paid partner posted it. It is separated out because brand
      health built from your own marketing posts measures your budget, not your reputation.
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('Sentiment over time', 'daily counts'); ?>
  <div class="strip">
    <?php
    miniStat('Mean sentiment score', number_format((float)$now['nps'] + 50, 1),
        pointsChip((float)$now['nps'] - (float)$was['nps']));
    miniStat('Negative share now', pct($now['neg_pct']),
        deltaChip(Insights::delta($now['neg_pct'], (float)$was['neg_pct']), false));
    miniStat('Positive mentions', num($now['pos']),
        deltaChip(Insights::delta((float)$now['pos'], (float)$was['pos'])));
    ?>
  </div>
  <?= Chart::line($labels, [
      ['name' => 'Positive', 'points' => array_map(static fn($r) => (int)$r['pos'], $daily), 'colour' => Chart::POS],
      ['name' => 'Neutral',  'points' => array_map(static fn($r) => (int)$r['neu'], $daily), 'colour' => Chart::NEU],
      ['name' => 'Negative', 'points' => array_map(static fn($r) => (int)$r['neg'], $daily), 'colour' => Chart::NEG],
  ], ['height' => 322]) ?>
<?php card_close(); ?>

<div class="grid g2">
  <?php card_open('Engagement volume over time', ''); ?>
    <div class="strip">
      <?php
      miniStat('Total engagement', num($now['engagement']),
          deltaChip(Insights::delta((float)$now['engagement'], (float)$was['engagement'])));
      miniStat('Per mention', number_format($engRate, 1),
          deltaChip(Insights::delta((float)$engRate, (float)$engRateW)));
      ?>
    </div>
    <?php $engDaily = Insights::daily($f, 'engagement'); ?>
    <?= Chart::line(array_map(static fn($r) => date('M j', strtotime((string)$r['d'])), $engDaily),
        [['name' => 'Engagement', 'points' => array_map(static fn($r) => (int)$r['v'], $engDaily),
          'colour' => Chart::SERIES[0]]], ['height' => 280]) ?>
  <?php card_close(); ?>

  <?php card_open('Engagement by channel', ''); ?>
    <?php if ($leadPlat): ?>
      <div class="strip">
        <?php
        miniStat('Leading channel', e((string)$leadPlat['name']),
            '<span class="chip chip--flat">' . num($leadPlat['engagement']) . '</span>');
        miniStat('Channels in play', (string)count($plats));
        ?>
      </div>
    <?php endif; ?>
    <?= Chart::rankBars(array_map(static fn($p) => [
        'label' => $p['name'], 'value' => (int)$p['engagement'],
        'sub' => num($p['mentions']) . ' mentions',
        'colour' => Chart::SERIES[0],
    ], $plats)) ?>
  <?php card_close(); ?>
</div>

<?php card_open('Where the risk is', 'topics with the highest negative share'); ?>
  <?php
  $risky = array_values(array_filter($topics, static fn($t) => (int)$t['mentions'] >= 5));
  usort($risky, static fn($a, $b) =>
      ((int)$b['neg'] / max(1, (int)$b['mentions'])) <=> ((int)$a['neg'] / max(1, (int)$a['mentions'])));
  ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Topic</th><th class="n">Mentions</th><th class="n">Negative</th>
                 <th class="n">Negative share</th><th>Split</th><th></th></tr></thead>
      <tbody>
      <?php foreach (array_slice($risky, 0, 8) as $t):
        $m = max(1, (int)$t['mentions']);
        $negPct = round(100 * (int)$t['neg'] / $m, 1); ?>
        <tr>
          <td><strong><?= e((string)$t['name']) ?></strong></td>
          <td class="n"><?= num($t['mentions']) ?></td>
          <td class="n"><?= num($t['neg']) ?></td>
          <td class="n"><span class="chip chip--<?= $negPct >= 25 ? 'down' : 'flat' ?>"><?= pct($negPct) ?></span></td>
          <td style="min-width:140px">
            <?= Chart::stackedBars([[ 'label' => '', 'note' => '', 'segments' => [
                [(int)$t['pos'], Chart::POS, 'Positive'],
                [(int)$t['neu'], Chart::NEU, 'Neutral'],
                [(int)$t['neg'], Chart::NEG, 'Negative'],
            ]]], ['percent' => true]) ?>
          </td>
          <td><a href="mentions.php?<?= e(fq($f, ['topic' => [$t['code']], 'sentiment' => ['NEG']])) ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$risky): ?><tr><td colspan="6" class="muted">Not enough mentions to rank topics by risk.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    Ranked by negative <em>share</em>, not negative count — a topic with 6 complaints out of 8
    mentions needs attention more urgently than one with 20 out of 400.
  </p>
<?php card_close(); ?>

<?php shell_foot();
