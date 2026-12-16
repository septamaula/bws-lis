<script setup>
import { ref, computed, watch } from 'vue'
import {
  CheckCircle2,
  AlertCircle,
  Save,
  FileSpreadsheet,
  Download,
  Upload,
  ArrowRightLeft,
  X
} from 'lucide-vue-next'
import * as XLSX from 'xlsx'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'

const { l, locale } = useI18n()

const props = defineProps({
  classId: {
    type: [Number, String],
    required: true
  },
  trainingClass: {
    type: Object,
    default: null
  },
  otherBatchEnrollments: {
    type: Array,
    default: () => []
  },
  classStats: {
    type: Object,
    default: () => ({})
  }
})

const emit = defineEmits(['refresh-class'])

const selectedSessionId = ref(null)
const attendanceRecords = ref({})
const isSavingAttendance = ref(false)
const localFeedback = ref({ type: '', message: '' })

// Cross-batch manual quick transfer
const selectedOtherBatchEnrollmentId = ref('')

// Attendance Excel Import modal state
const showAttendanceImportModal = ref(false)
const attendanceImportFileName = ref('')
const attendanceImportError = ref('')
const attendanceImportSessionNotice = ref('')
const attendanceImportPreview = ref([])
const attendanceImportBlocked = ref([])
const attendanceImportUnmatched = ref([])

const currentSession = computed(() => {
  return (props.trainingClass?.sessions || []).find(s => Number(s.id) === Number(selectedSessionId.value))
})

function initAttendanceState() {
  if (!props.trainingClass) return
  const currentSessId = selectedSessionId.value
  const records = {}
  const defaultTime = currentSession.value?.start_time ? `${currentSession.value.start_time} WIB` : '08:15 WIB'

  ;(props.trainingClass.enrollments || []).forEach(e => {
    const existingAtt = currentSessId
      ? e.attendances?.find(a => Number(a.class_session_id) === Number(currentSessId))
      : (e.attendances?.find(a => a.class_session_id === null) || e.attendances?.[0])
    records[e.id] = {
      status: existingAtt?.status || 'HADIR',
      check_in_time: existingAtt?.check_in_time || defaultTime,
      notes: existingAtt?.notes || ''
    }
  })
  attendanceRecords.value = records
}

watch(
  () => props.trainingClass,
  (cls) => {
    if (!cls) return
    const sessions = cls.sessions || []
    if (sessions.length > 0 && (!selectedSessionId.value || !sessions.some(s => Number(s.id) === Number(selectedSessionId.value)))) {
      selectedSessionId.value = sessions[0].id
    }
    initAttendanceState()
  },
  { immediate: true, deep: true }
)

function formatSessionDate(dateStr) {
  if (!dateStr) return '-'
  const isoDay = String(dateStr).substring(0, 10)
  const parsed = new Date(`${isoDay}T00:00:00`)
  if (Number.isNaN(parsed.getTime())) return isoDay
  return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-US' : 'id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric'
  }).format(parsed)
}

function onSessionChange(sessId) {
  selectedSessionId.value = sessId
  initAttendanceState()
}

const sessionSelectOptions = computed(() =>
  (props.trainingClass?.sessions || []).map(s => {
    const formattedDate = formatSessionDate(s.session_date)
    const titlePart = s.topic || s.session_name || l('Training Session', 'Sesi Pelatihan')
    return {
      value: s.id,
      label: `${l('Session', 'Sesi')} ${s.session_number} — ${titlePart} (${formattedDate})`,
      subLabel: `${formattedDate} • ${s.start_time || '08:30'} - ${s.end_time || '16:30'} WIB`
    }
  })
)

const currentSessionStats = computed(() => {
  const records = Object.values(attendanceRecords.value)
  const total = records.length
  if (!total) return { total: 0, hadir: 0, izin: 0, sakit: 0, alpa: 0, pct: 0 }
  const hadir = records.filter(r => r.status === 'HADIR').length
  const izin = records.filter(r => r.status === 'IZIN').length
  const sakit = records.filter(r => r.status === 'SAKIT').length
  const alpa = records.filter(r => r.status === 'ALPA').length
  return {
    total,
    hadir,
    izin,
    sakit,
    alpa,
    pct: Math.round((hadir / total) * 100)
  }
})

function getCrossBatchConflictReason(otherEnr) {
  if (!otherEnr) return null
  const batchLabel = otherEnr.batch_name || otherEnr.class_code || l('other batch', 'batch lain')
  if (otherEnr.has_scores_or_cert) {
    return l(
      `Already has exam scores / evaluation / certificate in ${batchLabel}.`,
      `Sudah memiliki nilai ujian, evaluasi, atau sertifikat di ${batchLabel}.`
    )
  }

  const sessions = Array.isArray(otherEnr.recorded_sessions) ? otherEnr.recorded_sessions : []
  if (sessions.length === 0) return null

  const activeSession = currentSession.value
  const targetSessNum = Number(activeSession?.session_number || 1)
  const targetDay = Number(activeSession?.day || 1)

  const conflict = sessions.find(s => {
    const sNum = Number(s.session_number || 1)
    const sDay = Number(s.day || 1)
    return !activeSession || sNum >= targetSessNum || sDay > targetDay
  })

  if (conflict) {
    return l(
      `Already recorded in ${batchLabel} on same/subsequent session (Session ${conflict.session_number} — ${conflict.topic}: ${conflict.status}).`,
      `Sudah tercatat di ${batchLabel} pada sesi materi yang sama/setelahnya (Sesi ${conflict.session_number} — ${conflict.topic}: ${conflict.status}).`
    )
  }
  return null
}

