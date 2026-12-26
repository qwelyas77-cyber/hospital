<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('patients.view');
$pdo = db();
$canManage = has_perm('patients.manage');
$tempCreds = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'create_patient') {
    $fullName = trim((string)($_POST['full_name'] ?? ''));
    $gender   = ($_POST['gender'] ?? '') === 'female' ? 'female' : 'male';
    $blood    = in_array($_POST['blood_type'] ?? 'unknown', BLOOD_TYPES, true) ? (string)$_POST['blood_type'] : 'unknown';

    if ($fullName === '') {
      flash('error', 'الاسم الكامل للمريض مطلوب');
      redirect('patients.php?new=1');
    }

    $mrn = generate_mrn();
    $stmt = $pdo->prepare(
      'INSERT INTO patients (mrn, full_name, national_id, birth_date, gender, phone, emergency_contact, address, blood_type, allergies, chronic_conditions, notes)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
      $mrn,
      $fullName,
      trim((string)($_POST['national_id'] ?? '')) ?: null,
      trim((string)($_POST['birth_date'] ?? '')) ?: null,
      $gender,
      trim((string)($_POST['phone'] ?? '')) ?: null,
      trim((string)($_POST['emergency_contact'] ?? '')) ?: null,
      trim((string)($_POST['address'] ?? '')) ?: null,
      $blood,
      trim((string)($_POST['allergies'] ?? '')) ?: null,
      trim((string)($_POST['chronic_conditions'] ?? '')) ?: null,
      trim((string)($_POST['notes'] ?? '')) ?: null,
    ]);
    $newId = (int)$pdo->lastInsertId();
    audit_log('create', 'patient', $newId, "تسجيل مريض جديد برقم ملف {$mrn}");
    flash('success', "تم تسجيل المريض بنجاح. رقم الملف الطبي (MRN): {$mrn}");
    redirect("patient.php?id={$newId}");
  }

  if ($act === 'activate_portal') {
    $patientId = (int)($_POST['patient_id'] ?? 0);
    $username  = trim((string)($_POST['username'] ?? ''));

    $ps = $pdo->prepare('SELECT * FROM patients WHERE id = ?');
    $ps->execute([$patientId]);
    $pat = $ps->fetch();

    if (!$pat) {
      flash('error', 'المريض غير موجود');
      redirect('patients.php');
    }
    if (!empty($pat['user_id'])) {
      flash('warning', 'حساب بوابة المريض مفعّل بالفعل لهذا الملف.');
      redirect("patient.php?id={$patientId}");
    }
    if ($username === '' || !preg_match('/^[A-Za-z0-9_.-]{4,40}$/', $username)) {
      flash('error', 'اسم المستخدم يجب أن يكون 4-40 حرفاً إنجليزياً أو رقماً');
      redirect("patient.php?id={$patientId}");
    }

    $chk = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $chk->execute([$username]);
    if ($chk->fetchColumn()) {
      flash('error', 'اسم المستخدم مستخدم بالفعل، اختر اسماً آخر.');
      redirect("patient.php?id={$patientId}");
    }

    $tempPass = generate_temp_password(10);
    $roleId = (int)$pdo->query("SELECT id FROM roles WHERE code='patient'")->fetchColumn();

    try {
      $pdo->beginTransaction();
      $uStmt = $pdo->prepare(
        'INSERT INTO users (username, full_name, phone, password_hash, is_active, must_change_password)
         VALUES (?, ?, ?, ?, 1, 1)'
      );
      $uStmt->execute([$username, $pat['full_name'], $pat['phone'], password_hash($tempPass, PASSWORD_DEFAULT)]);
      $uid = (int)$pdo->lastInsertId();

      $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $roleId]);
      $pdo->prepare('UPDATE patients SET user_id = ? WHERE id = ?')->execute([$uid, $patientId]);
      $pdo->commit();

      audit_log('create', 'patient_portal', $patientId, "تفعيل بوابة المريض وربطها بالحساب {$username} (must_change_password=1)");
      $_SESSION['one_time_creds'] = [
        'patient_name' => $pat['full_name'],
        'mrn'          => $pat['mrn'],
        'username'     => $username,
        'temp_pass'    => $tempPass,
      ];
      redirect("patient.php?id={$patientId}");
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', 'تعذر تفعيل حساب البوابة: ' . $ex->getMessage());
      redirect("patient.php?id={$patientId}");
    }
  }
}

