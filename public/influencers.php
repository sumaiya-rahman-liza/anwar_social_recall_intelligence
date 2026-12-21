<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);

$voices = Insights::topVoices($f, 40);
$known  = Db::rows("SELECT * FROM sl_influencer ORDER BY followers DESC");
$demoN  = Insights::demoCount($f);

$byHandle = [];
foreach ($known as $k) $byHandle[(string)$k['handle']] = $k;

/* Split by tier. Reach is not the point in this market — a dealer
   with 12k followers who answers every rod question matters more than
   a lifestyle page with 200k. */
$tiers = ['MACRO' => [], 'MID' => [], 'MICRO' => [], 'NANO' => []];
foreach ($voices as $v) {
    $fol = (int)($v['followers'] ?? 0);
    $t = $fol >= 100000 ? 'MACRO' : ($fol >= 25000 ? 'MID' : ($fol >= 5000 ? 'MICRO' : 'NANO'));
    $v['tier'] = $t;
    $tiers[$t][] = $v;
}

$totalConv = max(1, array_sum(array_column($voices, 'conversations')));
$advocates = array_values(array_filter($voices, static fn($v) => (int)$v['pos'] > (int)$v['neg'] && (int)$v['pos'] > 0));
$critics   = array_values(array_filter($voices, static fn($v) => (int)$v['neg'] > (int)$v['pos']));
usort($critics, static fn($a, $b) => ((int)$b['neg'] * (int)$b['engagement']) <=> ((int)$a['neg'] * (int)$a['engagement']));

shell_head('Influencers', 'influencers.php', ['Monitor']);
?>

<h1>Influencers</h1>
<p class="lede">
  The accounts that actually move this market: site engineers, rod and cement dealers, and
  home-build channels. Ranked by how much of the conversation they carry, not by follower count.
</p>

<?php oursStrip(Insights::oursVsRivals($f)); ?>

<?php filterBar($f); ?>
<?php demoBanner($demoN, $f); ?>

<div class="grid g4">
  <?php
  kpi('Voices identified', (string)count($voices), '', 'With a handle, in this period');
  kpi('Advocates', (string)count($advocates), '', 'Lean positive about us');
  kpi('Critics', (string)count($critics), '',
      count($critics) ? 'Worth answering individually' : 'Nobody consistently negative');
  kpi('Partnerships on file', (string)count($known), '',
      count($known) ? 'In the influencer register' : 'None recorded yet');
  ?>
</div>

<div class="grid g2">
  <?php card_open('Who carries the conversation', 'share of all mentions'); ?>
    <?= Chart::rankBars(array_map(static fn($v) => [
        'label' => $v['author'] ?: $v['author_handle'],
        'value' => (int)$v['conversations'],
        'sub' => num($v['followers']) . ' followers · ' . $v['platform'],
        'colour' => (int)$v['neg'] > (int)$v['pos'] ? Chart::NEG
                  : ((int)$v['pos'] > (int)$v['neg'] ? Chart::POS : Chart::NEUTRAL),
    ], array_slice($voices, 0, 12))) ?>
    <?= Chart::legend([
        ['name' => 'Leans positive', 'colour' => Chart::POS],
        ['name' => 'Neutral',        'colour' => Chart::NEUTRAL],
        ['name' => 'Leans negative', 'colour' => Chart::NEG],
    ]) ?>
  <?php card_close(); ?>

  <?php card_open('By tier', 'followers are a poor proxy for influence here'); ?>
    <?= Chart::columns(array_map(static fn($t) => [
        'label' => $t,
        'segments' => [[count($tiers[$t]), Chart::SERIES[0], $t . ' voices']],
    ], array_keys($tiers)), ['height' => 237]) ?>
    <p class="muted" style="font-size:11.5px;margin:12px 0 0">
      <strong>Macro</strong> 100k+ · <strong>Mid</strong> 25k+ · <strong>Micro</strong> 5k+ ·
      <strong>Nano</strong> under 5k. In building materials the micro tier converts best:
      they are the dealers people already buy from.
    </p>
  <?php card_close(); ?>
</div>

<?php if ($critics): ?>
<?php card_open('Critics worth answering', 'negative, and with an audience'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Who</th><th>Handle</th><th>Channel</th><th class="n">Followers</th>
                 <th class="n">Negative</th><th class="n">Engagement</th><th></th></tr></thead>
      <tbody>
      <?php foreach (array_slice($critics, 0, 8) as $v): ?>
        <tr>
          <td><?php if (!empty($v['last_url'])): ?><a href="<?= e((string)$v['last_url']) ?>" target="_blank" rel="noopener"><strong><?= e((string)$v['author']) ?></strong> ↗</a><?php else: ?><strong><?= e((string)$v['author']) ?></strong><?php endif; ?></td>
          <td class="muted" style="font-family:var(--mono);font-size:11.5px"><?= e((string)$v['author_handle']) ?></td>
          <td><?= e((string)$v['platform']) ?></td>
          <td class="n"><?= num($v['followers']) ?></td>
          <td class="n"><span class="chip chip--down"><?= (int)$v['neg'] ?></span></td>
          <td class="n"><?= num($v['engagement']) ?></td>
          <td><a href="mentions.php?<?= e(fq($f, ['sentiment' => ['NEG']])) ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>
<?php endif; ?>

<?php card_open('All voices', count($voices) . ' in this period'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Name</th><th>Handle</th><th>Channel</th><th>Tier</th><th class="n">Followers</th>
        <th class="n">Conversations</th><th class="n">% of all</th><th class="n">Engagement</th>
        <th>Leans</th><th>Registered</th>
      </tr></thead>
      <tbody>
      <?php foreach ($voices as $v):
        $fol = (int)($v['followers'] ?? 0);
        $tier = $fol >= 100000 ? 'Macro' : ($fol >= 25000 ? 'Mid' : ($fol >= 5000 ? 'Micro' : 'Nano'));
        $lean = (int)$v['neg'] > (int)$v['pos'] ? 'NEG' : ((int)$v['pos'] > (int)$v['neg'] ? 'POS' : 'NEU');
        $reg = $byHandle[(string)$v['author_handle']] ?? null; ?>
        <tr>
          <td><?php if (!empty($v['last_url'])): ?><a href="<?= e((string)$v['last_url']) ?>" target="_blank" rel="noopener"><strong><?= e((string)$v['author']) ?></strong> ↗</a><?php else: ?><strong><?= e((string)$v['author']) ?></strong><?php endif; ?></td>
          <td class="muted" style="font-family:var(--mono);font-size:11.5px"><?= e((string)$v['author_handle']) ?></td>
          <td><?= e((string)$v['platform']) ?></td>
          <td><span class="pill"><?= $tier ?></span></td>
          <td class="n"><?= num($v['followers']) ?></td>
          <td class="n"><?= num($v['conversations']) ?></td>
          <td class="n"><?= pct(round(100 * (int)$v['conversations'] / $totalConv, 1)) ?></td>
          <td class="n"><?= num($v['engagement']) ?></td>
          <td><?= sentimentPill($lean) ?></td>
          <td><?= $reg ? '<span class="pill pill--pos">Yes</span>' : '<span class="pill">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$voices): ?><tr><td colspan="10" class="muted">No identified voices in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
