<?php
declare(strict_types=1);

const ROLE_LABELS = [
  'admin'        => 'مدير النظام',
  'receptionist' => 'موظف الاستقبال',
  'doctor'       => 'طبيب',
  'nurse'        => 'ممرض',
  'lab_tech'     => 'فني المختبر والأشعة',
  'pharmacist'   => 'صيدلي',
  'accountant'   => 'محاسب / فوترة وتأمين',
  'patient'      => 'مريض',
];

function current_user(): ?array
{
  if (empty($_SESSION['user_id'])) {
    return null;
  }
  return [
    'id'                   => (int)$_SESSION['user_id'],
    'username'             => (string)($_SESSION['username'] ?? ''),
    'full_name'            => (string)($_SESSION['full_name'] ?? ''),
    'active_role'          => (string)($_SESSION['active_role'] ?? ''),
    'roles'                => $_SESSION['roles'] ?? [],
    'must_change_password' => !empty($_SESSION['must_change_password']),
  ];
}

function active_role(): string
{
  return (string)($_SESSION['active_role'] ?? '');
}

function is_logged_in(): bool
{
  return !empty($_SESSION['user_id']);
}

function audit_log(string $action, string $entityType, ?int $entityId = null, string $details = ''): void
{
  try {
    $stmt = db()->prepare(
      'INSERT INTO audit_logs (user_id, active_role, action, entity_type, entity_id, details, ip_address, user_agent)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $userId = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $role   = $_SESSION['active_role'] ?? null;
    $ip     = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua     = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $stmt->execute([$userId, $role, $action, $entityType, $entityId, $details ?: null, $ip ?: null, $ua ?: null]);
  } catch (Throwable) {
    // لا نُعطّل العملية الرئيسية إذا تعذر التسجيل
  }
}

function notify_user(int $userId, string $title, string $message, ?string $link = null): void
{
  try {
    $stmt = db()->prepare(
      'INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$userId, mb_substr($title, 0, 140), mb_substr($message, 0, 500), $link]);
  } catch (Throwable) {
    // تجاهل صامت
  }
}

function unread_notifications_count(): int
{
  if (!is_logged_in()) return 0;
  try {
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([(int)$_SESSION['user_id']]);
    return (int)$stmt->fetchColumn();
  } catch (Throwable) {
    return 0;
  }
}

function load_role_permissions(string $roleCode): array
{
  static $cache = [];
  if (isset($cache[$roleCode])) {
    return $cache[$roleCode];
  }
  $stmt = db()->prepare(
    'SELECT p.code
     FROM permissions p
     JOIN role_permissions rp ON rp.permission_id = p.id
     JOIN roles r ON r.id = rp.role_id
     WHERE r.code = ?'
  );
  $stmt->execute([$roleCode]);
  $cache[$roleCode] = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
  return $cache[$roleCode];
}

function has_perm(string $permission): bool
{
  $role = active_role();
  if ($role === '') return false;
  if ($role === 'admin') return true;
  return in_array($permission, load_role_permissions($role), true);
}

function has_role(string ...$roles): bool
{
  return in_array(active_role(), $roles, true);
}

function require_auth(bool $allowPasswordChangePage = false): void
{
  if (!is_logged_in()) {
    redirect('login.php');
  }
  if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity'] > SESSION_TIMEOUT)) {
    audit_log('logout', 'session', (int)$_SESSION['user_id'], 'انتهاء الجلسة تلقائياً بسبب الخمول');
    $_SESSION = [];
    session_destroy();
    redirect('login.php?timeout=1');
  }
  $_SESSION['last_activity'] = time();

  if (!$allowPasswordChangePage && !empty($_SESSION['must_change_password'])) {
    redirect('change_password.php');
  }
}

function require_perm(string $permission): void
{
  require_auth();
  if (!has_perm($permission)) {
    http_response_code(403);
    render_header('غير مصرح', 'index.php');
    echo '<div class="hms-card p-8 text-center max-w-lg mx-auto mt-10">';
    echo '<div class="w-12 h-12 rounded-xl bg-rose-50 text-rose-700 flex items-center justify-center mx-auto mb-4">' . icon('shield-alert', 'w-6 h-6') . '</div>';
    echo '<h2 class="text-lg font-semibold text-slate-900 mb-2">لا تملك صلاحية للوصول إلى هذه الصفحة</h2>';
    echo '<p class="text-sm text-slate-600 mb-5">الدور النشط حالياً: <span class="font-medium text-slate-800">' . e(ROLE_LABELS[active_role()] ?? active_role()) . '</span></p>';
    echo '<a href="index.php" class="hms-btn hms-btn-primary">العودة للرئيسية</a></div>';
    render_footer();
    exit;
  }
}

function require_staff(): void
{
  require_auth();
  if (active_role() === 'patient') {
    redirect('patient_portal.php');
  }
}

function current_doctor_id(): ?int
{
  if (!is_logged_in()) return null;
  static $doctorId = false;
  if ($doctorId !== false) return $doctorId;
  $stmt = db()->prepare('SELECT id FROM doctors WHERE user_id = ? LIMIT 1');
  $stmt->execute([(int)$_SESSION['user_id']]);
  $val = $stmt->fetchColumn();
  $doctorId = $val !== false ? (int)$val : null;
  return $doctorId;
}

function current_patient_id(): ?int
{
  if (!is_logged_in()) return null;
  static $patientId = false;
  if ($patientId !== false) return $patientId;
  $stmt = db()->prepare('SELECT id FROM patients WHERE user_id = ? LIMIT 1');
  $stmt->execute([(int)$_SESSION['user_id']]);
  $val = $stmt->fetchColumn();
  $patientId = $val !== false ? (int)$val : null;
  return $patientId;
}

function complete_user_login(array $userRow): void
{
  $stmt = db()->prepare(
    'SELECT r.code, r.name_ar
     FROM user_roles ur
     JOIN roles r ON r.id = ur.role_id
     WHERE ur.user_id = ?
     ORDER BY r.id ASC'
  );
  $stmt->execute([(int)$userRow['id']]);
  $roles = $stmt->fetchAll();

  session_regenerate_id(true);
  $_SESSION['user_id']              = (int)$userRow['id'];
  $_SESSION['username']             = (string)$userRow['username'];
  $_SESSION['full_name']            = (string)$userRow['full_name'];
  $_SESSION['roles']                = $roles;
  $_SESSION['active_role']          = $roles[0]['code'] ?? '';
  $_SESSION['must_change_password'] = (int)$userRow['must_change_password'] === 1;
  $_SESSION['last_activity']        = time();
  $_SESSION['csrf']                 = bin2hex(random_bytes(32));

  $upd = db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
  $upd->execute([(int)$userRow['id']]);

  audit_log('login', 'user', (int)$userRow['id'], 'تسجيل دخول ناجح');
}

function can_view_patient(int $patientId): bool
{
  $role = active_role();
  if (in_array($role, ['admin', 'receptionist', 'doctor', 'nurse', 'lab_tech', 'pharmacist', 'accountant'], true)) {
    return true;
  }
  if ($role === 'patient') {
    return current_patient_id() === $patientId;
  }
  return false;
}
