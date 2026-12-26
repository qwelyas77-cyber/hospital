<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('surgeries.view');
$pdo = db();
$canManage = has_perm('surgeries.manage');
$myDocId = current_doctor_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'create_surgery' && $canManage) {
    $leadDoctorId = (int)($_POST['lead_doctor_id'] ?? ($myDocId ?: 0));
    $patientId    = (int)($_POST['patient_id'] ?? 0);
    $orId         = (int)($_POST['operating_room_id'] ?? 0);
    $typeId       = (int)($_POST['surgery_type_id'] ?? 0);
    $schedRaw     = trim((string)($_POST['scheduled_at'] ?? ''));
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $schedRaw);
    if (!$dt || !$leadDoctorId || !$patientId || !$orId || !$typeId) {
      flash('error', 'تحقق من جميع حقول العملية الجراحية.');
      redirect('surgeries.php');
    }

    $stRow = $pdo->prepare('SELECT * FROM surgery_types WHERE id=?');
    $stRow->execute([$typeId]);
    $stype = $stRow->fetch();
    $code = generate_code('SRG', 'surgeries', 'surgery_code');
    $preAuth = ($stype && (int)$stype['requires_preauth'] === 1) ? 'pending' : 'not_required';

    try {
      $pdo->prepare('INSERT INTO surgeries (surgery_code, patient_id, lead_doctor_id, department_id, operating_room_id, surgery_type_id, scheduled_at, duration_minutes, status, preauth_status, pre_op_notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, "scheduled", ?, ?)')
        ->execute([$code, $patientId, $leadDoctorId, $stype['department_id'] ?? null, $orId, $typeId, $dt->format('Y-m-d H:i:s'), (int)($stype['estimated_minutes'] ?? 60), $preAuth, trim((string)($_POST['pre_op_notes'] ?? '')) ?: null]);
      audit_log('create', 'surgery', (int)$pdo->lastInsertId(), "جدولة عملية {$code}");
      flash('success', "تمت جدولة العملية الجراحية ({$code}).");
    } catch (PDOException $ex) {
      flash('error', $ex->getCode() === '23000' ? 'غرفة العمليات محجوزة في نفس التوقيت.' : 'تعذر جدولة العملية.');
    }
    redirect('surgeries.php');
  }

  if ($act === 'add_team_member') {
    $sid = (int)($_POST['surgery_id'] ?? 0);
    $sRow = $pdo->prepare('SELECT lead_doctor_id FROM surgeries WHERE id=?');
    $sRow->execute([$sid]);
    $lead = (int)$sRow->fetchColumn();
    if (active_role() !== 'admin' && $myDocId !== $lead) {
      flash('error', 'الطبيب المنشئ فقط (أو مدير النظام) يمكنه تعديل الفريق الجراحي.');
      redirect('surgeries.php');
    }
    $pdo->prepare('INSERT IGNORE INTO surgery_team (surgery_id, user_id, team_role) VALUES (?, ?, ?)')
      ->execute([$sid, (int)$_POST['user_id'], (string)$_POST['team_role']]);
    flash('success', 'تمت إضافة عضو الفريق الجراحي.');
    redirect("surgeries.php?view={$sid}");
  }

  if ($act === 'save_assistant_note') {
    $sid = (int)($_POST['surgery_id'] ?? 0);
    $pdo->prepare('UPDATE surgery_team SET assistant_note=? WHERE surgery_id=? AND user_id=?')
      ->execute([trim((string)$_POST['assistant_note']), $sid, (int)$_SESSION['user_id']]);
    flash('success', 'تم حفظ ملاحظة التوثيق المساعد.');
    redirect("surgeries.php?view={$sid}");
  }

  if ($act === 'save_report') {
    $sid = (int)($_POST['surgery_id'] ?? 0);
    $sRow = $pdo->prepare('SELECT * FROM surgeries WHERE id=?');
    $sRow->execute([$sid]);
    $surg = $sRow->fetch();
    if (!$surg || (active_role() !== 'admin' && $myDocId !== (int)$surg['lead_doctor_id'])) {
      flash('error', 'صلاحية الاعتماد والتعديل الكامل للتقرير محصورة بالطبيب المنشئ للعملية.');
      redirect("surgeries.php?view={$sid}");
    }

    $repChk = $pdo->prepare('SELECT * FROM surgery_reports WHERE surgery_id=?');
    $repChk->execute([$sid]);
    $existing = $repChk->fetch();
    if ($existing && (int)$existing['is_signed'] === 1) {
      flash('error', 'التقرير معتمد ومقفل. استخدم الإضافة (Addendum) فقط.');
      redirect("surgeries.php?view={$sid}");
    }

    $sign = !empty($_POST['sign_now']) ? 1 : 0;
    if ($existing) {
      $pdo->prepare('UPDATE surgery_reports SET procedure_summary=?, findings=?, complications=?, post_op_instructions=?, is_signed=?, signed_at=? WHERE id=?')
        ->execute([trim((string)$_POST['procedure_summary']), trim((string)($_POST['findings'] ?? '')) ?: null, trim((string)($_POST['complications'] ?? '')) ?: null, trim((string)($_POST['post_op_instructions'] ?? '')) ?: null, $sign, $sign ? date('Y-m-d H:i:s') : null, (int)$existing['id']]);
    } else {
      $pdo->prepare('INSERT INTO surgery_reports (surgery_id, lead_doctor_id, procedure_summary, findings, complications, post_op_instructions, is_signed, signed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$sid, (int)$surg['lead_doctor_id'], trim((string)$_POST['procedure_summary']), trim((string)($_POST['findings'] ?? '')) ?: null, trim((string)($_POST['complications'] ?? '')) ?: null, trim((string)($_POST['post_op_instructions'] ?? '')) ?: null, $sign, $sign ? date('Y-m-d H:i:s') : null]);
    }
    if ($sign) {
      $pdo->prepare('UPDATE surgeries SET status="completed" WHERE id=?')->execute([$sid]);
      audit_log('sign', 'surgery_report', $sid, 'اعتماد وقفل التقرير الجراحي');
      flash('success', 'تم اعتماد وقفل التقرير الجراحي وإنهاء العملية.');
    } else {
      flash('success', 'تم حفظ مسودة التقرير الجراحي.');
    }
    redirect("surgeries.php?view={$sid}");
  }

  if ($act === 'add_report_addendum') {
    $repId = (int)($_POST['surgery_report_id'] ?? 0);
    $sid   = (int)($_POST['surgery_id'] ?? 0);
    $note  = trim((string)($_POST['note'] ?? ''));
    if ($repId && $note !== '') {
      $pdo->prepare('INSERT INTO surgery_report_addendums (surgery_report_id, author_user_id, note) VALUES (?, ?, ?)')
        ->execute([$repId, (int)$_SESSION['user_id'], $note]);
      audit_log('addendum', 'surgery_report', $repId, 'إضافة ملحق لتقرير جراحي معتمد');
      flash('success', 'تمت إضافة الملحق (Addendum) للتقرير الجراحي.');
    }
    redirect("surgeries.php?view={$sid}");
  }
}

