<?php
declare(strict_types=1);

/*
 * One website's A-to-Z: stack, scores, logo, products, customers,
 * strengths, strategy, certifications, projects, related places,
 * contacts, the readability trend and the change history.
 *
 * Facts come in two grades and the page says which is which: the
 * stack, scores, links and contacts are detected from the page's
 * own code; the narrative sections are an answer engine's reading
 * of the site's own text, labelled with who read it.
 *
 * ?print=1 renders the same profile as a clean standalone sheet
 * and opens the browser's print dialog -- "Save as PDF" there is
 * the download. Rendering our own PDF bytes would mean shipping a
 * Bangla-capable font renderer; the browser already has one.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$siteId = (int)($_GET['site'] ?? 0);
$site = Db::row(
    "SELECT s.*, b.name AS brand, b.kind AS brand_kind FROM sl_site s
       JOIN sl_brand b ON b.id = s.brand_id WHERE s.id = ?", [$siteId]);
if (!$site) { header('Location: sites.php'); exit; }

$msg = ''; $tone = 'good';

// A link, not a POST button, for the same reason as "Read now" on
// the list: endpoint security on the owner's machine ate button
// clicks, and re-analyzing is idempotent enough to be a guarded GET.
if (isset($_GET['analyze'])) {
    if (!Auth::checkToken((string)($_GET['t'] ?? ''))) {
        $msg = 'The link expired. Reload the page and try again.'; $tone = 'bad';
    } else {
        set_time_limit(180);
        try { SiteWatch::look($site); } catch (Throwable $e) { error_log('profile look: ' . $e->getMessage()); }
        $r = SiteWatch::analyze($site);
        header('Location: site-profile.php?site=' . $siteId . ($r['ok'] ? '&done=1' : '&failed=' . rawurlencode(mb_substr($r['error'], 0, 160))));
        exit;
    }
}
if (isset($_GET['done'])) { $msg = 'Read and analyzed just now.'; }
if (isset($_GET['failed'])) { $msg = e((string)$_GET['failed']); $tone = 'bad'; }

// Arriving from the list's "Read now": say what the read found, on
// the page that actually shows the data.
if (isset($_GET['read'])) {
    $rs = Db::row("SELECT * FROM sl_site_snapshot WHERE site_id = ?
                    ORDER BY id DESC LIMIT 1", [$siteId]);
    if ($rs && !(int)$rs['ok']) {
        $msg = e('Read just now, but the site did not answer: ' . $rs['error']); $tone = 'bad';
    } elseif ($rs && ($rs['changes'] ?? '') !== '' && $rs['changes'] !== null) {
        $msg = e('Read just now — it changed: ' . mb_substr((string)$rs['changes'], 0, 200));
    } elseif ($rs) {
        $msg = 'Read just now. ' . ($rs['changes'] === null
            ? 'First look recorded.' : 'Nothing changed since the last look.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::checkToken($_POST['_t'] ?? null)) {
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'move') {
        // Filed under the wrong brand or unit: move it, history and
        // all; refuse only when the target brand already tracks this
        // URL. sbu_id is the "shows in" pin -- a conglomerate's cement
        // site has no business in the Ispat list.
        $toBrand = (int)($_POST['brand_id'] ?? 0);
        $toSbu   = (int)($_POST['sbu_id'] ?? 0);
        if (Db::row("SELECT id FROM sl_brand WHERE id = ? AND status='ACTIVE'", [$toBrand])) {
            try {
                Db::run("UPDATE sl_site SET brand_id = ?, sbu_id = ? WHERE id = ?",
                    [$toBrand, $toSbu > 0 ? $toSbu : null, $siteId]);
                header('Location: site-profile.php?site=' . $siteId);
                exit;
            } catch (Throwable $e) {
                $msg = 'That brand already tracks this address — remove this copy instead.';
                $tone = 'bad';
            }
        } else { $msg = 'Pick the brand to move it to.'; $tone = 'bad'; }
    } elseif ($do === 'remove') {
        // Paused, not deleted: the snapshots stay on file, because
        // deleting measurement history to fix a filing mistake would
        // be the one sin this portal is built to avoid.
        Db::run("UPDATE sl_site SET status = 'PAUSED' WHERE id = ?", [$siteId]);
        header('Location: sites.php');
        exit;
    }
}

$p = Db::row("SELECT * FROM sl_site_profile WHERE site_id = ?", [$siteId]);
$latest = Db::row("SELECT * FROM sl_site_snapshot WHERE site_id = ? AND ok = 1
                    ORDER BY fetched_at DESC LIMIT 1", [$siteId]);
$snaps = Db::rows("SELECT DATE(fetched_at) d, MAX(text_chars) chars FROM sl_site_snapshot
                    WHERE site_id = ? AND ok = 1 GROUP BY DATE(fetched_at) ORDER BY d", [$siteId]);
$history = Db::rows("SELECT fetched_at, changes FROM sl_site_snapshot
                      WHERE site_id = ? AND changes IS NOT NULL AND changes <> ''
                      ORDER BY fetched_at DESC LIMIT 12", [$siteId]);
$profile = $p && $p['profile'] !== null ? (json_decode((string)$p['profile'], true) ?: []) : [];

// Does the site's own title name a DIFFERENT tracked brand? That is
// the "A1 Polymer wearing anwarcementsheet.com" fault made visible:
// the page cannot know which filing is right, but it can see the two
// names disagree and must say so at the top, not bury it. Longest
// names first, so "Anwar Cement Sheet" wins over "Anwar Cement".
$mismatch = '';
if ($latest && trim((string)$latest['title']) !== '') {
    $t = (string)$latest['title'];
    if (mb_stripos($t, (string)$site['brand']) === false) {
        foreach (Db::rows("SELECT name FROM sl_brand WHERE status='ACTIVE' AND id <> ?
                            ORDER BY CHAR_LENGTH(name) DESC", [(int)$site['brand_id']]) as $b) {
            if (mb_stripos($t, (string)$b['name']) !== false) { $mismatch = (string)$b['name']; break; }
        }
    }
}

$sections = [
    'products'       => ['What they sell',        'the product lines the site itself presents'],
    'customers'      => ['Who they sell to',      'the customer base the site speaks to'],
    'strengths'      => ['Their strong points',   'what the site leads with'],
    'strategy'       => ['How they sell',         'the selling approach visible on the page'],
    'certifications' => ['Certifications',        'standards and approvals the site claims'],
    'projects'       => ['Projects they show',    'work the site presents as proof'],
];

$isPrint = isset($_GET['print']);
if ($isPrint): ?>
<!doctype html><html lang="en"><head><meta charset="utf-8">
<title><?= e((string)$site['brand']) ?> — website profile</title>
<style>
  body{font-family:'Segoe UI',Arial,sans-serif;color:#111;max-width:780px;margin:24px auto;font-size:13px}
  h1{font-size:20px;margin:0}h2{font-size:14px;margin:18px 0 6px;border-bottom:1px solid #ddd;padding-bottom:3px}
  .muted{color:#666}.row{display:flex;gap:24px}.row>div{flex:1}
  ul{margin:4px 0;padding-left:18px}li{margin:2px 0}
  img.logo{max-height:46px;max-width:160px}
  @media print {.noprint{display:none}}
</style></head><body>
<p class="noprint" style="background:#f1f5f9;padding:8px 12px;border-radius:6px">
  Use your browser's print dialog and choose <strong>Save as PDF</strong>.
  <button onclick="window.print()">Print / Save as PDF</button></p>
<?php if ($p && $p['logo_url']): ?><img class="logo" src="<?= e((string)$p['logo_url']) ?>" alt=""><?php endif; ?>
<h1><?= e((string)$site['brand']) ?> — website profile</h1>
<p class="muted"><?= e((string)$site['url']) ?> · profiled <?= $p ? e((string)$p['analyzed_at']) : 'never' ?>
  · Anwar Social Listening</p>
<?php if ($p): ?>
<h2>Built with</h2><p><?= e((string)$p['stack'] ?: 'nothing detected') ?></p>
<h2>Scores (0–100, from checkable facts)</h2>
<p>Organised: <strong><?= (int)$p['score_structure'] ?></strong> ·
   Resourceful: <strong><?= (int)$p['score_resource'] ?></strong> ·
   Buyer questions covered: <strong><?= (int)$p['score_coverage'] ?></strong>
   <?php if ($latest): ?> · Machine-readable text: <strong><?= num((int)$latest['text_chars']) ?></strong> characters<?php endif; ?>
   <?php if ($p['sitemap_urls'] !== null): ?> · Declared pages: <strong><?= num((int)$p['sitemap_urls']) ?></strong><?php endif; ?></p>
<div class="row"><div>
<?php $i = 0; foreach ($sections as $k => [$h, $sub]): $items = $profile[$k] ?? []; ?>
  <h2><?= e($h) ?></h2>
  <?php if ($items): ?><ul><?php foreach ($items as $it): ?><li><?= e((string)$it) ?></li><?php endforeach; ?></ul>
  <?php else: ?><p class="muted">The site's text does not say.</p><?php endif; ?>
  <?php if (++$i === 3) echo '</div><div>'; ?>
<?php endforeach; ?>
</div></div>
<h2>Related places</h2>
<?php if ($p['socials']): ?><ul><?php foreach (explode("\n", (string)$p['socials']) as $u): ?><li><?= e($u) ?></li><?php endforeach; ?></ul>
<?php else: ?><p class="muted">No social links found on the page.</p><?php endif; ?>
<h2>Contacts on the page</h2>
<p><?= $p['contacts'] ? e(str_replace("\n", ' · ', (string)$p['contacts'])) : 'none found' ?></p>
<p class="muted" style="margin-top:18px;font-size:11px">Stack, scores, links and contacts are detected
from the page's own code. Narrative sections were extracted from the site's own text by
<?= e((string)($p['engine'] ?: 'no engine yet')) ?>, under instruction to invent nothing.</p>
<?php else: ?><p>No profile yet — open the portal and press Analyze.</p><?php endif; ?>
</body></html>
<?php exit; endif;

shell_head('Website profile', 'sites.php', ['Social · Intelligence']);
?>

<h1>
  <?php if ($p && $p['logo_url']): ?>
    <img src="<?= e((string)$p['logo_url']) ?>" alt="" style="height:28px;vertical-align:middle;margin-right:8px">
  <?php endif; ?>
  <?= e((string)$site['brand']) ?> — website A to Z
</h1>
<p class="lede">
  <a href="<?= e((string)$site['url']) ?>" target="_blank" rel="noopener"><?= e((string)$site['url']) ?> ↗</a>
  <?= $site['brand_kind'] === 'OWN' ? ' · <span class="pill pill--pos">ours</span>' : ' · <span class="pill">rival</span>' ?>
  · Detected facts come from the page's own code; the narrative is
  <?= $p && $p['engine'] ? e((string)AiEngine::byCode((string)$p['engine'])['name'] ?? $p['engine']) : 'an answer engine' ?>'s
  reading of the site's own words, told to invent nothing.
</p>

<?php notice($msg, $tone); ?>

<?php if ($mismatch !== ''): ?>
  <?php notice('<strong>This looks filed under the wrong brand.</strong> The page\'s own title is '
    . '"' . e((string)$latest['title']) . '" — that names <strong>' . e($mismatch) . '</strong>, '
    . 'not ' . e((string)$site['brand']) . '. Every number and extracted fact on this page belongs '
    . 'to the site, so the profile below describes ' . e($mismatch) . '\'s website. '
    . 'Move or remove it in the card at the bottom.', 'warn'); ?>
<?php endif; ?>

<div class="toolbar">
  <a class="btn btn--ghost btn--sm" href="sites.php">← All sites</a>
  <span class="toolbar__sp"></span>
  <a class="btn btn--ghost btn--sm" href="site-profile.php?site=<?= $siteId ?>&print=1" target="_blank">Download PDF</a>
  <a class="btn btn--dark btn--sm"
     href="site-profile.php?site=<?= $siteId ?>&analyze=1&t=<?= e(Auth::token()) ?>"
     onclick="this.textContent='Analyzing… (up to a minute)'"><?= $p ? 'Analyze again' : 'Analyze now' ?></a>
</div>

<?php if (!$p): ?>
  <?php card_open('Not analyzed yet', ''); ?>
    <p class="muted" style="max-width:80ch">Press <strong>Analyze now</strong> and this page fills
      itself: the stack it is built with, how organised and resourceful it is, what they sell and
      to whom, their certifications and projects — all from the site's own code and words.</p>
  <?php card_close(); ?>
<?php else: ?>

<div class="grid g4">
  <?php
  kpi('Organised', (string)(int)$p['score_structure'] . ' / 100', '',
      'titles, headings, sitemap, structured data — the shape crawlers reward');
  kpi('Resourceful', (string)(int)$p['score_resource'] . ' / 100', '',
      ($p['sitemap_urls'] !== null ? num((int)$p['sitemap_urls']) . ' declared page(s) · ' : '')
      . 'how much is actually there');
  kpi('Buyer questions covered', (string)(int)$p['score_coverage'] . ' / 100', '',
      'products, prices, dealers, certifications, projects, warranty…');
  kpi('Machine-readable text', $latest ? num((int)$latest['text_chars']) : '—', '',
      'characters an AI crawler gets — the AI-visibility lever');
  ?>
</div>

<?php card_open('Built with', 'fingerprints in the page\'s own code'); ?>
  <p style="line-height:2.2">
  <?php foreach (array_filter(array_map('trim', explode(',', (string)$p['stack']))) as $tech): ?>
    <span class="pill"><?= e($tech) ?></span>
  <?php endforeach; if ((string)$p['stack'] === ''): ?>
    <span class="muted">Nothing recognisable — a hand-rolled or heavily masked build.</span>
  <?php endif; ?>
  </p>
<?php card_close(); ?>

<div class="grid g2">
  <?php foreach ($sections as $k => [$h, $sub]): $items = $profile[$k] ?? []; ?>
    <?php card_open($h, $sub); ?>
      <?php if ($items): ?>
        <ul style="margin:0;padding-left:18px;line-height:1.9;font-size:13px">
          <?php foreach ($items as $it): ?><li><?= e((string)$it) ?></li><?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="muted">The site's text does not say<?=
          $p['engine'] === '' ? ' — or no engine was awake to read it; press Analyze again' : '' ?>.
          An empty section is a finding too: a buyer reading this site learns nothing about it either.</p>
      <?php endif; ?>
    <?php card_close(); ?>
  <?php endforeach; ?>
</div>

<div class="grid g2">
  <?php card_open('Related places', 'the social presences the site itself links to'); ?>
    <?php if ($p['socials']): ?>
      <ul style="margin:0;padding-left:18px;line-height:2;font-size:12.5px">
        <?php foreach (explode("\n", (string)$p['socials']) as $u): ?>
          <li><a href="<?= e($u) ?>" target="_blank" rel="noopener"><?= e($u) ?> ↗</a></li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p class="muted">The page links to no social presence — itself worth knowing.</p>
    <?php endif; ?>
  <?php card_close(); ?>

  <?php card_open('Contacts on the page', 'phones and emails printed on the site'); ?>
    <?php if ($p['contacts']): ?>
      <p style="font-family:var(--mono);font-size:12.5px;line-height:2">
        <?= nl2br(e((string)$p['contacts'])) ?></p>
    <?php else: ?>
      <p class="muted">None printed on the homepage.</p>
    <?php endif; ?>
  <?php card_close(); ?>
</div>

<?php if (count($snaps) >= 2): ?>
  <?php card_open('Machine-readable text over time', 'is their site getting easier for AI to read?'); ?>
    <?= Chart::line(
        array_map(static fn($r) => date('j M', strtotime((string)$r['d'])), $snaps),
        [['name' => 'Readable characters', 'points' => array_map(static fn($r) => (float)$r['chars'], $snaps),
          'colour' => Chart::SERIES[0]]],
        ['height' => 220, 'min' => 0]) ?>
  <?php card_close(); ?>
<?php endif; ?>

<?php card_open('Change history', 'everything that moved on this site since tracking began'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>When</th><th>What moved</th></tr></thead>
      <tbody>
      <?php foreach ($history as $h): ?>
        <tr>
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(ago((string)$h['fetched_at'])) ?></td>
          <td style="font-size:12.5px"><?= nl2br(e((string)$h['changes'])) ?></td>
        </tr>
      <?php endforeach; if (!$history): ?>
        <tr><td colspan="2" class="muted">Nothing has changed since tracking began — differences
            appear from the second weekly read onward.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($p['note']): ?><?php notice(e((string)$p['note']), 'info'); ?><?php endif; ?>
<?php card_close(); ?>

<?php endif; ?>

<?php card_open('Filing', 'move this site to the right brand, or stop tracking it'); ?>
  <div class="filters" style="flex-wrap:wrap;gap:18px">
    <form method="post" class="filters" style="margin:0">
      <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
      <input type="hidden" name="do" value="move">
      <div class="field" style="min-width:240px">
        <label for="mv-b">Belongs to</label>
        <select name="brand_id" id="mv-b">
          <?php foreach (Db::rows("SELECT id, name, kind FROM sl_brand WHERE status='ACTIVE'
                                    ORDER BY kind='OWN' DESC, name") as $b): ?>
            <option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === (int)$site['brand_id'] ? 'selected' : '' ?>>
              <?= e($b['name'] . ($b['kind'] === 'OWN' ? ' (ours)' : '')) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="min-width:200px">
        <label for="mv-u">Shows in</label>
        <select name="sbu_id" id="mv-u">
          <option value="0" <?= ($site['sbu_id'] ?? null) === null ? 'selected' : '' ?>>Every unit the brand fights in</option>
          <?php foreach (Db::rows("SELECT id, name FROM aop_mkt.sbu ORDER BY id") as $u): ?>
            <option value="<?= (int)$u['id'] ?>" <?= (int)($site['sbu_id'] ?? 0) === (int)$u['id'] ? 'selected' : '' ?>>
              <?= e((string)$u['name']) ?> only</option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn btn--sm" type="submit">Move</button>
    </form>
    <form method="post" style="margin:0"
          onsubmit="return confirm('Stop tracking this site? Its history stays on file.')">
      <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
      <input type="hidden" name="do" value="remove">
      <button class="btn btn--ghost btn--sm" type="submit">Stop tracking</button>
    </form>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:8px">
    Removing only pauses it — the snapshots already taken stay on file, because deleting
    measurement history to fix a filing mistake is the one thing this portal never does.
  </p>
<?php card_close(); ?>

<?php shell_foot();
