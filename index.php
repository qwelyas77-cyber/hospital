<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

if (!has_schema()) {
  redirect('install.php');
}
require_staff();

$pdo = db();
$scalar = fn(string $sql): int => (int)$pdo->query($sql)->fetchColumn();

$totalPatients  = $scalar('SELECT COUNT(*) FROM patients');
$todayAppts     = $scalar("SELECT COUNT(*) FROM appointments WHERE DATE(visit_at) = CURDATE()");
$activeAdm      = $scalar("SELECT COUNT(*) FROM admissions WHERE status = 'active'");
$availBeds      = $scalar("SELECT COUNT(*) FROM beds WHERE status = 'available'");
$totalBeds      = max(1, $scalar('SELECT COUNT(*) FROM beds'));
$pendingLabs    = $scalar("SELECT COUNT(*) FROM lab_orders WHERE status IN ('ordered','sample_collected','processing')");
$pendingRx      = $scalar("SELECT COUNT(*) FROM prescriptions WHERE status IN ('pending','partial')");
$todaySurg      = $scalar("SELECT COUNT(*) FROM surgeries WHERE DATE(scheduled_at) = CURDATE() AND status <> 'cancelled'");
$unpaidSum      = (float)$pdo->query("SELECT COALESCE(SUM(patient_share - paid_amount), 0) FROM invoices WHERE status IN ('unpaid','partial')")->fetchColumn();
$expiringSoon   = $scalar("SELECT COUNT(*) FROM medicine_batches WHERE quantity > 0 AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 60 DAY)");

$occupancyPct   = (int)round((($totalBeds - $availBeds) / $totalBeds) * 100);

$todaySchedule = $pdo->query(
  "SELECT a.id, a.visit_at, a.status, a.patient_id, p.full_name patient_name, p.mrn, d.full_name doctor_name
   FROM appointments a
   JOIN patients p ON p.id = a.patient_id
   JOIN doctors d ON d.id = a.doctor_id
   WHERE DATE(a.visit_at) = CURDATE()
   ORDER BY a.visit_at ASC LIMIT 8"
)->fetchAll();

$recentAlerts = $pdo->query(
  "SELECT m.name, mb.batch_number, mb.quantity, mb.expiry_date
   FROM medicine_batches mb
   JOIN medicines m ON m.id = mb.medicine_id
   WHERE mb.quantity > 0 AND (mb.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 60 DAY) OR mb.quantity <= m.reorder_level)
   ORDER BY mb.expiry_date ASC LIMIT 5"
)->fetchAll();

$activeSurgeries = $pdo->query(
  "SELECT s.surgery_code, s.scheduled_at, s.status, p.full_name patient_name, st.name surgery_name, o.code or_code
   FROM surgeries s
   JOIN patients p ON p.id = s.patient_id
   JOIN surgery_types st ON st.id = s.surgery_type_id
   JOIN operating_rooms o ON o.id = s.operating_room_id
   WHERE s.status IN ('scheduled','in_progress')
   ORDER BY s.scheduled_at ASC LIMIT 4"
)->fetchAll();

$roleName = ROLE_LABELS[active_role()] ?? active_role();
render_header('لوحة التحكم', 'index.php', 'مرحباً، ' . $_SESSION['full_name'] . ' — الدور النشط: ' . $roleName);
?>

