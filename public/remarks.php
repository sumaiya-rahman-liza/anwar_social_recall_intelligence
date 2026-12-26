<?php
declare(strict_types=1);

/*
 * Remarks -- the reader talks back to the Digital Transformation Team.
 *
 * Anything confusing, wrong-looking or wished-for goes in here and
 * stays in the database with who said it and which screen they came
 * from. The standing rule cuts both ways: the portal explains itself
 * to its readers, and its readers get a one-box way to demand better.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$user = Auth::user() ?: [];
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::checkToken($_POST['_t'] ?? null)) {
    $body = trim((string)($_POST['body'] ?? ''));
    if (mb_strlen($body) < 4) {
        $msg = 'Say a little more — a remark the team cannot act on helps nobody.'; $tone = 'bad';
    } else {
        Db::run("INSERT INTO sl_remark (staff_id, author, page, body) VALUES (?,?,?,?)",
            [(string)($user['staff_id'] ?? ''), (string)($user['full_name'] ?? ''),
             mb_substr(trim((string)($_POST['page'] ?? '')), 0, 120), mb_substr($body, 0, 4000)]);
        $msg = 'Noted — thank you. The team reads these with the screen you came from attached.';
    }
}

// Marking handled: links, not buttons, for the same antivirus reason
// as everywhere else; idempotent and token-guarded.
if (isset($_GET['mark'], $_GET['as']) && Auth::checkToken((string)($_GET['t'] ?? ''))) {
    $as = strtoupper((string)$_GET['as']);
    if (in_array($as, ['SEEN', 'DONE', 'OPEN'], true)) {
        Db::run("UPDATE sl_remark SET status = ? WHERE id = ?", [$as, (int)$_GET['mark']]);
    }
    header('Location: remarks.php');
    exit;
}

$remarks = Db::rows("SELECT * FROM sl_remark ORDER BY status = 'OPEN' DESC, created_at DESC LIMIT 60");
$from = (string)($_GET['from'] ?? '');

shell_head('Remarks', 'remarks.php', ['']);
?>

<h1>Remarks</h1>
<p class="lede">
  Tell the <strong>Digital Transformation Team</strong> what is confusing, wrong-looking or
  missing. Every remark is kept with who said it and which screen they came from — the same
  traceability this portal demands of its own numbers.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<?php card_open('Leave a remark', 'it lands in the database, not in a void'); ?>
  <form method="post">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <input type="hidden" name="page" value="<?= e($from) ?>">
    <div class="field">
      <label for="rm-b">What should the team know?</label>
      <textarea id="rm-b" name="body" rows="4" required
        placeholder="e.g. The Ispat competitor list shows a brand I have never heard of — where does it come from?"></textarea>
      <small>Signed as <?= e((string)($user['full_name'] ?? 'you')) ?><?=
        $from !== '' ? ', from ' . e($from) : '' ?>. Bangla and English both welcome.</small>
    </div>
    <button class="btn btn--dark" type="submit">Send remark</button>
  </form>
<?php card_close(); ?>

<?php card_open(count($remarks) . ' remark(s)', 'newest and still-open first'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>When</th><th>Who</th><th>From</th><th>Remark</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($remarks as $r): ?>
        <tr>
          <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(ago((string)$r['created_at'])) ?></td>
          <td style="font-size:12px"><strong><?= e((string)$r['author'] ?: $r['staff_id']) ?></strong></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$r['page'] ?: '—') ?></td>
          <td style="max-width:60ch;font-size:12.5px"><?= nl2br(e((string)$r['body'])) ?></td>
          <td><?= match ((string)$r['status']) {
                'DONE' => '<span class="pill pill--pos">Done</span>',
                'SEEN' => '<span class="pill pill--neu">Seen</span>',
                default => '<span class="pill">Open</span>',
              } ?></td>
          <td style="white-space:nowrap;font-size:11.5px">
            <a href="remarks.php?mark=<?= (int)$r['id'] ?>&as=seen&t=<?= e(Auth::token()) ?>">Seen</a> ·
            <a href="remarks.php?mark=<?= (int)$r['id'] ?>&as=done&t=<?= e(Auth::token()) ?>">Done</a>
          </td>
        </tr>
      <?php endforeach; if (!$remarks): ?>
        <tr><td colspan="6" class="muted">No remarks yet. The first honest complaint improves the
            portal more than a week of guessing.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
