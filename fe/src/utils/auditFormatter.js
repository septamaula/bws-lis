const IGNORED_FIELDS = new Set([
  'id',
  'created_at',
  'updated_at',
  'deleted_at',
  'remaining_budget',
  'created_by',
  'updated_by',
  'maker_id',
  'checker_id',
  'user_id',
  'tna_proposal_id',
  'tna_item_id',
  'program_id',
  'training_class_id',
  'training_material_id',
  'class_enrollment_id',
  'level_id',
  'karyawan_id',
  'category_id',
  'module_id',
  'approval_doc_size',
  'current_step_order'
])

const ACTION_LABELS = {
  // TNA
  SUBMIT_TNA_PROPOSAL: { id: 'Mengajukan Usulan TNA', en: 'Submitted TNA Proposal', tone: 'blue' },
  DRAFT_TNA_PROPOSAL: { id: 'Menyimpan Draft TNA', en: 'Saved TNA Draft', tone: 'slate' },
  UPDATE_TNA_PROPOSAL: { id: 'Mengubah Usulan TNA', en: 'Updated TNA Proposal', tone: 'blue' },
  RESUBMIT_TNA_PROPOSAL: { id: 'Mengajukan Ulang Usulan TNA', en: 'Resubmitted TNA Proposal', tone: 'blue' },
  DELETE_TNA_PROPOSAL: { id: 'Menghapus Usulan TNA', en: 'Deleted TNA Proposal', tone: 'rose' },
  UPDATE_TNA_STATUS: { id: 'Mengubah Status Siklus TNA', en: 'Updated TNA Status', tone: 'amber' },
  TNA_BUDGET_TRANSFER: { id: 'Transfer Anggaran Antar Program TNA', en: 'Transferred TNA Budget', tone: 'indigo' },
  WORKFLOW_APPROVE_TNA: { id: 'Menyetujui Usulan TNA', en: 'Approved TNA Proposal', tone: 'emerald' },
  WORKFLOW_REJECT_TNA: { id: 'Menolak Usulan TNA', en: 'Rejected TNA Proposal', tone: 'rose' },
  WORKFLOW_REQUEST_REVISION_TNA: { id: 'Meminta Revisi TNA', en: 'Requested TNA Revision', tone: 'amber' },

  // Program
  CREATE_TRAINING_PROGRAM: { id: 'Membuat Program Pelatihan', en: 'Created Training Program', tone: 'emerald' },
  UPDATE_TRAINING_PROGRAM: { id: 'Mengubah Program Pelatihan', en: 'Updated Training Program', tone: 'blue' },
  UPDATE_PROGRAM_EMPLOYEE_BUDGETS: { id: 'Mengatur Budget Per Karyawan Program', en: 'Updated Program Employee Budgets', tone: 'emerald' },
  DELETE_TRAINING_PROGRAM: { id: 'Menghapus Program Pelatihan', en: 'Deleted Training Program', tone: 'rose' },
  WORKFLOW_APPROVE_PROGRAM: { id: 'Menyetujui Program Pelatihan', en: 'Approved Training Program', tone: 'emerald' },
  WORKFLOW_REJECT_PROGRAM: { id: 'Menolak Program Pelatihan', en: 'Rejected Training Program', tone: 'rose' },
  WORKFLOW_REQUEST_REVISION_PROGRAM: { id: 'Meminta Revisi Program', en: 'Requested Program Revision', tone: 'amber' },

  // Class
  CREATE_TRAINING_CLASS: { id: 'Membuka Kelas Baru', en: 'Opened New Class', tone: 'emerald' },
  UPDATE_TRAINING_CLASS: { id: 'Mengubah Data Kelas', en: 'Updated Class Details', tone: 'blue' },
  DELETE_TRAINING_CLASS: { id: 'Menghapus Kelas', en: 'Deleted Class', tone: 'rose' },
  CHECKER_DECISION_CLASS: { id: 'Keputusan Verifikator Kelas', en: 'Class Checker Decision', tone: 'amber' },
  SAVE_CLASS_ATTENDANCE: { id: 'Menyimpan Presensi Peserta', en: 'Saved Participant Attendance', tone: 'blue' },
  SAVE_CLASS_SCORES: { id: 'Menyimpan Nilai Ujian Peserta', en: 'Saved Participant Exam Scores', tone: 'blue' },
  SAVE_CLASS_L1_EVALUATION: { id: 'Menyimpan Evaluasi Kelas (L1)', en: 'Saved Class L1 Evaluation', tone: 'blue' },
  IMPORT_CLASS_PARTICIPANTS_EXCEL: { id: 'Impor Nilai / Peserta Excel', en: 'Imported Excel Participants/Scores', tone: 'blue' },
  GENERATE_CLASS_CERTIFICATES: { id: 'Menerbitkan E-Sertifikat', en: 'Issued E-Certificates', tone: 'emerald' },

  // Memo
  CREATE_MEMO: { id: 'Membuat Memo Baru', en: 'Created New Memo', tone: 'emerald' },
  UPDATE_MEMO: { id: 'Mengubah Dokumen Memo', en: 'Updated Memo', tone: 'blue' },
  DELETE_MEMO: { id: 'Menghapus Memo', en: 'Deleted Memo', tone: 'rose' },

  // Masters & Settings
  CREATE_TRAINING_MATERIAL: { id: 'Menambah Master Materi', en: 'Added Material Master', tone: 'emerald' },
  UPDATE_TRAINING_MATERIAL: { id: 'Mengubah Master Materi', en: 'Updated Material Master', tone: 'blue' },
  DELETE_TRAINING_MATERIAL: { id: 'Menghapus Master Materi', en: 'Deleted Material Master', tone: 'rose' },
  CREATE_COMPETENCY: { id: 'Menambah Master Kompetensi', en: 'Added Competency Master', tone: 'emerald' },
  UPDATE_COMPETENCY: { id: 'Mengubah Master Kompetensi', en: 'Updated Competency Master', tone: 'blue' },
  TOGGLE_COMPETENCY_STATUS: { id: 'Mengubah Status Kompetensi', en: 'Toggled Competency Status', tone: 'amber' },
  DELETE_COMPETENCY: { id: 'Menghapus Master Kompetensi', en: 'Deleted Competency Master', tone: 'rose' },
  UPSERT_POSITION_COMPETENCY: { id: 'Mengatur Standar Kompetensi Jabatan', en: 'Updated Position Competency Standard', tone: 'blue' },
  SYNC_POSITION_COMPETENCY_DICTIONARY: { id: 'Menyimpan Kamus Kompetensi Jabatan', en: 'Saved Position Competency Dictionary', tone: 'emerald' },
  DELETE_POSITION_COMPETENCY: { id: 'Menghapus Kompetensi dari Jabatan', en: 'Removed Position Competency', tone: 'rose' },
  UPSERT_EMPLOYEE_COMPETENCY: { id: 'Mengubah Kompetensi Karyawan', en: 'Updated Employee Competency', tone: 'blue' },
  DELETE_EMPLOYEE_COMPETENCY: { id: 'Menghapus Kompetensi Karyawan', en: 'Removed Employee Competency', tone: 'rose' },
  CREATE_TRAINING_LOCATION: { id: 'Menambah Master Ruangan', en: 'Added Location Master', tone: 'emerald' },
  UPDATE_TRAINING_LOCATION: { id: 'Mengubah Master Ruangan', en: 'Updated Location Master', tone: 'blue' },
  DELETE_TRAINING_LOCATION: { id: 'Menghapus Master Ruangan', en: 'Deleted Location Master', tone: 'rose' },
  CREATE_FACILITATOR: { id: 'Menambah Master Fasilitator', en: 'Added Facilitator', tone: 'emerald' },
  UPDATE_FACILITATOR: { id: 'Mengubah Master Fasilitator', en: 'Updated Facilitator', tone: 'blue' },
  DELETE_FACILITATOR: { id: 'Menghapus Master Fasilitator', en: 'Deleted Facilitator', tone: 'rose' },
  CREATE_BI_CATEGORY: { id: 'Menambah Kategori BI/OJK', en: 'Added BI/OJK Category', tone: 'emerald' },
  UPDATE_BI_CATEGORY: { id: 'Mengubah Kategori BI/OJK', en: 'Updated BI/OJK Category', tone: 'blue' },
  DELETE_BI_CATEGORY: { id: 'Menghapus Kategori BI/OJK', en: 'Deleted BI/OJK Category', tone: 'rose' },
  MAIN_CATEGORY_CREATED: { id: 'Menambah Master Main Category', en: 'Added Main Category Master', tone: 'emerald' },
  MAIN_CATEGORY_UPDATED: { id: 'Mengubah Master Main Category', en: 'Updated Main Category Master', tone: 'blue' },
  MAIN_CATEGORY_STATUS_TOGGLED: { id: 'Mengubah Status Main Category', en: 'Toggled Main Category Status', tone: 'amber' },
  MAIN_CATEGORY_DELETED: { id: 'Menghapus Master Main Category', en: 'Deleted Main Category Master', tone: 'rose' },
  CATEGORY_CREATED: { id: 'Menambah Kategori TNA', en: 'Added TNA Category', tone: 'emerald' },
  CATEGORY_UPDATED: { id: 'Mengubah Kategori TNA', en: 'Updated TNA Category', tone: 'blue' },
  CATEGORY_STATUS_TOGGLED: { id: 'Mengubah Status Aktif Kategori TNA', en: 'Toggled TNA Category Status', tone: 'amber' },
  CATEGORY_DELETED: { id: 'Menghapus Kategori TNA', en: 'Deleted TNA Category', tone: 'rose' },
  SUB_CATEGORY_CREATED: { id: 'Menambah Sub-Kategori TNA', en: 'Added TNA Sub-Category', tone: 'emerald' },
  SUB_CATEGORY_UPDATED: { id: 'Mengubah Sub-Kategori TNA', en: 'Updated TNA Sub-Category', tone: 'blue' },
  SUB_CATEGORY_DELETED: { id: 'Menghapus Sub-Kategori TNA', en: 'Deleted TNA Sub-Category', tone: 'rose' },
  FISCAL_YEAR_CREATED: { id: 'Menambah Tahun Anggaran', en: 'Added Fiscal Year', tone: 'emerald' },
  FISCAL_YEAR_UPDATED: { id: 'Mengubah Tahun Anggaran', en: 'Updated Fiscal Year', tone: 'blue' },
  FISCAL_YEAR_SET_ACTIVE: { id: 'Mengaktifkan Tahun Anggaran', en: 'Activated Fiscal Year', tone: 'emerald' },
  FISCAL_YEAR_DELETED: { id: 'Menghapus Tahun Anggaran', en: 'Deleted Fiscal Year', tone: 'rose' },
  CREATE_EVALUATION_CATEGORY: { id: 'Menambah Kategori Evaluasi', en: 'Added Evaluation Category', tone: 'emerald' },
  UPDATE_EVALUATION_CATEGORY: { id: 'Mengubah Kategori Evaluasi', en: 'Updated Evaluation Category', tone: 'blue' },
  DELETE_EVALUATION_CATEGORY: { id: 'Menghapus Kategori Evaluasi', en: 'Deleted Evaluation Category', tone: 'rose' },
  CREATE_EVALUATION_QUESTION: { id: 'Menambah Pertanyaan Evaluasi', en: 'Added Evaluation Question', tone: 'emerald' },
  UPDATE_EVALUATION_QUESTION: { id: 'Mengubah Pertanyaan Evaluasi', en: 'Updated Evaluation Question', tone: 'blue' },
  DELETE_EVALUATION_QUESTION: { id: 'Menghapus Pertanyaan Evaluasi', en: 'Deleted Evaluation Question', tone: 'rose' },
  CREATE_APPROVAL_STEP: { id: 'Menambah Tahap Approval', en: 'Added Approval Step', tone: 'emerald' },
  UPDATE_APPROVAL_STEP: { id: 'Mengubah Tahap Approval', en: 'Updated Approval Step', tone: 'blue' },
  DELETE_APPROVAL_STEP: { id: 'Menghapus Tahap Approval', en: 'Deleted Approval Step', tone: 'rose' },
  CREATE_USER: { id: 'Mendaftarkan Pengguna Baru', en: 'Created User Account', tone: 'emerald' },
  UPDATE_USER: { id: 'Mengubah Data Pengguna', en: 'Updated User Account', tone: 'blue' },
  DELETE_USER: { id: 'Menghapus Pengguna', en: 'Deleted User Account', tone: 'rose' },
  UPDATE_RBAC_PERMISSIONS: { id: 'Mengubah Hak Akses Peran', en: 'Updated Role Permissions', tone: 'amber' },
  CREATE_KARYAWAN: { id: 'Menambah Data Pegawai', en: 'Added Employee', tone: 'emerald' },
  UPDATE_KARYAWAN: { id: 'Mengubah Data Pegawai', en: 'Updated Employee', tone: 'blue' },
  DELETE_KARYAWAN: { id: 'Menghapus Data Pegawai', en: 'Deleted Employee', tone: 'rose' },
  EXPORT_AUDIT_LOGS_CSV: { id: 'Mengunduh Laporan Audit (CSV)', en: 'Exported Audit Report (CSV)', tone: 'slate' }
}

