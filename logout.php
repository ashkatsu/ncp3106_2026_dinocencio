<?php
/* Log out: POST with the page's CSRF token only, so another site (an <img src="logout.php">, a link) cannot log anyone out.
   A plain GET shows a small page with the log-out button. */
require __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  if (!current_user()) { header('Location: login.html'); exit; }
  header('Cache-Control: no-store'); ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Log out | Segbin</title><link rel="stylesheet" href="portal.css?v=2"></head>
<body style="display:grid;place-items:center;min-height:100vh;background:#f4f8ef">
  <form method="post" action="logout.php" class="card" style="padding:28px;max-width:360px;text-align:center;gap:14px">
    <h3>Log out of Segbin?</h3>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <button class="btn" type="submit">Log out</button>
    <a href="<?= current_user()['role'] === 'admin' ? 'admin.php' : 'user.php' ?>" class="hint">Stay logged in</a>
  </form>
</body></html>
<?php exit; }

if (!current_user()) { header('Location: login.html'); exit; }   /* already logged out (for example after idle expiry) */
check_csrf();
$_SESSION = [];
$p = session_cookie_opts(); unset($p['lifetime']);
setcookie(session_name(), '', ['expires' => time() - 3600] + $p);
session_destroy();
header('Location: login.html');
