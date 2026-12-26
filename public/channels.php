<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . "/../app/Templates/layout.php";
Auth::require();

$scope  = Auth::scope();
$userId = Auth::id();
$msg = ''; $msgTone = 'good';

/* ---------------- actions ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale. Nothing was saved — try again.';
        $msgTone = 'bad';
    } else {
        $action    = (string)($_POST['action'] ?? '');
        $yt = null; $ytResolved = null;
        $channelId = (int)($_POST['channel_id'] ?? 0);
        $ch        = $channelId ? BrandRegistry::channel($channelId) : null;

        // A unit user may not retarget another unit's own channel.
        // Competitor channels are group-wide and anyone may fill them in:
        // whoever finds BSRM's YouTube channel has done everyone a favour.
        $mayEdit = $ch && (
            $ch['brand_kind'] === 'COMPETITOR'
            || !$scope
            || ($ch['sbu_id'] !== null && in_array((int)$ch['sbu_id'], $scope, true))
        );

        if (!$ch) {
            $msg = 'No such channel.'; $msgTone = 'bad';
        } elseif (!$mayEdit) {
            $msg = 'That channel belongs to another business unit.'; $msgTone = 'bad';
        } elseif ($action === 'save') {
            $handle = trim((string)($_POST['handle'] ?? ''));
            $extId  = trim((string)($_POST['external_id'] ?? ''));
            $url    = trim((string)($_POST['url'] ?? ''));

            if ($msgTone === 'bad') {
                // the resolver guard refused; leave the channel as it was
            } elseif ($handle === '' && $extId === '') {
                BrandRegistry::clearHandle($channelId);
                $msg = 'Cleared — that channel is back to being untracked.';
                $msgTone = 'warn';
            } else {
                // YouTube: paste anything -- a /channel/ URL, an
                // @handle, or a bare id -- and it is resolved against
                // YouTube itself, then confirmed by reading the
                // channel's public feed back. No API key involved.
                if ($ch['platform'] === 'YOUTUBE' && !preg_match('/^UC[\w-]{20,}$/', $extId)) {
                    $ref = $url !== '' ? $url : $handle;
                    if ($ref !== '') {
                        $yt = new YouTubeFeedCollector();
                        $res = $yt->resolve($ref);
                        if ($res['ok']) {
                            // Guard against a confident wrong answer.
                            // Resolving "@BSRM" returns a channel called
                            // "Brahian Roman" -- real, correctly
                            // resolved, and nothing to do with the steel
                            // company. Ticking "I have opened it" is the
                            // override for the cases a person knows are
                            // right anyway.
                            $chk = YouTubeFeedCollector::nameMatches(
                                (string)$ch['brand_name'], (string)$res['title']);
                            if (!$chk['ok'] && empty($_POST['verified'])) {
                                $msg = $chk['reason'];
                                $msgTone = 'bad';
                                $extId = '';
                            } else {
                                $extId = $res['channel_id'];
                                if ($res['title'] !== '') $handle = $res['title'];
                                $url = 'https://www.youtube.com/channel/' . $extId;
                                $ytResolved = $res;
                            }
                        } else {
                            $msg = $res['error'];
                            $msgTone = 'bad';
                        }
                    }
                }
                // Instagram's business_discovery takes a bare username.
                if ($ch['platform'] === 'INSTAGRAM') {
                    $handle = ltrim($handle, '@');
                    if ($handle === '' && preg_match('~instagram\.com/([A-Za-z0-9._]+)~', $url, $m)) {
                        $handle = $m[1];
                    }
                }

                // 'OWNED' is never grantable from this form -- it means we
                // hold a token, which only the marketing app's Facebook
                // connection can establish.
                $access = (string)($_POST['access'] ?? 'PUBLIC_API');
                if ($access === 'OWNED' && $ch['access'] !== 'OWNED') $access = 'PUBLIC_API';

                BrandRegistry::setHandle($channelId, $handle, $extId, $url, $access,
                    !empty($_POST['verified']) || isset($ytResolved), $userId);
                // The unit pin: which unit's numbers this account's
                // content counts into. 0 = wherever the brand competes.
                $pin = (int)($_POST['sbu_pin'] ?? 0);
                Db::run("UPDATE sl_channel SET sbu_id = ? WHERE id = ?",
                    [$pin > 0 ? $pin : null, $channelId]);
                $msg = 'Saved. It will be read on the next sync.';

                // Pull straight away for YouTube. The feed costs
                // nothing, and a channel that fills with real,
                // clickable videos the moment it is saved is the
                // difference between believing the portal and not.
                if ($ch['platform'] === 'YOUTUBE' && preg_match('/^UC[\w-]{20,}$/', $extId)) {
                    try {
                        $yt = $yt ?? new YouTubeFeedCollector();
                        $n = $yt->readFeed($extId, $channelId, (int)$ch['brand_id'], 365);
                        $msg = sprintf('Saved and read: %d video(s) pulled, each with a working '
                                     . 'link. Open Content performance to see them.', $n);
                    } catch (Throwable $e) {
                        $msg = 'Saved, but the feed could not be read: ' . $e->getMessage();
                        $msgTone = 'warn';
                    }
                }
            }
        } elseif ($action === 'manual') {
            $r = ManualCollector::record(
                $channelId,
                (string)($_POST['snap_date'] ?? date('Y-m-d')),
                [
                    'followers'      => $_POST['followers'] ?? null,
                    'posts_30d'      => $_POST['posts_30d'] ?? null,
                    'engagement_30d' => $_POST['engagement_30d'] ?? null,
                    'views_30d'      => $_POST['views_30d'] ?? null,
                ],
                $userId,
                (string)($_POST['note'] ?? ''));
            $msg = $r['ok'] ? 'Figures recorded.' : $r['error'];
            $msgTone = $r['ok'] ? 'good' : 'bad';
        }
    }
}

/* ---------------- filters ---------------- */
$fPlatform = strtoupper((string)($_GET['platform'] ?? ''));
$fAccess   = strtoupper((string)($_GET['access'] ?? ''));
$fKind     = strtoupper((string)($_GET['kind'] ?? ''));
$fQuery    = trim((string)($_GET['q'] ?? ''));

