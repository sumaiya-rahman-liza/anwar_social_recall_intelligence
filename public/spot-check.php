<?php
declare(strict_types=1);

/*
 * The spot-check -- competitor numbers a person read off a public page.
 *
 * Meta grants no API for rivals' Facebook Pages, TikTok sells no
 * commercial tier and LinkedIn none at all. What IS permitted, on every
 * platform, is a person looking at a public page and writing down what
 * it shows: followers, and the visible counts on a post. This screen
 * makes that half-minute's work land in the same tables as collected
 * data -- stamped MANUAL so no chart can confuse the two -- and the
 * reach model turns the engagement into an estimated reach like any
 * other competitor post.
 *
 * Every post entry requires the post's URL, deliberately: a figure
 * nobody can click through to check is a rumour, not a record.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$userId = Auth::id();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'The form expired. Try again.'; $tone = 'bad';
    } else {
        $channelId = (int)($_POST['channel_id'] ?? 0);
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'post') {
            $r = ManualCollector::recordPost($channelId, [
                'url'          => $_POST['url'] ?? '',
                'published_at' => $_POST['published_at'] ?? '',
                'kind'         => $_POST['kind'] ?? '',
                'text'         => $_POST['text'] ?? '',
                'likes'        => $_POST['likes'] ?? null,
                'comments'     => $_POST['comments'] ?? null,
                'shares'       => $_POST['shares'] ?? null,
                'views'        => $_POST['views'] ?? null,
                'note'         => $_POST['note'] ?? '',
            ], $userId);
            if ($r['ok']) {
                // Estimate the post's reach straight away, so the row is
                // complete the moment the page reloads rather than after
                // the next sync happens to run.
                try { ReachModel::backfill(); } catch (Throwable $e) { error_log('spot-check backfill: ' . $e->getMessage()); }
                $msg = 'Post recorded. It now appears on Competitor posts with an estimated reach, labelled MANUAL.';
            } else {
                $msg = $r['error']; $tone = 'bad';
            }
        } elseif ($action === 'count') {
            $r = ManualCollector::record(
                $channelId,
                (string)($_POST['snap_date'] ?? date('Y-m-d')),
                ['followers' => $_POST['followers'] ?? null],
                $userId,
                (string)($_POST['note'] ?? ''));
            $msg = $r['ok'] ? 'Follower count recorded.' : $r['error'];
            $tone = $r['ok'] ? 'good' : 'bad';
        }
    }
}

/* Competitor channels on the platforms no API covers. The unit scope
   matches channels.php: competitors come in through their markets. */
$chSql = "SELECT c.id AS channel_id, c.platform, c.access, b.id AS brand_id, b.name AS brand_name,
                 (SELECT followers FROM sl_channel_snapshot s
                   WHERE s.channel_id = c.id ORDER BY s.snap_date DESC LIMIT 1) AS followers,
                 (SELECT MAX(m.fetched_at) FROM sl_content ct2
                    JOIN sl_content_metric m ON m.content_id = ct2.id AND m.source = 'MANUAL'
                   WHERE ct2.channel_id = c.id) AS last_post_entry,
                 (SELECT MAX(snap_date) FROM sl_manual_entry WHERE channel_id = c.id) AS last_count
            FROM sl_channel c
            JOIN sl_brand b ON b.id = c.brand_id
           WHERE c.status = 'ACTIVE' AND b.status = 'ACTIVE' AND b.kind = 'COMPETITOR'
             AND c.platform IN ('FACEBOOK', 'INSTAGRAM', 'TIKTOK', 'LINKEDIN')";
$chArgs = [];
if ($unit > 0) {
    $chSql .= ' AND EXISTS (SELECT 1 FROM sl_brand_market bm
                              JOIN sl_market mk ON mk.id = bm.market_id
                             WHERE bm.brand_id = b.id AND mk.sbu_id = ?)';
    $chArgs[] = $unit;
}
$channels = Db::rows($chSql . ' ORDER BY b.name, c.platform', $chArgs);

// Conglomerates by their arm in this unit, so the dropdown says WHICH
// Akij page is being spot-checked.
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

