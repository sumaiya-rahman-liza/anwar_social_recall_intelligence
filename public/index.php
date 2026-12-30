<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

if (!Db::installed()) {
    shell_head('Setup needed', 'index.php');
    echo '<h1>The database is not set up yet</h1>';
    notice('Run <span class="kbd">database/001_schema.sql</span>, <span class="kbd">002_seed_brands.sql</span> '
         . 'and <span class="kbd">003_listening.sql</span> in phpMyAdmin, then reload.', 'warn');
    shell_foot();
    exit;
}

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope, 365);
// Conglomerates by their arm in this unit ('Akij Cement', not 'Akij').
$arms = BrandRegistry::arms((int)($f['unit'] ?? 0));
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
   // an overview's job is the year
$prev  = Insights::previous($f);

SyncRunner::catchUp();

$now  = Insights::headline($f);
$was  = Insights::headline($prev);

// Sentiment about US is computed with the same own-brands-only filter
// Brand health uses, so the two screens say the same number for the
// same thing. The dashboard used to feed its "Net sentiment" and
// "Negative conversation" from the whole market, so a good week for
// Shah Cement read here as a good week for Anwar while Brand health
// said the opposite -- two windows, two answers, one metric name.
$ownF = $f; $ownF['own'] = true;
$ownPrev = Insights::previous($ownF);
$oNow = Insights::headline($ownF);
$oWas = Insights::headline($ownPrev);

$sov        = Insights::shareOfVoice($f);
$daily      = Insights::daily($f);
$heat       = Insights::heat($f);
$topics     = Insights::byTaxonomy($f, 'TOPIC');
$platforms  = Insights::byPlatform($f);
$npsSeries  = Insights::npsDaily($ownF);   // ours, matching the card above it
$demoN      = Insights::demoCount($f);

/* our share of voice */
$totalM = max(1, (int)$now['mentions']);
$ourM = 0; $ourName = 'Anwar';
foreach ($sov as $b) if ($b['kind'] === 'OWN') $ourM += (int)$b['mentions'];
$ourShare = round(100 * $ourM / $totalM, 1);

$wasTotal = max(1, (int)$was['mentions']);
$wasOur = 0;
foreach (Insights::shareOfVoice($prev) as $b) if ($b['kind'] === 'OWN') $wasOur += (int)$b['mentions'];
$wasShare = round(100 * $wasOur / $wasTotal, 1);

/* the leader, and our gap to them */
$leader = $sov[0] ?? null;
$ourBest = null;
foreach ($sov as $b) if ($b['kind'] === 'OWN') { $ourBest = $b; break; }

$labels = array_map(static fn($r) => date('M j', strtotime((string)$r['d'])), $daily);

shell_head('Overview', 'index.php');
?>

<h1>Where <?= e(Unit::name()) ?> stands in social</h1>
<p class="lede">
  <?= e(Unit::name()) ?> and the <?= max(0, count($sov) - 1) ?> competitor brands it is
  measured against in its own markets — nobody else's. Use the slider above (or ← →) to move
  between business units. Our own channels report
  <strong>measured</strong> reach; no platform publishes a competitor's, so theirs is modelled
  and labelled wherever it appears.
</p>

<?php
// Quick ranges: the year is the default; one click narrows to a month.
$qr = static function (string $label, string $from, string $to) use ($f): string {
    $on = $f['from'] === $from && $f['to'] === $to;
    return '<a class="chip' . ($on ? ' chip--up' : ' chip--flat') . '" style="text-decoration:none" href="?from='
         . e($from) . '&to=' . e($to) . '">' . e($label) . '</a>';
};
echo '<p style="display:flex;gap:8px;align-items:center;margin:0 0 10px">'
   . '<span class="muted" style="font-size:11.5px">Range:</span>'
   . $qr('This year', date('Y-01-01'), date('Y-m-d'))
   . $qr('Last 12 months', date('Y-m-d', strtotime('-364 days')), date('Y-m-d'))
   . $qr('This month', date('Y-m-01'), date('Y-m-d'))
   . $qr('Last month', date('Y-m-01', strtotime('first day of last month')),
                       date('Y-m-t', strtotime('first day of last month')))
   . $qr('30 days', date('Y-m-d', strtotime('-29 days')), date('Y-m-d'))
   . '</p>';
?>
<?php filterBar($f); ?>
<?php emptyHint($f, 'mentions', (int)$now['mentions']); ?>
<?php demoBanner($demoN, $f); ?>

