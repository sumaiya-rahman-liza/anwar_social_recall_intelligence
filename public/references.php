<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

/*
 * Every reference the portal holds, on one page.
 *
 * The register of receipts. Each figure elsewhere in the portal is an
 * aggregate; this is where a sceptic goes to open the underlying thing
 * itself -- the live post, the news article, the page an answer engine
 * quoted. Nothing here is a number we produced: every row is a URL
 * somebody else published, and every row opens it.
 *
 * Scoped to the active unit like everything else, and capped per
 * section: this is a register to spot-check from, not an export (the
 * API and Reports do exports).
 */

$unit = Unit::id();
$CAP  = 150;

// Social posts: ours and rivals', with a working permalink.
$posts = Db::rows(
    "SELECT ct.permalink, ct.title, ct.published_at, ct.platform,
            b.name AS brand, b.kind,
            m.views, m.reach, m.engagement
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2
                                WHERE m2.content_id = ct.id)
      WHERE ct.permalink <> '' AND b.status = 'ACTIVE'
        AND (? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
      ORDER BY ct.published_at DESC
      LIMIT $CAP", [$unit, $unit, $unit]);

// Press: stories from the news feed, each with its outlet URL.
$press = Db::rows(
    "SELECT s.headline, s.url, s.published_at, s.sentiment, b.name AS brand, b.kind
       FROM sl_media_story s
       JOIN sl_brand b ON b.id = s.brand_id
      WHERE s.url <> '' AND b.status = 'ACTIVE'
        AND (? = 0 OR b.sbu_id = ? OR EXISTS (
              SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
               WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
      ORDER BY s.published_at DESC
      LIMIT $CAP", [$unit, $unit, $unit]);

// AI citations: the pages the answer engines said they read.
$cites = Db::rows(
    "SELECT c.url, c.domain, c.owner, a.engine, au.label AS audit_label, au.id AS audit_id,
            b.name AS brand
       FROM sl_ai_citation c
       JOIN sl_ai_answer a ON a.id = c.answer_id
       JOIN sl_ai_audit au ON au.id = c.audit_id
       LEFT JOIN sl_brand b ON b.id = c.brand_id
      WHERE c.url <> ''
        AND (? = 0 OR au.sbu_id IS NULL OR au.sbu_id = ?)
      ORDER BY c.id DESC
      LIMIT $CAP", [$unit, $unit]);

$counts = [
    'posts' => (int)Db::one("SELECT COUNT(*) FROM sl_content WHERE permalink <> ''", [], 0),
    'press' => (int)Db::one("SELECT COUNT(*) FROM sl_media_story WHERE url <> ''", [], 0),
    'cites' => (int)Db::one("SELECT COUNT(*) FROM sl_ai_citation WHERE url <> ''", [], 0),
];

shell_head('References', 'references.php', ['Action']);
?>

<h1>References — <?= e(Unit::name()) ?></h1>
<p class="lede">
  The register of receipts. Every figure in this portal is an aggregate of things other
  people published; this page lists those things, and every row opens the original —
  the live post, the article, the page an answer engine quoted.
</p>

<div class="grid g3">
  <?php
  kpi('Social posts with a live link', num($counts['posts']), '', 'whole portal, all units');
  kpi('Press stories with a live link', num($counts['press']), '', 'Google News feed');
  kpi('Pages quoted by AI engines', num($counts['cites']), '', 'from stored audit answers');
  ?>
</div>

<?php card_open('Social posts', 'newest first, ' . count($posts) . ' of the most recent shown'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Published</th><th>Brand</th><th>Platform</th><th>Post</th>
        <th class="n">Reach</th><th class="n">Views</th><th class="n">Engagement</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($posts as $p): ?>
        <tr<?= (string)$p['kind'] === 'OWN' ? ' class="is-own"' : '' ?>>
          <td class="nowrap"><?= e(date('j M Y', strtotime((string)$p['published_at']))) ?></td>
          <td><strong><?= e((string)$p['brand']) ?></strong>
            <?= (string)$p['kind'] === 'OWN' ? ' <span class="pill pill--pos">ours</span>' : '' ?></td>
          <td><?= e(ucwords(strtolower((string)$p['platform']))) ?></td>
          <td><?= e(mb_substr((string)$p['title'], 0, 90)) ?></td>
          <td class="n"><?= $p['reach'] === null ? '—' : num((int)$p['reach']) ?></td>
          <td class="n"><?= $p['views'] === null ? '—' : num((int)$p['views']) ?></td>
          <td class="n"><?= $p['engagement'] === null ? '—' : num((int)$p['engagement']) ?></td>
          <td><a href="<?= e((string)$p['permalink']) ?>" target="_blank" rel="noopener">Open ↗</a></td>
        </tr>
      <?php endforeach; if (!$posts): ?>
        <tr><td colspan="8" class="muted">No posts with a live link in this unit yet.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php card_open('Press', 'newest first, ' . count($press) . ' shown'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Published</th><th>Brand</th><th>Headline</th><th>Sentiment</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($press as $p): ?>
        <tr<?= (string)$p['kind'] === 'OWN' ? ' class="is-own"' : '' ?>>
          <td class="nowrap"><?= e(date('j M Y', strtotime((string)$p['published_at']))) ?></td>
          <td><strong><?= e((string)$p['brand']) ?></strong></td>
          <td><?= e(mb_substr((string)$p['headline'], 0, 110)) ?></td>
          <td><?= match ((string)$p['sentiment']) {
                'POS' => '<span class="pill pill--pos">Positive</span>',
                'NEG' => '<span class="pill pill--neg">Negative</span>',
                default => '<span class="pill">Neutral</span>',
              } ?></td>
          <td><a href="<?= e((string)$p['url']) ?>" target="_blank" rel="noopener">Open ↗</a></td>
        </tr>
      <?php endforeach; if (!$press): ?>
        <tr><td colspan="5" class="muted">No press stories for this unit yet.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php card_open('Pages the AI engines quoted', 'the sources behind the answers, ' . count($cites) . ' shown'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Domain</th><th>Engine</th><th>Credited to</th><th>Audit</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($cites as $c): ?>
        <tr>
          <td><strong><?= e((string)$c['domain']) ?></strong></td>
          <td><?= e((string)$c['engine']) ?></td>
          <td><?= $c['brand'] === null ? '<span class="muted">—</span>' : e((string)$c['brand']) ?></td>
          <td><a href="ai-citations.php?audit=<?= (int)$c['audit_id'] ?>"><?= e(mb_substr((string)$c['audit_label'], 0, 40)) ?></a></td>
          <td><a href="<?= e((string)$c['url']) ?>" target="_blank" rel="noopener">Open ↗</a></td>
        </tr>
      <?php endforeach; if (!$cites): ?>
        <tr><td colspan="5" class="muted">No citations stored yet — run an audit on an engine that cites its sources.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
