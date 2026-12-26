<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('pharmacy.view');
$pdo = db();
$canManage = has_perm('pharmacy.manage');
$canDispense = has_perm('pharmacy.dispense');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'add_batch' && $canManage) {
    $medId = (int)($_POST['medicine_id'] ?? 0);
    $bno   = trim((string)($_POST['batch_number'] ?? ''));
    $qty   = max(1, (int)($_POST['quantity'] ?? 1));
    $cost  = (float)($_POST['cost_price'] ?? 0);
    $exp   = (string)($_POST['expiry_date'] ?? '');

    try {
      $pdo->beginTransaction();
      $pdo->prepare('INSERT INTO medicine_batches (medicine_id, batch_number, quantity, cost_price, expiry_date) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity), cost_price = VALUES(cost_price)')
        ->execute([$medId, $bno, $qty, $cost, $exp]);
      $bidStmt = $pdo->prepare('SELECT id FROM medicine_batches WHERE medicine_id=? AND batch_number=?');
      $bidStmt->execute([$medId, $bno]);
      $batchId = (int)$bidStmt->fetchColumn();
      $pdo->prepare('INSERT INTO stock_movements (medicine_id, batch_id, movement_type, quantity_change, notes, performed_by) VALUES (?, ?, "in", ?, "توريد دفعة جديدة", ?)')
        ->execute([$medId, $batchId, $qty, (int)$_SESSION['user_id']]);
      $pdo->commit();
      flash('success', 'تم إضافة/تحديث دفعة الدواء وتوثيق حركة الإدخال.');
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', 'تعذر حفظ الدفعة: ' . $ex->getMessage());
    }
    redirect('pharmacy.php');
  }

  if ($act === 'dispense_item' && $canDispense) {
    $itemId = (int)($_POST['item_id'] ?? 0);
    try {
      $pdo->beginTransaction();
      $itStmt = $pdo->prepare('SELECT pi.*, rx.patient_id, rx.id rx_id, rx.rx_code, m.name med_name, m.unit_price FROM prescription_items pi JOIN prescriptions rx ON rx.id=pi.prescription_id JOIN medicines m ON m.id=pi.medicine_id WHERE pi.id=? FOR UPDATE');
      $itStmt->execute([$itemId]);
      $it = $itStmt->fetch();
      if (!$it || $it['status'] === 'dispensed') throw new RuntimeException('هذا البند مصروف بالفعل.');

      $needed = (int)$it['quantity'] - (int)$it['dispensed_quantity'];
      // الصرف وفق FEFO (الأقرب انتهاءً أولاً)
      $batches = $pdo->prepare('SELECT * FROM medicine_batches WHERE medicine_id=? AND quantity > 0 AND expiry_date >= CURDATE() ORDER BY expiry_date ASC FOR UPDATE');
      $batches->execute([(int)$it['medicine_id']]);
      $remaining = $needed;
      $dispensedNow = 0;

      foreach ($batches->fetchAll() as $b) {
        if ($remaining <= 0) break;
        $take = min($remaining, (int)$b['quantity']);
        $pdo->prepare('UPDATE medicine_batches SET quantity = quantity - ? WHERE id=?')->execute([$take, (int)$b['id']]);
        $pdo->prepare('INSERT INTO stock_movements (medicine_id, batch_id, movement_type, quantity_change, reference_type, reference_id, notes, performed_by) VALUES (?, ?, "dispense", ?, "prescription", ?, ?, ?)')
          ->execute([(int)$it['medicine_id'], (int)$b['id'], -$take, (int)$it['rx_id'], "صرف وصفة {$it['rx_code']}", (int)$_SESSION['user_id']]);
        $remaining -= $take;
        $dispensedNow += $take;
      }

      if ($dispensedNow === 0) throw new RuntimeException('لا تتوفر دفعة صالحة في المخزون لهذا الدواء.');

      $newDisp = (int)$it['dispensed_quantity'] + $dispensedNow;
      $newStatus = $newDisp >= (int)$it['quantity'] ? 'dispensed' : 'pending';
      $pdo->prepare('UPDATE prescription_items SET dispensed_quantity=?, status=? WHERE id=?')->execute([$newDisp, $newStatus, $itemId]);

      // تحديث حالة الوصفة
      $pend = $pdo->prepare('SELECT COUNT(*) FROM prescription_items WHERE prescription_id=? AND status<>"dispensed"');
      $pend->execute([(int)$it['rx_id']]);
      $rxStatus = ((int)$pend->fetchColumn() === 0) ? 'dispensed' : 'partial';
      $pdo->prepare('UPDATE prescriptions SET status=? WHERE id=?')->execute([$rxStatus, (int)$it['rx_id']]);

      // إصدار فاتورة الصيدلية مع حصة التأمين تلقائياً
      $lineTotal = $dispensedNow * (float)$it['unit_price'];
      $phSrv = $pdo->query("SELECT id FROM services WHERE service_type='pharmacy' LIMIT 1")->fetchColumn();
      $split = calc_insurance_split((int)$it['patient_id'], $phSrv ? (int)$phSrv : null, $lineTotal);
      $invNo = generate_code('INV', 'invoices', 'invoice_number');
      $pdo->prepare('INSERT INTO invoices (invoice_number, patient_id, patient_insurance_id, notes, issued_by) VALUES (?, ?, ?, ?, ?)')
        ->execute([$invNo, (int)$it['patient_id'], $split['pi_id'], "صرف دواء ({$it['rx_code']})", (int)$_SESSION['user_id']]);
      $invId = (int)$pdo->lastInsertId();
      $pdo->prepare('INSERT INTO invoice_items (invoice_id, service_id, description, quantity, unit_price, line_total, insurance_share, patient_share) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$invId, $phSrv ? (int)$phSrv : null, $it['med_name'], $dispensedNow, (float)$it['unit_price'], $lineTotal, $split['insurance'], $split['patient']]);
      recalc_invoice($invId);

      $pdo->commit();
      audit_log('dispense', 'prescription_item', $itemId, "صرف {$dispensedNow} من {$it['med_name']} وفق FEFO");
      flash('success', "تم صرف {$dispensedNow} وحدة من {$it['med_name']} (FEFO) وإصدار الفاتورة.");
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $ex->getMessage());
    }
    redirect('pharmacy.php');
  }
}

