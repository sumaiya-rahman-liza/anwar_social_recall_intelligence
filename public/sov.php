<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . "/../app/Templates/layout.php";
Auth::require();

$scope   = Auth::scope();
$unit    = Unit::id();
$markets = BrandRegistry::markets($scope, $unit);
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;


$marketId = (int)($_GET['market'] ?? 0);
if (!$marketId && $markets) $marketId = (int)$markets[0]['id'];

$month    = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}/', (string)$_GET['month'])
            ? date('Y-m-01', strtotime((string)$_GET['month'] . '-01'))
            : date('Y-m-01');
$platform = strtoupper((string)($_GET['platform'] ?? 'ALL'));

$market = $marketId ? BrandRegistry::market($marketId) : null;

// Scope check: a unit user may not read another unit's market by URL.
// Competitor data is group-wide, but which markets a unit fights in is not.
if ($market && $scope && $market['sbu_id'] !== null && !in_array((int)$market['sbu_id'], $scope, true)) {
    $market = null;
    $marketId = 0;
}
// And ?market=N from another unit falls back to this unit's first
// market rather than being honoured, for the same reason the AI screens
// refuse an audit id belonging to somebody else: the heading would say
// Cement while the table showed rebar.
if ($market && $unit > 0 && $market['sbu_id'] !== null && (int)$market['sbu_id'] !== $unit) {
    $marketId = $markets ? (int)$markets[0]['id'] : 0;
    $market   = $marketId ? BrandRegistry::market($marketId) : null;
}

$rows = $market ? ShareOfVoice::table($marketId, $month, $platform) : [];

$totEng = 0; $totReach = 0; $ourEng = 0; $ourReach = 0; $ourPosts = 0; $totPosts = 0;
foreach ($rows as $r) {
    $reach = (int)($r['reach_known'] ?? 0) + (int)($r['reach_est'] ?? 0);
    $totEng   += (int)$r['engagement'];
    $totReach += $reach;
    $totPosts += (int)$r['posts'];
    if ($r['kind'] === 'OWN') {
        $ourEng   += (int)$r['engagement'];
        $ourReach += $reach;
        $ourPosts += (int)$r['posts'];
    }
}

layout_head('Share of voice', 'sov.php');
?>

<div class="pagehead">
  <h1>Share of voice</h1>
  <p class="sub">
    How much of a market's social noise is ours. Computed inside one market at a time,
    because a share is only meaningful among brands that actually compete — Anwar Ispat
    against BSRM means something; Anwar Ispat against Morium does not.
  </p>
</div>

