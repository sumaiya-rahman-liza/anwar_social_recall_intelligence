<?php
declare(strict_types=1);

/*
 * Content performance -- every post, with its numbers and a link to it.
 *
 * Modelled on the Digital Marketing table in the marketing portal,
 * because that is the view the team already reads: thumbnail, title
 * that opens the real post, format, published date and time, reach,
 * engagement broken into reactions / comments / shares, video views,
 * and engagement rate. Sorted by reach, most first.
 *
 * The one difference is provenance. Reach on our own posts is measured
 * and marked so; a competitor's post has no reach anywhere in the
 * world, so the column shows the modelled figure and says it is
 * modelled. And a post with no permalink is never dressed up as one
 * that has — it says so, and Evidence mode filters it out.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$f    = Insights::filter($_GET, Auth::scope());
$unit = Unit::id();
// Arm names for conglomerates; the channel pin keeps a pinned
// channel's posts inside its own unit's view.
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

$whose    = ($_GET['whose'] ?? 'OWN') === 'ALL' ? 'ALL' : 'OWN';
$platform = strtoupper((string)($_GET['plat'] ?? ''));
$sort     = in_array($_GET['sort'] ?? '', ['reach', 'eng', 'new', 'er'], true) ? $_GET['sort'] : 'reach';

/* ---------- the posts ---------- */
$sql = "SELECT ct.id, ct.ext_id, ct.platform, ct.published_at, ct.kind, ct.title, ct.body,
               ct.permalink, ct.thumb_url, ct.duration_s,
               b.id AS brand_id, b.name AS brand_name, b.kind AS brand_kind,
               c.access,
               m.snap_date, m.views, m.reach, m.est_reach, m.likes, m.comments,
               m.shares, m.video_views, m.engagement, m.source
          FROM sl_content ct
          JOIN sl_channel c ON c.id = ct.channel_id
          JOIN sl_brand   b ON b.id = c.brand_id
          LEFT JOIN sl_content_metric m
                 ON m.content_id = ct.id
                AND m.snap_date = (SELECT MAX(snap_date) FROM sl_content_metric WHERE content_id = ct.id)
         WHERE ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
           AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)";
$args = [$f['from'], $f['to'], $unit, $unit];

if ($whose === 'OWN') $sql .= " AND b.kind = 'OWN'";
if ($platform !== '') { $sql .= " AND ct.platform = ?"; $args[] = $platform; }
if ($unit > 0) {
    $sql .= " AND (b.sbu_id = ? OR EXISTS (
                SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                 WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
    $args[] = $unit; $args[] = $unit;
}
$sql .= match ($sort) {
    'eng' => " ORDER BY COALESCE(m.engagement,0) DESC",
    'new' => " ORDER BY ct.published_at DESC",
    'er'  => " ORDER BY (COALESCE(m.engagement,0) / GREATEST(1, COALESCE(m.reach, m.est_reach, m.views, 1))) DESC",
    default => " ORDER BY COALESCE(m.reach, m.est_reach, m.views, 0) DESC",
};
$sql .= " LIMIT 120";
$posts = Db::rows($sql, $args);

/* ---------- headline numbers ---------- */
$tot = ['posts' => count($posts), 'reach' => 0, 'eng' => 0, 'views' => 0, 'measured' => 0, 'linked' => 0];
foreach ($posts as $p) {
    $tot['reach'] += (int)($p['reach'] ?? $p['est_reach'] ?? 0);
    $tot['eng']   += (int)($p['engagement'] ?? 0);
    $tot['views'] += (int)($p['video_views'] ?? $p['views'] ?? 0);
    if ($p['reach'] !== null) $tot['measured']++;
    if (trim((string)$p['permalink']) !== '') $tot['linked']++;
}
$avgEr = $tot['reach'] > 0 ? 100 * $tot['eng'] / $tot['reach'] : null;
$hasVid = false;
foreach ($posts as $p) if ((int)($p['video_views'] ?? 0) > 0) { $hasVid = true; break; }

$asOf = null;
foreach ($posts as $p) if ($p['snap_date']) { $asOf = (string)$p['snap_date']; break; }

