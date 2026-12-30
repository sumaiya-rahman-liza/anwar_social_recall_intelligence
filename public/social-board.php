<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

/*
 * Analytics board -- the Fanpage Karma-style scoreboard on one page:
 * our brand next to the rivals in THIS unit, by followers, by output,
 * and by engagement. Everything is unit-scoped exactly as Competitor
 * posts is (slide the unit at the top and the whole board follows), and
 * every bar is the same server-drawn SVG/CSS the rest of the portal
 * uses -- it just grows on load so the board reads as it fills.
 *
 * Honesty, the same as every other screen: followers are a platform's
 * own public figure; posts, views and engagement are measured for
 * everyone; a competitor's REACH is published by nobody and so is not
 * charted here -- Competitor posts carries the modelled reach, labelled.
 */

$scope = Auth::scope();
$f    = Insights::filter($_GET, $scope, 365);
$unit = (int)$f['unit'];
// Conglomerates by the arm that fights in this unit ('Akij Cement').
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

// Same unit scope + channel pin as Competitor posts: a conglomerate's
// cement account stays out of the Polymer board, and unit 0 (head
// office) sees every brand.
$unitSql = "(? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
            AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)";
$unitArgs = [$unit, $unit, $unit, $unit, $unit];

$platSql = ''; $platArgs = [];
if ($f['platform']) {
    $platSql = " AND ct.platform IN (" . implode(',', array_fill(0, count($f['platform']), '?')) . ")";
    $platArgs = $f['platform'];
}

$metricJoin = "LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2 WHERE m2.content_id = ct.id)";
// permalink <> '' is the demo filter, as on every competitor screen: a
// row that cannot open on the platform is not evidence.
$window = "ct.permalink <> '' AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)";

// Output and engagement per brand, ours pinned first as the benchmark.
$brands = Db::rows(
    "SELECT b.id, b.name, b.kind,
            COUNT(DISTINCT ct.id) posts,
            SUM(m.engagement) engagement,
            SUM(COALESCE(m.views, m.video_views)) views
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       $metricJoin
      WHERE b.status = 'ACTIVE' AND $window AND $unitSql $platSql
      GROUP BY b.id, b.name, b.kind
      ORDER BY b.kind = 'OWN' DESC, posts DESC",
    array_merge([$f['from'], $f['to']], $unitArgs, $platArgs));

// Followers: a platform's own public figure, latest per brand's FB page.
// Not every brand has a follower snapshot yet (it rides in on the
// Fanpage Karma import and the hourly watch sweep), so this chart shows
// only the brands we actually have a number for.
$folRows = Db::rows(
    "SELECT b.id, b.name, b.kind, s.followers
       FROM sl_brand b
       JOIN sl_channel c ON c.brand_id = b.id AND c.platform = 'FACEBOOK'
       JOIN sl_channel_snapshot s ON s.channel_id = c.id
            AND s.snap_date = (SELECT MAX(s2.snap_date) FROM sl_channel_snapshot s2
                                WHERE s2.channel_id = c.id AND s2.followers IS NOT NULL)
      WHERE b.status = 'ACTIVE' AND s.followers IS NOT NULL
        AND (? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
        AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)
      ORDER BY s.followers DESC",
    $unitArgs);

$ours   = array_values(array_filter($brands, static fn($r) => $r['kind'] === 'OWN'));
$rivals = array_values(array_filter($brands, static fn($r) => $r['kind'] === 'COMPETITOR'));
$ourPosts = array_sum(array_map(static fn($r) => (int)$r['posts'], $ours));
$ourEng   = array_sum(array_map(static fn($r) => (int)$r['engagement'], $ours));
$rivalEng = array_sum(array_map(static fn($r) => (int)$r['engagement'], $rivals));

// One bar per brand, ours its own colour and the rivals neutral grey --
// the board is comparing us to the field, not the rivals to each other.
$barRow = static function (array $r, string $key) use ($bn): array {
    return [
        'label'  => $bn($r['id'], $r['name']),
        'value'  => (float)($r[$key] ?? 0),
        'is_own' => $r['kind'] === 'OWN',
        'href'   => 'brand.php?id=' . (int)$r['id'],
    ];
};
$sortBy = static function (array $rows, string $key): array {
    usort($rows, static fn($a, $b) => (float)($b[$key] ?? 0) <=> (float)($a[$key] ?? 0));
    return $rows;
};

// Avg engagement per post -- a small page that out-engages a loud one is
// the finding a totals bar hides.
$withAvg = array_map(static function ($r) {
    $r['avg'] = (int)$r['posts'] > 0 ? (int)$r['engagement'] / (int)$r['posts'] : 0;
    return $r;
}, $brands);

shell_head('Analytics board', 'social-board.php', ['Social · Monitor']);
?>

