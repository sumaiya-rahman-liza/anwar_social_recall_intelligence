<?php
declare(strict_types=1);

/*
 * Website watch -- every brand's site, read like an AI reads it.
 *
 * The December audit's cleanest lesson: engines recommend what they
 * can read. This screen keeps the two numbers that matter -- how
 * much text a machine gets from each site, and what changed there
 * since last week -- for our sites and every rival's, side by side.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$msg = ''; $tone = 'good';

// "Read now" is a LINK, deliberately. It was a POST button, and on
// the owner's machine an antivirus that injects itself into every
// page swallowed the click -- the button did nothing, with nothing
// to debug on our side. Re-reading a public site is idempotent, so
// it is honest as a token-guarded GET, and plain links survive
// whatever the endpoint security does to button events.
if (isset($_GET['look'])) {
    if (!Auth::checkToken((string)($_GET['t'] ?? ''))) {
        $msg = 'The link expired. Reload the page and try again.'; $tone = 'bad';
    } else {
        $site = Db::row("SELECT s.*, b.name AS brand_name FROM sl_site s
                           JOIN sl_brand b ON b.id = s.brand_id WHERE s.id = ?", [(int)$_GET['look']]);
        if ($site) {
            set_time_limit(120);
            try { SiteWatch::look($site); } catch (Throwable $e) { error_log('sites look: ' . $e->getMessage()); }
            // Land on the DATA, not back at the top of this list: a
            // read whose only visible outcome was the page scrolling
            // to its own heading looked like a dead button.
            header('Location: site-profile.php?site=' . (int)$site['id'] . '&read=1');
            exit;
        }
        $msg = 'No such site.'; $tone = 'bad';
    }
}

// Back from a read: say what the read found, from the snapshot it wrote.
if (isset($_GET['read'])) {
    $rs = Db::row("SELECT sn.*, b.name AS brand_name FROM sl_site_snapshot sn
                     JOIN sl_site s  ON s.id = sn.site_id
                     JOIN sl_brand b ON b.id = s.brand_id
                    WHERE sn.site_id = ? ORDER BY sn.id DESC LIMIT 1", [(int)$_GET['read']]);
    if ($rs && !(int)$rs['ok']) {
        $msg = e($rs['brand_name'] . ' could not be read: ' . $rs['error']); $tone = 'bad';
    } elseif ($rs && ($rs['changes'] ?? '') !== '' && $rs['changes'] !== null) {
        $msg = e($rs['brand_name'] . ' read — it changed: ' . mb_substr((string)$rs['changes'], 0, 200));
    } elseif ($rs) {
        $msg = e($rs['brand_name']) . ' read just now. '
             . ($rs['changes'] === null ? 'First look recorded.' : 'Nothing changed since last look.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'The form expired. Try again.'; $tone = 'bad';
    } elseif (($_POST['do'] ?? '') === 'add') {
        $brandId = (int)($_POST['brand_id'] ?? 0);
        $url = trim((string)($_POST['url'] ?? ''));
        // One address, one brand. The same URL filed under two brands
        // is how "A1 Polymer" ended up wearing Anwar Cement Sheet's
        // website as its own -- the add form accepted the pairing
        // without a word. Compare on the bare domain+path so http/
        // https/www variations cannot sneak a duplicate through.
        $norm = strtolower(rtrim((string)preg_replace('~^https?://(www\.)?~i', '', trim($url)), '/'));
        $dup = Db::row(
            "SELECT s.id, s.brand_id, b.name AS brand FROM sl_site s
               JOIN sl_brand b ON b.id = s.brand_id
              WHERE s.status = 'ACTIVE'
                AND LOWER(TRIM(TRAILING '/' FROM
                      REPLACE(REPLACE(REPLACE(s.url, 'https://', ''), 'http://', ''), 'www.', ''))) = ?",
            [$norm]);

        // Auto-detect: whose name is on the door? Picking from fifty
        // brands for every URL is how sites got filed under whoever
        // happened to be first in the list. With no brand chosen, the
        // domain and the page's own title decide; only when neither
        // names a tracked brand does the form insist on a human.
        $detected = '';
        if ($brandId === 0 && !$dup && preg_match('~^https?://[^\s/]+~i', $url)) {
            $hostCompact = strtolower((string)preg_replace('/[^a-z0-9]/i', '',
                (string)parse_url($url, PHP_URL_HOST)));
            $title = '';
            $probe = Http::get($url, ['Accept: text/html'], 1);
            if ($probe['status'] === 200
                && preg_match('~<title[^>]*>(.*?)</title>~is', (string)$probe['body'], $tm)) {
                $title = trim(html_entity_decode(strip_tags($tm[1])));
            }
            foreach (Db::rows("SELECT id, name FROM sl_brand WHERE status='ACTIVE'
                                ORDER BY CHAR_LENGTH(name) DESC") as $b) {
                $plain = trim((string)preg_replace('/\s*\(.*\)\s*/', '', (string)$b['name']));
                $compact = strtolower((string)preg_replace('/[^a-z0-9]/i', '', $plain));
                // Short names ("HG") match half the internet; they must
                // be picked by a person.
                if (mb_strlen($compact) < 4) continue;
                if (str_contains($hostCompact, $compact)
                    || ($title !== '' && mb_stripos($title, $plain) !== false)) {
                    $brandId = (int)$b['id'];
                    $detected = (string)$b['name'];
                    break;
                }
            }
        }
        // A duplicate with no brand chosen is simply the existing site.
        if ($brandId === 0 && $dup) $brandId = (int)$dup['brand_id'];

        if (!preg_match('~^https?://[^\s/]+~i', $url)) {
            $msg = 'That is not a website address.'; $tone = 'bad';
        } elseif ($brandId === 0) {
            $msg = 'Neither the address nor the page\'s title names a tracked brand — pick whose '
                 . 'site this is from the list.'; $tone = 'bad';
        } elseif (!Db::row("SELECT id FROM sl_brand WHERE id = ? AND status='ACTIVE'", [$brandId])) {
            $msg = 'Pick a brand first — the profile is filed under it.'; $tone = 'bad';
        } elseif ($dup && (int)$dup['brand_id'] !== $brandId) {
            $msg = 'That address is already tracked as <a href="site-profile.php?site=' . (int)$dup['id'] . '">'
                 . e((string)$dup['brand']) . '\'s site</a>. One address, one brand — open its profile, '
                 . 'or move it from there if it is filed wrongly.';
            $tone = 'bad';
        } elseif ($dup) {
            // Same brand, same address (http/https/www/slash variants
            // included): there is nothing to create. The guard that
            // only watched for CROSS-brand duplicates let
            // "anwarispat.com" and "anwarispat.com/" sit in the list
            // as two sites.
            Db::run("UPDATE sl_site SET status = 'ACTIVE' WHERE id = ?", [(int)$dup['id']]);
            header('Location: site-profile.php?site=' . (int)$dup['id']);
            exit;
        } else {
            // A conglomerate's site gets pinned to the unit whose arm
            // its address names, so akijcement.com never strays into
            // the Ispat list again.
            $siteSbu = null;
            $hostC = strtolower((string)preg_replace('/[^a-z0-9]/i', '',
                (string)parse_url($url, PHP_URL_HOST)));
            foreach (Db::rows(
                "SELECT DISTINCT mk.sbu_id, bm.arm FROM sl_brand_market bm
                   JOIN sl_market mk ON mk.id = bm.market_id
                  WHERE bm.brand_id = ? AND bm.arm <> ''", [$brandId]) as $a) {
                $armC = strtolower((string)preg_replace('/[^a-z0-9]/i', '', (string)$a['arm']));
                if ($armC !== '' && str_contains($hostC, $armC)) { $siteSbu = (int)$a['sbu_id']; break; }
            }
            Db::run("INSERT INTO sl_site (brand_id, url, sbu_id) VALUES (?,?,?)
                     ON DUPLICATE KEY UPDATE status = 'ACTIVE'",
                [$brandId, mb_substr($url, 0, 300), $siteSbu]);
            $newId = (int)Db::one("SELECT id FROM sl_site WHERE brand_id = ? AND url = ?",
                [$brandId, mb_substr($url, 0, 300)], 0);
            // Paste a link, get the A-to-Z: read and profile it right
            // now, then land on the profile instead of back here.
            if ($newId > 0) {
                set_time_limit(180);
                $full = Db::row("SELECT s.*, b.name AS brand_name FROM sl_site s
                                   JOIN sl_brand b ON b.id = s.brand_id WHERE s.id = ?", [$newId]);
                try { SiteWatch::look($full); SiteWatch::analyze($full); }
                catch (Throwable $e) { error_log('sites add-analyze: ' . $e->getMessage()); }
                header('Location: site-profile.php?site=' . $newId);
                exit;
            }
            $msg = 'Site tracked. It is read in every Saturday batch — or check it now below.';
        }
    }
}