$lnk = static fn(array $o): string => 'posts.php?' . fq($f, array_merge(
    ['whose' => $whose, 'plat' => $platform ?: null, 'sort' => $sort], $o));

shell_head('Content performance', 'posts.php', ['Monitor']);
?>

<h1>Content performance — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Every post in the window, most reach first. The title opens the real post on the platform.
  <?= $asOf ? 'Numbers as of ' . e(date('j M', strtotime($asOf))) . '.' : '' ?>
</p>

<?php oursStrip(Insights::oursVsRivals($f)); ?>

<?php filterBar($f, ['keep' => ['whose' => $whose, 'plat' => $platform, 'sort' => $sort]]); ?>

<div class="toolbar">
  <div class="tabs">
    <a href="<?= e($lnk(['whose' => 'OWN'])) ?>" class="<?= $whose === 'OWN' ? 'is-active' : '' ?>">Our posts</a>
    <a href="<?= e($lnk(['whose' => 'ALL'])) ?>" class="<?= $whose === 'ALL' ? 'is-active' : '' ?>">Ours &amp; competitors</a>
  </div>
  <div class="tabs">
    <a href="<?= e($lnk(['plat' => null])) ?>" class="<?= $platform === '' ? 'is-active' : '' ?>">All channels</a>
    <?php foreach (['FACEBOOK' => 'Facebook', 'YOUTUBE' => 'YouTube', 'INSTAGRAM' => 'Instagram'] as $k => $v): ?>
      <a href="<?= e($lnk(['plat' => $k])) ?>" class="<?= $platform === $k ? 'is-active' : '' ?>"><?= $v ?></a>
    <?php endforeach; ?>
  </div>
  <span class="toolbar__sp"></span>
  <div class="tabs">
    <?php foreach (['reach' => 'Reach', 'eng' => 'Engagement', 'er' => 'ER', 'new' => 'Newest'] as $k => $v): ?>
      <a href="<?= e($lnk(['sort' => $k])) ?>" class="<?= $sort === $k ? 'is-active' : '' ?>"><?= $v ?></a>
    <?php endforeach; ?>
  </div>
</div>

<div class="grid g4">
  <?php
  kpi('Posts', (string)$tot['posts'], '', $whose === 'OWN' ? 'Published by our own channels' : 'Ours and competitors');
  kpi('Total reach', num($tot['reach']), '',
      $tot['measured'] . ' of ' . $tot['posts'] . ' measured ' . provenance($tot['measured'] ? 'MEASURED' : 'ESTIMATED'));
  kpi('Engagement', num($tot['eng']), '', 'Reactions, comments and shares');
  kpi('Engagement rate', $avgEr === null ? '—' : pct($avgEr, 2), '', 'Engagement ÷ reach, across the window');
  ?>
</div>

<?php emptyHint($f, 'posts', (int)$tot['posts']); ?>

<?php if ($tot['posts'] > 0 && $tot['linked'] < $tot['posts']): ?>
  <?php notice('<strong>' . $tot['linked'] . ' of ' . $tot['posts'] . ' posts have a working link.</strong> '
    . 'The rest came from a source that gives no public permalink — demo rows, or a Page-level '
    . 'figure with no single post behind it. They are marked below and excluded from Evidence mode.',
    $tot['linked'] === 0 ? 'warn' : 'info'); ?>
<?php endif; ?>

