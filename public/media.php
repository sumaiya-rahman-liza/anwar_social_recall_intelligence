<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);
$prev  = Insights::previous($f);

$outlets = Insights::media($f);
$outPrev = Insights::media($prev);
$daily   = Insights::mediaDaily($f);

$tot = array_sum(array_column($outlets, 'stories'));
$pos = array_sum(array_column($outlets, 'pos'));
$neg = array_sum(array_column($outlets, 'neg'));
$totW = array_sum(array_column($outPrev, 'stories'));
$posW = array_sum(array_column($outPrev, 'pos'));
$negW = array_sum(array_column($outPrev, 'neg'));

$stories = Db::rows(
    "SELECT s.*, o.name AS outlet, o.kind, b.name AS brand_name
       FROM sl_media_story s
       JOIN sl_media_outlet o ON o.id = s.outlet_id
       LEFT JOIN sl_brand b ON b.id = s.brand_id
      WHERE s.published_at >= ? AND s.published_at < (? + INTERVAL 1 DAY)
      ORDER BY s.published_at DESC LIMIT 40", [$f['from'], $f['to']]);

$labels = array_map(static fn($r) => date('M j', strtotime((string)$r['d'])), $daily);
$worst = null;
foreach ($daily as $r) if ((int)$r['neg'] > 0 && ($worst === null || (int)$r['neg'] > $worst['n'])) {
    $worst = ['d' => (string)$r['d'], 'n' => (int)$r['neg']];
}

shell_head('Media', 'media.php', ['Monitor']);
?>

<h1>Media</h1>
<p class="lede">
  Press and online coverage of Anwar Group brands — separate from social, because one
  newspaper story moves more of the trade than a hundred group comments.
</p>

<?php filterBar($f); ?>

<?php if (!$outlets): ?>
  <?php notice('<strong>No press coverage recorded for this period.</strong> Media monitoring is '
    . 'not an API feed — stories are added by whoever watches the trade press, or imported. '
    . 'Run <span class="kbd">php tools/seed_demo.php</span> to see how this screen reads with data.', 'warn'); ?>
<?php endif; ?>

<div class="grid g3">
  <?php
  kpi('Total stories', num($tot), deltaChip(Insights::delta((float)$tot, (float)$totW)),
      count($outlets) . ' outlet(s) carried us');
  kpi('Positive stories', num($pos), deltaChip(Insights::delta((float)$pos, (float)$posW)),
      $tot > 0 ? pct(round(100 * $pos / $tot, 1)) . ' of coverage' : '');
  kpi('Negative stories', num($neg), deltaChip(Insights::delta((float)$neg, (float)$negW), false),
      $tot > 0 ? pct(round(100 * $neg / $tot, 1)) . ' of coverage' : '');
  ?>
</div>

<?php card_open('Top media outlets by sentiment', ''); ?>
  <?php if ($outlets): ?>
    <div class="strip">
      <?php miniStat('Most stories', e((string)$outlets[0]['name']),
          '<span class="chip chip--flat">' . (int)$outlets[0]['stories'] . '</span>'); ?>
    </div>
  <?php endif; ?>
  <?= Chart::stackedBars(array_map(static fn($o) => [
      'label' => $o['name'],
      'segments' => [
          [(int)$o['pos'], Chart::POS, 'Positive'],
          [(int)$o['neu'], Chart::NEU, 'Neutral'],
          [(int)$o['neg'], Chart::NEG, 'Negative'],
      ],
      'note' => (string)(int)$o['stories'],
  ], $outlets)) ?>
  <?= Chart::legend([['name'=>'Positive','colour'=>Chart::POS],['name'=>'Neutral','colour'=>Chart::NEU],['name'=>'Negative','colour'=>Chart::NEG]]) ?>
<?php card_close(); ?>

<?php card_open('Media sentiment over time', 'stories per day'); ?>
  <?php if ($worst): ?>
    <div class="strip">
      <?php miniStat('Worst day', e(date('M j', strtotime($worst['d']))),
          '<span class="chip chip--down">' . $worst['n'] . ' negative</span>'); ?>
    </div>
  <?php endif; ?>
  <?= Chart::line($labels, [
      ['name' => 'Positive', 'points' => array_map(static fn($r) => (int)$r['pos'], $daily), 'colour' => Chart::POS],
      ['name' => 'Neutral',  'points' => array_map(static fn($r) => (int)$r['neu'], $daily), 'colour' => Chart::NEU],
      ['name' => 'Negative', 'points' => array_map(static fn($r) => (int)$r['neg'], $daily), 'colour' => Chart::NEG],
  ], ['height' => 220]) ?>
<?php card_close(); ?>

<?php card_open('Coverage', count($stories) . ' recent stories'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Date</th><th>Outlet</th><th>Type</th><th>Headline</th><th>Brand</th><th>Tone</th></tr></thead>
      <tbody>
      <?php foreach ($stories as $s): ?>
        <tr>
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M Y', strtotime((string)$s['published_at']))) ?></td>
          <td><strong><?= e((string)$s['outlet']) ?></strong></td>
          <td class="muted" style="font-size:11.5px"><?= e(ucfirst(strtolower((string)$s['kind']))) ?></td>
          <td style="max-width:60ch">
            <?php if ($s['url']): ?><a href="<?= e((string)$s['url']) ?>" target="_blank" rel="noopener"><?= e((string)$s['headline']) ?></a>
            <?php else: ?><?= e((string)$s['headline']) ?><?php endif; ?>
          </td>
          <td style="font-size:12px"><?= e((string)($s['brand_name'] ?? '—')) ?></td>
          <td><?= sentimentPill((string)$s['sentiment']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$stories): ?><tr><td colspan="6" class="muted">No stories in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
