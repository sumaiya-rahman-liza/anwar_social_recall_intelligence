<?php
declare(strict_types=1);

/**
 * The application shell: sidebar, filter bar, cards, tiles.
 *
 * Laid out the way the business asked for it — Monitor / Intelligence /
 * Action down the left, a filter bar and date range across the top of
 * every analytical screen, and cards below.
 *
 * The one addition to that pattern: PROVENANCE. Every figure in this
 * portal is measured, public, modelled or typed in by a person, and the
 * screens are built so a reader can always tell which. `badge()` and
 * `demoBanner()` are what carry it.
 */

require_once __DIR__ . '/Chart.php';

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function num($n, string $dash = '—'): string
{
    return $n === null || $n === '' ? $dash : Chart::n($n);
}

function pct($n, int $dp = 1, string $dash = '—'): string
{
    return $n === null || $n === '' ? $dash : number_format((float)$n, $dp) . '%';
}

function ago(?string $ts): string
{
    if (!$ts) return 'never';
    $s = time() - strtotime($ts);
    if ($s < 90) return 'just now';
    if ($s < 5400) return intdiv($s, 60) . 'm ago';
    if ($s < 172800) return intdiv($s, 3600) . 'h ago';
    return intdiv($s, 86400) . 'd ago';
}

/** A signed change, coloured by direction, or nothing when unknowable. */
function deltaChip(?float $d, bool $higherIsBetter = true): string
{
    if ($d === null) return '';
    $good = $higherIsBetter ? $d >= 0 : $d <= 0;
    $sign = $d > 0 ? '+' : ($d < 0 ? '−' : '');
    return '<span class="chip chip--' . ($d == 0 ? 'flat' : ($good ? 'up' : 'down')) . '">'
         . $sign . number_format(abs($d), 1) . '%</span>';
}

function pointsChip(?float $d, bool $higherIsBetter = true): string
{
    if ($d === null) return '';
    $good = $higherIsBetter ? $d >= 0 : $d <= 0;
    $sign = $d > 0 ? '+' : ($d < 0 ? '−' : '');
    return '<span class="chip chip--' . ($d == 0 ? 'flat' : ($good ? 'up' : 'down')) . '">'
         . $sign . number_format(abs($d), 1) . ' pts</span>';
}

function sentimentPill(?string $s): string
{
    return match ($s) {
        'POS' => '<span class="pill pill--pos">Positive</span>',
        'NEG' => '<span class="pill pill--neg">Negative</span>',
        'NEU' => '<span class="pill pill--neu">Neutral</span>',
        default => '<span class="pill">—</span>',
    };
}

function riskPill(?string $r): string
{
    return match ($r) {
        'HIGH'   => '<span class="pill pill--neg">High risk</span>',
        'MEDIUM' => '<span class="pill pill--neu">Medium risk</span>',
        default  => '<span class="pill pill--low">Low risk</span>',
    };
}

/** How a number was obtained. The whole portal hangs on this. */
function provenance(string $kind): string
{
    [$cls, $label, $why] = match ($kind) {
        'MEASURED'  => ['pos', 'Measured', 'From the account\'s own insights. A true figure.'],
        'PUBLIC'    => ['neu', 'Public',   'Read from the platform\'s public API. Real, and available for any account.'],
        'ESTIMATED' => ['warn','Estimated','Modelled from public engagement. No platform publishes a competitor\'s reach.'],
        'MANUAL'    => ['warn','By hand',  'Typed in by a person because no API reports it.'],
        'DEMO'      => ['demo','Demo',     'Illustrative data, so the screen can be reviewed before the real feeds are connected.'],
        default     => ['neu', $kind, ''],
    };
    return '<span class="pill pill--' . $cls . '" title="' . e($why) . '">' . e($label) . '</span>';
}

/**
 * The link that turns a row into proof.
 *
 * This is the whole argument of the portal in one helper: if a figure
 * cannot be clicked through to the live post it came from, it is an
 * assertion. Rows that have a URL get an "Open" link; rows that do not
 * say so plainly rather than looking identical.
 */
