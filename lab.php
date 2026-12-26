<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('lab.view');
$pdo = db();
$canOrder = has_perm('lab.order');
$canProc  = has_perm('lab.process');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'create_order' && $canOrder) {
    $testId = (int)($_POST['test_id'] ?? 0);
    $tStmt = $pdo->prepare('SELECT * FROM lab_tests_catalog WHERE id=?');
    $tStmt->execute([$testId]);
    $test = $tStmt->fetch();
    if ($test) {
      $code = generate_code('LAB', 'lab_orders', 'order_code');
      $pre = (int)$test['requires_preauth'] === 1 ? 'pending' : 'not_required';
      $pdo->prepare('INSERT INTO lab_orders (order_code, patient_id, doctor_id, test_id, priority, status, preauth_status, clinical_notes) VALUES (?, ?, ?, ?, ?, "ordered", ?, ?)')
        ->execute([$code, (int)$_POST['patient_id'], (int)$_POST['doctor_id'], $testId, (string)$_POST['priority'], $pre, trim((string)($_POST['clinical_notes'] ?? '')) ?: null]);
      flash('success', "تم إنشاء طلب الفحص ({$code}).");
    }
    redirect('lab.php');
  }

  if ($act === 'submit_result' && $canProc) {
    $orderId = (int)($_POST['lab_order_id'] ?? 0);
    $upload = handle_medical_upload($_FILES['attachment'] ?? []);
    if (!$upload['ok']) {
      flash('error', (string)$upload['error']);
      redirect('lab.php');
    }

    $pdo->beginTransaction();
    try {
      $ordStmt = $pdo->prepare('SELECT lo.*, lt.name test_name, d.user_id doc_uid, p.user_id pat_uid FROM lab_orders lo JOIN lab_tests_catalog lt ON lt.id=lo.test_id JOIN doctors d ON d.id=lo.doctor_id JOIN patients p ON p.id=lo.patient_id WHERE lo.id=?');
      $ordStmt->execute([$orderId]);
      $ord = $ordStmt->fetch();
      if (!$ord) throw new RuntimeException('الطلب غير موجود');

      $chk = $pdo->prepare('SELECT id FROM lab_results WHERE lab_order_id=?');
      $chk->execute([$orderId]);
      $existingId = $chk->fetchColumn();

      if ($existingId) {
        $pdo->prepare('UPDATE lab_results SET result_value=?, interpretation=?, report_text=?, technician_user_id=?, completed_at=NOW() WHERE id=?')
          ->execute([trim((string)$_POST['result_value']), (string)$_POST['interpretation'], trim((string)($_POST['report_text'] ?? '')) ?: null, (int)$_SESSION['user_id'], (int)$existingId]);
        if (!$upload['empty']) {
          $pdo->prepare('UPDATE lab_results SET attachment_original_name=?, attachment_stored_name=?, attachment_mime=?, attachment_size=? WHERE id=?')
            ->execute([$upload['original'], $upload['stored'], $upload['mime'], $upload['size'], (int)$existingId]);
        }
      } else {
        $pdo->prepare('INSERT INTO lab_results (lab_order_id, technician_user_id, result_value, interpretation, report_text, attachment_original_name, attachment_stored_name, attachment_mime, attachment_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
          ->execute([
            $orderId,
            (int)$_SESSION['user_id'],
            trim((string)$_POST['result_value']),
            (string)$_POST['interpretation'],
            trim((string)($_POST['report_text'] ?? '')) ?: null,
            $upload['empty'] ? null : $upload['original'],
            $upload['empty'] ? null : $upload['stored'],
            $upload['empty'] ? null : $upload['mime'],
            $upload['empty'] ? null : $upload['size'],
          ]);
      }
      $pdo->prepare('UPDATE lab_orders SET status="completed" WHERE id=?')->execute([$orderId]);
      $pdo->commit();

      if (!empty($ord['doc_uid'])) notify_user((int)$ord['doc_uid'], 'نتيجة فحص جاهزة', "اكتملت نتيجة {$ord['test_name']} ({$ord['order_code']}).", "patient.php?id={$ord['patient_id']}");
      if (!empty($ord['pat_uid'])) notify_user((int)$ord['pat_uid'], 'ظهور نتيجة تحليل/أشعة', "أصبحت نتيجة {$ord['test_name']} متاحة في بوابتك.", 'patient_portal.php');
      audit_log('create', 'lab_result', $orderId, "رفع نتيجة {$ord['order_code']}");
      flash('success', 'تم حفظ النتيجة والمرفق الآمن وإشعار الطبيب والمريض.');
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $ex->getMessage());
    }
    redirect('lab.php');
  }
}

