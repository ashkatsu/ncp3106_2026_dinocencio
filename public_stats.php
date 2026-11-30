<?php
/* Read-only numbers for the public home page. No RFID, no emails, no full names: first names only. */
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$one = fn($sql) => (int)$pdo->query($sql)->fetchColumn();

/* accepted items per bin */
$cats = ['bio' => 0, 'non' => 0, 'rec' => 0];
foreach (rows($pdo, "SELECT actual a, COUNT(*) n FROM deposits WHERE status = 'accepted' GROUP BY actual") as $r)
  if (isset($cats[$r['a']])) $cats[$r['a']] = (int)$r['n'];

/* last 7 days */
$from = date('Y-m-d 00:00:00', strtotime('-6 days'));
$got = [];
foreach (rows($pdo, "SELECT DATE(created_at) d, COUNT(*) n FROM deposits WHERE status = 'accepted' AND created_at >= ? GROUP BY DATE(created_at)", [$from]) as $r) $got[$r['d']] = (int)$r['n'];
$week = [];
for ($i = 6; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $week[] = ['label' => date('D', strtotime($d)), 'n' => $got[$d] ?? 0, 'today' => $i === 0]; }

/* which bins are full right now */
$full = ['bio' => false, 'non' => false, 'rec' => false];
foreach (rows($pdo, "SELECT DISTINCT bin FROM alerts WHERE status = 'open'") as $r) if (isset($full[$r['bin']])) $full[$r['bin']] = true;

/* leaderboard: first name + points earned in total, top 5 */
$board = [];
foreach (rows($pdo, "SELECT u.full_name, COALESCE(SUM(d.points), 0) pts, COALESCE(SUM(d.status = 'accepted'), 0) items
  FROM users u LEFT JOIN deposits d ON d.user_id = u.id WHERE u.role = 'student' AND u.status = 'active'
  GROUP BY u.id, u.full_name ORDER BY pts DESC, u.full_name LIMIT 5") as $r)
  $board[] = ['name' => explode(' ', trim($r['full_name']))[0], 'pts' => (int)$r['pts'], 'items' => (int)$r['items']];

/* recent activity, first names only */
$recent = [];
foreach (rows($pdo, "SELECT u.full_name, d.item, d.status, d.created_at FROM deposits d JOIN users u ON u.id = d.user_id ORDER BY d.id DESC LIMIT 8") as $r)
  $recent[] = ['name' => explode(' ', trim($r['full_name']))[0], 'item' => $r['item'], 'status' => $r['status'], 'at' => fmt_time($r['created_at'])];

echo json_encode([
  'ok' => true,
  'totals' => [
    'items' => array_sum($cats),
    'students' => $one("SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'active'"),
    'points' => $one("SELECT COALESCE(SUM(points), 0) FROM deposits"),
    'full' => count(array_filter($full)),
  ],
  'cats' => $cats, 'week' => $week, 'full' => $full, 'board' => $board, 'recent' => $recent,
]);
