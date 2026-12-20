<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . "/../app/Templates/layout.php";
Auth::require();

$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale. Nothing was saved.'; $tone = 'bad';
    } elseif (!Auth::isAdmin()) {
        // Keys and tokens are group-wide credentials, so only head
        // office may set them. Everything else on this page is readable
        // by anyone -- knowing why TikTok is empty is not privileged.
        $msg = 'Only a head-office account may change API keys.'; $tone = 'bad';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'key') {
            $platform = strtoupper((string)($_POST['platform'] ?? ''));
            $secret   = trim((string)($_POST['secret'] ?? ''));
            if (!BrandRegistry::platform($platform)) {
                $msg = 'Unknown platform.'; $tone = 'bad';
            } elseif ($secret === '') {
                Db::run("UPDATE sl_credential SET status='INACTIVE' WHERE platform = ?", [$platform]);
                $msg = "$platform key removed."; $tone = 'warn';
            } else {
                Db::run("UPDATE sl_credential SET status='INACTIVE' WHERE platform = ?", [$platform]);
                Db::run("INSERT INTO sl_credential (platform, label, secret_enc, status)
                         VALUES (?,?,?,'ACTIVE')",
                    [$platform, (string)($_POST['label'] ?? 'key'), Crypto::seal($secret)]);
                $msg = "$platform key saved and sealed.";
            }
        } elseif ($action === 'sync') {
            $runner = new SyncRunner();
            $res = $runner->run([
                'force'    => true,
                'days'     => 90,
                'budget_s' => 40,
                'limit'    => 25,
                'platform' => ($_POST['platform'] ?? '') !== '' ? strtoupper((string)$_POST['platform']) : null,
            ]);
            if (!$res['stopped_early']) $runner->finish(3);
            $msg = sprintf('Read %d channel(s): %d ok, %d failed, %d item(s) in %ss.%s',
                $res['channels'], $res['ok'], $res['failed'], $res['items'], $res['seconds'],
                $res['stopped_early'] ? ' Stopped on the time limit — run it again to continue.' : '');
            $tone = $res['failed'] > 0 ? 'warn' : 'good';
        } elseif ($action === 'aikey') {
            AiEngine::saveKey((string)($_POST['engine'] ?? ''), (string)($_POST['secret'] ?? ''));
            $msg = 'Engine key saved. Run an audit from AI visibility.';
        } elseif ($action === 'aitest') {
            $r = AiEngine::test((string)($_POST['engine'] ?? ''));
            $msg = $r['ok']
                ? sprintf('Working (%d ms). It replied: "%s"', $r['ms'], $r['sample'])
                : 'Failed: ' . $r['error'];
            $tone = $r['ok'] ? 'good' : 'bad';
        } elseif ($action === 'calibrate') {
            $r = ReachModel::calibrate('FACEBOOK', 180);
            $n = ReachModel::backfill();
            $msg = ($r['ok'] ? 'Model refitted: ' : 'Not refitted: ') . $r['note']
                 . " Estimated reach written to $n competitor post(s).";
            $tone = $r['ok'] ? 'good' : 'warn';
        }
    }
}