<div class="grid g4">
  <?php
  kpi('Total mentions', num($now['mentions']),
      deltaChip(Insights::delta((float)$now['mentions'], (float)$was['mentions'])),
      number_format((float)$now['daily_avg'], 1) . ' a day across ' . (int)$f['days'] . ' days');

  kpi('Our share of voice', pct($ourShare),
      pointsChip($ourShare - $wasShare),
      $leader ? ('Loudest: <strong>' . e($bn($leader['id'], $leader['name'])) . '</strong> at '
                . pct(round(100 * (int)$leader['mentions'] / $totalM))) : '');

  kpi('People reached', num($now['reach']),
      deltaChip(Insights::delta((float)$now['reach'], (float)$was['reach'])),
      'Modelled from public engagement ' . provenance('ESTIMATED'));

  kpi('Negative about Anwar', num($oNow['neg']),
      deltaChip(Insights::delta((float)$oNow['neg'], (float)$oWas['neg']), false),
      pct($oNow['neg_pct']) . ' of what was said about us');
  ?>
</div>

<div class="grid g2">

  <?php card_open('Net sentiment (NPS) — about Anwar', 'positive share minus negative share, our brands only'); ?>
    <div class="strip">
      <?php
      // The same own-brands figures Brand health shows -- one metric,
      // one number, whichever screen it is read on.
      miniStat('Positive share', pct($oNow['pos_pct']), pointsChip($oNow['pos_pct'] - (float)$oWas['pos_pct']));
      miniStat('Score now', number_format((float)$oNow['nps'], 1), pointsChip((float)$oNow['nps'] - (float)$oWas['nps']));
      miniStat('Negative share', pct($oNow['neg_pct']), pointsChip($oNow['neg_pct'] - (float)$oWas['neg_pct'], false));
      ?>
    </div>
    <?= Chart::line($labels, [[
        'name' => 'NPS', 'points' => $npsSeries, 'colour' => Chart::SERIES[0],
    ]], ['height' => 266]) ?>
    <p class="muted" style="font-size:11.5px;margin:8px 0 0">
      On a −100 to +100 scale. A day with no mentions is a gap, not a zero — the line
      breaks rather than pretending the market was neutral.
    </p>
  <?php card_close(); ?>

  <?php card_open('When the audience is awake', 'engagement by day and hour'); ?>
    <div class="strip">
      <?php
      miniStat('Peak window', e($heat['peak_label']), '<span class="chip chip--flat">' . num($heat['peak_value']) . '</span>');
      miniStat('Strongest day', e($heat['best_day']), '<span class="chip chip--flat">' . $heat['best_day_pct'] . '% of the week</span>');
      ?>
    </div>
    <?= Chart::heatmap($heat['grid']) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0"><?= e((string)$heat['note']) ?></p>
  <?php card_close(); ?>
</div>

<div class="grid g2">

  <?php card_open('Share of voice', 'by mention volume, this period'); ?>
    <div class="strip">
      <?php
      miniStat('Your share', pct($ourShare), pointsChip($ourShare - $wasShare));
      if ($leader && $ourBest && (int)$leader['id'] !== (int)$ourBest['id']) {
          $gap = round(100 * ((int)$leader['mentions'] - (int)$ourBest['mentions']) / $totalM, 1);
          miniStat('Behind the leader', '−' . number_format($gap, 1) . ' pts',
              '<span class="chip chip--flat">' . e($bn($leader['id'], $leader['name'])) . '</span>');
      }
      miniStat('Brands tracked', (string)count($sov));
      ?>
    </div>
    <?php
    $slices = [];
    foreach (array_slice($sov, 0, 7) as $i => $b) {
        $slices[] = ['label' => $bn($b['id'], $b['name']), 'value' => (int)$b['mentions'],
                     'colour' => $b['kind'] === 'OWN' ? Chart::SERIES[0] : Chart::colour($i + 1)];
    }
    $rest = array_slice($sov, 7);
    if ($rest) {
        // A ninth hue nobody can tell apart is worse than an honest
        // "Other" — the palette is assigned in fixed order, never cycled.
        $slices[] = ['label' => 'Other (' . count($rest) . ' brands)',
                     'value' => array_sum(array_column($rest, 'mentions')), 'colour' => Chart::NEUTRAL];
    }
    echo Chart::donut($slices, 'your share of voice', pct($ourShare));
    echo Chart::legend(array_map(static fn($s) => ['name' => $s['label'], 'colour' => $s['colour']], $slices));
    ?>
  <?php card_close(); ?>

  <?php card_open('Mention volume', 'every brand we track'); ?>
    <div class="strip">
      <?php
      miniStat('Total', num($now['mentions']), deltaChip(Insights::delta((float)$now['mentions'], (float)$was['mentions'])));
      miniStat('Distinct people', num($now['authors']));
      miniStat('Daily average', number_format((float)$now['daily_avg'], 1));
      ?>
    </div>
    <?= Chart::line($labels, [
        ['name' => 'Positive', 'points' => array_map(static fn($r) => (int)$r['pos'], $daily), 'colour' => Chart::POS],
        ['name' => 'Neutral',  'points' => array_map(static fn($r) => (int)$r['neu'], $daily), 'colour' => Chart::NEU],
        ['name' => 'Negative', 'points' => array_map(static fn($r) => (int)$r['neg'], $daily), 'colour' => Chart::NEG],
    ], ['height' => 294]) ?>
  <?php card_close(); ?>
