<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

/*
 * Competitor posts -- what the rivals published, brand by brand.
 *
 * The mirror of Our posts, with one honest difference the page says out
 * loud: a competitor's reach is not published by any platform, so their
 * reach column is MODELLED (fitted on our own posts) and labelled, while
 * posts, views, likes and engagement are measured -- that data is public.
 *
 * What is on this page today is what can lawfully be collected:
 * YouTube, completely; Facebook not at all until Meta grants Page
 * Public Content Access. An empty Facebook column here is a statement
 * about Meta's rules, not about the rivals' activity.
 */

$scope = Auth::scope();
$f  = Insights::filter($_GET, $scope, 365);
$unit = (int)$f['unit'];
// Which arm of a conglomerate this unit is actually up against.
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

// The brand scope, AND the channel pin: a channel pinned to another
// unit (a conglomerate's cement account) keeps its posts out of this
// unit's competitor numbers, exactly as pinned sites stay out of the
// wrong Website watch list.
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

// permalink <> '' is the demo filter: seeded rows have no live post to
// open, and a competitor page padded with invented posts would be the
// exact "confidently wrong" failure this portal exists to avoid.
$metricJoin = "LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2 WHERE m2.content_id = ct.id)";
$window = "ct.permalink <> '' AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)";

// Per-brand standing, ours pinned on top as the benchmark: "how much
// did they post and what did it earn" is only readable next to ours.
$brands = Db::rows(
    "SELECT b.id, b.name, b.kind,
            COUNT(DISTINCT ct.id) posts,
            SUM(COALESCE(m.views, m.video_views)) views,
            SUM(m.likes) likes, SUM(m.comments) comments, SUM(m.shares) shares,
            SUM(m.engagement) engagement,
            SUM(COALESCE(m.reach, m.est_reach)) reach,
            MAX(ct.published_at) last_post
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       $metricJoin
      WHERE b.status = 'ACTIVE' AND $window AND $unitSql $platSql
      GROUP BY b.id, b.name, b.kind
      ORDER BY b.kind = 'OWN' DESC, engagement DESC, posts DESC",
    array_merge([$f['from'], $f['to']], $unitArgs, $platArgs));

$rivals = array_values(array_filter($brands, static fn($r) => $r['kind'] === 'COMPETITOR'));
$ours   = array_values(array_filter($brands, static fn($r) => $r['kind'] === 'OWN'));
$rTot = ['posts' => 0, 'engagement' => 0];
foreach ($rivals as $r) { $rTot['posts'] += (int)$r['posts']; $rTot['engagement'] += (int)$r['engagement']; }
$oTot = ['posts' => 0, 'engagement' => 0];
foreach ($ours as $r) { $oTot['posts'] += (int)$r['posts']; $oTot['engagement'] += (int)$r['engagement']; }

// How many rows the permalink filter hid. The filter is right -- a row
// that cannot open on the platform is not evidence -- but hiding rows
// without saying so reads as "nobody posted", which is a different claim.
$hidden = (int)Db::one(
    "SELECT COUNT(DISTINCT ct.id)
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
      WHERE b.status = 'ACTIVE' AND ct.permalink = ''
        AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
        AND $unitSql $platSql",
    array_merge([$f['from'], $f['to']], $unitArgs, $platArgs), 0);

$o = max(0, (int)($_GET['o'] ?? 0));
$posts = Db::rows(
    "SELECT ct.*, b.id AS brand_id, b.name AS brand,
            COALESCE(m.views, m.video_views) AS views, m.likes, m.comments, m.shares,
            m.engagement, COALESCE(m.reach, m.est_reach) AS reach
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       $metricJoin
      WHERE b.kind = 'COMPETITOR' AND b.status = 'ACTIVE' AND $window AND $unitSql $platSql
      ORDER BY ct.published_at DESC LIMIT 50 OFFSET $o",
    array_merge([$f['from'], $f['to']], $unitArgs, $platArgs));

shell_head('Competitor posts', 'competitor-posts.php', ['Social · Monitor']);
?>

<h1>Competitor posts — <?= e(Unit::name()) ?></h1>
<p class="lede">
  What the rivals published and what it earned them, next to ours for scale. Posts, views,
  likes and engagement are <strong>measured for everyone</strong> — that data is public.
  Reach is measured only for us; theirs is modelled from engagement and labelled.
