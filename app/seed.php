<?php
declare(strict_types=1);

/** تهيئة البيانات الأولية بشكل آمن ومتكرر (Idempotent) */
function hms_seed(PDO $pdo): array
{
  $summary = [];

  // 1) الأدوار الـ 8 الأساسية
  $roles = [
    ['admin',        'مدير النظام',          'صلاحيات كاملة لإدارة النظام والصلاحيات والتدقيق', 1],
    ['receptionist', 'موظف الاستقبال',       'تسجيل المرضى، حجز المواعيد، وتفعيل بوابة المريض', 1],
    ['doctor',       'طبيب',                 'العيادات، الزيارات، الملف الطبي، العمليات، الطلبات والوصفات', 1],
    ['nurse',        'ممرض',                 'متابعة المنومين، العلامات الحيوية، والمناوبات', 1],
    ['lab_tech',     'فني المختبر والأشعة',  'إدارة طلبات التحاليل والأشعة ورفع النتائج', 1],
    ['pharmacist',   'صيدلي',                'إدارة الأدوية، الدفعات، المخزون، وصرف الوصفات', 1],
    ['accountant',   'محاسب / فوترة وتأمين', 'الفواتير، الدفعات، شركات التأمين، والمطالبات', 1],
    ['patient',      'مريض',                 'بوابة المريض الخاصة للاطلاع على الملف والمواعيد والنتائج', 0],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO roles (code, name_ar, description, is_staff) VALUES (?, ?, ?, ?)');
  foreach ($roles as $r) $st->execute($r);

  // 2) الصلاحيات التفصيلية
  $perms = [
    ['admin.manage',         'admin',    'إدارة النظام والمستخدمين والصلاحيات'],
    ['audit.view',           'admin',    'عرض سجل التدقيق'],
    ['patients.view',        'patients', 'عرض قائمة المرضى'],
    ['patients.manage',      'patients', 'إضافة وتعديل المرضى وتفعيل بوابة المريض'],
    ['ehr.view',             'ehr',      'الاطلاع على الملف الطبي الإلكتروني'],
    ['ehr.write',            'ehr',      'توثيق واعتماد السجل الطبي والإضافات'],
    ['doctors.view',         'opd',      'عرض الأطباء والجداول'],
    ['doctors.manage',       'opd',      'إدارة الأطباء والجداول والإجازات والمناوبات'],
    ['appointments.view',    'opd',      'عرض المواعيد'],
    ['appointments.manage',  'opd',      'حجز وتعديل وحضور المواعيد'],
    ['wards.view',           'ipd',      'عرض الغرف والأسرّة والمنومين'],
    ['wards.manage',         'ipd',      'تنويم وتحويل وخروج المرضى'],
    ['vitals.record',        'ipd',      'تسجيل العلامات الحيوية التمريضية'],
    ['surgeries.view',       'surgery',  'عرض العمليات الجراحية'],
    ['surgeries.manage',     'surgery',  'إنشاء وإدارة العمليات والتقارير الجراحية'],
    ['lab.view',             'lab',      'عرض طلبات المختبر والأشعة'],
    ['lab.order',            'lab',      'إنشاء طلب فحص مخبري أو أشعة'],
    ['lab.process',          'lab',      'معالجة التحاليل ورفع النتائج'],
    ['pharmacy.view',        'pharmacy', 'عرض المخزون والوصفات'],
    ['pharmacy.manage',      'pharmacy', 'إدارة الأدوية والدفعات وحركات المخزون'],
    ['pharmacy.dispense',    'pharmacy', 'صرف الوصفات الطبية'],
    ['prescriptions.order',  'pharmacy', 'إنشاء وصفات طبية'],
    ['billing.view',         'billing',  'عرض الفواتير والتقارير المالية'],
    ['billing.manage',       'billing',  'إدارة الفواتير والدفعات والتأمين والمطالبات'],
    ['reports.view',         'reports',  'عرض التقارير والإحصائيات'],
    ['patient_portal.view',  'portal',   'الوصول لبوابة المريض الخاصة'],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO permissions (code, module, name_ar) VALUES (?, ?, ?)');
  foreach ($perms as $p) $st->execute($p);

  $rolePerms = [
    'admin'        => array_column($perms, 0),
    'receptionist' => ['patients.view','patients.manage','doctors.view','appointments.view','appointments.manage','wards.view','billing.view'],
    'doctor'       => ['patients.view','ehr.view','ehr.write','doctors.view','appointments.view','appointments.manage','wards.view','wards.manage','vitals.record','surgeries.view','surgeries.manage','lab.view','lab.order','pharmacy.view','prescriptions.order','reports.view'],
    'nurse'        => ['patients.view','ehr.view','appointments.view','wards.view','vitals.record','surgeries.view','lab.view'],
    'lab_tech'     => ['patients.view','lab.view','lab.process'],
    'pharmacist'   => ['patients.view','pharmacy.view','pharmacy.manage','pharmacy.dispense'],
    'accountant'   => ['patients.view','billing.view','billing.manage','reports.view','wards.view','surgeries.view'],
    'patient'      => ['patient_portal.view'],
  ];

  $roleMap = $pdo->query('SELECT code, id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
  $permMap = $pdo->query('SELECT code, id FROM permissions')->fetchAll(PDO::FETCH_KEY_PAIR);
  $rpStmt = $pdo->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
  foreach ($rolePerms as $rc => $codes) {
    foreach ($codes as $pc) {
      if (isset($roleMap[$rc], $permMap[$pc])) {
        $rpStmt->execute([$roleMap[$rc], $permMap[$pc]]);
      }
    }
  }

  // 3) الأقسام الطبية
  $depts = [
    ['CARD', 'الباطنية والقلب', 'تشخيص وعلاج أمراض القلب والباطنية'],
    ['SURG', 'الجراحة العامة', 'العمليات الجراحية الكبرى والصغرى'],
    ['ORTH', 'العظام والمفاصل', 'إصابات العظام والمفاصل والعمود الفقري'],
    ['PEDI', 'الأطفال', 'رعاية ومتابعة صحة الأطفال'],
    ['RAD',  'الأشعة والتشخيص', 'التصوير الطبي والمختبرات'],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO departments (code, name, description) VALUES (?, ?, ?)');
  foreach ($depts as $d) $st->execute($d);
  $deptMap = $pdo->query('SELECT code, id FROM departments')->fetchAll(PDO::FETCH_KEY_PAIR);

  // 4) حسابات تجريبية لجميع الأدوار الـ 8 (كلمة المرور الافتراضية: Hms@2026)
  $defaultPassHash = password_hash('Hms@2026', PASSWORD_DEFAULT);
  $users = [
    ['admin',        'م. أحمد العتيبي (مدير النظام)', 'admin@hms.local',   '0500000001', ['admin', 'doctor']],
    ['reception',    'سارة القحطاني',                  'recept@hms.local',  '0500000002', ['receptionist']],
    ['dr_khalid',    'د. خالد المنصور',                'khalid@hms.local',  '0500000003', ['doctor']],
    ['dr_nora',      'د. نورة السبيعي',                'nora@hms.local',    '0500000004', ['doctor']],
    ['nurse_amal',   'أمل الشمري',                     'amal@hms.local',    '0500000005', ['nurse']],
    ['lab_omar',     'عمر الحربي',                     'omar@hms.local',    '0500000006', ['lab_tech']],
    ['pharm_reem',   'د. ريم الدوسري',                 'reem@hms.local',    '0500000007', ['pharmacist']],
    ['acc_faisal',   'فيصل الزهراني',                  'faisal@hms.local',  '0500000008', ['accountant']],
    ['pat_ali',      'علي محمد السالم',                'ali@hms.local',     '0551234567', ['patient']],
  ];
  $uStmt  = $pdo->prepare('INSERT IGNORE INTO users (username, full_name, email, phone, password_hash, is_active, must_change_password) VALUES (?, ?, ?, ?, ?, 1, 0)');
  $urStmt = $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)');
  $getU   = $pdo->prepare('SELECT id FROM users WHERE username = ?');
  foreach ($users as [$uname, $fname, $email, $phone, $rList]) {
    $uStmt->execute([$uname, $fname, $email, $phone, $defaultPassHash]);
    $getU->execute([$uname]);
    $uid = (int)$getU->fetchColumn();
    foreach ($rList as $rc) {
      if (isset($roleMap[$rc])) $urStmt->execute([$uid, $roleMap[$rc]]);
    }
  }
  $userMap = $pdo->query('SELECT username, id FROM users')->fetchAll(PDO::FETCH_KEY_PAIR);

  // 5) الأطباء وجداولهم
  $doctors = [
    [$userMap['dr_khalid'] ?? null, $deptMap['SURG'] ?? null, 'د. خالد المنصور', 'الجراحة العامة', 'MED-1042', '0500000003', 250.00],
    [$userMap['dr_nora'] ?? null,   $deptMap['CARD'] ?? null, 'د. نورة السبيعي', 'الباطنية والقلب', 'MED-1088', '0500000004', 220.00],
    [null,                          $deptMap['ORTH'] ?? null, 'د. طارق الغامدي', 'جراحة العظام',   'MED-1102', '0500000010', 260.00],
  ];
  $dStmt = $pdo->prepare('INSERT IGNORE INTO doctors (user_id, department_id, full_name, specialty, license_number, phone, consultation_fee) VALUES (?, ?, ?, ?, ?, ?, ?)');
  foreach ($doctors as $doc) {
    $exists = $pdo->prepare('SELECT id FROM doctors WHERE license_number = ?');
    $exists->execute([$doc[4]]);
    if (!$exists->fetchColumn()) $dStmt->execute($doc);
  }
  $docIds = $pdo->query('SELECT id FROM doctors ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN);
  $schStmt = $pdo->prepare('INSERT IGNORE INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes) VALUES (?, ?, ?, ?, 30)');
  foreach ($docIds as $did) {
    for ($d = 0; $d <= 4; $d++) { // الأحد إلى الخميس
      $schStmt->execute([$did, $d, '08:30:00', '16:30:00']);
    }
  }

  // 6) الغرف والأسرّة
  $rooms = [
    ['101', $deptMap['CARD'] ?? null, '1', 'general',      350.00, ['B101-A','B101-B']],
    ['102', $deptMap['SURG'] ?? null, '1', 'semi_private', 550.00, ['B102-A','B102-B']],
    ['201', $deptMap['SURG'] ?? null, '2', 'private',      900.00, ['B201-A']],
    ['ICU-1', $deptMap['CARD'] ?? null, '2', 'icu',       1800.00, ['BICU-01','BICU-02']],
  ];
  $rStmt = $pdo->prepare('INSERT IGNORE INTO rooms (room_number, department_id, floor, room_type, daily_rate) VALUES (?, ?, ?, ?, ?)');
  $bStmt = $pdo->prepare('INSERT IGNORE INTO beds (room_id, bed_code, status) VALUES (?, ?, "available")');
  $gr = $pdo->prepare('SELECT id FROM rooms WHERE room_number = ?');
  foreach ($rooms as [$num, $dep, $fl, $type, $rate, $beds]) {
    $rStmt->execute([$num, $dep, $fl, $type, $rate]);
    $gr->execute([$num]);
    $rid = (int)$gr->fetchColumn();
    foreach ($beds as $bc) $bStmt->execute([$rid, $bc]);
  }

  // 7) غرف العمليات وأنواع العمليات
  $ors = [
    ['OR-1', 'غرفة العمليات الكبرى 1', $deptMap['SURG'] ?? null],
    ['OR-2', 'غرفة العمليات 2 (عظام ومناظير)', $deptMap['ORTH'] ?? null],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO operating_rooms (code, name, department_id) VALUES (?, ?, ?)');
  foreach ($ors as $o) $st->execute($o);

  $stypes = [
    ['SUR-APP', 'استئصال الزائدة الدودية بالمنظار', $deptMap['SURG'] ?? null, 75,  6500.00, 1],
    ['SUR-GB',  'استئصال المرارة بالمنظار',         $deptMap['SURG'] ?? null, 90,  8200.00, 1],
    ['SUR-KNE', 'تنظير مفصل الركبة',                $deptMap['ORTH'] ?? null, 60,  5800.00, 1],
    ['SUR-MIN', 'إصلاح جرح عميق وخياطة تجميلية',   $deptMap['SURG'] ?? null, 40,  1800.00, 0],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO surgery_types (code, name, department_id, estimated_minutes, base_price, requires_preauth) VALUES (?, ?, ?, ?, ?, ?)');
  foreach ($stypes as $s) $st->execute($s);

  // 8) دليل المختبر والأشعة
  $tests = [
    ['LAB-CBC', 'صورة دم كاملة (CBC)',     'lab',       '4.5-11.0 x10^9/L', 'WBC',   90.00, 0],
    ['LAB-HBA', 'السكر التراكمي (HbA1c)',   'lab',       '4.0 - 5.6',        '%',    120.00, 0],
    ['LAB-LIP', 'دهون الدم الكاملة',        'lab',       '< 200 mg/dL',      'mg/dL',140.00, 0],
    ['LAB-CRP', 'بروتين الالتهاب (CRP)',    'lab',       '< 5.0',            'mg/L', 110.00, 0],
    ['RAD-CXR', 'أشعة صدر (X-Ray)',         'radiology', 'تقرير طبي',        '—',    180.00, 0],
    ['RAD-MRI', 'رنين مغناطيسي (MRI)',      'radiology', 'تقرير طبي',        '—',    950.00, 1],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO lab_tests_catalog (code, name, category, normal_range, unit, price, requires_preauth) VALUES (?, ?, ?, ?, ?, ?, ?)');
  foreach ($tests as $t) $st->execute($t);

  // 9) الأدوية والدفعات
  $meds = [
    ['MED-AMX', 'أموكسيسيلين 500 ملغ', 'Amoxicillin',   'capsule',   35.00, 30, 'B-2026-A1', 120, 18.00, date('Y-m-d', strtotime('+14 months'))],
    ['MED-PCM', 'باراسيتامول 500 ملغ', 'Paracetamol',   'tablet',    15.00, 50, 'B-2026-P1', 250,  6.50, date('Y-m-d', strtotime('+18 months'))],
    ['MED-IBU', 'إيبوبروفين 400 ملغ',  'Ibuprofen',     'tablet',    24.00, 30, 'B-2026-I1',  18, 11.00, date('Y-m-d', strtotime('+45 days'))],
    ['MED-OMP', 'أوميبرازول 20 ملغ',   'Omeprazole',    'capsule',   48.00, 20, 'B-2026-O1',  80, 25.00, date('Y-m-d', strtotime('+12 months'))],
    ['MED-INS', 'أنسولين جلارجين قلم', 'Insulin Glargine','injection',185.00, 15, 'B-2026-N1', 40, 120.00, date('Y-m-d', strtotime('+8 months'))],
  ];
  $mStmt  = $pdo->prepare('INSERT IGNORE INTO medicines (sku, name, generic_name, form, unit_price, reorder_level) VALUES (?, ?, ?, ?, ?, ?)');
  $mbStmt = $pdo->prepare('INSERT IGNORE INTO medicine_batches (medicine_id, batch_number, quantity, cost_price, expiry_date) VALUES (?, ?, ?, ?, ?)');
  $gm     = $pdo->prepare('SELECT id FROM medicines WHERE sku = ?');
  foreach ($meds as [$sku, $name, $gen, $form, $price, $reord, $bno, $qty, $cost, $exp]) {
    $mStmt->execute([$sku, $name, $gen, $form, $price, $reord]);
    $gm->execute([$sku]);
    $mid = (int)$gm->fetchColumn();
    $mbStmt->execute([$mid, $bno, $qty, $cost, $exp]);
  }

  // 10) الخدمات والتأمين
  $services = [
    ['SRV-CON', 'كشف عيادة خارجية',   'consultation', 220.00],
    ['SRV-DAY', 'إقامة غرفة يومية',    'room_day',     550.00],
    ['SRV-SUR', 'إجراء / عملية جراحية','surgery',     6500.00],
    ['SRV-LAB', 'تحليل مخبري',         'lab',          120.00],
    ['SRV-RAD', 'أشعة تشخيصية',        'radiology',    250.00],
    ['SRV-PHR', 'أدوية ووصفة طبية',    'pharmacy',      50.00],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO services (code, name, service_type, base_price) VALUES (?, ?, ?, ?)');
  foreach ($services as $sv) $st->execute($sv);
  $servMap = $pdo->query('SELECT code, id FROM services')->fetchAll(PDO::FETCH_KEY_PAIR);

  $ins = [
    ['INS-BUPA', 'بوبا العربية للتأمين', 'CNT-2026-01', '920000456', 'claims@bupa.local'],
    ['INS-TAW',  'التعاونية للتأمين الطبي','CNT-2026-02', '920019990', 'claims@tawuniya.local'],
  ];
  $st = $pdo->prepare('INSERT IGNORE INTO insurance_companies (code, name, contract_number, phone, email) VALUES (?, ?, ?, ?, ?)');
  foreach ($ins as $ic) $st->execute($ic);
  $insMap = $pdo->query('SELECT code, id FROM insurance_companies')->fetchAll(PDO::FETCH_KEY_PAIR);

  $covStmt = $pdo->prepare('INSERT IGNORE INTO insurance_coverage (insurance_company_id, service_id, coverage_percentage, patient_percentage, coverage_limit, requires_preauth) VALUES (?, ?, ?, ?, ?, ?)');
  foreach ($insMap as $icId) {
    $covStmt->execute([$icId, $servMap['SRV-CON'], 80, 20, 500, 0]);
    $covStmt->execute([$icId, $servMap['SRV-DAY'], 85, 15, 3000, 1]);
    $covStmt->execute([$icId, $servMap['SRV-SUR'], 90, 10, 25000, 1]);
    $covStmt->execute([$icId, $servMap['SRV-LAB'], 80, 20, 1000, 0]);
    $covStmt->execute([$icId, $servMap['SRV-RAD'], 75, 25, 2000, 1]);
    $covStmt->execute([$icId, $servMap['SRV-PHR'], 70, 30, 800, 0]);
  }

  // 11) مرضى تجريبيون + بوليصة تأمين + موعد اليوم
  $patStmt = $pdo->prepare(
    'INSERT IGNORE INTO patients (mrn, user_id, full_name, national_id, birth_date, gender, phone, blood_type, allergies, chronic_conditions)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
  );
  $patStmt->execute(['MRN-2026-0001', $userMap['pat_ali'] ?? null, 'علي محمد السالم', '1045678912', '1988-05-14', 'male', '0551234567', 'O+', 'البنسلين', 'ارتفاع ضغط الدم']);
  $patStmt->execute(['MRN-2026-0002', null, 'فاطمة عبد الله الحربي', '1098765432', '1994-11-03', 'female', '0559876543', 'A+', null, null]);

  $patId1 = (int)$pdo->query("SELECT id FROM patients WHERE mrn='MRN-2026-0001'")->fetchColumn();
  if ($patId1 && isset($insMap['INS-BUPA'])) {
    $chkPi = $pdo->prepare('SELECT id FROM patient_insurance WHERE patient_id = ?');
    $chkPi->execute([$patId1]);
    if (!$chkPi->fetchColumn()) {
      $pdo->prepare('INSERT INTO patient_insurance (patient_id, insurance_company_id, policy_number, plan_tier, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$patId1, $insMap['INS-BUPA'], 'POL-9948210', 'ذهبي', date('Y-m-d', strtotime('+1 year'))]);
    }
  }

  if ($patId1 && !empty($docIds[0])) {
    $todaySlot = date('Y-m-d') . ' 10:30:00';
    $pdo->prepare('INSERT IGNORE INTO appointments (patient_id, doctor_id, department_id, visit_at, status, reason) VALUES (?, ?, ?, ?, "pending", "متابعة دورية")')
      ->execute([$patId1, $docIds[0], $deptMap['SURG'] ?? null, $todaySlot]);
  }

  $summary[] = 'تم تهيئة الأدوار (8)، الصلاحيات (26)، الأقسام، الأطباء، الغرف والأسرّة، العمليات، المختبر، الأدوية، والتأمين.';
  $summary[] = 'تم إنشاء حسابات تجريبية لجميع الأدوار بكلمة مرور موحدة: Hms@2026';
  return $summary;
}
