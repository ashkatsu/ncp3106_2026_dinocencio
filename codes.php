<?php
/* Administrator page: RFID cards and activation codes.
   A person can only create an account with a code issued here. A code is bound to ONE card and its role, works once, and
   expires (ACTIVATION_CODE_DAYS, default 7). The plain code is shown once, right after it is issued; only its hash is stored. */
require __DIR__ . '/config.php';
require_admin();

$meId = (int)$_SESSION['uid'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $act = $_POST['act'] ?? '';

  if ($act === 'add_card') {
    $uid = normalize_uid($_POST['uid'] ?? '');
    $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'student';
    $label = substr(trim((string)($_POST['label'] ?? '')), 0, 60);
    if (!$uid) go('codes.php', 'The card number must be 4 to 32 letters or digits (exactly as the reader prints it).', false);
    $sim = is_dev_rfid($uid) ? 1 : 0;
    if ($sim && !dev_mode()) go('codes.php', 'That number range is reserved for simulated cards.', false);
    try {
      tx(function ($pdo) use ($uid, $label, $role, $sim) {   /* the card and its audit row are saved together, or not at all */
        $pdo->prepare('INSERT INTO cards (rfid, label, role, is_simulated) VALUES (?,?,?,?)')->execute([$uid, $label !== '' ? $label : 'Segbin card', $role, $sim]);
        audit_tx('card_added', 'card', $uid, ['role' => $role, 'label' => $label]);
      });
    } catch (PDOException $e) { go('codes.php', is_duplicate($e) ? 'That card is already in the list.' : 'Saving failed. Nothing was changed.', false); }
    go('codes.php', 'Card added. Issue an activation code for it when its owner is ready to register.');
  }

  if ($act === 'issue' || $act === 'revoke') {
    $uid = normalize_uid($_POST['uid'] ?? '') ?? '';
    $card = rows($pdo, 'SELECT * FROM cards WHERE rfid = ?', [$uid])[0] ?? null;
    if (!$card) go('codes.php', 'Unknown card.', false);

    if ($act === 'revoke') {
      $n = tx(function ($pdo) use ($uid) {
        $r = $pdo->prepare('UPDATE activation_codes SET revoked_at = NOW() WHERE card_uid = ? AND used_at IS NULL AND revoked_at IS NULL');
        $r->execute([$uid]);
        if ($r->rowCount()) audit_tx('code_revoked', 'card', $uid);
        return $r->rowCount();
      });
      go('codes.php', $n ? 'Code revoked.' : 'That card has no unused code.', (bool)$n);
    }

    if ($card['status'] !== 'active') go('codes.php', 'That card is not active.', false);
    if ($card['is_simulated'] && !dev_mode()) go('codes.php', 'Simulated cards are disabled outside development mode.', false);
    if (rows($pdo, 'SELECT 1 FROM users WHERE rfid = ?', [$uid])) go('codes.php', 'That card already has an account.', false);
    $code = tx(function ($pdo) use ($uid, $card, $meId) {
      $c = issue_code($pdo, $uid, $card['role'], $meId);
      audit_tx('code_issued', 'card', $uid, ['role' => $card['role'], 'valid_days' => code_days()]);   /* never the code itself */
      return $c;
    });
    $_SESSION['new_code'] = ['uid' => $uid, 'code' => pretty_code($code), 'role' => $card['role'], 'days' => code_days()];
    header('Location: codes.php'); exit;
  }
  go('codes.php', 'Unknown action.', false);
}

/* shown exactly once */
$fresh = $_SESSION['new_code'] ?? null; unset($_SESSION['new_code']);

