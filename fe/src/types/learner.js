// Employee portal data shapes (plain JS project, no runtime types).
// See fe/src/views/employee/EmployeePortalView.vue for the fields consumed.
//
// LearnerUser: { id, nik, name, email, role_name, department, branch }
// LearnerKpis: { completed_hours, target_hours, enrolled_classes_count,
//   attendance_classes_present, attendance_classes_eligible,
//   attendance_classes_excused, attendance_overall_pct,
//   ongoing_transactions_count, active_certificates_count, pending_tasks_count }
// EnrolledClass: class info, instructors, materials, documentation_photos,
//   completion_status, pre/post/final scores, attendance, is_excused_absence,
//   is_attended, is_upcoming, leave, evaluation, certificate_number
// DocumentationPhoto: { class_id, photo_index, class_code, class_name,
//   title, file_path, url, stream_url }
// LearnerTask: { id, title, class_title, deadline, submitted_file, status,
//   grade, feedback }
// PortalTransaction: { id, trx_number, training_class_id, training_program_id,
//   class_code, program_code, program_title, class_name, remarks, amount,
//   status, status_label, approval_status_badge, is_ongoing, can_modify,
//   items, receipt_attachment_url, created_at }
// AvailableClassSummary: { id, class_code, batch_name, program_title,
//   start_date, end_date, location, is_unlimited, max_quota }
// LearnerPortalResponse: { user, is_preview_mode, active_year, selected_year,
//   available_years, kpis, enrolledClasses, upcomingClasses, tasks,
//   documentationPhotos, transactions, availableClasses, evaluation_catalog }