const otherBatchSelectOptions = computed(() => [
  {
    value: '',
    label: l('-- Select Employee from Another Batch of Same Program --', '-- Pilih Peserta dari Batch Lain (Program Sama) --')
  },
  ...(props.otherBatchEnrollments || []).map(e => {
    const conflict = getCrossBatchConflictReason(e)
    return {
      value: e.id,
      disabled: Boolean(conflict),
      label: `[${e.nik || '-'}] ${e.participant_name || 'Peserta'}${conflict ? l(' (Locked)', ' (Terkunci)') : ''}`,
      subLabel: conflict
        ? conflict
        : `${l('Currently in:', 'Saat ini di:')} ${e.batch_name || e.class_code || '-'} • ${e.position || '-'}`
    }
  })
])

const transferImportCount = computed(() =>
  attendanceImportPreview.value.filter(item => item.is_transfer).length
)

function formatAttendanceShort(status) {
  if (status === 'HADIR') return l('PRS', 'HAD')
  if (status === 'IZIN') return l('EXC', 'IZN')
  if (status === 'SAKIT') return l('SCK', 'SKT')
  if (status === 'ALPA') return l('ABS', 'ALP')
  return status?.substring(0, 3) || '-'
}

async function handleQuickMarkAllPresent() {
  isSavingAttendance.value = true
  localFeedback.value = { type: '', message: '' }
  try {
    await apiClient.post(`/classes/${props.classId}/attendance/quick-all`, {
      session_id: selectedSessionId.value || null
    })
    localFeedback.value = {
      type: 'success',
      message: l('All participants in this class have been marked as present.', 'Seluruh peserta kelas ini berhasil ditandai hadir.')
    }
    Object.keys(attendanceRecords.value).forEach(k => {
      attendanceRecords.value[k].status = 'HADIR'
      attendanceRecords.value[k].check_in_time = currentSession.value?.start_time ? `${currentSession.value.start_time} WIB` : '08:15 WIB'
    })
    emit('refresh-class')
  } catch (err) {
    localFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to mark all participants present.', 'Gagal menandai seluruh hadir.')
    }
  } finally {
    isSavingAttendance.value = false
  }
}

async function saveAttendanceRows(rows) {
  isSavingAttendance.value = true
  localFeedback.value = { type: '', message: '' }
  try {
    const payload = {
      session_id: selectedSessionId.value || null,
      attendances: rows
    }
    const { data } = await apiClient.post(`/classes/${props.classId}/attendance`, payload)
    localFeedback.value = {
      type: 'success',
      message: data?.message || l('Session attendance records have been saved.', 'Presensi sesi berhasil disimpan.')
    }
    emit('refresh-class')
    return true
  } catch (err) {
    localFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save attendance records.', 'Gagal menyimpan presensi.')
    }
    return false
  } finally {
    isSavingAttendance.value = false
  }
}

async function handleSaveAttendance() {
  const rows = Object.entries(attendanceRecords.value).map(([enrollmentId, att]) => ({
    enrollment_id: parseInt(enrollmentId, 10),
    status: att.status,
    check_in_time: att.check_in_time,
    notes: att.notes
  }))
  if (rows.length === 0) {
    localFeedback.value = {
      type: 'error',
      message: l('No participants to save attendance for.', 'Belum ada peserta pada batch ini untuk disimpan presensinya.')
    }
    return
  }
  await saveAttendanceRows(rows)
}

async function handleTransferAndMarkPresent() {
  if (!selectedOtherBatchEnrollmentId.value) return
  const target = (props.otherBatchEnrollments || []).find(
    e => Number(e.id) === Number(selectedOtherBatchEnrollmentId.value)
  )
  if (!target) return
  const conflict = getCrossBatchConflictReason(target)
  if (conflict) {
    localFeedback.value = { type: 'error', message: conflict }
    return
  }
  const defaultTime = currentSession.value?.start_time ? `${currentSession.value.start_time} WIB` : '08:15 WIB'
  const ok = await saveAttendanceRows([
    {
      enrollment_id: target.id,
      nik: target.nik,
      name: target.participant_name,
      status: 'HADIR',
      check_in_time: defaultTime,
      notes: l(
        `Auto-moved from ${target.batch_name || target.class_code || 'other batch'}`,
        `Pindah otomatis dari ${target.batch_name || target.class_code || 'batch lain'}`
      )
    }
  ])
  if (ok) {
    selectedOtherBatchEnrollmentId.value = ''
  }
}

function openAttendanceImportModal() {
  attendanceImportFileName.value = ''
  attendanceImportError.value = ''
  attendanceImportSessionNotice.value = ''
  attendanceImportPreview.value = []
  attendanceImportBlocked.value = []
  attendanceImportUnmatched.value = []
  showAttendanceImportModal.value = true
}

function normalizeAttendanceStatus(raw) {
  const s = String(raw || '').trim().toUpperCase()
  if (['HADIR', 'PRESENT', 'PRS', 'H', 'ATTEND', 'ATTENDED'].includes(s)) return 'HADIR'
  if (['IZIN', 'EXCUSED', 'EXC', 'I', 'DISPENSASI', 'PERMIT'].includes(s)) return 'IZIN'
  if (['SAKIT', 'SICK', 'SCK', 'S'].includes(s)) return 'SAKIT'
  if (['ALPA', 'ALPHA', 'ABSENT', 'ABS', 'A', 'TIDAK HADIR'].includes(s)) return 'ALPA'
  return ''
}

