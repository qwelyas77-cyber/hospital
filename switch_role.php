<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_auth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  redirect('index.php');
}
verify_csrf();

$requested = (string)($_POST['role'] ?? '');
$userRoles = array_column($_SESSION['roles'] ?? [], 'code');

if (!in_array($requested, $userRoles, true)) {
  flash('error', 'الدور المطلوب غير مسند إلى حسابك.');
  redirect('index.php');
}

$prev = active_role();
$_SESSION['active_role'] = $requested;
session_regenerate_id(true);
audit_log('role_switch', 'user', (int)$_SESSION['user_id'], "تبديل الدور النشط من {$prev} إلى {$requested}");
flash('success', 'تم التبديل إلى دور: ' . (ROLE_LABELS[$requested] ?? $requested));
redirect($requested === 'patient' ? 'patient_portal.php' : 'index.php');
