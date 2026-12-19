<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';

if (isset($_GET['logout'])) {
    Auth::logout();
    header('Location: login.php');
    exit;
}
if (Auth::check()) {
    header('Location: index.php');
    exit;
}

$error = '';
$staffId = '';
$sbuId = (int)($_POST['sbu_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $error = 'That form had gone stale. Try again.';
    } else {
        $staffId = trim((string)($_POST['staff_id'] ?? ''));
        $r = Auth::login($staffId, (string)($_POST['password'] ?? ''), $sbuId);
        if ($r['ok']) {
            $next = (string)($_GET['next'] ?? 'index.php');
            // Only ever redirect within this portal -- an open redirect
            // on a login page is how a phishing link gets its polish.
            if (!preg_match('~^[a-z0-9_.-]+\.php(\?.*)?$~i', $next)) $next = 'index.php';
            header('Location: ' . $next);
            exit;
        }
        $error = $r['error'];
    }
}

$units = Auth::units();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Anwar Social Listening</title>
<link rel="stylesheet" href="assets/app.css?v=3">
</head>
<body>
<div class="login-wrap">
  <div class="login">
    <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
      <span style="width:26px;height:26px;border-radius:8px;background:linear-gradient(135deg,var(--series-1),var(--series-3))"></span>
      <div>
        <h1 style="margin:0">Anwar Social Listening</h1>
        <p class="muted" style="margin:0;font-size:12px">Competitive social intelligence</p>
      </div>
    </div>

    <div class="card">
      <?php if ($error !== ''): ?><?php notice(e($error), 'bad'); ?><?php endif; ?>
      <?php if (!$units): ?>
        <?php notice('<strong>The unit list could not be loaded.</strong> ' . e(Db::mktReason()), 'bad'); ?>
      <?php endif; ?>

      <form method="post" autocomplete="on">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <div class="field">
          <label for="staff_id">Staff ID</label>
          <input type="text" id="staff_id" name="staff_id" value="<?= e($staffId) ?>"
                 inputmode="numeric" autocomplete="username" required autofocus>
        </div>
        <div class="field">
          <label for="sbu_id">Business unit</label>
          <select id="sbu_id" name="sbu_id" required <?= $units ? '' : 'disabled' ?>>
            <option value="">Choose…</option>
            <?php foreach ($units as $u): ?>
              <option value="<?= (int)$u['id'] ?>"<?= $sbuId === (int)$u['id'] ? ' selected' : '' ?>>
                <?= e((string)$u['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="password">Password</label>
          <input type="password" id="password" name="password" autocomplete="current-password" required>
        </div>
        <button class="btn" type="submit" style="width:100%" <?= $units ? '' : 'disabled' ?>>Sign in</button>
      </form>
    </div>

    <p class="muted" style="font-size:11.5px">
      Same staff ID, unit and password as the marketing portal — this is the same account,
      not a new one. The same staff number can exist in more than one unit, which is why the
      unit is part of signing in. Passwords are checked against the marketing app; they are
      not stored here and this portal cannot change them.
    </p>
  </div>
</div>
<script>
(function(){ try { var s = localStorage.getItem('sl-theme'); if (s) document.documentElement.setAttribute('data-theme', s); } catch(e){} })();
</script>
</body>
</html>
