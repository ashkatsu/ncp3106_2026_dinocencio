<?php
/* Security helpers: UID normalisation, activation codes, throttling, audit log. Included by config.php. */

/* ---------- RFID UID ----------
   The reader is not chosen yet, so the UID format is NOT assumed. A UID is stored as the reader prints it, upper-cased,
   without separators (":", "-", spaces). 4 to 32 letters/digits. Existing 10-digit values stay valid.
   Decimal and hex are never converted into each other: the firmware must send the same text the admin registered. */
function normalize_uid($v) {
  $v = strtoupper(preg_replace('/[\s:\-]/', '', (string)$v));
  return preg_match('/^[0-9A-Z]{4,32}$/', $v) ? $v : null;
}

/* ---------- activation codes ----------
   12 characters from a 31-letter alphabet without look-alikes (about 59 bits), shown as XXXX-XXXX-XXXX.
   Only the SHA-256 of the normalised code is stored. The plain code is shown once to the admin who issued it. */
const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
function normalize_code($v) { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v)); }
function hash_code($normalized) { return hash('sha256', $normalized); }
function make_code() {
  $c = ''; $n = strlen(CODE_ALPHABET);
  for ($i = 0; $i < 12; $i++) $c .= CODE_ALPHABET[random_int(0, $n - 1)];
  return $c;
}
function pretty_code($c) { return implode('-', str_split($c, 4)); }
function code_days() { return max(1, min(30, (int)env_val('ACTIVATION_CODE_DAYS', '7'))); }

/* Issue a fresh code for a card that has no account yet. Older unused codes for that card are revoked.
   Returns the plain code (show it once, never store or log it). */
function issue_code($pdo, $cardUid, $role, $createdBy) {
  $pdo->prepare('UPDATE activation_codes SET revoked_at = NOW() WHERE card_uid = ? AND used_at IS NULL AND revoked_at IS NULL')->execute([$cardUid]);
  $code = make_code();
  $pdo->prepare('INSERT INTO activation_codes (code_hash, card_uid, role, created_by, expires_at) VALUES (?,?,?,?, DATE_ADD(NOW(), INTERVAL ? DAY))')
      ->execute([hash_code($code), $cardUid, $role, $createdBy, code_days()]);
  return $code;
}

/* ---------- throttling ----------
   Bucket names never contain raw emails or UIDs (they are hashed by the caller). The client address is REMOTE_ADDR only:
   X-Forwarded-For is client-controlled and is deliberately ignored. */
function client_ip() { return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45); }
function throttle_count($pdo, $bucket, $windowSec) {
  $s = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE bucket = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)');
  $s->execute([$bucket, (int)$windowSec]);
  return (int)$s->fetchColumn();
}
function throttle_hit($pdo, $bucket) {
  $pdo->prepare('INSERT INTO login_attempts (bucket) VALUES (?)')->execute([$bucket]);
  if (random_int(1, 50) === 1) $pdo->exec('DELETE FROM login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
}
function throttle_clear($pdo, $bucket) { $pdo->prepare('DELETE FROM login_attempts WHERE bucket = ?')->execute([$bucket]); }

/* ---------- audit log ----------
   $detail must never contain passwords, activation codes, hashes, keys or other secrets.
   audit_tx(): for CRITICAL administrative operations. Call it INSIDE the same database transaction as the change. It throws
     on failure, so the change and its audit row are committed together or not at all (the audit_log table is append-only).
   audit():    best-effort, for events that must not fail because of the audit (for example a registration that already committed).
   Actor: the logged-in user by default. Pass $actorLabel (for example 'system', 'cli') without $actorId to record no user. */
function audit_write($action, $targetType, $targetId, $detail, $actorId, $actorLabel) {
  global $pdo;
  if ($actorId === null && $actorLabel === null && !empty($_SESSION['uid'])) $actorId = (int)$_SESSION['uid'];
  if ($actorLabel === null) $actorLabel = PHP_SAPI === 'cli' ? 'cli' : (($_SESSION['role'] ?? '') ?: 'anonymous');
  $pdo->prepare('INSERT INTO audit_log (actor_user_id, actor_label, action, target_type, target_id, detail, ip) VALUES (?,?,?,?,?,?,?)')
      ->execute([$actorId, substr($actorLabel, 0, 100), substr($action, 0, 60), substr($targetType, 0, 30), substr((string)$targetId, 0, 64), $detail ? json_encode($detail) : null, client_ip()]);
}
function audit_tx($action, $targetType = '', $targetId = '', $detail = [], $actorId = null, $actorLabel = null) {
  global $pdo;
  if (!$pdo->inTransaction()) throw new LogicException('audit_tx() must run inside the transaction of the change it records');
  audit_write($action, $targetType, $targetId, $detail, $actorId, $actorLabel);
}
function audit($action, $targetType = '', $targetId = '', $detail = [], $actorId = null, $actorLabel = null) {
  try { audit_write($action, $targetType, $targetId, $detail, $actorId, $actorLabel); }
  catch (Throwable $e) { error_log('segbin: audit write failed: ' . get_class($e)); }
}
