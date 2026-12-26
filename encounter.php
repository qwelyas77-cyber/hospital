<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('ehr.view');
$pdo = db();
$encId = (int)($_GET['id'] ?? 0);

$st = $pdo->prepare(
  'SELECT me.*, p.full_name patient_name, p.mrn, p.allergies, p.blood_type, d.full_name doctor_name
   FROM medical_encounters me
   JOIN patients p ON p.id = me.patient_id
   JOIN doctors d ON d.id = me.doctor_id
   WHERE me.id = ? LIMIT 1'
);
$st->execute([$encId]);
$enc = $st->fetch();
if (!$enc) {
  flash('error', 'الزيارة الطبية غير موجودة.');
  redirect('appointments.php');
}

audit_log('view', 'medical_encounter', $encId, "فتح الزيارة الطبية {$enc['encounter_code']}");

$recStmt = $pdo->prepare('SELECT * FROM medical_records WHERE encounter_id = ? LIMIT 1');
$recStmt->execute([$encId]);
$rec = $recStmt->fetch() ?: null;
$isLocked = $rec && (int)$rec['is_signed'] === 1;
$canWrite = has_perm('ehr.write');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canWrite) {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'save_record' && !$isLocked) {
    $signNow = !empty($_POST['sign_now']);
    $vals = [
      trim((string)($_POST['symptoms'] ?? '')) ?: null,
      trim((string)($_POST['diagnosis'] ?? '')) ?: null,
      trim((string)($_POST['icd_code'] ?? '')) ?: null,
      trim((string)($_POST['treatment_plan'] ?? '')) ?: null,
      trim((string)($_POST['vital_bp'] ?? '')) ?: null,
      $_POST['vital_temp'] !== '' ? (float)$_POST['vital_temp'] : null,
      $_POST['vital_pulse'] !== '' ? (int)$_POST['vital_pulse'] : null,
      $_POST['vital_spo2'] !== '' ? (int)$_POST['vital_spo2'] : null,
      $_POST['vital_weight'] !== '' ? (float)$_POST['vital_weight'] : null,
      trim((string)($_POST['doctor_notes'] ?? '')) ?: null,
    ];
    if ($rec) {
      $pdo->prepare(
        'UPDATE medical_records SET symptoms=?, diagnosis=?, icd_code=?, treatment_plan=?, vital_bp=?, vital_temp=?, vital_pulse=?, vital_spo2=?, vital_weight=?, doctor_notes=?,
         is_signed=?, signed_at=?, signed_by=? WHERE id=?'
      )->execute(array_merge($vals, [$signNow ? 1 : 0, $signNow ? date('Y-m-d H:i:s') : null, $signNow ? (int)$_SESSION['user_id'] : null, (int)$rec['id']]));
    } else {
      $pdo->prepare(
        'INSERT INTO medical_records (encounter_id, patient_id, doctor_id, symptoms, diagnosis, icd_code, treatment_plan, vital_bp, vital_temp, vital_pulse, vital_spo2, vital_weight, doctor_notes, is_signed, signed_at, signed_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
      )->execute(array_merge([$encId, (int)$enc['patient_id'], (int)$enc['doctor_id']], $vals, [$signNow ? 1 : 0, $signNow ? date('Y-m-d H:i:s') : null, $signNow ? (int)$_SESSION['user_id'] : null]));
    }
    if ($signNow) {
      $pdo->prepare('UPDATE medical_encounters SET status="completed", closed_at=NOW() WHERE id=?')->execute([$encId]);
      if (!empty($enc['appointment_id'])) {
        $pdo->prepare('UPDATE appointments SET status="completed" WHERE id=?')->execute([(int)$enc['appointment_id']]);
      }
      audit_log('sign', 'medical_record', $encId, 'اعتماد وقفل التشخيص الطبي');
      flash('success', 'تم اعتماد وقفل السجل الطبي بنجاح. التعديلات اللاحقة تتم عبر الإضافات (Addendum) فقط.');
    } else {
      $pdo->prepare('UPDATE medical_encounters SET status="in_progress" WHERE id=? AND status="open"')->execute([$encId]);
      audit_log('update', 'medical_record', $encId, 'حفظ مسودة السجل الطبي');
      flash('success', 'تم حفظ بيانات الزيارة.');
    }
    redirect("encounter.php?id={$encId}");
  }

  if ($act === 'add_addendum' && $rec && $isLocked) {
    $note = trim((string)($_POST['note'] ?? ''));
    if ($note !== '') {
      $pdo->prepare('INSERT INTO medical_record_addendums (medical_record_id, author_user_id, note) VALUES (?, ?, ?)')
        ->execute([(int)$rec['id'], (int)$_SESSION['user_id'], $note]);
      audit_log('addendum', 'medical_record', (int)$rec['id'], 'إضافة ملحق توضيحي (Addendum) بعد الاعتماد');
      flash('success', 'تمت إضافة الملحق (Addendum) بسجل زمني موثق.');
    }
    redirect("encounter.php?id={$encId}");
  }

  if ($act === 'order_lab' && has_perm('lab.order')) {
    $testId = (int)($_POST['test_id'] ?? 0);
    $tRow = $pdo->prepare('SELECT * FROM lab_tests_catalog WHERE id=?');
    $tRow->execute([$testId]);
    $test = $tRow->fetch();
    if ($test) {
      $code = generate_code('LAB', 'lab_orders', 'order_code');
      $pre = (int)$test['requires_preauth'] === 1 ? 'pending' : 'not_required';
      $pdo->prepare('INSERT INTO lab_orders (order_code, patient_id, doctor_id, encounter_id, test_id, priority, status, preauth_status, clinical_notes) VALUES (?, ?, ?, ?, ?, ?, "ordered", ?, ?)')
        ->execute([$code, (int)$enc['patient_id'], (int)$enc['doctor_id'], $encId, $testId, (string)($_POST['priority'] ?? 'routine'), $pre, trim((string)($_POST['clinical_notes'] ?? '')) ?: null]);
      flash('success', "تم إرسال طلب الفحص ({$code}) للمختبر والأشعة.");
    }
    redirect("encounter.php?id={$encId}");
  }

  if ($act === 'order_rx' && has_perm('prescriptions.order')) {
    $medId = (int)($_POST['medicine_id'] ?? 0);
    $qty = max(1, (int)($_POST['quantity'] ?? 1));
    if ($medId > 0) {
      $rxCode = generate_code('RX', 'prescriptions', 'rx_code');
      $pdo->beginTransaction();
      $pdo->prepare('INSERT INTO prescriptions (rx_code, patient_id, doctor_id, encounter_id, status, notes) VALUES (?, ?, ?, ?, "pending", ?)')
        ->execute([$rxCode, (int)$enc['patient_id'], (int)$enc['doctor_id'], $encId, trim((string)($_POST['rx_notes'] ?? '')) ?: null]);
      $rxId = (int)$pdo->lastInsertId();
      $pdo->prepare('INSERT INTO prescription_items (prescription_id, medicine_id, dosage, frequency, duration_days, quantity) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$rxId, $medId, trim((string)$_POST['dosage']), trim((string)$_POST['frequency']), max(1, (int)$_POST['duration_days']), $qty]);
      $pdo->commit();
      flash('success', "تم إصدار الوصفة الطبية ({$rxCode}) وإرسالها للصيدلية.");
    }
    redirect("encounter.php?id={$encId}");
  }
}

