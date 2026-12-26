<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_auth();
$uid = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf();
  if (($_POST['action'] ?? '') === 'read_all') {
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$uid]);
    flash('success', 'تم تحديد جميع الإشعارات كمقروءة.');
  } elseif (!empty($_POST['id'])) {
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([(int)$_POST['id'], $uid]);
  }
  redirect('notifications.php');
}

$stmt = db()->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 60');
$stmt->execute([$uid]);
$items = $stmt->fetchAll();

render_header('الإشعارات', 'notifications.php', 'تنبيهات المواعيد والنتائج والوصفات والمطالبات');
?>
<div class="flex items-center justify-between mb-5 blur-fade">
  <p class="text-sm text-slate-600">إجمالي الإشعارات المعروضة: <strong class="tabular-nums"><?= count($items) ?></strong></p>
  <?php if ($items): ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="read_all">
      <button type="submit" class="hms-btn hms-btn-secondary hms-btn-sm"><?= icon('check', 'w-4 h-4') ?> تحديد الكل كمقروء</button>
    </form>
  <?php endif; ?>
</div>

<div class="hms-card divide-y divide-slate-100 blur-fade">
  <?php if (!$items): ?>
    <div class="p-10 text-center text-sm text-slate-500">لا توجد إشعارات حالياً.</div>
  <?php else: foreach ($items as $n): ?>
    <div class="p-4 sm:p-5 flex items-start justify-between gap-4 magic-list-item <?= (int)$n['is_read'] === 0 ? 'bg-teal-50/40' : '' ?>">
      <div class="min-w-0 space-y-1">
        <div class="flex items-center gap-2">
          <?php if ((int)$n['is_read'] === 0): ?>
            <span class="magic-badge-dot bg-teal-600"></span>
          <?php endif; ?>
          <h3 class="text-sm font-semibold text-slate-900"><?= e($n['title']) ?></h3>
        </div>
        <p class="text-sm text-slate-600"><?= e($n['message']) ?></p>
        <div class="text-xs text-slate-400 font-mono-num"><?= fmt_dt($n['created_at']) ?></div>
      </div>
      <div class="flex items-center gap-2 shrink-0">
        <?php if (!empty($n['link'])): ?>
          <a href="<?= e($n['link']) ?>" class="hms-btn hms-btn-secondary hms-btn-sm">فتح</a>
        <?php endif; ?>
        <?php if ((int)$n['is_read'] === 0): ?>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
            <button type="submit" class="hms-btn hms-btn-ghost hms-btn-sm">تمت القراءة</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; endif; ?>
</div>
<?php render_footer();
