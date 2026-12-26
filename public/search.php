<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$results = null;
$posts = null;
$ran = null;
$msg = '';

$tab = ($_GET['tab'] ?? 'new') === 'history' ? 'history' : 'new';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::checkToken($_POST['_t'] ?? null)) {
    $platform = strtoupper((string)($_POST['platform'] ?? ''));
    $raw      = (string)($_POST['terms'] ?? '');
    $range    = (string)($_POST['range'] ?? '30');
    $maxRes   = max(1, min(500, (int)($_POST['max'] ?? 100)));

    $terms = array_values(array_filter(array_map('trim', preg_split('/[\t\r\n,]+/', $raw) ?: [])));
    $terms = array_slice($terms, 0, 10);

    if (!$terms) {
        $msg = 'Enter at least one search term.';
    } else {
        $to = date('Y-m-d');
        $from = date('Y-m-d', strtotime("-$range days"));

        // Search what we HOLD. This is the honest part: there is no
        // live public-search API to call for Facebook in Bangladesh,
        // so a "search" here is a search of the corpus already
        // collected, not a new sweep of the internet.
        $where = []; $args = [];
        foreach ($terms as $t) { $where[] = '(m.body LIKE ? OR m.author LIKE ? OR m.hashtags LIKE ?)';
                                 array_push($args, "%$t%", "%$t%", "%$t%"); }
        $sql = "SELECT m.*, b.name AS brand_name, c.name AS community_name
                  FROM sl_mention m
                  LEFT JOIN sl_brand b ON b.id = m.brand_id
                  LEFT JOIN sl_community c ON c.id = m.community_id
                 WHERE (" . implode(' OR ', $where) . ")
                   AND COALESCE(m.said_at, m.found_at) >= ?
                   AND COALESCE(m.said_at, m.found_at) < (? + INTERVAL 1 DAY)";
        array_push($args, $from, $to);
        if ($platform !== '') { $sql .= ' AND m.platform = ?'; $args[] = $platform; }
        $sql .= ' ORDER BY COALESCE(m.said_at, m.found_at) DESC LIMIT ' . $maxRes;

        $results = Db::rows($sql, $args);

        // The posts corpus too. Mentions are people talking; sl_content
        // is what the brands published -- tens of thousands of rows the
        // old search never touched, so "BSRM" came back empty while
        // fifty of their videos sat on file. A search that skips most
        // of what we hold reads as broken, and effectively was.
        $cw = []; $cargs = [];
        foreach ($terms as $t) { $cw[] = '(ct.title LIKE ? OR ct.body LIKE ?)';
                                 array_push($cargs, "%$t%", "%$t%"); }
        $csql = "SELECT ct.id, ct.title, ct.platform, ct.permalink, ct.published_at,
                        b.id AS brand_id, b.name AS brand_name, b.kind AS brand_kind,
                        COALESCE(mm.views, mm.video_views) AS views, mm.engagement
                   FROM sl_content ct
                   JOIN sl_channel ch ON ch.id = ct.channel_id
                   JOIN sl_brand b    ON b.id = ch.brand_id
                   LEFT JOIN sl_content_metric mm ON mm.content_id = ct.id
                        AND mm.snap_date = (SELECT MAX(m3.snap_date) FROM sl_content_metric m3
                                             WHERE m3.content_id = ct.id)
                  WHERE (" . implode(' OR ', $cw) . ")
                    AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
                    AND (? = 0 OR ch.sbu_id IS NULL OR ch.sbu_id = ?)";
        array_push($cargs, $from, $to, Unit::id(), Unit::id());
        if ($platform !== '') { $csql .= ' AND ct.platform = ?'; $cargs[] = $platform; }
        $posts = Db::rows($csql . ' ORDER BY ct.published_at DESC LIMIT ' . $maxRes, $cargs);

        $ran = ['terms' => $terms, 'platform' => $platform, 'from' => $from, 'to' => $to];

        $hits = count($results) + count($posts);
        Db::run("INSERT INTO sl_search_log (user_id, platform, terms, date_from, date_to, max_results, hits, note)
                 VALUES (?,?,?,?,?,?,?,?)",
            [Auth::id(), $platform, implode(', ', $terms), $from, $to, $maxRes, $hits,
             $hits === 0 ? 'No match in the collected corpus' : '']);
    }
}