const FIELD_LABELS = {
  program_code: 'Kode Program',
  class_code: 'Kode Kelas',
  proposal_code: 'Kode Usulan TNA',
  memo_number: 'Nomor Memo',
  code: 'Kode',
  title: 'Judul',
  name: 'Nama',
  nama: 'Nama Pegawai',
  nik: 'NIK',
  email: 'Email',
  batch_name: 'Nama Angkatan',
  category: 'Kategori',
  department: 'Unit Kerja / Divisi',
  unit_initiator: 'Unit Pengusul',
  branch: 'Kantor Cabang',
  kantor_cabang: 'Kantor Cabang',
  position: 'Jabatan',
  jabatan: 'Jabatan',
  year: 'Tahun',
  method: 'Metode Pelaksanaan',
  location: 'Lokasi',
  location_or_url: 'Ruangan / Lokasi',
  facilitator: 'Fasilitator',
  trainer_name: 'Fasilitator / Pengajar',
  pic_name: 'Penanggung Jawab (PIC)',
  pic: 'PIC',
  start_date: 'Tanggal Mulai',
  end_date: 'Tanggal Selesai',
  daily_schedule: 'Jam Pelaksanaan',
  passing_grade: 'Nilai Minimum Lulus',
  max_quota: 'Kuota Peserta',
  is_unlimited: 'Kuota Tanpa Batas',
  execution_type: 'Tipe Kelas Program',
  program_type: 'Tipe Program',
  target_participants_count: 'Target Peserta',
  total_budget: 'Total Anggaran (RAB)',
  total_budget_requested: 'Total Usulan Anggaran',
  total_budget_approved: 'Anggaran Disetujui',
  realization_amount: 'Realisasi Anggaran',
  description: 'Deskripsi',
  notes: 'Catatan',
  feedback_notes: 'Catatan Evaluasi',
  rejection_notes: 'Catatan Penolakan / Revisi',
  status: 'Status',
  tna_status: 'Status Siklus TNA',
  dual_control_status: 'Status Kontrol Ganda',
  approval_status_badge: 'Status Persetujuan',
  is_active: 'Status Aktif',
  is_mandatory: 'Wajib',
  materials: 'Daftar Materi Program',
  target_positions: 'Sasaran Jabatan',
  competencies: 'Daftar Kompetensi',
  level: 'Level Kompetensi',
  level_label: 'Label Level Kompetensi',
  required_level: 'Level Target Minimum',
  current_level: 'Level Aktual Karyawan',
  cluster: 'Rumpun Kompetensi',
  documents: 'Dokumen Pendukung',
  evaluation_config: 'Pertanyaan Evaluasi',
  step_name: 'Nama Tahapan',
  role_name: 'Peran Penyetuju',
  role: 'Peran',
  sla_days: 'Batas Waktu (Hari)',
  subject: 'Perihal',
  receiver: 'Penerima',
  memo_date: 'Tanggal Memo',
  decision: 'Keputusan',
  updated_count: 'Jumlah Peserta Diperbarui',
  keys_count: 'Jumlah Hak Akses',
  controller_keys: 'Daftar Hak Akses',
  instructor_rating: 'Rating Pengajar',
  material_rating: 'Rating Materi',
  committee_rating: 'Rating Panitia',
  overall_avg: 'Rata-rata Keseluruhan'
}

