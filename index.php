<?php
require __DIR__ . '/config.php';
require_admin();

$q = trim($_GET['q'] ?? '');
$st = $pdo->prepare('SELECT * FROM users WHERE full_name LIKE ? OR rfid LIKE ? OR email LIKE ? ORDER BY created_at DESC');
$like = "%$q%";
$st->execute([$like, $like, $like]);
$users = $st->fetchAll();

$stats = $pdo->query("SELECT COUNT(*) n, COALESCE(SUM(points),0) p, SUM(status='active') a FROM users" . (dev_mode() ? '' : ' WHERE is_simulated = 0'))->fetch();
$flash = $_GET['msg'] ?? '';
?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Segbin Admin | Users</title>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="style.css">
<style>
.adm{padding:40px 0 80px}.adm h1{font-size:2.2rem;margin-bottom:24px}
.stats{display:flex;gap:40px;margin-bottom:28px}.stats b{display:block;font-family:var(--display);font-size:2rem}
.bar{display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap}.bar input{flex:1;min-width:200px;padding:12px 16px;border-radius:12px;border:1.5px solid var(--line);background:var(--white)}
.tw{overflow-x:auto}table{width:100%;border-collapse:collapse;background:var(--white)}
th,td{text-align:left;padding:12px 14px;border-bottom:1px solid var(--line);font-size:15px;white-space:nowrap}
th{font-family:var(--display)}.tag{padding:2px 10px;border-radius:99px;background:#e3e9dc;font-size:13px;font-weight:600}.tag.off{background:#f6dcd6}
.acts{display:flex;gap:8px;align-items:center}.acts form{display:inline}.link{background:none;border:0;color:#a8341f;font-weight:700;cursor:pointer;padding:0}
</style></head>
<body>
<header class="nav"><div class="wrap"><a href="index.html" class="logo" style="display:flex;align-items:center;gap:10px"><img src="assets/logo.png" alt="" style="height:44px"><span style="font-family:var(--display);font-weight:700;font-size:1.5rem;letter-spacing:-.02em;color:var(--ink)"><b style="color:#1E8A4C">SSeg</b>Bin</span></a>
<nav class="links" style="display:flex"><a href="admin.php">Dashboard</a><a href="index.html">Site</a><a href="logout.php" class="cta">Log out</a></nav></div></header>

<main class="wrap adm">
  <h1>Users</h1>
  <?php if ($flash): ?><p class="note" style="margin-bottom:20px"><?= h($flash) ?></p><?php endif; ?>
  <div class="stats">
    <div><b><?= (int)$stats['n'] ?></b>registered</div>
    <div><b><?= (int)$stats['a'] ?></b>active</div>
    <div><b><?= (int)$stats['p'] ?></b>total EcoPoints</div>
  </div>
  <form class="bar" method="get">
    <input name="q" value="<?= h($q) ?>" placeholder="Search name, RFID, or email">
    <button class="btn" type="submit">Search</button>
    <a class="btn ghost" href="form.php">Add user</a>
    <a class="btn ghost" href="codes.php">Cards and codes</a>
  </form>
  <div class="tw"><table>
    <tr><th>Name</th><th>RFID</th><th>Email</th><th>Role</th><th>Status</th><th>Points</th><th>Joined</th><th></th></tr>
    <?php foreach ($users as $u): ?>
    <tr>
      <td><?= h($u['full_name']) ?></td><td><?= h($u['rfid']) ?></td><td><?= h($u['email']) ?></td>
      <td><?= h($u['role']) ?></td>
      <td><span class="tag <?= $u['status'] === 'active' ? '' : 'off' ?>"><?= h($u['status']) ?></span></td>
      <td><?= (int)$u['points'] ?></td><td><?= h(substr($u['created_at'], 0, 10)) ?></td>
      <td class="acts">
        <a href="form.php?id=<?= (int)$u['id'] ?>"><b>Edit</b></a>
        <?php if ($u['id'] != $_SESSION['uid']): ?>
        <form method="post" action="delete.php" onsubmit="return confirm('Delete <?= h(addslashes($u['full_name'])) ?>? This also removes their deposit history.')">
          <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <button class="link">Delete</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; if (!$users): ?><tr><td colspan="8">No users found.</td></tr><?php endif; ?>
  </table></div>
</main>
</body></html>
