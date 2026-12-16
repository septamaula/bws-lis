<script setup>
import { computed } from 'vue'
import {
  Award,
  ShieldCheck,
  AlertTriangle,
  CheckCircle,
  FileText,
  Clock,
  Printer
} from 'lucide-vue-next'
import DataTable from '@/components/DataTable.vue'
import { useI18n } from '@/i18n'

const { l } = useI18n()

const props = defineProps({
  enrollments: {
    type: Array,
    default: () => []
  }
})

const emit = defineEmits(['view-certificate'])

// Generate certification database strictly from passed / certified participants in DB
const certificationData = computed(() => {
  return props.enrollments
    .filter(e => e.completion_status === 'PASSED' || Boolean(e.certificate_number))
    .map(e => {
      const issuedRaw = e.certificate_issued_at || e.updated_at || e.created_at || ''
      const issuedDate = issuedRaw ? String(issuedRaw).substring(0, 10) : '-'
      let expiryDate = '-'
      if (issuedDate !== '-') {
        const d = new Date(`${issuedDate}T00:00:00`)
        if (!Number.isNaN(d.getTime())) {
          d.setFullYear(d.getFullYear() + 3)
          expiryDate = d.toISOString().substring(0, 10)
        }
      }

      return {
        id: e.id,
        certNumber: e.certificate_number || e.participant_code || `CERT-${e.id}`,
        employeeName: e.participant_name || e.user?.name || '-',
        nik: e.nik || e.user?.nik || '-',
        department: e.department || e.user?.department || '-',
        certificationName: e.training_class?.program?.title || e.training_class?.batch_name || '-',
        issuedDate,
        expiryDate,
        status: 'ACTIVE',
        qrHash: `BWS-VER-${e.id}`
      }
    })
})

const activeCount = computed(() => certificationData.value.length)

const complianceRate = computed(() => {
  const mandatory = props.enrollments.filter(e => Boolean(e.training_class?.program?.is_mandatory))
  if (!mandatory.length) return props.enrollments.length ? Math.round((activeCount.value / props.enrollments.length) * 1000) / 10 : 0
  const passed = mandatory.filter(e => e.completion_status === 'PASSED').length
  return Math.round((passed / mandatory.length) * 1000) / 10
})

const expiringSoonCount = computed(() => {
  const now = Date.now()
  const ninetyDaysMs = 90 * 86400000
  return certificationData.value.filter(c => {
    if (!c.expiryDate || c.expiryDate === '-') return false
    const exp = new Date(`${c.expiryDate}T00:00:00`).getTime()
    return !Number.isNaN(exp) && exp >= now && exp - now <= ninetyDaysMs
  }).length
})

const certColumns = computed(() => [
  { key: 'certNumber', label: l('Certificate / License No.', 'Nomor Sertifikat / Lisensi'), sortable: true },
  { key: 'certificationName', label: l('Professional Certification Field', 'Bidang Sertifikasi Profesi'), sortable: true },
  { key: 'employeeName', label: l('License Holder', 'Nama Pemegang Lisensi'), sortable: true },
  { key: 'department', label: l('Work Unit / Branch', 'Unit Kerja / Cabang'), sortable: true },
  { key: 'issuedDate', label: l('Issue Date', 'Tanggal Terbit'), sortable: true, format: (val) => val ? val.substring(0, 10) : '-' },
  { key: 'expiryDate', label: l('Valid Until', 'Masa Berlaku s/d'), sortable: true, format: (val) => val ? val.substring(0, 10) : '-' },
  { key: 'status', label: l('License Status', 'Status Lisensi'), sortable: true, align: 'center' }
])
</script>

<template>
  <div class="flex flex-col gap-5">
    
    <!-- Top Summary Statistics Cards (Standard BWS Strip) -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <Award class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Active Licenses', 'Lisensi Aktif') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ activeCount }} {{ $l(activeCount === 1 ? 'License' : 'Licenses', 'Lisensi') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <ShieldCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('SMR License Compliance', 'Kepatuhan Lisensi SMR') }}</p>
          <p class="text-xl font-extrabold text-[#0067AC]">{{ complianceRate }}% {{ $l('Compliant', 'Sesuai') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <AlertTriangle class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Expiring < 90 Days', 'Kedaluwarsa < 90 Hari') }}</p>
          <p class="text-xl font-extrabold text-amber-600">{{ expiringSoonCount }} {{ $l('Licenses', 'Lisensi') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
          <FileText class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('QR Verification', 'Verifikasi QR') }}</p>
          <p class="text-xl font-extrabold text-purple-700">{{ $l('Anti-Fraud', 'Anti-Pemalsuan') }}</p>
        </div>
      </div>
    </div>

    <!-- Certifications Standard Table Component -->
    <DataTable
      :data="certificationData"
      :columns="certColumns"
      date-key="issuedDate"
      export-filename="bws_employee_certifications"
      :default-per-page="10"
    >
      <!-- Custom Cell: Certificate Number -->
      <template #cell-certNumber="{ row }">
        <span class="font-mono text-xs font-bold text-[#0067AC] block">{{ row.certNumber }}</span>
        <span class="text-[10px] text-gray-400 font-mono">{{ row.qrHash }}</span>
      </template>

      <!-- Custom Cell: Certification Name -->
      <template #cell-certificationName="{ row }">
        <div class="max-w-[250px]">
          <p class="font-bold text-xs text-gray-900 leading-tight truncate">{{ row.certificationName }}</p>
          <p class="text-[10px] text-gray-400 mt-0.5 truncate">{{ $l('Banking Professional Certification Body', 'Lembaga Sertifikasi Profesi Perbankan') }}</p>
        </div>
      </template>

      <!-- Custom Cell: Employee Name -->
      <template #cell-employeeName="{ row }">
        <div class="max-w-[200px]">
          <p class="font-semibold text-xs text-gray-800 truncate">{{ row.employeeName }}</p>
          <p class="font-mono text-[10px] text-gray-400 truncate">{{ row.nik }}</p>
        </div>
      </template>

      <!-- Custom Cell: Status -->
      <template #cell-status="{ row }">
        <span class="inline-flex items-center gap-1.5 text-xs font-semibold px-3 py-1 rounded-full bg-emerald-50 text-[#0067AC] whitespace-nowrap">
          <span class="w-1.5 h-1.5 rounded-full bg-[#0067AC] shrink-0"></span>
          {{ $l('Valid & Active', 'Aktif & Berlaku') }}
        </span>
      </template>

      <!-- Action Column Slot -->
      <template #action="{ row }">
        <button
          @click="emit('view-certificate', row)"
          class="flex items-center gap-1 px-3 py-1.5 rounded-full bg-emerald-50 hover:bg-emerald-100 text-[#0067AC] text-xs font-semibold transition"
          :title="$l('Open Digital E-Certificate', 'Buka Lembar E-Sertifikat Digital')"
        >
          <Printer class="w-3 h-3" />
          <span>{{ $l('Print', 'Cetak') }}</span>
        </button>
      </template>
    </DataTable>

  </div>
</template>

