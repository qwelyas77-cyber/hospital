<?php
declare(strict_types=1);

if (!defined('HMS_ROOT')) {
  define('HMS_ROOT', dirname(__DIR__));
}
if (!defined('HMS_UPLOAD_DIR')) {
  define('HMS_UPLOAD_DIR', HMS_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads');
}

// إعدادات الاتصال بقاعدة البيانات (PDO + Prepared Statements)
const DB_HOST = '127.0.0.1';
const DB_NAME = 'hospital';
const DB_USER = 'root';
const DB_PASS = '';
const SESSION_TIMEOUT = 7200; // ساعتان

// تشديد إعدادات الجلسة
if (session_status() === PHP_SESSION_NONE) {
  $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'secure'   => $isHttps,
    'samesite' => 'Lax',
  ]);
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');
  session_start();
}

// ترويسات أمنية أساسية
if (!headers_sent()) {
  header('X-Content-Type-Options: nosniff');
  header('X-Frame-Options: SAMEORIGIN');
  header('Referrer-Policy: strict-origin-when-cross-origin');
}

function db(): PDO
{
  static $pdo = null;
  if ($pdo instanceof PDO) {
    return $pdo;
  }
  $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
  $pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
  ]);
  return $pdo;
}

function e(mixed $value): string
{
  return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
  if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf'];
}

function csrf_field(): string
{
  return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = $_POST['csrf'] ?? '';
    $expected = $_SESSION['csrf'] ?? '';
    if (!is_string($submitted) || !is_string($expected) || $expected === '' || !hash_equals($expected, $submitted)) {
      http_response_code(403);
      die('<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>خطأ أمني</title></head><body style="font-family:sans-serif;padding:2rem;text-align:center"><h2>انتهت صلاحية الجلسة أو الطلب غير صالح (CSRF)</h2><p><a href="login.php">العودة لتسجيل الدخول</a></p></body></html>');
    }
  }
}

function redirect(string $url): never
{
  header('Location: ' . $url);
  exit;
}

function flash(string $type, string $message): void
{
  $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function pop_flashes(): array
{
  $items = $_SESSION['flash'] ?? [];
  unset($_SESSION['flash']);
  return is_array($items) ? $items : [];
}

function has_schema(): bool
{
  try {
    $stmt = db()->query("SHOW TABLES LIKE 'roles'");
    return (bool)$stmt->fetchColumn();
  } catch (Throwable) {
    return false;
  }
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