function evidenceLink(?string $url, string $label = 'Open', ?string $parentUrl = null): string
{
    $url = trim((string)$url);
    if ($url !== '') {
        return '<a class="ev" href="' . e($url) . '" target="_blank" rel="noopener noreferrer" '
             . 'title="Opens the real post on the platform">' . e($label) . '</a>'
             . ($parentUrl ? ' <a class="ev" href="' . e($parentUrl) . '" target="_blank" '
                 . 'rel="noopener noreferrer" title="The post this sits under">context</a>' : '');
    }
    return '<span class="ev ev--none" title="No public permalink for this item, so it cannot be '
         . 'opened. It is excluded from evidence views.">no link</span>';
}

/** The strip saying how much of this view is provable. */
function evidenceBar(array $f, int $verified, int $total): void
{
    $pct = $total > 0 ? round(100 * $verified / $total) : 100;
    $qs = fq($f, ['unverified' => empty($f['verified']) ? null : '1']);
    echo '<p class="evbar">';
    if (!empty($f['verified'])) {
        echo '<strong>Evidence mode.</strong> Every figure on this page comes from a post you can '
           . 'open — ' . number_format($verified) . ' item(s), each with a live link.';
        echo '<span class="evbar__sp"></span>';
        echo '<a href="?' . e($qs) . '">Include unverifiable items</a>';
    } else {
        echo '<strong>Showing everything, including items with no public link.</strong> '
           . number_format($verified) . ' of ' . number_format($total) . ' (' . $pct . '%) can be '
           . 'opened and checked.';
        echo '<span class="evbar__sp"></span>';
        echo '<a href="?' . e($qs) . '">Evidence only</a>';
    }
    echo '</p>';
}

/**
 * "Nothing here" is never a good enough answer.
 *
 * A unit can look completely empty for three quite different reasons,
 * and the fix differs for each:
 *
 *   1. There IS data, just outside the chosen dates. A1 Polymer's
 *      YouTube channel last posted in September; Anwar Cement's group
 *      channel in 2015. A 30-day window shows nothing and the reader
 *      concludes the portal is broken.
 *   2. Evidence mode is on and this unit has no linked channel yet.
 *   3. Genuinely nothing has ever been collected for it.
 *
 * So the empty state goes and finds out which, and offers the one
 * click that fixes it. Silence here was the single biggest reason the
 * screens read as broken rather than as empty.
 */