$cards = rows($pdo, "SELECT c.rfid, c.label, c.role, c.status, c.is_simulated, u.full_name,
  (SELECT MAX(a.expires_at) FROM activation_codes a WHERE a.card_uid = c.rfid AND a.used_at IS NULL AND a.revoked_at IS NULL AND a.expires_at > NOW()) pending_until,
  (SELECT COUNT(*) FROM activation_codes a WHERE a.card_uid = c.rfid AND a.used_at IS NULL AND a.revoked_at IS NULL AND a.expires_at <= NOW()) expired
  FROM cards c LEFT JOIN users u ON u.rfid = c.rfid" . (dev_mode() ? '' : ' WHERE c.is_simulated = 0') . ' ORDER BY c.role, c.rfid');
$flash = $_GET['msg'] ?? ''; $ferr = $_GET['err'] ?? '';
?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Segbin Admin | Cards and codes</title>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="style.css">
<style>
.adm{padding:40px 0 80px}.adm h1{font-size:2.2rem;margin-bottom:8px}.adm p.lead{margin-bottom:24px;max-width:720px}
.bar{display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap;align-items:center}.bar input,.bar select{padding:12px 16px;border-radius:12px;border:1.5px solid var(--line);background:var(--white)}
.tw{overflow-x:auto}table{width:100%;border-collapse:collapse;background:var(--white)}
th,td{text-align:left;padding:12px 14px;border-bottom:1px solid var(--line);font-size:15px;white-space:nowrap}
th{font-family:var(--display)}.tag{padding:2px 10px;border-radius:99px;background:#e3e9dc;font-size:13px;font-weight:600}.tag.off{background:#f6dcd6}
.acts{display:flex;gap:8px;align-items:center}.acts form{display:inline}
.fresh{background:#e8f4dc;border:2px solid #4fa43a;border-radius:14px;padding:18px 22px;margin-bottom:24px}
.fresh code{display:block;font-size:2rem;letter-spacing:.12em;font-weight:700;margin:8px 0}
</style></head>
<body>
<header class="nav"><div class="wrap"><a href="index.html" class="logo" style="display:flex;align-items:center;gap:10px"><img src="assets/logo.png" alt="" style="height:44px"><span style="font-family:var(--display);font-weight:700;font-size:1.5rem;letter-spacing:-.02em;color:var(--ink)"><b style="color:#1E8A4C">SSeg</b>Bin</span></a>
<nav class="links" style="display:flex"><a href="admin.php">Dashboard</a><a href="index.php">Users</a><a href="index.html">Site</a><form method="post" action="logout.php" style="display:inline"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><button class="cta" type="submit" style="border:0;cursor:pointer;font:inherit;font-weight:600;background:var(--ink);color:var(--paper);margin-left:8px;padding:9px 20px;border-radius:99px">Log out</button></form></nav></div></header>

<main class="wrap adm">
  <h1>Cards and activation codes</h1>
  <p class="lead">A person creates their account on the login page with a one-time activation code. The code is tied to one card and one role, works once, and expires in <?= (int)code_days() ?> days. Give the code to its owner in person.</p>
  <?php if ($flash): ?><p class="note" style="margin-bottom:20px"><?= h($flash) ?></p><?php endif; ?>
  <?php if ($ferr): ?><p class="note" style="background:#f6dcd6;color:#8a2b19;margin-bottom:20px"><?= h($ferr) ?></p><?php endif; ?>

  <?php if ($fresh): ?>
  <div class="fresh" role="status">
    <b>Activation code for card <?= h($fresh['uid']) ?> (<?= h($fresh['role']) ?>)</b>
    <code><?= h($fresh['code']) ?></code>
    <span>Valid for <?= (int)$fresh['days'] ?> days, single use. It is shown only now and cannot be shown again. If it is lost, issue a new one (the old one stops working).</span>
  </div>
  <?php endif; ?>

  <form class="bar" method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="add_card">
    <input name="uid" placeholder="Card number" maxlength="40" required>
    <select name="role"><option value="student">student</option><option value="admin">admin</option></select>
    <input name="label" placeholder="Label (optional)" maxlength="60">
    <button class="btn" type="submit">Add card</button>
  </form>

  <div class="tw"><table>
    <tr><th>Card</th><th>Label</th><th>Role</th><th>Account</th><th>Activation code</th><th></th></tr>
    <?php foreach ($cards as $c): ?>
    <tr>
      <td><?= h($c['rfid']) ?><?= $c['is_simulated'] ? ' <span class="tag">simulated</span>' : '' ?></td>
      <td><?= h($c['label']) ?></td>
      <td><?= h($c['role']) ?></td>
      <td><?= $c['full_name'] ? h($c['full_name']) : '<span class="tag off">not registered</span>' ?></td>
      <td><?php
        if ($c['full_name']) echo 'Used';
        elseif ($c['pending_until']) echo 'Issued, valid until ' . h(fmt_time($c['pending_until']));
        elseif ($c['expired']) echo 'Expired';
        else echo 'None'; ?></td>
      <td class="acts">
        <?php if (!$c['full_name'] && $c['status'] === 'active'): ?>
          <?= post_btn('codes.php', ['act' => 'issue', 'uid' => $c['rfid']], $c['pending_until'] ? 'Replace code' : 'Issue code', 'btn sm') ?>
          <?php if ($c['pending_until']) echo post_btn('codes.php', ['act' => 'revoke', 'uid' => $c['rfid']], 'Revoke', 'btn sm ghost danger'); ?>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; if (!$cards): ?><tr><td colspan="6">No cards yet. Add one above.</td></tr><?php endif; ?>
  </table></div>
</main>
</body></html>