<h1>Analytics board — <?= e(Unit::name()) ?></h1>
<p class="lede">
  <?= e(Unit::name()) ?> next to the rivals in its own markets — followers, output and
  engagement, side by side, the way a Fanpage Karma dashboard reads. Slide the unit at the top
  (or ← →) and the whole board follows. Followers are each platform's <strong>own public
  number</strong>; posts and engagement are <strong>measured for everyone</strong>; a rival's
  reach is published by nobody, so it is not charted here.
</p>

<?php filterBar($f); ?>

<div class="grid g4">
  <?php
  kpi('Our posts', num($ourPosts), '', count($ours) . ' of our profile(s), this window');
  kpi('Our engagement', num($ourEng), '', 'reactions, comments and shares — measured');
  kpi('Share of engagement',
      ($ourEng + $rivalEng) > 0 ? pct(round(100 * $ourEng / ($ourEng + $rivalEng), 1)) : '—',
      '', 'ours vs the rivals we can measure');
  kpi('Rivals on the board', (string)count($rivals), '', 'competing in this unit’s markets');
  ?>
</div>

<div class="grid g2">
  <?php card_open('Followers by profile', 'each page’s own public figure, newest on file'); ?>
    <div class="board-animate">
      <?= Chart::profileColumns(array_map(static fn($r) => $barRow($r, 'followers'), array_slice($folRows, 0, 9)),
          ['empty' => 'No follower figures for this unit yet — they arrive with the Fanpage Karma import and the hourly FB watch sweep.']) ?>
    </div>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      Followers ride in through the <a href="watch.php">FB watchlist</a> imports and the hourly
      sweep. A brand with no bar simply has no number on file yet.
    </p>
  <?php card_close(); ?>

  <?php card_open('Posts by profile', 'how much each brand published, this window'); ?>
    <div class="board-animate">
      <?= Chart::profileColumns(array_map(static fn($r) => $barRow($r, 'posts'), array_slice($sortBy($brands, 'posts'), 0, 9)),
          ['empty' => 'Nobody we can see published in this period.']) ?>
    </div>
  <?php card_close(); ?>
</div>

<div class="grid g2">
  <?php card_open('Engagement by profile', 'reactions + comments + shares, measured'); ?>
    <div class="board-animate">
      <?= Chart::profileColumns(array_map(static fn($r) => $barRow($r, 'engagement'), array_slice($sortBy($brands, 'engagement'), 0, 9)),
          ['empty' => 'No measured engagement in this period.']) ?>
    </div>
  <?php card_close(); ?>

  <?php card_open('Engagement per post', 'who earns most from each thing they publish'); ?>
    <div class="board-animate">
      <?= Chart::profileColumns(array_map(static fn($r) => $barRow($r, 'avg'), array_slice($sortBy($withAvg, 'avg'), 0, 9)),
          ['empty' => 'No measured engagement in this period.']) ?>
    </div>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      A small page that out-engages a loud one is competing for attention above its size — a
      planning signal a totals bar hides.
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('Every brand on the board', 'the table the bars are drawn from'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Brand</th><th>Whose</th><th class="n">Followers</th><th class="n">Posts</th>
        <th class="n">Engagement</th><th class="n">Avg eng / post</th><th class="n">Views</th>
      </tr></thead>
      <tbody>
      <?php
      // Followers keyed by brand id, to print beside each row.
      $folBy = [];
      foreach ($folRows as $r) $folBy[(int)$r['id']] = (int)$r['followers'];
      foreach ($brands as $b):
        $own = $b['kind'] === 'OWN';
        $p = max(1, (int)$b['posts']); ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td><a href="brand.php?id=<?= (int)$b['id'] ?>"><strong><?= e($bn($b['id'], $b['name'])) ?></strong></a></td>
          <td><?= $own ? '<span class="pill pill--pos">ours</span>' : '<span class="pill">rival</span>' ?></td>
          <td class="n"><?= isset($folBy[(int)$b['id']]) ? num($folBy[(int)$b['id']]) : '—' ?></td>
          <td class="n"><strong><?= num($b['posts']) ?></strong></td>
          <td class="n"><?= num($b['engagement']) ?></td>
          <td class="n"><?= number_format((int)$b['engagement'] / $p, 1) ?></td>
          <td class="n"><?= $b['views'] === null ? '—' : num((int)$b['views']) ?></td>
        </tr>
      <?php endforeach; if (!$brands): ?>
        <tr><td colspan="7" class="muted">Nobody we can see published in this period.
            Blind channels are listed on <a href="channels.php?access=UNRESOLVED">Channels</a>.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    The same window and filters as the bars above. Followers are a platform's own figure;
    everything else is measured from public engagement. Full post-by-post detail is on
    <a href="competitor-posts.php?<?= e(fq($f)) ?>">Competitor posts</a>.
  </p>
<?php card_close(); ?>

<?php shell_foot();
