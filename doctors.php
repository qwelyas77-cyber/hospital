<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('doctors.view');
$pdo = db();
$canManage = has_perm('doctors.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'add_schedule') {
    $pdo->prepare('INSERT IGNORE INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes) VALUES (?, ?, ?, ?, ?)')
      ->execute([(int)$_POST['doctor_id'], (int)$_POST['day_of_week'], (string)$_POST['start_time'], (string)$_POST['end_time'], max(10, (int)$_POST['slot_minutes'])]);
    flash('success', 'تم إضافة وقت الدوام للطبيب.');
    redirect('doctors.php?tab=schedules');
  }

  if ($act === 'add_leave') {
    $pdo->prepare('INSERT INTO doctor_leaves (doctor_id, start_date, end_date, reason) VALUES (?, ?, ?, ?)')
      ->execute([(int)$_POST['doctor_id'], (string)$_POST['start_date'], (string)$_POST['end_date'], trim((string)($_POST['reason'] ?? '')) ?: null]);
    audit_log('create', 'doctor_leave', (int)$pdo->lastInsertId(), 'تسجيل إجازة طبيب');
    flash('success', 'تم تسجيل إجازة الطبيب لمنع الحجز خلالها.');
    redirect('doctors.php?tab=leaves');
  }

  if ($act === 'add_shift') {
    $pdo->prepare('INSERT IGNORE INTO nurse_shifts (nurse_user_id, department_id, shift_date, shift_type, ward_note) VALUES (?, ?, ?, ?, ?)')
      ->execute([(int)$_POST['nurse_user_id'], ((int)$_POST['department_id']) ?: null, (string)$_POST['shift_date'], (string)$_POST['shift_type'], trim((string)($_POST['ward_note'] ?? '')) ?: null]);
    flash('success', 'تم تسجيل مناوبة التمريض بنجاح.');
    redirect('doctors.php?tab=shifts');
  }

  if ($act === 'add_doctor') {
    $stmt = $pdo->prepare('INSERT INTO doctors (department_id, full_name, specialty, license_number, phone, consultation_fee) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([
      ((int)$_POST['department_id']) ?: null,
      trim((string)$_POST['full_name']),
      trim((string)$_POST['specialty']),
      trim((string)($_POST['license_number'] ?? '')) ?: null,
      trim((string)($_POST['phone'] ?? '')) ?: null,
      (float)($_POST['consultation_fee'] ?? 150),
    ]);
    flash('success', 'تم إضافة الطبيب بنجاح.');
    redirect('doctors.php');
  }
}

$tab = (string)($_GET['tab'] ?? 'list');
$doctors = $pdo->query('SELECT d.*, dp.name dept_name FROM doctors d LEFT JOIN departments dp ON dp.id=d.department_id ORDER BY d.full_name')->fetchAll();
$depts = $pdo->query('SELECT * FROM departments WHERE is_active=1 ORDER BY name')->fetchAll();
$schedules = $pdo->query('SELECT ds.*, d.full_name doctor_name FROM doctor_schedules ds JOIN doctors d ON d.id=ds.doctor_id ORDER BY d.full_name, ds.day_of_week, ds.start_time')->fetchAll();
$leaves = $pdo->query('SELECT dl.*, d.full_name doctor_name FROM doctor_leaves dl JOIN doctors d ON d.id=dl.doctor_id ORDER BY dl.start_date DESC LIMIT 30')->fetchAll();
$shifts = $pdo->query('SELECT ns.*, u.full_name nurse_name, dp.name dept_name FROM nurse_shifts ns JOIN users u ON u.id=ns.nurse_user_id LEFT JOIN departments dp ON dp.id=ns.department_id ORDER BY ns.shift_date DESC LIMIT 30')->fetchAll();
$nurses = $pdo->query("SELECT u.id, u.full_name FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE r.code='nurse' ORDER BY u.full_name")->fetchAll();

render_header('الأطباء والمناوبات', 'doctors.php', 'إدارة الكادر الطبي، جداول الدوام، الإجازات، ومناوبات التمريض');
?>

