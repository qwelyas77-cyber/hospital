<?php
declare(strict_types=1);

function nav_items_for_role(): array
{
  $role = active_role();
  if ($role === 'patient') {
    return [
      ['patient_portal.php', 'بوابتي الصحية', 'heart-pulse', true],
      ['notifications.php',  'الإشعارات',     'bell',        true],
    ];
  }

  $items = [
    ['index.php',        'لوحة التحكم',        'layout-grid', true],
    ['patients.php',     'المرضى والملف الطبي', 'users',      has_perm('patients.view')],
    ['appointments.php', 'العيادات والمواعيد',  'calendar',   has_perm('appointments.view')],
    ['doctors.php',      'الأطباء والمناوبات',  'stethoscope',has_perm('doctors.view')],
    ['wards.php',        'الرقود والأسرّة',     'bed',        has_perm('wards.view')],
    ['surgeries.php',    'العمليات الجراحية',   'scissors',   has_perm('surgeries.view')],
    ['lab.php',          'المختبر والأشعة',     'flask',      has_perm('lab.view')],
    ['pharmacy.php',     'الصيدلية والمخزون',   'pill',       has_perm('pharmacy.view')],
    ['billing.php',      'الفوترة والتأمين',    'receipt',    has_perm('billing.view')],
    ['reports.php',      'التقارير',            'bar-chart',  has_perm('reports.view')],
    ['admin.php',        'الإدارة والصلاحيات',  'shield',     has_perm('admin.manage') || has_perm('audit.view')],
  ];
  return array_values(array_filter($items, fn($it) => $it[3]));
}

function render_head_assets(string $title): void
{
  echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head>';
  echo '<meta charset="utf-8">';
  echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
  echo '<title>' . e($title) . ' | شفاء HMS</title>';
  echo '<link rel="preconnect" href="https://fonts.googleapis.com">';
  echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
  echo '<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&display=swap" rel="stylesheet">';
  echo '<script src="https://cdn.tailwindcss.com"></script>';
  echo '<script>tailwind.config={theme:{extend:{fontFamily:{sans:["IBM Plex Sans Arabic","system-ui","sans-serif"],mono:["IBM Plex Mono","monospace"]}}}}</script>';
  echo '<link rel="stylesheet" href="assets/css/hms.css">';
  echo '</head>';
}

