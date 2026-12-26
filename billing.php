<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('billing.view');
$pdo = db();
$canManage = has_perm('billing.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'add_payment') {
    $invId  = (int)($_POST['invoice_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $method = (string)($_POST['method'] ?? 'cash');
    if ($invId > 0 && $amount > 0) {
      $pdo->beginTransaction();
      try {
        $payNo = generate_code('PAY', 'payments', 'payment_number');
        $pdo->prepare('INSERT INTO payments (payment_number, invoice_id, amount, method, reference, received_by) VALUES (?, ?, ?, ?, ?, ?)')
          ->execute([$payNo, $invId, $amount, $method, trim((string)($_POST['reference'] ?? '')) ?: null, (int)$_SESSION['user_id']]);
        recalc_invoice($invId);
        $pdo->commit();
        audit_log('payment', 'invoice', $invId, "تحصيل دفعة {$payNo} بقيمة {$amount}");
        flash('success', "تم تسجيل الدفعة ({$payNo}) وتحديث حالة الفاتورة تلقائياً.");
      } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', $ex->getMessage());
      }
    }
    redirect('billing.php');
  }

  if ($act === 'add_policy') {
    $pdo->prepare('INSERT INTO patient_insurance (patient_id, insurance_company_id, policy_number, plan_tier, expires_at, is_active) VALUES (?, ?, ?, ?, ?, 1)')
      ->execute([(int)$_POST['patient_id'], (int)$_POST['insurance_company_id'], trim((string)$_POST['policy_number']), trim((string)$_POST['plan_tier']) ?: 'أساسي', (string)$_POST['expires_at']]);
    flash('success', 'تم ربط وثيقة التأمين بملف المريض.');
    redirect('billing.php?tab=insurance');
  }

  if ($act === 'submit_claim') {
    $invId = (int)($_POST['invoice_id'] ?? 0);
    $invStmt = $pdo->prepare('SELECT i.*, pi.insurance_company_id FROM invoices i JOIN patient_insurance pi ON pi.id=i.patient_insurance_id WHERE i.id=?');
    $invStmt->execute([$invId]);
    $inv = $invStmt->fetch();
    if ($inv && (float)$inv['insurance_share'] > 0) {
      $cNo = generate_code('CLM', 'insurance_claims', 'claim_number');
      $pdo->prepare('INSERT INTO insurance_claims (claim_number, invoice_id, insurance_company_id, patient_id, claimed_amount, status) VALUES (?, ?, ?, ?, ?, "pending")')
        ->execute([$cNo, $invId, (int)$inv['insurance_company_id'], (int)$inv['patient_id'], (float)$inv['insurance_share']]);
      flash('success', "تم رفع مطالبة التأمين ({$cNo}).");
    } else {
      flash('error', 'لا توجد حصة تأمين صالحة لرفع مطالبة.');
    }
    redirect('billing.php?tab=claims');
  }

  if ($act === 'decide_claim') {
    $cid = (int)($_POST['claim_id'] ?? 0);
    $st  = ($_POST['status'] ?? '') === 'approved' ? 'approved' : 'rejected';
    $amt = $st === 'approved' ? (float)($_POST['approved_amount'] ?? 0) : 0.0;
    $pdo->prepare('UPDATE insurance_claims SET status=?, approved_amount=?, decision_notes=?, decided_at=NOW() WHERE id=?')
      ->execute([$st, $amt, trim((string)($_POST['decision_notes'] ?? '')) ?: null, $cid]);
    flash('success', 'تم تحديث حالة المطالبة التأمينية.');
    redirect('billing.php?tab=claims');
  }
}

$tab = (string)($_GET['tab'] ?? 'invoices');
$invoices = $pdo->query(
  'SELECT i.*, p.full_name patient_name, p.mrn
   FROM invoices i JOIN patients p ON p.id=i.patient_id
   ORDER BY i.created_at DESC LIMIT 60'
)->fetchAll();

