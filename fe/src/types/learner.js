// Employee portal data shapes (plain JS project, no runtime types).
// See fe/src/views/employee/EmployeePortalView.vue for the fields consumed.
//
// LearnerUser: { id, nik, name, email, role_name, department, branch }
// LearnerKpis: { completed_hours, target_hours, enrolled_classes_count,
//   attendance_classes_present, attendance_overall_pct,
//   active_certificates_count, pending_tasks_count }
// EnrolledClass: class info, instructors, materials, documentation_photos,
//   completion_status, pre/post/final scores, attendance, leave, evaluation,
//   certificate_number
// LearnerTask: { id, title, class_title, deadline, submitted_file, status,
//   grade, feedback }
// PortalTransaction: { id, trx_number, class_code, class_name, remarks,
//   amount, status, items, receipt_attachment_url, created_at }
// AvailableClassSummary: { id, class_code, batch_name, program_title,
//   start_date, end_date, location, max_quota }
// LearnerPortalResponse: { user, is_preview_mode, kpis, enrolledClasses,
//   tasks, documentationPhotos, transactions, availableClasses,
//   evaluation_catalog }
