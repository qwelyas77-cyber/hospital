<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('wards.view');
$pdo = db();
$canManage = has_perm('wards.manage');
$canVitals = has_perm('vitals.record');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'admit' && $canManage) {
    $patientId = (int)($_POST['patient_id'] ?? 0);
    $doctorId  = (int)($_POST['doctor_id'] ?? 0);
    $bedId     = (int)($_POST['bed_id'] ?? 0);
    $reason    = trim((string)($_POST['admission_reason'] ?? '')) ?: null;

    try {
      $pdo->beginTransaction();
      $bedStmt = $pdo->prepare('SELECT b.id, b.status, r.daily_rate, r.room_number, b.bed_code FROM beds b JOIN rooms r ON r.id=b.room_id WHERE b.id=? FOR UPDATE');
      $bedStmt->execute([$bedId]);
      $bed = $bedStmt->fetch();
      if (!$bed || $bed['status'] !== 'available') {
        throw new RuntimeException('السرير المختار غير متاح حالياً.');
      }

      $admCode = generate_code('ADM', 'admissions', 'admission_code');
      $pdo->prepare('INSERT INTO admissions (admission_code, patient_id, doctor_id, current_bed_id, admission_reason, status, last_billed_date) VALUES (?, ?, ?, ?, ?, "active", CURDATE())')
        ->execute([$admCode, $patientId, $doctorId, $bedId, $reason]);
      $admId = (int)$pdo->lastInsertId();

      $pdo->prepare('INSERT INTO bed_assignments (admission_id, bed_id, reason, assigned_by) VALUES (?, ?, "تنويم أولي", ?)')
        ->execute([$admId, $bedId, (int)$_SESSION['user_id']]);
      $pdo->prepare('UPDATE beds SET status="occupied" WHERE id=?')->execute([$bedId]);

      // فتح فاتورة رقود جارية (تُحدّث يومياً وتُغلق عند الخروج)
      $daySrv = $pdo->query("SELECT id FROM services WHERE service_type='room_day' LIMIT 1")->fetchColumn();
      $invNo  = generate_code('INV', 'invoices', 'invoice_number');
      $rate   = (float)$bed['daily_rate'];
      $split  = calc_insurance_split($patientId, $daySrv ? (int)$daySrv : null, $rate);
      $pdo->prepare('INSERT INTO invoices (invoice_number, patient_id, admission_id, patient_insurance_id, is_finalized, notes, issued_by) VALUES (?, ?, ?, ?, 0, ?, ?)')
        ->execute([$invNo, $patientId, $admId, $split['pi_id'], "فاتورة رقود جارية ({$admCode})", (int)$_SESSION['user_id']]);
      $invId = (int)$pdo->lastInsertId();
      $pdo->prepare('INSERT INTO invoice_items (invoice_id, service_id, description, quantity, unit_price, line_total, insurance_share, patient_share) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
        ->execute([$invId, $daySrv ? (int)$daySrv : null, "إقامة يومية — غرفة {$bed['room_number']} / {$bed['bed_code']}", $rate, $rate, $split['insurance'], $split['patient']]);
      recalc_invoice($invId);

      $pdo->commit();
      audit_log('create', 'admission', $admId, "تنويم المريض وحجز السرير {$bed['bed_code']}");
      flash('success', "تم تنويم المريض ({$admCode}) وحجز السرير {$bed['bed_code']} وفتح فاتورة الرقود الجارية.");
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $ex->getMessage());
    }
    redirect('wards.php');
  }

  if ($act === 'transfer' && $canManage) {
    $admId    = (int)($_POST['admission_id'] ?? 0);
    $newBedId = (int)($_POST['new_bed_id'] ?? 0);
    $reason   = trim((string)($_POST['reason'] ?? 'تحويل سرير')) ?: 'تحويل سرير';
    try {
      $pdo->beginTransaction();
      $adm = $pdo->prepare('SELECT * FROM admissions WHERE id=? AND status="active" FOR UPDATE');
      $adm->execute([$admId]);
      $a = $adm->fetch();
      if (!$a) throw new RuntimeException('سجل التنويم غير نشط.');

      $nb = $pdo->prepare('SELECT * FROM beds WHERE id=? FOR UPDATE');
      $nb->execute([$newBedId]);
      $newBed = $nb->fetch();
      if (!$newBed || $newBed['status'] !== 'available') throw new RuntimeException('السرير الجديد غير متاح.');

      if (!empty($a['current_bed_id'])) {
        $pdo->prepare('UPDATE beds SET status="available" WHERE id=?')->execute([(int)$a['current_bed_id']]);
        $pdo->prepare('UPDATE bed_assignments SET released_at=NOW() WHERE admission_id=? AND released_at IS NULL')->execute([$admId]);
      }
      $pdo->prepare('UPDATE beds SET status="occupied" WHERE id=?')->execute([$newBedId]);
      $pdo->prepare('UPDATE admissions SET current_bed_id=? WHERE id=?')->execute([$newBedId, $admId]);
      $pdo->prepare('INSERT INTO bed_assignments (admission_id, bed_id, reason, assigned_by) VALUES (?, ?, ?, ?)')
        ->execute([$admId, $newBedId, $reason, (int)$_SESSION['user_id']]);

      $pdo->commit();
      audit_log('update', 'bed_transfer', $admId, "نقل المريض إلى السرير {$newBed['bed_code']}");
      flash('success', "تم تحويل المريض إلى السرير {$newBed['bed_code']} وتوثيق التاريخ في سجل الانتقال.");
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $ex->getMessage());
    }
    redirect('wards.php');
  }

  if ($act === 'discharge' && $canManage) {
    $admId = (int)($_POST['admission_id'] ?? 0);
    $summary = trim((string)($_POST['discharge_summary'] ?? '')) ?: null;
    try {
      $pdo->beginTransaction();
      $aStmt = $pdo->prepare('SELECT a.*, r.daily_rate, r.room_number FROM admissions a LEFT JOIN beds b ON b.id=a.current_bed_id LEFT JOIN rooms r ON r.id=b.room_id WHERE a.id=? AND a.status="active" FOR UPDATE');
      $aStmt->execute([$admId]);
      $a = $aStmt->fetch();
      if (!$a) throw new RuntimeException('التنويم غير نشط.');

      // إقفال الفاتورة وإضافة الأيام الإضافية إن وُجدت
      $days = max(1, (int)(new DateTime($a['admitted_at']))->diff(new DateTime('now'))->days);
      $invStmt = $pdo->prepare('SELECT id FROM invoices WHERE admission_id=? LIMIT 1');
      $invStmt->execute([$admId]);
      $invId = (int)$invStmt->fetchColumn();
      if ($invId && $days > 1) {
        $extra = $days - 1;
        $rate = (float)($a['daily_rate'] ?? 350);
        $lineTotal = $extra * $rate;
        $daySrv = $pdo->query("SELECT id FROM services WHERE service_type='room_day' LIMIT 1")->fetchColumn();
        $split = calc_insurance_split((int)$a['patient_id'], $daySrv ? (int)$daySrv : null, $lineTotal);
        $pdo->prepare('INSERT INTO invoice_items (invoice_id, service_id, description, quantity, unit_price, line_total, insurance_share, patient_share) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
          ->execute([$invId, $daySrv ? (int)$daySrv : null, "أيام إقامة إضافية حتى الخروج ({$extra} يوم)", $extra, $rate, $lineTotal, $split['insurance'], $split['patient']]);
      }
      if ($invId) {
        $pdo->prepare('UPDATE invoices SET is_finalized=1 WHERE id=?')->execute([$invId]);
        recalc_invoice($invId);
      }

      if (!empty($a['current_bed_id'])) {
        $pdo->prepare('UPDATE beds SET status="available" WHERE id=?')->execute([(int)$a['current_bed_id']]);
        $pdo->prepare('UPDATE bed_assignments SET released_at=NOW() WHERE admission_id=? AND released_at IS NULL')->execute([$admId]);
      }
      $pdo->prepare('UPDATE admissions SET status="discharged", discharged_at=NOW(), discharge_summary=? WHERE id=?')
        ->execute([$summary, $admId]);
      $pdo->commit();
      audit_log('update', 'admission', $admId, 'خروج المريض وإقفال فاتورة الرقود');
      flash('success', 'تم تسجيل خروج المريض وإتاحة السرير وإقفال فاتورة الرقود النهائية.');
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $ex->getMessage());
    }
    redirect('wards.php');
  }

  if ($act === 'add_vitals' && $canVitals) {
    $admId = (int)($_POST['admission_id'] ?? 0);
    $pdo->prepare('INSERT INTO nurse_vitals (admission_id, nurse_user_id, blood_pressure, temperature, pulse, spo2, notes) VALUES (?, ?, ?, ?, ?, ?, ?)')
      ->execute([
        $admId,
        (int)$_SESSION['user_id'],
        trim((string)($_POST['blood_pressure'] ?? '')) ?: null,
        $_POST['temperature'] !== '' ? (float)$_POST['temperature'] : null,
        $_POST['pulse'] !== '' ? (int)$_POST['pulse'] : null,
        $_POST['spo2'] !== '' ? (int)$_POST['spo2'] : null,
        trim((string)($_POST['notes'] ?? '')) ?: null,
      ]);
    flash('success', 'تم تسجيل العلامات الحيوية التمريضية.');
    redirect('wards.php');
  }
}

