<?php
/* Administrator: read-only audit history (append-only table; never contains passwords, codes or keys). */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();

$fa = preg_replace('/[^a-z_]/', '', (string)($_GET['a'] ?? ''));
$actions = array_column(rows($pdo, 'SELECT DISTINCT action FROM audit_log ORDER BY action'), 'action');
$p = []; $sql = 'SELECT l.*, u.full_name FROM audit_log l LEFT JOIN users u ON u.id = l.actor_user_id';
if ($fa !== '') { $sql .= ' WHERE l.action = ?'; $p[] = $fa; }
$log = rows($pdo, $sql . ' ORDER BY l.id DESC LIMIT 400', $p);

shell_open([
  'title' => 'Audit history', 'user' => $_SESSION['name'] ?? 'Admin', 'role' => 'admin',
  'nav' => [
    ['link', 'Dashboard', 'home', 'admin.php'],
    ['log', 'Audit history', 'book'],
    ['link', 'Points and penalties', 'chart', 'points.php'],
    ['link', 'Rewards and stock', 'gift', 'rewards.php'],
  ],
]);
?>
<section class="view v-full" id="v-log" data-title="Audit history" data-sub="Who did what and when. Entries cannot be edited or deleted.">
  <div class="card">
    <h3>Events <small><?= count($log) ?> shown</small></h3>
    <form class="toolbar" method="get" action="audit.php">
      <select class="sel" name="a" onchange="this.form.submit()" aria-label="Filter by action"><option value="">All actions</option>
        <?php foreach ($actions as $a): ?><option <?= $fa === $a ? 'selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?></select>
    </form>
    <?php if ($log): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>#</th><th>Time</th><th>Action</th><th>Target</th><th>By</th><th>Details</th></tr></thead>
      <tbody>
      <?php foreach ($log as $l): ?>
        <tr><td><?= (int)$l['id'] ?></td><td><?= h(fmt_time($l['created_at'])) ?></td><td><?= h($l['action']) ?></td><td><?= h($l['target_type'] . ' ' . $l['target_id']) ?></td>
          <td><?= h($l['full_name'] ?? $l['actor_label']) ?></td><td><small><?= h((string)$l['detail']) ?></small></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No events.</p><?php endif; ?>
  </div>
</section>
<?php shell_close(); ?>
