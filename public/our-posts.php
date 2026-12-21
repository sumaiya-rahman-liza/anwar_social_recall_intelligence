<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

/*
 * Our posts -- the unit's own publishing, nothing else on the page.
 *
 * Content performance mixes ours with the market on purpose; this page
 * is the other question: what did WE put out, on which page, and what
 * did each post actually do. Everything here is from our own channels,
 * so the reach is MEASURED -- this is the one screen with no estimates
 * on it at all.
 */

$scope = Auth::scope();
$f  = Insights::filter($_GET, $scope, 365);
$unit = (int)$f['unit'];

$unitSql = "(? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
$unitArgs = [$unit, $unit, $unit];

$platSql = ''; $platArgs = [];
if ($f['platform']) {
    $platSql = " AND ct.platform IN (" . implode(',', array_fill(0, count($f['platform']), '?')) . ")";
    $platArgs = $f['platform'];
}

// The unit's connected channels: which page feeds this screen, when it
// was last read, and how much of it we hold. "Connected" is a claim a
// reader can check -- the handle opens the page itself.
$channels = Db::rows(
    "SELECT c.id, c.platform, c.handle, c.url, c.last_ok_at, b.name AS brand,
            (SELECT COUNT(*) FROM sl_content x WHERE x.channel_id = c.id AND x.permalink <> '') AS posts_held
       FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
      WHERE b.kind = 'OWN' AND b.status = 'ACTIVE' AND c.status = 'ACTIVE'
        AND c.access IN ('OWNED', 'PUBLIC_API') AND $unitSql
      ORDER BY c.platform, b.name", $unitArgs);

// Real posts only: a row with no permalink cannot be opened, so it is
// demo furniture and has no business on a page about what we published.
$baseWhere = "b.kind = 'OWN' AND b.status = 'ACTIVE' AND ct.permalink <> ''
        AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
        AND $unitSql $platSql";
$baseArgs = array_merge([$f['from'], $f['to']], $unitArgs, $platArgs);

$tot = Db::row(
    "SELECT COUNT(DISTINCT ct.id) posts,
            SUM(m.reach) reach, SUM(COALESCE(m.views, m.video_views)) views,
            SUM(m.likes) likes, SUM(m.comments) comments, SUM(m.shares) shares,
            SUM(m.clicks) clicks, SUM(m.engagement) engagement
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2 WHERE m2.content_id = ct.id)
      WHERE $baseWhere", $baseArgs) ?: [];

$er = (int)($tot['reach'] ?? 0) > 0
    ? round(100 * (int)($tot['engagement'] ?? 0) / (int)$tot['reach'], 2) : null;

$o = max(0, (int)($_GET['o'] ?? 0));
$posts = Db::rows(
    "SELECT ct.*, b.name AS brand, c.handle AS page,
            m.reach, COALESCE(m.views, m.video_views) AS views, m.likes, m.comments,
            m.shares, m.clicks, m.engagement
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2 WHERE m2.content_id = ct.id)
      WHERE $baseWhere
      ORDER BY ct.published_at DESC LIMIT 50 OFFSET $o", $baseArgs);

shell_head('Our posts', 'our-posts.php', ['Social · Monitor']);
?>

<h1>Our posts — <?= e(Unit::name()) ?></h1>
<p class="lede">
  What this unit published, post by post, with the numbers its own pages report.
  Everything on this screen is <strong>measured</strong> — it is the one page in the
  portal with no estimate on it — and every post opens on the platform it lives on.
</p>

<?php filterBar($f); ?>

<?php card_open('Connected channels', 'where these posts come from'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Brand</th><th>Platform</th><th>Page / channel</th>
                 <th class="n">Posts held</th><th>Last read</th></tr></thead>
      <tbody>
      <?php foreach ($channels as $c): ?>
        <tr>
          <td><strong><?= e((string)$c['brand']) ?></strong></td>
          <td><?= e(ucwords(strtolower((string)$c['platform']))) ?></td>
          <td><?php if ($c['url']): ?><a href="<?= e((string)$c['url']) ?>" target="_blank" rel="noopener"><?= e((string)$c['handle']) ?> ↗</a>
              <?php else: ?><?= e((string)$c['handle']) ?: '—' ?><?php endif; ?></td>
          <td class="n"><?= num($c['posts_held']) ?></td>
          <td class="muted" style="font-size:11.5px"><?= $c['last_ok_at'] ? e(ago((string)$c['last_ok_at'])) : 'never' ?></td>
        </tr>
      <?php endforeach; if (!$channels): ?>
        <tr><td colspan="5" class="muted">No connected channel for this unit yet — link one on
            <a href="channels.php">Channels</a>.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<div class="grid g4">
  <?php
  kpi('Posts', num($tot['posts'] ?? 0), '', 'in this period, across ' . count($channels) . ' channel(s)');
  kpi('People reached', num($tot['reach'] ?? 0), '', 'Measured ' . provenance('MEASURED'));
  kpi('Engagement', num($tot['engagement'] ?? 0), '',
      num($tot['likes'] ?? 0) . ' reactions · ' . num($tot['comments'] ?? 0) . ' comments · '
      . num($tot['shares'] ?? 0) . ' shares');
  kpi('Engagement rate', $er === null ? '—' : $er . '%', '',
      $er === null ? 'needs posts with measured reach' : 'engagement over measured reach');
  ?>
</div>

<?php card_open('Every post', 'newest first — the numbers are each post\'s own'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Published</th><th>Page</th><th>Post</th><th>Type</th>
        <th class="n">Reach</th><th class="n">Views</th><th class="n">Reactions</th>
        <th class="n">Comments</th><th class="n">Shares</th><th class="n">Clicks</th>
        <th class="n">Eng.</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($posts as $p): ?>
        <tr class="is-own">
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M, H:i', strtotime((string)$p['published_at']))) ?></td>
          <td style="font-size:12px"><?= e((string)($p['page'] ?: $p['brand'])) ?></td>
          <td style="max-width:46ch"><?= e(mb_substr((string)$p['title'], 0, 120)) ?: '<span class="muted">(no caption)</span>' ?></td>
          <td style="font-size:11.5px"><?= e((string)$p['kind'] ?: strtolower((string)$p['platform'])) ?></td>
          <td class="n"><strong><?= $p['reach'] === null ? '—' : num((int)$p['reach']) ?></strong></td>
          <td class="n"><?= $p['views'] === null ? '—' : num((int)$p['views']) ?></td>
          <td class="n"><?= $p['likes'] === null ? '—' : num((int)$p['likes']) ?></td>
          <td class="n"><?= $p['comments'] === null ? '—' : num((int)$p['comments']) ?></td>
          <td class="n"><?= $p['shares'] === null ? '—' : num((int)$p['shares']) ?></td>
          <td class="n"><?= $p['clicks'] === null ? '—' : num((int)$p['clicks']) ?></td>
          <td class="n"><?= $p['engagement'] === null ? '—' : num((int)$p['engagement']) ?></td>
          <td><a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener">Open ↗</a></td>
        </tr>
      <?php endforeach; if (!$posts): ?>
        <tr><td colspan="12" class="muted">No posts in this period under the current filters.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($o > 0 || count($posts) === 50): ?>
    <div class="toolbar" style="margin:12px 0 0">
      <?php if ($o > 0): ?><a class="btn btn--ghost btn--sm" href="our-posts.php?<?= e(fq($f, ['o' => max(0, $o - 50)])) ?>">← Newer</a><?php endif; ?>
      <span class="toolbar__sp"></span>
      <?php if (count($posts) === 50): ?><a class="btn btn--ghost btn--sm" href="our-posts.php?<?= e(fq($f, ['o' => $o + 50])) ?>">Older →</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php card_close(); ?>

<?php shell_foot();