function downloadAttendanceExcel(format = 'xlsx') {
  const c = props.trainingClass
  const classCode = c?.class_code || 'CLS-2026-001'
  const sessionNum = currentSession.value?.session_number || 1
  const defaultTime = currentSession.value?.start_time ? `${currentSession.value.start_time} WIB` : '08:30 WIB'
  const enrollments = c?.enrollments || []

  const header = ['NIK', 'Participant Name', 'Status', 'Check-In Time', 'Notes']
  const rows = enrollments.length > 0
    ? enrollments.map(e => [
        e.nik || e.user?.nik || '',
        e.participant_name || e.user?.name || '',
        attendanceRecords.value[e.id]?.status || 'HADIR',
        attendanceRecords.value[e.id]?.check_in_time || defaultTime,
        attendanceRecords.value[e.id]?.notes || ''
      ])
    : [
        ['BWS-001', 'Contoh Peserta 1', 'HADIR', defaultTime, ''],
        ['BWS-002', 'Contoh Peserta 2', 'IZIN', '', 'Surat Tugas Cabang']
      ]

  const wb = XLSX.utils.book_new()
  const ws = XLSX.utils.aoa_to_sheet([header, ...rows])
  ws['!cols'] = [{ wch: 16 }, { wch: 30 }, { wch: 14 }, { wch: 16 }, { wch: 32 }]
  XLSX.utils.book_append_sheet(wb, ws, 'Attendance')

  const fileName = `Presensi_${classCode}_Sesi${sessionNum}`
  if (format === 'csv') {
    const csv = XLSX.utils.sheet_to_csv(ws)
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `${fileName}.csv`
    a.click()
    URL.revokeObjectURL(url)
    return
  }

  const wsRef = XLSX.utils.aoa_to_sheet([
    ['Status', 'Keterangan'],
    ['HADIR', 'Peserta hadir mengikuti sesi'],
    ['IZIN', 'Peserta izin / dispensasi tugas'],
    ['SAKIT', 'Peserta sakit'],
    ['ALPA', 'Peserta tidak hadir tanpa keterangan']
  ])
  wsRef['!cols'] = [{ wch: 14 }, { wch: 42 }]
  XLSX.utils.book_append_sheet(wb, wsRef, 'Allowed Status')

  const wsMeta = XLSX.utils.aoa_to_sheet([
    ['Field', 'Value'],
    ['class_id', String(c?.id || props.classId || '')],
    ['class_code', String(classCode)],
    ['batch_name', String(c?.batch_name || '')],
    ['program_id', String(c?.program_id || '')],
    ['session_id', String(currentSession.value?.id || '')],
    ['session_number', String(sessionNum)]
  ])
  wsMeta['!cols'] = [{ wch: 18 }, { wch: 36 }]
  XLSX.utils.book_append_sheet(wb, wsMeta, 'Class Metadata')

  XLSX.writeFile(wb, `${fileName}.xlsx`)
}

function readWorkbookClassMetadata(wb) {
  const metaSheetName = wb.SheetNames.find(n => n.toLowerCase().includes('metadata'))
  if (!metaSheetName) return null
  const rows = XLSX.utils.sheet_to_json(wb.Sheets[metaSheetName], { defval: '' })
  const meta = {}
  rows.forEach(r => {
    const k = String(r.Field || r.field || '').trim().toLowerCase()
    const v = String(r.Value ?? r.value ?? '').trim()
    if (k) meta[k] = v
  })
  return Object.keys(meta).length > 0 ? meta : null
}

function handleAttendanceFileChange(event) {
  const file = event.target.files?.[0]
  if (!file) return
  attendanceImportFileName.value = file.name
  attendanceImportError.value = ''
  attendanceImportSessionNotice.value = ''
  attendanceImportPreview.value = []
  attendanceImportBlocked.value = []
  attendanceImportUnmatched.value = []

  const reader = new FileReader()
  reader.onload = (e) => {
    try {
      const data = new Uint8Array(e.target.result)
      const wb = XLSX.read(data, { type: 'array' })

      // Verify workbook class metadata if present (prevents importing wrong class's exported file)
      const meta = readWorkbookClassMetadata(wb)
      if (meta) {
        const currentClassId = String(props.trainingClass?.id || props.classId || '')
        const currentClassCode = String(props.trainingClass?.class_code || '')
        const mismatchId = meta.class_id && currentClassId && meta.class_id !== currentClassId
        const mismatchCode = meta.class_code && currentClassCode && meta.class_code !== currentClassCode
        if (mismatchId || mismatchCode) {
          attendanceImportError.value = l(
            `This Excel file was exported for class ${meta.class_code || meta.class_id} (${meta.batch_name || 'another class'}), not this class (${currentClassCode || currentClassId}). Please export from this class first.`,
            `File Excel ini diekspor untuk kelas ${meta.class_code || meta.class_id} (${meta.batch_name || 'kelas lain'}), bukan untuk kelas ini (${currentClassCode || currentClassId}). Silakan ekspor dari kelas ini terlebih dahulu.`
          )
          return
        }
        const activeSessNum = currentSession.value?.session_number
        if (meta.session_number && activeSessNum && Number(meta.session_number) !== Number(activeSessNum)) {
          attendanceImportSessionNotice.value = l(
            `Note: This Excel file was exported for Session ${meta.session_number}, and will be applied to Session ${activeSessNum}.`,
            `Catatan: File Excel ini diekspor dari Sesi ${meta.session_number}, dan akan diterapkan ke Sesi ${activeSessNum}.`
          )
        }
      }

      const sheetName = wb.SheetNames.find(n => n.toLowerCase().includes('attendance')) || wb.SheetNames[0]
      const ws = wb.Sheets[sheetName]
      const raw = XLSX.utils.sheet_to_json(ws, { defval: '' })

      if (!raw || raw.length === 0) {
        attendanceImportError.value = l('File is empty or has no attendance rows.', 'File kosong atau tidak memiliki baris presensi.')
        return
      }

      const currentEnrollments = props.trainingClass?.enrollments || []
      const byNik = new Map()
      const byName = new Map()
      currentEnrollments.forEach(enr => {
        const nik = String(enr.nik || enr.user?.nik || '').trim().toUpperCase()
        const name = String(enr.participant_name || enr.user?.name || '').trim().toUpperCase()
        if (nik) byNik.set(nik, enr)
        if (name) byName.set(name, enr)
      })

      const otherByNik = new Map()
      const otherByName = new Map()
      ;(props.otherBatchEnrollments || []).forEach(enr => {
        const nik = String(enr.nik || '').trim().toUpperCase()
        const name = String(enr.participant_name || '').trim().toUpperCase()
        if (nik) otherByNik.set(nik, enr)
        if (name) otherByName.set(name, enr)
      })

      const matched = []
      const blocked = []
      const unmatched = []

      raw.forEach((row, idx) => {
        const norm = {}
        Object.entries(row).forEach(([k, v]) => {
          norm[String(k).trim().toLowerCase().replace(/[^a-z0-9]/g, '')] = v
        })

        const nikVal = String(norm.nik || '').trim()
        const nameVal = String(norm.participantname || norm.nama || norm.name || '').trim()
        const rawStatus = norm.status || norm.statuspresensi || norm.kehadiran || ''
        const status = normalizeAttendanceStatus(rawStatus)
        const checkIn = String(norm.checkintime || norm.jammasuk || norm.checkin || '').trim()
        const notes = String(norm.notes || norm.catatan || norm.dispensasi || '').trim()

        if (!nikVal && !nameVal) return

        const currentHit = byNik.get(nikVal.toUpperCase()) || byName.get(nameVal.toUpperCase())
        const otherHit = !currentHit ? (otherByNik.get(nikVal.toUpperCase()) || otherByName.get(nameVal.toUpperCase())) : null
        const enrollment = currentHit || otherHit

        if (!enrollment) {
          unmatched.push({ row: idx + 2, nik: nikVal || '-', name: nameVal || '-' })
          return
        }

        if (!status) {
          unmatched.push({
            row: idx + 2,
            nik: nikVal || enrollment.nik || '-',
            name: `${enrollment.participant_name || enrollment.user?.name} (${l('Invalid status', 'Status tidak valid')}: "${rawStatus}")`
          })
          return
        }

        if (otherHit) {
          const conflictReason = getCrossBatchConflictReason(otherHit)
          if (conflictReason) {
            blocked.push({
              row: idx + 2,
              nik: otherHit.nik || '-',
              name: otherHit.participant_name || '-',
              reason: conflictReason
            })
            return
          }
        }

        matched.push({
          enrollment_id: enrollment.id,
          nik: enrollment.nik || enrollment.user?.nik || '-',
          name: enrollment.participant_name || enrollment.user?.name || '-',
          status,
          check_in_time: checkIn || (status === 'HADIR' ? (attendanceRecords.value[enrollment.id]?.check_in_time || '08:30 WIB') : ''),
          notes,
          is_transfer: Boolean(otherHit),
          from_batch: otherHit ? (otherHit.batch_name || otherHit.class_code || l('Other Batch', 'Batch Lain')) : null
        })
      })

      if (matched.length === 0 && blocked.length === 0 && unmatched.length === 0) {
        attendanceImportError.value = l('No valid attendance columns found (expected NIK, Status).', 'Kolom presensi tidak ditemukan (pastikan ada kolom NIK dan Status).')
        return
      }

      attendanceImportPreview.value = matched
      attendanceImportBlocked.value = blocked
      attendanceImportUnmatched.value = unmatched
    } catch (err) {
      attendanceImportError.value = err.message || l('Failed to parse attendance file.', 'Gagal membaca file presensi.')
    } finally {
      if (event.target) event.target.value = ''
    }
  }
  reader.readAsArrayBuffer(file)
}

