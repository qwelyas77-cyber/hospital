<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_auth(true);

$forced = !empty($_SESSION['must_change_password']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  $current = (string)($_POST['current_password'] ?? '');
  $newPass = (string)($_POST['new_password'] ?? '');
  $confirm = (string)($_POST['confirm_password'] ?? '');

  $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
  $stmt->execute([(int)$_SESSION['user_id']]);
  $hash = (string)$stmt->fetchColumn();

  if (!password_verify($current, $hash)) {
    $error = 'كلمة المرور الحالية غير صحيحة';
  } elseif (strlen($newPass) < 8 || !preg_match('/[A-Za-z]/', $newPass) || !preg_match('/\d/', $newPass)) {
    $error = 'يجب أن تتكون كلمة المرور الجديدة من 8 أحرف على الأقل وتحتوي على حروف وأرقام';
  } elseif ($newPass !== $confirm) {
    $error = 'تأكيد كلمة المرور غير مطابق';
  } elseif (password_verify($newPass, $hash)) {
    $error = 'اختر كلمة مرور جديدة تختلف عن الحالية';
  } else {
    $newHash = password_hash($newPass, PASSWORD_DEFAULT);
    $upd = db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?');
    $upd->execute([$newHash, (int)$_SESSION['user_id']]);
    $_SESSION['must_change_password'] = false;
    audit_log('update', 'user', (int)$_SESSION['user_id'], 'تغيير كلمة المرور بنجاح');
    flash('success', 'تم تحديث كلمة المرور بنجاح.');
    redirect(active_role() === 'patient' ? 'patient_portal.php' : 'index.php');
  }
}

render_header('تغيير كلمة المرور', '', $forced ? 'إلزامي قبل المتابعة عند أول دخول' : 'تحديث بيانات الأمان لحسابك');
?>
<div class="max-w-md mx-auto mt-6 blur-fade">
  <div class="hms-card p-6 sm:p-7">
    <?php if ($forced): ?>
      <div class="mb-5 p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex gap-2.5">
        <?= icon('lock', 'w-4 h-4 mt-0.5') ?>
        <span>أنت تستخدم كلمة مرور مؤقتة. لأمان ملفك الطبي، يجب تعيين كلمة مرور دائمة الآن قبل الدخول إلى البوابة.</span>
      </div>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="mb-4 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" class="space-y-4">
      <?= csrf_field() ?>
      <div>
        <label class="hms-label">كلمة المرور الحالية / المؤقتة</label>
        <input type="password" name="current_password" class="hms-input" required>
      </div>
      <div>
        <label class="hms-label">كلمة المرور الجديدة (8+ أحرف وأرقام)</label>
        <input type="password" name="new_password" class="hms-input" minlength="8" required>
      </div>
      <div>
        <label class="hms-label">تأكيد كلمة المرور الجديدة</label>
        <input type="password" name="confirm_password" class="hms-input" minlength="8" required>
      </div>
      <button type="submit" class="hms-btn hms-btn-primary magic-shimmer-btn w-full">حفظ كلمة المرور الجديدة</button>
    </form>
  </div>
</div>
<?php render_footer();