$addendums = [];
if ($rec) {
  $as = $pdo->prepare('SELECT a.*, u.full_name author_name FROM medical_record_addendums a JOIN users u ON u.id=a.author_user_id WHERE a.medical_record_id=? ORDER BY a.created_at ASC');
  $as->execute([(int)$rec['id']]);
  $addendums = $as->fetchAll();
}
$tests = $pdo->query('SELECT id, name, category FROM lab_tests_catalog WHERE is_active=1 ORDER BY category, name')->fetchAll();
$meds  = $pdo->query('SELECT id, name FROM medicines WHERE is_active=1 ORDER BY name')->fetchAll();

render_header('الزيارة الطبية: ' . $enc['encounter_code'], 'appointments.php', $enc['patient_name'] . ' (' . $enc['mrn'] . ') · ' . $enc['doctor_name']);
?>

<?php if (!empty($enc['allergies'])): ?>
  <div class="mb-5 px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-900 text-sm flex items-center gap-2">
    <?= icon('alert-triangle', 'w-4 h-4') ?> <span><strong>حساسية مسجلة:</strong> <?= e($enc['allergies']) ?></span>
  </div>
<?php endif; ?>

<div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
  <!-- Main Clinical Note Form -->
  <div class="lg:col-span-8 space-y-5">
    <div class="hms-card p-6">
      <div class="flex items-center justify-between mb-4">
        <h2 class="text-base font-bold text-slate-900">التشخيص والعلامات الحيوية</h2>
        <?= $isLocked ? badge('completed', 'معتمد ومقفل — Addendum فقط') : badge((string)$enc['status']) ?>
      </div>

      <form method="post" class="space-y-4">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_record">
        <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
          <div><label class="hms-label">الضغط</label><input name="vital_bp" value="<?= e($rec['vital_bp'] ?? '') ?>" placeholder="120/80" class="hms-input font-mono-num" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
          <div><label class="hms-label">الحرارة</label><input name="vital_temp" type="number" step="0.1" value="<?= e($rec['vital_temp'] ?? '') ?>" class="hms-input font-mono-num" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
          <div><label class="hms-label">النبض</label><input name="vital_pulse" type="number" value="<?= e($rec['vital_pulse'] ?? '') ?>" class="hms-input font-mono-num" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
          <div><label class="hms-label">الأكسجين %</label><input name="vital_spo2" type="number" value="<?= e($rec['vital_spo2'] ?? '') ?>" class="hms-input font-mono-num" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
          <div><label class="hms-label">الوزن كجم</label><input name="vital_weight" type="number" step="0.1" value="<?= e($rec['vital_weight'] ?? '') ?>" class="hms-input font-mono-num" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
        </div>
        <div><label class="hms-label">الأعراض والشكوى</label><textarea name="symptoms" rows="2" class="hms-textarea" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>><?= e($rec['symptoms'] ?? $enc['chief_complaint'] ?? '') ?></textarea></div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div class="sm:col-span-2"><label class="hms-label">التشخيص الطبي</label><input name="diagnosis" value="<?= e($rec['diagnosis'] ?? '') ?>" class="hms-input" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
          <div><label class="hms-label">رمز ICD-10</label><input name="icd_code" value="<?= e($rec['icd_code'] ?? '') ?>" class="hms-input font-mono-num" placeholder="J06.9" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>></div>
        </div>
        <div><label class="hms-label">خطة العلاج</label><textarea name="treatment_plan" rows="2" class="hms-textarea" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>><?= e($rec['treatment_plan'] ?? '') ?></textarea></div>
        <div><label class="hms-label">ملاحظات الطبيب</label><textarea name="doctor_notes" rows="2" class="hms-textarea" <?= $isLocked || !$canWrite ? 'disabled' : '' ?>><?= e($rec['doctor_notes'] ?? '') ?></textarea></div>

        <?php if (!$isLocked && $canWrite): ?>
          <div class="flex flex-wrap justify-end gap-2 pt-2">
            <button type="submit" class="hms-btn hms-btn-secondary">حفظ مسودة</button>
            <button type="submit" name="sign_now" value="1" class="hms-btn hms-btn-primary magic-shimmer-btn" onclick="return confirm('بعد اعتماد التشخيص سيتم قفله ولن يُسمح إلا بالإضافة كـ Addendum. متابعة؟')">
              <?= icon('lock', 'w-4 h-4') ?> اعتماد وقفل التشخيص
            </button>
          </div>
        <?php endif; ?>
      </form>
    </div>

    <?php if ($isLocked): ?>
      <div class="hms-card p-6 space-y-4">
        <h3 class="text-sm font-bold text-slate-900">الملاحق التوضيحية بعد الاعتماد (Addendums)</h3>
        <?php if ($addendums): foreach ($addendums as $ad): ?>
          <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 text-xs space-y-1">
            <div class="flex justify-between text-slate-500"><strong><?= e($ad['author_name']) ?></strong><span class="font-mono-num"><?= fmt_dt($ad['created_at']) ?></span></div>
            <p class="text-slate-800 text-sm"><?= nl2br(e($ad['note'])) ?></p>
          </div>
        <?php endforeach; else: ?>
          <p class="text-xs text-slate-500">لا توجد ملاحق مضافة.</p>
        <?php endif; ?>

        <?php if ($canWrite): ?>
          <form method="post" class="space-y-2.5 pt-2 border-t border-slate-100">
            <?= csrf_field() ?><input type="hidden" name="action" value="add_addendum">
            <textarea name="note" rows="2" class="hms-textarea" placeholder="أضف ملاحظة توضيحية (Addendum) مؤرخة وموثقة..." required></textarea>
            <button type="submit" class="hms-btn hms-btn-primary hms-btn-sm">إضافة Addendum</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Quick Clinical Orders Sidebar -->
  <div class="lg:col-span-4 space-y-5">
    <?php if (has_perm('lab.order')): ?>
      <form method="post" class="hms-card p-5 space-y-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="order_lab">
        <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2"><?= icon('flask', 'w-4 h-4 text-teal-700') ?> طلب تحليل / أشعة</h3>
        <select name="test_id" class="hms-select" required>
          <?php foreach ($tests as $t): ?>
            <option value="<?= (int)$t['id'] ?>">[<?= $t['category'] === 'radiology' ? 'أشعة' : 'مختبر' ?>] <?= e($t['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="priority" class="hms-select"><option value="routine">روتيني</option><option value="urgent">عاجل</option></select>
        <input name="clinical_notes" class="hms-input text-xs" placeholder="ملاحظة سريرية">
        <button type="submit" class="hms-btn hms-btn-secondary w-full hms-btn-sm">إرسال الطلب</button>
      </form>
    <?php endif; ?>

    <?php if (has_perm('prescriptions.order')): ?>
      <form method="post" class="hms-card p-5 space-y-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="order_rx">
        <h3 class="text-sm font-semibold text-slate-900 flex items-center gap-2"><?= icon('pill', 'w-4 h-4 text-teal-700') ?> إصدار وصفة طبية</h3>
        <select name="medicine_id" class="hms-select" required>
          <?php foreach ($meds as $m): ?><option value="<?= (int)$m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach; ?>
        </select>
        <div class="grid grid-cols-2 gap-2">
          <input name="dosage" class="hms-input text-xs" placeholder="الجرعة (قرص واحد)" required>
          <input name="frequency" class="hms-input text-xs" placeholder="التكرار (كل 8 ساعات)" required>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <input type="number" name="duration_days" value="5" class="hms-input text-xs" placeholder="الأيام">
          <input type="number" name="quantity" value="1" class="hms-input text-xs" placeholder="الكمية">
        </div>
        <button type="submit" class="hms-btn hms-btn-secondary w-full hms-btn-sm">إرسال للصيدلية</button>
      </form>
    <?php endif; ?>

    <a href="patient.php?id=<?= (int)$enc['patient_id'] ?>" class="hms-btn hms-btn-ghost w-full border border-slate-200">عرض الملف الطبي الكامل للمريض</a>
  </div>
</div>
<?php render_footer();