/* Latest snapshot per site, ours pinned first. */
$unitSql = "(? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
// A site pinned to a unit (s.sbu_id) appears only there: Akij's
// cement site has no business in the Ispat list just because the
// Akij brand fights in both. The display name prefers the arm of
// the unit the SITE belongs to, falling back to the viewing unit's.
$sites = Db::rows(
    "SELECT s.id, s.url, s.note, s.sbu_id AS site_sbu, b.name AS brand, b.kind,
            (SELECT bm.arm FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
              WHERE bm.brand_id = b.id AND mk.sbu_id = COALESCE(s.sbu_id, ?) AND bm.arm <> ''
              LIMIT 1) AS arm,
            sn.fetched_at, sn.ok, sn.http_status, sn.title, sn.text_chars, sn.has_jsonld, sn.error,
            p.score_structure, p.score_resource, p.score_coverage, p.stack, p.analyzed_at
       FROM sl_site s
       JOIN sl_brand b ON b.id = s.brand_id
       LEFT JOIN sl_site_snapshot sn ON sn.id =
            (SELECT MAX(id) FROM sl_site_snapshot WHERE site_id = s.id)
       LEFT JOIN sl_site_profile p ON p.site_id = s.id
      WHERE s.status = 'ACTIVE' AND b.status = 'ACTIVE' AND $unitSql
        AND (? = 0 OR s.sbu_id IS NULL OR s.sbu_id = ?)
      ORDER BY b.kind = 'OWN' DESC, sn.text_chars DESC",
    [$unit, $unit, $unit, $unit, $unit, $unit]);

