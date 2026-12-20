<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);
$prev  = Insights::previous($f);

$now   = Insights::headline($f);
$was   = Insights::headline($prev);
$daily = Insights::daily($f);
$plats = Insights::byPlatform($f);
$intents = Insights::byTaxonomy($f, 'INTENT');
$list  = Insights::mentions($f, 60, max(0, (int)($_GET['o'] ?? 0)));
$demoN = Insights::demoCount($f);

$labels = array_map(static fn($r) => date('M j', strtotime((string)$r['d'])), $daily);

/* most negative channel, by volume and by rate */
$worstVol = null; $worstRate = null;
foreach ($plats as $p) {
    if ($worstVol === null || (int)$p['neg'] > (int)$worstVol['neg']) $worstVol = $p;
    $rate = (int)$p['mentions'] > 0 ? 100 * (int)$p['neg'] / (int)$p['mentions'] : 0;
    if ((int)$p['mentions'] >= 5 && ($worstRate === null || $rate > $worstRate['rate'])) {
        $worstRate = ['name' => $p['name'], 'rate' => $rate];
    }
}
$fastest = $intents[0] ?? null;

shell_head('Mentions', 'mentions.php', ['Monitor']);
?>

<h1>Mentions — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Everything said about the brands we track, where it was said, and what it was about.
</p>

<?php oursStrip(Insights::oursVsRivals($f)); ?>

<?php filterBar($f); ?>
<?php
$fAll = $f; $fAll['verified'] = false;
evidenceBar($f, (int)Insights::headline(array_merge($f, ['verified' => true]))['mentions'],
               (int)Insights::headline($fAll)['mentions']);
?>
<?php emptyHint($f, 'mentions', (int)$now['mentions']); ?>
<?php demoBanner($demoN, $f); ?>

<?php card_open('Mention volume over time', 'all tracked brands'); ?>
  <div class="strip">
    <?php
    miniStat('Total mentions', num($now['mentions']), deltaChip(Insights::delta((float)$now['mentions'], (float)$was['mentions'])));
    miniStat('Daily average', number_format((float)$now['daily_avg'], 1));
    miniStat('Distinct people', num($now['authors']));
    miniStat('Engagement', num($now['engagement']), deltaChip(Insights::delta((float)$now['engagement'], (float)$was['engagement'])));
    ?>
  </div>
  <?= Chart::line($labels, [[
      'name' => 'Mentions',
      'points' => array_map(static fn($r) => (int)$r['v'], $daily),
      'colour' => Chart::SERIES[0],
  ]], ['height' => 220]) ?>
<?php card_close(); ?>

<div class="grid g2">
  <?php card_open('By channel and sentiment', ''); ?>
    <div class="strip">
      <?php
      $top = $plats[0] ?? null;
      if ($top) miniStat('Top channel', e((string)$top['name']),
          '<span class="chip chip--flat">' . pct(round(100 * (int)$top['mentions'] / max(1, (int)$now['mentions']), 1)) . '</span>');
      if ($worstVol) miniStat('Most negative by volume', e((string)$worstVol['name']),
          '<span class="chip chip--down">' . (int)$worstVol['neg'] . '</span>');
      if ($worstRate) miniStat('Most negative by rate', e((string)$worstRate['name']),
          '<span class="chip chip--down">' . round($worstRate['rate']) . '%</span>');
      ?>
    </div>
    <?= Chart::stackedBars(array_map(static fn($p) => [
        'label' => $p['name'],
        'segments' => [
            [(int)$p['pos'], Chart::POS, 'Positive'],
            [(int)$p['neu'], Chart::NEU, 'Neutral'],
            [(int)$p['neg'], Chart::NEG, 'Negative'],
        ],
        'note' => num($p['mentions']),
    ], $plats)) ?>
    <?= Chart::legend([['name'=>'Positive','colour'=>Chart::POS],['name'=>'Neutral','colour'=>Chart::NEU],['name'=>'Negative','colour'=>Chart::NEG]]) ?>
  <?php card_close(); ?>

  <?php card_open('Why they are talking', 'intent behind each mention'); ?>
    <?php if ($fastest): ?>
      <div class="strip"><?php miniStat('Most common intent', e((string)$fastest['name']),
          '<span class="chip chip--flat">' . num($fastest['mentions']) . '</span>'); ?></div>
    <?php endif; ?>
    <?= Chart::rankBars(array_map(static fn($i) => [
        'label' => $i['name'], 'value' => (int)$i['mentions'],
        'sub' => pct(round(100 * (int)$i['neg'] / max(1, (int)$i['mentions']), 1)) . ' negative',
        'colour' => Chart::SERIES[0],
        'href' => 'mentions.php?' . fq($f, ['intent' => [$i['code']]]),
    ], $intents)) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      <strong>Buying intent</strong> is the one to watch — those are people asking where to
      buy, in public, right now. <a href="reply.php">Reply agent →</a>
    </p>
  <?php card_close(); ?>
