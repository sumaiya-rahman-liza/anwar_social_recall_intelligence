<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);
$prev  = Insights::previous($f);

$comms  = Insights::communities($f, 10);
$voices = Insights::topVoices($f, 12);
$heat   = Insights::heat($f);
$now    = Insights::headline($f);
$was    = Insights::headline($prev);
$daily  = Insights::daily($f);
$demoN  = Insights::demoCount($f);

$labels = array_map(static fn($r) => date('M j', strtotime((string)$r['d'])), $daily);
$totalConv = max(1, array_sum(array_column($voices, 'conversations')));

/* most intense: engagement per mention, not raw volume */
$intense = null;
foreach ($comms as $c) {
    $per = (int)$c['mentions'] > 0 ? (int)$c['engagement'] / (int)$c['mentions'] : 0;
    if ($intense === null || $per > $intense['per']) $intense = ['name' => $c['name'], 'per' => $per];
}
$commentsPer = (int)$now['mentions'] > 0 ? round((int)$now['engagement'] / (int)$now['mentions'], 1) : 0;

shell_head('Community', 'community.php', ['Intelligence']);
?>

<h1>Community — <?= e(Unit::name()) ?></h1>
<p class="lede">
  In this market the conversation does not happen on brand pages — it happens in contractor
  and homeowner groups. These are the rooms worth being in.
</p>

<?php oursStrip(Insights::oursVsRivals($f)); ?>

<?php filterBar($f); ?>
<?php emptyHint($f, 'mentions', (int)$now['mentions']); ?>
<?php demoBanner($demoN, $f); ?>

<div class="grid g2">

  <?php card_open('Top communities by mention', ''); ?>
    <div class="strip">
      <?php
      if ($comms) miniStat('Most mentions', e(mb_substr((string)$comms[0]['name'], 0, 28)),
          '<span class="chip chip--flat">' . num($comms[0]['mentions']) . '</span>');
      if ($intense) miniStat('Most intense', e(mb_substr((string)$intense['name'], 0, 28)),
          '<span class="chip chip--flat">' . number_format($intense['per'], 1) . ' eng./mention</span>');
      ?>
    </div>
    <?= Chart::rankBars(array_map(static fn($c) => [
        'label' => mb_substr((string)$c['name'], 0, 30),
        'value' => (int)$c['mentions'],
        'sub' => num($c['members']) . ' members · ' . num($c['authors']) . ' people talking',
        'colour' => Chart::SERIES[0],
    ], $comms)) ?>
  <?php card_close(); ?>

  <?php card_open('Content performance', 'when this community is awake'); ?>
    <div class="strip">
      <?php
      miniStat('Peak window', e($heat['peak_label']), '<span class="chip chip--flat">' . num($heat['peak_value']) . '</span>');
      miniStat('Strongest day', e($heat['best_day']), '<span class="chip chip--flat">' . $heat['best_day_pct'] . '% of week</span>');
      ?>
    </div>
    <?= Chart::heatmap($heat['grid']) ?>
  <?php card_close(); ?>
</div>

<?php card_open('Top voices', count($voices) . ' people driving the conversation'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Name</th><th>Handle</th><th>Channel</th><th class="n">Followers</th>
        <th class="n">Conversations</th><th class="n">% of all</th><th class="n">Engagement</th><th>Leans</th>
      </tr></thead>
      <tbody>
      <?php foreach ($voices as $v):
        $lean = (int)$v['neg'] > (int)$v['pos'] ? 'NEG' : ((int)$v['pos'] > (int)$v['neg'] ? 'POS' : 'NEU'); ?>
        <tr>
          <td><strong><?= e((string)$v['author']) ?></strong></td>
          <td class="muted" style="font-family:var(--mono);font-size:11.5px"><?= e((string)$v['author_handle']) ?></td>
          <td><?= e((string)$v['platform']) ?></td>
          <td class="n"><?= num($v['followers']) ?></td>
          <td class="n"><?= num($v['conversations']) ?></td>
          <td class="n"><?= pct(round(100 * (int)$v['conversations'] / $totalConv, 1)) ?></td>
          <td class="n"><?= num($v['engagement']) ?></td>
          <td><?= sentimentPill($lean) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$voices): ?><tr><td colspan="8" class="muted">No identified voices in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    A voice that leans negative and has reach is the most useful row on this page — it is a
    specific person to answer, not a sentiment score to worry about.
  </p>
<?php card_close(); ?>

<?php card_open('Community activity over time', ''); ?>
  <div class="strip">
    <?php
    miniStat('Engagement per mention', number_format($commentsPer, 1));
    miniStat('Mentions vs previous period',
        ($d = Insights::delta((float)$now['mentions'], (float)$was['mentions'])) === null ? '—'
        : (($d >= 0 ? '+' : '−') . number_format(abs($d), 0) . '%'));
    miniStat('Engagement vs previous',
        ($d2 = Insights::delta((float)$now['engagement'], (float)$was['engagement'])) === null ? '—'
        : (($d2 >= 0 ? '+' : '−') . number_format(abs($d2), 0) . '%'));
    ?>
  </div>
  <?= Chart::line($labels, [
      ['name' => 'Mentions', 'points' => array_map(static fn($r) => (int)$r['v'], $daily), 'colour' => Chart::SERIES[0]],
  ], ['height' => 294]) ?>
<?php card_close(); ?>

<?php card_open('Communities in detail', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Community</th><th>Channel</th><th class="n">Members</th><th class="n">Mentions</th>
        <th class="n">People</th><th class="n">Engagement</th><th class="n">Per mention</th>
        <th class="n">Negative</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($comms as $c):
        $m = max(1, (int)$c['mentions']); ?>
        <tr>
          <td><?php if (!empty($c['url'])): ?><a href="<?= e((string)$c['url']) ?>" target="_blank" rel="noopener"><strong><?= e((string)$c['name']) ?></strong> ↗</a><?php else: ?><strong><?= e((string)$c['name']) ?></strong><?php endif; ?></td>
          <td><?= e((string)$c['platform']) ?></td>
          <td class="n"><?= num($c['members']) ?></td>
          <td class="n"><?= num($c['mentions']) ?></td>
          <td class="n"><?= num($c['authors']) ?></td>
          <td class="n"><?= num($c['engagement']) ?></td>
          <td class="n"><?= number_format((int)$c['engagement'] / $m, 1) ?></td>
          <td class="n"><?php $np = round(100 * (int)$c['neg'] / $m, 1); ?>
            <span class="chip chip--<?= $np >= 25 ? 'down' : 'flat' ?>"><?= pct($np) ?></span></td>
          <td><a href="mentions.php?<?= e(fq($f)) ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$comms): ?><tr><td colspan="9" class="muted">No community data in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