function emptyHint(array $f, string $what = 'mentions', int $showing = 0): void
{
    // Fires on "almost nothing", not only on zero. A unit can cross
    // into Evidence mode on the strength of a few competitor channels
    // whose videos are years old, and then show 1 row for the last
    // thirty days. That is not empty, but it is just as confusing, and
    // the fix is the same one click.
    if ($showing > 0 && $showing >= 10) return;

    $unit = (int)($f['unit'] ?? 0);
    $scope = ''; $args = [];
    if ($unit > 0) {
        $scope = " AND (m.sbu_id = ? OR EXISTS (
                    SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                     WHERE bm.brand_id = m.brand_id AND mk.sbu_id = ?))";
        $args = [$unit, $unit];
    }

    try {
        // Anything at all for this unit, ever?
        $ever = Db::row("SELECT COUNT(*) n, MIN(DATE(m.said_at)) lo, MAX(DATE(m.said_at)) hi
                           FROM sl_mention m WHERE 1=1 $scope", $args);
        $verified = (int)Db::one("SELECT COUNT(*) FROM sl_mention m
                                   WHERE m.evidence='VERIFIED' AND m.url<>'' $scope", $args, 0);
    } catch (Throwable) {
        return;
    }

    $n = (int)($ever['n'] ?? 0);

    // Nothing more to offer than what is already on screen.
    if ($showing > 0 && $n <= $showing * 2) return;

    if ($n === 0) {
        notice('<strong>Nothing has been collected for ' . e(Unit::name()) . ' yet.</strong> '
            . 'Link a YouTube channel on <a href="channels.php?platform=YOUTUBE">Channels</a> — '
            . 'paste the channel URL and it pulls straight away, no API key needed. '
            . 'Press coverage arrives from <span class="kbd">php bin/sweep.php --only=news</span>.', 'warn');
        return;
    }

    // Data exists, but not in this window.
    $wide = fq($f, ['from' => (string)$ever['lo'], 'to' => (string)$ever['hi']]);
    $msg = '<strong>No ' . e($what) . ' for ' . e(Unit::name()) . ' between '
         . e(date('j M', strtotime((string)$f['from']))) . ' and '
         . e(date('j M Y', strtotime((string)$f['to']))) . '.</strong> ';

    $msg .= 'There are ' . number_format($n) . ' on file from '
          . e(date('M Y', strtotime((string)$ever['lo']))) . ' to '
          . e(date('M Y', strtotime((string)$ever['hi']))) . '. '
          . '<a href="?' . e($wide) . '">Show the whole period</a>.';

    if (!empty($f['verified']) && $verified === 0) {
        $msg .= ' Evidence mode is also on and this unit has no linked channel yet — '
              . '<a href="?' . e(fq($f, ['unverified' => '1'])) . '">include unverifiable items</a>.';
    }

    notice($msg, 'warn');
}

/* ============================================================
   Page chrome
   ============================================================ */

// Two halves of the same portal, divided in the sidebar because they
// answer two different questions: what PEOPLE say about us, and what
// the ANSWER ENGINES say about us. The second is a channel that
// appears in no existing report and is growing fastest.
const SL_NAV = [
    ''                => [['index.php', 'Overview', 'grid'], ['advisor.php', 'Advisor', 'bolt'],
                          ['weekly.php', 'Weekly report', 'doc'],
                          ['reports.php', 'Custom reports', 'doc'],
                          ['search.php', 'Quick search', 'search'],
                          ['remarks.php', 'Remarks', 'chat']],
    'Social · Monitor'=> [['social-board.php', 'Analytics board', 'pie'],
                          ['posts.php', 'Content performance', 'grid2'],
                          ['our-posts.php', 'Our posts', 'grid2'],
                          ['competitor-posts.php', 'Competitor posts', 'target'],
                          ['spot-check.php', 'Spot-check', 'doc'],
                          ['mentions.php', 'Mentions', 'chat'],
                          ['watch.php', 'FB watchlist', 'target'],
                          ['influencers.php', 'Influencers', 'star'], ['media.php', 'Media', 'news']],
    'Social · Intelligence' => [['brand-health.php', 'Brand health', 'shield'], ['community.php', 'Community', 'users'],
                          ['competitors.php', 'Competitors', 'target'], ['sites.php', 'Website watch', 'link'],
                          ['trends.php', 'Trends', 'trend'],
                          ['sov.php', 'Share of voice', 'pie']],
    'AI Recall'       => [['ai.php', 'AI visibility', 'spark'], ['ai-competitors.php', 'AI competitors', 'target'],
                          ['ai-gaps.php', 'AI gaps', 'bolt'],
                          ['ai-prompts.php', 'Questions', 'quest'], ['ai-answers.php', 'Answers', 'chat'],
                          ['ai-citations.php', 'Citations', 'link'], ['ai-actions.php', 'AI actions', 'bolt'],
                          ['ai-audits.php', 'Audits', 'doc']],
    'Action'          => [['alerts.php', 'Alarms', 'bell'], ['opportunities.php', 'Opportunities', 'bolt'],
                          ['agent.php', 'Comment agent', 'spark'],
                          ['briefs.php', 'Briefs', 'brief'],
                          ['channels.php', 'Channels', 'link'], ['setup.php', 'Setup', 'cog'],
                          ['references.php', 'References', 'doc']],
];

/**
 * The business-unit slider.
 *
 * Sits in the header of every screen. Sliding to Cement makes every
 * query on the page Cement's — its brands and the competitors in its
 * markets, nobody else's. Arrow keys ← → move between units, because
 * the whole point is flicking through four units quickly.
 *
 * `unit.php` validates the id against the signer's permitted scope and
 * bounces back, so editing the URL cannot reach another unit's data.
 */
function unitSlider(): void
{
    $units = Unit::allowed();
    if (count($units) < 1) return;
    $cur = Unit::id();
    $nb  = Unit::neighbours();
    // Come back to the same screen -- but NOT to the same row.
    //
    // Filters (dates, platform, sentiment) should survive a unit switch;
    // the id of one stored row must not, because that row belongs to the
    // unit you are leaving. Carrying `?audit=9` from Ispat into Cement
    // asked Cement's screen to render Ispat's audit, and the id in the
    // URL then made the wrong data look deliberate. `aiAudit()` refuses
    // an out-of-unit id as well -- this just stops the URL lying about
    // what is on screen.
    $back = $_SERVER['REQUEST_URI'] ?? 'index.php';
    if (($qpos = strpos($back, '?')) !== false) {
        parse_str(substr($back, $qpos + 1), $params);
        foreach (['audit', 'a', 'brand', 'id', 'alert', 'brief'] as $rowKey) unset($params[$rowKey]);
        $back = substr($back, 0, $qpos) . ($params ? '?' . http_build_query($params) : '');
    }
    $q = static fn($id) => 'unit.php?u=' . (int)$id . '&next=' . rawurlencode($back);
    ?>
    <div class="units" role="group" aria-label="Business unit">
      <?php if ($nb['prev'] !== null): ?>
        <a class="units__arrow" href="<?= e($q($nb['prev'])) ?>" data-unit-prev aria-label="Previous unit">‹</a>
      <?php endif; ?>
      <div class="units__track">
        <?php foreach ($units as $u):
          $on = (int)$u['id'] === $cur; ?>
          <a class="units__item<?= $on ? ' is-on' : '' ?>" href="<?= e($q($u['id'])) ?>"
             style="--u:<?= e((string)($u['accent'] ?: '#2a78d6')) ?>"
             <?= $on ? 'aria-current="true"' : '' ?>>
            <i></i><span><?= e((string)($u['short_name'] ?: $u['name'])) ?></span>
          </a>
        <?php endforeach; ?>
      </div>
      <?php if ($nb['next'] !== null): ?>
        <a class="units__arrow" href="<?= e($q($nb['next'])) ?>" data-unit-next aria-label="Next unit">›</a>
      <?php endif; ?>
    </div>
    <?php
}

function sl_icon(string $k): string
{
    $p = match ($k) {
        'grid'   => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'doc'    => '<path d="M6 2h8l4 4v16H6z"/><path d="M14 2v4h4"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
        'chat'   => '<path d="M21 12a8 8 0 1 1-3.2-6.4"/><path d="M3 20l1.6-4"/>',
        'star'   => '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>',
        'news'   => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 9h6M7 13h10"/>',
        'shield' => '<path d="M12 3l8 3v6c0 5-3.4 8.3-8 9-4.6-.7-8-4-8-9V6z"/>',
        'users'  => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20a6 6 0 0 1 12 0"/><circle cx="17.5" cy="9" r="2.6"/>',
        'target' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="3.4"/>',
        'trend'  => '<path d="M3 17l5-5 4 3 7-8"/><path d="M15 7h5v5"/>',
        'pie'    => '<path d="M12 3a9 9 0 1 0 9 9h-9z"/>',
        'bolt'   => '<path d="M13 2L5 14h6l-1 8 8-12h-6z"/>',
        'bell'   => '<path d="M18 16v-5a6 6 0 1 0-12 0v5l-2 3h16z"/><path d="M10 22h4"/>',
        'grid2'  => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 10v10"/>',
        'spark'  => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M18 15l.8 2.2L21 18l-2.2.8L18 21l-.8-2.2L15 18l2.2-.8z"/>',
        'quest'  => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.3 2.4c-.6.2-.8.7-.8 1.3v.3"/><path d="M12 17h.01"/>',
        'reply'  => '<path d="M9 7L4 12l5 5"/><path d="M4 12h9a7 7 0 0 1 7 7v1"/>',
        'brief'  => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/>',
        'link'   => '<path d="M10 13a5 5 0 0 0 7 0l2-2a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-2 2a5 5 0 0 0 7 7l1-1"/>',
        'cog'    => '<circle cx="12" cy="12" r="3.2"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.2 2.2M16.9 16.9l2.2 2.2M19.1 4.9l-2.2 2.2M7.1 16.9l-2.2 2.2"/>',
        default  => '<circle cx="12" cy="12" r="8"/>',
    };
    return '<svg viewBox="0 0 24 24" class="ico" aria-hidden="true">' . $p . '</svg>';
}

function shell_head(string $title, string $active, array $crumbs = []): void
{
    // Never let a browser re-show a page from another unit.
    //
    // Sliding between units is a redirect back to the same path, so a
    // cached copy is byte-identical as far as the browser is concerned
    // and it will happily serve Ispat's figures under the Cement
    // heading. Every screen here is per-user and per-unit, and none of
    // it is safe to cache.
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Vary: Cookie');
    }

    $user = Auth::check() ? Auth::user() : null;
    $counts = [];
    try {
        if (Db::installed()) {
            $counts['opportunities.php'] = (int)Db::one("SELECT COUNT(*) FROM sl_opportunity WHERE status='NEEDS_ACTION'", [], 0);
            $counts['agent.php'] = (int)Db::one("SELECT COUNT(*) FROM sl_reply_task WHERE status<>'DONE'", [], 0);
            $counts['alerts.php'] = AlertEngine::countOpen(Unit::id() ?: null);
        }
    } catch (Throwable) { /* a badge is never worth a 500 */ }
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Anwar Social Listening</title>
<link rel="icon" type="image/png" href="assets/anwar-logo.png">
<link rel="stylesheet" href="assets/app.css?v=4">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<aside class="side" id="side">
  <div class="side__brand side__brand--logo">
    <?php /* The real mark, on a white chip so the red survives dark
             mode. The caption keeps saying what THIS portal is --
             the logo says whose it is. */ ?>
    <img class="side__logo" src="assets/anwar-logo.png" alt="Anwar Group">
    <span class="side__name" style="font-size:11px;letter-spacing:.08em;text-transform:uppercase">Social <strong>Listening</strong></span>
  </div>
  <nav class="side__nav">
    <?php foreach (SL_NAV as $group => $items): ?>
      <?php if ($group !== ''): ?><p class="side__group"><?= e($group) ?></p><?php endif; ?>
      <?php foreach ($items as [$href, $label, $ico]):
        $is = $active === $href; ?>
        <a href="<?= e($href) ?>" class="side__link<?= $is ? ' is-active' : '' ?>"<?= $is ? ' aria-current="page"' : '' ?>>
          <?= sl_icon($ico) ?><span><?= e($label) ?></span>
          <?php if (!empty($counts[$href])): ?><b class="side__count"><?= (int)$counts[$href] ?></b><?php endif; ?>
        </a>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </nav>
  <div class="side__foot">
    <button type="button" class="side__theme" data-theme-toggle>Light / dark</button>
    <?php if ($user): ?>
      <div class="side__user">
        <span class="side__avatar"><?= e(mb_strtoupper(mb_substr((string)$user['full_name'], 0, 2))) ?></span>
        <span class="side__who"><?= e((string)$user['full_name']) ?><small><?= e((string)$user['staff_id']) ?></small></span>
        <a href="login.php?logout=1" title="Sign out" class="side__out">&#x23FB;</a>
      </div>
    <?php endif; ?>
  </div>
</aside>

<div class="app">
  <header class="crumb">
    <button type="button" class="crumb__burger" data-side-toggle aria-label="Menu">☰</button>
    <nav class="crumb__path">
      <?php foreach ($crumbs as $c): ?><span><?= e($c) ?></span><?php endforeach; ?>
      <strong><?= e($title) ?></strong>
    </nav>
    <?php unitSlider(); ?>
  </header>
  <main class="main" id="main">
<?php
}

