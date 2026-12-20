<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$unit  = Unit::id();
$audit = aiAudit();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::checkToken($_POST['_t'] ?? null)) {
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'add') {
        $t = trim((string)($_POST['text'] ?? ''));
        if ($t === '') {
            $msg = 'A question needs text.'; $tone = 'bad';
        } else {
            Db::run("INSERT IGNORE INTO sl_ai_question (sbu_id, text, topic, intent, lang)
                     VALUES (?,?,?,?,?)",
                [$unit ?: null, mb_substr($t, 0, 500),
                 mb_substr((string)($_POST['topic'] ?? ''), 0, 80),
                 in_array($_POST['intent'] ?? '', ['DISCOVERY','COMPARISON','PRICE','HOWTO','SUPPLIER'], true)
                     ? $_POST['intent'] : 'DISCOVERY',
                 in_array($_POST['lang'] ?? '', ['en','bn','banglish'], true) ? $_POST['lang'] : 'en']);
            $msg = 'Question added. It will be asked on the next audit.';
        }
    } elseif ($do === 'toggle') {
        Db::run("UPDATE sl_ai_question SET status = IF(status='ACTIVE','INACTIVE','ACTIVE') WHERE id = ?",
            [(int)($_POST['id'] ?? 0)]);
        $msg = 'Updated.';
    }
}

$perf = $audit ? AiRecall::prompts((int)$audit['id']) : [];
$byId = [];
foreach ($perf as $p) $byId[(int)$p['id']] = $p;

$all = Db::rows("SELECT * FROM sl_ai_question WHERE sbu_id IS NULL OR sbu_id = ? ORDER BY topic, id",
    [$unit]);
$activeN = 0;
foreach ($all as $q) if ($q['status'] === 'ACTIVE') $activeN++;

shell_head('Questions', 'ai-prompts.php', ['AI Recall']);
aiNav('ai-prompts.php', $audit);
?>

<h1>Questions — <?= e(Unit::name()) ?></h1>
<p class="lede">
  The buying questions the engines are asked, verbatim. <strong>None of them mentions Anwar</strong> —
  the moment a prompt names us, it measures our prompt rather than the engine's opinion.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>
<?php aiReadiness($audit); ?>

<div class="toolbar">
  <details style="position:relative">
    <summary class="btn btn--dark" style="list-style:none;display:inline-block">+ New question</summary>
    <div class="sidebox" style="position:absolute;left:0;top:calc(100% + 6px);width:470px;z-index:25;box-shadow:0 12px 34px rgba(0,0,0,.18)">
      <form method="post">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="do" value="add">
        <div class="field">
          <label for="qt">The question, as a buyer would type it</label>
          <input type="text" id="qt" name="text" required
                 placeholder="best roofing sheet for poultry farm in bangladesh">
          <small>Do not name Anwar. A question that names us cannot measure whether we are known.</small>
        </div>
        <div class="field"><label for="qo">Topic</label>
          <input type="text" id="qo" name="topic" placeholder="Roofing"></div>
        <div class="field"><label for="qi">Intent</label>
          <select id="qi" name="intent">
            <?php foreach (['DISCOVERY' => 'Discovery', 'COMPARISON' => 'Comparison',
                            'PRICE' => 'Price', 'HOWTO' => 'How-to', 'SUPPLIER' => 'Supplier'] as $k => $v): ?>
              <option value="<?= $k ?>"><?= $v ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="field"><label for="ql">Language</label>
          <select id="ql" name="lang">
            <option value="en">English</option>
            <option value="banglish">Banglish</option>
            <option value="bn">Bangla</option>
          </select>
          <small>Banglish matters: a Dhaka contractor types "chad dhalai er jonno kon cement bhalo",
                 and the engines answer that differently from the English.</small></div>
        <button class="btn" type="submit">Add question</button>
      </form>
    </div>
  </details>
  <span class="toolbar__sp"></span>
  <span class="muted" style="font-size:12px"><?= count($all) ?> question(s) · <?= $activeN ?> active</span>
</div>

<?php card_open(
    $audit ? 'How each question performed' : 'Tracked questions',
    $audit ? 'in ' . e((string)$audit['label']) : 'run an audit to see performance'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Question</th><th>Topic</th><th>Lang</th><th>Intent</th>
        <?php if ($audit): ?>
          <th class="n">Answers</th><th class="n">Named us</th><th class="n">Visibility</th>
          <th class="n">Avg pos</th><th class="n">Recommended</th><th>Outcome</th>
        <?php endif; ?>
        <th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($all as $q):
        $p = $byId[(int)$q['id']] ?? null;
        $vis = ($p && (int)$p['answers'] > 0)
             ? round(100 * (int)$p['named_us'] / (int)$p['answers'], 1) : null; ?>
        <tr<?= $q['status'] !== 'ACTIVE' ? ' style="opacity:.5"' : '' ?>>
          <td style="max-width:44ch"><strong><?= e((string)$q['text']) ?></strong></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$q['topic']) ?: '—' ?></td>
          <td><span class="pill"><?= e((string)$q['lang']) ?></span></td>
          <td class="muted" style="font-size:11.5px"><?= e(ucfirst(strtolower((string)$q['intent']))) ?></td>
          <?php if ($audit): ?>
            <td class="n"><?= $p ? (int)$p['answers'] : '—' ?></td>
            <td class="n"><?= $p ? (int)$p['named_us'] : '—' ?></td>
            <td class="n"><strong><?= $vis === null ? '—' : pct($vis) ?></strong></td>
            <td class="n"><?= ($p && $p['avg_pos'] !== null) ? number_format((float)$p['avg_pos'], 1) : '—' ?></td>
            <td class="n"><?= $p ? (int)$p['recommended'] : '—' ?></td>
            <td><?php
              if (!$p) {
                  echo '<span class="muted">not asked</span>';
              } elseif ((int)$p['recommended'] > 0) {
                  echo '<span class="pill pill--pos">Won</span>';
              } elseif ((int)$p['named_us'] > 0) {
                  echo '<span class="pill pill--neu">Named, not picked</span>';
              } elseif ((int)$p['named_nobody'] === (int)$p['answers']) {
                  echo '<span class="pill">Nobody recommended</span>';
              } else {
                  echo '<span class="pill pill--neg">Not in the running</span>';
              }
            ?></td>
          <?php endif; ?>
          <td>
            <form method="post" style="margin:0">
              <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
              <input type="hidden" name="do" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$q['id'] ?>">
              <button class="btn btn--ghost btn--sm" type="submit"><?= $q['status'] === 'ACTIVE' ? 'Pause' : 'Use' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$all): ?>
        <tr><td colspan="11" class="muted">No questions yet. Run
          <span class="kbd">database/006_ai_questions.sql</span> for the starter set of 34.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($audit): ?>
    <p class="muted" style="font-size:11.5px;margin-top:11px">
      <strong>"Nobody recommended"</strong> is the most useful outcome on this table. It means the
      engines named none of the companies we track — an open field, not a loss, and usually the
      cheapest question to go and win.
    </p>
  <?php endif; ?>
<?php card_close(); ?>

<?php shell_foot();
