-- =====================================================================
-- نظام إدارة المستشفى المتكامل (Full-Stack HMS)
-- محرك InnoDB لدعم العلاقات والـ Transactions — UTF8MB4
-- القرارات المعمارية المعتمدة:
--   1. نطاق مستشفى واحد (Single-Hospital) قابل للتوسعة
--   2. فصل صلاحيات الفريق الجراحي + تبديل الدور النشط داخل الجلسة (مُسجَّل بالتدقيق)
--   3. فواتير الرقود يومية/تراكمية وتُغلق عند الخروج + حصة التأمين تلقائية مع خيار موافقة مسبقة
--   4. قفل التقارير الطبية والجراحية المعتمدة مع السماح بالإضافة كـ Addendum فقط
--   5. حفظ المرفقات خارج المسار العام في storage/uploads/ مع فحص الصلاحيات ومنع IDOR
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `hospital`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE `hospital`;

-- =====================================================================
-- 1) المستخدمون والصلاحيات والأمان وسجل التدقيق
-- =====================================================================

CREATE TABLE IF NOT EXISTS `roles` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(40) NOT NULL UNIQUE,
  `name_ar` VARCHAR(80) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_staff` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `permissions` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(80) NOT NULL UNIQUE,
  `module` VARCHAR(40) NOT NULL,
  `name_ar` VARCHAR(120) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_permissions_module` (`module`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id` INT UNSIGNED NOT NULL,
  `permission_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(60) NOT NULL UNIQUE,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(120) DEFAULT NULL,
  `phone` VARCHAR(25) DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `last_login_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_users_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_roles` (
  `user_id` INT UNSIGNED NOT NULL,
  `role_id` INT UNSIGNED NOT NULL,
  `assigned_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `role_id`),
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `active_role` VARCHAR(40) DEFAULT NULL,
  `action` ENUM('view','create','update','delete','login','logout','role_switch','sign','addendum','dispense','download','payment') NOT NULL,
  `entity_type` VARCHAR(60) NOT NULL,
  `entity_id` INT UNSIGNED DEFAULT NULL,
  `details` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_audit_user` (`user_id`),
  INDEX `idx_audit_entity` (`entity_type`, `entity_id`),
  INDEX `idx_audit_action` (`action`),
  INDEX `idx_audit_created` (`created_at`),
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 2) الهيكل الإداري والطبي والمناوبات والمرضى
-- =====================================================================

CREATE TABLE IF NOT EXISTS `departments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(20) NOT NULL UNIQUE,
  `name` VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `doctors` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED DEFAULT NULL UNIQUE,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `full_name` VARCHAR(120) NOT NULL,
  `specialty` VARCHAR(100) NOT NULL,
  `license_number` VARCHAR(60) DEFAULT NULL,
  `phone` VARCHAR(25) DEFAULT NULL,
  `consultation_fee` DECIMAL(10,2) NOT NULL DEFAULT 150.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `notes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_doctors_name` (`full_name`),
  INDEX `idx_doctors_dept` (`department_id`),
  CONSTRAINT `fk_doctors_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_doctors_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `doctor_schedules` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `doctor_id` INT UNSIGNED NOT NULL,
  `day_of_week` TINYINT UNSIGNED NOT NULL COMMENT '0=الأحد .. 6=السبت',
  `start_time` TIME NOT NULL,
  `end_time` TIME NOT NULL,
  `slot_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY `uniq_doc_day_start` (`doctor_id`, `day_of_week`, `start_time`),
  CONSTRAINT `fk_ds_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `doctor_leaves` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `doctor_id` INT UNSIGNED NOT NULL,
  `start_date` DATE NOT NULL,
  `end_date` DATE NOT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_dl_dates` (`doctor_id`, `start_date`, `end_date`),
  CONSTRAINT `fk_dl_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `nurse_shifts` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `nurse_user_id` INT UNSIGNED NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `shift_date` DATE NOT NULL,
  `shift_type` ENUM('morning','evening','night') NOT NULL,
  `ward_note` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_nurse_shift` (`nurse_user_id`, `shift_date`, `shift_type`),
  INDEX `idx_ns_date` (`shift_date`),
  CONSTRAINT `fk_ns_user` FOREIGN KEY (`nurse_user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ns_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `patients` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `mrn` VARCHAR(30) NOT NULL UNIQUE,
  `user_id` INT UNSIGNED DEFAULT NULL UNIQUE,
  `full_name` VARCHAR(120) NOT NULL,
  `national_id` VARCHAR(30) DEFAULT NULL,
  `birth_date` DATE DEFAULT NULL,
  `gender` ENUM('male','female') NOT NULL,
  `phone` VARCHAR(25) DEFAULT NULL,
  `emergency_contact` VARCHAR(120) DEFAULT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `blood_type` ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-','unknown') NOT NULL DEFAULT 'unknown',
  `allergies` TEXT DEFAULT NULL,
  `chronic_conditions` TEXT DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_patients_name` (`full_name`),
  INDEX `idx_patients_phone` (`phone`),
  CONSTRAINT `fk_patients_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 3) العيادات الخارجية والزيارات والملف الطبي الإلكتروني (OPD & EHR)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `appointments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `patient_id` INT UNSIGNED NOT NULL,
  `doctor_id` INT UNSIGNED NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `visit_at` DATETIME NOT NULL,
  `status` ENUM('pending','checked_in','completed','cancelled') NOT NULL DEFAULT 'pending',
  `reason` VARCHAR(255) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_doctor_slot` (`doctor_id`, `visit_at`),
  INDEX `idx_appt_patient` (`patient_id`),
  INDEX `idx_appt_visit` (`visit_at`),
  INDEX `idx_appt_status` (`status`),
  CONSTRAINT `fk_appt_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_appt_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_appt_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_appt_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `medical_encounters` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `encounter_code` VARCHAR(30) NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `doctor_id` INT UNSIGNED NOT NULL,
  `appointment_id` INT UNSIGNED DEFAULT NULL UNIQUE,
  `encounter_type` ENUM('opd','ipd','follow_up') NOT NULL DEFAULT 'opd',
  `status` ENUM('open','in_progress','completed','admitted','cancelled') NOT NULL DEFAULT 'open',
  `chief_complaint` VARCHAR(255) DEFAULT NULL,
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_enc_patient` (`patient_id`),
  INDEX `idx_enc_doctor` (`doctor_id`),
  INDEX `idx_enc_status` (`status`),
  CONSTRAINT `fk_enc_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_enc_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_enc_appt` FOREIGN KEY (`appointment_id`) REFERENCES `appointments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `medical_records` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `encounter_id` INT UNSIGNED NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `doctor_id` INT UNSIGNED NOT NULL,
  `symptoms` TEXT DEFAULT NULL,
  `diagnosis` TEXT DEFAULT NULL,
  `icd_code` VARCHAR(20) DEFAULT NULL,
  `treatment_plan` TEXT DEFAULT NULL,
  `vital_bp` VARCHAR(20) DEFAULT NULL,
  `vital_temp` DECIMAL(4,1) DEFAULT NULL,
  `vital_pulse` SMALLINT UNSIGNED DEFAULT NULL,
  `vital_spo2` TINYINT UNSIGNED DEFAULT NULL,
  `vital_weight` DECIMAL(5,1) DEFAULT NULL,
  `doctor_notes` TEXT DEFAULT NULL,
  `is_signed` TINYINT(1) NOT NULL DEFAULT 0,
  `signed_at` DATETIME DEFAULT NULL,
  `signed_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_mr_patient` (`patient_id`),
  CONSTRAINT `fk_mr_encounter` FOREIGN KEY (`encounter_id`) REFERENCES `medical_encounters`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mr_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mr_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mr_signer` FOREIGN KEY (`signed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `medical_record_addendums` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `medical_record_id` INT UNSIGNED NOT NULL,
  `author_user_id` INT UNSIGNED NOT NULL,
  `note` TEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_mra_record` FOREIGN KEY (`medical_record_id`) REFERENCES `medical_records`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mra_author` FOREIGN KEY (`author_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 4) الرقود والغرف والأسرّة (IPD & Ward Management)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `rooms` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_number` VARCHAR(20) NOT NULL UNIQUE,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `floor` VARCHAR(20) DEFAULT '1',
  `room_type` ENUM('general','semi_private','private','icu') NOT NULL DEFAULT 'general',
  `daily_rate` DECIMAL(10,2) NOT NULL DEFAULT 300.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  CONSTRAINT `fk_rooms_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `beds` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_id` INT UNSIGNED NOT NULL,
  `bed_code` VARCHAR(25) NOT NULL UNIQUE,
  `status` ENUM('available','occupied','maintenance') NOT NULL DEFAULT 'available',
  `notes` VARCHAR(255) DEFAULT NULL,
  INDEX `idx_beds_status` (`status`),
  CONSTRAINT `fk_beds_room` FOREIGN KEY (`room_id`) REFERENCES `rooms`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admissions` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `admission_code` VARCHAR(30) NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `doctor_id` INT UNSIGNED NOT NULL,
  `encounter_id` INT UNSIGNED DEFAULT NULL,
  `current_bed_id` INT UNSIGNED DEFAULT NULL,
  `assigned_nurse_id` INT UNSIGNED DEFAULT NULL,
  `admitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `discharged_at` DATETIME DEFAULT NULL,
  `status` ENUM('active','discharged','cancelled') NOT NULL DEFAULT 'active',
  `admission_reason` VARCHAR(255) DEFAULT NULL,
  `discharge_summary` TEXT DEFAULT NULL,
  `last_billed_date` DATE DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_adm_patient` (`patient_id`),
  INDEX `idx_adm_status` (`status`),
  CONSTRAINT `fk_adm_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_adm_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_adm_enc` FOREIGN KEY (`encounter_id`) REFERENCES `medical_encounters`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adm_bed` FOREIGN KEY (`current_bed_id`) REFERENCES `beds`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adm_nurse` FOREIGN KEY (`assigned_nurse_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bed_assignments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `admission_id` INT UNSIGNED NOT NULL,
  `bed_id` INT UNSIGNED NOT NULL,
  `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `released_at` DATETIME DEFAULT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `assigned_by` INT UNSIGNED DEFAULT NULL,
  INDEX `idx_ba_adm` (`admission_id`),
  CONSTRAINT `fk_ba_adm` FOREIGN KEY (`admission_id`) REFERENCES `admissions`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ba_bed` FOREIGN KEY (`bed_id`) REFERENCES `beds`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ba_user` FOREIGN KEY (`assigned_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `nurse_vitals` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `admission_id` INT UNSIGNED NOT NULL,
  `nurse_user_id` INT UNSIGNED NOT NULL,
  `blood_pressure` VARCHAR(20) DEFAULT NULL,
  `temperature` DECIMAL(4,1) DEFAULT NULL,
  `pulse` SMALLINT UNSIGNED DEFAULT NULL,
  `spo2` TINYINT UNSIGNED DEFAULT NULL,
  `respiratory_rate` TINYINT UNSIGNED DEFAULT NULL,
  `notes` VARCHAR(500) DEFAULT NULL,
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_nv_adm` (`admission_id`),
  CONSTRAINT `fk_nv_adm` FOREIGN KEY (`admission_id`) REFERENCES `admissions`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_nv_nurse` FOREIGN KEY (`nurse_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 5) العمليات الجراحية (Surgeries)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `operating_rooms` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(20) NOT NULL UNIQUE,
  `name` VARCHAR(80) NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `status` ENUM('available','in_use','maintenance') NOT NULL DEFAULT 'available',
  CONSTRAINT `fk_or_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `surgery_types` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(25) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `estimated_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  `base_price` DECIMAL(10,2) NOT NULL DEFAULT 2000.00,
  `requires_preauth` TINYINT(1) NOT NULL DEFAULT 1,
  CONSTRAINT `fk_st_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `surgeries` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `surgery_code` VARCHAR(30) NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `lead_doctor_id` INT UNSIGNED NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `operating_room_id` INT UNSIGNED NOT NULL,
  `surgery_type_id` INT UNSIGNED NOT NULL,
  `encounter_id` INT UNSIGNED DEFAULT NULL,
  `scheduled_at` DATETIME NOT NULL,
  `duration_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  `status` ENUM('scheduled','in_progress','completed','cancelled') NOT NULL DEFAULT 'scheduled',
  `preauth_status` ENUM('not_required','pending','approved','rejected') NOT NULL DEFAULT 'not_required',
  `pre_op_notes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_surg_sched` (`scheduled_at`),
  INDEX `idx_surg_status` (`status`),
  UNIQUE KEY `uniq_or_time` (`operating_room_id`, `scheduled_at`),
  CONSTRAINT `fk_surg_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_surg_doctor` FOREIGN KEY (`lead_doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_surg_dept` FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_surg_or` FOREIGN KEY (`operating_room_id`) REFERENCES `operating_rooms`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_surg_type` FOREIGN KEY (`surgery_type_id`) REFERENCES `surgery_types`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_surg_enc` FOREIGN KEY (`encounter_id`) REFERENCES `medical_encounters`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `surgery_team` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `surgery_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `team_role` ENUM('assistant_surgeon','anesthesiologist','scrub_nurse','circulating_nurse','observer') NOT NULL,
  `assistant_note` TEXT DEFAULT NULL,
  `added_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_surg_member` (`surgery_id`, `user_id`),
  CONSTRAINT `fk_st_surg` FOREIGN KEY (`surgery_id`) REFERENCES `surgeries`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_st_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `surgery_reports` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `surgery_id` INT UNSIGNED NOT NULL UNIQUE,
  `lead_doctor_id` INT UNSIGNED NOT NULL,
  `procedure_summary` TEXT NOT NULL,
  `findings` TEXT DEFAULT NULL,
  `complications` TEXT DEFAULT NULL,
  `post_op_instructions` TEXT DEFAULT NULL,
  `is_signed` TINYINT(1) NOT NULL DEFAULT 0,
  `signed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_sr_surg` FOREIGN KEY (`surgery_id`) REFERENCES `surgeries`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sr_doc` FOREIGN KEY (`lead_doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `surgery_report_addendums` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `surgery_report_id` INT UNSIGNED NOT NULL,
  `author_user_id` INT UNSIGNED NOT NULL,
  `note` TEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_sra_report` FOREIGN KEY (`surgery_report_id`) REFERENCES `surgery_reports`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sra_author` FOREIGN KEY (`author_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 6) المختبر والأشعة (Laboratory & Radiology)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `lab_tests_catalog` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(30) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `category` ENUM('lab','radiology') NOT NULL DEFAULT 'lab',
  `normal_range` VARCHAR(120) DEFAULT NULL,
  `unit` VARCHAR(30) DEFAULT NULL,
  `price` DECIMAL(10,2) NOT NULL DEFAULT 80.00,
  `requires_preauth` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lab_orders` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `order_code` VARCHAR(30) NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `doctor_id` INT UNSIGNED NOT NULL,
  `encounter_id` INT UNSIGNED DEFAULT NULL,
  `test_id` INT UNSIGNED NOT NULL,
  `priority` ENUM('routine','urgent') NOT NULL DEFAULT 'routine',
  `status` ENUM('ordered','sample_collected','processing','completed','cancelled') NOT NULL DEFAULT 'ordered',
  `preauth_status` ENUM('not_required','pending','approved','rejected') NOT NULL DEFAULT 'not_required',
  `clinical_notes` VARCHAR(500) DEFAULT NULL,
  `ordered_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_lo_status` (`status`),
  INDEX `idx_lo_patient` (`patient_id`),
  CONSTRAINT `fk_lo_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lo_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lo_enc` FOREIGN KEY (`encounter_id`) REFERENCES `medical_encounters`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_lo_test` FOREIGN KEY (`test_id`) REFERENCES `lab_tests_catalog`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lab_results` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `lab_order_id` INT UNSIGNED NOT NULL UNIQUE,
  `technician_user_id` INT UNSIGNED NOT NULL,
  `result_value` TEXT DEFAULT NULL,
  `interpretation` ENUM('normal','abnormal','critical') NOT NULL DEFAULT 'normal',
  `report_text` TEXT DEFAULT NULL,
  `attachment_original_name` VARCHAR(255) DEFAULT NULL,
  `attachment_stored_name` VARCHAR(120) DEFAULT NULL,
  `attachment_mime` VARCHAR(100) DEFAULT NULL,
  `attachment_size` INT UNSIGNED DEFAULT NULL,
  `completed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_lr_order` FOREIGN KEY (`lab_order_id`) REFERENCES `lab_orders`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lr_tech` FOREIGN KEY (`technician_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 7) الصيدلية والمخزون والوصفات (Pharmacy & Inventory)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `medicines` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `sku` VARCHAR(40) NOT NULL UNIQUE,
  `name` VARCHAR(140) NOT NULL,
  `generic_name` VARCHAR(140) DEFAULT NULL,
  `form` ENUM('tablet','capsule','syrup','injection','cream','drops','inhaler','other') NOT NULL DEFAULT 'tablet',
  `unit_price` DECIMAL(10,2) NOT NULL DEFAULT 10.00,
  `reorder_level` INT UNSIGNED NOT NULL DEFAULT 20,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  INDEX `idx_med_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `medicine_batches` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `medicine_id` INT UNSIGNED NOT NULL,
  `batch_number` VARCHAR(60) NOT NULL,
  `quantity` INT NOT NULL DEFAULT 0,
  `cost_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `expiry_date` DATE NOT NULL,
  `received_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_med_batch` (`medicine_id`, `batch_number`),
  INDEX `idx_mb_expiry` (`expiry_date`),
  CONSTRAINT `fk_mb_med` FOREIGN KEY (`medicine_id`) REFERENCES `medicines`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `medicine_id` INT UNSIGNED NOT NULL,
  `batch_id` INT UNSIGNED NOT NULL,
  `movement_type` ENUM('in','dispense','dispose','adjust') NOT NULL,
  `quantity_change` INT NOT NULL,
  `reference_type` VARCHAR(40) DEFAULT NULL,
  `reference_id` INT UNSIGNED DEFAULT NULL,
  `notes` VARCHAR(255) DEFAULT NULL,
  `performed_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sm_med` (`medicine_id`),
  CONSTRAINT `fk_sm_med` FOREIGN KEY (`medicine_id`) REFERENCES `medicines`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sm_batch` FOREIGN KEY (`batch_id`) REFERENCES `medicine_batches`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sm_user` FOREIGN KEY (`performed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `prescriptions` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `rx_code` VARCHAR(30) NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `doctor_id` INT UNSIGNED NOT NULL,
  `encounter_id` INT UNSIGNED DEFAULT NULL,
  `status` ENUM('pending','partial','dispensed','cancelled') NOT NULL DEFAULT 'pending',
  `notes` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_rx_status` (`status`),
  INDEX `idx_rx_patient` (`patient_id`),
  CONSTRAINT `fk_rx_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rx_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rx_enc` FOREIGN KEY (`encounter_id`) REFERENCES `medical_encounters`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `prescription_items` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `prescription_id` INT UNSIGNED NOT NULL,
  `medicine_id` INT UNSIGNED NOT NULL,
  `dosage` VARCHAR(80) NOT NULL,
  `frequency` VARCHAR(80) NOT NULL,
  `duration_days` SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
  `dispensed_quantity` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('pending','dispensed','unavailable') NOT NULL DEFAULT 'pending',
  CONSTRAINT `fk_rxi_rx` FOREIGN KEY (`prescription_id`) REFERENCES `prescriptions`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rxi_med` FOREIGN KEY (`medicine_id`) REFERENCES `medicines`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 8) الفوترة والمحاسبة والتأمين الطبي والإشعارات
-- =====================================================================

CREATE TABLE IF NOT EXISTS `services` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(30) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `service_type` ENUM('consultation','room_day','surgery','lab','radiology','pharmacy','other') NOT NULL,
  `base_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `insurance_companies` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(30) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `contract_number` VARCHAR(60) DEFAULT NULL,
  `phone` VARCHAR(25) DEFAULT NULL,
  `email` VARCHAR(120) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `patient_insurance` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `patient_id` INT UNSIGNED NOT NULL,
  `insurance_company_id` INT UNSIGNED NOT NULL,
  `policy_number` VARCHAR(80) NOT NULL,
  `plan_tier` VARCHAR(60) DEFAULT 'أساسي',
  `expires_at` DATE NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pi_patient` (`patient_id`),
  CONSTRAINT `fk_pi_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pi_company` FOREIGN KEY (`insurance_company_id`) REFERENCES `insurance_companies`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `insurance_coverage` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `insurance_company_id` INT UNSIGNED NOT NULL,
  `service_id` INT UNSIGNED NOT NULL,
  `coverage_percentage` DECIMAL(5,2) NOT NULL DEFAULT 80.00,
  `patient_percentage` DECIMAL(5,2) NOT NULL DEFAULT 20.00,
  `coverage_limit` DECIMAL(10,2) DEFAULT NULL,
  `requires_preauth` TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY `uniq_cov_comp_serv` (`insurance_company_id`, `service_id`),
  CONSTRAINT `fk_cov_comp` FOREIGN KEY (`insurance_company_id`) REFERENCES `insurance_companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cov_serv` FOREIGN KEY (`service_id`) REFERENCES `services`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoices` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `invoice_number` VARCHAR(35) NOT NULL UNIQUE,
  `patient_id` INT UNSIGNED NOT NULL,
  `encounter_id` INT UNSIGNED DEFAULT NULL,
  `admission_id` INT UNSIGNED DEFAULT NULL,
  `patient_insurance_id` INT UNSIGNED DEFAULT NULL,
  `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `insurance_share` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `patient_share` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('unpaid','partial','paid','void') NOT NULL DEFAULT 'unpaid',
  `is_finalized` TINYINT(1) NOT NULL DEFAULT 1,
  `notes` VARCHAR(500) DEFAULT NULL,
  `issued_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_inv_patient` (`patient_id`),
  INDEX `idx_inv_status` (`status`),
  CONSTRAINT `fk_inv_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_inv_enc` FOREIGN KEY (`encounter_id`) REFERENCES `medical_encounters`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inv_adm` FOREIGN KEY (`admission_id`) REFERENCES `admissions`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inv_pi` FOREIGN KEY (`patient_insurance_id`) REFERENCES `patient_insurance`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inv_user` FOREIGN KEY (`issued_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoice_items` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `invoice_id` INT UNSIGNED NOT NULL,
  `service_id` INT UNSIGNED DEFAULT NULL,
  `description` VARCHAR(200) NOT NULL,
  `quantity` DECIMAL(8,2) NOT NULL DEFAULT 1.00,
  `unit_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `line_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `insurance_share` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `patient_share` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_ii_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ii_serv` FOREIGN KEY (`service_id`) REFERENCES `services`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `payment_number` VARCHAR(35) NOT NULL UNIQUE,
  `invoice_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `method` ENUM('cash','card','transfer','insurance') NOT NULL DEFAULT 'cash',
  `reference` VARCHAR(100) DEFAULT NULL,
  `received_by` INT UNSIGNED DEFAULT NULL,
  `paid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pay_inv` (`invoice_id`),
  CONSTRAINT `fk_pay_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pay_user` FOREIGN KEY (`received_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `insurance_claims` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `claim_number` VARCHAR(35) NOT NULL UNIQUE,
  `invoice_id` INT UNSIGNED NOT NULL,
  `insurance_company_id` INT UNSIGNED NOT NULL,
  `patient_id` INT UNSIGNED NOT NULL,
  `claimed_amount` DECIMAL(12,2) NOT NULL,
  `approved_amount` DECIMAL(12,2) DEFAULT NULL,
  `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `decision_notes` VARCHAR(500) DEFAULT NULL,
  `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_at` DATETIME DEFAULT NULL,
  INDEX `idx_ic_status` (`status`),
  CONSTRAINT `fk_ic_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ic_comp` FOREIGN KEY (`insurance_company_id`) REFERENCES `insurance_companies`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ic_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `title` VARCHAR(140) NOT NULL,
  `message` VARCHAR(500) NOT NULL,
  `link` VARCHAR(200) DEFAULT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_notif_user_read` (`user_id`, `is_read`),
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