/* The last hand-entered posts, as proof the habit is working. */
$recent = Db::rows(
    "SELECT ct.id, ct.title, ct.permalink, ct.published_at, ct.kind, ct.platform,
            b.name AS brand, m.likes, m.comments, m.shares,
            COALESCE(m.views, m.video_views) AS views, m.engagement, m.est_reach, m.fetched_at
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       JOIN sl_content_metric m ON m.content_id = ct.id AND m.source = 'MANUAL'
      ORDER BY m.fetched_at DESC
      LIMIT 15");

shell_head('Spot-check', 'spot-check.php', ['Social · Monitor']);
?>

<h1>Competitor spot-check — <?= e(Unit::name()) ?></h1>
<p class="lede">
  What a person can lawfully read off a rival's public page, written down where the portal can
  use it. Thirty seconds per post: paste the link, type the counts you see. The post joins
  Competitor posts like any collected row — labelled <strong>MANUAL</strong>, with an estimated
  reach — and every figure opens the live post for whoever doubts it.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<?php if (!$channels): ?>
  <?php card_open('No channels to check', ''); ?>
    <p class="muted">No competitor Facebook / Instagram / TikTok / LinkedIn channels exist for
      this unit. Add them on <a href="channels.php">Channels</a> first.</p>
  <?php card_close(); ?>
<?php else: ?>

<div class="grid g2">
  <?php card_open('Record one post', 'open the rival\'s page, copy what you see'); ?>
    <form method="post" class="filters" style="flex-wrap:wrap">
      <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
      <input type="hidden" name="action" value="post">
      <div class="field" style="min-width:230px">
        <label for="sp-ch">Whose post</label>
        <select name="channel_id" id="sp-ch" required>
          <?php foreach ($channels as $c): ?>
            <option value="<?= (int)$c['channel_id'] ?>">
              <?= e($bn($c['brand_id'], $c['brand_name']) . ' — ' . ucwords(strtolower((string)$c['platform']))) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="min-width:300px;flex:1">
        <label for="sp-url">Post link (open the post, copy the address)</label>
        <input type="text" id="sp-url" name="url" required placeholder="https://www.facebook.com/…">
      </div>
      <div class="field">
        <label for="sp-at">Published on</label>
        <input type="date" id="sp-at" name="published_at" value="<?= e(date('Y-m-d')) ?>" required>
      </div>
      <div class="field">
        <label for="sp-kind">Format</label>
        <select name="kind" id="sp-kind">
          <option value="photo">Photo</option>
          <option value="video">Video</option>
          <option value="reel">Reel</option>
          <option value="link">Link</option>
          <option value="text">Text</option>
          <option value="event">Event</option>
          <option value="offer">Offer / promo</option>
        </select>
      </div>
      <div class="field" style="min-width:260px;flex:1">
        <label for="sp-text">What it says (first line is enough)</label>
        <input type="text" id="sp-text" name="text" placeholder="ঈদ অফার …">
      </div>
      <div class="field"><label for="sp-l">Reactions</label>
        <input type="text" id="sp-l" name="likes" placeholder="1.2k" style="width:90px"></div>
      <div class="field"><label for="sp-c">Comments</label>
        <input type="text" id="sp-c" name="comments" placeholder="88" style="width:90px"></div>
      <div class="field"><label for="sp-s">Shares</label>
        <input type="text" id="sp-s" name="shares" placeholder="31" style="width:90px"></div>
      <div class="field"><label for="sp-v">Views / plays</label>
        <input type="text" id="sp-v" name="views" placeholder="45k" style="width:90px"></div>
      <button class="btn btn--dark btn--sm" type="submit">Record post</button>
    </form>
    <p class="muted" style="font-size:11.5px;margin-top:8px">
      Counts accept "1.2k" and "3.4M" exactly as the page shows them. Re-entering the same
      link later updates its counts instead of duplicating it — that is how a post's growth
      is tracked by hand.
    </p>
  <?php card_close(); ?>

  <?php card_open('Record a follower count', 'once a month per page is the intent'); ?>
    <form method="post" class="filters" style="flex-wrap:wrap">
      <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
      <input type="hidden" name="action" value="count">
      <div class="field" style="min-width:230px">
        <label for="sp-ch2">Page</label>
        <select name="channel_id" id="sp-ch2" required>
          <?php foreach ($channels as $c): ?>
            <option value="<?= (int)$c['channel_id'] ?>">
              <?= e($bn($c['brand_id'], $c['brand_name']) . ' — ' . ucwords(strtolower((string)$c['platform']))) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label for="sp-f">Followers</label>
        <input type="text" id="sp-f" name="followers" required placeholder="894k" style="width:110px"></div>
      <div class="field"><label for="sp-d">As at</label>
        <input type="date" id="sp-d" name="snap_date" value="<?= e(date('Y-m-d')) ?>"></div>
      <button class="btn btn--sm" type="submit">Record count</button>
    </form>

    <div class="tbl-wrap" style="margin-top:14px">
      <table class="tbl">
        <thead><tr>
          <th>Page</th><th class="n">Followers on file</th><th>Last post entry</th><th>Last count</th>
        </tr></thead>
        <tbody>
        <?php foreach ($channels as $c): ?>
          <tr>
            <td><strong><?= e($bn($c['brand_id'], $c['brand_name'])) ?></strong>
                <span class="muted" style="font-size:11.5px"> · <?= e(ucwords(strtolower((string)$c['platform']))) ?></span></td>
            <td class="n"><?= $c['followers'] === null ? '—' : num((int)$c['followers']) ?></td>
            <td class="muted" style="font-size:11.5px"><?= $c['last_post_entry'] === null ? 'never' : e(ago((string)$c['last_post_entry'])) ?></td>
            <td class="muted" style="font-size:11.5px"><?= $c['last_count'] === null ? 'never' : e((string)$c['last_count']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php card_close(); ?>
</div>

<?php card_open('Hand-entered posts, newest first', 'each opens the live post — that is the point'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Entered</th><th>Brand</th><th>Post</th><th>Format</th>
        <th class="n">Reactions</th><th class="n">Comments</th><th class="n">Shares</th>
        <th class="n">Views</th><th class="n">Est. reach</th><th>Source</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($recent as $p): ?>
        <tr>
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(ago((string)$p['fetched_at'])) ?></td>
          <td><strong><?= e((string)$p['brand']) ?></strong></td>
          <td style="max-width:40ch"><?= e(mb_substr((string)$p['title'], 0, 90)) ?: '<span class="muted">(no text noted)</span>' ?></td>
          <td style="font-size:11.5px"><?= e(ucfirst((string)$p['kind'])) ?></td>
          <td class="n"><?= $p['likes'] === null ? '—' : num((int)$p['likes']) ?></td>
          <td class="n"><?= $p['comments'] === null ? '—' : num((int)$p['comments']) ?></td>
          <td class="n"><?= $p['shares'] === null ? '—' : num((int)$p['shares']) ?></td>
          <td class="n"><?= $p['views'] === null ? '—' : num((int)$p['views']) ?></td>
          <td class="n"><?= $p['est_reach'] === null ? '—' : num((int)$p['est_reach']) ?></td>
          <td><?= provenance('MANUAL') ?></td>
          <td><a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener">Open ↗</a></td>
        </tr>
      <?php endforeach; if (!$recent): ?>
        <tr><td colspan="11" class="muted">Nothing hand-entered yet. The first one takes thirty seconds.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php notice('<strong>Why this is the honest route.</strong> Reading a public page is allowed; '
    . 'automated scraping breaks every platform\'s terms and risks the accounts our own data '
    . 'flows through. A page\'s <em>reach</em> is visible to nobody but its admins — here it is '
    . 'estimated from the engagement you typed, by the same model used for every competitor '
    . 'post, and labelled as an estimate. If Meta ever grants Page Public Content Access, the '
    . 'API collector takes over and this screen simply becomes the TikTok and LinkedIn entry '
    . 'point.', 'info'); ?>
<?php card_close(); ?>

<?php endif; ?>
<?php shell_foot();