</p>

<?php filterBar($f); ?>

<?php notice('<strong>Coverage:</strong> competitor YouTube is collected completely with an '
  . 'API key; without one, the public feed still brings each channel\'s latest ~15 videos. '
  . 'Competitor <strong>Facebook cannot be collected by anyone</strong> without Meta\'s '
  . 'Page Public Content Access approval — an empty Facebook column is Meta\'s rule, not '
  . 'rival silence. Our own Facebook comes from our Pages and is unaffected.', 'info'); ?>

<div class="grid g4">
  <?php
  kpi('Rival posts', num($rTot['posts']), '', count($rivals) . ' competitor(s) published in this period');
  kpi('Rival engagement', num($rTot['engagement']), '', 'reactions + comments + shares, measured');
  kpi('Our posts', num($oTot['posts']), '', 'same period, for scale');
  kpi('Our engagement', num($oTot['engagement']), '',
      $rTot['engagement'] > 0
        ? round(100 * $oTot['engagement'] / ($oTot['engagement'] + $rTot['engagement']), 1) . '% of the conversation'
        : 'rivals earned none in this window');
  ?>
</div>

<?php card_open('Brand by brand', 'ours pinned first as the benchmark'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Brand</th><th>Whose</th><th class="n">Posts</th><th class="n">Views</th>
        <th class="n">Likes</th><th class="n">Comments</th><th class="n">Shares</th>
        <th class="n">Engagement</th><th class="n">Avg eng / post</th>
        <th class="n">Reach</th><th>Reach is</th><th>Last post</th>
      </tr></thead>
      <tbody>
      <?php foreach ($brands as $b):
        $own = $b['kind'] === 'OWN';
        $p = max(1, (int)$b['posts']); ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td><strong><?= e($bn($b['id'], $b['name'])) ?></strong></td>
          <td><?= $own ? '<span class="pill pill--pos">ours</span>' : '<span class="pill">rival</span>' ?></td>
          <td class="n"><strong><?= num($b['posts']) ?></strong></td>
          <td class="n"><?= $b['views'] === null ? '—' : num((int)$b['views']) ?></td>
          <td class="n"><?= $b['likes'] === null ? '—' : num((int)$b['likes']) ?></td>
          <td class="n"><?= $b['comments'] === null ? '—' : num((int)$b['comments']) ?></td>
          <td class="n"><?= $b['shares'] === null ? '—' : num((int)$b['shares']) ?></td>
          <td class="n"><?= num($b['engagement']) ?></td>
          <td class="n"><?= number_format((int)$b['engagement'] / $p, 1) ?></td>
          <td class="n"><?= $b['reach'] === null ? '—' : num((int)$b['reach']) ?></td>
          <td><?= $own ? provenance('MEASURED') : provenance('ESTIMATED') ?></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('d M', strtotime((string)$b['last_post']))) ?></td>
        </tr>
      <?php endforeach; if (!$brands): ?>
        <tr><td colspan="12" class="muted">Nobody we can see published in this period.
            Blind channels are listed on <a href="channels.php?access=UNRESOLVED">Channels</a>.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    YouTube views are a measured reach for everyone — that is why YouTube is the backbone of
    competitor comparison. Facebook rival rows will appear here the day Meta approval lands.
    <?php if ($hidden > 0): ?>
      <br><?= num($hidden) ?> post(s) in this window carry no link to a live post (seeded or
      hand-entered rows) and are left out — every row shown here must open on the platform.
    <?php endif; ?>
  </p>
<?php card_close(); ?>

<?php
/*
 * Posting rhythm and format mix -- how often each brand publishes and
 * in what form. "They post three Shorts a week and we post one long
 * video a month" is a strategy finding that a totals table hides.
 */
$fmtRows = Db::rows(
    "SELECT b.id, b.name, b.kind AS whose,
            COALESCE(NULLIF(ct.kind, ''), 'post') AS fmt,
            COUNT(DISTINCT ct.id) AS n
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
      WHERE b.status = 'ACTIVE' AND $window AND $unitSql $platSql
      GROUP BY b.id, b.name, b.kind, fmt",
    array_merge([$f['from'], $f['to']], $unitArgs, $platArgs));