/* The change feed: everything that moved, newest first. */
$changes = Db::rows(
    "SELECT sn.fetched_at, sn.changes, s.url, b.name AS brand, b.kind,
            (SELECT bm.arm FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
              WHERE bm.brand_id = b.id AND mk.sbu_id = COALESCE(s.sbu_id, ?) AND bm.arm <> ''
              LIMIT 1) AS arm
       FROM sl_site_snapshot sn
       JOIN sl_site s  ON s.id = sn.site_id
       JOIN sl_brand b ON b.id = s.brand_id
      WHERE sn.changes IS NOT NULL AND sn.changes <> '' AND b.status = 'ACTIVE' AND $unitSql
        AND (? = 0 OR s.sbu_id IS NULL OR s.sbu_id = ?)
      ORDER BY sn.fetched_at DESC LIMIT 25",
    [$unit, $unit, $unit, $unit, $unit, $unit]);

$brands = Db::rows("SELECT id, name, kind FROM sl_brand WHERE status='ACTIVE' ORDER BY kind='OWN' DESC, name");

shell_head('Website watch', 'sites.php', ['Social · Intelligence']);
?>

<h1>Website watch — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Every brand's site, read weekly the way an AI crawler reads it. Two things matter:
  <strong>how much a machine can read</strong> — the audit showed engines recommend whoever
  gives them text — and <strong>what changed</strong>, because a rival's new product line
  reaches their website before it reaches anywhere else.
</p>

<?php notice($msg, $tone); ?>

<?php
$bars = array_map(static fn($s) => [
    'label'  => $s['arm'] ?: $s['brand'],
    'value'  => (float)(int)($s['text_chars'] ?? 0),
    'is_own' => $s['kind'] === 'OWN',
    'sub'    => ($s['has_jsonld'] ? 'has structured data' : 'no structured data')
              . ((int)($s['text_chars'] ?? 0) < 300 ? ' · a machine reads almost nothing here' : ''),
], array_values(array_filter($sites, static fn($s) => $s['fetched_at'] !== null)));
if ($bars): ?>
  <?php card_open('What a machine can read, site by site',
      'characters of text without running JavaScript — the lever behind AI visibility'); ?>
    <?= Chart::rankBars($bars, ['empty' => 'No site has been read yet.']) ?>
    <p class="muted" style="font-size:11.5px;margin-top:8px">
      The audit's rule of thumb: engines named Anwar Group in 98% of answers when they could
      read one of our sites, 12% when they could not. A bar near zero is a brand invisible
      to AI, whatever the site looks like in a browser.
    </p>
  <?php card_close(); ?>
<?php endif; ?>

