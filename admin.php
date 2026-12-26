<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_auth();
if (!has_perm('admin.manage') && !has_perm('audit.view')) {
  require_perm('admin.manage');
}
$pdo = db();
$canAdmin = has_perm('admin.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canAdmin) {
  verify_csrf();
  $act = (string)($_POST['action'] ?? '');

  if ($act === 'assign_role') {
    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')
      ->execute([(int)$_POST['user_id'], (int)$_POST['role_id']]);
    audit_log('update', 'user_roles', (int)$_POST['user_id'], 'إسناد دور إضافي للمستخدم');
    flash('success', 'تم إسناد الدور للمستخدم بنجاح.');
    redirect('admin.php?tab=users');
  }

  if ($act === 'toggle_user') {
    $uid = (int)$_POST['user_id'];
    if ($uid !== (int)$_SESSION['user_id']) {
      $pdo->prepare('UPDATE users SET is_active = 1 - is_active WHERE id=?')->execute([$uid]);
      audit_log('update', 'user', $uid, 'تبديل حالة تفعيل الحساب');
      flash('success', 'تم تحديث حالة المستخدم.');
    }
    redirect('admin.php?tab=users');
  }
}

$tab = (string)($_GET['tab'] ?? 'audit');
$users = $pdo->query(
  'SELECT u.*, GROUP_CONCAT(r.name_ar SEPARATOR "، ") roles_text
   FROM users u
   LEFT JOIN user_roles ur ON ur.user_id=u.id
   LEFT JOIN roles r ON r.id=ur.role_id
   GROUP BY u.id ORDER BY u.id ASC'
)->fetchAll();
$roles = $pdo->query('SELECT * FROM roles ORDER BY id ASC')->fetchAll();
$audits = $pdo->query(
  'SELECT a.*, u.username FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 80'
)->fetchAll();

render_header('الإدارة والصلاحيات والتدقيق', 'admin.php', 'إدارة المستخدمين وتعدد الأدوار وسجل التدقيق الشامل (قراءة/تعديل/حذف/تنزيل)');
?>

<div class="flex flex-wrap gap-2 mb-5 border-b border-slate-200 pb-3">
  <?php foreach (['audit' => 'سجل التدقيق الأمني', 'users' => 'المستخدمون والأدوار', 'roles' => 'الأدوار الـ 8'] as $k => $lbl):
    $cls = $tab === $k ? 'bg-teal-700 text-white' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50'; ?>
    <a href="?tab=<?= $k ?>" class="px-3.5 py-2 rounded-lg text-xs font-medium <?= $cls ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'audit'): ?>
  <div class="hms-card overflow-hidden">
    <div class="hms-table-wrap">
      <table class="hms-table">
        <thead><tr><th>الوقت</th><th>المستخدم</th><th>الدور النشط</th><th>العملية</th><th>الكيان</th><th>التفاصيل</th><th>IP</th></tr></thead>
        <tbody>
          <?php if (!$audits): ?><tr><td colspan="7" class="text-center py-8 text-slate-500">لا توجد سجلات تدقيق بعد.</td></tr><?php else: foreach ($audits as $a): ?>
            <tr>
              <td class="font-mono-num text-[11px] text-slate-500 whitespace-nowrap"><?= fmt_dt($a['created_at']) ?></td>
              <td class="font-mono-num text-xs"><?= e($a['username'] ?: '—') ?></td>
              <td class="text-xs"><?= e(ROLE_LABELS[$a['active_role'] ?? ''] ?? ($a['active_role'] ?: '—')) ?></td>
              <td><?= badge($a['action'] === 'delete' ? 'cancelled' : ($a['action'] === 'view' ? 'checked_in' : 'active'), (string)$a['action']) ?></td>
              <td class="font-mono-num text-xs"><?= e($a['entity_type']) ?> <?= $a['entity_id'] ? '#' . (int)$a['entity_id'] : '' ?></td>
              <td class="text-xs text-slate-700 max-w-xs truncate"><?= e($a['details'] ?: '—') ?></td>
              <td class="font-mono-num text-[11px] text-slate-400"><?= e($a['ip_address'] ?: '—') ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php elseif ($tab === 'users'): ?>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-8 hms-card overflow-hidden">
      <table class="hms-table">
        <thead><tr><th>المستخدم</th><th>الأدوار المسندة</th><th>الحالة</th><th>إجراء</th></tr></thead>
        <tbody>
          <?php foreach ($users as $u): ?>
            <tr>
              <td><div class="font-medium"><?= e($u['full_name']) ?></div><div class="font-mono-num text-[11px] text-slate-400"><?= e($u['username']) ?></div></td>
              <td class="text-xs text-slate-700"><?= e($u['roles_text'] ?: '—') ?></td>
              <td><?= badge((int)$u['is_active'] === 1 ? 'active' : 'cancelled', (int)$u['is_active'] === 1 ? 'نشط' : 'معطّل') ?></td>
              <td>
                <?php if ($canAdmin && (int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="hms-btn hms-btn-secondary hms-btn-sm" type="submit"><?= (int)$u['is_active'] === 1 ? 'تعطيل' : 'تفعيل' ?></button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($canAdmin): ?>
      <form method="post" class="lg:col-span-4 hms-card p-5 space-y-3 h-fit">
        <?= csrf_field() ?><input type="hidden" name="action" value="assign_role">
        <h3 class="text-sm font-semibold">إسناد دور إضافي لمستخدم</h3>
        <p class="text-xs text-slate-500">يمكن للمستخدم امتلاك أكثر من دور وتبديل الدور النشط داخل الجلسة.</p>
        <select name="user_id" class="hms-select"><?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"><?= e($u['full_name']) ?></option><?php endforeach; ?></select>
        <select name="role_id" class="hms-select"><?php foreach ($roles as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['name_ar']) ?></option><?php endforeach; ?></select>
        <button type="submit" class="hms-btn hms-btn-primary w-full">إسناد الدور</button>
      </form>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
    <?php foreach ($roles as $r): ?>
      <div class="magic-card p-5 space-y-2">
        <div class="font-bold text-sm text-slate-900"><?= e($r['name_ar']) ?></div>
        <div class="font-mono-num text-[11px] text-teal-700"><?= e($r['code']) ?></div>
        <p class="text-xs text-slate-600 leading-relaxed"><?= e($r['description']) ?></p>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php render_footer();