function shell_foot(): void
{
    ?>
  </main>
  <footer class="appfoot">
    <p>Every figure carries how it was obtained. <strong>Measured</strong> comes from an account
       we hold a token for; <strong>Estimated</strong> is modelled from public engagement and is
       never a platform's own number; <strong>Demo</strong> is illustrative.</p>
    <p style="margin-top:6px">Made by the <strong>Digital Transformation Team</strong> ·
       <a href="remarks.php?from=<?= e(basename((string)($_SERVER['PHP_SELF'] ?? ''))) ?>">Leave a remark →</a></p>
  </footer>
</div>
<script>
(function () {
  var KEY = 'sl-theme';
  try { var s = localStorage.getItem(KEY); if (s) document.documentElement.setAttribute('data-theme', s); } catch (e) {}
  var t = document.querySelector('[data-theme-toggle]');
  if (t) t.addEventListener('click', function () {
    var now = document.documentElement.getAttribute('data-theme')
      || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    var next = now === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    try { localStorage.setItem(KEY, next); } catch (e) {}
  });
  var b = document.querySelector('[data-side-toggle]');
  if (b) b.addEventListener('click', function () { document.body.classList.toggle('side-open'); });

  // Left/right move between business units. The slider is meant to
  // be flicked through, and reaching for the mouse four times defeats
  // the point. Ignored while typing, so it cannot hijack a search box.
  document.addEventListener('keydown', function (ev) {
    if (ev.metaKey || ev.ctrlKey || ev.altKey) return;
    var t = ev.target;
    if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) return;
    var sel = ev.key === 'ArrowLeft' ? '[data-unit-prev]' : (ev.key === 'ArrowRight' ? '[data-unit-next]' : null);
    if (!sel) return;
    var a = document.querySelector(sel);
    if (a) { ev.preventDefault(); window.location.href = a.href; }
  });

  // Filter bar: submit on change, so no Apply button is needed.
  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.closest('form').submit(); });
  });

  // A submit with no feedback reads as a dead button, especially when
  // the server is off fetching a rival's website. Relabel and lock the
  // button once the submit is genuinely on its way -- after the event,
  // so disabling cannot interfere with the submission itself.
  document.addEventListener('submit', function (ev) {
    var b = ev.target.querySelector('button[type="submit"], button:not([type])');
    if (!b) return;
    setTimeout(function () { b.disabled = true; b.textContent = 'Working…'; }, 0);
  });
})();
</script>
</body>
</html>
<?php
}