$orders = $pdo->query(
  'SELECT lo.*, lt.name test_name, lt.category, lt.unit, p.full_name patient_name, p.mrn, d.full_name doctor_name,
          lr.id result_id, lr.result_value, lr.interpretation, lr.attachment_original_name
   FROM lab_orders lo
   JOIN lab_tests_catalog lt ON lt.id=lo.test_id
   JOIN patients p ON p.id=lo.patient_id
   JOIN doctors d ON d.id=lo.doctor_id
   LEFT JOIN lab_results lr ON lr.lab_order_id=lo.id
   ORDER BY FIELD(lo.status,"ordered","sample_collected","processing","completed","cancelled"), lo.ordered_at DESC
   LIMIT 60'
)->fetchAll();

$tests = $pdo->query('SELECT * FROM lab_tests_catalog WHERE is_active=1 ORDER BY category, name')->fetchAll();
$patientsList = $pdo->query('SELECT id, full_name, mrn FROM patients ORDER BY id DESC LIMIT 150')->fetchAll();
$doctorsList  = $pdo->query('SELECT id, full_name FROM doctors WHERE is_active=1 ORDER BY full_name')->fetchAll();

render_header('المختبر والأشعة', 'lab.php', 'طلبات الفحوصات، حفظ ملفات الأشعة خارج المسار العام (storage/uploads/) مع فحص الصلاحيات');
?>

<div class="flex flex-wrap items-center justify-between gap-3 mb-5 blur-fade">
  <p class="text-xs text-slate-500 flex items-center gap-1.5"><?= icon('shield', 'w-4 h-4 text-teal-700') ?> جميع المرفقات محمية خلف <code>download.php</code> لمنع IDOR والوصول المباشر.</p>
  <?php if ($canOrder): ?>
    <button type="button" data-modal-open="new-lab-modal" class="hms-btn hms-btn-primary magic-shimmer-btn"><?= icon('plus', 'w-4 h-4') ?> طلب فحص جديد</button>
  <?php endif; ?>
</div>