$sql = "SELECT c.id AS channel_id, c.platform, c.access, c.handle, c.external_id, c.url,
               c.sbu_id AS chan_sbu, c.verified, c.last_sync_at, c.last_ok_at, c.last_error,
               b.id AS brand_id, b.name AS brand_name, b.kind AS brand_kind,
               b.company, b.notes, b.sbu_id,
               (SELECT followers FROM sl_channel_snapshot s
                 WHERE s.channel_id = c.id ORDER BY s.snap_date DESC LIMIT 1) AS followers,
               (SELECT MAX(snap_date) FROM sl_manual_entry WHERE channel_id = c.id) AS manual_at
          FROM sl_channel c
          JOIN sl_brand b ON b.id = c.brand_id
         WHERE c.status = 'ACTIVE' AND b.status = 'ACTIVE'";
$args = [];
if ($fPlatform !== '') { $sql .= ' AND c.platform = ?'; $args[] = $fPlatform; }
if ($fAccess !== '')   { $sql .= ' AND c.access = ?';   $args[] = $fAccess; }
if ($fKind !== '')     { $sql .= ' AND b.kind = ?';     $args[] = $fKind; }
if ($fQuery !== '')    { $sql .= ' AND (b.name LIKE ? OR b.company LIKE ? OR c.handle LIKE ?)';
                         array_push($args, "%$fQuery%", "%$fQuery%", "%$fQuery%"); }
if ($scope) {
    $sql .= ' AND (b.kind = \'COMPETITOR\' OR b.sbu_id IN ('
          . implode(',', array_fill(0, count($scope), '?')) . '))';
    $args = array_merge($args, $scope);
}

// The worklist is per unit. Without this it listed all 236 channels
// under every unit -- head office has an empty permission scope, so the
// clause above did nothing for exactly the people who use the slider,
// and Cement's worklist asked somebody to go and find BSRM's rebar
// accounts. Competitors come in through their markets, so Akij still
// appears for Polymer, Cement and Ispat alike.
if (($unit = Unit::id()) > 0) {
    $sql .= ' AND (b.sbu_id = ? OR EXISTS (
                    SELECT 1 FROM sl_brand_market bm
                      JOIN sl_market mk ON mk.id = bm.market_id
                     WHERE bm.brand_id = b.id AND mk.sbu_id = ?))';
    array_push($args, $unit, $unit);
}
$sql .= " ORDER BY FIELD(c.access,'UNRESOLVED','MANUAL','PUBLIC_API','OWNED'),
                   FIELD(b.kind,'OWN','COMPETITOR'), b.name, c.platform";
$channels = Db::rows($sql, $args);

$editId = (int)($_GET['edit'] ?? 0);

layout_head('Channels', 'channels.php');
?>

<div class="pagehead">
  <h1>Channels</h1>
  <p class="sub">
    Every brand on every platform. Most start <strong>not tracked</strong> — that is the
    worklist, not a fault. A channel starts producing figures the moment it is pointed at a
    real account, and until then it is counted as a blind spot rather than as a competitor
    with no followers.
  </p>
</div>

<?php notice($msg === '' ? '' : e($msg), $msgTone); ?>