$rooms = $pdo->query('SELECT r.*, d.name dept_name FROM rooms r LEFT JOIN departments d ON d.id=r.department_id ORDER BY r.room_number')->fetchAll();
$allBeds = $pdo->query('SELECT b.*, p.full_name occupant_name FROM beds b LEFT JOIN admissions a ON a.current_bed_id=b.id AND a.status="active" LEFT JOIN patients p ON p.id=a.patient_id ORDER BY b.bed_code')->fetchAll();
$bedsByRoom = [];
foreach ($allBeds as $b) $bedsByRoom[(int)$b['room_id']][] = $b;
$freeBeds = array_values(array_filter($allBeds, fn($b) => $b['status'] === 'available'));

$activeAdms = $pdo->query(
  'SELECT a.*, p.full_name patient_name, p.mrn, d.full_name doctor_name, b.bed_code, r.room_number
   FROM admissions a
   JOIN patients p ON p.id=a.patient_id
   JOIN doctors d ON d.id=a.doctor_id
   LEFT JOIN beds b ON b.id=a.current_bed_id
   LEFT JOIN rooms r ON r.id=b.room_id
   WHERE a.status="active"
   ORDER BY a.admitted_at DESC'
)->fetchAll();

$recentVitals = $pdo->query(
  'SELECT nv.*, p.full_name patient_name, u.full_name nurse_name
   FROM nurse_vitals nv
   JOIN admissions a ON a.id=nv.admission_id
   JOIN patients p ON p.id=a.patient_id
   JOIN users u ON u.id=nv.nurse_user_id
   ORDER BY nv.recorded_at DESC LIMIT 8'
)->fetchAll();

