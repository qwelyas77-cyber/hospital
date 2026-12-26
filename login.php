<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

if (!has_schema()) {
  redirect('install.php');
}

if (is_logged_in()) {
  redirect(active_role() === 'patient' ? 'patient_portal.php' : 'index.php');
}

$error = '';
if (!empty($_GET['timeout'])) {
  $error = 'انتهت جلستك تلقائياً بسبب الخمول. يرجى تسجيل الدخول مجدداً.';
}

$now = time();
if (isset($_SESSION['locked_until']) && (int)$_SESSION['locked_until'] > $now) {
  $mins = (int)ceil(((int)$_SESSION['locked_until'] - $now) / 60);
  $error = "تم إيقاف المحاولات مؤقتاً بسبب محاولات خاطئة متكررة. حاول بعد {$mins} دقيقة.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  $username = trim((string)($_POST['username'] ?? ''));
  $password = (string)($_POST['password'] ?? '');

  if ($username === '' || $password === '') {
    $error = 'يرجى إدخال اسم المستخدم وكلمة المرور';
  } else {
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if ($user && (int)$user['is_active'] === 1 && password_verify($password, (string)$user['password_hash'])) {
      unset($_SESSION['login_attempts'], $_SESSION['locked_until']);
      complete_user_login($user);
      if (!empty($_SESSION['must_change_password'])) {
        redirect('change_password.php');
      }
      redirect(active_role() === 'patient' ? 'patient_portal.php' : 'index.php');
    }

    $_SESSION['login_attempts'] = ((int)($_SESSION['login_attempts'] ?? 0)) + 1;
    if ($_SESSION['login_attempts'] >= 5) {
      $_SESSION['locked_until'] = $now + 60;
      $_SESSION['login_attempts'] = 0;
      $error = 'محاولات دخول فاشلة متكررة. يرجى الانتظار دقيقة واحدة.';
    } else {
      $error = ($user && (int)$user['is_active'] === 0)
        ? 'هذا الحساب معطّل. تواصل مع مدير النظام.'
        : 'اسم المستخدم أو كلمة المرور غير صحيحة';
    }
  }
}

$demoAccounts = [
  ['مدير النظام',   'admin'],
  ['الاستقبال',     'reception'],
  ['طبيب',          'dr_khalid'],
  ['ممرض',          'nurse_amal'],
  ['فني مختبر',     'lab_omar'],
  ['صيدلي',         'pharm_reem'],
  ['محاسب',         'acc_faisal'],
  ['مريض (البوابة)','pat_ali'],
];

render_head_assets('تسجيل الدخول');
?>
<body class="min-h-screen bg-slate-50 magic-dot-bg flex items-center justify-center p-4">
  <div class="w-full max-w-4xl grid lg:grid-cols-12 gap-6 items-center">

    <!-- Left/Right Brand Column (RTL) -->
    <div class="lg:col-span-5 space-y-5 blur-fade">
      <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-teal-50 border border-teal-200 text-teal-800 text-xs font-medium">
        <span class="magic-badge-dot bg-teal-600"></span>
        <span>منصة تشغيل سريرية متكاملة</span>
      </div>
      <div class="space-y-2.5">
        <h1 class="text-3xl font-bold tracking-tight text-slate-900 leading-tight">
          شفاء <span class="text-teal-700">HMS</span>
        </h1>
        <p class="text-sm text-slate-600 leading-relaxed">
          إدارة موحّدة للمرضى، الملف الطبي الإلكتروني، العيادات، الرقود والأسرّة، العمليات الجراحية، المختبر والأشعة، الصيدلية، والفوترة والتأمين الطبي.
        </p>
      </div>

      <div class="hms-card p-4 space-y-2.5">
        <div class="flex items-center justify-between text-xs">
          <span class="font-semibold text-slate-700">حسابات العرض التجريبي</span>
          <span class="font-mono-num bg-slate-100 text-slate-700 px-2 py-0.5 rounded">Hms@2026</span>
        </div>
        <div class="grid grid-cols-2 gap-1.5">
          <?php foreach ($demoAccounts as [$label, $uname]): ?>
            <button type="button"
              onclick="document.getElementById('login-user').value='<?= e($uname) ?>';document.getElementById('login-pass').value='Hms@2026';"
              class="text-right px-2.5 py-1.5 rounded-lg border border-slate-200 bg-slate-50/70 hover:bg-teal-50 hover:border-teal-200 transition-colors motion-reduce:transition-none text-xs">
              <div class="font-medium text-slate-800"><?= e($label) ?></div>
              <div class="font-mono-num text-[11px] text-slate-500"><?= e($uname) ?></div>
            </button>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Login Card with Magic UI Border Beam -->
    <div class="lg:col-span-7 blur-fade" style="--bf-delay: 80ms">
      <div class="magic-border-beam shadow-xl shadow-slate-900/5 max-w-md mx-auto w-full">
        <div class="magic-border-beam-inner p-7 sm:p-8">
          <div class="flex items-center gap-3 mb-6">
            <span class="w-10 h-10 rounded-xl bg-teal-700 text-white flex items-center justify-center">
              <?= icon('activity', 'w-5 h-5') ?>
            </span>
            <div>
              <h2 class="text-lg font-bold text-slate-900">تسجيل الدخول</h2>
              <p class="text-xs text-slate-500">ادخل ببيانات الموظف أو حساب بوابة المريض</p>
            </div>
          </div>

          <?php if ($error): ?>
            <div class="mb-5 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-start gap-2" role="alert">
              <?= icon('alert-triangle', 'w-4 h-4 mt-0.5') ?>
              <span><?= e($error) ?></span>
            </div>
          <?php endif; ?>

          <form method="post" class="space-y-4">
            <?= csrf_field() ?>
            <div>
              <label for="login-user" class="hms-label">اسم المستخدم</label>
              <input id="login-user" name="username" class="hms-input" autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>" placeholder="مثال: dr_khalid" required>
            </div>
            <div>
              <label for="login-pass" class="hms-label">كلمة المرور</label>
              <input id="login-pass" type="password" name="password" class="hms-input" autocomplete="current-password" placeholder="••••••••" required>
            </div>
            <button type="submit" class="hms-btn hms-btn-primary magic-shimmer-btn w-full py-2.5">
              <span>دخول إلى البوابة</span>
              <?= icon('arrow-left', 'w-4 h-4') ?>
            </button>
          </form>

          <p class="mt-5 text-[11px] text-slate-500 text-center leading-relaxed">
            لا يُسمح بالتسجيل الذاتي للمرضى. يُفعَّل حساب بوابة المريض عبر موظف الاستقبال وربطه برقم الملف الطبي (MRN).
          </p>
        </div>
      </div>
    </div>

  </div>
  <script src="assets/js/hms.js"></script>
</body></html>
