-- ============================================================================
-- BWS LIS - Truncate All Transaction & Operational Data (Keep Master & Config)
-- Target DB: MySQL 8 / MariaDB (Local Docker & Live cPanel drappsid_bws_lis)
-- Note:
--   KEEP INTACT:
--     - Auth / RBAC & System: users, roles, permissions, role_has_permissions,
--       model_has_roles, model_has_permissions, sessions, personal_access_tokens,
--       password_reset_tokens, migrations, cache, cache_locks, jobs, job_batches,
--       failed_jobs
--     - Approval Config: approval_modules, approval_flow_steps
--     - Master Data: fiscal_years, main_categories, categories, sub_categories,
--       bi_categories, facilitators, training_locations, training_materials,
--       training_material_facilitator, evaluation_categories, evaluation_questions,
--       karyawan, competencies, position_competencies
--     - Baseline Employee Assessments: employee_competencies (source = 'ASSESSMENT')
--
--   TRUNCATE (Resets AUTO_INCREMENT to 1):
--     - TNA: tna_budget_transfers, tna_items, tna_proposals
--     - Program: program_employee_budgets, program_budget_items,
--       program_participants, training_programs
--     - Class: class_attendances, class_evaluations, class_enrollments,
--       class_sessions, training_classes
--     - Financial & Memo: financial_transactions, memos
--     - Audit & Approval History: approval_histories, audit_logs
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Financial Transactions & Memos
TRUNCATE TABLE `financial_transactions`;
TRUNCATE TABLE `memos`;

-- 2. Class Execution Transactions (Child -> Parent)
TRUNCATE TABLE `class_attendances`;
TRUNCATE TABLE `class_evaluations`;
TRUNCATE TABLE `class_enrollments`;
TRUNCATE TABLE `class_sessions`;
TRUNCATE TABLE `training_classes`;

-- 3. Work Program Transactions (Child -> Parent)
TRUNCATE TABLE `program_employee_budgets`;
TRUNCATE TABLE `program_budget_items`;
TRUNCATE TABLE `program_participants`;
TRUNCATE TABLE `training_programs`;

-- 4. TNA Transactions (Child -> Parent)
TRUNCATE TABLE `tna_budget_transfers`;
TRUNCATE TABLE `tna_items`;
TRUNCATE TABLE `tna_proposals`;

-- 5. Workflow Approval & Operational Audit Logs
TRUNCATE TABLE `approval_histories`;
TRUNCATE TABLE `audit_logs`;

-- 6. Clean only training-derived competency updates (preserve HR ASSESSMENT baseline)
DELETE FROM `employee_competency_histories`
WHERE `source` = 'TRAINING'
   OR `training_program_id` IS NOT NULL
   OR `training_class_id` IS NOT NULL
   OR `class_enrollment_id` IS NOT NULL;

DELETE FROM `employee_competencies`
WHERE `source` = 'TRAINING'
   OR `last_training_program_id` IS NOT NULL
   OR `last_training_class_id` IS NOT NULL;

UPDATE `employee_competencies`
SET `last_training_program_id` = NULL,
    `last_training_class_id` = NULL;

SET FOREIGN_KEY_CHECKS = 1;