<div class="flex flex-wrap gap-2 mb-5 border-b border-slate-200 pb-3">
  <?php
  $tabs = ['list' => 'الأطباء', 'schedules' => 'جداول الدوام', 'leaves' => 'إجازات الأطباء', 'shifts' => 'مناوبات التمريض'];
  foreach ($tabs as $k => $lbl):
    $cls = $tab === $k ? 'bg-teal-700 text-white' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50';
  ?>
    <a href="?tab=<?= $k ?>" class="px-3.5 py-2 rounded-lg text-xs font-medium transition-colors motion-reduce:transition-none <?= $cls ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'list'): ?>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="<?= $canManage ? 'lg:col-span-8' : 'lg:col-span-12' ?> hms-card overflow-hidden">
      <table class="hms-table">
        <thead><tr><th>الطبيب</th><th>التخصص</th><th>القسم</th><th>الترخيص</th><th>سعر الكشف</th></tr></thead>
        <tbody>
          <?php foreach ($doctors as $d): ?>
            <tr>
              <td class="font-semibold text-slate-900"><?= e($d['full_name']) ?><div class="text-xs text-slate-500 font-mono-num"><?= e($d['phone'] ?: '—') ?></div></td>
              <td><?= e($d['specialty']) ?></td>
              <td class="text-xs text-slate-600"><?= e($d['dept_name'] ?: '—') ?></td>
              <td class="font-mono-num text-xs"><?= e($d['license_number'] ?: '—') ?></td>
              <td class="font-mono-num text-xs font-medium text-teal-800"><?= money($d['consultation_fee']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($canManage): ?>
      <form method="post" class="lg:col-span-4 hms-card p-5 space-y-3 h-fit">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_doctor">
        <h3 class="text-sm font-semibold text-slate-900">إضافة طبيب جديد</h3>
        <div><label class="hms-label">الاسم الكامل *</label><input name="full_name" class="hms-input" required></div>
        <div><label class="hms-label">التخصص *</label><input name="specialty" class="hms-input" required></div>
        <div><label class="hms-label">القسم</label><select name="department_id" class="hms-select"><option value="">— اختر —</option><?php foreach ($depts as $dp): ?><option value="<?= (int)$dp['id'] ?>"><?= e($dp['name']) ?></option><?php endforeach; ?></select></div>
        <div class="grid grid-cols-2 gap-2">
          <div><label class="hms-label">رقم الترخيص</label><input name="license_number" class="hms-input font-mono-num"></div>
          <div><label class="hms-label">سعر الكشف</label><input type="number" step="0.01" name="consultation_fee" value="200" class="hms-input font-mono-num"></div>
        </div>
        <div><label class="hms-label">الجوال</label><input name="phone" class="hms-input font-mono-num"></div>
        <button type="submit" class="hms-btn hms-btn-primary w-full">إضافة الطبيب</button>
      </form>
    <?php endif; ?>
  </div>
<?php elseif ($tab === 'schedules'): ?>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="<?= $canManage ? 'lg:col-span-8' : 'lg:col-span-12' ?> hms-card overflow-hidden">
      <table class="hms-table">
        <thead><tr><th>الطبيب</th><th>اليوم</th><th>من</th><th>إلى</th><th>مدة الكشف</th></tr></thead>
        <tbody>
          <?php foreach ($schedules as $sc): ?>
            <tr>
              <td class="font-medium"><?= e($sc['doctor_name']) ?></td>
              <td><?= e(WEEKDAYS_AR[(int)$sc['day_of_week']] ?? '') ?></td>
              <td class="font-mono-num text-xs"><?= e(substr($sc['start_time'], 0, 5)) ?></td>
              <td class="font-mono-num text-xs"><?= e(substr($sc['end_time'], 0, 5)) ?></td>
              <td class="font-mono-num text-xs"><?= (int)$sc['slot_minutes'] ?> دقيقة</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($canManage): ?>
      <form method="post" class="lg:col-span-4 hms-card p-5 space-y-3 h-fit">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_schedule">
        <h3 class="text-sm font-semibold text-slate-900">إضافة فترة دوام</h3>
        <div><label class="hms-label">الطبيب</label><select name="doctor_id" class="hms-select"><?php foreach ($doctors as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="hms-label">اليوم</label><select name="day_of_week" class="hms-select"><?php foreach (WEEKDAYS_AR as $i => $wn): ?><option value="<?= $i ?>"><?= $wn ?></option><?php endforeach; ?></select></div>
        <div class="grid grid-cols-2 gap-2">
          <div><label class="hms-label">من</label><input type="time" name="start_time" value="08:30" class="hms-input"></div>
          <div><label class="hms-label">إلى</label><input type="time" name="end_time" value="16:30" class="hms-input"></div>
        </div>
        <div><label class="hms-label">مدة الموعد (دقيقة)</label><input type="number" name="slot_minutes" value="30" class="hms-input"></div>
        <button type="submit" class="hms-btn hms-btn-primary w-full">حفظ الدوام</button>
      </form>
    <?php endif; ?>
  </div>
<?php elseif ($tab === 'leaves'): ?>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="<?= $canManage ? 'lg:col-span-8' : 'lg:col-span-12' ?> hms-card overflow-hidden">
      <table class="hms-table">
        <thead><tr><th>الطبيب</th><th>من تاريخ</th><th>إلى تاريخ</th><th>السبب</th></tr></thead>
        <tbody>
          <?php if (!$leaves): ?><tr><td colspan="4" class="text-center py-8 text-slate-500">لا توجد إجازات مسجلة.</td></tr><?php else: foreach ($leaves as $lv): ?>
            <tr><td class="font-medium"><?= e($lv['doctor_name']) ?></td><td class="font-mono-num text-xs"><?= fmt_date($lv['start_date']) ?></td><td class="font-mono-num text-xs"><?= fmt_date($lv['end_date']) ?></td><td class="text-xs text-slate-600"><?= e($lv['reason'] ?: '—') ?></td></tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($canManage): ?>
      <form method="post" class="lg:col-span-4 hms-card p-5 space-y-3 h-fit">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_leave">
        <h3 class="text-sm font-semibold text-slate-900">تسجيل إجازة طبيب</h3>
        <div><label class="hms-label">الطبيب</label><select name="doctor_id" class="hms-select"><?php foreach ($doctors as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="hms-label">من تاريخ</label><input type="date" name="start_date" class="hms-input" required></div>
        <div><label class="hms-label">إلى تاريخ</label><input type="date" name="end_date" class="hms-input" required></div>
        <div><label class="hms-label">السبب</label><input name="reason" class="hms-input"></div>
        <button type="submit" class="hms-btn hms-btn-primary w-full">تسجيل الإجازة</button>
      </form>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="<?= $canManage ? 'lg:col-span-8' : 'lg:col-span-12' ?> hms-card overflow-hidden">
      <table class="hms-table">
        <thead><tr><th>الممرض/ة</th><th>التاريخ</th><th>الفترة</th><th>القسم</th><th>ملاحظة</th></tr></thead>
        <tbody>
          <?php if (!$shifts): ?><tr><td colspan="5" class="text-center py-8 text-slate-500">لا توجد مناوبات مسجلة.</td></tr><?php else: foreach ($shifts as $sh):
            $stLbl = ['morning'=>'صباحية','evening'=>'مسائية','night'=>'ليلية'][$sh['shift_type']] ?? $sh['shift_type']; ?>
            <tr><td class="font-medium"><?= e($sh['nurse_name']) ?></td><td class="font-mono-num text-xs"><?= fmt_date($sh['shift_date']) ?></td><td><?= badge('active', $stLbl) ?></td><td class="text-xs"><?= e($sh['dept_name'] ?: '—') ?></td><td class="text-xs text-slate-500"><?= e($sh['ward_note'] ?: '—') ?></td></tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($canManage): ?>
      <form method="post" class="lg:col-span-4 hms-card p-5 space-y-3 h-fit">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_shift">
        <h3 class="text-sm font-semibold text-slate-900">جدولة مناوبة تمريض</h3>
        <div><label class="hms-label">الممرض/ة</label><select name="nurse_user_id" class="hms-select"><?php foreach ($nurses as $nu): ?><option value="<?= (int)$nu['id'] ?>"><?= e($nu['full_name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="hms-label">القسم</label><select name="department_id" class="hms-select"><option value="">عام</option><?php foreach ($depts as $dp): ?><option value="<?= (int)$dp['id'] ?>"><?= e($dp['name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="hms-label">التاريخ</label><input type="date" name="shift_date" value="<?= date('Y-m-d') ?>" class="hms-input" required></div>
        <div><label class="hms-label">الفترة</label><select name="shift_type" class="hms-select"><option value="morning">صباحية</option><option value="evening">مسائية</option><option value="night">ليلية</option></select></div>
        <div><label class="hms-label">ملاحظة الجناح</label><input name="ward_note" class="hms-input"></div>
        <button type="submit" class="hms-btn hms-btn-primary w-full">حفظ المناوبة</button>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php render_footer();