$tab = (string)($_GET['tab'] ?? 'rx');
$rxItems = $pdo->query(
  'SELECT pi.*, rx.rx_code, rx.status rx_status, rx.created_at, p.full_name patient_name, p.mrn, d.full_name doctor_name, m.name med_name
   FROM prescription_items pi
   JOIN prescriptions rx ON rx.id=pi.prescription_id
   JOIN patients p ON p.id=rx.patient_id
   JOIN doctors d ON d.id=rx.doctor_id
   JOIN medicines m ON m.id=pi.medicine_id
   ORDER BY FIELD(pi.status,"pending","unavailable","dispensed"), rx.created_at DESC LIMIT 50'
)->fetchAll();

$stock = $pdo->query(
  'SELECT m.*, COALESCE(SUM(CASE WHEN mb.expiry_date >= CURDATE() THEN mb.quantity ELSE 0 END),0) total_qty,
          MIN(CASE WHEN mb.quantity > 0 THEN mb.expiry_date END) nearest_expiry
   FROM medicines m LEFT JOIN medicine_batches mb ON mb.medicine_id=m.id
   GROUP BY m.id ORDER BY m.name'
)->fetchAll();

$movements = $pdo->query(
  'SELECT sm.*, m.name med_name, mb.batch_number, u.full_name user_name
   FROM stock_movements sm
   JOIN medicines m ON m.id=sm.medicine_id
   JOIN medicine_batches mb ON mb.id=sm.batch_id
   LEFT JOIN users u ON u.id=sm.performed_by
   ORDER BY sm.created_at DESC LIMIT 40'
)->fetchAll();

render_header('الصيدلية والمخزون', 'pharmacy.php', 'صرف الوصفات وفق الأقرب انتهاءً (FEFO) · إدارة الدفعات وسجل حركات المخزون');
?>

<div class="flex flex-wrap items-center justify-between gap-3 mb-5 border-b border-slate-200 pb-3">
  <div class="flex gap-2">
    <?php foreach (['rx' => 'الوصفات الطبية', 'stock' => 'المخزون والدفعات', 'movements' => 'سجل الحركات'] as $k => $lbl):
      $cls = $tab === $k ? 'bg-teal-700 text-white' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50'; ?>
      <a href="?tab=<?= $k ?>" class="px-3.5 py-2 rounded-lg text-xs font-medium <?= $cls ?>"><?= $lbl ?></a>
    <?php endforeach; ?>
  </div>
  <?php if ($canManage): ?>
    <button type="button" data-modal-open="batch-modal" class="hms-btn hms-btn-primary hms-btn-sm"><?= icon('plus', 'w-4 h-4') ?> توريد دفعة جديدة</button>
  <?php endif; ?>
</div>