<form class="filters" method="get">
  <div class="field">
    <label for="q">Search</label>
    <input type="text" id="q" name="q" value="<?= e($fQuery) ?>" placeholder="BSRM, Crown, @handle…">
  </div>
  <div class="field">
    <label for="platform">Platform</label>
    <select id="platform" name="platform">
      <option value="">Any</option>
      <?php foreach (BrandRegistry::platforms() as $p): ?>
        <option value="<?= e((string)$p['code']) ?>"<?= $fPlatform === $p['code'] ? ' selected' : '' ?>>
          <?= e((string)$p['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <label for="access">Status</label>
    <select id="access" name="access">
      <option value="">Any</option>
      <option value="UNRESOLVED"<?= $fAccess === 'UNRESOLVED' ? ' selected' : '' ?>>Not tracked</option>
      <option value="PUBLIC_API"<?= $fAccess === 'PUBLIC_API' ? ' selected' : '' ?>>Public API</option>
      <option value="MANUAL"<?= $fAccess === 'MANUAL' ? ' selected' : '' ?>>By hand</option>
      <option value="OWNED"<?= $fAccess === 'OWNED' ? ' selected' : '' ?>>Ours</option>
    </select>
  </div>
  <div class="field">
    <label for="kind">Whose</label>
    <select id="kind" name="kind">
      <option value="">Any</option>
      <option value="OWN"<?= $fKind === 'OWN' ? ' selected' : '' ?>>Anwar</option>
      <option value="COMPETITOR"<?= $fKind === 'COMPETITOR' ? ' selected' : '' ?>>Competitors</option>
    </select>
  </div>
  <button class="btn btn--sm" type="submit">Filter</button>
  <a class="btn btn--ghost btn--sm" href="channels.php">Clear</a>
</form>

<?php if ($fAccess === 'UNRESOLVED' && $fPlatform === 'YOUTUBE'): ?>
  <?php notice('<strong>Start here.</strong> YouTube is the only platform that reports fully on any '
    . 'competitor with nothing but a free API key — subscribers, lifetime views, and per-video '
    . 'views, likes and comments. Paste a channel URL below, or run '
    . '<span class="pill">php bin/resolve-channels.php --apply</span> to find most of them by name.', 'info'); ?>
<?php endif; ?>

<div class="card">
  <div class="card__head">
    <h2><?= count($channels) ?> channel(s)</h2>
    <span class="muted" style="font-size:12px">click a row to point it at an account</span>
  </div>
  <div class="tablewrap">
    <table class="data">
      <thead>
        <tr>
          <th>Brand</th><th>Platform</th><th>Account</th>
          <th class="n">Followers</th><th>Status</th><th>Last read</th><th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($channels as $c):
        $own = $c['brand_kind'] === 'OWN';
        $isEditing = $editId === (int)$c['channel_id'];
      ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td>
            <a href="brand.php?id=<?= (int)$c['brand_id'] ?>"><?= e((string)$c['brand_name']) ?></a>
            <?php if ($c['company']): ?><br><span class="muted" style="font-size:11.5px"><?= e((string)$c['company']) ?></span><?php endif; ?>
          </td>
          <td><?= e((string)$c['platform']) ?></td>
          <td>
            <?php if ($c['url']): ?>
              <a href="<?= e((string)$c['url']) ?>" target="_blank" rel="noopener"><?= e((string)($c['handle'] ?: 'open')) ?></a>
            <?php elseif ($c['handle']): ?>
              <?= e((string)$c['handle']) ?>
            <?php else: ?>
              <span class="muted">—</span>
            <?php endif; ?>
            <?php if ($c['access'] !== 'UNRESOLVED' && !$c['verified']): ?>
              <br><span class="badge badge--manual" title="A machine matched this by name. Open the real account and confirm it before quoting any figure from it.">Unverified</span>
            <?php endif; ?>
          </td>
          <td class="n"><?= num($c['followers']) ?></td>
          <td><?= accessBadge((string)$c['access']) ?></td>
          <td class="muted" style="font-size:12px">
            <?= e(ago($c['last_sync_at'] ?? null)) ?>
            <?php if (!empty($c['last_error'])): ?>
              <br><span style="color:var(--serious)" title="<?= e((string)$c['last_error']) ?>">error</span>
            <?php endif; ?>
            <?php if ($c['manual_at']): ?>
              <br><span class="badge badge--manual">hand: <?= e((string)$c['manual_at']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <a class="btn btn--ghost btn--sm"
               href="channels.php?<?= e(http_build_query(array_merge($_GET, ['edit' => (int)$c['channel_id']]))) ?>#edit">Edit</a>
          </td>
        </tr>

        <?php if ($isEditing): ?>
        <tr id="edit">
          <td colspan="7" style="background:var(--surface-2)">
            <?php $plat = BrandRegistry::platform((string)$c['platform']); ?>
            <p class="muted" style="font-size:12px;max-width:80ch;margin-top:0">
              <?= e((string)($plat['access_note'] ?? '')) ?>
            </p>

            <?php if ($c['notes']): ?>
              <p class="notice notice--warn" style="max-width:80ch">
                <strong>From the brand register:</strong> <?= e((string)$c['notes']) ?>
              </p>
            <?php endif; ?>

            <form method="post" class="filters" style="margin-bottom:10px">
              <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
              <input type="hidden" name="action" value="save">
              <input type="hidden" name="channel_id" value="<?= (int)$c['channel_id'] ?>">

              <div class="field">
                <label for="h<?= (int)$c['channel_id'] ?>">
                  <?= $c['platform'] === 'INSTAGRAM' ? 'Exact username (no @)' : 'Name / handle' ?>
                </label>
                <input type="text" id="h<?= (int)$c['channel_id'] ?>" name="handle" value="<?= e((string)$c['handle']) ?>">
              </div>
              <div class="field">
                <label>Profile URL</label>
                <input type="text" name="url" value="<?= e((string)$c['url']) ?>" style="min-width:260px"
                       placeholder="<?= $c['platform'] === 'YOUTUBE' ? 'https://www.youtube.com/channel/UC…' : 'https://…' ?>">
              </div>
              <div class="field">
                <label>Platform ID</label>
                <input type="text" name="external_id" value="<?= e((string)$c['external_id']) ?>"
                       placeholder="<?= $c['platform'] === 'YOUTUBE' ? 'UC…' : 'numeric id' ?>">
              </div>
              <div class="field">
                <label>Counts into</label>
                <select name="sbu_pin">
                  <option value="0" <?= ($c['chan_sbu'] ?? null) === null ? 'selected' : '' ?>>Every unit the brand fights in</option>
                  <?php foreach (Db::rows("SELECT id, name FROM aop_mkt.sbu ORDER BY id") as $uu): ?>
                    <option value="<?= (int)$uu['id'] ?>" <?= (int)($c['chan_sbu'] ?? 0) === (int)$uu['id'] ? 'selected' : '' ?>>
                      <?= e((string)$uu['name']) ?> only</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label>How it is read</label>
                <select name="access">
                  <?php if ($c['access'] === 'OWNED'): ?>
                    <option value="OWNED" selected>Ours (token held)</option>
                  <?php endif; ?>
                  <option value="PUBLIC_API"<?= $c['access'] === 'PUBLIC_API' ? ' selected' : '' ?>>Public API</option>
                  <option value="MANUAL"<?= $c['access'] === 'MANUAL' ? ' selected' : '' ?>>By hand</option>
                </select>
              </div>
              <div class="field">
                <label for="v<?= (int)$c['channel_id'] ?>">Confirmed</label>
                <label style="font-size:12.5px;font-weight:400;text-transform:none;letter-spacing:0;color:var(--text-secondary)">
                  <input type="checkbox" id="v<?= (int)$c['channel_id'] ?>" name="verified" value="1"
                         <?= $c['verified'] ? 'checked' : '' ?> style="min-width:0">
                  I have opened it and it is this brand
                </label>
              </div>
              <button class="btn btn--sm" type="submit">Save</button>
            </form>

            <details>
              <summary style="cursor:pointer;font-size:12.5px;color:var(--text-secondary)">
                Record this month's figures by hand
                <?= ($plat['rival_grade'] ?? '') === 'NONE' ? ' — the only route on this platform' : '' ?>
              </summary>
              <form method="post" class="filters" style="margin-top:10px">
                <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
                <input type="hidden" name="action" value="manual">
                <input type="hidden" name="channel_id" value="<?= (int)$c['channel_id'] ?>">
                <div class="field"><label>As at</label>
                  <input type="date" name="snap_date" value="<?= e(date('Y-m-d')) ?>"></div>
                <div class="field"><label>Followers</label>
                  <input type="text" name="followers" placeholder="158K or 158818"></div>
                <div class="field"><label>Posts, 30d</label>
                  <input type="text" name="posts_30d"></div>
                <div class="field"><label>Engagement, 30d</label>
                  <input type="text" name="engagement_30d"></div>
                <div class="field"><label>Views / plays, 30d</label>
                  <input type="text" name="views_30d"></div>
                <div class="field"><label>Note</label>
                  <input type="text" name="note" style="min-width:200px"></div>
                <button class="btn btn--sm btn--ghost" type="submit">Record</button>
              </form>
              <p class="muted" style="font-size:12px;max-width:80ch">
                "158K", "1.2M" and "1,58,818" are all accepted. A blank box stays unknown —
                it is never stored as zero. Who typed it and when is kept with the figure.
              </p>
            </details>
          </td>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>

      <?php if (!$channels): ?>
        <tr><td colspan="7" class="muted">No channel matches those filters.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php layout_foot();