$history = Db::rows("SELECT * FROM sl_search_log ORDER BY ran_at DESC LIMIT 40");

$arms = BrandRegistry::arms(Unit::id());
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
shell_head('Quick search', 'search.php');
?>

<h1>Quick search</h1>
<p class="lede">
  Search by keyword, hashtag, author or community across everything collected. Up to ten
  terms at a time, one per line.
</p>

<?php notice($msg === '' ? '' : e($msg), 'bad'); ?>

<?php notice('<strong>This searches what we hold, not the live internet.</strong> '
  . 'Meta removed public keyword search when CrowdTangle shut down in 2024, and its replacement '
  . 'is restricted to approved academic researchers — so no sanctioned way exists to sweep '
  . 'Facebook for a term on demand from Bangladesh. What is searchable here is the corpus already '
  . 'collected: comments on our own Pages, YouTube, and anything imported. '
  . '<a href="setup.php">What each platform allows →</a>', 'info'); ?>

<div class="toolbar">
  <div class="tabs">
    <a href="search.php?tab=new" class="<?= $tab === 'new' ? 'is-active' : '' ?>">New search</a>
    <a href="search.php?tab=history" class="<?= $tab === 'history' ? 'is-active' : '' ?>">History</a>
  </div>
</div>

<?php if ($tab === 'history'): ?>

<?php card_open(count($history) . ' recent searches', 'a search that returned nothing is itself a finding'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Ran</th><th>Terms</th><th>Channel</th><th>Window</th><th class="n">Hits</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($history as $h): ?>
        <tr>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('d M, H:i', strtotime((string)$h['ran_at']))) ?></td>
          <td><strong><?= e((string)$h['terms']) ?></strong></td>
          <td><?= e((string)$h['platform']) ?: '<span class="muted">All</span>' ?></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$h['date_from']) ?> → <?= e((string)$h['date_to']) ?></td>
          <td class="n"><?= (int)$h['hits'] ?></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$h['note']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$history): ?><tr><td colspan="6" class="muted">No searches run yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php else: ?>