<!-- Hero Greeting + Quick Actions -->
<section class="hms-card magic-grid-bg p-5 sm:p-6 mb-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4 blur-fade">
  <div class="space-y-1">
    <div class="inline-flex items-center gap-2 text-xs font-medium text-teal-800 bg-teal-50 border border-teal-200 px-2.5 py-0.5 rounded-full">
      <span class="magic-badge-dot bg-teal-600"></span>
      <span>تشغيل حي · <?= date('Y/m/d') ?></span>
    </div>
    <h2 class="text-xl font-bold text-slate-900">ملخص عمليات المستشفى اليوم</h2>
    <p class="text-sm text-slate-600">مراقبة موحدة للمرضى، المواعيد، إشغال الأسرّة، العمليات، المختبر، والمخزون.</p>
  </div>
  <div class="flex flex-wrap gap-2">
    <?php if (has_perm('appointments.manage')): ?>
      <a href="appointments.php?new=1" class="hms-btn hms-btn-primary magic-shimmer-btn"><?= icon('plus', 'w-4 h-4') ?> حجز موعد</a>
    <?php endif; ?>
    <?php if (has_perm('patients.manage')): ?>
      <a href="patients.php?new=1" class="hms-btn hms-btn-secondary"><?= icon('users', 'w-4 h-4') ?> مريض جديد</a>
    <?php endif; ?>
    <?php if (has_perm('wards.manage')): ?>
      <a href="wards.php" class="hms-btn hms-btn-secondary"><?= icon('bed', 'w-4 h-4') ?> إدارة الأسرّة</a>
    <?php endif; ?>
    <?php if (has_perm('reports.view')): ?>
      <a href="reports.php" class="hms-btn hms-btn-ghost"><?= icon('bar-chart', 'w-4 h-4') ?> التقارير</a>
    <?php endif; ?>
  </div>
</section>

<!-- Magic Bento KPI Grid -->
<section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
  <a href="patients.php" class="magic-card p-5 block no-underline blur-fade" style="--bf-delay:40ms">
    <div class="flex items-center justify-between mb-3">
      <span class="text-xs font-medium text-slate-500">إجمالي المرضى</span>
      <span class="w-9 h-9 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center"><?= icon('users', 'w-[18px] h-[18px]') ?></span>
    </div>
    <div class="text-3xl font-bold text-slate-900 tabular-nums" data-ticker="<?= $totalPatients ?>">0</div>
    <div class="text-xs text-slate-500 mt-1">سجلات MRN فعّالة</div>
  </a>

  <a href="appointments.php" class="magic-card p-5 block no-underline blur-fade" style="--bf-delay:80ms">
    <div class="flex items-center justify-between mb-3">
      <span class="text-xs font-medium text-slate-500">مواعيد اليوم</span>
      <span class="w-9 h-9 rounded-xl bg-sky-50 text-sky-700 flex items-center justify-center"><?= icon('calendar', 'w-[18px] h-[18px]') ?></span>
    </div>
    <div class="text-3xl font-bold text-slate-900 tabular-nums" data-ticker="<?= $todayAppts ?>">0</div>
    <div class="text-xs text-slate-500 mt-1">العمليات المجدولة اليوم: <strong class="tabular-nums"><?= $todaySurg ?></strong></div>
  </a>

  <a href="wards.php" class="magic-card p-5 block no-underline blur-fade" style="--bf-delay:120ms">
    <div class="flex items-center justify-between mb-3">
      <span class="text-xs font-medium text-slate-500">إشغال الأسرّة</span>
      <span class="w-9 h-9 rounded-xl bg-slate-100 text-slate-700 flex items-center justify-center"><?= icon('bed', 'w-[18px] h-[18px]') ?></span>
    </div>
    <div class="flex items-baseline gap-2">
      <span class="text-3xl font-bold text-slate-900 tabular-nums" data-ticker="<?= $occupancyPct ?>" data-suffix="%">0%</span>
      <span class="text-xs text-emerald-700 font-medium"><?= $availBeds ?> سرير متاح</span>
    </div>
    <div class="w-full h-1.5 bg-slate-100 rounded-full mt-2.5 overflow-hidden">
      <div class="h-full bg-teal-600 rounded-full" style="width: <?= $occupancyPct ?>%"></div>
    </div>
  </a>

  <a href="billing.php" class="magic-card p-5 block no-underline blur-fade" style="--bf-delay:160ms">
    <div class="flex items-center justify-between mb-3">
      <span class="text-xs font-medium text-slate-500">مستحقات المرضى المعلقة</span>
      <span class="w-9 h-9 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center"><?= icon('receipt', 'w-[18px] h-[18px]') ?></span>
    </div>
    <div class="text-2xl font-bold text-slate-900 tabular-nums" data-ticker="<?= round($unpaidSum, 2) ?>" data-decimals="2" data-suffix=" ر.س">0 ر.س</div>
    <div class="text-xs text-slate-500 mt-1">طلبات مختبر: <?= $pendingLabs ?> · وصفات: <?= $pendingRx ?></div>
  </a>
</section>

