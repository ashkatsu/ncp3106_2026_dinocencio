<?php
/* Reads settings. The real environment (docker-compose, Apache SetEnv) wins; otherwise the private ".env" file
   next to config.php is used, so XAMPP works without any Apache configuration. Values are never echoed anywhere. */

function env_file() {
  static $vars = null;
  if ($vars !== null) return $vars;
  $vars = [];
  $path = dirname(__DIR__) . '/.env';
  if (is_readable($path)) {
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
      $line = trim($line);
      if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
      [$k, $v] = explode('=', $line, 2);
      $vars[trim($k)] = trim(trim($v), "\"'");
    }
  }
  return $vars;
}

function env_val($key, $default = '') {
  $v = getenv($key);   /* real environment (docker-compose) wins over .env */
  if ($v === false || $v === '') $v = env_file()[$key] ?? false;
  return ($v === false || $v === null || $v === '') ? $default : $v;
}