<?php card_open($tot['posts'] . ' post(s)', $asOf ? 'numbers as of ' . e(date('j M Y', strtotime($asOf))) : ''); ?>
  <div class="tbl-wrap">
    <table class="tbl posts">
      <thead>
        <tr>
          <th style="width:62px">Post</th>
          <th>Content</th>
          <th>Published</th>
          <th class="n">Reach</th>
          <th class="n">Engagement</th>
          <?php if ($hasVid): ?><th class="n">Video views</th><?php endif; ?>
          <th class="n">ER</th>
          <th>Proof</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($posts as $p):
        $own     = $p['brand_kind'] === 'OWN';
        $measured = $p['reach'] !== null;
        $reach   = $measured ? (int)$p['reach'] : ($p['est_reach'] !== null ? (int)$p['est_reach'] : null);
        $er      = ($reach && (int)($p['engagement'] ?? 0) > 0) ? 100 * (int)$p['engagement'] / $reach : null;
        $title   = trim((string)$p['title']) !== '' ? (string)$p['title']
                   : mb_substr(trim((string)$p['body']), 0, 90);
        if ($title === '') $title = '(no caption)';
        $kind    = (string)$p['kind'];
        $isVideo = (bool)preg_match('/video|reel|short/i', $kind);
      ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td>
            <?php if ($p['thumb_url']): ?>
              <img class="pthumb" src="<?= e((string)$p['thumb_url']) ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
              <span class="pthumb pthumb--none"><?= $isVideo ? '▶' : '▣' ?></span>
            <?php endif; ?>
          </td>
          <td style="min-width:220px;max-width:340px">
            <div class="ptitle">
              <?php if ($p['permalink']): ?>
                <a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener noreferrer"><?= e($title) ?> ↗</a>
              <?php else: ?>
                <?= e($title) ?>
              <?php endif; ?>
            </div>
            <div class="pmeta">
              <?= e($kind !== '' ? ucfirst(strtolower($kind)) : 'Post') ?>
              · <?= e($bn($p['brand_id'], $p['brand_name'])) ?>
              · <?= e((string)$p['platform']) ?>
              <?php if ($p['duration_s']): ?>
                · <?= e(gmdate((int)$p['duration_s'] >= 3600 ? 'H:i:s' : 'i:s', (int)$p['duration_s'])) ?>
              <?php endif; ?>
            </div>
            <?php if (!$p['permalink']): ?>
              <div class="pmeta"><span class="pill pill--demo">No public link</span></div>
            <?php endif; ?>
          </td>
          <td style="white-space:nowrap">
            <?= e(date('d M', strtotime((string)$p['published_at']))) ?>
            <div class="pmeta"><?= e(date('H:i', strtotime((string)$p['published_at']))) ?></div>
          </td>
          <td class="n">
            <?php if ($reach === null): ?>
              <span class="muted">Not read yet</span>
            <?php else: ?>
              <strong><?= num($reach) ?></strong>
              <div class="pmeta"><?= $measured ? 'measured' : 'estimated' ?></div>
            <?php endif; ?>
          </td>
          <td class="n">
            <?php if (($p['engagement'] ?? null) !== null): ?>
              <strong><?= num($p['engagement']) ?></strong>
              <div class="pmeta pbreak">
                <?php if ($p['likes'] !== null): ?><span title="reactions">♡ <?= num($p['likes']) ?></span><?php endif; ?>
                <?php if ($p['comments'] !== null): ?><span title="comments">💬 <?= num($p['comments']) ?></span><?php endif; ?>
                <?php if ($p['shares'] !== null): ?><span title="shares">↗ <?= num($p['shares']) ?></span><?php endif; ?>
              </div>
            <?php else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <?php if ($hasVid): ?>
            <td class="n"><?= ($p['video_views'] ?? null) !== null ? num($p['video_views']) : '' ?></td>
          <?php endif; ?>
          <td class="n per"><?= $er === null ? '' : pct($er, 1) ?></td>
          <td><?= evidenceLink($p['permalink'] ?? null, 'Open') ?></td>
        </tr>
      <?php endforeach; ?>

      <?php if (!$posts): ?>
        <tr><td colspan="<?= $hasVid ? 8 : 7 ?>" class="muted" style="padding:20px 9px">
          <strong>No posts on file for <?= e(Unit::name()) ?> in this window.</strong><br>
          Our own Facebook posts arrive from the marketing app's Page sync (they come with
          their permalinks). Competitor and YouTube posts arrive from
          <span class="kbd">php bin/sweep.php</span> once a YouTube key is saved on
          <a href="setup.php">Setup</a>. Widen the date range, or switch to
          <a href="<?= e($lnk(['whose' => 'ALL'])) ?>">ours &amp; competitors</a>.
        </td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <p class="muted" style="font-size:11.5px;margin-top:12px">
    <strong>Reach is two different things in this table.</strong> On our own posts it is
    measured, from the Page's own insights. On a competitor's it is modelled — no platform
    reports a rival's reach to anybody — and on YouTube it is the published view count, which
    is real. Each row says which.
  </p>
<?php card_close(); ?>

<?php shell_foot();