<?php card_open('What changed on their sites', 'their webmaster, working for us — newest first'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>When</th><th>Brand</th><th>What moved</th></tr></thead>
      <tbody>
      <?php foreach ($changes as $c): ?>
        <tr>
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(ago((string)$c['fetched_at'])) ?></td>
          <td><strong><?= e((string)($c['arm'] ?: $c['brand'])) ?></strong>
              <?= $c['kind'] === 'OWN' ? ' <span class="pill pill--pos">ours</span>' : '' ?></td>
          <td style="font-size:12.5px;max-width:70ch"><?= nl2br(e((string)$c['changes'])) ?></td>
        </tr>
      <?php endforeach; if (!$changes): ?>
        <tr><td colspan="3" class="muted">No changes recorded yet — differences appear from the
            second weekly look onward.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php card_open('Every tracked site', 'checked in the Saturday batch; any one can be read right now'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Brand</th><th>Site</th><th class="n">Readable chars</th><th>Structured data</th>
        <th class="n">Scores <span class="muted" style="font-weight:400">org·res·cov</span></th>
        <th>Built with</th><th>Last read</th><th></th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($sites as $s): ?>
        <tr<?= $s['kind'] === 'OWN' ? ' class="is-own"' : '' ?>>
          <td><strong><?= e((string)($s['arm'] ?: $s['brand'])) ?></strong></td>
          <td><a href="<?= e((string)$s['url']) ?>" target="_blank" rel="noopener" style="font-size:12px">
              <?= e((string)preg_replace('~^https?://(www\.)?~', '', (string)$s['url'])) ?> ↗</a></td>
          <td class="n"><?php
            if ($s['fetched_at'] === null) echo '<span class="muted">not read yet</span>';
            elseif (!(int)$s['ok']) echo '<span class="pill pill--neg">unreachable</span>';
            else echo '<strong>' . num((int)$s['text_chars']) . '</strong>'; ?></td>
          <td><?= $s['fetched_at'] === null ? '—'
                : ((int)$s['has_jsonld'] ? '<span class="pill pill--pos">JSON-LD</span>'
                                         : '<span class="pill">none</span>') ?></td>
          <td class="n"><?= $s['analyzed_at'] === null ? '<span class="muted">—</span>'
                : '<strong>' . (int)$s['score_structure'] . '</strong>·'
                  . (int)$s['score_resource'] . '·' . (int)$s['score_coverage'] ?></td>
          <td class="muted" style="font-size:11px;max-width:24ch"><?=
            e(implode(', ', array_slice(array_filter(array_map('trim',
                explode(',', (string)($s['stack'] ?? '')))), 0, 3))) ?: '—' ?></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap">
            <?= $s['fetched_at'] === null ? 'never' : e(ago((string)$s['fetched_at'])) ?></td>
          <td><a href="site-profile.php?site=<?= (int)$s['id'] ?>"><strong>A to Z →</strong></a></td>
          <td><a class="btn btn--ghost btn--sm"
                 href="sites.php?look=<?= (int)$s['id'] ?>&t=<?= e(Auth::token()) ?>"
                 onclick="this.textContent='Reading…'">Read now</a></td>
        </tr>
      <?php endforeach; if (!$sites): ?>
        <tr><td colspan="9" class="muted">No sites tracked for this unit yet. Add one below.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <form method="post" class="filters" style="margin-top:12px;flex-wrap:wrap">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="do" value="add">
    <div class="field" style="min-width:220px">
      <label for="ws-b">Brand</label>
      <select name="brand_id" id="ws-b">
        <?php /* Auto-detect is the default: the domain or the page's
                 own title names the brand far more reliably than a
                 hurried pick from fifty options. The list stays for
                 the cases the site keeps its owner quiet. */ ?>
        <option value="0" selected>Auto-detect from the site</option>
        <?php foreach ($brands as $b): ?>
          <option value="<?= (int)$b['id'] ?>"><?= e($b['name'] . ($b['kind'] === 'OWN' ? ' (ours)' : '')) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="min-width:300px;flex:1">
      <label for="ws-u">Website</label>
      <input type="text" id="ws-u" name="url" required placeholder="https://example.com.bd">
    </div>
    <button class="btn btn--sm" type="submit">Track this site</button>
  </form>
  <p class="muted" style="font-size:11.5px;margin-top:8px">
    One request per site per week — a courtesy call, not a crawl. With FIRECRAWL_API_KEY set,
    JavaScript-heavy sites get a rendered read too; the readable-characters figure always stays
    the plain fetch, because that is what an AI crawler actually gets.
  </p>
<?php card_close(); ?>

<?php shell_foot();
