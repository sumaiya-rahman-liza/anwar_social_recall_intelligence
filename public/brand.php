<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . "/../app/Templates/layout.php";
Auth::require();

$scope    = Auth::scope();
$brandId  = (int)($_GET['id'] ?? 0);
$marketId = (int)($_GET['market'] ?? 0);
$brand    = $brandId ? BrandRegistry::brand($brandId) : null;

if ($brand && $brand['kind'] === 'OWN' && $scope
    && $brand['sbu_id'] !== null && !in_array((int)$brand['sbu_id'], $scope, true)) {
    $brand = null;      // another unit's brand
}

if (!$brand) {
    layout_head('Brand', 'sov.php');
    echo '<h1>Brand not found</h1>';
    notice('That brand does not exist, or it belongs to another business unit.', 'warn');
    layout_foot();
    exit;
}

$own = $brand['kind'] === 'OWN';
$channels = BrandRegistry::channels($brandId);
$markets  = Db::rows("SELECT m.* FROM sl_market m
                      JOIN sl_brand_market bm ON bm.market_id = m.id
                     WHERE bm.brand_id = ? ORDER BY m.sort_order", [$brandId]);

/* ---------- follower trend, per platform ---------- */
$trend = Db::rows(
    "SELECT c.platform, s.snap_date, s.followers
       FROM sl_channel_snapshot s
       JOIN sl_channel c ON c.id = s.channel_id
      WHERE c.brand_id = ? AND s.followers IS NOT NULL
        AND s.snap_date >= (CURDATE() - INTERVAL 180 DAY)
      ORDER BY c.platform, s.snap_date", [$brandId]);

$byPlatform = [];
foreach ($trend as $t) $byPlatform[$t['platform']][] = $t;

/* ---------- top content ---------- */
$top = Db::rows(
    "SELECT v.*, c.platform AS plat
       FROM sl_v_content_now v
       JOIN sl_channel c ON c.id = v.channel_id
      WHERE c.brand_id = ?
        AND v.published_at >= (CURDATE() - INTERVAL 90 DAY)
      ORDER BY COALESCE(v.engagement, 0) DESC
      LIMIT 12", [$brandId]);

/* ---------- share of voice, where it competes ---------- */
$month = date('Y-m-01');
$sov = Db::rows(
    "SELECT s.*, m.name AS market_name
       FROM sl_sov s JOIN sl_market m ON m.id = s.market_id
      WHERE s.brand_id = ? AND s.period_kind = 'MONTH'
        AND s.period_start = ? AND s.platform = 'ALL'
      ORDER BY s.engagement DESC", [$brandId, $month]);

$armsB = BrandRegistry::arms(Unit::id());
$brandShown = $armsB[(int)$brand['id']] ?? (string)$brand['name'];
layout_head($brandShown, $own ? 'index.php' : 'sov.php');
?>

<div class="pagehead">
  <h1><?= e($brandShown) ?>
    <?= $own ? '<span class="badge badge--measured">Anwar</span>'
             : '<span class="badge badge--blind">Competitor</span>' ?></h1>
  <p class="sub">
    <?= $brand['company'] ? e((string)$brand['company']) . ' · ' : '' ?>
    <?= $markets ? e(implode(' · ', array_column($markets, 'name'))) : 'No market assigned' ?>
  </p>
</div>

<?php if ($brand['notes']): ?>
  <?php notice('<strong>Data-quality note from the brand register:</strong> ' . e((string)$brand['notes']), 'warn'); ?>
<?php endif; ?>

<?php if (!$own): ?>
  <?php notice('<strong>Everything on this page about a competitor is public data.</strong> '
    . 'Follower counts and per-post engagement are published by the platforms. Reach is not, '
    . 'and never is for an account we do not hold a token for — where a reach figure appears '
    . 'below it is modelled, and labelled.', 'info'); ?>
<?php endif; ?>

<!-- ============ channels ============ -->
<div class="card">
  <div class="card__head">
    <h2>Accounts</h2>
    <a class="btn btn--ghost btn--sm" href="channels.php?q=<?= e(rawurlencode((string)$brand['name'])) ?>">Edit accounts</a>
  </div>
  <div class="tablewrap">
    <table class="data">
      <thead>
        <tr><th>Platform</th><th>Account</th><th class="n">Followers</th>
            <th class="n">Lifetime views</th><th class="n">Posts on file</th>
            <th>How</th><th>Last read</th></tr>
      </thead>
      <tbody>
      <?php foreach ($channels as $c):
        $posts = (int)Db::one("SELECT COUNT(*) FROM sl_content WHERE channel_id = ?",
                   [(int)$c['channel_id']], 0);
      ?>
        <tr>
          <td><strong><?= e((string)$c['platform']) ?></strong></td>
          <td><?php if ($c['url']): ?>
                <a href="<?= e((string)$c['url']) ?>" target="_blank" rel="noopener"><?= e((string)($c['handle'] ?: 'open')) ?></a>
              <?php else: ?><span class="muted"><?= e((string)$c['handle']) ?: 'not tracked' ?></span><?php endif; ?></td>
          <td class="n"><?= num($c['followers']) ?></td>
          <td class="n"><?= num($c['lifetime_views']) ?></td>
          <td class="n"><?= $posts ?: '—' ?></td>
          <td><?= accessBadge((string)$c['access']) ?></td>
          <td class="muted" style="font-size:12px"><?= e(ago($c['last_sync_at'] ?? null)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ============ follower growth ============ -->
<?php if ($byPlatform): ?>
<div class="card">
  <h2>Followers over the last 180 days</h2>
  <div class="grid grid--2">
  <?php foreach ($byPlatform as $plat => $series):
    $first = $series[0];
    $last  = $series[count($series) - 1];
    $delta = (int)$last['followers'] - (int)$first['followers'];
    $days  = max(1, (int)((strtotime((string)$last['snap_date']) - strtotime((string)$first['snap_date'])) / 86400));
  ?>
    <div>
      <h3><?= e((string)$plat) ?></h3>
      <div class="grid grid--4" style="grid-template-columns:repeat(3,1fr)">
        <?php
        tile('Now', num($last['followers']), e((string)$last['snap_date']));
        tile('Change', ($delta >= 0 ? '+' : '−') . num(abs($delta)), "over $days day(s)",
             $delta > 0 ? 'good' : ($delta < 0 ? 'bad' : ''));
        tile('Per day', ($delta >= 0 ? '+' : '−') . num(abs($delta) / $days), 'average');
        ?>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
  <p class="muted" style="font-size:12px">
    Growth is read by subtracting two daily snapshots, so a missed day costs nothing.
    A flat line usually means the account has not been synced, not that it stopped growing —
    check "Last read" above.
  </p>
</div>
<?php endif; ?>

<!-- ============ share of voice ============ -->
<?php if ($sov): ?>
<div class="card">
  <div class="card__head">
    <h2>Share of voice, <?= e(date('F Y', strtotime($month))) ?></h2>
    <span class="muted" style="font-size:12px">of the brands tracked in each market</span>
  </div>
  <div class="tablewrap">
    <table class="data">
      <thead>
        <tr><th>Market</th><th class="n">Posts</th><th class="n">Engagement</th>
            <th class="n">Eng. share</th><th class="n">Reach share</th>
            <th class="n">Coverage</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($sov as $s): ?>
        <tr>
          <td><?= e((string)$s['market_name']) ?></td>
          <td class="n"><?= num($s['posts']) ?></td>
          <td class="n"><?= num($s['engagement']) ?></td>
          <td class="n"><strong><?= pct($s['sov_pct']) ?></strong></td>
          <td class="n"><?= pct($s['reach_sov_pct']) ?></td>
          <td class="n"><?= pct($s['coverage_pct'], 0) ?></td>
          <td><a href="sov.php?market=<?= (int)$s['market_id'] ?>">Compare →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- ============ best content ============ -->
<div class="card">
  <div class="card__head">
    <h2>Best-performing posts, last 90 days</h2>
    <span class="muted" style="font-size:12px">by engagement</span>
  </div>
  <?php if (!$top): ?>
    <p class="muted">No posts on file yet for this brand.</p>
  <?php else: ?>
  <div class="tablewrap">
    <table class="data">
      <thead>
        <tr><th>Published</th><th>Platform</th><th>Post</th>
            <th class="n">Views</th><th class="n">Likes</th><th class="n">Comments</th>
            <th class="n">Engagement</th><th class="n">Reach</th><th>Reach is</th></tr>
      </thead>
      <tbody>
      <?php foreach ($top as $t):
        $measured = $t['reach'] !== null;
        $reach = $measured ? $t['reach'] : $t['est_reach'];
      ?>
        <tr>
          <td class="muted" style="font-size:12px;white-space:nowrap"><?= e(date('d M Y', strtotime((string)$t['published_at']))) ?></td>
          <td><?= e((string)$t['plat']) ?></td>
          <td style="max-width:40ch">
            <?php if ($t['permalink']): ?>
              <a href="<?= e((string)$t['permalink']) ?>" target="_blank" rel="noopener"><?= e(mb_substr((string)$t['title'], 0, 90)) ?></a>
            <?php else: ?><?= e(mb_substr((string)$t['title'], 0, 90)) ?><?php endif; ?>
            <?php if ($t['kind']): ?> <span class="pill"><?= e((string)$t['kind']) ?></span><?php endif; ?>
          </td>
          <td class="n"><?= num($t['views']) ?></td>
          <td class="n"><?= num($t['likes']) ?></td>
          <td class="n"><?= num($t['comments']) ?></td>
          <td class="n"><strong><?= num($t['engagement']) ?></strong></td>
          <td class="n"><?= num($reach) ?></td>
          <td><?= $measured
                 ? '<span class="badge badge--measured">Measured</span>'
                 : ($t['plat'] === 'YOUTUBE'
                     ? '<span class="badge badge--measured">Views</span>'
                     : ($reach === null ? '<span class="badge badge--blind">Unknown</span>'
                                        : '<span class="badge badge--modelled">Estimated</span>')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:12px;margin-top:12px">
    On YouTube the "reach" column is the real published view count, which is why it is marked
    measured rather than estimated even for a competitor.
  </p>
  <?php endif; ?>
</div>

<?php layout_foot();
