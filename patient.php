<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('patients.view');
$pdo = db();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare(
  'SELECT p.*, u.username portal_username, u.must_change_password portal_must_change
   FROM patients p
   LEFT JOIN users u ON u.id = p.user_id
   WHERE p.id = ? LIMIT 1'
);
$stmt->execute([$id]);
$patient = $stmt->fetch();

if (!$patient) {
  flash('error', 'لم يتم العثور على ملف المريض.');
  redirect('patients.php');
}

// سجل تدقيق قراءة الملف الطبي الحساس
audit_log('view', 'patient_ehr', $id, "الاطلاع على الملف الطبي للمريض {$patient['mrn']}");

$oneTimeCreds = $_SESSION['one_time_creds'] ?? null;
if ($oneTimeCreds && ($oneTimeCreds['mrn'] ?? '') === $patient['mrn']) {
  unset($_SESSION['one_time_creds']);
} else {
  $oneTimeCreds = null;
}

// السجلات المرتبطة
$encounters = $pdo->prepare(
  'SELECT me.*, d.full_name doctor_name, mr.diagnosis, mr.is_signed, mr.id record_id
   FROM medical_encounters me
   JOIN doctors d ON d.id = me.doctor_id
   LEFT JOIN medical_records mr ON mr.encounter_id = me.id
   WHERE me.patient_id = ?
   ORDER BY me.started_at DESC LIMIT 20'
);
$encounters->execute([$id]);
$encounters = $encounters->fetchAll();

$admissions = $pdo->prepare(
  'SELECT a.*, b.bed_code, r.room_number, d.full_name doctor_name
   FROM admissions a
   JOIN doctors d ON d.id = a.doctor_id
   LEFT JOIN beds b ON b.id = a.current_bed_id
   LEFT JOIN rooms r ON r.id = b.room_id
   WHERE a.patient_id = ? ORDER BY a.admitted_at DESC LIMIT 10'
);
$admissions->execute([$id]);
$admissions = $admissions->fetchAll();

$labs = $pdo->prepare(
  'SELECT lo.*, lt.name test_name, lt.category, lr.id result_id, lr.result_value, lr.interpretation, lr.attachment_original_name
   FROM lab_orders lo
   JOIN lab_tests_catalog lt ON lt.id = lo.test_id
   LEFT JOIN lab_results lr ON lr.lab_order_id = lo.id
   WHERE lo.patient_id = ? ORDER BY lo.ordered_at DESC LIMIT 15'
);
$labs->execute([$id]);
$labs = $labs->fetchAll();

$rxs = $pdo->prepare(
  'SELECT rx.*, d.full_name doctor_name
   FROM prescriptions rx JOIN doctors d ON d.id = rx.doctor_id
   WHERE rx.patient_id = ? ORDER BY rx.created_at DESC LIMIT 10'
);
$rxs->execute([$id]);
$rxs = $rxs->fetchAll();

$surgeries = $pdo->prepare(
  'SELECT s.*, st.name surgery_name, o.code or_code, d.full_name doctor_name
   FROM surgeries s
   JOIN surgery_types st ON st.id = s.surgery_type_id
   JOIN operating_rooms o ON o.id = s.operating_room_id
   JOIN doctors d ON d.id = s.lead_doctor_id
   WHERE s.patient_id = ? ORDER BY s.scheduled_at DESC LIMIT 10'
);
$surgeries->execute([$id]);
$surgeries = $surgeries->fetchAll();

$policies = $pdo->prepare(
  'SELECT pi.*, ic.name company_name
   FROM patient_insurance pi
   JOIN insurance_companies ic ON ic.id = pi.insurance_company_id
   WHERE pi.patient_id = ? ORDER BY pi.is_active DESC, pi.expires_at DESC'
);
$policies->execute([$id]);
$policies = $policies->fetchAll();

$invoices = $pdo->prepare('SELECT * FROM invoices WHERE patient_id = ? ORDER BY created_at DESC LIMIT 10');
$invoices->execute([$id]);
$invoices = $invoices->fetchAll();

render_header('الملف الطبي: ' . $patient['full_name'], 'patients.php', 'رقم الملف الطبي (MRN): ' . $patient['mrn']);
?>