function render_header(string $title, string $activePage = '', string $subtitle = ''): void
{
  if (!headers_sent()) {
    header('Cache-Control: no-store, private');
  }
  $activePage = $activePage ?: basename($_SERVER['SCRIPT_NAME'] ?? '');
  $user = current_user();
  $unread = unread_notifications_count();
  $navItems = $user ? nav_items_for_role() : [];

  render_head_assets($title);
  echo '<body class="bg-slate-50 text-slate-900 min-h-screen">';

  if ($user) {
    // Mobile backdrop
    echo '<div id="hms-sidebar-backdrop" class="hidden fixed inset-0 bg-slate-900/40 backdrop-blur-[2px] z-40 lg:hidden no-print"></div>';

    echo '<div class="min-h-screen flex">';

    // Sidebar (RTL Right Side)
    echo '<aside id="hms-sidebar" class="no-print fixed lg:sticky top-0 right-0 z-50 h-screen w-64 bg-white border-l border-slate-200 flex flex-col translate-x-full lg:translate-x-0 transition-transform duration-200 motion-reduce:transition-none shrink-0">';
    echo '<div class="h-16 px-5 border-b border-slate-200 flex items-center justify-between">';
    echo '<a href="' . (active_role() === 'patient' ? 'patient_portal.php' : 'index.php') . '" class="flex items-center gap-2.5 text-slate-900 no-underline">';
    echo '<span class="w-9 h-9 rounded-xl bg-teal-700 text-white flex items-center justify-center shadow-sm">' . icon('activity', 'w-5 h-5') . '</span>';
    echo '<div class="leading-tight"><div class="font-bold text-sm tracking-tight">شفاء HMS</div><div class="text-[11px] text-slate-500">نظام إدارة المستشفى</div></div>';
    echo '</a>';
    echo '<button type="button" id="hms-close-mobile" onclick="document.getElementById(\'hms-sidebar-backdrop\').click()" class="lg:hidden p-1.5 rounded-lg text-slate-500 hover:bg-slate-100" aria-label="إغلاق القائمة">' . icon('x', 'w-5 h-5') . '</button>';
    echo '</div>';

    echo '<nav class="flex-1 overflow-y-auto px-3 py-4 space-y-1" aria-label="القائمة الرئيسية">';
    foreach ($navItems as [$href, $label, $ico]) {
      $isActive = ($activePage === $href);
      echo '<a href="' . e($href) . '" class="hms-nav-link' . ($isActive ? ' is-active' : '') . '">'
        . icon($ico, 'w-[18px] h-[18px]') . '<span>' . e($label) . '</span></a>';
    }
    echo '</nav>';

    // User Card in Sidebar Footer
    echo '<div class="p-3 border-t border-slate-200 bg-slate-50/70">';
    echo '<div class="flex items-center gap-2.5 px-2 py-1.5 mb-2">';
    echo '<div class="w-8 h-8 rounded-full bg-teal-100 text-teal-800 flex items-center justify-center font-semibold text-xs shrink-0">'
      . e(mb_substr($user['full_name'], 0, 1, 'UTF-8')) . '</div>';
    echo '<div class="min-w-0 flex-1">';
    echo '<div class="text-xs font-semibold text-slate-900 truncate">' . e($user['full_name']) . '</div>';
    echo '<div class="text-[11px] text-teal-700 truncate">' . e(ROLE_LABELS[$user['active_role']] ?? $user['active_role']) . '</div>';
    echo '</div></div>';
    echo '<div class="flex gap-1.5">';
    echo '<a href="change_password.php" class="flex-1 hms-btn hms-btn-secondary hms-btn-sm text-xs" title="تغيير كلمة المرور">' . icon('key', 'w-3.5 h-3.5') . '<span>كلمة المرور</span></a>';
    echo '<a href="logout.php" class="hms-btn hms-btn-ghost hms-btn-sm text-rose-700 hover:bg-rose-50 text-xs" title="تسجيل الخروج">' . icon('log-out', 'w-3.5 h-3.5') . '</a>';
    echo '</div></div></aside>';

    // Main Content Area
    echo '<div class="flex-1 min-w-0 flex flex-col">';

    // Sticky Topbar
    echo '<header class="no-print sticky top-0 z-30 h-16 bg-white/90 backdrop-blur border-b border-slate-200 px-4 lg:px-8 flex items-center justify-between gap-4">';
    echo '<div class="flex items-center gap-3 min-w-0">';
    echo '<button type="button" id="hms-menu-btn" class="lg:hidden p-2 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50" aria-label="فتح القائمة">' . icon('menu', 'w-5 h-5') . '</button>';
    echo '<div class="min-w-0">';
    echo '<h1 class="text-base lg:text-lg font-semibold text-slate-900 truncate">' . e($title) . '</h1>';
    if ($subtitle !== '') {
      echo '<p class="text-xs text-slate-500 truncate hidden sm:block">' . e($subtitle) . '</p>';
    }
    echo '</div></div>';

    echo '<div class="flex items-center gap-2.5 shrink-0">';

    // Active Role Switcher (if user has multiple roles)
    if (count($user['roles']) > 1) {
      echo '<form method="post" action="switch_role.php" class="flex items-center gap-1.5">' . csrf_field();
      echo '<select name="role" onchange="this.form.submit()" class="hms-select py-1.5 text-xs bg-slate-50 border-slate-200 w-auto" aria-label="تبديل الدور النشط">';
      foreach ($user['roles'] as $r) {
        $sel = ($r['code'] === $user['active_role']) ? ' selected' : '';
        echo '<option value="' . e($r['code']) . '"' . $sel . '>الدور: ' . e($r['name_ar']) . '</option>';
      }
      echo '</select></form>';
    }

    // Notifications Bell
    echo '<a href="notifications.php" class="relative p-2 rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-colors motion-reduce:transition-none" aria-label="الإشعارات">';
    echo icon('bell', 'w-[18px] h-[18px]');
    if ($unread > 0) {
      echo '<span class="absolute -top-1 -left-1 min-w-[18px] h-[18px] px-1 rounded-full bg-teal-700 text-white text-[10px] font-semibold flex items-center justify-center tabular-nums">' . ($unread > 99 ? '99+' : $unread) . '</span>';
    }
    echo '</a>';

    echo '</div></header>';

    echo '<main class="flex-1 p-4 lg:p-8 max-w-[1440px] w-full mx-auto">';
  } else {
    echo '<main class="min-h-screen flex flex-col">';
  }

  // Flash Alerts
  foreach (pop_flashes() as $f) {
    $styles = [
      'success' => 'bg-emerald-50 border-emerald-200 text-emerald-900',
      'error'   => 'bg-rose-50 border-rose-200 text-rose-900',
      'warning' => 'bg-amber-50 border-amber-200 text-amber-900',
      'info'    => 'bg-sky-50 border-sky-200 text-sky-900',
    ];
    $cls = $styles[$f['type']] ?? $styles['info'];
    echo '<div data-flash-box role="alert" class="mb-5 px-4 py-3 rounded-xl border text-sm flex items-center justify-between gap-3 blur-fade ' . $cls . '">';
    echo '<span>' . e($f['message']) . '</span>';
    echo '<button type="button" data-dismiss-flash class="p-1 rounded hover:bg-black/5" aria-label="إغلاق">' . icon('x', 'w-4 h-4') . '</button></div>';
  }
}

function render_footer(): void
{
  if (is_logged_in()) {
    echo '</main></div></div>';
  } else {
    echo '</main>';
  }
  echo '<script src="assets/js/hms.js"></script>';
  echo '</body></html>';
}
