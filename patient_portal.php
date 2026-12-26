<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_auth();
$patientId = current_patient_id();
if (!$patientId) {
  render_header('بوابة المريض', 'patient_portal.php');
  echo '<div class="hms-card p-8 text-center text-sm text-slate-600 max-w-lg mx-auto mt-10">لم يتم ربط هذا الحساب بملف طبي (MRN) بعد. يرجى مراجعة موظف الاستقبال.</div>';
  render_footer();
  exit;
}

$pdo = db();
$patStmt = $pdo->prepare('SELECT * FROM patients WHERE id=? LIMIT 1');
$patStmt->execute([$patientId]);
$pat = $patStmt->fetch();

audit_log('view', 'patient_portal', $patientId, 'دخول المريض إلى بوابته الصحية');

$appts = $pdo->prepare('SELECT a.*, d.full_name doctor_name, d.specialty FROM appointments a JOIN doctors d ON d.id=a.doctor_id WHERE a.patient_id=? ORDER BY a.visit_at DESC LIMIT 10');
$appts->execute([$patientId]);
$appts = $appts->fetchAll();

$labs = $pdo->prepare('SELECT lo.*, lt.name test_name, lr.id result_id, lr.result_value, lr.interpretation, lr.attachment_original_name FROM lab_orders lo JOIN lab_tests_catalog lt ON lt.id=lo.test_id LEFT JOIN lab_results lr ON lr.lab_order_id=lo.id WHERE lo.patient_id=? ORDER BY lo.ordered_at DESC LIMIT 10');
$labs->execute([$patientId]);
$labs = $labs->fetchAll();

$rxs = $pdo->prepare('SELECT rx.rx_code, rx.status, rx.created_at, m.name med_name, pi.dosage, pi.frequency FROM prescriptions rx JOIN prescription_items pi ON pi.prescription_id=rx.id JOIN medicines m ON m.id=pi.medicine_id WHERE rx.patient_id=? ORDER BY rx.created_at DESC LIMIT 10');
$rxs->execute([$patientId]);
$rxs = $rxs->fetchAll();

$invoices = $pdo->prepare('SELECT * FROM invoices WHERE patient_id=? ORDER BY created_at DESC LIMIT 10');
$invoices->execute([$patientId]);
$invoices = $invoices->fetchAll();

render_header('بوابتي الصحية', 'patient_portal.php', 'مرحباً، ' . $pat['full_name'] . ' — رقم الملف الطبي: ' . $pat['mrn']);
?>

<section class="hms-card magic-grid-bg p-6 mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4 blur-fade">
  <div>
    <div class="font-mono-num text-xs text-teal-700 font-semibold mb-1"><?= e($pat['mrn']) ?></div>
    <h2 class="text-xl font-bold text-slate-900"><?= e($pat['full_name']) ?></h2>
    <p class="text-xs text-slate-600 mt-1">فصيلة الدم: <strong class="font-mono-num"><?= e($pat['blood_type']) ?></strong><?= $pat['allergies'] ? ' · الحساسية: <span class="text-rose-700 font-medium">' . e($pat['allergies']) . '</span>' : '' ?></p>
  </div>
  <div class="flex gap-2">
    <a href="notifications.php" class="hms-btn hms-btn-secondary hms-btn-sm"><?= icon('bell', 'w-4 h-4') ?> الإشعارات</a>
  </div>
</section>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
  <section class="hms-card overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold">مواعيدي</h3></div>
    <?php if (!$appts): ?><div class="p-6 text-center text-xs text-slate-500">لا توجد مواعيد مسجلة.</div><?php else: ?>
      <table class="hms-table">
        <thead><tr><th>الموعد</th><th>الطبيب</th><th>الحالة</th></tr></thead>
        <tbody>
          <?php foreach ($appts as $a): ?>
            <tr><td class="font-mono-num text-xs"><?= fmt_dt($a['visit_at']) ?></td><td><?= e($a['doctor_name']) ?><div class="text-[11px] text-slate-400"><?= e($a['specialty']) ?></div></td><td><?= badge((string)$a['status']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="hms-card overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold">نتائج المختبر والأشعة</h3></div>
    <?php if (!$labs): ?><div class="p-6 text-center text-xs text-slate-500">لا توجد فحوصات بعد.</div><?php else: ?>
      <table class="hms-table">
        <thead><tr><th>الفحص</th><th>النتيجة</th><th>المرفق</th></tr></thead>
        <tbody>
          <?php foreach ($labs as $lo): ?>
            <tr>
              <td class="font-medium text-xs"><?= e($lo['test_name']) ?></td>
              <td class="text-xs"><?= e($lo['result_value'] ?: 'قيد الإنجاز') ?> <?= $lo['interpretation'] ? badge((string)$lo['interpretation']) : '' ?></td>
              <td><?php if (!empty($lo['attachment_original_name']) && !empty($lo['result_id'])): ?><a href="download.php?result_id=<?= (int)$lo['result_id'] ?>" target="_blank" class="hms-btn hms-btn-secondary hms-btn-sm">تحميل</a><?php else: ?>—<?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="hms-card overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold">وصفاتي الطبية</h3></div>
    <?php if (!$rxs): ?><div class="p-6 text-center text-xs text-slate-500">لا توجد وصفات مسجلة.</div><?php else: ?>
      <table class="hms-table">
        <thead><tr><th>الدواء</th><th>الجرعة</th><th>الحالة</th></tr></thead>
        <tbody>
          <?php foreach ($rxs as $rx): ?>
            <tr><td class="font-medium text-xs"><?= e($rx['med_name']) ?></td><td class="text-xs text-slate-600"><?= e($rx['dosage']) ?> · <?= e($rx['frequency']) ?></td><td><?= badge((string)$rx['status']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="hms-card overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold">فواتيري وتغطية التأمين</h3></div>
    <?php if (!$invoices): ?><div class="p-6 text-center text-xs text-slate-500">لا توجد فواتير مسجلة.</div><?php else: ?>
      <table class="hms-table">
        <thead><tr><th>الفاتورة</th><th>التأمين</th><th>حصتي</th><th>الحالة</th></tr></thead>
        <tbody>
          <?php foreach ($invoices as $inv): ?>
            <tr><td class="font-mono-num text-xs"><?= e($inv['invoice_number']) ?></td><td class="font-mono-num text-xs text-teal-700"><?= money($inv['insurance_share']) ?></td><td class="font-mono-num text-xs font-semibold"><?= money($inv['patient_share']) ?></td><td><?= badge((string)$inv['status']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
</div>
<?php render_footer();
