<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('appointments.view');
$pdo = db();
$canManage = has_perm('appointments.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'book') {
    $patientId = (int)($_POST['patient_id'] ?? 0);
    $doctorId  = (int)($_POST['doctor_id'] ?? 0);
    $visitRaw  = trim((string)($_POST['visit_at'] ?? ''));
    $reason    = trim((string)($_POST['reason'] ?? '')) ?: null;

    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $visitRaw);
    if (!$dt || $patientId < 1 || $doctorId < 1) {
      flash('error', 'تحقق من بيانات المريض والطبيب والتاريخ/الوقت.');
      redirect('appointments.php?new=1');
    }

    $dateOnly = $dt->format('Y-m-d');
    $timeOnly = $dt->format('H:i:s');
    $dow      = (int)$dt->format('w');

    // التحقق من إجازة الطبيب
    $lv = $pdo->prepare('SELECT id FROM doctor_leaves WHERE doctor_id=? AND ? BETWEEN start_date AND end_date LIMIT 1');
    $lv->execute([$doctorId, $dateOnly]);
    if ($lv->fetchColumn()) {
      flash('error', 'الطبيب في إجازة خلال هذا التاريخ ولا يمكن الحجز له.');
      redirect('appointments.php?new=1');
    }

    // التحقق من جدول دوام الطبيب (إن وُجد له جدول)
    $hasSch = $pdo->prepare('SELECT COUNT(*) FROM doctor_schedules WHERE doctor_id=?');
    $hasSch->execute([$doctorId]);
    if ((int)$hasSch->fetchColumn() > 0) {
      $sch = $pdo->prepare('SELECT id FROM doctor_schedules WHERE doctor_id=? AND day_of_week=? AND ? >= start_time AND ? < end_time AND is_active=1 LIMIT 1');
      $sch->execute([$doctorId, $dow, $timeOnly, $timeOnly]);
      if (!$sch->fetchColumn()) {
        flash('error', 'الوقت المختار خارج أوقات دوام الطبيب (' . WEEKDAYS_AR[$dow] . ').');
        redirect('appointments.php?new=1');
      }
    }

    try {
      $docDept = $pdo->prepare('SELECT department_id FROM doctors WHERE id=?');
      $docDept->execute([$doctorId]);
      $deptId = $docDept->fetchColumn() ?: null;

      $st = $pdo->prepare('INSERT INTO appointments (patient_id, doctor_id, department_id, visit_at, status, reason, created_by) VALUES (?, ?, ?, ?, "pending", ?, ?)');
      $st->execute([$patientId, $doctorId, $deptId, $dt->format('Y-m-d H:i:s'), $reason, (int)$_SESSION['user_id']]);
      $aid = (int)$pdo->lastInsertId();
      audit_log('create', 'appointment', $aid, 'حجز موعد جديد');
      flash('success', 'تم حجز الموعد بنجاح.');
      redirect('appointments.php');
    } catch (PDOException $ex) {
      flash('error', $ex->getCode() === '23000' ? 'هذا الموعد محجوز بالفعل للطبيب.' : 'تعذر حجز الموعد.');
      redirect('appointments.php?new=1');
    }
  }

  if ($act === 'set_status') {
    $aid    = (int)($_POST['id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    if (!in_array($status, ['pending', 'checked_in', 'completed', 'cancelled'], true)) {
      redirect('appointments.php');
    }

    $pdo->beginTransaction();
    try {
      $apStmt = $pdo->prepare('SELECT a.*, d.consultation_fee, d.user_id doc_user_id FROM appointments a JOIN doctors d ON d.id=a.doctor_id WHERE a.id=?');
      $apStmt->execute([$aid]);
      $appt = $apStmt->fetch();
      if (!$appt) throw new RuntimeException('الموعد غير موجود');

      $pdo->prepare('UPDATE appointments SET status=? WHERE id=?')->execute([$status, $aid]);

      // عند تسجيل الحضور: إنشاء زيارة طبية (medical_encounter) تلقائياً + فاتورة كشف مع حصة التأمين
      if ($status === 'checked_in') {
        $chkEnc = $pdo->prepare('SELECT id FROM medical_encounters WHERE appointment_id=?');
        $chkEnc->execute([$aid]);
        if (!$chkEnc->fetchColumn()) {
          $encCode = generate_code('ENC', 'medical_encounters', 'encounter_code');
          $pdo->prepare('INSERT INTO medical_encounters (encounter_code, patient_id, doctor_id, appointment_id, encounter_type, status, chief_complaint) VALUES (?, ?, ?, ?, "opd", "open", ?)')
            ->execute([$encCode, (int)$appt['patient_id'], (int)$appt['doctor_id'], $aid, $appt['reason']]);
          $encId = (int)$pdo->lastInsertId();

          // إنشاء فاتورة الكشف مع حساب حصة التأمين
          $conSrv = $pdo->query("SELECT id FROM services WHERE service_type='consultation' LIMIT 1")->fetchColumn();
          $fee = (float)$appt['consultation_fee'];
          $split = calc_insurance_split((int)$appt['patient_id'], $conSrv ? (int)$conSrv : null, $fee);
          $invNo = generate_code('INV', 'invoices', 'invoice_number');
          $pdo->prepare('INSERT INTO invoices (invoice_number, patient_id, encounter_id, patient_insurance_id, issued_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$invNo, (int)$appt['patient_id'], $encId, $split['pi_id'], (int)$_SESSION['user_id']]);
          $invId = (int)$pdo->lastInsertId();
          $pdo->prepare('INSERT INTO invoice_items (invoice_id, service_id, description, quantity, unit_price, line_total, insurance_share, patient_share) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([$invId, $conSrv ? (int)$conSrv : null, 'كشف عيادة خارجية', $fee, $fee, $split['insurance'], $split['patient']]);
          recalc_invoice($invId);

          if (!empty($appt['doc_user_id'])) {
            notify_user((int)$appt['doc_user_id'], 'وصول مريض للعيادة', "تم تسجيل حضور المريض وفتح الزيارة {$encCode}.", "encounter.php?id={$encId}");
          }
        }
      }

      $pdo->commit();
      audit_log('update', 'appointment', $aid, "تحديث حالة الموعد إلى {$status}");
      flash('success', $status === 'checked_in' ? 'تم تسجيل الحضور وفتح الزيارة الطبية وإصدار فاتورة الكشف.' : 'تم تحديث حالة الموعد.');
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', 'تعذر تحديث الحالة: ' . $ex->getMessage());
    }
    redirect('appointments.php');
  }
}

$filterStatus = (string)($_GET['status'] ?? '');
$where = '1=1';
$params = [];
if (in_array($filterStatus, ['pending','checked_in','completed','cancelled'], true)) {
  $where .= ' AND a.status = ?';
  $params[] = $filterStatus;
}

$st = $pdo->prepare(
  "SELECT a.*, p.full_name patient_name, p.mrn, d.full_name doctor_name, me.id encounter_id
   FROM appointments a
   JOIN patients p ON p.id=a.patient_id
   JOIN doctors d ON d.id=a.doctor_id
   LEFT JOIN medical_encounters me ON me.appointment_id=a.id
   WHERE {$where}
   ORDER BY a.visit_at DESC LIMIT 60"
);
$st->execute($params);
$rows = $st->fetchAll();

$patientsList = $pdo->query('SELECT id, full_name, mrn FROM patients ORDER BY id DESC LIMIT 200')->fetchAll();
$doctorsList  = $pdo->query('SELECT id, full_name, specialty FROM doctors WHERE is_active=1 ORDER BY full_name')->fetchAll();
$openNew = !empty($_GET['new']) && $canManage;
$prePatient = (int)($_GET['patient_id'] ?? 0);

render_header('العيادات والمواعيد', 'appointments.php', 'حجز المواعيد ضمن دوام الأطباء والتحقق من الإجازات وفتح الزيارة الطبية تلقائياً');
?>

<div class="flex flex-wrap items-center justify-between gap-3 mb-5 blur-fade">
  <div class="flex flex-wrap gap-1.5">
    <?php foreach (['' => 'الكل', 'pending' => 'قيد الانتظار', 'checked_in' => 'تم الحضور', 'completed' => 'مكتمل', 'cancelled' => 'ملغي'] as $k => $lbl):
      $cls = $filterStatus === $k ? 'bg-teal-700 text-white' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50'; ?>
      <a href="?status=<?= $k ?>" class="px-3 py-1.5 rounded-lg text-xs font-medium <?= $cls ?>"><?= $lbl ?></a>
    <?php endforeach; ?>
  </div>
  <?php if ($canManage): ?>
    <button type="button" data-modal-open="new-appt-modal" class="hms-btn hms-btn-primary magic-shimmer-btn"><?= icon('plus', 'w-4 h-4') ?> حجز موعد</button>
  <?php endif; ?>
</div>

<div class="hms-card overflow-hidden blur-fade">
  <div class="hms-table-wrap">
    <table class="hms-table">
      <thead><tr><th>الموعد</th><th>المريض</th><th>الطبيب</th><th>السبب</th><th>الحالة</th><th>الإجراءات</th></tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="6" class="text-center py-10 text-slate-500">لا توجد مواعيد مطابقة.</td></tr>
        <?php else: foreach ($rows as $r): ?>
          <tr>
            <td class="font-mono-num text-xs text-slate-700"><?= fmt_dt($r['visit_at']) ?></td>
            <td>
              <a href="patient.php?id=<?= (int)$r['patient_id'] ?>" class="font-medium text-slate-900 hover:text-teal-700"><?= e($r['patient_name']) ?></a>
              <div class="text-[11px] font-mono-num text-slate-400"><?= e($r['mrn']) ?></div>
            </td>
            <td class="text-sm"><?= e($r['doctor_name']) ?></td>
            <td class="text-xs text-slate-600"><?= e($r['reason'] ?: '—') ?></td>
            <td><?= badge((string)$r['status']) ?></td>
            <td class="whitespace-nowrap">
              <div class="flex items-center gap-1.5">
                <?php if (!empty($r['encounter_id'])): ?>
                  <a href="encounter.php?id=<?= (int)$r['encounter_id'] ?>" class="hms-btn hms-btn-secondary hms-btn-sm">الزيارة</a>
                <?php endif; ?>
                <?php if ($canManage && $r['status'] === 'pending'): ?>
                  <form method="post" class="inline">
                    <?= csrf_field() ?><input type="hidden" name="action" value="set_status"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="status" value="checked_in">
                    <button class="hms-btn hms-btn-primary hms-btn-sm" type="submit">تسجيل حضور</button>
                  </form>
                  <form method="post" class="inline" data-confirm="إلغاء هذا الموعد؟">
                    <?= csrf_field() ?><input type="hidden" name="action" value="set_status"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="status" value="cancelled">
                    <button class="hms-btn hms-btn-ghost hms-btn-sm text-rose-700" type="submit">إلغاء</button>
                  </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($canManage): ?>
<div id="new-appt-modal" class="hms-modal <?= $openNew ? '' : 'hidden' ?> fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
  <div class="hms-card w-full max-w-lg p-6">
    <div class="flex items-center justify-between mb-4">
      <h2 class="text-base font-bold text-slate-900">حجز موعد عيادة</h2>
      <button type="button" data-modal-close class="p-1.5 rounded-lg hover:bg-slate-100"><?= icon('x', 'w-5 h-5') ?></button>
    </div>
    <form method="post" class="space-y-4">
      <?= csrf_field() ?><input type="hidden" name="action" value="book">
      <div>
        <label class="hms-label">المريض *</label>
        <select name="patient_id" class="hms-select" required>
          <option value="">— اختر المريض —</option>
          <?php foreach ($patientsList as $p): ?>
            <option value="<?= (int)$p['id'] ?>" <?= $prePatient === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['full_name']) ?> (<?= e($p['mrn']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="hms-label">الطبيب *</label>
        <select name="doctor_id" class="hms-select" required>
          <option value="">— اختر الطبيب —</option>
          <?php foreach ($doctorsList as $d): ?>
            <option value="<?= (int)$d['id'] ?>"><?= e($d['full_name']) ?> — <?= e($d['specialty']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="hms-label">التاريخ والوقت *</label>
        <input type="datetime-local" name="visit_at" class="hms-input font-mono-num" value="<?= date('Y-m-d\T10:00') ?>" required>
      </div>
      <div>
        <label class="hms-label">سبب الزيارة</label>
        <input name="reason" class="hms-input" placeholder="كشف أولي، متابعة...">
      </div>
      <div class="flex justify-end gap-2 pt-2">
        <button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button>
        <button type="submit" class="hms-btn hms-btn-primary magic-shimmer-btn">تأكيد الحجز</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php render_footer();