/* ============================================================
   Building blocks
   ============================================================ */

function card(string $title, string $hint = '', string $body = '', string $extra = ''): void
{
    echo '<section class="card">';
    if ($title !== '') {
        echo '<header class="card__h"><h2>' . e($title) . '</h2>';
        if ($hint !== '') echo '<span class="card__hint">' . $hint . '</span>';
        echo '</header>';
    }
    if ($extra !== '') echo $extra;
    echo $body;
    echo '</section>';
}

function card_open(string $title, string $hint = ''): void
{
    echo '<section class="card"><header class="card__h"><h2>' . e($title) . '</h2>';
    if ($hint !== '') echo '<span class="card__hint">' . $hint . '</span>';
    echo '</header>';
}

function card_close(): void { echo '</section>'; }

/** A headline figure with its period-on-period change. */
function kpi(string $label, string $value, string $chip = '', string $note = ''): void
{
    echo '<div class="kpi"><div class="kpi__l">' . e($label) . '</div>'
       . '<div class="kpi__v">' . $value . ' ' . $chip . '</div>'
       . ($note !== '' ? '<div class="kpi__n">' . $note . '</div>' : '')
       . '</div>';
}

/**
 * The ours-against-rivals strip shown under a listing page's heading.
 *
 * Every number on the page below it is a mixed pile of us and
 * competitors; this line says which side of the pile is us, computed
 * with the same filter as everything else on the page so the split
 * always agrees with the totals beside it.
 */