<form class="filters" method="get">
  <div class="field">
    <label for="market">Market</label>
    <select id="market" name="market" onchange="this.form.submit()">
      <?php foreach ($markets as $m): ?>
        <option value="<?= (int)$m['id'] ?>"<?= $marketId === (int)$m['id'] ? ' selected' : '' ?>>
          <?= e((string)$m['name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <label for="month">Month</label>
    <select id="month" name="month" onchange="this.form.submit()">
      <?php for ($i = 0; $i < 12; $i++):
        $m = date('Y-m-01', strtotime("-$i month")); ?>
        <option value="<?= e(substr($m, 0, 7)) ?>"<?= $month === $m ? ' selected' : '' ?>>
          <?= e(date('F Y', strtotime($m))) ?>
        </option>
      <?php endfor; ?>
    </select>
  </div>
  <div class="field">
    <label for="platform">Platform</label>
    <select id="platform" name="platform" onchange="this.form.submit()">
      <option value="ALL"<?= $platform === 'ALL' ? ' selected' : '' ?>>All platforms</option>
      <?php foreach (BrandRegistry::platforms() as $p): ?>
        <option value="<?= e((string)$p['code']) ?>"<?= $platform === $p['code'] ? ' selected' : '' ?>>
          <?= e((string)$p['name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <noscript><button class="btn btn--sm" type="submit">Apply</button></noscript>
</form>

<?php if (!$market): ?>
  <?php notice('Pick a market.', 'info'); ?>
<?php else: ?>

  <?php
  // The coverage warning comes before the numbers, not after.
  $warn = ShareOfVoice::warning(
      $market['coverage_pct'] === null ? null : (float)$market['coverage_pct'],
      (int)($market['brands_blind'] ?? 0));
  if ($warn !== '') {
      notice($warn, ((float)($market['coverage_pct'] ?? 0)) < ShareOfVoice::MIN_COVERAGE ? 'bad' : 'warn');
  }
  ?>

  <div class="grid grid--4" style="margin-bottom:18px">
    <?php
    tile('Our share of engagement',
        $totEng > 0 ? pct(100 * $ourEng / $totEng) : '—',
        $totEng > 0 ? num($ourEng) . ' of ' . num($totEng) . ' across tracked brands'
                    : 'No engagement recorded this month');

    tile('Our share of posts',
        $totPosts > 0 ? pct(100 * $ourPosts / $totPosts) : '—',
        $totPosts > 0 ? num($ourPosts) . ' of ' . num($totPosts) . ' posts' : 'No posts recorded',
        '');

    tile('Our share of reach',
        $totReach > 0 ? pct(100 * $ourReach / $totReach) : '—',
        'Ours measured, theirs estimated — not like for like',
        'warning');

    tile('Market coverage',
        pct($market['coverage_pct'], 0),
        (int)($market['brands_tracked'] ?? 0) . ' of ' . (int)($market['brands'] ?? 0) . ' brands tracked',
        ((float)($market['coverage_pct'] ?? 0)) >= 90 ? 'good'
          : (((float)($market['coverage_pct'] ?? 0)) >= 50 ? 'warning' : 'bad'));
    ?>
  </div>

  <div class="grid grid--2">
    <div class="card">
      <div class="card__head">
        <h2>Engagement share</h2>
        <span class="muted" style="font-size:12px">measured for everyone</span>
      </div>
      <p class="legend">
        <span><i class="k-own"></i> Anwar</span>
        <span><i class="k-rival"></i> Competitors</span>
      </p>
      <?php
      barchart(array_map(static fn($r) => [
          'name'   => $bn($r['brand_id'], $r['brand_name']),
          'value'  => $r['sov_pct'],
          'is_own' => $r['kind'] === 'OWN',
          'sub'    => num($r['posts']) . ' post(s) · ' . num($r['engagement']) . ' eng.',
          'href'   => 'brand.php?id=' . (int)$r['brand_id'] . '&market=' . $marketId,
      ], $rows), 'pct',
      'Nothing recorded for this market and month. Either no channel here is resolved yet, '
    . 'or a sync has not run since they were.');
      ?>
    </div>

    <div class="card">
      <div class="card__head">
        <h2>Reach share</h2>
        <span class="muted" style="font-size:12px">mixed provenance</span>
      </div>
      <p class="legend">
        <span><i class="k-own"></i> Anwar (measured)</span>
        <span><i class="k-rival"></i> Competitors (estimated)</span>
      </p>
      <?php
      barchart(array_map(static fn($r) => [
          'name'   => $bn($r['brand_id'], $r['brand_name']),
          'value'  => $r['reach_sov_pct'],
          'is_own' => $r['kind'] === 'OWN',
          'sub'    => $r['kind'] === 'OWN' ? 'measured' : 'estimated',
          'href'   => 'brand.php?id=' . (int)$r['brand_id'] . '&market=' . $marketId,
      ], $rows), 'pct', 'No reach figures for this market yet.');
      ?>
      <?php notice(ReachModel::caveat($platform === 'ALL' ? 'FACEBOOK' : $platform),
          ReachModel::confidence($platform === 'ALL' ? 'FACEBOOK' : $platform) === 'PROVISIONAL' ? 'warn' : 'info'); ?>
    </div>
  </div>

  <div class="card">
    <div class="card__head">
      <h2>Every brand in <?= e((string)$market['name']) ?>, <?= e(date('F Y', strtotime($month))) ?></h2>
      <span class="muted" style="font-size:12px">the table view — the authoritative numbers</span>
    </div>
    <div class="tablewrap">
      <table class="data">
        <thead>
          <tr>
            <th>Brand</th><th>Company</th>
            <th class="n">Followers</th><th class="n">Posts</th>
            <th class="n">Engagement</th><th class="n">Eng. share</th>
            <th class="n">Reach</th><th class="n">Reach share</th>
            <th>Reach is</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
          $own = $r['kind'] === 'OWN';
          $reach = ($r['reach_known'] === null && $r['reach_est'] === null)
                   ? null : (int)($r['reach_known'] ?? 0) + (int)($r['reach_est'] ?? 0);
        ?>
          <tr<?= $own ? ' class="is-own"' : '' ?>>
            <td><a href="brand.php?id=<?= (int)$r['brand_id'] ?>&market=<?= $marketId ?>"><?= e($bn($r['brand_id'], $r['brand_name'])) ?></a></td>
            <td class="muted" style="font-size:12px"><?= e((string)$r['company']) ?: '—' ?></td>
            <td class="n"><?= num($r['followers']) ?></td>
            <td class="n"><?= num($r['posts']) ?></td>
            <td class="n"><?= num($r['engagement']) ?></td>
            <td class="n"><?= pct($r['sov_pct']) ?></td>
            <td class="n"><?= num($reach) ?></td>
            <td class="n"><?= pct($r['reach_sov_pct']) ?></td>
            <td><?= $own
                   ? '<span class="badge badge--measured">Measured</span>'
                   : ($reach === null ? '<span class="badge badge--blind">Unknown</span>'
                                      : '<span class="badge badge--modelled">Estimated</span>') ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
          <tr><td colspan="9" class="muted">Nothing recorded for this market and month.</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ((int)($market['brands_blind'] ?? 0) > 0): ?>
      <p class="muted" style="font-size:12px;margin-top:12px">
        <?= (int)$market['brands_blind'] ?> brand(s) in this market have no account on file and are
        absent from every figure above — not counted as zero, simply missing.
        <a href="channels.php?access=UNRESOLVED">Add their accounts →</a>
      </p>
    <?php endif; ?>
  </div>

<?php endif; ?>

<?php layout_foot();
