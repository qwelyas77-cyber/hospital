<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';

require_perm('reports.view');
$pdo = db();

$from = trim((string)($_GET['from'] ?? date('Y-m-01')));
$to   = trim((string)($_GET['to'] ?? date('Y-m-d')));

$revStmt = $pdo->prepare(
  'SELECT COALESCE(SUM(total_amount),0) total, COALESCE(SUM(insurance_share),0) ins, COALESCE(SUM(patient_share),0) pat, COALESCE(SUM(paid_amount),0) paid
   FROM invoices WHERE DATE(created_at) BETWEEN ? AND ? AND status <> "void"'
);
$revStmt->execute([$from, $to]);
$rev = $revStmt->fetch();

$docPerf = $pdo->prepare(
  'SELECT d.full_name, d.specialty, COUNT(a.id) total_appts, SUM(CASE WHEN a.status="completed" THEN 1 ELSE 0 END) completed
   FROM doctors d LEFT JOIN appointments a ON a.doctor_id=d.id AND DATE(a.visit_at) BETWEEN ? AND ?
   GROUP BY d.id ORDER BY completed DESC'
);
$docPerf->execute([$from, $to]);
$docRows = $docPerf->fetchAll();

if (($_GET['export'] ?? '') === 'csv') {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="hms_report_' . $from . '_' . $to . '.csv"');
  echo "\xEF\xBB\xBF";
  $out = fopen('php://output', 'w');
  fputcsv($out, ['الطبيب', 'التخصص', 'إجمالي المواعيد', 'المكتملة']);
  foreach ($docRows as $dr) fputcsv($out, [$dr['full_name'], $dr['specialty'], $dr['total_appts'], $dr['completed']]);
  fclose($out);
  exit;
}

render_header('التقارير والتحليلات', 'reports.php', 'ملخص الأداء المالي، التأمين الطبي، وإحصائيات العيادات');
?>

<form method="get" class="no-print hms-card p-4 mb-5 flex flex-wrap items-end gap-3 blur-fade">
  <div><label class="hms-label">من تاريخ</label><input type="date" name="from" value="<?= e($from) ?>" class="hms-input font-mono-num"></div>
  <div><label class="hms-label">إلى تاريخ</label><input type="date" name="to" value="<?= e($to) ?>" class="hms-input font-mono-num"></div>
  <button type="submit" class="hms-btn hms-btn-primary">تحديث التقرير</button>
  <a href="?from=<?= e($from) ?>&to=<?= e($to) ?>&export=csv" class="hms-btn hms-btn-secondary"><?= icon('download', 'w-4 h-4') ?> تصدير CSV</a>
  <button type="button" onclick="window.print()" class="hms-btn hms-btn-ghost"><?= icon('printer', 'w-4 h-4') ?> طباعة</button>
</form>

<section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
  <div class="magic-card p-5"><div class="text-xs text-slate-500 mb-1">إجمالي الفوترة</div><div class="text-2xl font-bold tabular-nums"><?= money($rev['total']) ?></div></div>
  <div class="magic-card p-5"><div class="text-xs text-slate-500 mb-1">حصة التأمين الطبي</div><div class="text-2xl font-bold text-teal-700 tabular-nums"><?= money($rev['ins']) ?></div></div>
  <div class="magic-card p-5"><div class="text-xs text-slate-500 mb-1">حصة المرضى</div><div class="text-2xl font-bold text-slate-800 tabular-nums"><?= money($rev['pat']) ?></div></div>
  <div class="magic-card p-5"><div class="text-xs text-slate-500 mb-1">المحصل فعلياً</div><div class="text-2xl font-bold text-emerald-700 tabular-nums"><?= money($rev['paid']) ?></div></div>
</section>

<div class="hms-card overflow-hidden">
  <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold">أداء الأطباء والعيادات خلال الفترة</h3></div>
  <table class="hms-table">
    <thead><tr><th>الطبيب</th><th>التخصص</th><th>إجمالي المواعيد</th><th>الزيارات المكتملة</th></tr></thead>
    <tbody>
      <?php foreach ($docRows as $dr): ?>
        <tr><td class="font-medium"><?= e($dr['full_name']) ?></td><td class="text-xs text-slate-600"><?= e($dr['specialty']) ?></td><td class="font-mono-num"><?= (int)$dr['total_appts'] ?></td><td class="font-mono-num font-semibold text-teal-800"><?= (int)$dr['completed'] ?></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php render_footer();