function oursStrip(array $s): void
{
    $tot = (int)$s['ours'] + (int)$s['rivals'];
    if ($tot === 0) return;
    echo '<p class="note note--info" style="display:flex;gap:6px 22px;flex-wrap:wrap;align-items:baseline">'
       . '<span><strong>Ours:</strong> ' . num((int)$s['ours'])
       . ' <strong>(' . e(number_format((float)$s['ours_pct'], 1)) . '%)</strong></span>'
       . '<span><strong>Rivals:</strong> ' . num((int)$s['rivals']) . '</span>'
       . '<span><strong>Engagement:</strong> ours ' . num((int)$s['ours_eng'])
       . ' · rivals ' . num((int)$s['rivals_eng']) . '</span>'
       . '<span class="muted" style="font-size:11.5px">of everything this page is counting</span>'
       . '</p>';
}

/** A small stat shown inside a card header strip. */
function miniStat(string $label, string $value, string $chip = ''): void
{
    echo '<div class="stat"><span class="stat__l">' . e($label) . '</span>'
       . '<span class="stat__v">' . $value . ' ' . $chip . '</span></div>';
}

function notice(string $html, string $tone = 'info'): void
{
    if (trim($html) === '') return;
    echo '<p class="note note--' . e($tone) . '">' . $html . '</p>';
}