export function getActionMeta(action, locale = 'id') {
  const mapped = ACTION_LABELS[action]
  if (mapped) {
    return {
      label: locale === 'en' ? mapped.en : mapped.id,
      tone: mapped.tone
    }
  }
  const clean = String(action || '').replace(/_/g, ' ').toLowerCase()
  return {
    label: clean.charAt(0).toUpperCase() + clean.slice(1),
    tone: 'slate'
  }
}

export function getActionBadgeClass(tone) {
  const map = {
    emerald: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    blue: 'bg-blue-50 text-[#0067AC] border-blue-200',
    amber: 'bg-amber-50 text-amber-700 border-amber-200',
    rose: 'bg-rose-50 text-rose-700 border-rose-200',
    slate: 'bg-gray-100 text-gray-700 border-gray-200'
  }
  return map[tone] || map.slate
}

export function getFieldLabel(key) {
  if (FIELD_LABELS[key]) return FIELD_LABELS[key]
  return String(key)
    .replace(/_/g, ' ')
    .replace(/\b\w/g, c => c.toUpperCase())
}

export function formatHumanValue(key, val, locale = 'id') {
  if (val === null || val === undefined || val === '') return '-'
  if (typeof val === 'boolean') return val ? (locale === 'en' ? 'Active / Yes' : 'Aktif / Ya') : (locale === 'en' ? 'Inactive / No' : 'Nonaktif / Tidak')
  if (Array.isArray(val)) {
    if (val.length === 0) return locale === 'en' ? 'None' : 'Kosong'
    if (typeof val[0] === 'object' && val[0] !== null) {
      return `${val.length} item (${val.slice(0, 2).map(x => x.material_name || x.name || x.question_id || x.title || '').filter(Boolean).join(', ')}${val.length > 2 ? ', ...' : ''})`
    }
    return `${val.length} item`
  }
  if (typeof val === 'object') return JSON.stringify(val)
  const str = String(val)
  if (/^\d{4}-\d{2}-\d{2}T/.test(str)) {
    return str.substring(0, 10)
  }
  if ((key.includes('budget') || key.includes('amount') || key === 'total_budget_cap') && !Number.isNaN(Number(val))) {
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val))
  }
  return str
}

