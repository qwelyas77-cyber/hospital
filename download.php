<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_auth();

$resultId = (int)($_GET['result_id'] ?? 0);
if ($resultId < 1) {
  http_response_code(400);
  die('معرّف مرفق غير صالح');
}

$stmt = db()->prepare(
  'SELECT lr.*, lo.patient_id
   FROM lab_results lr
   JOIN lab_orders lo ON lo.id = lr.lab_order_id
   WHERE lr.id = ? LIMIT 1'
);
$stmt->execute([$resultId]);
$row = $stmt->fetch();

if (!$row || empty($row['attachment_stored_name'])) {
  http_response_code(404);
  die('الملف غير موجود');
}

// منع IDOR والتحقق الصارم من الصلاحية
$role = active_role();
$allowed = in_array($role, ['admin', 'doctor', 'nurse', 'lab_tech'], true)
  || ($role === 'patient' && current_patient_id() === (int)$row['patient_id']);

if (!$allowed) {
  http_response_code(403);
  audit_log('download', 'lab_result', $resultId, 'محاولة وصول غير مصرح بها لملف طبي');
  die('غير مصرح بالوصول إلى هذا الملف الطبي');
}

$safeFile = basename((string)$row['attachment_stored_name']);
$fullPath = HMS_UPLOAD_DIR . DIRECTORY_SEPARATOR . $safeFile;
if (!is_file($fullPath)) {
  http_response_code(404);
  die('تعذر العثور على الملف في التخزين الآمن');
}

audit_log('download', 'lab_result', $resultId, 'تحميل/عرض مرفق فحص طبي');

$mime = (string)($row['attachment_mime'] ?: 'application/octet-stream');
$origName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($row['attachment_original_name'] ?: $safeFile));
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: inline; filename="' . $origName . '"');
header('X-Content-Type-Options: nosniff');
readfile($fullPath);
exit;