/**
 * The banner that appears whenever demo rows are on screen.
 *
 * Non-dismissable on purpose. A demo number that is screenshotted into
 * a board pack without this line is the single most damaging thing this
 * portal could produce.
 */
function demoBanner(int $n, array $f): void
{
    if ($n <= 0) return;
    notice('<strong>' . number_format($n) . ' of the mentions in this view are demo data.</strong> '
        . 'They exist so the screens can be reviewed before the real feeds are connected, and they are '
        . 'realistic for the Bangladeshi construction market — but they are not measurements. '
        . 'Connect a YouTube key on <a href="setup.php">Setup</a> to start replacing them, and run '
        . '<span class="kbd">php tools/seed_demo.php --clear</span> to remove them entirely.', 'demo');
}

/* ============================================================
   The filter bar
   ============================================================ */

function filterBar(array $f, array $opt = []): void
{
    $platforms = BrandRegistry::platforms();
    $topics  = Db::rows("SELECT code, name FROM sl_topic WHERE kind='TOPIC'  ORDER BY sort_order");
    $intents = Db::rows("SELECT code, name FROM sl_topic WHERE kind='INTENT' ORDER BY sort_order");
    $sent = ['POS' => 'Positive', 'NEU' => 'Neutral', 'NEG' => 'Negative'];
    $prev = Insights::previous($f);

    $keep = $opt['keep'] ?? [];
    echo '<form class="filters" method="get">';
    foreach ($keep as $k => $v) echo '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';

    $multi = static function (string $name, string $label, array $options, array $selected): void {
        $n = count($selected);
        echo '<details class="fdrop"><summary>' . e($label)
           . '<b>' . ($n ?: count($options)) . '</b></summary><div class="fdrop__menu">';
        foreach ($options as $val => $txt) {
            $id = $name . '_' . preg_replace('/\W+/', '', (string)$val);
            echo '<label for="' . e($id) . '"><input type="checkbox" id="' . e($id) . '" name="' . e($name) . '[]" '
               . 'value="' . e((string)$val) . '" data-autosubmit'
               . (in_array((string)$val, $selected, true) ? ' checked' : '') . '> ' . e($txt) . '</label>';
        }
        echo '</div></details>';
    };

    $multi('platform', 'Channels', array_column($platforms, 'name', 'code'), $f['platform']);
    $multi('intent',   'Intents',  array_column($intents, 'name', 'code'),   $f['intent']);
    $multi('topic',    'Topics',   array_column($topics, 'name', 'code'),    $f['topic']);
    $multi('sentiment','Sentiment',$sent,                                    $f['sentiment']);

    echo '<div class="filters__dates">';
    echo '<label class="fdate"><input type="date" name="from" value="' . e($f['from']) . '" data-autosubmit></label>';
    echo '<span class="fdate__sep">→</span>';
    echo '<label class="fdate"><input type="date" name="to" value="' . e($f['to']) . '" data-autosubmit></label>';
    echo '<span class="filters__vs" title="Every change on this page is measured against this window">vs. '
       . e(date('M j', strtotime($prev['from']))) . ' – ' . e(date('M j, Y', strtotime($prev['to']))) . '</span>';
    echo '</div>';

    echo '<noscript><button class="btn btn--sm" type="submit">Apply</button></noscript>';
    echo '</form>';
}

/** Query string that preserves the current filter across links. */
function fq(array $f, array $over = []): string
{
    $q = array_merge([
        'from' => $f['from'], 'to' => $f['to'],
        'platform' => $f['platform'], 'topic' => $f['topic'],
        'intent' => $f['intent'], 'sentiment' => $f['sentiment'],
    ], $over);
    return http_build_query(array_filter($q, static fn($v) => $v !== [] && $v !== '' && $v !== null));
}