$patientsList = $pdo->query('SELECT id, full_name, mrn FROM patients ORDER BY id DESC LIMIT 150')->fetchAll();
$doctorsList  = $pdo->query('SELECT id, full_name FROM doctors WHERE is_active=1 ORDER BY full_name')->fetchAll();

render_header('الرقود والغرف والأسرّة', 'wards.php', 'خريطة إشغال الأسرّة، سجل الانتقال، قياسات التمريض، وفاتورة الرقود التراكمية');
?>

<div class="flex flex-wrap items-center justify-between gap-3 mb-5 blur-fade">
  <div class="flex items-center gap-3 text-xs">
    <span class="inline-flex items-center gap-1.5"><span class="magic-badge-dot bg-emerald-500"></span> متاح</span>
    <span class="inline-flex items-center gap-1.5"><span class="magic-badge-dot bg-rose-500"></span> مشغول</span>
    <span class="inline-flex items-center gap-1.5"><span class="magic-badge-dot bg-amber-500"></span> صيانة</span>
  </div>
  <?php if ($canManage): ?>
    <button type="button" data-modal-open="admit-modal" class="hms-btn hms-btn-primary magic-shimmer-btn"><?= icon('plus', 'w-4 h-4') ?> تنويم مريض</button>
  <?php endif; ?>