<div class="hms-card overflow-hidden blur-fade">
  <div class="hms-table-wrap">
    <table class="hms-table">
      <thead><tr><th>الرمز</th><th>المريض</th><th>الفحص</th><th>الأولوية</th><th>النتيجة</th><th>الحالة</th><th>إجراء</th></tr></thead>
      <tbody>
        <?php if (!$orders): ?><tr><td colspan="7" class="text-center py-10 text-slate-500">لا توجد طلبات حالياً.</td></tr><?php else: foreach ($orders as $o): ?>
          <tr>
            <td class="font-mono-num text-xs"><?= e($o['order_code']) ?></td>
            <td><a href="patient.php?id=<?= (int)$o['patient_id'] ?>" class="font-medium text-slate-900 hover:text-teal-700"><?= e($o['patient_name']) ?></a><div class="text-[11px] font-mono-num text-slate-400"><?= e($o['mrn']) ?></div></td>
            <td><div class="font-medium text-sm"><?= e($o['test_name']) ?></div><div class="text-[11px] text-slate-500"><?= $o['category'] === 'radiology' ? 'أشعة' : 'تحليل' ?> · <?= e($o['doctor_name']) ?></div></td>
            <td><?= badge((string)$o['priority']) ?></td>
            <td class="text-xs">
              <?php if ($o['result_value']): ?>
                <span class="font-mono-num"><?= e($o['result_value']) ?></span> <?= badge((string)$o['interpretation']) ?>
                <?php if ($o['attachment_original_name']): ?>
                  <a href="download.php?result_id=<?= (int)$o['result_id'] ?>" target="_blank" class="block mt-1 text-teal-700 underline">عرض المرفق</a>
                <?php endif; ?>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td><?= badge((string)$o['status']) ?></td>
            <td>
              <?php if ($canProc && $o['status'] !== 'completed'): ?>
                <button type="button" data-modal-open="res-modal-<?= (int)$o['id'] ?>" class="hms-btn hms-btn-primary hms-btn-sm">إدخال النتيجة</button>
              <?php else: ?><span class="text-xs text-slate-400">مكتمل</span><?php endif; ?>
            </td>
          </tr>

          <?php if ($canProc && $o['status'] !== 'completed'): ?>
          <div id="res-modal-<?= (int)$o['id'] ?>" class="hms-modal hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
            <div class="hms-card w-full max-w-md p-6">
              <div class="flex justify-between items-center mb-4"><h3 class="font-bold text-sm">إدخال نتيجة: <?= e($o['test_name']) ?></h3><button type="button" data-modal-close class="p-1 rounded hover:bg-slate-100"><?= icon('x', 'w-4 h-4') ?></button></div>
              <form method="post" enctype="multipart/form-data" class="space-y-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="submit_result"><input type="hidden" name="lab_order_id" value="<?= (int)$o['id'] ?>">
                <div><label class="hms-label">قيمة النتيجة *</label><input name="result_value" class="hms-input font-mono-num" required></div>
                <div><label class="hms-label">التقييم</label><select name="interpretation" class="hms-select"><option value="normal">طبيعي</option><option value="abnormal">غير طبيعي</option><option value="critical">حرج</option></select></div>
                <div><label class="hms-label">تقرير مفصل</label><textarea name="report_text" rows="2" class="hms-textarea"></textarea></div>
                <div><label class="hms-label">مرفق PDF / صورة أشعة (حتى 10MB)</label><input type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.webp" class="hms-input text-xs"></div>
                <div class="flex justify-end gap-2 pt-2"><button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button><button type="submit" class="hms-btn hms-btn-primary">اعتماد وإرسال</button></div>
              </form>
            </div>
          </div>
          <?php endif; ?>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($canOrder): ?>
<div id="new-lab-modal" class="hms-modal hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
  <div class="hms-card w-full max-w-md p-6">
    <div class="flex justify-between items-center mb-4"><h3 class="font-bold text-base">إنشاء طلب فحص مخبري / أشعة</h3><button type="button" data-modal-close class="p-1 rounded hover:bg-slate-100"><?= icon('x', 'w-5 h-5') ?></button></div>
    <form method="post" class="space-y-3.5">
      <?= csrf_field() ?><input type="hidden" name="action" value="create_order">
      <div><label class="hms-label">المريض *</label><select name="patient_id" class="hms-select" required><?php foreach ($patientsList as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['full_name']) ?> (<?= e($p['mrn']) ?>)</option><?php endforeach; ?></select></div>
      <div><label class="hms-label">الطبيب الطالب *</label><select name="doctor_id" class="hms-select" required><?php foreach ($doctorsList as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['full_name']) ?></option><?php endforeach; ?></select></div>
      <div><label class="hms-label">الفحص / الأشعة *</label><select name="test_id" class="hms-select" required><?php foreach ($tests as $t): ?><option value="<?= (int)$t['id'] ?>">[<?= $t['category'] === 'radiology' ? 'أشعة' : 'مختبر' ?>] <?= e($t['name']) ?></option><?php endforeach; ?></select></div>
      <div><label class="hms-label">الأولوية</label><select name="priority" class="hms-select"><option value="routine">روتيني</option><option value="urgent">عاجل</option></select></div>
      <div><label class="hms-label">ملاحظات سريرية</label><input name="clinical_notes" class="hms-input"></div>
      <div class="flex justify-end gap-2 pt-2"><button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button><button type="submit" class="hms-btn hms-btn-primary">إرسال الطلب</button></div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php render_footer();