</div>

<div class="grid g2">

  <?php card_open('What they talk about', 'topic by engagement'); ?>
    <?= Chart::columns(array_map(static fn($t) => [
        'label' => $t['name'],
        'segments' => [
            [(int)$t['pos'], Chart::POS, 'Positive'],
            [(int)$t['neu'], Chart::NEU, 'Neutral'],
            [(int)$t['neg'], Chart::NEG, 'Negative'],
        ],
    ], array_slice($topics, 0, 7)), ['height' => 280]) ?>
    <?= Chart::legend([
        ['name' => 'Positive', 'colour' => Chart::POS],
        ['name' => 'Neutral',  'colour' => Chart::NEU],
        ['name' => 'Negative', 'colour' => Chart::NEG],
    ]) ?>
  <?php card_close(); ?>

  <?php card_open('Where they say it', 'mentions and sentiment by channel'); ?>
    <?= Chart::stackedBars(array_map(static fn($p) => [
        'label' => $p['name'],
        'segments' => [
            [(int)$p['pos'], Chart::POS, 'Positive'],
            [(int)$p['neu'], Chart::NEU, 'Neutral'],
            [(int)$p['neg'], Chart::NEG, 'Negative'],
        ],
        'note' => num($p['mentions']),
    ], $platforms)) ?>
    <?= Chart::legend([
        ['name' => 'Positive', 'colour' => Chart::POS],
        ['name' => 'Neutral',  'colour' => Chart::NEU],
        ['name' => 'Negative', 'colour' => Chart::NEG],
    ]) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      TikTok will always read low here: it has no commercial API anywhere in the world, so
      anything on it was typed in by hand. <a href="setup.php">What each platform allows →</a>
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('Every brand, this period', 'the table view — the authoritative numbers'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Brand</th><th>Whose</th><th class="n">Mentions</th><th class="n">Share</th>
        <th class="n">Positive</th><th class="n">Engagement</th><th class="n">Est. reach</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($sov as $b):
        $own = $b['kind'] === 'OWN'; ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td><a href="brand.php?id=<?= (int)$b['id'] ?>&<?= e(fq($f)) ?>"><?= e($bn($b['id'], $b['name'])) ?></a></td>
          <td><?= $own ? '<span class="pill pill--pos">Anwar</span>' : '<span class="pill">Competitor</span>' ?></td>
          <td class="n"><?= num($b['mentions']) ?></td>
          <td class="n"><strong><?= pct(round(100 * (int)$b['mentions'] / $totalM, 1)) ?></strong></td>
          <td class="n"><?= pct(round(100 * (int)$b['pos'] / max(1, (int)$b['mentions']), 1)) ?></td>
          <td class="n"><?= num($b['engagement']) ?></td>
          <td class="n"><?= num($b['reach']) ?></td>
          <td><?= $own ? provenance('MEASURED') : provenance('ESTIMATED') ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$sov): ?><tr><td colspan="8" class="muted">No mentions in this period.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php
/* The analytics scoreboard, in miniature, on the dashboard itself --
   the Fanpage-Karma-style "by profile" bars, unit-scoped, with the full
   board (followers, posts, engagement, engagement-per-post, the table)
   one click away. */
$unit = (int)$f['unit'];
$boardSql = "(? = 0 OR b.sbu_id = ? OR EXISTS (
               SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
             AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)";