$health   = SyncRunner::health();
$runs     = SyncRunner::recentRuns(8);
$models   = Db::rows("SELECT * FROM sl_reach_model WHERE is_current = 1 ORDER BY platform");
$keys     = Db::rows("SELECT platform, label, updated_at FROM sl_credential
                       WHERE status='ACTIVE' ORDER BY platform");
$counts   = Db::rows("SELECT platform, access, COUNT(*) n FROM sl_channel
                       WHERE status='ACTIVE' GROUP BY platform, access ORDER BY platform, access");
$recentErrors = Db::rows("SELECT c.platform, b.name, c.last_error, c.last_sync_at
                            FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
                           WHERE c.last_error <> '' ORDER BY c.last_sync_at DESC LIMIT 12");

layout_head('Setup', 'setup.php');
?>

<div class="pagehead">
  <h1>Setup &amp; data sources</h1>
  <p class="sub">What is switched on, what is not, and why. The "why not" text is the useful
     part — most of it is a platform policy rather than something broken here.</p>
</div>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<!-- ============ collectors ============ -->
<div class="card">
  <h2>Collectors</h2>
  <div class="tablewrap">
    <table class="data">
      <thead><tr><th>Source</th><th>State</th><th>Detail</th></tr></thead>
      <tbody>
      <?php foreach ($health as $label => $h): ?>
        <tr>
          <td><strong><?= e((string)$label) ?></strong></td>
          <td><?= $h['ready']
                 ? '<span class="badge badge--measured">Ready</span>'
                 : '<span class="badge badge--blind">Off</span>' ?></td>
          <td style="max-width:72ch;font-size:12.5px;color:var(--text-secondary)">
            <?= $h['ready'] ? '<span class="muted">Working.</span>' : e((string)$h['reason']) ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ============ keys ============ -->
<div class="card">
  <div class="card__head">
    <h2>API keys</h2>
    <span class="muted" style="font-size:12px">sealed with AES-256-GCM before storage</span>
  </div>

  <?php if (!Auth::isAdmin()): ?>
    <?php notice('Only a head-office account may change these. The state above is visible to everyone.', 'info'); ?>
  <?php endif; ?>

  <p class="sub" style="max-width:80ch">
    <strong>YouTube is the one worth doing first.</strong> A free key from
    <span class="pill">console.cloud.google.com</span> (create a project → enable
    "YouTube Data API v3" → create an API key) unlocks complete competitor data:
    subscribers, lifetime views, and per-video views, likes and comments for every brand
    in the register. No approval, no business verification, no account of ours needs to own
    anything.
  </p>

  <?php if (Auth::isAdmin()): ?>
  <form method="post" class="filters">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="action" value="key">
    <div class="field">
      <label for="kp">Platform</label>
      <select id="kp" name="platform">
        <option value="YOUTUBE">YouTube — API key</option>
        <option value="INSTAGRAM">Instagram — user access token</option>
        <option value="FACEBOOK">Facebook — system user token (PPCA only)</option>
      </select>
    </div>
    <div class="field">
      <label for="ks">Key / token</label>
      <input type="password" id="ks" name="secret" style="min-width:300px" autocomplete="off">
    </div>
    <div class="field">
      <label for="kl">Label</label>
      <input type="text" id="kl" name="label" value="key" style="min-width:120px">
    </div>
    <button class="btn btn--sm" type="submit">Save</button>
  </form>
  <p class="muted" style="font-size:12px">
    Leave the key blank and save to switch a platform off. Saved keys are never shown again.
  </p>
  <?php endif; ?>

  <?php if ($keys): ?>
    <table class="data" style="margin-top:10px">
      <thead><tr><th>Platform</th><th>Label</th><th>Saved</th></tr></thead>
      <tbody>
      <?php foreach ($keys as $k): ?>
        <tr><td><?= e((string)$k['platform']) ?></td>
            <td><?= e((string)$k['label']) ?></td>
            <td class="muted"><?= e((string)$k['updated_at']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<!-- ============ AI Recall engines ============ -->
<div class="card">
  <div class="card__head">
    <h2>Answer engines — AI Recall</h2>
    <span class="muted" style="font-size:12px">keys sealed with AES-256-GCM</span>
  </div>

  <p class="sub" style="max-width:82ch">
    AI Recall measures whether ChatGPT, Gemini and the rest name Anwar when somebody asks them
    what to buy. It needs an API key from at least one engine — <strong>DeepSeek and Gemini are
    the cheapest to start with</strong>; a full audit of 34 questions costs a few US cents.
    <strong>Perplexity is the one that cites its sources</strong>, which is what makes the
    Citations screen work.
  </p>

  <?php if (Auth::isAdmin()): ?>
  <form method="post" class="filters">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="action" value="aikey">
    <div class="field">
      <label for="aie">Engine</label>
      <select id="aie" name="engine">
        <?php foreach (AiEngine::all() as $en): ?>
          <option value="<?= e((string)$en['code']) ?>"><?= e((string)$en['name']) ?> — <?= e((string)$en['model']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="aik">API key</label>
      <input type="password" id="aik" name="secret" style="min-width:300px" autocomplete="off">
    </div>
    <button class="btn btn--sm" type="submit">Save key</button>
  </form>
  <p class="muted" style="font-size:12px">Leave blank and save to disconnect an engine.</p>
  <?php endif; ?>

  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Engine</th><th>Model</th><th>Cites sources</th><th>State</th><th>Last error</th><th></th></tr></thead>
      <tbody>
      <?php foreach (AiEngine::all() as $en): ?>
        <tr>
          <td><strong><?= e((string)$en['name']) ?></strong></td>
          <td class="muted" style="font-family:var(--mono);font-size:11.5px"><?= e((string)$en['model']) ?></td>
          <td><?= (int)$en['browses'] === 1 ? '<span class="pill pill--pos">Yes</span>' : '<span class="pill">No</span>' ?></td>
          <td><?= $en['status'] === 'ACTIVE' ? '<span class="pill pill--pos">Connected</span>' : '<span class="pill">No key</span>' ?></td>
          <td class="muted" style="font-size:11.5px;max-width:40ch"><?= e((string)$en['last_error']) ?: '—' ?></td>
          <td>
            <?php if (Auth::isAdmin() && $en['status'] === 'ACTIVE'): ?>
            <form method="post" style="margin:0">
              <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
              <input type="hidden" name="action" value="aitest">
              <input type="hidden" name="engine" value="<?= e((string)$en['code']) ?>">
              <button class="btn btn--ghost btn--sm" type="submit">Test</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ============ the reach model ============ -->
<div class="card">
  <div class="card__head">
    <h2>The reach model</h2>
    <?php if (Auth::isAdmin()): ?>
      <form method="post" style="margin:0">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="action" value="calibrate">
        <button class="btn btn--ghost btn--sm" type="submit">Refit now</button>
      </form>
    <?php endif; ?>
  </div>

  <p class="sub" style="max-width:80ch">
    No platform publishes a competitor's reach, so the portal models it from their public
    engagement. The multiplier is not guessed: on our own Facebook Pages we can see both
    numbers for the same post, and their relationship — fitted over our recent posts — is what
    gets applied to a rival. <strong>The sample size travels with the figure</strong>, so an
    estimate built on four posts is labelled provisional rather than quietly shown as fact.
  </p>

  <div class="tablewrap">
    <table class="data">
      <thead>
        <tr><th>Platform</th><th class="n">× engagement</th><th class="n">Follower floor</th>
            <th class="n">Sample</th><th class="n">R²</th><th>Confidence</th><th>Note</th></tr>
      </thead>
      <tbody>
      <?php foreach ($models as $m):
        $conf = ReachModel::confidence((string)$m['platform']);
      ?>
        <tr>
          <td><strong><?= e((string)$m['platform']) ?></strong></td>
          <td class="n"><?= number_format((float)$m['k_engagement'], 2) ?></td>
          <td class="n"><?= number_format((float)$m['k_follower'], 4) ?></td>
          <td class="n"><?= (int)$m['sample_n'] ?: '—' ?></td>
          <td class="n"><?= $m['r2'] === null ? '—' : number_format((float)$m['r2'], 3) ?></td>
          <td><?php
            echo match ($conf) {
                'MEASURED'    => '<span class="badge badge--measured">Not needed</span>',
                'GOOD'        => '<span class="badge badge--measured">Good</span>',
                'FAIR'        => '<span class="badge badge--manual">Fair</span>',
                default       => '<span class="badge badge--modelled">Provisional</span>',
            };
          ?></td>
          <td style="max-width:52ch;font-size:12px;color:var(--text-secondary)"><?= e((string)$m['note']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if (ReachModel::confidence('FACEBOOK') === 'PROVISIONAL'): ?>
    <?php notice('<strong>The Facebook multiplier has not been fitted on Anwar data yet.</strong> '
      . 'It needs at least ' . ReachModel::MIN_SAMPLE . ' of our own posts carrying both a reach and an '
      . 'engagement figure. Those come from the marketing app — once a few weeks of its Page sync '
      . 'are on file here, press "Refit now" and the estimates stop being rules of thumb.', 'warn'); ?>
  <?php endif; ?>
</div>

<!-- ============ coverage ============ -->
<div class="card">
  <h2>Channel coverage</h2>
  <div class="tablewrap">
    <table class="data">
      <thead><tr><th>Platform</th><th>Ours</th><th>Public API</th><th>By hand</th><th>Not tracked</th></tr></thead>
      <tbody>
      <?php
      $grid = [];
      foreach ($counts as $c) $grid[$c['platform']][$c['access']] = (int)$c['n'];
      foreach ($grid as $plat => $row):
      ?>
        <tr>
          <td><strong><?= e((string)$plat) ?></strong></td>
          <td class="n"><?= $row['OWNED'] ?? 0 ?></td>
          <td class="n"><?= $row['PUBLIC_API'] ?? 0 ?></td>
          <td class="n"><?= $row['MANUAL'] ?? 0 ?></td>
          <td class="n"><?php $b = $row['UNRESOLVED'] ?? 0;
            echo $b ? '<a href="channels.php?platform=' . e((string)$plat) . '&access=UNRESOLVED">' . $b . '</a>' : '0'; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ============ runs ============ -->
<div class="card">
  <div class="card__head">
    <h2>Recent syncs</h2>
    <?php if (Auth::isAdmin()): ?>
      <form method="post" class="filters" style="margin:0">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="action" value="sync">
        <div class="field">
          <select name="platform">
            <option value="">All platforms</option>
            <?php foreach (BrandRegistry::platforms() as $p): ?>
              <option value="<?= e((string)$p['code']) ?>"><?= e((string)$p['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="btn btn--sm" type="submit">Sync now</button>
      </form>
    <?php endif; ?>
  </div>

  <?php notice('There is no reachable scheduler on this server, so the portal catches up on its '
    . 'own whenever somebody opens the dashboard — the same pattern the marketing app uses for its '
    . 'Facebook sync. A Windows Scheduled Task calling '
    . '<span class="pill">php bin/sync.php</span> is better; the README has the command.', 'info'); ?>

  <div class="tablewrap">
    <table class="data">
      <thead><tr><th>Started</th><th class="n">Calls</th><th class="n">OK</th>
                 <th class="n">Items</th><th class="n">YT quota</th><th class="n">Failures</th></tr></thead>
      <tbody>
      <?php foreach ($runs as $r): ?>
        <tr>
          <td class="muted" style="font-size:12px"><?= e((string)$r['started_at']) ?></td>
          <td class="n"><?= (int)$r['calls'] ?></td>
          <td class="n"><?= (int)$r['ok'] ?></td>
          <td class="n"><?= num($r['items']) ?></td>
          <td class="n"><?= (int)$r['quota'] ?: '—' ?></td>
          <td class="n"><?= (int)$r['failures'] ?: '—' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$runs): ?><tr><td colspan="6" class="muted">No sync has run yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ============ errors ============ -->
<?php if ($recentErrors): ?>
<div class="card">
  <h2>Channels reporting a problem</h2>
  <div class="tablewrap">
    <table class="data">
      <thead><tr><th>Brand</th><th>Platform</th><th>Problem</th><th>When</th></tr></thead>
      <tbody>
      <?php foreach ($recentErrors as $x): ?>
        <tr>
          <td><?= e((string)$x['name']) ?></td>
          <td><?= e((string)$x['platform']) ?></td>
          <td style="max-width:68ch;font-size:12.5px;color:var(--text-secondary)"><?= e((string)$x['last_error']) ?></td>
          <td class="muted" style="font-size:12px"><?= e(ago($x['last_sync_at'] ?? null)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php layout_foot();