<?php if ($tab === 'rx'): ?>
  <div class="hms-card overflow-hidden">
    <div class="hms-table-wrap">
      <table class="hms-table">
        <thead><tr><th>الوصفة</th><th>المريض</th><th>الدواء</th><th>الجرعة</th><th>الكمية</th><th>الحالة</th><th>إجراء</th></tr></thead>
        <tbody>
          <?php if (!$rxItems): ?><tr><td colspan="7" class="text-center py-10 text-slate-500">لا توجد وصفات مسجلة.</td></tr><?php else: foreach ($rxItems as $it): ?>
            <tr>
              <td class="font-mono-num text-xs"><?= e($it['rx_code']) ?></td>
              <td><?= e($it['patient_name']) ?><div class="text-[11px] text-slate-400 font-mono-num"><?= e($it['mrn']) ?></div></td>
              <td class="font-medium"><?= e($it['med_name']) ?></td>
              <td class="text-xs text-slate-600"><?= e($it['dosage']) ?> · <?= e($it['frequency']) ?></td>
              <td class="font-mono-num text-xs"><?= (int)$it['dispensed_quantity'] ?> / <?= (int)$it['quantity'] ?></td>
              <td><?= badge((string)$it['status']) ?></td>
              <td>
                <?php if ($canDispense && $it['status'] !== 'dispensed'): ?>
                  <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="dispense_item"><input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
                    <button type="submit" class="hms-btn hms-btn-primary hms-btn-sm">صرف (FEFO)</button>
                  </form>
                <?php else: ?><span class="text-xs text-slate-400">—</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php elseif ($tab === 'stock'): ?>
  <div class="hms-card overflow-hidden">
    <div class="hms-table-wrap">
      <table class="hms-table">
        <thead><tr><th>SKU</th><th>الدواء</th><th>الشكل</th><th>السعر</th><th>الكمية الصالحة</th><th>أقرب انتهاء</th><th>الحالة</th></tr></thead>
        <tbody>
          <?php foreach ($stock as $m):
            $low = (int)$m['total_qty'] <= (int)$m['reorder_level']; ?>
            <tr>
              <td class="font-mono-num text-xs"><?= e($m['sku']) ?></td>
              <td class="font-medium"><?= e($m['name']) ?><div class="text-[11px] text-slate-400"><?= e($m['generic_name'] ?: '') ?></div></td>
              <td class="text-xs text-slate-600"><?= e($m['form']) ?></td>
              <td class="font-mono-num text-xs"><?= money($m['unit_price']) ?></td>
              <td class="font-mono-num text-xs font-semibold"><?= (int)$m['total_qty'] ?></td>
              <td class="font-mono-num text-xs"><?= fmt_date($m['nearest_expiry']) ?></td>
              <td><?= $low ? badge('pending', 'تحت حد الطلب') : badge('available', 'متوفر') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php else: ?>
  <div class="hms-card overflow-hidden">
    <div class="hms-table-wrap">
      <table class="hms-table">
        <thead><tr><th>التاريخ</th><th>الدواء</th><th>الدفعة</th><th>نوع الحركة</th><th>التغيير</th><th>الملاحظة</th><th>المستخدم</th></tr></thead>
        <tbody>
          <?php if (!$movements): ?><tr><td colspan="7" class="text-center py-8 text-slate-500">لا توجد حركات مسجلة.</td></tr><?php else: foreach ($movements as $mv):
            $mlbl = ['in'=>'إدخال','dispense'=>'صرف','dispose'=>'إتلاف','adjust'=>'تسوية'][$mv['movement_type']] ?? $mv['movement_type']; ?>
            <tr>
              <td class="font-mono-num text-xs"><?= fmt_dt($mv['created_at']) ?></td>
              <td class="font-medium"><?= e($mv['med_name']) ?></td>
              <td class="font-mono-num text-xs"><?= e($mv['batch_number']) ?></td>
              <td><?= badge($mv['movement_type'] === 'in' ? 'available' : ($mv['movement_type'] === 'dispose' ? 'cancelled' : 'checked_in'), $mlbl) ?></td>
              <td class="font-mono-num text-xs font-semibold <?= (int)$mv['quantity_change'] >= 0 ? 'text-emerald-700' : 'text-rose-700' ?>"><?= (int)$mv['quantity_change'] >= 0 ? '+' : '' ?><?= (int)$mv['quantity_change'] ?></td>
              <td class="text-xs text-slate-600"><?= e($mv['notes'] ?: '—') ?></td>
              <td class="text-xs text-slate-500"><?= e($mv['user_name'] ?: '—') ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php if ($canManage): ?>
<div id="batch-modal" class="hms-modal hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
  <div class="hms-card w-full max-w-md p-6">
    <div class="flex justify-between items-center mb-4"><h3 class="font-bold text-base">توريد دفعة دواء جديدة</h3><button type="button" data-modal-close class="p-1 rounded hover:bg-slate-100"><?= icon('x', 'w-5 h-5') ?></button></div>
    <form method="post" class="space-y-3">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_batch">
      <div><label class="hms-label">الدواء *</label><select name="medicine_id" class="hms-select" required><?php foreach ($stock as $m): ?><option value="<?= (int)$m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach; ?></select></div>
      <div class="grid grid-cols-2 gap-2">
        <div><label class="hms-label">رقم الدفعة *</label><input name="batch_number" class="hms-input font-mono-num" required></div>
        <div><label class="hms-label">الكمية *</label><input type="number" name="quantity" min="1" class="hms-input font-mono-num" required></div>
      </div>
      <div class="grid grid-cols-2 gap-2">
        <div><label class="hms-label">سعر التكلفة</label><input type="number" step="0.01" name="cost_price" class="hms-input font-mono-num"></div>
        <div><label class="hms-label">تاريخ الانتهاء *</label><input type="date" name="expiry_date" class="hms-input font-mono-num" required></div>
      </div>
      <div class="flex justify-end gap-2 pt-2"><button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button><button type="submit" class="hms-btn hms-btn-primary">حفظ الدفعة</button></div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php render_footer();
