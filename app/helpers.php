<?php
declare(strict_types=1);

const BLOOD_TYPES = ['A+','A-','B+','B-','AB+','AB-','O+','O-','unknown'];
const WEEKDAYS_AR = ['الأحد','الإثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];

function generate_code(string $prefix, string $table, string $column): string
{
  $year = date('Y');
  $like = "{$prefix}-{$year}-%";
  $stmt = db()->prepare("SELECT `$column` FROM `$table` WHERE `$column` LIKE ? ORDER BY id DESC LIMIT 1");
  $stmt->execute([$like]);
  $last = (string)$stmt->fetchColumn();
  $seq = 1;
  if ($last && preg_match('/(\d+)$/', $last, $m)) {
    $seq = ((int)$m[1]) + 1;
  }
  return sprintf('%s-%s-%04d', $prefix, $year, $seq);
}

function generate_mrn(): string
{
  return generate_code('MRN', 'patients', 'mrn');
}

function generate_temp_password(int $length = 10): string
{
  $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789@#';
  $out = '';
  $max = strlen($chars) - 1;
  for ($i = 0; $i < $length; $i++) {
    $out .= $chars[random_int(0, $max)];
  }
  return $out;
}

function money(float|int|string|null $amount): string
{
  return number_format((float)$amount, 2) . ' ر.س';
}

function fmt_dt(?string $dt): string
{
  if (!$dt) return '—';
  $t = strtotime($dt);
  return $t ? date('Y/m/d H:i', $t) : e($dt);
}

function fmt_date(?string $d): string
{
  if (!$d) return '—';
  $t = strtotime($d);
  return $t ? date('Y/m/d', $t) : e($d);
}

function age_from_dob(?string $dob): string
{
  if (!$dob) return '—';
  try {
    $diff = (new DateTime($dob))->diff(new DateTime('today'));
    return $diff->y . ' سنة';
  } catch (Throwable) {
    return '—';
  }
}

function badge(string $key, ?string $customLabel = null): string
{
  $map = [
    // المواعيد
    'pending'          => ['قيد الانتظار', 'bg-amber-50 text-amber-800 border-amber-200'],
    'checked_in'       => ['تم الحضور', 'bg-sky-50 text-sky-800 border-sky-200'],
    'completed'        => ['مكتمل', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'cancelled'        => ['ملغي', 'bg-rose-50 text-rose-800 border-rose-200'],
    // الزيارات
    'open'             => ['مفتوحة', 'bg-slate-100 text-slate-700 border-slate-200'],
    'in_progress'      => ['جارية', 'bg-teal-50 text-teal-800 border-teal-200'],
    'admitted'         => ['تم التنويم', 'bg-indigo-50 text-indigo-800 border-indigo-200'],
    // الأسرّة والرقود
    'available'        => ['متاح', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'occupied'         => ['مشغول', 'bg-rose-50 text-rose-800 border-rose-200'],
    'maintenance'      => ['صيانة', 'bg-amber-50 text-amber-800 border-amber-200'],
    'in_use'           => ['قيد الاستخدام', 'bg-sky-50 text-sky-800 border-sky-200'],
    'active'           => ['نشط', 'bg-teal-50 text-teal-800 border-teal-200'],
    'discharged'       => ['تم الخروج', 'bg-slate-100 text-slate-700 border-slate-200'],
    // العمليات والمختبر
    'scheduled'        => ['مجدول', 'bg-sky-50 text-sky-800 border-sky-200'],
    'ordered'          => ['مطلوب', 'bg-amber-50 text-amber-800 border-amber-200'],
    'sample_collected' => ['تم سحب العينة', 'bg-sky-50 text-sky-800 border-sky-200'],
    'processing'       => ['قيد التحليل', 'bg-indigo-50 text-indigo-800 border-indigo-200'],
    'routine'          => ['روتيني', 'bg-slate-100 text-slate-700 border-slate-200'],
    'urgent'           => ['عاجل', 'bg-rose-50 text-rose-800 border-rose-200'],
    'normal'           => ['طبيعي', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'abnormal'         => ['غير طبيعي', 'bg-amber-50 text-amber-800 border-amber-200'],
    'critical'         => ['حرج', 'bg-rose-100 text-rose-900 border-rose-300'],
    // الصيدلية
    'partial'          => ['جزئي', 'bg-amber-50 text-amber-800 border-amber-200'],
    'dispensed'        => ['تم الصرف', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'unavailable'      => ['غير متوفر', 'bg-rose-50 text-rose-800 border-rose-200'],
    // الفوترة والتأمين
    'unpaid'           => ['غير مدفوعة', 'bg-rose-50 text-rose-800 border-rose-200'],
    'paid'             => ['مدفوعة', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'void'             => ['ملغاة', 'bg-slate-100 text-slate-600 border-slate-200'],
    'approved'         => ['موافق عليه', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'rejected'         => ['مرفوض', 'bg-rose-50 text-rose-800 border-rose-200'],
    'not_required'     => ['لا يتطلب موافقة', 'bg-slate-100 text-slate-600 border-slate-200'],
  ];
  [$label, $cls] = $map[$key] ?? [$key, 'bg-slate-100 text-slate-700 border-slate-200'];
  if ($customLabel !== null) $label = $customLabel;
  return '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border whitespace-nowrap ' . $cls . '">' . e($label) . '</span>';
}

/** حساب حصة التأمين وحصة المريض لبند فاتورة */
function calc_insurance_split(int $patientId, ?int $serviceId, float $lineTotal): array
{
  $stmt = db()->prepare(
    'SELECT pi.id AS pi_id, pi.insurance_company_id
     FROM patient_insurance pi
     WHERE pi.patient_id = ? AND pi.is_active = 1 AND pi.expires_at >= CURDATE()
     ORDER BY pi.expires_at DESC LIMIT 1'
  );
  $stmt->execute([$patientId]);
  $policy = $stmt->fetch();

  if (!$policy || !$serviceId) {
    return ['pi_id' => $policy ? (int)$policy['pi_id'] : null, 'insurance' => 0.0, 'patient' => round($lineTotal, 2), 'requires_preauth' => 0];
  }

  $covStmt = db()->prepare(
    'SELECT coverage_percentage, coverage_limit, requires_preauth
     FROM insurance_coverage
     WHERE insurance_company_id = ? AND service_id = ? LIMIT 1'
  );
  $covStmt->execute([(int)$policy['insurance_company_id'], $serviceId]);
  $cov = $covStmt->fetch();

  if (!$cov) {
    return ['pi_id' => (int)$policy['pi_id'], 'insurance' => 0.0, 'patient' => round($lineTotal, 2), 'requires_preauth' => 0];
  }

  $insShare = $lineTotal * ((float)$cov['coverage_percentage'] / 100.0);
  if ($cov['coverage_limit'] !== null && $insShare > (float)$cov['coverage_limit']) {
    $insShare = (float)$cov['coverage_limit'];
  }
  $insShare = round($insShare, 2);
  $patShare = round(max(0, $lineTotal - $insShare), 2);

  return [
    'pi_id'            => (int)$policy['pi_id'],
    'insurance'        => $insShare,
    'patient'          => $patShare,
    'requires_preauth' => (int)$cov['requires_preauth'],
  ];
}

/** إعادة حساب إجماليات الفاتورة وحالتها من بنودها ودفعاتها */
function recalc_invoice(int $invoiceId): void
{
  $pdo = db();
  $sumStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(line_total),0) sub, COALESCE(SUM(insurance_share),0) ins, COALESCE(SUM(patient_share),0) pat
     FROM invoice_items WHERE invoice_id = ?'
  );
  $sumStmt->execute([$invoiceId]);
  $s = $sumStmt->fetch();

  $invStmt = $pdo->prepare('SELECT discount, status FROM invoices WHERE id = ?');
  $invStmt->execute([$invoiceId]);
  $inv = $invStmt->fetch();
  if (!$inv || $inv['status'] === 'void') return;

  $discount = (float)$inv['discount'];
  $subtotal = (float)$s['sub'];
  $total    = max(0, $subtotal - $discount);
  $insShare = (float)$s['ins'];
  $patShare = max(0, (float)$s['pat'] - $discount);

  $paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = ?');
  $paidStmt->execute([$invoiceId]);
  $paid = (float)$paidStmt->fetchColumn();

  $due = max(0, $patShare);
  if ($paid >= $due && $total > 0) {
    $status = 'paid';
  } elseif ($paid > 0) {
    $status = 'partial';
  } else {
    $status = 'unpaid';
  }

  $upd = $pdo->prepare(
    'UPDATE invoices SET subtotal=?, total_amount=?, insurance_share=?, patient_share=?, paid_amount=?, status=? WHERE id=?'
  );
  $upd->execute([$subtotal, $total, $insShare, $patShare, $paid, $status, $invoiceId]);
}

/** رفع ملف طبي (تحليل/أشعة) إلى مجلد خارج الوصول المباشر */
function handle_medical_upload(array $file): array
{
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    return ['ok' => true, 'empty' => true];
  }
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    return ['ok' => false, 'error' => 'حدث خطأ أثناء رفع الملف'];
  }
  if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
    return ['ok' => false, 'error' => 'حجم الملف يتجاوز 10 ميجابايت'];
  }

  $allowed = [
    'application/pdf' => 'pdf',
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
    'image/webp'      => 'webp',
  ];
  $finfo = new finfo(FILEINFO_MIME_TYPE);
  $mime = (string)$finfo->file($file['tmp_name']);
  if (!isset($allowed[$mime])) {
    return ['ok' => false, 'error' => 'نوع الملف غير مدعوم. المسموح: PDF, JPG, PNG, WEBP'];
  }

  if (!is_dir(HMS_UPLOAD_DIR)) {
    mkdir(HMS_UPLOAD_DIR, 0750, true);
  }
  $stored = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
  $dest = HMS_UPLOAD_DIR . DIRECTORY_SEPARATOR . $stored;
  if (!move_uploaded_file($file['tmp_name'], $dest)) {
    return ['ok' => false, 'error' => 'تعذر حفظ الملف المرفوع'];
  }

  return [
    'ok'       => true,
    'empty'    => false,
    'original' => mb_substr(basename((string)$file['name']), 0, 200),
    'stored'   => $stored,
    'mime'     => $mime,
    'size'     => (int)$file['size'],
  ];
}

/** أيقونات SVG نظيفة (Lucide-style 1.75px) بدلاً من الإيموجي (Unslop) */
function icon(string $name, string $class = 'w-5 h-5'): string
{
  $paths = [
    'activity'       => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
    'layout-grid'    => '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
    'users'          => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'user'           => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    'stethoscope'    => '<path d="M4.8 2.3A.3.3 0 1 0 5 2H4a2 2 0 0 0-2 2v5a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6V4a2 2 0 0 0-2-2h-1a.2.2 0 1 0 .3.3"/><path d="M8 15v1a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6v-4"/><circle cx="20" cy="10" r="2"/>',
    'calendar'       => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
    'bed'            => '<path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/>',
    'scissors'       => '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><line x1="20" x2="8.12" y1="4" y2="15.88"/><line x1="14.47" x2="20" y1="14.48" y2="20"/><line x1="8.12" x2="12" y1="8.12" y2="12"/>',
    'flask'          => '<path d="M10 2v7.31L4.6 18.2a2 2 0 0 0 1.72 3h11.36a2 2 0 0 0 1.72-3L14 9.31V2"/><path d="M8.5 2h7"/><path d="M7 16h10"/>',
    'pill'           => '<path d="m10.5 20.5 10-10a4.95 4.95 0 1 0-7-7l-10 10a4.95 4.95 0 1 0 7 7Z"/><path d="m8.5 8.5 7 7"/>',
    'receipt'        => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 17.5v-11"/>',
    'bar-chart'      => '<line x1="12" x2="12" y1="20" y2="10"/><line x1="18" x2="18" y1="20" y2="4"/><line x1="6" x2="6" y1="20" y2="16"/>',
    'shield'         => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
    'shield-alert'   => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
    'bell'           => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
    'log-out'        => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/>',
    'plus'           => '<path d="M5 12h14"/><path d="M12 5v14"/>',
    'check'          => '<path d="M20 6 9 17l-5-5"/>',
    'x'              => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    'menu'           => '<line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/>',
    'search'         => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
    'lock'           => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    'file-text'      => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
    'download'       => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
    'heart-pulse'    => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/><path d="M3.22 12H9.5l.5-1 2 4.5 2-7 1.5 3.5h5.27"/>',
    'key'            => '<circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/>',
    'alert-triangle' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
    'printer'        => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect width="12" height="8" x="6" y="14"/>',
    'refresh'        => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
    'building'       => '<rect width="16" height="20" x="4" y="2" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/>',
    'clock'          => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
    'arrow-left'     => '<path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>',
  ];
  $svg = $paths[$name] ?? $paths['activity'];
  return '<svg class="' . e($class) . ' shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $svg . '</svg>';
}

function render_pagination(int $total, int $page, int $perPage, array $query = []): void
{
  $pages = (int)ceil($total / max(1, $perPage));
  if ($pages <= 1) return;
  echo '<nav class="flex items-center justify-center gap-1.5 mt-5" aria-label="ترقيم الصفحات">';
  for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++) {
    $href = '?' . http_build_query(array_merge($query, ['page' => $p]));
    $cls = $p === $page
      ? 'bg-teal-700 text-white border-teal-700'
      : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50';
    echo '<a href="' . e($href) . '" class="px-3 py-1.5 rounded-lg border text-sm font-medium transition-colors motion-reduce:transition-none ' . $cls . '">' . $p . '</a>';
  }
  echo '</nav>';
}
