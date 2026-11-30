<?php
/* Administrator: reward catalogue and inventory. Prices and names can change; existing requests keep their own snapshot.
   A reward with redemption history can only be deactivated, never deleted. Production stock is whatever an administrator
   counted and entered here; nothing assumes that physical rewards exist. */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $act = $_POST['act'] ?? ''; $id = (int)($_POST['id'] ?? 0);
  try {
    switch ($act) {
      case 'create': reward_save(0, $_POST); go('rewards.php', 'Reward added. Enter its stock before students can redeem it.');
      case 'update': reward_save($id, $_POST); go('rewards.php', 'Reward saved. Existing requests keep the name and price they were made with.');
      case 'activate': reward_set_active($id, true); go('rewards.php', 'Reward activated.');
      case 'deactivate': reward_set_active($id, false); go('rewards.php', 'Reward deactivated. Open requests for it are not affected.');
      case 'stock': $n = reward_stock($id, $_POST['pool'] ?? 'real', (int)($_POST['delta'] ?? 0), $_POST['reason'] ?? ''); go('rewards.php', 'Stock updated. Available now: ' . $n . '.');
      case 'delete': reward_delete($id); go('rewards.php', 'Reward deleted (it had no redemption history).');
    }
  } catch (LedgerError $e) { go('rewards.php', $e->getMessage(), false); }
  go('rewards.php', 'Unknown action.', false);
}

$list = rows($pdo, "SELECT w.*, (SELECT COUNT(*) FROM redeems r WHERE r.reward_id = w.code) uses,
  (SELECT COUNT(*) FROM redeems r WHERE r.reward_id = w.code AND r.status = 'claimed' AND r.is_simulated = 0) claimed
  FROM rewards w" . (dev_mode() ? '' : ' WHERE w.dev_only = 0') . ' ORDER BY w.active DESC, w.sort, w.cost, w.id');

shell_open([
  'title' => 'Rewards and stock', 'user' => $_SESSION['name'] ?? 'Admin', 'role' => 'admin',
  'nav' => [
    ['link', 'Dashboard', 'home', 'admin.php'],
    ['catalog', 'Rewards and stock', 'gift'],
    ['add', 'Add a reward', 'check'],
    ['link', 'Reward requests', 'list', 'admin.php#redeems'],
    ['link', 'Points and penalties', 'chart', 'points.php'],
    ['link', 'Audit history', 'book', 'audit.php'],
  ],
]);
$hid = fn($act, $id) => '<input type="hidden" name="csrf" value="' . h(csrf()) . '"><input type="hidden" name="act" value="' . h($act) . '"><input type="hidden" name="id" value="' . (int)$id . '">';
?>

<section class="view v-full" id="v-catalog" data-title="Rewards and stock" data-sub="Available = on the shelf and free. Reserved = held for open requests. Students can only redeem what is available.">
  <div class="card">
    <h3>Catalogue <small><?= count($list) ?> rewards</small></h3>
    <?php if ($list): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Reward</th><th>Points</th><th>Status</th><th>Stock</th><th>Change stock</th><th>Edit</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($list as $w): ?>
        <tr>
          <td><b><?= h($w['name']) ?></b><br><small><?= h($w['description']) ?></small><br><small>code <?= h($w['code']) ?> &middot; <?= (int)$w['uses'] ?> request(s), <?= (int)$w['claimed'] ?> claimed</small></td>
          <td><?= (int)$w['cost'] ?></td>
          <td><?= (int)$w['active'] ? pill('Active', 'ok') : pill('Inactive') ?><?= (int)$w['dev_only'] ? ' ' . pill('Development only', 'warn') : '' ?></td>
          <td><?php if (!(int)$w['dev_only']): ?>Real: <b><?= (int)$w['stock_available'] ?></b> available, <?= (int)$w['stock_reserved'] ?> reserved
                <br><small><?= $w['stock_confirmed_at'] ? 'counted ' . h(fmt_time($w['stock_confirmed_at'])) : 'not counted yet' ?></small><?php endif; ?>
              <?php if (dev_mode()): ?><br><small>Simulated: <?= (int)$w['sim_stock_available'] ?> available, <?= (int)$w['sim_stock_reserved'] ?> reserved</small><?php endif; ?></td>
          <td><form method="post" action="rewards.php" class="stack" style="gap:6px"><?= $hid('stock', $w['id']) ?>
                <select class="inp sm" name="pool"><?php if (!(int)$w['dev_only']): ?><option value="real">Real stock</option><?php endif; ?><?php if (dev_mode()): ?><option value="sim">Simulated stock</option><?php endif; ?></select>
                <input class="inp sm" name="delta" type="number" min="-10000" max="10000" required placeholder="+5 or -1">
                <input class="inp sm" name="reason" minlength="3" maxlength="200" required placeholder="reason (counted, damaged...)">
                <button class="btn sm" type="submit">Apply</button></form></td>
          <td><form method="post" action="rewards.php" class="stack" style="gap:6px"><?= $hid('update', $w['id']) ?>
                <input class="inp sm" name="name" value="<?= h($w['name']) ?>" maxlength="100" required>
                <input class="inp sm" name="description" value="<?= h($w['description']) ?>" maxlength="255">
                <input class="inp sm" name="cost" type="number" min="1" max="100000" value="<?= (int)$w['cost'] ?>" required>
                <input class="inp sm" name="sort" type="number" min="-999" max="999" value="<?= (int)$w['sort'] ?>" title="order">
                <button class="btn sm ghost" type="submit">Save</button></form></td>
          <td><form method="post" action="rewards.php" class="inline"><?= $hid((int)$w['active'] ? 'deactivate' : 'activate', $w['id']) ?><button class="btn sm ghost" type="submit"><?= (int)$w['active'] ? 'Deactivate' : 'Activate' ?></button></form>
              <?php if (!(int)$w['uses'] && !(int)$w['stock_reserved'] && !(int)$w['sim_stock_reserved']): ?>
              <form method="post" action="rewards.php" class="inline" onsubmit="return confirm('Delete this reward? It has never been requested.')"><?= $hid('delete', $w['id']) ?><button class="btn sm ghost danger" type="submit">Delete</button></form>
              <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No rewards yet.</p><?php endif; ?>
  </div>
</section>

<section class="view g12" id="v-add" data-title="Add a reward" data-sub="New rewards start with no stock. Count the physical items, then enter them as stock.">
  <form class="card s8 stack" method="post" action="rewards.php"><?= $hid('create', 0) ?>
    <h3>New reward</h3>
    <div class="fgrid">
      <label class="fld">Name<input name="name" maxlength="100" required></label>
      <label class="fld">Required points<input name="cost" type="number" min="1" max="100000" required></label>
      <label class="fld">Order<input name="sort" type="number" min="-999" max="999" value="50"></label>
      <label class="fld wide">Description<input name="description" maxlength="255"></label>
      <?php if (dev_mode()): ?><label class="fld check wide"><input type="checkbox" name="dev_only" value="1"> Development only (only simulated accounts in development mode can see it)</label><?php endif; ?>
    </div>
    <div><button class="btn sm" type="submit">Add reward</button></div>
  </form>
</section>

<?php shell_close(); ?>