$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$offset = ($page - 1) * $perPage;

$where = '1=1';
$params = [];
if ($q !== '') {
  $where = '(p.full_name LIKE ? OR p.mrn LIKE ? OR p.phone LIKE ? OR p.national_id LIKE ?)';
  $like = "%{$q}%";
  $params = [$like, $like, $like, $like];
}

$cnt = $pdo->prepare("SELECT COUNT(*) FROM patients p WHERE {$where}");
$cnt->execute($params);
$total = (int)$cnt->fetchColumn();

$sql = "SELECT p.*, u.username portal_user, ic.name insurance_name
        FROM patients p
        LEFT JOIN users u ON u.id = p.user_id
        LEFT JOIN patient_insurance pi ON pi.id = (
          SELECT pi2.id FROM patient_insurance pi2
          WHERE pi2.patient_id = p.id AND pi2.is_active = 1 AND pi2.expires_at >= CURDATE()
          ORDER BY pi2.expires_at DESC LIMIT 1
        )
        LEFT JOIN insurance_companies ic ON ic.id = pi.insurance_company_id
        WHERE {$where}
        ORDER BY p.id DESC
        LIMIT {$perPage} OFFSET {$offset}";
$st = $pdo->prepare($sql);
$st->execute($params);
$patients = $st->fetchAll();

$openNew = !empty($_GET['new']) && $canManage;
render_header('المرضى والملف الطبي', 'patients.php', 'إدارة سجلات المرضى الفريدة (MRN) وتفعيل بوابة المريض عبر الاستقبال');
?>

<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5 blur-fade">
  <form method="get" class="flex items-center gap-2 flex-1 max-w-md">
    <div class="relative flex-1">
      <input name="q" value="<?= e($q) ?>" class="hms-input pr-9" placeholder="بحث بالاسم، رقم الملف MRN، الجوال، أو الهوية...">
      <span class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400"><?= icon('search', 'w-4 h-4') ?></span>
    </div>
    <button type="submit" class="hms-btn hms-btn-secondary">بحث</button>
    <?php if ($q !== ''): ?>
      <a href="patients.php" class="hms-btn hms-btn-ghost">مسح</a>
    <?php endif; ?>
  </form>

  <?php if ($canManage): ?>
    <button type="button" data-modal-open="new-patient-modal" class="hms-btn hms-btn-primary magic-shimmer-btn">
      <?= icon('plus', 'w-4 h-4') ?> تسجيل مريض جديد
    </button>
  <?php endif; ?>
</div>

<div class="hms-card overflow-hidden blur-fade" style="--bf-delay:60ms">
  <div class="hms-table-wrap">
    <table class="hms-table">
      <thead>
        <tr>
          <th>رقم الملف (MRN)</th>
          <th>المريض</th>
          <th>فصيلة الدم</th>
          <th>الجوال</th>
          <th>التأمين</th>
          <th>بوابة المريض</th>
          <th>إجراء</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$patients): ?>
          <tr><td colspan="7" class="text-center py-10 text-slate-500">لا توجد سجلات مطابقة.</td></tr>
        <?php else: foreach ($patients as $p): ?>
          <tr>
            <td class="font-mono-num text-xs font-medium text-teal-800"><?= e($p['mrn']) ?></td>
            <td>
              <a href="patient.php?id=<?= (int)$p['id'] ?>" class="font-semibold text-slate-900 hover:text-teal-700"><?= e($p['full_name']) ?></a>
              <div class="text-xs text-slate-500">
                <?= $p['gender'] === 'female' ? 'أنثى' : 'ذكر' ?> · <?= e(age_from_dob($p['birth_date'])) ?>
                <?php if (!empty($p['allergies'])): ?>
                  <span class="text-rose-700 font-medium"> · حساسية: <?= e($p['allergies']) ?></span>
                <?php endif; ?>
              </div>
            </td>
            <td><span class="font-mono-num text-xs px-2 py-0.5 rounded bg-slate-100 border border-slate-200"><?= e($p['blood_type'] === 'unknown' ? 'غير محدد' : $p['blood_type']) ?></span></td>
            <td class="font-mono-num text-xs text-slate-600"><?= e($p['phone'] ?: '—') ?></td>
            <td class="text-xs text-slate-700"><?= e($p['insurance_name'] ?: 'نقدي') ?></td>
            <td>
              <?php if (!empty($p['portal_user'])): ?>
                <?= badge('active', 'مفعّلة: ' . $p['portal_user']) ?>
              <?php else: ?>
                <span class="text-xs text-slate-400">غير مفعّلة</span>
              <?php endif; ?>
            </td>
            <td>
              <a href="patient.php?id=<?= (int)$p['id'] ?>" class="hms-btn hms-btn-secondary hms-btn-sm">فتح الملف</a>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php render_pagination($total, $page, $perPage, $q !== '' ? ['q' => $q] : []); ?>