</div>

<?php card_open(count($list) . ' most recent mentions', 'newest first'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>When</th><th>Brand</th><th>Who</th><th>What they said</th>
        <th>Where</th><th>Topic</th><th>Tone</th><th class="n">Eng.</th><th>Proof</th>
      </tr></thead>
      <tbody>
      <?php foreach ($list as $m): ?>
        <tr<?= ($m['brand_kind'] ?? '') === 'OWN' ? ' class="is-own"' : '' ?>>
          <td class="muted" style="white-space:nowrap;font-size:11.5px">
            <?= $m['said_at'] ? e(date('d M, H:i', strtotime((string)$m['said_at']))) : '—' ?></td>
          <td style="font-size:12px"><?= e((string)($m['brand_name'] ?? '—')) ?></td>
          <td style="font-size:12px">
            <?= e((string)$m['author']) ?>
            <?php if ($m['author_followers']): ?><br><span class="muted" style="font-size:10.5px"><?= num($m['author_followers']) ?> followers</span><?php endif; ?>
          </td>
          <td style="max-width:48ch"><?= e(mb_substr((string)$m['body'], 0, 240)) ?></td>
          <td style="font-size:11.5px">
            <?= e((string)$m['platform']) ?>
            <?php if (!empty($m['community_name'])): ?><br><span class="muted"><?= e(mb_substr((string)$m['community_name'], 0, 28)) ?></span><?php endif; ?>
          </td>
          <td><?php if (!empty($m['topic_name'])): ?><span class="pill"><?= e((string)$m['topic_name']) ?></span><?php endif; ?></td>
          <td><?= sentimentPill($m['sentiment'] ?? null) ?></td>
          <td class="n"><?= num($m['engagement']) ?></td>
          <td><?= evidenceLink($m['url'] ?? null, 'Open', $m['parent_url'] ?? null) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$list): ?>
        <tr><td colspan="9" class="muted">
          No mentions in this period. If this is a fresh install, run
          <span class="kbd">php tools/seed_demo.php</span> to populate the screens with
          illustrative data, or connect a YouTube key on <a href="setup.php">Setup</a>.
        </td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php $o = max(0, (int)($_GET['o'] ?? 0)); ?>
  <?php if ($o > 0 || count($list) === 60): ?>
    <div class="toolbar" style="margin:12px 0 0">
      <?php if ($o > 0): ?><a class="btn btn--ghost btn--sm" href="mentions.php?<?= e(fq($f, ['o' => max(0, $o - 60)])) ?>">← Newer</a><?php endif; ?>
      <span class="toolbar__sp"></span>
      <?php if (count($list) === 60): ?><a class="btn btn--ghost btn--sm" href="mentions.php?<?= e(fq($f, ['o' => $o + 60])) ?>">Older →</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php card_close(); ?>

<?php shell_foot();