async function applyAttendanceImport() {
  if (attendanceImportPreview.value.length === 0) return

  // Merge imported rows (including cross-batch transfers) with current UI rows
  const byEnrollmentId = new Map()
  Object.entries(attendanceRecords.value).forEach(([enrollmentId, att]) => {
    byEnrollmentId.set(Number(enrollmentId), {
      enrollment_id: Number(enrollmentId),
      status: att.status,
      check_in_time: att.check_in_time,
      notes: att.notes
    })
  })

  attendanceImportPreview.value.forEach(item => {
    byEnrollmentId.set(Number(item.enrollment_id), {
      enrollment_id: Number(item.enrollment_id),
      nik: item.nik !== '-' ? item.nik : null,
      name: item.name,
      status: item.status,
      check_in_time: item.check_in_time,
      notes: item.notes
    })
  })

  const ok = await saveAttendanceRows(Array.from(byEnrollmentId.values()))
  if (ok) {
    showAttendanceImportModal.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <!-- Feedback Banner -->
    <div
      v-if="localFeedback.message"
      :class="[
        'p-4 rounded-2xl flex items-center justify-between gap-3 text-xs font-semibold shadow-2xs border',
        localFeedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'
      ]"
    >
      <div class="flex items-center gap-2.5">
        <CheckCircle2 v-if="localFeedback.type !== 'error'" class="w-4 h-4 text-emerald-600 shrink-0" />
        <AlertCircle v-else class="w-4 h-4 text-rose-600 shrink-0" />
        <span>{{ localFeedback.message }}</span>
      </div>
      <button type="button" @click="localFeedback = { type: '', message: '' }" class="hover:opacity-75 cursor-pointer">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Session Selector & Excel Export / Import Toolbar -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-col xl:flex-row items-start xl:items-center justify-between gap-4">
      <div class="flex items-center gap-3 w-full xl:w-auto">
        <label class="text-xs font-bold text-gray-500 uppercase tracking-wider shrink-0">{{ $l('Active Session:', 'Pilih Sesi:') }}</label>
        <div v-if="sessionSelectOptions.length > 0" class="flex-1 xl:w-96">
          <AppSearchableSelect
            :model-value="selectedSessionId"
            @update:model-value="onSessionChange"
            :options="sessionSelectOptions"
            :placeholder="$l('-- Select Training Session --', '-- Pilih Sesi Pelatihan --')"
            :search-placeholder="$l('Search session or topic...', 'Cari sesi atau topik...')"
            input-class="bg-gray-50 border-gray-200 text-gray-800 font-bold py-2"
          />
        </div>
        <span v-else class="text-xs font-semibold text-gray-500">
          {{ $l('Class-wide Attendance (No sessions yet)', 'Presensi Kelas (Belum ada sesi)') }}
        </span>
      </div>

      <div class="flex items-center gap-2 shrink-0 w-full xl:w-auto justify-end flex-wrap">
        <button
          type="button"
          :disabled="isSavingAttendance"
          @click="downloadAttendanceExcel('xlsx')"
          class="px-3.5 py-2 rounded-full bg-white hover:bg-emerald-50 border border-emerald-300 text-emerald-700 text-xs font-bold transition flex items-center gap-1.5 shadow-2xs cursor-pointer disabled:opacity-50"
        >
          <Download class="w-3.5 h-3.5" />
          <span>{{ $l('Export Excel', 'Ekspor Excel') }}</span>
        </button>

        <button
          type="button"
          :disabled="isSavingAttendance"
          @click="openAttendanceImportModal"
          class="px-3.5 py-2 rounded-full bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] text-xs font-bold transition flex items-center gap-1.5 shadow-2xs cursor-pointer disabled:opacity-50"
        >
          <FileSpreadsheet class="w-3.5 h-3.5" />
          <span>{{ $l('Import Excel / CSV', 'Impor Excel / CSV') }}</span>
        </button>

        <button
          type="button"
          :disabled="isSavingAttendance || !(trainingClass?.enrollments?.length)"
          @click="handleQuickMarkAllPresent"
          class="px-3.5 py-2 rounded-full bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
        >
          <CheckCircle2 class="w-3.5 h-3.5" />
          <span>{{ $l('Mark All Present', 'Tandai Semua Hadir') }}</span>
        </button>

        <button
          type="button"
          :disabled="isSavingAttendance || !(trainingClass?.enrollments?.length)"
          @click="handleSaveAttendance"
          class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer disabled:opacity-50"
        >
          <Save class="w-3.5 h-3.5" />
          <span>{{ isSavingAttendance ? $l('Saving...', 'Menyimpan...') : $l('Save Attendance', 'Simpan Presensi') }}</span>
        </button>
      </div>
    </div>

    <!-- Cross-Batch Auto-Transfer Panel (When other batches in the same program have enrolled employees) -->
    <div
      v-if="otherBatchEnrollments && otherBatchEnrollments.length > 0"
      class="bg-amber-50/70 rounded-3xl p-4 sm:p-5 border border-amber-200/80 shadow-2xs flex flex-col lg:flex-row items-start lg:items-center justify-between gap-3"
    >
      <div class="flex items-start gap-3">
        <div class="w-9 h-9 rounded-2xl bg-amber-100 text-amber-800 flex items-center justify-center shrink-0">
          <ArrowRightLeft class="w-4 h-4" />
        </div>
        <div>
          <p class="text-xs font-extrabold text-amber-950">
            {{ $l('Attendee from Another Batch? (Auto-Transfer Batch)', 'Peserta Hadir dari Batch Lain? (Pindah Batch Otomatis)') }}
          </p>
          <p class="text-[11px] text-amber-800 mt-0.5">
            {{ $l(
              'If an employee enrolled in another batch attends this class (either selected here or via Excel import), they are automatically moved from the old batch to this batch.',
              'Jika karyawan yang terdaftar di batch lain hadir di kelas ini (dipilih di sini maupun lewat Impor Excel), sistem otomatis memindahkannya dari batch lama ke batch ini.'
            ) }}
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 w-full lg:w-auto shrink-0">
        <div class="flex-1 lg:w-80">
          <AppSearchableSelect
            v-model="selectedOtherBatchEnrollmentId"
            :options="otherBatchSelectOptions"
            :placeholder="$l('-- Select Employee from Other Batch --', '-- Pilih Peserta Batch Lain --')"
            :search-placeholder="$l('Search name, NIK, or batch...', 'Cari nama, NIK, atau batch...')"
            input-class="bg-white border-amber-300 text-gray-900 text-xs py-2"
          />
        </div>
        <button
          type="button"
          :disabled="!selectedOtherBatchEnrollmentId || isSavingAttendance"
          @click="handleTransferAndMarkPresent"
          class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold transition shrink-0 cursor-pointer disabled:opacity-40"
        >
          {{ $l('Mark Present & Move', 'Hadir & Pindah Batch') }}
        </button>
      </div>
    </div>

    <!-- Selected Session Header Info & Stats -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
      <div v-if="currentSession">
        <div class="flex items-center gap-2 text-xs">
          <span class="font-bold text-[#0067AC]">{{ $l('Session', 'Sesi') }} {{ currentSession.session_number }}</span>
          <span class="text-gray-300">•</span>
          <span class="text-gray-500">{{ formatSessionDate(currentSession.session_date) }}</span>
          <span class="text-gray-300">•</span>
          <span class="font-mono text-gray-600">{{ currentSession.start_time }} - {{ currentSession.end_time }} WIB</span>
        </div>
        <h3 class="text-base font-extrabold text-[#002855] mt-1">{{ currentSession.session_name }}</h3>
        <p class="text-xs text-gray-500 mt-0.5">{{ currentSession.topic || $l('BWS Training Material', 'Materi Pelatihan BWS') }}</p>
      </div>
      <div v-else>
        <h3 class="text-base font-extrabold text-[#002855]">{{ trainingClass?.batch_name || $l('Class Attendance', 'Presensi Kelas') }}</h3>
        <p class="text-xs text-gray-500 mt-0.5">{{ $l('Attendance summary for all participants in this batch.', 'Rekapitulasi kehadiran seluruh peserta pada batch ini.') }}</p>
      </div>

      <div class="flex items-center gap-2 shrink-0 flex-wrap">
        <span class="px-3 py-1 rounded-xl bg-emerald-50 text-emerald-700 text-xs font-extrabold">
          {{ currentSessionStats.hadir }} {{ $l('Present', 'Hadir') }}
        </span>
        <span class="px-3 py-1 rounded-xl bg-amber-50 text-amber-700 text-xs font-extrabold">
          {{ currentSessionStats.izin }} {{ $l('Excused', 'Izin') }}
        </span>
        <span class="px-3 py-1 rounded-xl bg-blue-50 text-blue-700 text-xs font-extrabold">
          {{ currentSessionStats.sakit }} {{ $l('Sick', 'Sakit') }}
        </span>
        <span class="px-3 py-1 rounded-xl bg-rose-50 text-rose-700 text-xs font-extrabold">
          {{ currentSessionStats.alpa }} {{ $l('Absent', 'Alpa') }}
        </span>
        <span class="px-3 py-1 rounded-xl bg-purple-50 text-purple-700 text-xs font-black font-mono">
          {{ currentSessionStats.pct }}%
        </span>
      </div>
    </div>

    <!-- Attendance Participant Input Table -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-4">
      <div class="flex items-center justify-between pb-2 border-b border-gray-100">
        <div>
          <h4 class="text-sm font-extrabold text-[#002855]">{{ $l('Participant Attendance Sheet', 'Daftar Presensi Peserta Diklat') }}</h4>
          <p class="text-[11px] text-gray-500">{{ $l('Select attendance status for participants in the active session or import via Excel.', 'Pilih status kehadiran peserta untuk sesi aktif atau impor melalui Excel.') }}</p>
        </div>
        <span class="text-xs text-gray-400 font-medium">
          {{ $l('Total:', 'Total:') }} {{ trainingClass?.enrollments?.length || 0 }} {{ $l('Participants', 'Peserta') }}
        </span>
      </div>

      <div class="overflow-x-auto border border-gray-100 rounded-2xl">
        <table class="w-full text-left text-xs">
          <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
            <tr>
              <th class="py-2.5 px-3 w-10 text-center">No</th>
              <th class="py-2.5 px-3">{{ $l('Employee Name & NIK', 'Nama Pegawai & NIK') }}</th>
              <th class="py-2.5 px-3">{{ $l('Division / Work Unit', 'Divisi / Unit Kerja') }}</th>
              <th class="py-2.5 px-3 w-64 text-center">{{ $l('Attendance Status', 'Status Presensi') }}</th>
              <th class="py-2.5 px-3 w-32">{{ $l('Check-In Time', 'Jam Masuk') }}</th>
              <th class="py-2.5 px-3">{{ $l('Notes / Dispensation', 'Catatan / Dispensasi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100 text-gray-700">
            <tr
              v-for="(e, idx) in (trainingClass?.enrollments || [])"
              :key="e.id"
              class="hover:bg-gray-50/50"
              :class="attendanceRecords[e.id]?.status === 'HADIR' ? 'bg-emerald-50/15' : attendanceRecords[e.id]?.status === 'ALPA' ? 'bg-rose-50/20' : ''"
            >
              <td class="py-2.5 px-3 text-center text-gray-400">{{ idx + 1 }}</td>
              <td class="py-2.5 px-3">
                <p class="font-bold text-gray-900">{{ e.participant_name || e.user?.name || $l('BWS Participant', 'Peserta BWS') }}</p>
                <p class="font-mono text-[10px] text-gray-400">{{ e.nik || e.user?.nik || '-' }}</p>
              </td>
              <td class="py-2.5 px-3 text-gray-600">
                <p>{{ e.department || e.user?.department || 'Operations' }}</p>
                <p class="text-[10px] text-gray-400">{{ e.position || e.user?.role_name || '-' }}</p>
              </td>
              <td class="py-2.5 px-3">
                <div v-if="attendanceRecords[e.id]" class="flex items-center justify-center gap-1">
                  <button
                    type="button"
                    @click="attendanceRecords[e.id].status = 'HADIR'"
                    class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                    :class="attendanceRecords[e.id]?.status === 'HADIR' ? 'bg-emerald-600 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-emerald-50'"
                  >
                    {{ $l('Present', 'Hadir') }}
                  </button>
                  <button
                    type="button"
                    @click="attendanceRecords[e.id].status = 'IZIN'"
                    class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                    :class="attendanceRecords[e.id]?.status === 'IZIN' ? 'bg-amber-500 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-amber-50'"
                  >
                    {{ $l('Excused', 'Izin') }}
                  </button>
                  <button
                    type="button"
                    @click="attendanceRecords[e.id].status = 'SAKIT'"
                    class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                    :class="attendanceRecords[e.id]?.status === 'SAKIT' ? 'bg-blue-600 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-blue-50'"
                  >
                    {{ $l('Sick', 'Sakit') }}
                  </button>
                  <button
                    type="button"
                    @click="attendanceRecords[e.id].status = 'ALPA'"
                    class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                    :class="attendanceRecords[e.id]?.status === 'ALPA' ? 'bg-rose-600 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-rose-50'"
                  >
                    {{ $l('Absent', 'Alpa') }}
                  </button>
                </div>
              </td>
              <td class="py-2.5 px-3">
                <input
                  v-if="attendanceRecords[e.id]"
                  type="text"
                  v-model="attendanceRecords[e.id].check_in_time"
                  placeholder="08:15 WIB"
                  class="w-full bg-white border border-gray-200 rounded-xl px-2 py-1 text-xs text-center font-mono text-gray-800 focus:outline-none focus:border-[#0067AC]"
                />
              </td>
              <td class="py-2.5 px-3">
                <input
                  v-if="attendanceRecords[e.id]"
                  type="text"
                  v-model="attendanceRecords[e.id].notes"
                  :placeholder="$l('Notes / assignment letter...', 'Catatan / surat tugas...')"
                  class="w-full bg-white border border-gray-200 rounded-xl px-2.5 py-1 text-xs text-gray-800 focus:outline-none focus:border-[#0067AC]"
                />
              </td>
            </tr>
            <tr v-if="!(trainingClass?.enrollments?.length)">
              <td colspan="6" class="py-8 text-center text-gray-400">
                {{ $l('No participants enrolled in this batch yet. Enroll participants in the Roster tab or pull from another batch above.', 'Belum ada peserta terdaftar dalam angkatan ini. Daftarkan peserta di tab Daftar Peserta atau tarik dari batch lain di atas.') }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Attendance Summary Table -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-3">
      <div class="flex items-center justify-between pb-2 border-b border-gray-100">
        <div>
          <h4 class="text-sm font-extrabold text-[#002855]">{{ $l('Class Attendance Summary', 'Rekapitulasi Kehadiran Peserta') }}</h4>
          <p class="text-[11px] text-gray-500">{{ $l('Minimum attendance requirement for certification is ≥ 80%.', 'Syarat minimal kelulusan sertifikasi adalah kehadiran ≥ 80%.') }}</p>
        </div>
        <span class="text-xs font-bold text-[#0067AC]">
          {{ classStats?.eligible_for_cert_count || 0 }} / {{ trainingClass?.enrollments?.length || 0 }} {{ $l('Eligible ≥ 80%', 'Memenuhi Syarat ≥ 80%') }}
        </span>
      </div>

      <div class="overflow-x-auto border border-gray-100 rounded-2xl">
        <table class="w-full text-left text-xs">
          <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
            <tr>
              <th class="py-2.5 px-3 w-10 text-center whitespace-nowrap">No</th>
              <th class="py-2.5 px-3 min-w-[220px] whitespace-nowrap">{{ $l('Employee Name', 'Nama Pegawai') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Status', 'Status') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Attendance', 'Kehadiran') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Eligibility Status', 'Status Kelayakan') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100 text-gray-700">
            <tr v-for="(e, idx) in (trainingClass?.enrollments || [])" :key="e.id" class="hover:bg-gray-50/50">
              <td class="py-2.5 px-3 text-center text-gray-400">{{ idx + 1 }}</td>
              <td class="py-2.5 px-3 font-bold text-gray-900 whitespace-nowrap">{{ e.participant_name || e.user?.name }}</td>
              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <span
                  class="inline-block px-2 py-0.5 rounded text-[10px] font-bold"
                  :class="e.attendances?.[0]?.status === 'HADIR' ? 'bg-emerald-100 text-emerald-800' : e.attendances?.[0]?.status === 'IZIN' ? 'bg-amber-100 text-amber-800' : e.attendances?.[0]?.status === 'SAKIT' ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-500'"
                >
                  {{ formatAttendanceShort(e.attendances?.[0]?.status) }}
                </span>
              </td>
              <td class="py-2.5 px-3 text-center font-mono font-black text-[#0067AC] whitespace-nowrap">
                {{ e.attendance_percentage || 0 }}%
              </td>
              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <span
                  class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-bold whitespace-nowrap"
                  :class="e.attendance_percentage >= 80 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'"
                >
                  {{ e.attendance_percentage >= 80 ? $l('Eligible', 'Memenuhi Syarat') : $l('Not Eligible', 'Belum Memenuhi') }}
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Modal Import Presensi Excel / CSV -->
    <div v-if="showAttendanceImportModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs">
      <div class="bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100 space-y-4 max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div>
              <h3 class="font-extrabold text-sm text-[#002855]">
                {{ $l('Import Session Attendance (CSV / Excel)', 'Impor Presensi Sesi (CSV / Excel)') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ $l('Employees enrolled in another batch of this program are automatically transferred to this batch.', 'Pegawai yang terdaftar di batch lain pada program yang sama akan otomatis dipindahkan ke batch ini.') }}
              </p>
            </div>
          </div>
          <button type="button" @click="showAttendanceImportModal = false" class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Step 1: Download Template -->
        <div class="bg-[#f8fafc] rounded-2xl p-4 border border-gray-200 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
          <div>
            <p class="text-xs font-extrabold text-[#002855]">
              {{ $l('Step 1: Export / Download Attendance Sheet', 'Langkah 1: Ekspor / Unduh Templat Presensi') }}
            </p>
            <p class="text-[11px] text-gray-500">
              {{ $l('Template is pre-filled with enrolled participants. Allowed Status: HADIR, IZIN, SAKIT, ALPA.', 'Templat sudah berisi daftar peserta terdaftar. Status valid: HADIR, IZIN, SAKIT, ALPA.') }}
            </p>
          </div>
          <div class="flex items-center gap-2 shrink-0">
            <button
              type="button"
              @click="downloadAttendanceExcel('xlsx')"
              class="px-3.5 py-2 rounded-xl bg-white border border-gray-300 hover:border-[#0067AC] text-[#0067AC] text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
            >
              <Download class="w-3.5 h-3.5" />
              <span>{{ $l('Export .xlsx', 'Ekspor .xlsx') }}</span>
            </button>
            <button
              type="button"
              @click="downloadAttendanceExcel('csv')"
              class="px-3.5 py-2 rounded-xl bg-white border border-gray-300 hover:border-[#0067AC] text-gray-700 hover:text-[#0067AC] text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
            >
              <Download class="w-3.5 h-3.5" />
              <span>{{ $l('Export .csv', 'Ekspor .csv') }}</span>
            </button>
          </div>
        </div>

        <!-- Step 2: Upload File -->
        <label class="border-2 border-dashed border-gray-300 hover:border-[#0067AC] rounded-2xl p-5 flex flex-col items-center justify-center gap-2 cursor-pointer transition bg-gray-50/50">
          <Upload class="w-6 h-6 text-[#0067AC]" />
          <span class="text-xs font-bold text-gray-800">
            {{ attendanceImportFileName || $l('Step 2: Select .xlsx, .xls, or .csv attendance file', 'Langkah 2: Pilih file presensi .xlsx, .xls, atau .csv') }}
          </span>
          <span class="text-[10px] text-gray-400">
            {{ $l('Columns: NIK, Participant Name, Status (HADIR/IZIN/SAKIT/ALPA), Check-In Time, Notes', 'Kolom: NIK, Participant Name, Status (HADIR/IZIN/SAKIT/ALPA), Check-In Time, Notes') }}
          </span>
          <input type="file" accept=".xlsx,.xls,.csv" class="hidden" @change="handleAttendanceFileChange" />
        </label>

        <div v-if="attendanceImportError" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
          <AlertCircle class="w-4 h-4 shrink-0" />
          <span>{{ attendanceImportError }}</span>
        </div>

        <div v-if="attendanceImportSessionNotice" class="p-3 rounded-xl bg-blue-50 border border-blue-200 text-[#002855] text-xs flex items-center gap-2">
          <AlertCircle class="w-4 h-4 text-[#0067AC] shrink-0" />
          <span>{{ attendanceImportSessionNotice }}</span>
        </div>

        <div v-if="attendanceImportPreview.length > 0 || attendanceImportBlocked.length > 0 || attendanceImportUnmatched.length > 0" class="flex-1 overflow-auto space-y-3">
          <div class="flex flex-wrap items-center gap-2 text-xs">
            <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 font-bold border border-emerald-200">
              {{ attendanceImportPreview.length }} {{ $l('Matched Participants', 'Peserta Cocok') }}
            </span>
            <span v-if="transferImportCount > 0" class="px-2.5 py-1 rounded-full bg-amber-50 text-amber-800 font-bold border border-amber-200 flex items-center gap-1">
              <ArrowRightLeft class="w-3 h-3" />
              <span>{{ transferImportCount }} {{ $l('Auto-Move from Other Batch', 'Pindah Batch Otomatis') }}</span>
            </span>
            <span v-if="attendanceImportBlocked.length > 0" class="px-2.5 py-1 rounded-full bg-rose-50 text-rose-800 font-bold border border-rose-200">
              {{ attendanceImportBlocked.length }} {{ $l('Transfer Blocked (Session Conflict)', 'Pindah Ditolak (Bentrok Sesi)') }}
            </span>
            <span v-if="attendanceImportUnmatched.length > 0" class="px-2.5 py-1 rounded-full bg-gray-100 text-gray-700 font-bold border border-gray-200">
              {{ attendanceImportUnmatched.length }} {{ $l('Skipped / Unmatched', 'Dilewati / Tidak Cocok') }}
            </span>
          </div>

          <div v-if="attendanceImportPreview.length > 0" class="border border-gray-200 rounded-2xl overflow-auto max-h-56">
            <table class="w-full text-left text-xs">
              <thead class="bg-gray-50 text-gray-600 font-bold border-b border-gray-200 sticky top-0">
                <tr>
                  <th class="py-2 px-3 whitespace-nowrap">NIK</th>
                  <th class="py-2 px-3 whitespace-nowrap">{{ $l('Participant Name', 'Nama Peserta') }}</th>
                  <th class="py-2 px-3 text-center whitespace-nowrap">Status</th>
                  <th class="py-2 px-3 whitespace-nowrap">{{ $l('Check-In', 'Jam Masuk') }}</th>
                  <th class="py-2 px-3 whitespace-nowrap">{{ $l('Notes', 'Catatan') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="item in attendanceImportPreview" :key="item.enrollment_id" :class="item.is_transfer ? 'bg-amber-50/40' : ''">
                  <td class="py-2 px-3 font-mono text-[#0067AC] whitespace-nowrap">{{ item.nik }}</td>
                  <td class="py-2 px-3 font-bold text-gray-900 whitespace-nowrap">
                    <span>{{ item.name }}</span>
                    <span
                      v-if="item.is_transfer"
                      class="ml-1.5 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 border border-amber-300 text-[10px] font-bold"
                    >
                      <ArrowRightLeft class="w-2.5 h-2.5" />
                      {{ $l('Move from:', 'Pindah dari:') }} {{ item.from_batch }}
                    </span>
                  </td>
                  <td class="py-2 px-3 text-center whitespace-nowrap">
                    <span
                      class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                      :class="item.status === 'HADIR' ? 'bg-emerald-100 text-emerald-800' : item.status === 'IZIN' ? 'bg-amber-100 text-amber-800' : item.status === 'SAKIT' ? 'bg-blue-100 text-blue-800' : 'bg-rose-100 text-rose-800'"
                    >
                      {{ item.status }}
                    </span>
                  </td>
                  <td class="py-2 px-3 font-mono text-gray-600 whitespace-nowrap">{{ item.check_in_time || '-' }}</td>
                  <td class="py-2 px-3 text-gray-600">{{ item.notes || '-' }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-if="attendanceImportBlocked.length > 0" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-[11px] text-rose-900 space-y-1">
            <p class="font-bold">{{ $l('Blocked Cross-Batch Transfers (Already Recorded on Same/Subsequent Material Session):', 'Pindah Batch Ditolak (Sudah Ada Riwayat pada Sesi Materi yang Sama/Setelahnya):') }}</p>
            <ul class="list-disc pl-4 space-y-0.5">
              <li v-for="(b, i) in attendanceImportBlocked" :key="i">
                {{ $l('Row', 'Baris') }} {{ b.row }}: <strong>{{ b.nik }} — {{ b.name }}</strong>: {{ b.reason }}
              </li>
            </ul>
          </div>

          <div v-if="attendanceImportUnmatched.length > 0" class="p-3 rounded-xl bg-amber-50/70 border border-amber-200 text-[11px] text-amber-900 space-y-1">
            <p class="font-bold">{{ $l('Unmatched / Invalid Rows (will be skipped):', 'Baris Tidak Cocok / Tidak Valid (akan dilewati):') }}</p>
            <ul class="list-disc pl-4 space-y-0.5">
              <li v-for="(u, i) in attendanceImportUnmatched.slice(0, 5)" :key="i">
                {{ $l('Row', 'Baris') }} {{ u.row }}: {{ u.nik }} — {{ u.name }}
              </li>
            </ul>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100 shrink-0">
          <button
            type="button"
            @click="showAttendanceImportModal = false"
            class="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 cursor-pointer"
          >
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="attendanceImportPreview.length === 0 || isSavingAttendance"
            @click="applyAttendanceImport"
            class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition disabled:opacity-40 cursor-pointer"
          >
            {{ isSavingAttendance ? $l('Saving...', 'Menyimpan...') : $l('Apply & Save Attendance', 'Terapkan & Simpan Presensi') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