<!-- Main Asymmetric Bento Split -->
<section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
  <!-- Today's Appointments -->
  <div class="lg:col-span-7 hms-card overflow-hidden blur-fade" style="--bf-delay:200ms">
    <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
      <div>
        <h3 class="text-sm font-semibold text-slate-900">أجندة العيادات اليوم</h3>
        <p class="text-xs text-slate-500">متابعة الحضور وتحويل الزيارات</p>
      </div>
      <a href="appointments.php" class="text-xs font-medium text-teal-700 hover:text-teal-800">عرض الكل</a>
    </div>
    <?php if (!$todaySchedule): ?>
      <div class="p-8 text-center text-sm text-slate-500">لا توجد مواعيد مسجلة لهذا اليوم.</div>
    <?php else: ?>
      <div class="hms-table-wrap">
        <table class="hms-table">
          <thead><tr><th>الوقت</th><th>المريض</th><th>الطبيب</th><th>الحالة</th></tr></thead>
          <tbody>
            <?php foreach ($todaySchedule as $row): ?>
              <tr>
                <td class="font-mono-num text-xs text-slate-600"><?= date('H:i', strtotime((string)$row['visit_at'])) ?></td>
                <td>
                  <a href="patient.php?id=<?= (int)$row['patient_id'] ?>" class="font-medium text-slate-900 hover:text-teal-700"><?= e($row['patient_name']) ?></a>
                  <div class="text-[11px] font-mono-num text-slate-400"><?= e($row['mrn']) ?></div>
                </td>
                <td class="text-slate-700"><?= e($row['doctor_name']) ?></td>
                <td><?= badge((string)$row['status']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <!-- Right Operational Column -->
  <div class="lg:col-span-5 space-y-5 blur-fade" style="--bf-delay:240ms">
    <!-- Upcoming Surgeries -->
    <div class="hms-card p-5">
      <div class="flex items-center justify-between mb-3">
        <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2"><?= icon('scissors', 'w-4 h-4 text-teal-700') ?> العمليات القادمة</h3>
        <a href="surgeries.php" class="text-xs font-medium text-teal-700">الإدارة</a>
      </div>
      <?php if (!$activeSurgeries): ?>
        <p class="text-xs text-slate-500">لا توجد عمليات مجدولة حالياً.</p>
      <?php else: ?>
        <div class="space-y-2.5">
          <?php foreach ($activeSurgeries as $s): ?>
            <div class="p-3 rounded-xl bg-slate-50 border border-slate-100 flex items-center justify-between gap-2 magic-list-item">
              <div class="min-w-0">
                <div class="text-xs font-semibold text-slate-900 truncate"><?= e($s['surgery_name']) ?></div>
                <div class="text-[11px] text-slate-500 truncate"><?= e($s['patient_name']) ?> · <?= e($s['or_code']) ?> · <span class="font-mono-num"><?= fmt_dt($s['scheduled_at']) ?></span></div>
              </div>
              <?= badge((string)$s['status']) ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Pharmacy Stock & Expiry Alerts -->
    <div class="hms-card p-5">
      <div class="flex items-center justify-between mb-3">
        <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2">
          <?= icon('alert-triangle', 'w-4 h-4 text-amber-600') ?> تنبيهات الصيدلية والمخزون
        </h3>
        <span class="text-xs font-mono-num text-amber-700 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded-full"><?= $expiringSoon ?></span>
      </div>
      <?php if (!$recentAlerts): ?>
        <p class="text-xs text-emerald-700">جميع الدفعات ضمن الحدود الآمنة للصلاحية والكمية.</p>
      <?php else: ?>
        <div class="space-y-2">
          <?php foreach ($recentAlerts as $al): ?>
            <div class="flex items-center justify-between text-xs p-2.5 rounded-lg bg-amber-50/60 border border-amber-100">
              <div>
                <div class="font-medium text-slate-900"><?= e($al['name']) ?></div>
                <div class="text-[11px] text-slate-500 font-mono-num">دفعة: <?= e($al['batch_number']) ?> · انتهاء: <?= fmt_date($al['expiry_date']) ?></div>
              </div>
              <span class="font-mono-num font-semibold text-amber-800"><?= (int)$al['quantity'] ?> وحدة</span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php render_footer();
