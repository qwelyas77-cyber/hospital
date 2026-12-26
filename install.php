<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/seed.php';

$messages = [];
$error = '';
$installed = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  try {
    $pdo = new PDO(
      'mysql:host=' . DB_HOST . ';charset=utf8mb4',
      DB_USER,
      DB_PASS,
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $sqlFile = HMS_ROOT . '/database.sql';
    if (!is_file($sqlFile)) {
      throw new RuntimeException('ملف database.sql غير موجود');
    }
    $sql = file_get_contents($sqlFile);
    $pdo->exec($sql);

    $pdo->exec('USE `' . DB_NAME . '`');
    $messages = hms_seed($pdo);
    $installed = true;
  } catch (Throwable $ex) {
    $error = 'تعذر تثبيت قاعدة البيانات: ' . $ex->getMessage();
  }
}

$dbReady = false;
try {
  $dbReady = has_schema();
} catch (Throwable) {
  $dbReady = false;
}

render_head_assets('تثبيت النظام');
?>
<body class="min-h-screen bg-slate-50 magic-dot-bg flex items-center justify-center p-4">
  <div class="w-full max-w-xl blur-fade">
    <div class="magic-border-beam shadow-xl shadow-slate-900/5">
      <div class="magic-border-beam-inner p-7 sm:p-9">
        <div class="flex items-center gap-3 mb-6">
          <span class="w-11 h-11 rounded-xl bg-teal-700 text-white flex items-center justify-center">
            <?= icon('activity', 'w-6 h-6') ?>
          </span>
          <div>
            <h1 class="text-xl font-bold text-slate-900">تثبيت نظام شفاء HMS</h1>
            <p class="text-xs text-slate-500">إنشاء جداول قاعدة البيانات (InnoDB) وتهيئة الأدوار والبيانات الأولية</p>
          </div>
        </div>

        <?php if ($error): ?>
          <div class="mb-5 p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-900 text-sm">
            <?= e($error) ?>
            <p class="mt-2 text-xs text-rose-700">تأكد من تشغيل خدمتي Apache و MySQL من لوحة تحكم XAMPP.</p>
          </div>
        <?php endif; ?>

        <?php if ($installed): ?>
          <div class="mb-5 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm space-y-1.5">
            <div class="font-semibold flex items-center gap-2"><?= icon('check', 'w-4 h-4') ?> اكتمل التثبيت بنجاح!</div>
            <?php foreach ($messages as $m): ?>
              <p class="text-xs text-emerald-800"><?= e($m) ?></p>
            <?php endforeach; ?>
          </div>
          <a href="login.php" class="hms-btn hms-btn-primary magic-shimmer-btn w-full py-2.5">الانتقال إلى تسجيل الدخول</a>
        <?php else: ?>
          <div class="mb-6 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700 space-y-2">
            <div class="flex justify-between">
              <span class="text-slate-500">حالة المخطط الحالية:</span>
              <span class="font-semibold <?= $dbReady ? 'text-emerald-700' : 'text-amber-700' ?>">
                <?= $dbReady ? 'جاهز ومُثبّت' : 'غير مُثبّت بعد' ?>
              </span>
            </div>
            <div class="flex justify-between">
              <span class="text-slate-500">قاعدة البيانات:</span>
              <span class="font-mono-num text-xs bg-white px-2 py-0.5 rounded border border-slate-200"><?= e(DB_NAME) ?> @ <?= e(DB_HOST) ?></span>
            </div>
            <p class="text-xs text-slate-500 pt-1">عملية التثبيت آمنة (Idempotent) وتُنشئ 8 أدوار، 26 صلاحية، وبيانات تجريبية متكاملة دون حذف السجلات الموجودة.</p>
          </div>

          <form method="post" class="space-y-3">
            <?= csrf_field() ?>
            <button type="submit" class="hms-btn hms-btn-primary magic-shimmer-btn w-full py-2.5">
              <?= icon('refresh', 'w-4 h-4') ?>
              <span><?= $dbReady ? 'تحديث وتهيئة البيانات الأولية' : 'بدء تثبيت قاعدة البيانات الآن' ?></span>
            </button>
            <?php if ($dbReady): ?>
              <a href="login.php" class="hms-btn hms-btn-secondary w-full py-2.5">دخول إلى النظام</a>
            <?php endif; ?>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <script src="assets/js/hms.js"></script>
</body></html>