$viewId = (int)($_GET['view'] ?? 0);
$detail = null; $team = []; $report = null; $addendums = [];
if ($viewId > 0) {
  $ds = $pdo->prepare('SELECT s.*, p.full_name patient_name, p.mrn, d.full_name doctor_name, st.name surgery_name, o.name or_name, o.code or_code FROM surgeries s JOIN patients p ON p.id=s.patient_id JOIN doctors d ON d.id=s.lead_doctor_id JOIN surgery_types st ON st.id=s.surgery_type_id JOIN operating_rooms o ON o.id=s.operating_room_id WHERE s.id=?');
  $ds->execute([$viewId]);
  $detail = $ds->fetch() ?: null;
  if ($detail) {
    $tm = $pdo->prepare('SELECT t.*, u.full_name FROM surgery_team t JOIN users u ON u.id=t.user_id WHERE t.surgery_id=?');
    $tm->execute([$viewId]);
    $team = $tm->fetchAll();
    $rp = $pdo->prepare('SELECT * FROM surgery_reports WHERE surgery_id=?');
    $rp->execute([$viewId]);
    $report = $rp->fetch() ?: null;
    if ($report) {
      $ad = $pdo->prepare('SELECT a.*, u.full_name FROM surgery_report_addendums a JOIN users u ON u.id=a.author_user_id WHERE a.surgery_report_id=? ORDER BY a.created_at');
      $ad->execute([(int)$report['id']]);
      $addendums = $ad->fetchAll();
    }
  }
}