<?php if ($canManage): ?>
<div id="new-patient-modal" class="hms-modal <?= $openNew ? '' : 'hidden' ?> fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
  <div class="hms-card w-full max-w-2xl max-h-[92vh] overflow-y-auto p-6">
    <div class="flex items-center justify-between mb-5">
      <div>
        <h2 class="text-base font-bold text-slate-900">تسجيل مريض جديد</h2>
        <p class="text-xs text-slate-500">يتم توليد رقم الملف الطبي الفريد (MRN) تلقائياً</p>
      </div>
      <button type="button" data-modal-close class="p-1.5 rounded-lg hover:bg-slate-100"><?= icon('x', 'w-5 h-5') ?></button>
    </div>

    <form method="post" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_patient">
      <div class="sm:col-span-2">
        <label class="hms-label">الاسم الكامل *</label>
        <input name="full_name" class="hms-input" required>
      </div>
      <div>
        <label class="hms-label">رقم الهوية الوطنية</label>
        <input name="national_id" class="hms-input font-mono-num">
      </div>
      <div>
        <label class="hms-label">رقم الجوال</label>
        <input name="phone" class="hms-input font-mono-num" placeholder="05xxxxxxxx">
      </div>
      <div>
        <label class="hms-label">تاريخ الميلاد</label>
        <input type="date" name="birth_date" class="hms-input">
      </div>
      <div>
        <label class="hms-label">الجنس *</label>
        <select name="gender" class="hms-select">
          <option value="male">ذكر</option>
          <option value="female">أنثى</option>
        </select>
      </div>
      <div>
        <label class="hms-label">فصيلة الدم</label>
        <select name="blood_type" class="hms-select">
          <?php foreach (BLOOD_TYPES as $bt): ?>
            <option value="<?= e($bt) ?>"><?= $bt === 'unknown' ? 'غير محددة' : e($bt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="hms-label">جهة اتصال للطوارئ</label>
        <input name="emergency_contact" class="hms-input" placeholder="الاسم - الرقم">
      </div>
      <div class="sm:col-span-2">
        <label class="hms-label">الحساسية (دوائية / غذائية)</label>
        <input name="allergies" class="hms-input" placeholder="مثال: البنسلين">
      </div>
      <div class="sm:col-span-2">
        <label class="hms-label">الأمراض المزمنة</label>
        <input name="chronic_conditions" class="hms-input" placeholder="مثال: سكري، ضغط دم">
      </div>
      <div class="sm:col-span-2">
        <label class="hms-label">العنوان</label>
        <input name="address" class="hms-input">
      </div>
      <div class="sm:col-span-2 flex justify-end gap-2 pt-2">
        <button type="button" data-modal-close class="hms-btn hms-btn-secondary">إلغاء</button>
        <button type="submit" class="hms-btn hms-btn-primary magic-shimmer-btn">حفظ وتوليد MRN</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php render_footer();