$companies = $pdo->query('SELECT * FROM insurance_companies ORDER BY name')->fetchAll();
$policies  = $pdo->query('SELECT pi.*, p.full_name patient_name, p.mrn, ic.name company_name FROM patient_insurance pi JOIN patients p ON p.id=pi.patient_id JOIN insurance_companies ic ON ic.id=pi.insurance_company_id ORDER BY pi.created_at DESC LIMIT 40')->fetchAll();
$claims    = $pdo->query('SELECT c.*, p.full_name patient_name, ic.name company_name, i.invoice_number FROM insurance_claims c JOIN patients p ON p.id=c.patient_id JOIN insurance_companies ic ON ic.id=c.insurance_company_id JOIN invoices i ON i.id=c.invoice_id ORDER BY c.submitted_at DESC LIMIT 40')->fetchAll();
$patientsList = $pdo->query('SELECT id, full_name, mrn FROM patients ORDER BY id DESC LIMIT 150')->fetchAll();

render_header('الفوترة والتأمين الطبي', 'billing.php', 'فصل حصة المريض عن حصة التأمين · الدفعات الجزئية والكلية · مطالبات الشركات');
?>

<div class="flex flex-wrap gap-2 mb-5 border-b border-slate-200 pb-3">
  <?php foreach (['invoices' => 'الفواتير والدفعات', 'insurance' => 'التأمين والوثائق', 'claims' => 'مطالبات التأمين'] as $k => $lbl):
    $cls = $tab === $k ? 'bg-teal-700 text-white' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50'; ?>
    <a href="?tab=<?= $k ?>" class="px-3.5 py-2 rounded-lg text-xs font-medium <?= $cls ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'invoices'): ?>
  <div class="hms-card overflow-hidden">
    <div class="hms-table-wrap">
      <table class="hms-table">
        <thead><tr><th>رقم الفاتورة</th><th>المريض</th><th>الإجمالي</th><th>حصة التأمين</th><th>حصة المريض</th><th>المدفوع</th><th>الحالة</th><th>إجراء</th></tr></thead>
        <tbody>
          <?php if (!$invoices): ?><tr><td colspan="8" class="text-center py-10 text-slate-500">لا توجد فواتير مسجلة.</td></tr><?php else: foreach ($invoices as $inv):
            $remaining = max(0, (float)$inv['patient_share'] - (float)$inv['paid_amount']); ?>
            <tr>
              <td class="font-mono-num text-xs"><?= e($inv['invoice_number']) ?><div class="text-[10px] text-slate-400"><?= (int)$inv['is_finalized'] === 1 ? 'نهائية' : 'جارية (رقود)' ?></div></td>
              <td><a href="patient.php?id=<?= (int)$inv['patient_id'] ?>" class="font-medium text-slate-900 hover:text-teal-700"><?= e($inv['patient_name']) ?></a></td>
              <td class="font-mono-num text-xs"><?= money($inv['total_amount']) ?></td>
              <td class="font-mono-num text-xs text-teal-700"><?= money($inv['insurance_share']) ?></td>
              <td class="font-mono-num text-xs font-semibold"><?= money($inv['patient_share']) ?></td>
              <td class="font-mono-num text-xs text-emerald-700"><?= money($inv['paid_amount']) ?></td>
              <td><?= badge((string)$inv['status']) ?></td>
              <td class="whitespace-nowrap">
                <div class="flex gap-1.5">
                  <?php if ($canManage && $remaining > 0): ?>
                    <button type="button" data-modal-open="pay-<?= (int)$inv['id'] ?>" class="hms-btn hms-btn-primary hms-btn-sm">تحصيل</button>
                  <?php endif; ?>
                  <?php if ($canManage && (float)$inv['insurance_share'] > 0 && !empty($inv['patient_insurance_id'])): ?>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="submit_claim"><input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>"><button class="hms-btn hms-btn-secondary hms-btn-sm" type="submit">رفع مطالبة</button></form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php if ($canManage && $remaining > 0): ?>
            <div id="pay-<?= (int)$inv['id'] ?>" class="hms-modal hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
              <div class="hms-card w-full max-w-sm p-6">
                <div class="flex justify-between items-center mb-4"><h3 class="font-bold text-sm">تحصيل دفعة — <?= e($inv['invoice_number']) ?></h3><button type="button" data-modal-close class="p-1 rounded hover:bg-slate-100"><?= icon('x', 'w-4 h-4') ?></button></div>
                <form method="post" class="space-y-3">
                  <?= csrf_field() ?><input type="hidden" name="action" value="add_payment"><input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
                  <div><label class="hms-label">المبلغ (المتبقي: <?= money($remaining) ?>)</label><input type="number" step="0.01" name="amount" value="<?= number_format($remaining, 2, '.', '') ?>" max="<?= number_format($remaining, 2, '.', '') ?>" class="hms-input font-mono-num" required></div>
                  <div><label class="hms-label">طريقة الدفع</label><select name="method" class="hms-select"><option value="cash">نقدي</option><option value="card">بطاقة / مدى</option><option value="transfer">تحويل بنكي</option></select></div>
                  <div><label class="hms-label">رقم المرجع</label><input name="reference" class="hms-input font-mono-num"></div>
                  <div class="flex justify-end gap-2 pt-2"><button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button><button type="submit" class="hms-btn hms-btn-primary">تأكيد التحصيل</button></div>
                </form>
              </div>
            </div>
            <?php endif; ?>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php elseif ($tab === 'insurance'): ?>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="<?= $canManage ? 'lg:col-span-8' : 'lg:col-span-12' ?> hms-card overflow-hidden">
      <div class="px-5 py-3 border-b border-slate-100 text-sm font-semibold">وثائق تأمين المرضى</div>
      <table class="hms-table">
        <thead><tr><th>المريض</th><th>الشركة</th><th>رقم البوليصة</th><th>الفئة</th><th>الانتهاء</th></tr></thead>
        <tbody>
          <?php foreach ($policies as $pol): ?>
            <tr><td class="font-medium"><?= e($pol['patient_name']) ?></td><td><?= e($pol['company_name']) ?></td><td class="font-mono-num text-xs"><?= e($pol['policy_number']) ?></td><td class="text-xs"><?= e($pol['plan_tier']) ?></td><td class="font-mono-num text-xs"><?= fmt_date($pol['expires_at']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($canManage): ?>
      <form method="post" class="lg:col-span-4 hms-card p-5 space-y-3 h-fit">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_policy">
        <h3 class="text-sm font-semibold">ربط وثيقة تأمين لمريض</h3>
        <select name="patient_id" class="hms-select"><?php foreach ($patientsList as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['full_name']) ?></option><?php endforeach; ?></select>
        <select name="insurance_company_id" class="hms-select"><?php foreach ($companies as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select>
        <input name="policy_number" class="hms-input font-mono-num" placeholder="رقم البوليصة" required>
        <input name="plan_tier" class="hms-input" placeholder="الفئة (ذهبي / فضي / أساسي)">
        <input type="date" name="expires_at" class="hms-input" required>
        <button type="submit" class="hms-btn hms-btn-primary w-full">حفظ الوثيقة</button>
      </form>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="hms-card overflow-hidden">
    <table class="hms-table">
      <thead><tr><th>رقم المطالبة</th><th>الفاتورة</th><th>المريض</th><th>الشركة</th><th>المبلغ المطالب</th><th>المعتمد</th><th>الحالة</th><th>قرار</th></tr></thead>
      <tbody>
        <?php if (!$claims): ?><tr><td colspan="8" class="text-center py-8 text-slate-500">لا توجد مطالبات مسجلة.</td></tr><?php else: foreach ($claims as $cl): ?>
          <tr>
            <td class="font-mono-num text-xs"><?= e($cl['claim_number']) ?></td>
            <td class="font-mono-num text-xs"><?= e($cl['invoice_number']) ?></td>
            <td><?= e($cl['patient_name']) ?></td>
            <td class="text-xs"><?= e($cl['company_name']) ?></td>
            <td class="font-mono-num text-xs"><?= money($cl['claimed_amount']) ?></td>
            <td class="font-mono-num text-xs"><?= $cl['approved_amount'] !== null ? money($cl['approved_amount']) : '—' ?></td>
            <td><?= badge((string)$cl['status']) ?></td>
            <td>
              <?php if ($canManage && $cl['status'] === 'pending'): ?>
                <div class="flex gap-1">
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="decide_claim"><input type="hidden" name="claim_id" value="<?= (int)$cl['id'] ?>"><input type="hidden" name="status" value="approved"><input type="hidden" name="approved_amount" value="<?= (float)$cl['claimed_amount'] ?>"><button class="hms-btn hms-btn-primary hms-btn-sm">موافقة</button></form>
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="decide_claim"><input type="hidden" name="claim_id" value="<?= (int)$cl['id'] ?>"><input type="hidden" name="status" value="rejected"><button class="hms-btn hms-btn-danger hms-btn-sm">رفض</button></form>
                </div>
              <?php else: ?>—<?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
<?php render_footer();