$surgeries = $pdo->query('SELECT s.*, p.full_name patient_name, d.full_name doctor_name, st.name surgery_name, o.code or_code FROM surgeries s JOIN patients p ON p.id=s.patient_id JOIN doctors d ON d.id=s.lead_doctor_id JOIN surgery_types st ON st.id=s.surgery_type_id JOIN operating_rooms o ON o.id=s.operating_room_id ORDER BY s.scheduled_at DESC LIMIT 40')->fetchAll();
$patientsList = $pdo->query('SELECT id, full_name, mrn FROM patients ORDER BY id DESC LIMIT 150')->fetchAll();
$doctorsList  = $pdo->query('SELECT id, full_name FROM doctors WHERE is_active=1 ORDER BY full_name')->fetchAll();
$ors          = $pdo->query('SELECT * FROM operating_rooms ORDER BY code')->fetchAll();
$stypes       = $pdo->query('SELECT * FROM surgery_types ORDER BY name')->fetchAll();
$staffUsers   = $pdo->query("SELECT DISTINCT u.id, u.full_name FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE r.is_staff=1 ORDER BY u.full_name")->fetchAll();

render_header('العمليات الجراحية', 'surgeries.php', 'يدير كل طبيب عملياته · الفريق المشارك قراءة وتوثيق مساعد · قفل التقارير المعتمدة');
?>

<?php if ($detail):
  $isLead = (active_role() === 'admin' || $myDocId === (int)$detail['lead_doctor_id']);
  $repLocked = $report && (int)$report['is_signed'] === 1;
  $myTeamEntry = null;
  foreach ($team as $tm) { if ((int)$tm['user_id'] === (int)$_SESSION['user_id']) $myTeamEntry = $tm; }