$boardArgs = [$unit, $unit, $unit, $unit, $unit];

$boardPosts = Db::rows(
    "SELECT b.id, b.name, b.kind, COUNT(DISTINCT ct.id) posts
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
      WHERE b.status = 'ACTIVE' AND ct.permalink <> ''
        AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
        AND $boardSql
      GROUP BY b.id, b.name, b.kind
      HAVING posts > 0
      ORDER BY posts DESC LIMIT 8",
    array_merge([$f['from'], $f['to']], $boardArgs));

$boardFol = Db::rows(
    "SELECT b.id, b.name, b.kind, s.followers
       FROM sl_brand b
       JOIN sl_channel c ON c.brand_id = b.id AND c.platform = 'FACEBOOK'
       JOIN sl_channel_snapshot s ON s.channel_id = c.id
            AND s.snap_date = (SELECT MAX(s2.snap_date) FROM sl_channel_snapshot s2
                                WHERE s2.channel_id = c.id AND s2.followers IS NOT NULL)
      WHERE b.status = 'ACTIVE' AND s.followers IS NOT NULL AND $boardSql
      ORDER BY s.followers DESC LIMIT 8",
    $boardArgs);

$boardBar = static fn($r, $k) => ['label' => $bn($r['id'], $r['name']),
    'value' => (float)($r[$k] ?? 0), 'is_own' => $r['kind'] === 'OWN', 'href' => 'brand.php?id=' . (int)$r['id']];

if ($boardPosts || $boardFol):
    card_open('Analytics board', 'ours vs the field in ' . e(Unit::name())
        . ' · <a href="social-board.php?' . e(fq($f)) . '">open the full board →</a>');
    echo '<div class="grid g2" style="margin:0">';
    echo   '<div><p class="muted" style="font-size:11px;margin:0 0 6px;text-transform:uppercase;letter-spacing:.05em">Posts by profile</p>'
         . '<div class="board-animate">'
         . Chart::profileColumns(array_map(static fn($r) => $boardBar($r, 'posts'), $boardPosts),
                ['empty' => 'Nobody we can see published in this period.'])
         . '</div></div>';
    echo   '<div><p class="muted" style="font-size:11px;margin:0 0 6px;text-transform:uppercase;letter-spacing:.05em">Followers by profile</p>'
         . '<div class="board-animate">'
         . Chart::profileColumns(array_map(static fn($r) => $boardBar($r, 'followers'), $boardFol),
                ['empty' => 'No follower figures on file for this unit yet.'])
         . '</div></div>';
    echo '</div>';
    card_close();
endif;
?>

<?php
/* What the rivals just published -- the newest competitor posts in
   this window, Facebook (from the Fanpage Karma / Metricool imports)
   and YouTube alike, so rival activity is on the overview itself and
   not only two screens deep. */
$rivalPosts = Db::rows(
    "SELECT ct.published_at, ct.title, ct.permalink, ct.platform, b.id AS brand_id, b.name AS brand
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
      WHERE b.kind = 'COMPETITOR' AND b.status = 'ACTIVE' AND ct.ext_id NOT LIKE 'demo%'
        AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
        AND (? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
        AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)
      ORDER BY ct.published_at DESC LIMIT 8",
    [$f['from'], $f['to'], $unit, $unit, $unit, $unit, $unit]);

if ($rivalPosts):
    card_open('What the rivals just published',
        'newest first · <a href="competitor-posts.php?' . e(fq($f)) . '">all competitor posts →</a>');
    ?>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>Published</th><th>Rival</th><th>Post</th><th>Platform</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rivalPosts as $p): ?>
          <tr>
            <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M', strtotime((string)$p['published_at']))) ?></td>
            <td style="font-size:12px"><strong><?= e($bn($p['brand_id'], $p['brand'])) ?></strong></td>
            <td style="max-width:52ch"><?= e(mb_substr((string)$p['title'], 0, 120)) ?></td>
            <td style="font-size:11.5px"><?= e(ucwords(strtolower((string)$p['platform']))) ?></td>
            <td><?php if ((string)$p['permalink'] !== ''): ?><a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener">Open ↗</a><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      Facebook rows come from the rival-posts imports on the
      <a href="watch.php">FB watchlist</a>; YouTube rows are collected directly.
    </p>
    <?php
    card_close();
endif; ?>

<?php shell_foot();