export function getEntityDisplayLabel(log) {
  const vals = log.new_values || log.old_values || {}
  const code = vals.program_code || vals.class_code || vals.proposal_code || vals.memo_number || vals.code || vals.nik
  const name = vals.title || vals.batch_name || vals.name || vals.nama || vals.subject || vals.step_name || vals.role
  if (code && name) return `${code} — ${name}`
  if (code) return code
  if (name) return name
  return log.entity_id ? `#${log.entity_id}` : '-'
}

export function getHumanDiffs(log, locale = 'id') {
  const oldVals = log?.old_values && typeof log.old_values === 'object' ? log.old_values : {}
  const newVals = log?.new_values && typeof log.new_values === 'object' ? log.new_values : {}
  const keys = Array.from(new Set([...Object.keys(oldVals), ...Object.keys(newVals)]))
    .filter(k => !IGNORED_FIELDS.has(k))

  return keys.map(key => {
    const before = formatHumanValue(key, oldVals[key], locale)
    const after = formatHumanValue(key, newVals[key], locale)
    return {
      key,
      label: getFieldLabel(key),
      before,
      after,
      changed: before !== after
    }
  })
}

export function getHumanSummary(log, locale = 'id') {
  const diffs = getHumanDiffs(log, locale)
  if (diffs.length === 0) return locale === 'en' ? 'Activity recorded' : 'Aktivitas tercatat'

  const isUpdate = log.old_values && log.new_values
  const targetDiffs = isUpdate ? diffs.filter(d => d.changed) : diffs

  if (isUpdate && targetDiffs.length === 0) {
    return locale === 'en' ? 'Saved without field changes' : 'Disimpan tanpa perubahan kolom'
  }

  const labels = targetDiffs.slice(0, 3).map(d => d.label)
  const extra = targetDiffs.length > 3 ? ` (+${targetDiffs.length - 3} lainnya)` : ''
  const prefix = isUpdate ? (locale === 'en' ? 'Changed: ' : 'Mengubah: ') : ''
  return prefix + labels.join(', ') + extra
}

export function formatFriendlyDate(dateStr, locale = 'id') {
  if (!dateStr) return '-'
  const d = new Date(dateStr)
  if (Number.isNaN(d.getTime())) return String(dateStr).replace('T', ' ').substring(0, 16)
  return d.toLocaleDateString(locale === 'en' ? 'en-GB' : 'id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  })
}