<div class="reply" style="grid-template-columns:330px 1fr">
  <div class="sidebox">
    <form method="post">
      <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
      <div class="field">
        <label for="pf">Where do you want to search?</label>
        <select id="pf" name="platform">
          <option value="">All channels we collect</option>
          <?php foreach (BrandRegistry::platforms() as $p): ?>
            <option value="<?= e((string)$p['code']) ?>"><?= e((string)$p['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <small>Only channels with a resolved account return anything.</small>
      </div>
      <div class="field">
        <label for="rg">Date range</label>
        <select id="rg" name="range">
          <option value="7">Last 7 days</option>
          <option value="30" selected>Last 30 days</option>
          <option value="90">Last 90 days</option>
          <option value="365">Last 12 months</option>
        </select>
      </div>
      <div class="field">
        <label for="mx">Max results</label>
        <input type="number" id="mx" name="max" value="100" min="1" max="500">
        <small>Higher numbers take longer.</small>
      </div>
      <div class="field">
        <label for="tm">What would you like to search?</label>
        <textarea id="tm" name="terms" placeholder="One term per line, e.g.&#10;Anwar Ispat&#10;রড&#10;#cement"><?= e((string)($_GET['prefill'] ?? '')) ?></textarea>
        <small>Up to 10 terms. Bangla and English both work.</small>
      </div>
      <button class="btn" type="submit" style="width:100%">Search</button>
    </form>
  </div>

  <div>
    <?php if ($results === null): ?>
      <div class="card" style="display:grid;place-items:center;min-height:300px;text-align:center">
        <div>
          <p class="muted" style="font-size:28px;margin:0 0 6px">⌕</p>
          <p class="muted">Results will appear here once you run a search.</p>
        </div>
      </div>
    <?php else: ?>
      <?php card_open(count($results) . ' mention(s)',
          'people talking · for ' . e(implode(', ', $ran['terms'])) . ' · ' . e($ran['from']) . ' → ' . e($ran['to'])); ?>
        <?php if (!$results && !$posts): ?>
          <?php notice('<strong>Nothing matched anywhere.</strong> That can mean the term genuinely does not '
            . 'appear, or that we hold no data for that channel and window. Check '
            . '<a href="channels.php?access=UNRESOLVED">Channels</a> — a competitor with no account '
            . 'on file contributes nothing to any search.', 'warn'); ?>
        <?php elseif (!$results): ?>
          <p class="muted">No mention matched — but the posts below did.</p>
        <?php else: ?>
        <div class="tbl-wrap">
          <table class="tbl">
            <thead><tr><th>When</th><th>Brand</th><th>Who</th><th>Text</th><th>Where</th><th>Tone</th><th class="n">Eng.</th><th>Proof</th></tr></thead>
            <tbody>
            <?php foreach ($results as $r): ?>
              <tr>
                <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M, H:i', strtotime((string)$r['said_at']))) ?></td>
                <td style="font-size:12px"><?= ($r['brand_name'] ?? null) === null ? '—' : e($bn($r['brand_id'] ?? 0, $r['brand_name'])) ?></td>
                <td style="font-size:12px"><?= e((string)$r['author']) ?></td>
                <td style="max-width:52ch"><?= e(mb_substr((string)$r['body'], 0, 240)) ?></td>
                <td style="font-size:11.5px"><?= e((string)$r['platform']) ?>
                  <?php if ($r['community_name']): ?><br><span class="muted"><?= e(mb_substr((string)$r['community_name'], 0, 24)) ?></span><?php endif; ?>
                </td>
                <td><?= sentimentPill($r['sentiment'] ?? null) ?></td>
                <td class="n"><?= num($r['engagement']) ?></td>
                <td><?= evidenceLink($r['url'] ?? null, 'Open', $r['parent_url'] ?? null) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      <?php card_close(); ?>

      <?php card_open(count($posts) . ' post(s) & video(s)',
          'what the brands themselves published, matching the same terms'); ?>
        <?php if (!$posts): ?>
          <p class="muted">No tracked post or video carries these terms in this window.</p>
        <?php else: ?>
        <div class="tbl-wrap">
          <table class="tbl">
            <thead><tr><th>Published</th><th>Brand</th><th>Post</th><th>Platform</th>
              <th class="n">Views</th><th class="n">Eng.</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($posts as $r): ?>
              <tr>
                <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M Y', strtotime((string)$r['published_at']))) ?></td>
                <td style="font-size:12px"><strong><?= e($bn($r['brand_id'] ?? 0, $r['brand_name'])) ?></strong>
                  <?= $r['brand_kind'] === 'OWN' ? ' <span class="pill pill--pos">ours</span>' : '' ?></td>
                <td style="max-width:52ch"><?= e(mb_substr((string)$r['title'], 0, 140)) ?></td>
                <td style="font-size:11.5px"><?= e(ucwords(strtolower((string)$r['platform']))) ?></td>
                <td class="n"><?= $r['views'] === null ? '—' : num((int)$r['views']) ?></td>
                <td class="n"><?= $r['engagement'] === null ? '—' : num((int)$r['engagement']) ?></td>
                <td><?= $r['permalink'] ? '<a href="' . e((string)$r['permalink']) . '" target="_blank" rel="noopener">Open ↗</a>' : '' ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      <?php card_close(); ?>
    <?php endif; ?>
  </div>
</div>

<?php endif; ?>

<?php shell_foot();