</div>

<!-- Visual Room & Bed Map -->
<section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
  <?php
  $typeLbl = ['general'=>'عامة','semi_private'=>'شبه خاصة','private'=>'خاصة','icu'=>'عناية مركزة'];
  foreach ($rooms as $r):
    $rBeds = $bedsByRoom[(int)$r['id']] ?? []; ?>
    <div class="magic-card p-4 space-y-3 blur-fade">
      <div class="flex items-start justify-between">
        <div>
          <h3 class="text-sm font-bold text-slate-900">غرفة <?= e($r['room_number']) ?></h3>
          <p class="text-[11px] text-slate-500"><?= e($typeLbl[$r['room_type']] ?? $r['room_type']) ?> · <?= e($r['dept_name'] ?: 'عام') ?></p>
        </div>
        <span class="font-mono-num text-[11px] font-medium text-teal-800 bg-teal-50 px-2 py-0.5 rounded"><?= money($r['daily_rate']) ?></span>
      </div>
      <div class="grid grid-cols-2 gap-2">
        <?php foreach ($rBeds as $b):
          $boxCls = match($b['status']) {
            'available' => 'bg-emerald-50 border-emerald-200 text-emerald-900',
            'occupied'  => 'bg-rose-50 border-rose-200 text-rose-900',
            default     => 'bg-amber-50 border-amber-200 text-amber-900',
          }; ?>
          <div class="p-2.5 rounded-xl border text-xs <?= $boxCls ?>">
            <div class="font-mono-num font-semibold"><?= e($b['bed_code']) ?></div>
            <div class="text-[11px] truncate mt-0.5"><?= e($b['status'] === 'occupied' ? ($b['occupant_name'] ?: 'مشغول') : ($b['status'] === 'available' ? 'متاح' : 'صيانة')) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</section>

