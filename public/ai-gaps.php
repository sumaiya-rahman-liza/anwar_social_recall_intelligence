<?php
declare(strict_types=1);

/*
 * The gap board -- which buyer questions we win, which a rival owns,
 * and which nobody holds yet.
 *
 * A visibility percentage says how often we appear; it does not say
 * WHERE we lose. This screen sorts every question in the audit into
 * four buckets, costliest first, so the content team reads it as a
 * work queue rather than a score: fix the questions a rival owns,
 * then the ones we are invisible on, and take the open ground first
 * because nobody defends it.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$msg = ''; $tone = 'good';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'demand') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'The form expired. Try again.'; $tone = 'bad';
    } else {
        $kw  = mb_strtolower(trim((string)($_POST['keyword'] ?? '')));
        $vol = ManualCollector::parseNum($_POST['searches'] ?? null);
        $src = trim((string)($_POST['source'] ?? ''));
        if ($kw === '' || $vol === null) {
            $msg = 'A keyword and its monthly searches are both needed.'; $tone = 'bad';
        } elseif ($src === '') {
            // A volume without a source is a rumour, and this table is
            // the one place the portal quotes third-party numbers.
            $msg = 'Say where the figure comes from (e.g. "Semrush, Dec 2026").'; $tone = 'bad';
        } else {
            Db::run("INSERT INTO sl_search_demand (keyword, monthly_searches, topic, source, noted_at)
                     VALUES (?,?,?,?,CURDATE())
                     ON DUPLICATE KEY UPDATE monthly_searches = VALUES(monthly_searches),
                       topic = VALUES(topic), source = VALUES(source), noted_at = CURDATE()",
                [mb_substr($kw, 0, 190), $vol, mb_substr(trim((string)($_POST['topic'] ?? '')), 0, 60),
                 mb_substr($src, 0, 160)]);
            $msg = 'Demand figure recorded.';
        }
    }
}

$audit = aiAudit();
$board = $audit ? AiRecall::gapBoard((int)$audit['id']) : [];
// 'Akij' as a top rival is ambiguous; the arm map says which Akij.
$armsN = BrandRegistry::armsByName(Unit::id());
$rn = static fn($name) => $armsN[(string)$name] ?? (string)$name;
$demand = Db::rows("SELECT * FROM sl_search_demand ORDER BY monthly_searches DESC LIMIT 30");

$buckets = ['RIVAL_PICKED' => [], 'ABSENT' => [], 'OPEN' => [], 'WIN' => []];
foreach ($board as $r) $buckets[$r['bucket']][] = $r;

$pill = static fn(string $b): string => match ($b) {
    'WIN'          => '<span class="pill pill--pos">We are the pick</span>',
    'RIVAL_PICKED' => '<span class="pill pill--neg">Rival picked</span>',
    'ABSENT'       => '<span class="pill pill--neg">Not named</span>',
    default        => '<span class="pill pill--neu">Open ground</span>',
};

shell_head('AI gaps', 'ai-gaps.php', ['AI Recall']);
aiNav('ai-gaps.php', $audit);
?>

<h1>Where we lose — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Every tracked question, sorted by who owns its answer. A question where an engine
  recommends a rival is a buyer already sent elsewhere; a question where nobody is
  recommended is ground no one defends — the cheapest kind to take.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>
<?php aiReadiness($audit); ?>

<?php if (!$audit): ?>
  <?php card_open('No audit yet', ''); ?>
    <p class="muted" style="max-width:80ch">
      Run an audit from the button above and every tracked question will be sorted here
      into wins, losses and open ground.
    </p>
  <?php card_close(); ?>
<?php elseif (!$board): ?>
  <?php card_open('Nothing to sort yet', ''); ?>
    <p class="muted" style="max-width:80ch">
      This audit holds no parsed answers. Open <a href="ai-audits.php">Audits</a> to see
      what the run collected.
    </p>
  <?php card_close(); ?>
<?php else: ?>

<div class="grid g4">
  <?php
  kpi('A rival is picked', (string)count($buckets['RIVAL_PICKED']), '',
      'Questions where an engine recommends a competitor and never us');
  kpi('We are not named', (string)count($buckets['ABSENT']), '',
      'Rivals appear, ' . e(Unit::name()) . ' does not — invisible to the buyer');
  kpi('Open ground', (string)count($buckets['OPEN']), '',
      'No company is recommended — the cheapest questions to take');
  kpi('We are the pick', (string)count($buckets['WIN']), '',
      'Questions where an engine recommends ' . e(Unit::name()));
  ?>
</div>

<?php card_open('Every question, costliest first', 'what an engine told a buyer who asked'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Standing</th><th>Question</th><th>Topic</th><th>Lang</th>
        <th class="n">Answers</th><th class="n">Named us</th>
        <th>Who the engines pick</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($board as $r): ?>
        <tr<?= $r['bucket'] === 'WIN' ? ' class="is-own"' : '' ?>>
          <td><?= $pill((string)$r['bucket']) ?></td>
          <td style="max-width:52ch"><?= e((string)$r['text']) ?></td>
          <td style="font-size:11.5px"><?= $r['topic'] ? '<span class="pill">' . e((string)$r['topic']) . '</span>' : '—' ?></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$r['lang']) ?></td>
          <td class="n"><?= (int)$r['answers'] ?></td>
          <td class="n"><?= (int)$r['named_unit'] ?: '—' ?></td>
          <td style="font-size:12px">
            <?php if ((int)$r['our_rec'] > 0): ?>
              <strong><?= e(Unit::name()) ?></strong>
              <span class="muted">(<?= (int)$r['our_rec'] ?> of <?= (int)$r['answers'] ?>)</span>
            <?php elseif ($r['top_rival'] !== null && (int)$r['rival_rec'] > 0): ?>
              <strong><?= e($rn($r['top_rival'])) ?></strong>
              <span class="muted">(<?= (int)$r['rival_rec'] ?> rival pick(s))</span>
            <?php elseif ($r['top_rival'] !== null): ?>
              <span class="muted"><?= e($rn($r['top_rival'])) ?> named, nobody picked</span>
            <?php else: ?>
              <span class="muted">nobody</span>
            <?php endif; ?>
          </td>
          <td><a href="ai-answers.php?audit=<?= (int)$audit['id'] ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php notice('<strong>How to read this as a work queue.</strong> "Rival picked" questions need '
    . 'content that beats what the engines currently quote — see Citations for whose pages they '
    . 'read. "Not named" questions need the brand to exist where engines look at all. '
    . '"Open ground" needs one good page per question: no rival defends those yet. '
    . 'The buckets are scoped to ' . e(Unit::name()) . ' — a sister Anwar brand being named '
    . 'does not count as us.', 'info'); ?>
<?php card_close(); ?>

<?php endif; ?>

<?php card_open('What the ground is worth', 'monthly Google searches behind these questions'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>What buyers type</th><th class="n">Searches / month</th><th>Line</th><th>Source</th><th>As at</th>
      </tr></thead>
      <tbody>
      <?php foreach ($demand as $d): ?>
        <tr>
          <td><strong><?= e((string)$d['keyword']) ?></strong></td>
          <td class="n"><strong><?= num((int)$d['monthly_searches']) ?></strong></td>
          <td style="font-size:11.5px"><?= $d['topic'] ? '<span class="pill">' . e((string)$d['topic']) . '</span>' : '—' ?></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$d['source']) ?></td>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('M Y', strtotime((string)$d['noted_at']))) ?></td>
        </tr>
      <?php endforeach; if (!$demand): ?>
        <tr><td colspan="5" class="muted">No demand figures on file yet. Add one below.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <form method="post" class="filters" style="margin-top:12px;flex-wrap:wrap">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="do" value="demand">
    <div class="field" style="min-width:240px;flex:1">
      <label for="gd-kw">Keyword</label>
      <input type="text" id="gd-kw" name="keyword" placeholder="cement sheet price in bangladesh">
    </div>
    <div class="field"><label for="gd-n">Searches / month</label>
      <input type="text" id="gd-n" name="searches" placeholder="1.2k" style="width:110px"></div>
    <div class="field"><label for="gd-t">Line</label>
      <input type="text" id="gd-t" name="topic" placeholder="Roofing" style="width:110px"></div>
    <div class="field" style="min-width:200px"><label for="gd-s">Source</label>
      <input type="text" id="gd-s" name="source" placeholder="Semrush, Dec 2026"></div>
    <button class="btn btn--sm" type="submit">Record</button>
  </form>
  <p class="muted" style="font-size:11.5px;margin-top:8px">
    A gap above is a priority in proportion to the searches behind it: losing "open ground"
    worth 2,400 searches a month outranks losing a question nobody types. Re-entering a
    keyword updates its figure; every number carries its source, because a volume without
    one is a rumour.
  </p>
<?php card_close(); ?>

<?php shell_foot();