if ($fmtRows):
    $weeks = max(1.0, (strtotime((string)$f['to']) - strtotime((string)$f['from'])) / 604800);

    // One colour per format, stable across every bar.
    $fmtNames = array_values(array_unique(array_column($fmtRows, 'fmt')));
    $fmtColour = [];
    foreach ($fmtNames as $i => $k) $fmtColour[$k] = Chart::SERIES[$i % count(Chart::SERIES)];

    $byBrand = [];
    foreach ($fmtRows as $r) {
        $id = (int)$r['id'];
        $byBrand[$id] ??= ['name' => (string)$r['name'], 'own' => $r['whose'] === 'OWN',
                           'total' => 0, 'mix' => []];
        $byBrand[$id]['mix'][(string)$r['fmt']] = (int)$r['n'];
        $byBrand[$id]['total'] += (int)$r['n'];
    }
    // Ours first as the benchmark, then by output.
    usort($byBrand, static fn($a, $b) => [$b['own'], $b['total']] <=> [$a['own'], $a['total']]);

    card_open('Posting rhythm and format mix',
        'how often each brand publishes, and in what form — ours first as the benchmark');
    echo Chart::stackedBars(array_map(static function ($b) use ($fmtColour, $weeks) {
        $segments = [];
        foreach ($b['mix'] as $fmt => $n) $segments[] = [$n, $fmtColour[$fmt], ucfirst($fmt)];
        return [
            'label'    => $b['name'] . ($b['own'] ? ' (ours)' : ''),
            'segments' => $segments,
            'note'     => $b['total'] . ' post(s) · ' . number_format($b['total'] / $weeks, 1) . '/wk',
        ];
    }, array_slice($byBrand, 0, 14)), ['percent' => true]);
    echo Chart::legend(array_map(static fn($k) => [
        'name' => ucfirst($k), 'colour' => $fmtColour[$k],
    ], $fmtNames));
    echo '<p class="muted" style="font-size:11.5px;margin-top:10px">'
       . 'Counted on the same window and filters as the table above. A rival whose mix is all '
       . 'Shorts while ours is long-form is competing for a different buyer moment — that is a '
       . 'planning signal, not a vanity count.</p>';
    card_close();
endif; ?>

<?php card_open('Their recent posts', 'newest first, every one opens on the platform'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Published</th><th>Brand</th><th>Post</th><th>Platform</th>
        <th class="n">Views</th><th class="n">Likes</th><th class="n">Eng.</th>
        <th class="n">Est. reach</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($posts as $p): ?>
        <tr>
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M, H:i', strtotime((string)$p['published_at']))) ?></td>
          <td style="font-size:12px"><strong><?= e($bn($p['brand_id'], $p['brand'])) ?></strong></td>
          <td style="max-width:46ch"><?= e(mb_substr((string)$p['title'], 0, 120)) ?></td>
          <td style="font-size:11.5px"><?= e(ucwords(strtolower((string)$p['platform']))) ?></td>
          <td class="n"><?= $p['views'] === null ? '—' : num((int)$p['views']) ?></td>
          <td class="n"><?= $p['likes'] === null ? '—' : num((int)$p['likes']) ?></td>
          <td class="n"><?= $p['engagement'] === null ? '—' : num((int)$p['engagement']) ?></td>
          <td class="n"><?= $p['reach'] === null ? '—' : num((int)$p['reach']) ?></td>
          <td><a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener">Open ↗</a></td>
        </tr>
      <?php endforeach; if (!$posts): ?>
        <tr><td colspan="9" class="muted">No competitor posts in this period under the current filters.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($o > 0 || count($posts) === 50): ?>
    <div class="toolbar" style="margin:12px 0 0">
      <?php if ($o > 0): ?><a class="btn btn--ghost btn--sm" href="competitor-posts.php?<?= e(fq($f, ['o' => max(0, $o - 50)])) ?>">← Newer</a><?php endif; ?>
      <span class="toolbar__sp"></span>
      <?php if (count($posts) === 50): ?><a class="btn btn--ghost btn--sm" href="competitor-posts.php?<?= e(fq($f, ['o' => $o + 50])) ?>">Older →</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php card_close(); ?>

<?php shell_foot();