<?php if ($oneTimeCreds): ?>
  <div class="mb-5 p-5 rounded-2xl bg-emerald-50 border border-emerald-300 text-emerald-950 blur-fade">
    <div class="flex items-start justify-between gap-4">
      <div>
        <h3 class="font-bold text-sm mb-1 flex items-center gap-2"><?= icon('key', 'w-4 h-4') ?> بيانات الدخول المؤقتة لبوابة المريض (تُعرض مرة واحدة فقط)</h3>
        <p class="text-xs text-emerald-800 mb-3">سلّم هذه البيانات للمريض. سيُلزم بتغيير كلمة المرور فور أول تسجيل دخول.</p>
        <div class="flex flex-wrap gap-3 text-sm">
          <div class="bg-white border border-emerald-200 rounded-lg px-3 py-1.5">المستخدم: <strong class="font-mono-num"><?= e($oneTimeCreds['username']) ?></strong></div>
          <div class="bg-white border border-emerald-200 rounded-lg px-3 py-1.5">كلمة المرور المؤقتة: <strong class="font-mono-num"><?= e($oneTimeCreds['temp_pass']) ?></strong></div>
        </div>
      </div>
      <button type="button" onclick="window.print()" class="hms-btn hms-btn-secondary hms-btn-sm no-print"><?= icon('printer', 'w-4 h-4') ?> طباعة</button>
    </div>
  </div>
<?php endif; ?>

<?php if (!empty($patient['allergies'])): ?>
  <div class="mb-5 px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-900 text-sm flex items-center gap-2.5 blur-fade">
    <?= icon('alert-triangle', 'w-4 h-4 text-rose-600') ?>
    <span><strong>تنبيه حساسية:</strong> <?= e($patient['allergies']) ?></span>
  </div>
<?php endif; ?>