?>
  <div class="mb-4"><a href="surgeries.php" class="hms-btn hms-btn-ghost hms-btn-sm">العودة لقائمة العمليات</a></div>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-7 space-y-5">
      <div class="hms-card p-6">
        <div class="flex items-start justify-between mb-4">
          <div>
            <h2 class="text-base font-bold text-slate-900"><?= e($detail['surgery_name']) ?></h2>
            <p class="text-xs text-slate-500 font-mono-num"><?= e($detail['surgery_code']) ?> · <?= e($detail['patient_name']) ?> · <?= e($detail['or_code']) ?> · <?= fmt_dt($detail['scheduled_at']) ?></p>
          </div>
          <?= badge((string)$detail['status']) ?>
        </div>

        <form method="post" class="space-y-3">
          <?= csrf_field() ?><input type="hidden" name="action" value="save_report"><input type="hidden" name="surgery_id" value="<?= (int)$detail['id'] ?>">
          <div><label class="hms-label">ملخص الإجراء الجراحي *</label><textarea name="procedure_summary" rows="3" class="hms-textarea" required <?= !$isLead || $repLocked ? 'disabled' : '' ?>><?= e($report['procedure_summary'] ?? '') ?></textarea></div>
          <div><label class="hms-label">النتائج والملاحظات داخل العملية</label><textarea name="findings" rows="2" class="hms-textarea" <?= !$isLead || $repLocked ? 'disabled' : '' ?>><?= e($report['findings'] ?? '') ?></textarea></div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div><label class="hms-label">المضاعفات</label><textarea name="complications" rows="2" class="hms-textarea" <?= !$isLead || $repLocked ? 'disabled' : '' ?>><?= e($report['complications'] ?? '') ?></textarea></div>
            <div><label class="hms-label">تعليمات ما بعد العملية</label><textarea name="post_op_instructions" rows="2" class="hms-textarea" <?= !$isLead || $repLocked ? 'disabled' : '' ?>><?= e($report['post_op_instructions'] ?? '') ?></textarea></div>
          </div>
          <?php if ($isLead && !$repLocked): ?>
            <div class="flex justify-end gap-2 pt-2">
              <button type="submit" class="hms-btn hms-btn-secondary">حفظ مسودة</button>
              <button type="submit" name="sign_now" value="1" class="hms-btn hms-btn-primary magic-shimmer-btn" onclick="return confirm('اعتماد وقفل التقرير الجراحي نهائياً؟')">
                <?= icon('lock', 'w-4 h-4') ?> اعتماد وقفل التقرير
              </button>
            </div>
          <?php elseif ($repLocked): ?>
            <div class="text-xs text-emerald-700 font-medium flex items-center gap-1.5"><?= icon('lock', 'w-3.5 h-3.5') ?> معتمد ومقفل بتاريخ <?= fmt_dt($report['signed_at']) ?> — التعديلات عبر Addendum فقط.</div>
          <?php endif; ?>
        </form>
      </div>

      <?php if ($repLocked): ?>
        <div class="hms-card p-6 space-y-3">
          <h3 class="text-sm font-bold text-slate-900">ملاحق التقرير الجراحي (Addendums)</h3>
          <?php foreach ($addendums as $ad): ?>
            <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 text-xs"><div class="flex justify-between text-slate-500 mb-1"><strong><?= e($ad['full_name']) ?></strong><span class="font-mono-num"><?= fmt_dt($ad['created_at']) ?></span></div><p class="text-slate-800"><?= nl2br(e($ad['note'])) ?></p></div>
          <?php endforeach; ?>
          <?php if ($isLead || $myTeamEntry): ?>
            <form method="post" class="space-y-2 pt-2">
              <?= csrf_field() ?><input type="hidden" name="action" value="add_report_addendum"><input type="hidden" name="surgery_id" value="<?= (int)$detail['id'] ?>"><input type="hidden" name="surgery_report_id" value="<?= (int)$report['id'] ?>">
              <textarea name="note" rows="2" class="hms-textarea" placeholder="إضافة ملحق توضيحي..." required></textarea>
              <button class="hms-btn hms-btn-primary hms-btn-sm" type="submit">إضافة Addendum</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="lg:col-span-5 space-y-5">
      <div class="hms-card p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">الفريق الجراحي المشارك</h3>
        <div class="text-xs text-slate-600 p-2.5 rounded-lg bg-teal-50/70 border border-teal-100">الطبيب المنشئ / المسؤول: <strong><?= e($detail['doctor_name']) ?></strong></div>
        <?php foreach ($team as $tm): ?>
          <div class="p-2.5 rounded-lg bg-slate-50 border border-slate-100 text-xs space-y-1">
            <div class="flex justify-between"><strong><?= e($tm['full_name']) ?></strong><span class="text-slate-500"><?= e($tm['team_role']) ?></span></div>
            <?php if (!empty($tm['assistant_note'])): ?><p class="text-slate-600">توثيق مساعد: <?= e($tm['assistant_note']) ?></p><?php endif; ?>
          </div>
        <?php endforeach; ?>

        <?php if ($isLead): ?>
          <form method="post" class="space-y-2 pt-2 border-t border-slate-100">
            <?= csrf_field() ?><input type="hidden" name="action" value="add_team_member"><input type="hidden" name="surgery_id" value="<?= (int)$detail['id'] ?>">
            <select name="user_id" class="hms-select text-xs"><?php foreach ($staffUsers as $su): ?><option value="<?= (int)$su['id'] ?>"><?= e($su['full_name']) ?></option><?php endforeach; ?></select>
            <select name="team_role" class="hms-select text-xs">
              <option value="assistant_surgeon">جراح مساعد</option>
              <option value="anesthesiologist">طبيب تخدير</option>
              <option value="scrub_nurse">ممرض عمليات</option>
              <option value="observer">مراقب</option>
            </select>
            <button type="submit" class="hms-btn hms-btn-secondary w-full hms-btn-sm">إضافة للفريق</button>
          </form>
        <?php endif; ?>

        <?php if ($myTeamEntry): ?>
          <form method="post" class="space-y-2 pt-2 border-t border-slate-100">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_assistant_note"><input type="hidden" name="surgery_id" value="<?= (int)$detail['id'] ?>">
            <label class="hms-label">توثيقي المساعد (قراءة وملاحظات مساعدة فقط)</label>
            <textarea name="assistant_note" rows="2" class="hms-textarea text-xs"><?= e($myTeamEntry['assistant_note'] ?? '') ?></textarea>
            <button type="submit" class="hms-btn hms-btn-secondary w-full hms-btn-sm">حفظ ملاحظتي</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php else: ?>
  <div class="flex justify-end mb-5">
    <?php if ($canManage): ?>
      <button type="button" data-modal-open="new-surg-modal" class="hms-btn hms-btn-primary magic-shimmer-btn"><?= icon('plus', 'w-4 h-4') ?> جدولة عملية جراحية</button>
    <?php endif; ?>
  </div>

  <div class="hms-card overflow-hidden">
    <div class="hms-table-wrap">
      <table class="hms-table">
        <thead><tr><th>الرمز</th><th>العملية</th><th>المريض</th><th>الطبيب</th><th>الغرفة</th><th>الموعد</th><th>الموافقة المسبقة</th><th>الحالة</th><th></th></tr></thead>
        <tbody>
          <?php if (!$surgeries): ?><tr><td colspan="9" class="text-center py-10 text-slate-500">لا توجد عمليات مسجلة.</td></tr><?php else: foreach ($surgeries as $s): ?>
            <tr>
              <td class="font-mono-num text-xs"><?= e($s['surgery_code']) ?></td>
              <td class="font-medium"><?= e($s['surgery_name']) ?></td>
              <td><?= e($s['patient_name']) ?></td>
              <td class="text-xs"><?= e($s['doctor_name']) ?></td>
              <td class="font-mono-num text-xs"><?= e($s['or_code']) ?></td>
              <td class="font-mono-num text-xs"><?= fmt_dt($s['scheduled_at']) ?></td>
              <td><?= badge((string)$s['preauth_status']) ?></td>
              <td><?= badge((string)$s['status']) ?></td>
              <td><a href="surgeries.php?view=<?= (int)$s['id'] ?>" class="hms-btn hms-btn-secondary hms-btn-sm">التفاصيل</a></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($canManage): ?>
  <div id="new-surg-modal" class="hms-modal hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
    <div class="hms-card w-full max-w-lg p-6">
      <div class="flex items-center justify-between mb-4"><h2 class="text-base font-bold">جدولة عملية جراحية</h2><button type="button" data-modal-close class="p-1.5 rounded-lg hover:bg-slate-100"><?= icon('x', 'w-5 h-5') ?></button></div>
      <form method="post" class="space-y-3.5">
        <?= csrf_field() ?><input type="hidden" name="action" value="create_surgery">
        <div><label class="hms-label">المريض *</label><select name="patient_id" class="hms-select" required><?php foreach ($patientsList as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['full_name']) ?> (<?= e($p['mrn']) ?>)</option><?php endforeach; ?></select></div>
        <div><label class="hms-label">الطبيب المسؤول *</label><select name="lead_doctor_id" class="hms-select" required><?php foreach ($doctorsList as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $myDocId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['full_name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="hms-label">نوع العملية *</label><select name="surgery_type_id" class="hms-select" required><?php foreach ($stypes as $st): ?><option value="<?= (int)$st['id'] ?>"><?= e($st['name']) ?> (<?= money($st['base_price']) ?>)</option><?php endforeach; ?></select></div>
        <div><label class="hms-label">غرفة العمليات *</label><select name="operating_room_id" class="hms-select" required><?php foreach ($ors as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['code']) ?> — <?= e($o['name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="hms-label">التاريخ والوقت *</label><input type="datetime-local" name="scheduled_at" class="hms-input font-mono-num" value="<?= date('Y-m-d\T09:00', strtotime('+1 day')) ?>" required></div>
        <div><label class="hms-label">ملاحظات قبل العملية</label><textarea name="pre_op_notes" rows="2" class="hms-textarea"></textarea></div>
        <div class="flex justify-end gap-2 pt-2"><button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button><button type="submit" class="hms-btn hms-btn-primary">تأكيد الجدولة</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>
<?php endif; ?>
<?php render_footer();