<div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
  <!-- Active Admissions -->
  <div class="lg:col-span-8 hms-card overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold text-slate-900">المرضى المنومون حالياً (<?= count($activeAdms) ?>)</h3></div>
    <?php if (!$activeAdms): ?>
      <div class="p-8 text-center text-sm text-slate-500">لا يوجد مرضى منومون حالياً.</div>
    <?php else: ?>
      <div class="divide-y divide-slate-100">
        <?php foreach ($activeAdms as $a): ?>
          <div class="p-4 space-y-3">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div>
                <a href="patient.php?id=<?= (int)$a['patient_id'] ?>" class="font-semibold text-slate-900 hover:text-teal-700"><?= e($a['patient_name']) ?></a>
                <div class="text-xs text-slate-500 font-mono-num"><?= e($a['admission_code']) ?> · غرفة <?= e($a['room_number']) ?> / <?= e($a['bed_code']) ?> · منذ <?= fmt_dt($a['admitted_at']) ?></div>
              </div>
              <?= badge('active', 'منوّم') ?>
            </div>
            <div class="flex flex-wrap gap-2 items-center">
              <?php if ($canManage && $freeBeds): ?>
                <form method="post" class="flex items-center gap-1.5">
                  <?= csrf_field() ?><input type="hidden" name="action" value="transfer"><input type="hidden" name="admission_id" value="<?= (int)$a['id'] ?>">
                  <select name="new_bed_id" class="hms-select py-1 text-xs w-auto">
                    <?php foreach ($freeBeds as $fb): ?><option value="<?= (int)$fb['id'] ?>"><?= e($fb['bed_code']) ?></option><?php endforeach; ?>
                  </select>
                  <button class="hms-btn hms-btn-secondary hms-btn-sm" type="submit">نقل سرير</button>
                </form>
              <?php endif; ?>
              <?php if ($canManage): ?>
                <form method="post" data-confirm="تأكيد خروج المريض وإقفال فاتورة الرقود؟">
                  <?= csrf_field() ?><input type="hidden" name="action" value="discharge"><input type="hidden" name="admission_id" value="<?= (int)$a['id'] ?>">
                  <button class="hms-btn hms-btn-danger hms-btn-sm" type="submit">تسجيل خروج</button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Nurse Vitals Entry -->
  <div class="lg:col-span-4 space-y-5">
    <?php if ($canVitals && $activeAdms): ?>
      <form method="post" class="hms-card p-5 space-y-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_vitals">
        <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2"><?= icon('heart-pulse', 'w-4 h-4 text-teal-700') ?> تسجيل قياسات تمريضية</h3>
        <select name="admission_id" class="hms-select" required>
          <?php foreach ($activeAdms as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['patient_name']) ?> (<?= e($a['bed_code']) ?>)</option><?php endforeach; ?>
        </select>
        <div class="grid grid-cols-2 gap-2">
          <input name="blood_pressure" class="hms-input font-mono-num text-xs" placeholder="الضغط 120/80">
          <input name="temperature" type="number" step="0.1" class="hms-input font-mono-num text-xs" placeholder="الحرارة 37.0">
          <input name="pulse" type="number" class="hms-input font-mono-num text-xs" placeholder="النبض bpm">
          <input name="spo2" type="number" class="hms-input font-mono-num text-xs" placeholder="الأكسجين %">
        </div>
        <input name="notes" class="hms-input text-xs" placeholder="ملاحظة الممرض">
        <button type="submit" class="hms-btn hms-btn-primary w-full hms-btn-sm">حفظ القياس</button>
      </form>
    <?php endif; ?>

    <div class="hms-card p-5 space-y-3">
      <h3 class="text-sm font-semibold text-slate-900">آخر القياسات الحيوية</h3>
      <?php if (!$recentVitals): ?><p class="text-xs text-slate-500">لا توجد قياسات مسجلة بعد.</p><?php else: foreach ($recentVitals as $v): ?>
        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-100 text-xs space-y-1">
          <div class="flex justify-between"><strong><?= e($v['patient_name']) ?></strong><span class="font-mono-num text-slate-400"><?= fmt_dt($v['recorded_at']) ?></span></div>
          <div class="font-mono-num text-slate-700">BP <?= e($v['blood_pressure'] ?: '—') ?> · T <?= e($v['temperature'] ?: '—') ?> · HR <?= e($v['pulse'] ?: '—') ?> · SpO2 <?= e($v['spo2'] ?: '—') ?>%</div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>

<?php if ($canManage): ?>
<div id="admit-modal" class="hms-modal hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
  <div class="hms-card w-full max-w-lg p-6">
    <div class="flex items-center justify-between mb-4">
      <h2 class="text-base font-bold text-slate-900">تنويم مريض جديد</h2>
      <button type="button" data-modal-close class="p-1.5 rounded-lg hover:bg-slate-100"><?= icon('x', 'w-5 h-5') ?></button>
    </div>
    <form method="post" class="space-y-4">
      <?= csrf_field() ?><input type="hidden" name="action" value="admit">
      <div><label class="hms-label">المريض *</label><select name="patient_id" class="hms-select" required><?php foreach ($patientsList as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['full_name']) ?> (<?= e($p['mrn']) ?>)</option><?php endforeach; ?></select></div>
      <div><label class="hms-label">الطبيب المشرف *</label><select name="doctor_id" class="hms-select" required><?php foreach ($doctorsList as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name']) ?></option><?php endforeach; ?></select></div>
      <div><label class="hms-label">السرير المتاح *</label><select name="bed_id" class="hms-select" required><?php foreach ($freeBeds as $fb): ?><option value="<?= (int)$fb['id'] ?>"><?= e($fb['bed_code']) ?></option><?php endforeach; ?></select></div>
      <div><label class="hms-label">سبب التنويم</label><input name="admission_reason" class="hms-input"></div>
      <div class="flex justify-end gap-2 pt-2">
        <button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button>
        <button type="submit" class="hms-btn hms-btn-primary">تأكيد التنويم</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php render_footer();