<div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
  <!-- Right Profile Card -->
  <aside class="lg:col-span-4 space-y-5 blur-fade">
    <div class="hms-card p-5 space-y-4">
      <div class="flex items-center gap-3">
        <div class="w-12 h-12 rounded-2xl bg-teal-100 text-teal-800 font-bold text-lg flex items-center justify-center">
          <?= e(mb_substr($patient['full_name'], 0, 1, 'UTF-8')) ?>
        </div>
        <div>
          <h2 class="font-bold text-slate-900"><?= e($patient['full_name']) ?></h2>
          <div class="font-mono-num text-xs text-teal-700 font-medium"><?= e($patient['mrn']) ?></div>
        </div>
      </div>

      <dl class="grid grid-cols-2 gap-y-2.5 gap-x-3 text-xs border-t border-slate-100 pt-4">
        <dt class="text-slate-500">العمر / الجنس</dt><dd class="font-medium text-slate-900"><?= e(age_from_dob($patient['birth_date'])) ?> · <?= $patient['gender'] === 'female' ? 'أنثى' : 'ذكر' ?></dd>
        <dt class="text-slate-500">فصيلة الدم</dt><dd class="font-mono-num font-semibold text-rose-700"><?= e($patient['blood_type'] === 'unknown' ? 'غير محددة' : $patient['blood_type']) ?></dd>
        <dt class="text-slate-500">الجوال</dt><dd class="font-mono-num text-slate-900"><?= e($patient['phone'] ?: '—') ?></dd>
        <dt class="text-slate-500">الهوية</dt><dd class="font-mono-num text-slate-900"><?= e($patient['national_id'] ?: '—') ?></dd>
        <dt class="text-slate-500">أمراض مزمنة</dt><dd class="text-slate-900"><?= e($patient['chronic_conditions'] ?: 'لا يوجد') ?></dd>
        <dt class="text-slate-500">الطوارئ</dt><dd class="text-slate-900"><?= e($patient['emergency_contact'] ?: '—') ?></dd>
      </dl>

      <?php if (has_perm('appointments.manage')): ?>
        <a href="appointments.php?new=1&patient_id=<?= $id ?>" class="hms-btn hms-btn-primary magic-shimmer-btn w-full hms-btn-sm"><?= icon('calendar', 'w-4 h-4') ?> حجز موعد جديد</a>
      <?php endif; ?>
    </div>

    <!-- Patient Portal Activation Box (Receptionist-controlled rule) -->
    <div class="hms-card p-5 space-y-3">
      <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2"><?= icon('key', 'w-4 h-4 text-teal-700') ?> بوابة المريض</h3>
      <?php if (!empty($patient['portal_username'])): ?>
        <div class="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-xs text-emerald-900 space-y-1">
          <div>الحالة: <strong>مفعّلة</strong></div>
          <div>اسم المستخدم: <strong class="font-mono-num"><?= e($patient['portal_username']) ?></strong></div>
          <div>تغيير كلمة المرور عند الدخول: <?= (int)$patient['portal_must_change'] === 1 ? 'مطلوب' : 'مكتمل' ?></div>
        </div>
      <?php elseif (has_perm('patients.manage')): ?>
        <p class="text-xs text-slate-500">يتم التفعيل حصراً عبر الاستقبال بتوليد كلمة مرور مؤقتة وإلزام المريض بتغييرها عند أول دخول.</p>
        <form method="post" action="patients.php" class="space-y-2.5">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="activate_portal">
          <input type="hidden" name="patient_id" value="<?= $id ?>">
          <input name="username" class="hms-input font-mono-num text-xs" placeholder="اسم مستخدم مقترح (pat_...)" value="pat_<?= $id ?>" required>
          <button type="submit" class="hms-btn hms-btn-secondary w-full hms-btn-sm">تفعيل حساب البوابة</button>
        </form>
      <?php else: ?>
        <p class="text-xs text-slate-500">غير مفعّلة بعد (يتم التفعيل عبر الاستقبال).</p>
      <?php endif; ?>
    </div>

    <!-- Insurance Policies -->
    <div class="hms-card p-5 space-y-3">
      <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2"><?= icon('shield', 'w-4 h-4 text-teal-700') ?> التأمين الطبي</h3>
      <?php if (!$policies): ?>
        <p class="text-xs text-slate-500">لا توجد وثيقة تأمين مسجلة.</p>
      <?php else: foreach ($policies as $pol): ?>
        <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70 text-xs space-y-1">
          <div class="font-semibold text-slate-900"><?= e($pol['company_name']) ?></div>
          <div class="font-mono-num text-slate-600">بوليصة: <?= e($pol['policy_number']) ?></div>
          <div class="flex justify-between items-center pt-1">
            <span class="text-slate-500">انتهاء: <?= fmt_date($pol['expires_at']) ?></span>
            <?= badge(strtotime($pol['expires_at']) >= strtotime('today') ? 'active' : 'cancelled', strtotime($pol['expires_at']) >= strtotime('today') ? 'سارية' : 'منتهية') ?>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </aside>

  <!-- Left Clinical Timeline -->
  <div class="lg:col-span-8 space-y-5 blur-fade" style="--bf-delay:70ms">
    <!-- Medical Encounters -->
    <section class="hms-card overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
        <h3 class="text-sm font-semibold text-slate-900">الزيارات والتشخيصات (EHR)</h3>
        <span class="text-xs text-slate-500 font-mono-num"><?= count($encounters) ?></span>
      </div>
      <?php if (!$encounters): ?>
        <div class="p-6 text-center text-xs text-slate-500">لا توجد زيارات طبية مسجلة بعد.</div>
      <?php else: ?>
        <div class="hms-table-wrap">
          <table class="hms-table">
            <thead><tr><th>الرمز</th><th>التاريخ</th><th>الطبيب</th><th>التشخيص</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($encounters as $enc): ?>
                <tr>
                  <td class="font-mono-num text-xs"><?= e($enc['encounter_code']) ?></td>
                  <td class="font-mono-num text-xs text-slate-600"><?= fmt_dt($enc['started_at']) ?></td>
                  <td><?= e($enc['doctor_name']) ?></td>
                  <td class="text-xs text-slate-700 max-w-[200px] truncate"><?= e($enc['diagnosis'] ?: 'لم يُسجّل بعد') ?></td>
                  <td><?= (int)$enc['is_signed'] === 1 ? badge('completed', 'معتمد ومقفل') : badge((string)$enc['status']) ?></td>
                  <td><a href="encounter.php?id=<?= (int)$enc['id'] ?>" class="hms-btn hms-btn-secondary hms-btn-sm">فتح</a></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Lab & Radiology -->
    <section class="hms-card overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
        <h3 class="text-sm font-semibold text-slate-900">المختبر والأشعة</h3>
        <span class="text-xs text-slate-500 font-mono-num"><?= count($labs) ?></span>
      </div>
      <?php if (!$labs): ?>
        <div class="p-6 text-center text-xs text-slate-500">لا توجد فحوصات أو أشعة.</div>
      <?php else: ?>
        <div class="hms-table-wrap">
          <table class="hms-table">
            <thead><tr><th>الفحص</th><th>النوع</th><th>النتيجة</th><th>الحالة</th><th>المرفق</th></tr></thead>
            <tbody>
              <?php foreach ($labs as $lo): ?>
                <tr>
                  <td class="font-medium"><?= e($lo['test_name']) ?></td>
                  <td class="text-xs text-slate-500"><?= $lo['category'] === 'radiology' ? 'أشعة' : 'تحليل' ?></td>
                  <td class="text-xs"><?= e($lo['result_value'] ?: '—') ?> <?= $lo['interpretation'] ? badge((string)$lo['interpretation']) : '' ?></td>
                  <td><?= badge((string)$lo['status']) ?></td>
                  <td>
                    <?php if (!empty($lo['attachment_original_name']) && !empty($lo['result_id'])): ?>
                      <a href="download.php?result_id=<?= (int)$lo['result_id'] ?>" class="hms-btn hms-btn-secondary hms-btn-sm" target="_blank"><?= icon('download', 'w-3.5 h-3.5') ?> عرض</a>
                    <?php else: ?>
                      <span class="text-xs text-slate-400">—</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Admissions, Surgeries & Prescriptions Compact Grid -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
      <section class="hms-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 mb-3">الرقود والأسرّة</h3>
        <?php if (!$admissions): ?><p class="text-xs text-slate-500">لا يوجد سجل تنويم.</p><?php else: ?>
          <div class="space-y-2">
            <?php foreach ($admissions as $a): ?>
              <div class="p-3 rounded-xl bg-slate-50 border border-slate-100 text-xs flex justify-between items-center">
                <div>
                  <div class="font-medium text-slate-900">غرفة <?= e($a['room_number'] ?: '—') ?> / سرير <?= e($a['bed_code'] ?: '—') ?></div>
                  <div class="text-slate-500 font-mono-num"><?= fmt_date($a['admitted_at']) ?></div>
                </div>
                <?= badge((string)$a['status']) ?>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <section class="hms-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 mb-3">العمليات الجراحية</h3>
        <?php if (!$surgeries): ?><p class="text-xs text-slate-500">لا توجد عمليات مسجلة.</p><?php else: ?>
          <div class="space-y-2">
            <?php foreach ($surgeries as $s): ?>
              <div class="p-3 rounded-xl bg-slate-50 border border-slate-100 text-xs flex justify-between items-center">
                <div>
                  <div class="font-medium text-slate-900"><?= e($s['surgery_name']) ?></div>
                  <div class="text-slate-500 font-mono-num"><?= fmt_dt($s['scheduled_at']) ?> · <?= e($s['or_code']) ?></div>
                </div>
                <?= badge((string)$s['status']) ?>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <!-- Invoices -->
    <section class="hms-card overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
        <h3 class="text-sm font-semibold text-slate-900">الفواتير</h3>
        <span class="text-xs text-slate-500 font-mono-num"><?= count($invoices) ?></span>
      </div>
      <?php if (!$invoices): ?>
        <div class="p-6 text-center text-xs text-slate-500">لا توجد فواتير مسجلة.</div>
      <?php else: ?>
        <div class="hms-table-wrap">
          <table class="hms-table">
            <thead><tr><th>رقم الفاتورة</th><th>الإجمالي</th><th>حصة التأمين</th><th>حصة المريض</th><th>المدفوع</th><th>الحالة</th></tr></thead>
            <tbody>
              <?php foreach ($invoices as $inv): ?>
                <tr>
                  <td class="font-mono-num text-xs"><?= e($inv['invoice_number']) ?></td>
                  <td class="font-mono-num text-xs"><?= money($inv['total_amount']) ?></td>
                  <td class="font-mono-num text-xs text-teal-700"><?= money($inv['insurance_share']) ?></td>
                  <td class="font-mono-num text-xs font-medium"><?= money($inv['patient_share']) ?></td>
                  <td class="font-mono-num text-xs text-emerald-700"><?= money($inv['paid_amount']) ?></td>
                  <td><?= badge((string)$inv['status']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>
<?php render_footer();
