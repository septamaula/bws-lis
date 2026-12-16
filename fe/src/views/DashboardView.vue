<script setup>
import { ref, computed, onMounted, onUnmounted, watch, nextTick, defineAsyncComponent } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
const baseUrl = import.meta.env.BASE_URL || '/'
import {
  LayoutGrid,
  Compass,
  Layers,
  Presentation,
  Users,
  ClipboardCheck,
  Wallet,
  Award,
  BarChart3,
  KeyRound,
  Search,
  ShieldCheck,
  ShieldAlert,
  Bell,
  RefreshCw,
  ChevronDown,
  ChevronRight,
  LogOut,
  PieChart,
  FileSpreadsheet,
  FolderKanban,
  FileUp,
  BookOpenCheck,
  Send,
  CalendarClock,
  MailCheck,
  UserCheck,
  Activity,
  ListTodo,
  UploadCloud,
  Receipt,
  FilePlus2,
  CalendarPlus,
  FileCheck2,
  Stamp,
  CheckCircle,
  AlertTriangle,
  Scale,
  Calendar,
  Sliders,
  Plus,
  Download,
  FolderTree,
  CalendarRange,
  Workflow,
  Users2,
  FileText,
  ArrowRightLeft,
  MapPin,
  BookOpen,
  History
} from 'lucide-vue-next'

// Lazy-loaded Modular Components (code-split per module for faster initial load)
const OverviewModule = defineAsyncComponent(() => import('@/components/modules/OverviewModule.vue'))
const TnaModule = defineAsyncComponent(() => import('@/components/modules/TnaModule.vue'))
const ProgramModule = defineAsyncComponent(() => import('@/components/modules/ProgramModule.vue'))
const ClassModule = defineAsyncComponent(() => import('@/components/modules/ClassModule.vue'))
const ParticipantsModule = defineAsyncComponent(() => import('@/components/modules/ParticipantsModule.vue'))
const EvalModule = defineAsyncComponent(() => import('@/components/modules/EvalModule.vue'))
const EvaluationMasterModule = defineAsyncComponent(() => import('@/components/modules/EvaluationMasterModule.vue'))
const TaskModule = defineAsyncComponent(() => import('@/components/modules/TaskModule.vue'))
const MemoModule = defineAsyncComponent(() => import('@/components/modules/MemoModule.vue'))
const TransactionModule = defineAsyncComponent(() => import('@/components/modules/TransactionModule.vue'))
const CertificationModule = defineAsyncComponent(() => import('@/components/modules/CertificationModule.vue'))
const ReportingModule = defineAsyncComponent(() => import('@/components/modules/ReportingModule.vue'))
const UserRbacModule = defineAsyncComponent(() => import('@/components/modules/UserRbacModule.vue'))
const TnaCreatePage = defineAsyncComponent(() => import('@/components/modules/tna/TnaCreatePage.vue'))
const TnaDetailPage = defineAsyncComponent(() => import('@/components/modules/tna/TnaDetailPage.vue'))
const TnaBudgetTransferModule = defineAsyncComponent(() => import('@/components/modules/tna/TnaBudgetTransferModule.vue'))
const TnaHistoryModule = defineAsyncComponent(() => import('@/components/modules/tna/TnaHistoryModule.vue'))
const TnaMonitoringModule = defineAsyncComponent(() => import('@/components/modules/tna/TnaMonitoringModule.vue'))
const MultiApprovalSettingModule = defineAsyncComponent(() => import('@/components/modules/settings/MultiApprovalSettingModule.vue'))
const CategoryMasterModule = defineAsyncComponent(() => import('@/components/modules/CategoryMasterModule.vue'))
const YearMasterModule = defineAsyncComponent(() => import('@/components/modules/YearMasterModule.vue'))
const MaterialMasterModule = defineAsyncComponent(() => import('@/components/modules/MaterialMasterModule.vue'))
const FacilitatorMasterModule = defineAsyncComponent(() => import('@/components/modules/FacilitatorMasterModule.vue'))
const BiCategoryMasterModule = defineAsyncComponent(() => import('@/components/modules/BiCategoryMasterModule.vue'))
const CompetencyModule = defineAsyncComponent(() => import('@/components/modules/CompetencyModule.vue'))
const LocationMasterModule = defineAsyncComponent(() => import('@/components/modules/LocationMasterModule.vue'))
const BusinessProcessFlowchartModule = defineAsyncComponent(() => import('@/components/modules/BusinessProcessFlowchartModule.vue'))

// Import Modals
import TnaModal from '@/components/modals/TnaModal.vue'
import ClassModal from '@/components/modals/ClassModal.vue'
import CertificateModal from '@/components/modals/CertificateModal.vue'
import AppBreadcrumb from '@/components/AppBreadcrumb.vue'

const router = useRouter()
const route = useRoute()
const auth = useAuthStore()
const { l } = useI18n()

// Data State fetched from Backend REST API
const loading = ref(true)
const kpis = ref({})
const tnaProposals = ref([])
const trainingPrograms = ref([])
const trainingClasses = ref([])
const enrollments = ref([])
const tasks = ref([])
const financials = ref([])
const transactionFlowSteps = ref([])
const auditLogs = ref([])
const availableRoles = ref([])

// Alert Banner & Toast State
const flashSuccess = ref('')
const flashError = ref('')
const globalSearch = ref('')

// Navigation Tabs State (10 Modules matching Mockup)
const activeTab = ref('dashboard')
const rbacSubTab = ref('users')
const activeFiscalYear = ref(2026)

// TNA, Program, Class & Transaction View State: 'list' | 'create' | 'detail' | 'edit'
const tnaViewMode = ref('list')
const programViewMode = ref('list')
const classViewMode = ref('list')
const transactionViewMode = ref('list')
const taskViewMode = ref('list')
const competencyViewMode = ref('dashboard') // 'dashboard' | 'dictionary' | 'employees' | 'master'
const selectedTnaProposalId = ref(null)
const selectedTnaHistoryId = ref(null)
const selectedProgramId = ref(null)
const selectedClassId = ref(null)
const breadcrumbSource = ref(null) // { type: 'program', id, label } | { type: 'tna-history', id, label }
const selectedTransactionId = ref(null)
const programModuleRef = ref(null)
const classModuleRef = ref(null)
const memoModuleRef = ref(null)

const isSubViewActive = computed(() => {
  if (activeTab.value === 'tna' && ['create', 'edit', 'detail'].includes(tnaViewMode.value)) return true
  if (activeTab.value === 'program' && programViewMode.value !== 'list') return true
  if (activeTab.value === 'class' && classViewMode.value !== 'list') return true
  if (activeTab.value === 'transaction' && transactionViewMode.value !== 'list') return true
  if (activeTab.value === 'task' && taskViewMode.value !== 'list') return true
  if (activeTab.value === 'memo' && memoModuleRef.value?.viewMode !== 'list') return true
  return false
})

let isSyncingFromRoute = false

function syncStateFromRoute() {
  isSyncingFromRoute = true
  const tab = route.meta?.tab || 'dashboard'
  activeTab.value = tab

  if (tab === 'tna') {
    const view = route.meta?.view || 'list'
    tnaViewMode.value = view
    if ((view === 'detail' || view === 'edit') && route.params.id) {
      selectedTnaProposalId.value = Number(route.params.id)
    } else if (view === 'list' || view === 'create') {
      selectedTnaProposalId.value = null
    }
  } else if (tab === 'tna-history') {
    selectedTnaHistoryId.value = route.params.id ? Number(route.params.id) : null
  } else if (tab === 'program') {
    const view = route.meta?.view || 'list'
    programViewMode.value = view
    if ((view === 'detail' || view === 'edit') && route.params.id) {
      selectedProgramId.value = Number(route.params.id)
    } else if (['list', 'create', 'facilitator', 'bi_categories'].includes(view)) {
      selectedProgramId.value = null
    }
  } else if (tab === 'competency') {
    const viewParam = route.params.view
    competencyViewMode.value = ['dictionary', 'employees', 'master', 'dashboard'].includes(viewParam)
      ? viewParam
      : 'dashboard'
  } else if (tab === 'class') {
    const view = route.meta?.view || 'list'
    classViewMode.value = view === 'create' ? 'list' : view
    if ((view === 'detail' || view === 'edit') && route.params.id) {
      selectedClassId.value = Number(route.params.id)
    } else if (view === 'list' || view === 'create' || view === 'locations' || view === 'materials') {
      selectedClassId.value = null
    }
  } else if (tab === 'task') {
    const view = route.meta?.view || 'list'
    taskViewMode.value = view
  } else if (tab === 'transaction') {
    const view = route.meta?.view || 'list'
    transactionViewMode.value = view
    if ((view === 'detail' || view === 'edit' || view === 'payment_form_detail') && route.params.id) {
      selectedTransactionId.value = Number(route.params.id)
    } else if (['monitoring', 'list', 'create', 'payment_details', 'payment_forms'].includes(view)) {
      selectedTransactionId.value = null
    }
  } else if (tab === 'rbac') {
    const sub = route.params.subTab || 'users'
    rbacSubTab.value = sub === 'approval-settings' ? 'approval_settings' : sub
  }

  nextTick(() => {
    isSyncingFromRoute = false
  })
}

function buildUrlFromState() {
  const tab = activeTab.value
  if (tab === 'dashboard') return '/dashboard'
  if (tab === 'tna-monitoring') return '/tna-monitoring'
  if (tab === 'tna') {
    if (tnaViewMode.value === 'create') return '/tna/create'
    if (tnaViewMode.value === 'main_categories') return '/tna/main-categories'
    if (tnaViewMode.value === 'categories') return '/tna/categories'
    if (tnaViewMode.value === 'years') return '/tna/years'
    if (tnaViewMode.value === 'budget_transfer') return '/tna/budget-transfer'
    if (tnaViewMode.value === 'detail' && selectedTnaProposalId.value) return `/tna/${selectedTnaProposalId.value}`
    if (tnaViewMode.value === 'edit' && selectedTnaProposalId.value) return `/tna/${selectedTnaProposalId.value}/edit`
    return '/tna'
  }
  if (tab === 'tna-history') {
    return selectedTnaHistoryId.value ? `/tna-history/${selectedTnaHistoryId.value}` : '/tna-history'
  }
  if (tab === 'program') {
    if (programViewMode.value === 'create') return '/program/create'
    if (programViewMode.value === 'facilitator') return '/program/facilitator'
    if (programViewMode.value === 'bi_categories') return '/program/bi-categories'
    if (programViewMode.value === 'detail' && selectedProgramId.value) return `/program/${selectedProgramId.value}`
    if (programViewMode.value === 'edit' && selectedProgramId.value) return `/program/${selectedProgramId.value}/edit`
    return '/program'
  }
  if (tab === 'competency') {
    if (competencyViewMode.value && competencyViewMode.value !== 'dashboard') {
      return `/competency/${competencyViewMode.value}`
    }
    return '/competency'
  }
  if (tab === 'class') {
    if (classViewMode.value === 'create') return '/class/create'
    if (classViewMode.value === 'locations') return '/class/locations'
    if (classViewMode.value === 'materials') return '/class/materials'
    if (classViewMode.value === 'detail' && selectedClassId.value) return `/class/${selectedClassId.value}`
    if (classViewMode.value === 'edit' && selectedClassId.value) return `/class/${selectedClassId.value}/edit`
    return '/class'
  }
  if (tab === 'task') {
    if (taskViewMode.value === 'monitoring') return '/task/monitoring'
    return taskViewMode.value === 'create' ? '/task/create' : '/task'
  }
  if (tab === 'transaction') {
    if (transactionViewMode.value === 'monitoring') return '/transaction/monitoring'
    if (transactionViewMode.value === 'create') return '/transaction/create'
    if (transactionViewMode.value === 'payment_details') return '/transaction/payment-details'
    if (transactionViewMode.value === 'payment_forms') return '/transaction/payment-forms'
    if (transactionViewMode.value === 'payment_form_detail' && selectedTransactionId.value) return `/transaction/payment-forms/${selectedTransactionId.value}`
    if (transactionViewMode.value === 'detail' && selectedTransactionId.value) return `/transaction/${selectedTransactionId.value}`
    if (transactionViewMode.value === 'edit' && selectedTransactionId.value) return `/transaction/${selectedTransactionId.value}/edit`
    return '/transaction'
  }
  if (tab === 'rbac') {
    const sub = rbacSubTab.value === 'approval_settings' ? 'approval-settings' : rbacSubTab.value
    return sub && sub !== 'users' ? `/rbac/${sub}` : '/rbac'
  }
  return `/${tab}`
}

watch(() => route.fullPath, () => {
  syncStateFromRoute()
}, { immediate: true })

const DASHBOARD_FED_TABS = new Set(['dashboard', 'participants', 'task', 'transaction', 'certification', 'reporting'])
const fullDashboardLoaded = ref(false)

watch(activeTab, (newTab, oldTab) => {
  if (!isSyncingFromRoute) {
    breadcrumbSource.value = null
    if (oldTab === 'tna' && newTab !== 'tna') {
      tnaViewMode.value = 'list'
    }
    if (oldTab === 'program' && newTab !== 'program') {
      programViewMode.value = 'list'
    }
    if (oldTab === 'class' && newTab !== 'class') {
      classViewMode.value = 'list'
    }
    if (oldTab === 'transaction' && newTab !== 'transaction') {
      transactionViewMode.value = 'list'
    }
    if (oldTab === 'task' && newTab !== 'task') {
      taskViewMode.value = 'list'
    }
    if (newTab === 'rbac' && ['categories', 'years'].includes(rbacSubTab.value)) {
      rbacSubTab.value = 'users'
    }
  }
  if (DASHBOARD_FED_TABS.has(newTab) && !fullDashboardLoaded.value) {
    fetchDashboard({ summaryOnly: false })
  }
})

watch(rbacSubTab, (val) => {
  if (['categories', 'years'].includes(val)) {
    rbacSubTab.value = 'users'
  }
})

watch([activeTab, tnaViewMode, programViewMode, classViewMode, transactionViewMode, taskViewMode, competencyViewMode, rbacSubTab, selectedTnaProposalId, selectedTnaHistoryId, selectedProgramId, selectedClassId, selectedTransactionId], () => {
  if (isSyncingFromRoute) return
  const targetPath = buildUrlFromState()
  if (route.path !== targetPath) {
    router.push(targetPath)
  }
})

function openTnaDetail(proposalId) {
  selectedTnaProposalId.value = proposalId
  tnaViewMode.value = 'detail'
}

function openTnaEdit(proposalId) {
  selectedTnaProposalId.value = proposalId
  tnaViewMode.value = 'edit'
}

function openTnaTransfer(proposalId) {
  selectedTnaProposalId.value = proposalId || null
  tnaViewMode.value = 'budget_transfer'
}

function handleTnaCreated(payload) {
  const isObj = typeof payload === 'object' && payload !== null
  const msg = isObj
    ? (payload.message || l('TNA document has been saved.', 'Dokumen TNA berhasil disimpan.'))
    : payload
  const newId = isObj ? (payload.proposal?.id || payload.id) : null
  const wasEdit = isObj ? !!payload.wasEdit : (tnaViewMode.value === 'edit')

  flashSuccess.value = msg
  if (!wasEdit && newId) {
    selectedTnaProposalId.value = Number(newId)
    tnaViewMode.value = 'edit'
  } else if (wasEdit) {
    tnaViewMode.value = 'detail'
  } else {
    tnaViewMode.value = 'list'
  }
  fetchDashboard()
}

function handleCreateProgram() {
  if (programModuleRef.value?.openCreate) {
    programModuleRef.value.openCreate()
  } else {
    programViewMode.value = 'create'
  }
}

function handleOpenClassCreateFromProgram(programId) {
  const prog = trainingPrograms.value.find(p => Number(p.id) === Number(programId))
  breadcrumbSource.value = programId ? { type: 'program', id: programId, label: prog?.title || prog?.program_code || `#${programId}` } : null
  activeTab.value = 'class'
  setTimeout(() => {
    classModuleRef.value?.openCreate(programId)
  }, 100)
}

function handleOpenClassDetailFromProgram(classId) {
  if (activeTab.value === 'program' && selectedProgramId.value) {
    const prog = trainingPrograms.value.find(p => Number(p.id) === Number(selectedProgramId.value))
    breadcrumbSource.value = { type: 'program', id: selectedProgramId.value, label: prog?.title || prog?.program_code || `#${selectedProgramId.value}` }
  } else if (activeTab.value === 'tna-history' && selectedTnaHistoryId.value) {
    breadcrumbSource.value = { type: 'tna-history', id: selectedTnaHistoryId.value, label: l('TNA History', 'Riwayat TNA') }
  }
  activeTab.value = 'class'
  selectedClassId.value = classId
  classViewMode.value = 'detail'
  fetchDashboard()
}

function handleOpenProgramDetailFromHistory(programId) {
  if (activeTab.value === 'tna-history' && selectedTnaHistoryId.value) {
    breadcrumbSource.value = { type: 'tna-history', id: selectedTnaHistoryId.value, label: l('TNA History', 'Riwayat TNA') }
  }
  activeTab.value = 'program'
  selectedProgramId.value = programId
  programViewMode.value = 'detail'
}

function handleOpenTnaDetailFromHistory(proposalId) {
  if (activeTab.value === 'tna-history' && selectedTnaHistoryId.value) {
    breadcrumbSource.value = { type: 'tna-history', id: selectedTnaHistoryId.value, label: l('TNA History', 'Riwayat TNA') }
  }
  activeTab.value = 'tna'
  selectedTnaProposalId.value = proposalId
  tnaViewMode.value = 'detail'
}

const breadcrumbItems = computed(() => {
  if (activeTab.value === 'dashboard') return []

  const items = [
    {
      key: 'root-dashboard',
      label: l('Dashboard', 'Dasbor'),
      onClick: () => {
        breadcrumbSource.value = null
        activeTab.value = 'dashboard'
      }
    }
  ]

  const src = breadcrumbSource.value
  const currentTna = selectedTnaProposalId.value
    ? tnaProposals.value.find(t => Number(t.id) === Number(selectedTnaProposalId.value))
    : null
  const currentProg = selectedProgramId.value
    ? trainingPrograms.value.find(p => Number(p.id) === Number(selectedProgramId.value))
    : null
  const currentClass = selectedClassId.value
    ? trainingClasses.value.find(c => Number(c.id) === Number(selectedClassId.value))
    : null

  if (src?.type === 'tna-history' && activeTab.value !== 'tna-history') {
    items.push({
      key: 'src-tna-history',
      label: l('TNA History', 'Riwayat TNA'),
      onClick: () => {
        selectedTnaHistoryId.value = src.id
        activeTab.value = 'tna-history'
        breadcrumbSource.value = null
      }
    })
  }

  switch (activeTab.value) {
    case 'tna': {
      items.push({
        key: 'tna-list',
        label: l('TNA & Plan', 'TNA & Perencanaan'),
        onClick: tnaViewMode.value !== 'list' ? () => { selectedTnaProposalId.value = null; tnaViewMode.value = 'list' } : null
      })
      if (tnaViewMode.value === 'create') {
        items.push({ key: 'tna-create', label: l('New TNA Proposal', 'Usulan TNA Baru') })
      } else if (tnaViewMode.value === 'detail' && selectedTnaProposalId.value) {
        items.push({
          key: 'tna-detail',
          label: currentTna?.proposal_code || `TNA #${selectedTnaProposalId.value}`,
          fullLabel: currentTna?.proposal_code || `TNA #${selectedTnaProposalId.value}`
        })
      } else if (tnaViewMode.value === 'edit' && selectedTnaProposalId.value) {
        items.push({
          key: 'tna-detail',
          label: currentTna?.proposal_code || `TNA #${selectedTnaProposalId.value}`,
          onClick: () => { tnaViewMode.value = 'detail' }
        })
        items.push({ key: 'tna-edit', label: l('Edit TNA', 'Ubah TNA') })
      } else if (tnaViewMode.value === 'budget_transfer') {
        items.push({ key: 'tna-transfer', label: l('Budget Transfer', 'Transfer Anggaran') })
      } else if (tnaViewMode.value === 'categories') {
        items.push({ key: 'tna-cat', label: l('Training Categories', 'Kategori Pelatihan') })
      } else if (tnaViewMode.value === 'main_categories') {
        items.push({ key: 'tna-main-cat', label: l('Main Categories', 'Main Category') })
      } else if (tnaViewMode.value === 'years') {
        items.push({ key: 'tna-years', label: l('Fiscal Years', 'Tahun Anggaran') })
      }
      break
    }

    case 'tna-monitoring': {
      items.push({
        key: 'tna-monitoring',
        label: l('TNA Monitoring', 'Monitoring TNA')
      })
      break
    }

    case 'tna-history': {
      items.push({
        key: 'tna-history',
        label: l('TNA History', 'Riwayat TNA'),
        onClick: selectedTnaHistoryId.value ? () => { selectedTnaHistoryId.value = null } : null
      })
      if (selectedTnaHistoryId.value) {
        const histTna = tnaProposals.value.find(t => Number(t.id) === Number(selectedTnaHistoryId.value))
        items.push({
          key: 'tna-history-item',
          label: histTna?.proposal_code || `TNA #${selectedTnaHistoryId.value}`
        })
      }
      break
    }

    case 'program': {
      items.push({
        key: 'program-list',
        label: l('Training Programs', 'Program Pelatihan'),
        onClick: programViewMode.value !== 'list' ? () => { selectedProgramId.value = null; programViewMode.value = 'list' } : null
      })
      if (programViewMode.value === 'create') {
        items.push({ key: 'program-create', label: l('New Program', 'Program Baru') })
      } else if (programViewMode.value === 'detail' && selectedProgramId.value) {
        const label = currentProg?.title || currentProg?.program_code || `Program #${selectedProgramId.value}`
        items.push({ key: 'program-detail', label, fullLabel: label })
      } else if (programViewMode.value === 'edit' && selectedProgramId.value) {
        const label = currentProg?.title || currentProg?.program_code || `Program #${selectedProgramId.value}`
        items.push({
          key: 'program-detail',
          label,
          fullLabel: label,
          onClick: () => { programViewMode.value = 'detail' }
        })
        items.push({ key: 'program-edit', label: l('Edit Program', 'Ubah Program') })
      } else if (programViewMode.value === 'facilitator') {
        items.push({ key: 'program-fac', label: l('Facilitators', 'Lembaga & Fasilitator') })
      } else if (programViewMode.value === 'bi_categories') {
        items.push({ key: 'program-bi', label: l('BI Categories', 'Kategori BI') })
      }
      break
    }

    case 'class': {
      if (src?.type === 'program' && src.id) {
        items.push({
          key: 'src-prog-list',
          label: l('Training Programs', 'Program Pelatihan'),
          onClick: () => {
            breadcrumbSource.value = null
            selectedProgramId.value = null
            activeTab.value = 'program'
            programViewMode.value = 'list'
          }
        })
        items.push({
          key: 'src-prog-detail',
          label: src.label,
          fullLabel: src.label,
          onClick: () => {
            const pid = src.id
            breadcrumbSource.value = null
            activeTab.value = 'program'
            selectedProgramId.value = pid
            programViewMode.value = 'detail'
          }
        })
      } else {
        items.push({
          key: 'class-list',
          label: l('Training Classes', 'Kelas Pelatihan'),
          onClick: classViewMode.value !== 'list' ? () => { selectedClassId.value = null; classViewMode.value = 'list' } : null
        })
      }

      if (classViewMode.value === 'detail' && selectedClassId.value) {
        const label = currentClass?.batch_name || currentClass?.class_code || `Class #${selectedClassId.value}`
        items.push({ key: 'class-detail', label, fullLabel: label })
      } else if (classViewMode.value === 'edit' && selectedClassId.value) {
        const label = currentClass?.batch_name || currentClass?.class_code || `Class #${selectedClassId.value}`
        items.push({
          key: 'class-detail',
          label,
          fullLabel: label,
          onClick: () => { classViewMode.value = 'detail' }
        })
        items.push({ key: 'class-edit', label: l('Edit Class', 'Ubah Kelas') })
      } else if (classViewMode.value === 'locations') {
        items.push({ key: 'class-loc', label: l('Rooms & Locations', 'Ruangan & Lokasi') })
      } else if (classViewMode.value === 'materials') {
        items.push({ key: 'class-mat', label: l('Training Materials', 'Master Materi') })
      }
      break
    }

    case 'competency': {
      items.push({
        key: 'comp-dash',
        label: l('Competencies', 'Kompetensi'),
        onClick: competencyViewMode.value !== 'dashboard' ? () => { competencyViewMode.value = 'dashboard' } : null
      })
      if (competencyViewMode.value === 'dictionary') {
        items.push({ key: 'comp-dict', label: l('Competency Dictionary', 'Kamus Kompetensi') })
      } else if (competencyViewMode.value === 'employees') {
        items.push({ key: 'comp-emp', label: l('Employee Competencies', 'Kompetensi Karyawan') })
      } else if (competencyViewMode.value === 'master') {
        items.push({ key: 'comp-master', label: l('Master Competencies', 'Master Kompetensi') })
      }
      break
    }

    case 'eval-master': {
      items.push({
        key: 'eval-root',
        label: l('Evaluation & Scores', 'Evaluasi & Nilai'),
        onClick: () => { activeTab.value = 'eval' }
      })
      items.push({ key: 'eval-master-sub', label: l('Evaluation Master', 'Master Evaluasi') })
      break
    }

    case 'memo': {
      const mView = memoModuleRef.value?.viewMode
      items.push({
        key: 'memo-list',
        label: l('Memos', 'Memo Kedinasan'),
        onClick: mView && mView !== 'list' ? () => { memoModuleRef.value.viewMode = 'list' } : null
      })
      if (mView === 'create') {
        items.push({ key: 'memo-create', label: l('New Memo', 'Memo Baru') })
      } else if (mView === 'edit') {
        items.push({ key: 'memo-edit', label: l('Edit Memo', 'Ubah Memo') })
      } else if (mView === 'detail') {
        items.push({ key: 'memo-detail', label: l('Memo Details', 'Rincian Memo') })
      }
      break
    }

    case 'rbac': {
      items.push({
        key: 'rbac-root',
        label: l('Users & RBAC', 'Pengguna & RBAC'),
        onClick: rbacSubTab.value !== 'users' ? () => { rbacSubTab.value = 'users' } : null
      })
      if (rbacSubTab.value === 'karyawan') {
        items.push({ key: 'rbac-kar', label: l('Employee Master', 'Master Karyawan') })
      } else if (rbacSubTab.value === 'levels') {
        items.push({ key: 'rbac-lvl', label: l('Role Levels', 'Tingkat Peran') })
      } else if (rbacSubTab.value === 'matrix') {
        items.push({ key: 'rbac-mtx', label: l('Access Matrix', 'Matriks Hak Akses') })
      } else if (rbacSubTab.value === 'approvals' || rbacSubTab.value === 'approval_settings') {
        items.push({ key: 'rbac-app', label: l('Multi-Approval Rules', 'Pengaturan Persetujuan') })
      } else if (rbacSubTab.value === 'flowchart') {
        items.push({ key: 'rbac-flow', label: l('Process Flowchart', 'Bagan Alir Proses') })
      }
      break
    }

    default: {
      const mod = navigationModules.value.find(m => m.id === activeTab.value)
      items.push({
        key: `mod-${activeTab.value}`,
        label: mod?.name || currentTabTitle.value
      })
      break
    }
  }

  return items
})

const navigationModules = computed(() => [
  { id: 'dashboard', name: l('LIS Dashboard', 'Dasbor LIS') },
  { id: 'tna-monitoring', name: l('TNA Monitoring', 'Pemantauan TNA') },
  { id: 'tna', name: l('TNA & Plan', 'TNA & Perencanaan') },
  { id: 'tna-history', name: l('TNA History', 'Riwayat TNA') },
  { id: 'program', name: l('Training Programs', 'Program Kerja') },
  { id: 'class', name: l('Class Schedule', 'Jadwal Kelas') },
  { id: 'participants', name: l('Participants', 'Peserta Pelatihan') },
  { id: 'competency', name: l('Competencies & Matrix', 'Kompetensi & Agregasi') },
  { id: 'eval', name: l('Evaluation & Scores', 'Evaluasi & Nilai') },
  { id: 'task', name: l('Tasks', 'Penugasan') },
  { id: 'memo', name: l('Memos', 'Memo Kedinasan') },
  { id: 'transaction', name: l('Transactions & Claims', 'Transaksi & Klaim Biaya') },
  { id: 'certification', name: l('Mandatory Certifications', 'Sertifikasi Wajib') },
  { id: 'reporting', name: l('Reports & Audit', 'Laporan & Audit') },
  { id: 'rbac', name: l('Users & RBAC', 'Pengguna & RBAC') }
])

const currentTabTitle = computed(() => {
  switch (activeTab.value) {
    case 'dashboard': return l('Executive & Operational Dashboard', 'Dasbor Eksekutif & Operasional')
    case 'tna-monitoring': return l('Comprehensive TNA Monitoring', 'Pemantauan TNA Terpadu')
    case 'tna':
      if (tnaViewMode.value === 'main_categories') return l('Main Category Master (TNA)', 'Master Main Category (TNA)')
      if (tnaViewMode.value === 'categories') return l('Training Categories Master (TNA)', 'Master Kategori Pelatihan (TNA)')
      if (tnaViewMode.value === 'years') return l('Fiscal Years & TNA Status Master', 'Master Tahun Anggaran & Status TNA')
      if (tnaViewMode.value === 'budget_transfer') return l('TNA Budget Transfer Control', 'Modul Transfer Anggaran TNA')
      return l('TNA Directory', 'Daftar TNA')
    case 'tna-history': return l('TNA History', 'Riwayat TNA')
    case 'program':
      if (programViewMode.value === 'facilitator') return l('Institutions & Facilitators', 'Lembaga & Fasilitator')
      if (programViewMode.value === 'bi_categories') return l('BI Regulatory Categories', 'Kategori Regulasi BI')
      return l('Program Directory', 'Daftar Program')
    case 'competency':
      if (competencyViewMode.value === 'dictionary') return l('Competency Dictionary (By Position)', 'Kamus Kompetensi (Berdasarkan Jabatan)')
      if (competencyViewMode.value === 'employees') return l('Employee Competencies & Training History', 'Kompetensi Karyawan & Riwayat Pelatihan')
      if (competencyViewMode.value === 'master') return l('Master Competencies & Proficiency Levels', 'Master Kompetensi & Level Kemahiran')
      return l('Competency Dashboard & Gap Aggregation', 'Dashboard Kompetensi & Agregasi Kesenjangan')
    case 'class':
      if (classViewMode.value === 'locations') return l('Training Rooms & Locations', 'Ruangan & Lokasi Pelatihan')
      if (classViewMode.value === 'materials') return l('Training Material Master Data', 'Master Data Materi Pelatihan')
      return l('Class Directory', 'Daftar Kelas')
    case 'participants': return l('Participants & Activity Tracking', 'Peserta & Pelacakan Aktivitas')
    case 'eval': return l('Participant Evaluation & Scores', 'Evaluasi & Nilai Peserta')
    case 'task': return l('Assignments & Task Management', 'Penugasan & Manajemen Tugas')
    case 'memo': return l('Memo Directory', 'Daftar Memo')
    case 'transaction': return l('Financial Transactions & Reimbursements', 'Transaksi Keuangan & Penggantian Biaya')
    case 'certification': return l('Mandatory Certifications & Licenses', 'Sertifikasi Wajib & Lisensi Profesi')
    case 'reporting': return l('Reporting Center & Audit Trail', 'Pusat Pelaporan & Jejak Audit')
    case 'rbac':
      if (rbacSubTab.value === 'flowchart') return l('Business Process Flowchart', 'Bagan Alir Proses Bisnis')
      return l('User Management & Access Control Matrix (RBAC)', 'Manajemen Pengguna & Matriks Hak Akses (RBAC)')
    default: return l('Dashboard', 'Dasbor')
  }
})

const currentTabSubtitle = computed(() => {
  switch (activeTab.value) {
    case 'dashboard': return l('Integrated Learning & Development Operations Portal — Bank Woori Saudara', 'Portal Operasional Terpadu Pembelajaran & Pengembangan — Bank Woori Saudara')
    case 'tna-monitoring': return l('Monitor TNA execution across work programs, classes, budgets, realizations, evaluations, and issued certificates with Excel & PDF export', 'Pantau realisasi TNA secara menyeluruh mulai dari program kerja, kelas, anggaran, evaluasi, hingga sertifikat terbit beserta ekspor Excel & PDF')
    case 'tna':
      if (tnaViewMode.value === 'main_categories') return l('Manage top-level Main Category groupings (e.g. IT, Operations, Credit, Risk)', 'Kelola pengelompokan induk Main Category (mis. IT, Operasional, Kredit, Risiko)')
      if (tnaViewMode.value === 'categories') return l('Manage competency clusters, training subjects, and banking curriculum standards', 'Kelola rumpun kompetensi, mata pelatihan, dan standar kurikulum perbankan')
      if (tnaViewMode.value === 'years') return l('Manage fiscal budget years, regulatory ceilings, and active cycle statuses', 'Kelola tahun buku anggaran, batas pagu regulator, dan status periode aktif')
      if (tnaViewMode.value === 'budget_transfer') return l('Controlled budget reallocation between Approved & Open TNA training programs with non-negative remaining budget validation', 'Pemindahan pagu anggaran terkendali antar program pada TNA Approved & Open dengan validasi sisa anggaran tidak boleh minus')
      return l('Division Competency Needs Analysis & Annual Training Budget Proposals — Bank Woori Saudara', 'Perencanaan Kebutuhan Pelatihan & Usulan Anggaran Kompetensi Divisi — Bank Woori Saudara')
    case 'tna-history': return l('Trace complete TNA lineage across programs, classes, participants, certificates, and financial claims', 'Telusuri seluruh jejak relasi TNA mulai dari program, kelas, peserta, sertifikat, hingga klaim keuangan')
    case 'program':
      if (programViewMode.value === 'facilitator') return l('Manage training partner institutions, external vendors, and internal instructors', 'Kelola basis data mitra lembaga pelatihan, vendor eksternal, institusi, dan instruktur')
      if (programViewMode.value === 'bi_categories') return l('Manage Bank Indonesia regulatory compliance classifications', 'Kelola klasifikasi kepatuhan regulasi Bank Indonesia')
      return l('Work Plan Catalog, Training Curriculum, and BI Mandatory Certifications', 'Katalog Program Kerja, Kurikulum Pelatihan, dan Sertifikasi Wajib Regulasi BI')
    case 'competency':
      if (competencyViewMode.value === 'dictionary') return l('Map required competency standards (A, B, C, D) and target levels per Job Position', 'Tetapkan standar kompetensi wajib beserta level target pada setiap Jabatan')
      if (competencyViewMode.value === 'employees') return l('Manage employee achieved competencies synced automatically from passed training history', 'Kelola profil kompetensi karyawan yang terhubung otomatis dengan riwayat kelulusan pelatihan')
      if (competencyViewMode.value === 'master') return l('Manage competency catalog and proficiency levels (Level 1 - 4)', 'Kelola katalog kompetensi dan skala level kemahiran (Level 1 - 4)')
      return l('Live aggregation comparing Job Position standards against actual Employee competencies and training recommendations', 'Agregasi langsung antara standar kompetensi Jabatan vs kompetensi aktual Karyawan serta rekomendasi pelatihan')
    case 'class': return l('Training batch execution catalog, facilitators, schedules, and operational monitoring', 'Katalog pelaksanaan angkatan kelas pelatihan BWS, fasilitator, jadwal, dan pemantauan kelas')
    case 'participants': return l('Training participant roster, attendance records, and learning progress tracking', 'Basis data peserta pelatihan, kehadiran, dan pemantauan progres pembelajaran LIS')
    case 'eval': return l('Pre-test & post-test score summary and employee competency improvement analytics', 'Rekapitulasi nilai pra-tes & pasca-tes serta analisis peningkatan kompetensi pegawai')
    case 'task': return l('Action learning project submissions and independent assignment grading', 'Pemantauan pengumpulan proyek pembelajaran aksi & penilaian tugas mandiri peserta')
    case 'memo': return l('Internal assignment letters and external L&D correspondence numbering log', 'Pencatatan nomor surat kedinasan, penugasan internal, dan korespondensi eksternal Divisi L&D')
    case 'transaction': return l('Budget realization ledger, expense claims, and Dual-Control Maker-Checker authorizations', 'Buku transaksi realisasi anggaran, klaim biaya pelatihan, dan otorisasi kendali ganda')
    case 'certification': return l('Bank Indonesia & banking license compliance (Risk Management, Payment Systems, Treasury)', 'Kepatuhan lisensi perbankan & Bank Indonesia (Manajemen Risiko, Sistem Pembayaran, Tresuri)')
    case 'reporting': return l('Training realization report center, tiered sign-off, and audit trail logs', 'Pusat unduh laporan realisasi pelatihan, pengesahan berjenjang, dan rekam jejak audit')
    case 'rbac':
      if (rbacSubTab.value === 'flowchart') return l('End-to-end business process documentation: TNA, Classes, Evaluations, Realization & Reporting', 'Dokumentasi alur proses bisnis menyeluruh: TNA & Anggaran, Kelas, Evaluasi, Realisasi & Laporan')
      return l('Employee account configuration, role hierarchy levels, and access permission matrix', 'Konfigurasi akun pegawai, tingkat peran jabatan, dan matriks kendali hak akses')
    default: return l('Integrated Learning & Development Operations Portal — Bank Woori Saudara', 'Portal Operasional Terpadu Pembelajaran & Pengembangan — Bank Woori Saudara')
  }
})

async function handleDownloadAuditCsv() {
  try {
    const response = await apiClient.get('/audit/export', { responseType: 'blob' })
    const url = URL.createObjectURL(new Blob([response.data], { type: 'text/csv;charset=utf-8;' }))
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', `bws_audit_trail_${new Date().toISOString().slice(0, 10)}.csv`)
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  } catch (err) {
    flashError.value = l('Failed to download audit trail log file.', 'Gagal mengunduh berkas log jejak audit.')
  }
}

async function fetchDashboard(options = {}) {
  const summaryOnly = Boolean(options.summaryOnly)
  loading.value = true
  try {
    const { data } = await apiClient.get('/dashboard', {
      params: summaryOnly ? { summary: 1 } : {}
    })
    kpis.value = data.kpis
    tnaProposals.value = data.tnaProposals || []
    availableRoles.value = data.availableRoles || []
    transactionFlowSteps.value = data.transactionFlowSteps || []

    if (!summaryOnly) {
      trainingPrograms.value = data.trainingPrograms || []
      trainingClasses.value = data.trainingClasses || []
      enrollments.value = data.enrollments || []
      tasks.value = data.tasks || []
      financials.value = data.financials || []
      auditLogs.value = data.auditLogs || []
      fullDashboardLoaded.value = true
    } else {
      trainingClasses.value = data.trainingClasses || []
      financials.value = data.financials || []
    }

    if (data.active_year) {
      activeFiscalYear.value = typeof data.active_year === 'object' ? data.active_year.year : data.active_year
    } else {
      try {
        const { data: yearData } = await apiClient.get('/fiscal-years')
        if (yearData.active_year) {
          activeFiscalYear.value = typeof yearData.active_year === 'object' ? yearData.active_year.year : yearData.active_year
        }
      } catch (_) {}
    }
  } catch (err) {
    flashError.value = err.response?.data?.message || l('Failed to load operational dashboard data.', 'Gagal memuat data operasional dasbor.')
  } finally {
    loading.value = false
  }
}

// Role Switcher & Profile Dropdown
const showRoleDropdown = ref(false)
const showProfileDropdown = ref(false)
const roleDropdownRef = ref(null)
const profileDropdownRef = ref(null)

function handleOutsideClick(e) {
  if (roleDropdownRef.value && !roleDropdownRef.value.contains(e.target)) {
    showRoleDropdown.value = false
  }
  if (profileDropdownRef.value && !profileDropdownRef.value.contains(e.target)) {
    showProfileDropdown.value = false
  }
}

onMounted(() => {
  fetchDashboard({ summaryOnly: !DASHBOARD_FED_TABS.has(activeTab.value) })
  document.addEventListener('click', handleOutsideClick)
})

onUnmounted(() => {
  document.removeEventListener('click', handleOutsideClick)
})

async function handleSwitchRole(roleName) {
  showRoleDropdown.value = false
  showProfileDropdown.value = false
  flashError.value = ''
  try {
    const res = await auth.switchRole(roleName)
    flashSuccess.value = res.message
    await fetchDashboard()
  } catch (err) {
    flashError.value = err.response?.data?.message || l('Failed to switch user role.', 'Gagal mengganti peran pengguna.')
  }
}

async function handleLogout() {
  await auth.logout()
  router.push({ name: 'login' })
}

// Notification handler
function handleNotificationClick() {
  if (totalPendingApprovalsForUser.value > 0) {
    flashSuccess.value = l(
      'You have {count} operational submissions awaiting your Multi-Approval action.',
      'Terdapat {count} pengajuan operasional yang membutuhkan tindakan otorisasi berjenjang Anda.',
      { count: totalPendingApprovalsForUser.value }
    )
  } else if (kpis.value.pending_checker_approvals > 0) {
    flashSuccess.value = l(
      'There are {count} pending approval items in the system queue.',
      'Terdapat {count} total antrean persetujuan pada sistem.',
      { count: kpis.value.pending_checker_approvals }
    )
  } else {
    flashSuccess.value = l(
      'All operational queues are currently synchronized and compliant.',
      'Semua antrean operasional saat ini dalam status sinkron dan sesuai ketentuan.'
    )
  }
}

// Modals State
const showTnaModal = ref(false)
const showClassModal = ref(false)
const showCertModal = ref(false)
const activeCertData = ref({})

function openCreateTransactionPage() {
  activeTab.value = 'transaction'
  selectedTransactionId.value = null
  transactionViewMode.value = 'create'
}

function openModal(name) {
  if (name === 'modal-class') showClassModal.value = true
  else if (name === 'modal-transaction') openCreateTransactionPage()
  else if (name === 'modal-tna') showTnaModal.value = true
  else if (name === 'modal-certification') activeTab.value = 'certification'
  else if (name === 'modal-report') activeTab.value = 'reporting'
  else if (name === 'modal-task') {
    activeTab.value = 'task'
    taskViewMode.value = 'create'
  }
}

function handleViewCertificate(cert) {
  activeCertData.value = cert
  showCertModal.value = true
}

function handleModalSubmitted(message) {
  flashSuccess.value = message
  fetchDashboard()
}

// Dual-Control Approvals via API
async function handleApproveClass(cls) {
  flashError.value = ''
  try {
    const { data } = await apiClient.post(`/classes/${cls.id}/approve`, {
      decision: 'APPROVED',
      checker_notes: l('Approved by Checker via Operations Dashboard.', 'Disetujui oleh Pemeriksa melalui Dasbor Operasional.')
    })
    flashSuccess.value = data.message
    await fetchDashboard()
  } catch (err) {
    flashError.value = err.response?.data?.message || l('Batch authorization failed.', 'Otorisasi angkatan kelas ditolak.')
  }
}

async function handleApproveVoucher(voucher, decision = 'APPROVED') {
  flashError.value = ''
  try {
    const { data } = await apiClient.post(`/transactions/${voucher.id}/approve`, {
      decision,
      checker_notes: decision === 'REJECTED'
        ? l('Disbursement rejected by Checker.', 'Otorisasi pencairan ditolak Pemeriksa.')
        : l('Disbursement approved by Checker.', 'Otorisasi pencairan disetujui Pemeriksa.')
    })
    flashSuccess.value = data.message
    await fetchDashboard()
  } catch (err) {
    flashError.value = err.response?.data?.message || l('Voucher authorization failed.', 'Otorisasi voucher ditolak.')
  }
}

function getInitials(name) {
  if (!name) return 'BW'
  return name.split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase()
}

function canAccessModule(keys = []) {
  if (!keys || keys.length === 0) return true
  if (auth.user?.is_admin || auth.user?.role_name === 'Super Admin') return true
  if (!Array.isArray(auth.user?.access_keys)) return true
  return keys.some((k) => auth.hasPermission(k))
}

const isCheckerRole = computed(() => {
  return auth.hasPermission('class/checker_approve')
    || auth.hasPermission('transaction/checker_approve')
    || auth.hasPermission('approvals/voucher_claim')
    || auth.hasPermission('approvals/payment_l1')
    || auth.hasPermission('approvals/payment_final')
    || auth.hasPermission('tna/approve')
    || auth.user?.role_name === 'HC Learning Head (Checker)'
    || auth.user?.role_name === 'Super Admin'
})

const canCreateClass = computed(() => {
  return auth.hasPermission('class/create') || auth.user?.role_name === 'HC Training (Maker)' || auth.user?.role_name === 'Super Admin'
})

const canManageTna = computed(() => {
  return auth.hasPermission('tna/create') || auth.hasPermission('tna/review') || auth.hasPermission('tna/approve') || auth.user?.role_name === 'Dept Head' || auth.user?.role_name === 'HCBP' || auth.user?.role_name === 'Super Admin'
})

// Dynamic Multi-Approval Queue breakdown by User Role & RBAC Permissions
const pendingTnaForUser = computed(() => {
  const role = auth.user?.role_name
  if (role === 'Super Admin' || auth.user?.is_admin || auth.hasPermission('tna/approve')) {
    return tnaProposals.value.filter(t => ['SUBMITTED', 'CHECKER_REVIEW', 'APPROVER_REVIEW'].includes(t.status))
  } else if (role === 'HCBP' || auth.hasPermission('tna/review')) {
    return tnaProposals.value.filter(t => t.status === 'SUBMITTED')
  } else if (role === 'HC Learning Head (Checker)') {
    return tnaProposals.value.filter(t => t.status === 'CHECKER_REVIEW')
  } else if (role === 'Executive') {
    return tnaProposals.value.filter(t => t.status === 'APPROVER_REVIEW')
  } else if (role === 'Dept Head') {
    return tnaProposals.value.filter(t => t.status === 'REVISION')
  }
  return []
})

const pendingClassesForUser = computed(() => {
  const role = auth.user?.role_name
  if (role === 'Super Admin' || role === 'HC Learning Head (Checker)' || auth.hasPermission('class/checker_approve')) {
    return trainingClasses.value.filter(c => c.dual_control_status === 'PENDING_CHECKER')
  }
  return []
})

const pendingFinancialsForUser = computed(() => {
  const role = auth.user?.role_name
  const isSuper = role === 'Super Admin' || Boolean(auth.user?.level?.is_admin)
  return financials.value.filter((f) => {
    if (f.status !== 'PENDING_APPROVAL') return false
    if (auth.user && Number(f.maker_id) === Number(auth.user.id)) return false
    if (isSuper || auth.hasPermission('approvals/voucher_claim') || auth.hasPermission('transaction/checker_approve')) return true
    if (transactionFlowSteps.value.length > 0) {
      const step = transactionFlowSteps.value.find(s => Number(s.step_order) === Number(f.current_step_order || 1))
      return Boolean(step && step.role_name === role)
    }
    return role === 'HC Learning Head (Checker)'
  })
})

const totalPendingApprovalsForUser = computed(() => {
  return pendingTnaForUser.value.length + pendingClassesForUser.value.length + pendingFinancialsForUser.value.length
})
</script>

<template>
  <div class="min-h-screen bg-[#f4f6f5] text-gray-900 flex flex-col font-sans selection:bg-[#00A0E9] selection:text-white">

    <!-- Full-Screen Layout Wrapper -->
    <div class="w-full min-h-screen px-4 py-3 md:px-6 md:py-4 flex flex-col gap-5">

      <!-- ========================================================== -->
      <!-- CLEAN TOP NAVBAR (BWS CORPORATE BRANDING)                   -->
      <!-- ========================================================== -->
      <header class="bg-white rounded-full px-5 py-2.5 flex items-center justify-between shadow-sm sticky top-2 z-40 border border-gray-100 relative">
        
        <!-- BWS Signature Corporate Wave Accent (Supergraphic Pemanis - Ultra-Ringan 0ms Lag) -->
        <div class="absolute inset-0 rounded-full overflow-hidden pointer-events-none">
          <div class="absolute right-0 top-0 bottom-0 w-72 md:w-96 select-none opacity-25">
            <svg class="w-full h-full object-cover" viewBox="0 0 380 60" fill="none" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
              <!-- Curve 1: Sky Cyan / Sunrise Gradation tint -->
              <path d="M 60 60 C 140 60 190 8 380 0 L 380 60 Z" fill="#00A0E9" />
              <!-- Curve 2: BWS Main Royal Blue (Pantone 7462 PC #0067AC) -->
              <path d="M 140 60 C 210 60 250 16 380 6 L 380 60 Z" fill="#0067AC" />
            </svg>
          </div>
        </div>

        <!-- Left: Official BWS Logo + LIS Information -->
        <div class="flex items-center gap-3.5 cursor-pointer shrink-0 group relative z-10" @click="activeTab = 'dashboard'">
          <!-- Official Bank Woori Saudara Primary Logo (Resmi) -->
          <img :src="`${baseUrl}images/bws-logo-primary.png`" alt="Bank Woori Saudara" class="h-8 sm:h-9 w-auto object-contain transition group-hover:scale-105" />

          <!-- Divider -->
          <div class="h-6 w-px bg-slate-200/90 hidden sm:block"></div>

          <!-- Right: LIS Information -->
          <div class="flex flex-col justify-center gap-0.5 whitespace-nowrap">
            <div class="flex items-center gap-1.5">
              <span class="font-black text-sm tracking-wide text-[#002855] group-hover:text-[#0067AC] transition leading-none">
                LIS
              </span>
              <span class="hidden sm:inline-block w-1.5 h-1.5 rounded-full bg-[#00A0E9]"></span>
            </div>
            <span class="text-[10px] text-slate-500 font-semibold tracking-tight leading-none">
              Learning Integrated System
            </span>
          </div>
        </div>

        <!-- Center: Global Search Bar -->
        <div class="flex-1 max-w-md mx-4 lg:mx-8 relative hidden md:block z-10">
          <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
          <input
            v-model="globalSearch"
            type="text"
            :placeholder="$l('Search TNA, Programs, Classes, Participants...', 'Cari TNA, Program, Kelas, Peserta...')"
            class="w-full bg-[#f4f6f5] hover:bg-gray-100 focus:bg-white text-xs text-gray-800 rounded-full pl-9 pr-4 py-2 border border-transparent focus:border-[#0067AC] focus:outline-none transition shadow-inner"
          />
        </div>

        <!-- Right: Language Switcher + Refresh + Role Switcher + Notification + Profile -->
        <div class="flex items-center gap-2.5 shrink-0 relative z-10">
          
          <!-- Language Switcher (EN / ID) -->
          <LanguageSwitcher />

          <!-- Refresh Button -->
          <button
            @click="fetchDashboard"
            class="w-8 h-8 rounded-full bg-[#f4f6f5] hover:bg-blue-50 hover:text-[#0067AC] text-gray-500 flex items-center justify-center transition"
            :title="$t('common.refresh')"
          >
            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" />
          </button>

          <!-- Role Switcher Pill -->
          <div ref="roleDropdownRef" class="relative">
            <button
              @click="showRoleDropdown = !showRoleDropdown"
              class="flex items-center gap-1.5 bg-[#f4f6f5] hover:bg-gray-100 px-3 py-1.5 rounded-full border border-gray-200/80 transition text-xs font-semibold text-gray-700"
              :title="$l('Switch User Role', 'Ganti Peran Pengguna')"
            >
              <ShieldCheck class="w-3.5 h-3.5 text-[#0067AC] shrink-0" />
              <span class="truncate max-w-[130px]">{{ auth.user?.role_name || 'L&D Manager' }}</span>
              <ChevronDown class="w-3 h-3 text-gray-400" />
            </button>

            <!-- Role Dropdown -->
            <div
              v-if="showRoleDropdown"
              class="absolute right-0 mt-2 w-64 bg-white border border-gray-200 rounded-2xl shadow-xl p-2 z-50 space-y-1 animate-scaleIn"
            >
              <div class="px-3 py-1.5 border-b border-gray-100">
                <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">{{ $l('Banking Roles (8 Roles)', 'Peran Perbankan (8 Peran)') }}</span>
              </div>
              <button
                v-for="r in availableRoles"
                :key="r"
                @click="handleSwitchRole(r)"
                class="w-full text-left px-3 py-2 rounded-xl text-xs transition flex items-center justify-between"
                :class="auth.user?.role_name === r ? 'bg-[#EBF4FC] text-[#0067AC] font-bold' : 'text-gray-700 hover:bg-gray-50'"
              >
                <span>{{ r }}</span>
                <span v-if="auth.user?.role_name === r" class="w-1.5 h-1.5 rounded-full bg-[#0067AC]"></span>
              </button>
            </div>
          </div>

          <!-- Notification Bell -->
          <button
            @click="handleNotificationClick"
            class="w-8 h-8 rounded-full bg-[#f4f6f5] hover:bg-gray-200 flex items-center justify-center text-gray-600 transition relative"
            :title="$l('Notifications', 'Notifikasi')"
          >
            <Bell class="w-4 h-4" />
            <span
              v-if="kpis.pending_checker_approvals > 0"
              class="w-2 h-2 rounded-full bg-[#0067AC] absolute top-1.5 right-1.5"
            ></span>
          </button>

          <!-- Profile Pill -->
          <div ref="profileDropdownRef" class="relative">
            <div
              @click="showProfileDropdown = !showProfileDropdown"
              class="flex items-center gap-2 pl-1 cursor-pointer group"
              :title="$l('View Profile & Role Matrix', 'Lihat Profil & Matriks Peran')"
            >
              <div class="w-8 h-8 rounded-full bg-[#EBF4FC] text-[#0067AC] font-bold text-xs flex items-center justify-center ring-2 ring-[#0067AC]/30">
                {{ getInitials(auth.user?.name) }}
              </div>
              <div class="hidden sm:block text-left leading-tight">
                <p class="text-xs font-bold text-gray-900 group-hover:text-[#0067AC] transition">
                  {{ auth.user?.name || 'Budi Santoso' }}
                </p>
                <p class="text-[10px] text-gray-400 font-medium">
                  {{ auth.user?.role_name || 'L&D Manager' }}
                </p>
              </div>
              <ChevronDown class="w-3.5 h-3.5 text-gray-400 hidden sm:block" />
            </div>

            <!-- Profile Dropdown -->
            <div
              v-if="showProfileDropdown"
              class="absolute right-0 mt-2 w-56 bg-white border border-gray-200 rounded-2xl shadow-xl p-2 z-50 space-y-1 animate-scaleIn"
            >
              <div class="px-3 py-2 border-b border-gray-100">
                <p class="text-xs font-bold text-gray-900">{{ auth.user?.name }}</p>
                <p class="text-[11px] text-gray-500 font-mono">{{ auth.user?.email }}</p>
                <p class="text-[10px] text-[#0067AC] font-semibold mt-1">NIK: {{ auth.user?.nik || 'BWS-2026-001' }}</p>
              </div>
              <button
                @click="handleLogout"
                class="w-full text-left px-3 py-2 rounded-xl text-xs text-rose-600 hover:bg-rose-50 font-semibold transition flex items-center gap-2"
              >
                <LogOut class="w-3.5 h-3.5" />
                <span>{{ $l('Sign Out', 'Keluar dari Portal') }}</span>
              </button>
            </div>
          </div>

          <!-- Quick Logout Button -->
          <button
            @click="handleLogout"
            class="w-8 h-8 rounded-full bg-[#f4f6f5] hover:bg-rose-50 hover:text-rose-600 text-gray-500 flex items-center justify-center transition"
            :title="$l('Sign out of portal', 'Keluar dari portal')"
          >
            <LogOut class="w-3.5 h-3.5" />
          </button>

        </div>
      </header>

      <!-- Mobile Navigation Bar (Pill Bar for Small Screens) -->
      <div class="md:hidden overflow-x-auto flex items-center gap-1.5 p-1 bg-white rounded-2xl shadow-xs border border-gray-100">
        <button
          v-for="m in navigationModules"
          :key="m.id"
          @click="activeTab = m.id"
          class="px-3 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition shrink-0"
          :class="activeTab === m.id ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          {{ m.name }}
        </button>
      </div>

      <!-- ========================================================== -->
      <!-- MAIN BODY: LEFT FLOATING SIDEBAR + FULL WIDTH CONTENT      -->
      <!-- ========================================================== -->
      <div class="flex-1 flex gap-5 items-start">

        <!-- Left Floating Pill Sidebar (10 Modul End-to-End + Hover Submenu) -->
        <aside class="hidden md:flex flex-col justify-between items-center sticky top-20 z-30 shrink-0">
          <div class="flex flex-col gap-3">

            <!-- Pill Group 1: Planning & Implementation (Modul 1 - 5) -->
            <div class="bg-white rounded-full p-2 flex flex-col gap-2 shadow-sm items-center border border-gray-100">

              <!-- Dashboard -->
              <div class="relative group">
                <button
                  @click="activeTab = 'dashboard'"
                  id="side-dashboard"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition shadow-xs"
                  :class="(activeTab === 'dashboard' || activeTab === 'tna-monitoring' || activeTab === 'reporting') ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Executive & Operational Dashboard', 'Dasbor Eksekutif & Operasional')"
                >
                  <LayoutGrid class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">{{ $l('LIS Dashboard', 'Dasbor LIS') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'dashboard'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'dashboard' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <PieChart class="w-3.5 h-3.5" />
                            {{ $l('Executive & Process Flow', 'Dasbor Eksekutif & Alur Proses') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'tna-monitoring'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'tna-monitoring' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <BarChart3 class="w-3.5 h-3.5" />
                            {{ $l('TNA Monitoring', 'Monitoring TNA') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'reporting'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'reporting' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-gray-900'"
                        >
                          <FileSpreadsheet class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('All Training Reports', 'Semua Laporan Pelatihan') }}
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- TNA / Training Plan -->
              <div v-if="canAccessModule(['tna/view', 'tna/create', 'tna/review', 'tna/approve'])" class="relative group">
                <button
                  @click="activeTab = 'tna'"
                  id="side-tna"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="(activeTab === 'tna' || activeTab === 'tna-history') ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('TNA & Training Plan', 'TNA & Perencanaan Pelatihan')"
                >
                  <Compass class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5 flex items-center justify-between">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">{{ $l('TNA & Training Plan', 'TNA & Perencanaan') }}</span>
                      <span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">{{ $l('Plan', 'Rencana') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'tna'; tnaViewMode = 'list'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'tna' && tnaViewMode === 'list' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <FolderKanban class="w-3.5 h-3.5" />
                            {{ $l('TNA Directory', 'Daftar TNA') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'tna'; tnaViewMode = 'budget_transfer'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'tna' && tnaViewMode === 'budget_transfer' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <ArrowRightLeft class="w-3.5 h-3.5" />
                            {{ $l('TNA Budget Transfer', 'Transfer Anggaran TNA') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'tna-history'; selectedTnaHistoryId = null"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'tna-history' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <History class="w-3.5 h-3.5" />
                            {{ $l('TNA History', 'Riwayat TNA') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>

                      <!-- Section Header: Master Data -->
                      <li class="pt-2 pb-1 px-3 border-t border-gray-100 mt-1 flex items-center justify-between">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-gray-400">{{ $l('Master Data', 'Data Master') }}</span>
                        <span class="w-1.5 h-1.5 rounded-full bg-gray-300"></span>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'tna'; tnaViewMode = 'main_categories'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'tna' && tnaViewMode === 'main_categories' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Layers class="w-3.5 h-3.5" />
                            {{ $l('Main Categories', 'Master Main Category') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'tna'; tnaViewMode = 'categories'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'tna' && tnaViewMode === 'categories' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <FolderTree class="w-3.5 h-3.5" />
                            {{ $l('Training Categories', 'Kategori Pelatihan') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'tna'; tnaViewMode = 'years'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'tna' && tnaViewMode === 'years' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <CalendarRange class="w-3.5 h-3.5" />
                            {{ $l('Fiscal Years', 'Tahun Anggaran') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Program L&D -->
              <div v-if="canAccessModule(['program/view', 'program/create', 'program/edit'])" class="relative group">
                <button
                  @click="activeTab = 'program'; programViewMode = 'list'"
                  id="side-program"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="activeTab === 'program' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Training Programs', 'Program Pelatihan')"
                >
                  <Layers class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5 flex items-center justify-between">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">{{ $l('Training Programs', 'Program Pelatihan') }}</span>
                      <span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">{{ $l('Work Plan', 'Rencana Kerja') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'program'; programViewMode = 'list'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'program' && programViewMode === 'list' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <BookOpenCheck class="w-3.5 h-3.5" />
                            {{ $l('Program Directory', 'Daftar Program') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>

                      <!-- Section Header: Master Data -->
                      <li class="pt-2 pb-1 px-3 border-t border-gray-100 mt-1 flex items-center justify-between">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-gray-400">{{ $l('Master Data', 'Data Master') }}</span>
                        <span class="w-1.5 h-1.5 rounded-full bg-gray-300"></span>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'program'; programViewMode = 'facilitator'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'program' && programViewMode === 'facilitator' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Users2 class="w-3.5 h-3.5" />
                            {{ $l('Facilitators & Partners', 'Fasilitator & Lembaga') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'program'; programViewMode = 'bi_categories'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'program' && programViewMode === 'bi_categories' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Scale class="w-3.5 h-3.5" />
                            {{ $l('BI Categories', 'Kategori Regulasi BI') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Class Implementation -->
              <div v-if="canAccessModule(['class/view', 'class/create', 'class/maker_submit', 'class/checker_approve'])" class="relative group">
                <button
                  @click="activeTab = 'class'; classViewMode = 'list'"
                  id="side-class"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="activeTab === 'class' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Class & Implementation', 'Kelas & Pelaksanaan')"
                >
                  <Presentation class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5 flex items-center justify-between">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">{{ $l('Class & Implementation', 'Kelas & Pelaksanaan') }}</span>
                      <span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">{{ $l('Batch', 'Angkatan') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'class'; classViewMode = 'list'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'class' && classViewMode === 'list' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Presentation class="w-3.5 h-3.5" />
                            {{ $l('Class Directory', 'Daftar Kelas') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>

                      <!-- Section Header: Master Data -->
                      <li class="pt-2 pb-1 px-3 border-t border-gray-100 mt-1 flex items-center justify-between">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-gray-400">{{ $l('Master Data', 'Data Master') }}</span>
                        <span class="w-1.5 h-1.5 rounded-full bg-gray-300"></span>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'class'; classViewMode = 'locations'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'class' && classViewMode === 'locations' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <MapPin class="w-3.5 h-3.5" />
                            {{ $l('Rooms & Locations', 'Ruangan & Lokasi') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'class'; classViewMode = 'materials'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'class' && classViewMode === 'materials' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <BookOpen class="w-3.5 h-3.5" />
                            {{ $l('Material Master', 'Master Materi') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'eval-master'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'eval-master' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Award class="w-3.5 h-3.5" />
                            {{ $l('Evaluation & Categories', 'Master Evaluasi & Kategori') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Participants, Evaluation & Tracking -->
              <div v-if="canAccessModule(['participants/view', 'eval/view', 'eval/input_score'])" class="relative group">
                <button
                  @click="activeTab = 'participants'"
                  id="side-participants"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="(activeTab === 'participants' || activeTab === 'eval' || activeTab === 'eval-master') ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Participants & Evaluation', 'Peserta & Evaluasi')"
                >
                  <Users class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-gray-800">{{ $l('Participants & Evaluation', 'Peserta & Evaluasi') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'participants'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'participants' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <UserCheck class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Participants & Assessments', 'Peserta & Ujian Pelatihan') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'eval'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'eval' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <Activity class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Evaluation & Score Analytics', 'Evaluasi & Rekap Nilai') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'eval-master'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'eval-master' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <Award class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Evaluation Master & Categories', 'Master Evaluasi & Kategori') }}
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Competency Management (Dashboard, Kamus Jabatan, Karyawan, Master) -->
              <div v-if="canAccessModule(['competency/view', 'competency/manage', 'program/view', 'participants/view'])" class="relative group">
                <button
                  @click="activeTab = 'competency'; competencyViewMode = 'dashboard'"
                  id="side-competency"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="activeTab === 'competency' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Competency Management', 'Modul Kompetensi')"
                >
                  <BookOpenCheck class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-72">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5 flex items-center justify-between">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">{{ $l('Competency Module', 'Modul Kompetensi') }}</span>
                      <span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">{{ $l('Matrix', 'Agregasi') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'competency'; competencyViewMode = 'dashboard'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'competency' && competencyViewMode === 'dashboard' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <PieChart class="w-3.5 h-3.5" />
                            {{ $l('Competency Dashboard', 'Dashboard Kompetensi') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'competency'; competencyViewMode = 'dictionary'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'competency' && competencyViewMode === 'dictionary' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <BookOpenCheck class="w-3.5 h-3.5" />
                            {{ $l('Competency Dictionary (Position)', 'Kamus Kompetensi (Jabatan)') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'competency'; competencyViewMode = 'employees'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'competency' && competencyViewMode === 'employees' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Users2 class="w-3.5 h-3.5" />
                            {{ $l('Employee Competencies', 'Kompetensi Karyawan') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'competency'; competencyViewMode = 'master'"
                          class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'competency' && competencyViewMode === 'master' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <span class="flex items-center gap-2">
                            <Award class="w-3.5 h-3.5" />
                            {{ $l('Master Competencies', 'Master Kompetensi') }}
                          </span>
                          <ChevronRight class="w-3.5 h-3.5 text-gray-400" />
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

            </div>

            <!-- Pill Group 2: Task, Transaction, Certification, Reporting -->
            <div class="bg-white rounded-full p-2 flex flex-col gap-2 shadow-sm items-center border border-gray-100">

              <!-- Tasks & Official Memos (Combined) -->
              <div v-if="canAccessModule(['task/view', 'task/create', 'task/review', 'task/grade', 'memo/view', 'memo/manage'])" class="relative group">
                <button
                  @click="activeTab = 'task'; taskViewMode = 'monitoring'"
                  id="side-task"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition cursor-pointer"
                  :class="activeTab === 'task' || activeTab === 'memo' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Tasks & Official Memos', 'Penugasan & Memo Kedinasan')"
                >
                  <ClipboardCheck class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-72">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5 flex items-center justify-between">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-gray-800">{{ $l('Tasks & Official Memos', 'Tugas & Memo Kedinasan') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'task'; taskViewMode = 'monitoring'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'task' && taskViewMode === 'monitoring' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <PieChart class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Monitoring Task & Memo', 'Monitoring Tugas & Memo') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'task'; taskViewMode = 'list'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'task' && taskViewMode !== 'monitoring' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <ListTodo class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Task Management & Approval', 'Manajemen Tugas & Persetujuan') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'memo'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'memo' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <FileText class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Official Memos (Internal & External)', 'Memo Kedinasan (Internal & Eksternal)') }}
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Transaction & Reimbursement -->
              <div v-if="canAccessModule(['transaction/view', 'transaction/claim', 'transaction/checker_approve'])" class="relative group">
                <button
                  @click="activeTab = 'transaction'; selectedTransactionId = null; transactionViewMode = 'monitoring'"
                  id="side-transaction"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition relative cursor-pointer"
                  :class="activeTab === 'transaction' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Transactions & Reimbursements', 'Transaksi & Penggantian Biaya')"
                >
                  <Wallet class="w-4 h-4" />
                  <span
                    v-if="financials.length > 0"
                    class="w-2 h-2 rounded-full bg-amber-500 absolute top-2 right-2 ring-2 ring-white"
                  ></span>
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-72">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-gray-800">{{ $l('Transactions & Payments', 'Transaksi & Pembayaran') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'transaction'; selectedTransactionId = null; transactionViewMode = 'monitoring'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'transaction' && transactionViewMode === 'monitoring' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <BarChart3 class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Monitoring Transactions', 'Monitoring Transaksi') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'transaction'; selectedTransactionId = null; transactionViewMode = 'list'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'transaction' && (transactionViewMode === 'list' || transactionViewMode === 'create' || transactionViewMode === 'edit' || transactionViewMode === 'detail') ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <Receipt class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Payment Submission', 'Pengajuan Pembayaran') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'transaction'; selectedTransactionId = null; transactionViewMode = 'payment_details'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'transaction' && transactionViewMode === 'payment_details' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <FileSpreadsheet class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Payment Details', 'Detail Pembayaran') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'transaction'; selectedTransactionId = null; transactionViewMode = 'payment_forms'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition cursor-pointer"
                          :class="activeTab === 'transaction' && (transactionViewMode === 'payment_forms' || transactionViewMode === 'payment_form_detail') ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <FileCheck2 class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Payment Realization', 'Realisasi Pembayaran') }}
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Certification (Risk, SKSP, Treasury) -->
              <div v-if="canAccessModule(['certification/view', 'certification/input_target', 'certification/verify'])" class="relative group">
                <button
                  @click="activeTab = 'certification'"
                  id="side-certification"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="activeTab === 'certification' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Certifications & Mandatory Exams', 'Sertifikasi & Ujian Wajib')"
                >
                  <Award class="w-4 h-4" />
                </button>
                <div class="absolute left-full top-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-gray-800">{{ $l('Certifications & Exams', 'Sertifikasi & Ujian') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'certification'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'certification' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <ShieldAlert class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Target vs. Realization (Risk, SKSP, Treasury)', 'Target vs Realisasi (Risiko, SKSP, Tresuri)') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'certification'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl hover:bg-[#f4f6f5] hover:text-[#0067AC] transition"
                        >
                          <CalendarPlus class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Monthly Fulfillment & Exam Updates', 'Pembaruan Realisasi & Ujian') }}
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Reporting Center -->
              <div v-if="canAccessModule(['reporting/view', 'reporting/export', 'reporting/audit_trail'])" class="relative group">
                <button
                  @click="activeTab = 'reporting'"
                  id="side-reporting"
                  class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                  :class="activeTab === 'reporting' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                  :title="$l('Reporting Center & Sign-Off', 'Pusat Pelaporan & Pengesahan')"
                >
                  <BarChart3 class="w-4 h-4" />
                </button>
                <div class="absolute left-full bottom-0 pl-3 hidden group-hover:block z-50">
                  <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                    <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5">
                      <span class="text-[11px] font-bold uppercase tracking-wider text-gray-800">{{ $l('Reporting Center', 'Pusat Pelaporan') }}</span>
                    </div>
                    <ul class="space-y-1 text-xs font-medium text-gray-600">
                      <li>
                        <button
                          @click="activeTab = 'reporting'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl transition"
                          :class="activeTab === 'reporting' ? 'bg-[#0067AC]/10 text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                        >
                          <FileCheck2 class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('All Training Reports (Class / Annual)', 'Semua Laporan Pelatihan (Kelas / Tahunan)') }}
                        </button>
                      </li>
                      <li>
                        <button
                          @click="activeTab = 'reporting'"
                          class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-xl hover:bg-[#f4f6f5] hover:text-[#0067AC] transition"
                        >
                          <Stamp class="w-3.5 h-3.5 text-gray-400" />
                          {{ $l('Tiered Sign-Off Approvals', 'Pengesahan Berjenjang') }}
                        </button>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>

            </div>

          </div>

          <!-- Pill Group 3: User & RBAC Management -->
          <div v-if="canAccessModule(['users/manage', 'rbac/manage', 'karyawan/manage', 'approvals/manage'])" class="bg-white rounded-full p-2 flex flex-col gap-2 shadow-sm items-center mt-3 border border-gray-100">
            <div class="relative group">
              <button
                @click="activeTab = 'rbac'"
                id="side-rbac"
                class="side-btn w-10 h-10 rounded-full flex items-center justify-center transition"
                :class="activeTab === 'rbac' ? 'bg-[#0067AC] text-white shadow-sm' : 'text-gray-500 group-hover:bg-[#0067AC] group-hover:text-white'"
                :title="$l('User & RBAC Matrix Management', 'Kelola Pengguna & Matriks RBAC')"
              >
                <KeyRound class="w-4 h-4" />
              </button>
              <div class="absolute left-full bottom-0 pl-3 hidden group-hover:block z-50">
                <div class="bg-white rounded-2xl p-2.5 shadow-xl border border-gray-100 w-64">
                  <div class="px-3 py-1.5 border-b border-gray-100 mb-1.5 flex items-center justify-between">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">{{ $l('Users & RBAC', 'Pengguna & RBAC') }}</span>
                    <span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">LDMS</span>
                  </div>
                  <ul class="space-y-1 text-xs font-medium text-gray-600">
                    <li>
                      <button
                        @click="activeTab = 'rbac'; rbacSubTab = 'users'"
                        class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                        :class="activeTab === 'rbac' && rbacSubTab === 'users' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                      >
                        <span class="flex items-center gap-2">
                          <Users class="w-3.5 h-3.5" />
                          {{ $l('User Directory', 'Daftar Pengguna') }}
                        </span>
                        <ChevronRight class="w-3.5 h-3.5" />
                      </button>
                    </li>
                    <li>
                      <button
                        @click="activeTab = 'rbac'; rbacSubTab = 'karyawan'"
                        class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                        :class="activeTab === 'rbac' && rbacSubTab === 'karyawan' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                      >
                        <span class="flex items-center gap-2">
                          <UserCheck class="w-3.5 h-3.5" />
                          {{ $l('Employee Master (HR)', 'Master Karyawan (SDM)') }}
                        </span>
                        <ChevronRight class="w-3.5 h-3.5" />
                      </button>
                    </li>
                    <li v-if="canAccessModule(['approvals/manage', 'rbac/manage'])">
                      <button
                        @click="activeTab = 'rbac'; rbacSubTab = 'approvals'"
                        class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                        :class="activeTab === 'rbac' && rbacSubTab === 'approvals' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                      >
                        <span class="flex items-center gap-2">
                          <Sliders class="w-3.5 h-3.5" />
                          {{ $l('Multi-Approval Settings', 'Pengaturan Multi-Persetujuan') }}
                        </span>
                        <ChevronRight class="w-3.5 h-3.5" />
                      </button>
                    </li>
                    <li>
                      <button
                        @click="activeTab = 'rbac'; rbacSubTab = 'flowchart'"
                        class="w-full text-left flex items-center justify-between px-3 py-2 rounded-xl transition"
                        :class="activeTab === 'rbac' && rbacSubTab === 'flowchart' ? 'bg-[#EBF4FC] text-[#0067AC] font-semibold' : 'hover:bg-[#f4f6f5] hover:text-[#0067AC]'"
                      >
                        <span class="flex items-center gap-2">
                          <Workflow class="w-3.5 h-3.5 text-[#0067AC]" />
                          {{ $l('Business Process Flowchart', 'Bagan Alir Proses Bisnis') }}
                        </span>
                        <ChevronRight class="w-3.5 h-3.5" />
                      </button>
                    </li>
                  </ul>
                </div>
              </div>
            </div>
          </div>

        </aside>

        <!-- ========================================================== -->
        <!-- RIGHT CONTENT AREA (FULL WIDTH, DYNAMIC VIEWS)             -->
        <!-- ========================================================== -->
        <div class="flex-1 min-w-0 flex flex-col gap-5">

          <!-- Clickable Breadcrumb Bar (with ... collapse for long trails & truncation for long labels) -->
          <AppBreadcrumb
            v-if="breadcrumbItems.length > 0"
            :items="breadcrumbItems"
          />

          <!-- Page Sub-header (Title + Contextual Quick Actions) -->
          <div v-if="!isSubViewActive" id="page-subheader" class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 px-1">
            <div>
              <h1 id="page-title" class="text-2xl md:text-3xl font-bold tracking-tight text-gray-900">
                {{ currentTabTitle }}
              </h1>
              <p id="page-subtitle" class="text-xs text-gray-400 mt-0.5">
                {{ currentTabSubtitle }}
              </p>
            </div>

            <!-- Contextual Quick Action Buttons / Sub-Tabs per Module -->
            <!-- 1. Executive Dashboard: General Fast Actions -->
            <div v-if="activeTab === 'dashboard'" class="flex flex-wrap items-center gap-2">
              <button
                @click="activeTab = 'tna'; tnaViewMode = 'years'"
                class="bg-white px-3.5 py-2 rounded-full text-xs font-semibold text-gray-700 flex items-center gap-1.5 shadow-sm hover:bg-gray-50 border border-gray-100 transition"
                :title="$l('Click to manage Fiscal Year master settings', 'Klik untuk mengelola Master Tahun Anggaran')"
              >
                <Calendar class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Fiscal Year:', 'Tahun Buku:') }} {{ activeFiscalYear }}</span>
              </button>
              <button
                v-if="canCreateClass"
                @click="showClassModal = true"
                class="bg-white px-3.5 py-2 rounded-full text-xs font-semibold text-gray-800 flex items-center gap-1.5 shadow-sm hover:bg-gray-50 border border-gray-100 transition"
              >
                <Send class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Send Class Invitation', 'Kirim Undangan Kelas') }}</span>
              </button>
              <button
                @click="openCreateTransactionPage"
                class="bg-[#0067AC] text-white px-4 py-2 rounded-full text-xs font-semibold flex items-center gap-1.5 shadow-sm hover:bg-[#00528c] transition cursor-pointer"
              >
                <Receipt class="w-3.5 h-3.5" />
                <span>{{ $l('Create Payment / Claim', 'Buat Pembayaran / Klaim') }}</span>
              </button>
            </div>

            <!-- 2. TNA Module Header Actions -->
            <div v-else-if="activeTab === 'tna'" class="flex items-center gap-2">
              <button
                v-if="canManageTna && tnaViewMode === 'list'"
                @click="tnaViewMode = 'budget_transfer'"
                class="bg-white hover:bg-blue-50 text-[#0067AC] border border-blue-200 px-4 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
              >
                <ArrowRightLeft class="w-3.5 h-3.5" />
                <span>{{ $l('Budget Transfer', 'Transfer Anggaran') }}</span>
              </button>
              <button
                v-if="canManageTna && tnaViewMode === 'list'"
                @click="tnaViewMode = 'create'"
                class="bg-[#0067AC] hover:bg-[#00528c] text-white px-4 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer"
              >
                <Plus class="w-3.5 h-3.5" />
                <span>{{ $l('New TNA Proposal', 'Usulan TNA Baru') }}</span>
              </button>
            </div>

            <!-- 3. Training Programs -->
            <div v-else-if="activeTab === 'program'" class="flex items-center gap-2">
              <button
                v-if="programViewMode === 'list'"
                @click="handleCreateProgram"
                class="bg-[#0067AC] text-white px-4 py-2 rounded-full text-xs font-semibold flex items-center gap-1.5 shadow-sm hover:bg-[#00528c] transition cursor-pointer"
              >
                <Plus class="w-3.5 h-3.5" />
                <span>{{ $l('Create New Program', 'Buat Program Baru') }}</span>
              </button>
            </div>

            <!-- 4. Class Implementation (Detailing Only; class creation is inside Program module) -->
            <div v-else-if="activeTab === 'class'" class="flex items-center gap-2">
              <span
                v-if="classViewMode === 'list'"
                class="bg-white border border-gray-200 text-gray-600 px-3.5 py-1.5 rounded-full text-[11px] font-semibold shadow-2xs"
              >
                {{ $l('Detailing Only — Add classes via Program', 'Detailing Saja — Tambah kelas via Program') }}
              </span>
            </div>

            <!-- Memo Module Header Action -->
            <div v-else-if="activeTab === 'memo'" class="flex items-center gap-2">
              <button
                v-if="memoModuleRef?.viewMode === 'list'"
                @click="memoModuleRef?.openCreateMemo('INTERNAL')"
                class="bg-[#0067AC] hover:bg-[#00528c] text-white px-4 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer"
              >
                <Plus class="w-3.5 h-3.5" />
                <span>{{ $l('Create New Memo', 'Buat Memo Baru') }}</span>
              </button>
            </div>

            <!-- 5. Financial Transactions -->
            <div v-else-if="activeTab === 'transaction' && transactionViewMode === 'list'" class="flex items-center gap-2">
              <button
                @click="openCreateTransactionPage"
                class="bg-[#0067AC] text-white px-4 py-2 rounded-full text-xs font-semibold flex items-center gap-1.5 shadow-sm hover:bg-[#00528c] transition cursor-pointer"
              >
                <Receipt class="w-3.5 h-3.5" />
                <span>{{ $l('Create Payment / Claim', 'Buat Pembayaran / Klaim') }}</span>
              </button>
            </div>

            <!-- 6. Reporting & Audit -->
            <div v-else-if="activeTab === 'reporting'" class="flex items-center gap-2">
              <button
                @click="handleDownloadAuditCsv"
                class="bg-white px-3.5 py-2 rounded-full text-xs font-semibold text-gray-800 flex items-center gap-1.5 shadow-sm hover:bg-gray-50 border border-gray-100 transition"
              >
                <Download class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Download Audit CSV', 'Unduh Log Audit CSV') }}</span>
              </button>
            </div>

            <!-- 7. RBAC Module Sub-Tabs -->
            <div v-else-if="activeTab === 'rbac'" class="flex items-center gap-1.5 p-1 bg-white border border-gray-100 rounded-full shadow-2xs self-start lg:self-auto overflow-x-auto">
              <button
                v-if="canAccessModule(['users/manage', 'rbac/manage'])"
                @click="rbacSubTab = 'users'"
                class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shrink-0"
                :class="rbacSubTab === 'users' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
              >
                <Users class="w-3.5 h-3.5" />
                <span>{{ $l('Manage Users', 'Kelola Pengguna') }}</span>
              </button>

              <button
                v-if="canAccessModule(['karyawan/manage', 'rbac/manage'])"
                @click="rbacSubTab = 'karyawan'"
                class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shrink-0"
                :class="rbacSubTab === 'karyawan' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
              >
                <UserCheck class="w-3.5 h-3.5" />
                <span>{{ $l('Employee Master', 'Master Karyawan') }}</span>
              </button>

              <button
                v-if="canAccessModule(['rbac/manage'])"
                @click="rbacSubTab = 'levels'"
                class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shrink-0"
                :class="rbacSubTab === 'levels' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
              >
                <ShieldCheck class="w-3.5 h-3.5" />
                <span>{{ $l('Role Levels', 'Tingkat Peran') }}</span>
              </button>

              <button
                v-if="canAccessModule(['rbac/manage'])"
                @click="rbacSubTab = 'matrix'"
                class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shrink-0"
                :class="rbacSubTab === 'matrix' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
              >
                <Sliders class="w-3.5 h-3.5" />
                <span>{{ $l('Access Matrix (RBAC)', 'Matriks Hak Akses (RBAC)') }}</span>
              </button>

              <button
                v-if="canAccessModule(['approvals/manage', 'rbac/manage'])"
                @click="rbacSubTab = 'approvals'"
                class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shrink-0"
                :class="rbacSubTab === 'approvals' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
              >
                <FileCheck2 class="w-3.5 h-3.5" />
                <span>{{ $l('Multi-Approval Rules', 'Pengaturan Persetujuan') }}</span>
              </button>

              <button
                @click="rbacSubTab = 'flowchart'"
                class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shrink-0"
                :class="rbacSubTab === 'flowchart' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
              >
                <Workflow class="w-3.5 h-3.5" />
                <span>{{ $l('Process Flowchart', 'Bagan Proses Bisnis') }}</span>
              </button>
            </div>
          </div>

          <!-- Alerts Banner -->
          <div v-if="flashSuccess" class="w-full">
            <div class="bg-[#EBF4FC] border border-blue-200 px-4 py-2.5 rounded-2xl text-xs text-[#0067AC] flex items-center justify-between shadow-2xs">
              <div class="flex items-center space-x-2">
                <CheckCircle class="w-4 h-4 text-[#0067AC] shrink-0" />
                <span>{{ flashSuccess }}</span>
              </div>
              <button @click="flashSuccess = ''" class="text-[#0067AC] hover:text-blue-900 font-bold">&times;</button>
            </div>
          </div>

          <div v-if="flashError" class="w-full">
            <div class="bg-rose-50 border border-rose-200 px-4 py-2.5 rounded-2xl text-xs text-rose-700 flex items-center justify-between shadow-2xs">
              <div class="flex items-center space-x-2">
                <AlertTriangle class="w-4 h-4 text-rose-600 shrink-0" />
                <span>{{ flashError }}</span>
              </div>
              <button @click="flashError = ''" class="text-rose-700 hover:text-rose-900 font-bold">&times;</button>
            </div>
          </div>

          <!-- Multi-Approval & Authorization Priority Banner -->
          <div
            v-if="activeTab === 'dashboard' && totalPendingApprovalsForUser > 0"
            class="w-full"
          >
            <div class="bg-gradient-to-r from-[#002855] via-[#003876] to-[#005088] border border-blue-900/30 p-4 sm:p-5 rounded-3xl flex flex-col md:flex-row items-start md:items-center justify-between gap-4 text-white shadow-sm">
              <div class="flex items-start sm:items-center gap-3.5">
                <div class="w-10 h-10 rounded-2xl bg-white/10 border border-white/20 flex items-center justify-center text-white shrink-0 shadow-inner">
                  <ShieldCheck class="w-5 h-5 text-amber-300" />
                </div>
                <div>
                  <div class="flex items-center gap-2 flex-wrap">
                    <span class="font-bold text-sm tracking-wide uppercase text-white">{{ $l('Multi-Approval & Authorization Queue', 'Antrean Multi-Persetujuan & Otorisasi') }}</span>
                    <span class="text-[10px] bg-amber-400 text-slate-950 px-2 py-0.5 rounded-full font-bold uppercase tracking-wider">
                      {{ $l('{count} Pending Action', '{count} Menunggu Tindakan', { count: totalPendingApprovalsForUser }) }}
                    </span>
                  </div>
                  <p class="text-blue-100/90 text-xs mt-0.5">
                    {{ $l('Submissions are awaiting your authorization based on the authority matrix for', 'Terdapat berkas yang membutuhkan otorisasi Anda berdasarkan matriks kewenangan peran') }} <span class="font-semibold text-amber-300">[{{ auth.user?.role_name }}]</span>.
                  </p>
                  
                  <!-- Breakdown Pills per Module -->
                  <div class="flex items-center gap-2 mt-2.5 flex-wrap">
                    <button
                      v-if="pendingTnaForUser.length > 0"
                      @click="activeTab = 'tna'; tnaViewMode = 'list'"
                      class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 hover:bg-white/25 text-white text-[11px] font-semibold border border-white/20 transition cursor-pointer"
                    >
                      <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                      {{ $l('{count} TNA Proposals', '{count} Usulan TNA', { count: pendingTnaForUser.length }) }}
                    </button>
                    <button
                      v-if="pendingClassesForUser.length > 0"
                      @click="activeTab = 'class'"
                      class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 hover:bg-white/25 text-white text-[11px] font-semibold border border-white/20 transition cursor-pointer"
                    >
                      <span class="w-2 h-2 rounded-full bg-sky-300"></span>
                      {{ $l('{count} Class Batches', '{count} Angkatan Kelas', { count: pendingClassesForUser.length }) }}
                    </button>
                    <button
                      v-if="pendingFinancialsForUser.length > 0"
                      @click="activeTab = 'transaction'"
                      class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 hover:bg-white/25 text-white text-[11px] font-semibold border border-white/20 transition cursor-pointer"
                    >
                      <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                      {{ $l('{count} Financial Transactions', '{count} Transaksi Keuangan', { count: pendingFinancialsForUser.length }) }}
                    </button>
                  </div>
                </div>
              </div>

              <!-- Action Buttons -->
              <div class="flex items-center gap-2 self-stretch md:self-auto justify-end shrink-0">
                <button
                  v-if="auth.user?.role_name === 'Super Admin'"
                  @click="activeTab = 'rbac'; rbacSubTab = 'approval_settings'"
                  class="px-3.5 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-white font-medium text-xs transition border border-white/20 flex items-center gap-1.5 cursor-pointer"
                  :title="$l('Configure Multi-Approval Workflows', 'Konfigurasi Alur Persetujuan Berjenjang')"
                >
                  <Sliders class="w-3.5 h-3.5 text-blue-200" />
                  <span>{{ $l('Workflow Settings', 'Pengaturan Alur') }}</span>
                </button>
                <button
                  @click="pendingTnaForUser.length > 0 ? (activeTab = 'tna', tnaViewMode = 'list') : (pendingClassesForUser.length > 0 ? activeTab = 'class' : activeTab = 'transaction')"
                  class="px-4 py-2 rounded-xl bg-white hover:bg-blue-50 text-[#002855] font-bold text-xs transition shadow-sm flex items-center gap-1.5 cursor-pointer"
                >
                  <span>{{ $l('Review Approval Queue', 'Tinjau Antrean Persetujuan') }}</span>
                  <ChevronRight class="w-3.5 h-3.5" />
                </button>
              </div>
            </div>
          </div>

          <!-- Dynamic Module Components -->
          <main class="w-full pb-12">
            <OverviewModule
              v-if="activeTab === 'dashboard'"
              :kpis="kpis"
              :training-classes="trainingClasses"
              :financials="financials"
              :tna-proposals="tnaProposals"
              @switch-view="activeTab = $event"
              @open-modal="openModal"
              @view-tna-detail="openTnaDetail"
            />

            <!-- TNA Module (List, Full-Page Create, and Detail Rincian View) -->
            <template v-else-if="activeTab === 'tna'">
              <TnaDetailPage
                v-if="tnaViewMode === 'detail' && selectedTnaProposalId"
                :proposal-id="selectedTnaProposalId"
                @back="tnaViewMode = 'list'"
                @refresh-list="fetchDashboard"
                @edit="openTnaEdit"
                @open-transfer="openTnaTransfer"
              />
              <TnaCreatePage
                v-else-if="tnaViewMode === 'create' || tnaViewMode === 'edit'"
                :key="tnaViewMode === 'edit' ? `tna-edit-${selectedTnaProposalId || 'new'}` : 'tna-create'"
                :edit-proposal-id="tnaViewMode === 'edit' ? selectedTnaProposalId : null"
                @back="tnaViewMode = (tnaViewMode === 'edit' ? 'detail' : 'list')"
                @created="handleTnaCreated"
                @refresh-list="fetchDashboard"
              />
              <TnaBudgetTransferModule
                v-else-if="tnaViewMode === 'budget_transfer'"
                :initial-proposal-id="selectedTnaProposalId"
                @back="tnaViewMode = 'list'"
                @refresh-list="fetchDashboard"
              />
              <CategoryMasterModule
                v-else-if="tnaViewMode === 'categories' || tnaViewMode === 'main_categories'"
                :initial-tab="tnaViewMode === 'main_categories' ? 'main_categories' : 'categories'"
                @update:tab="tnaViewMode = $event"
              />
              <YearMasterModule
                v-else-if="tnaViewMode === 'years'"
              />
              <TnaModule
                v-else
                :tna-proposals="tnaProposals"
                :can-manage-tna="canManageTna"
                @create-tna="tnaViewMode = 'create'"
                @view-tna-detail="openTnaDetail"
                @edit-tna="openTnaEdit"
                @refresh-list="fetchDashboard"
              />
            </template>

            <!-- Dedicated TNA Monitoring End-to-End Menu (Root-to-Realization + Excel/PDF) -->
            <TnaMonitoringModule
              v-else-if="activeTab === 'tna-monitoring'"
              @open-tna="handleOpenTnaDetailFromHistory"
              @open-program="handleOpenProgramDetailFromHistory"
              @open-class="handleOpenClassDetailFromProgram"
            />

            <!-- Dedicated TNA End-to-End History Menu -->
            <TnaHistoryModule
              v-else-if="activeTab === 'tna-history'"
              :initial-proposal-id="selectedTnaHistoryId"
              @select-tna="selectedTnaHistoryId = $event"
              @open-tna-detail="handleOpenTnaDetailFromHistory"
              @open-program-detail="handleOpenProgramDetailFromHistory"
              @open-class-detail="handleOpenClassDetailFromProgram"
            />

            <template v-else-if="activeTab === 'program'">
              <FacilitatorMasterModule
                v-if="programViewMode === 'facilitator'"
                @back="programViewMode = 'list'"
              />
              <BiCategoryMasterModule
                v-else-if="programViewMode === 'bi_categories'"
                @back="programViewMode = 'list'"
              />
              <ProgramModule
                v-else
                ref="programModuleRef"
                v-model:view-mode="programViewMode"
                v-model:selected-program-id="selectedProgramId"
                :training-programs="trainingPrograms"
                @open-class-create="handleOpenClassCreateFromProgram"
                @open-class-detail="handleOpenClassDetailFromProgram"
              />
            </template>

            <CompetencyModule
              v-else-if="activeTab === 'competency'"
              v-model:view-mode="competencyViewMode"
            />

            <template v-else-if="activeTab === 'class'">
              <LocationMasterModule
                v-if="classViewMode === 'locations'"
                @back="classViewMode = 'list'"
              />
              <MaterialMasterModule
                v-else-if="classViewMode === 'materials'"
                @back="classViewMode = 'list'"
              />
              <ClassModule
                v-else
                ref="classModuleRef"
                v-model:view-mode="classViewMode"
                v-model:selected-class-id="selectedClassId"
                :training-classes="trainingClasses"
                :is-checker-role="isCheckerRole"
                :can-create-class="canCreateClass"
                @open-class-modal="showClassModal = true"
                @approve-class="handleApproveClass"
              />
            </template>

            <ParticipantsModule
              v-else-if="activeTab === 'participants'"
              :enrollments="enrollments"
              @view-certificate="handleViewCertificate"
            />

            <EvalModule
              v-else-if="activeTab === 'eval'"
              :enrollments="enrollments"
            />

            <EvaluationMasterModule
              v-else-if="activeTab === 'eval-master'"
              @back="activeTab = 'eval'"
            />

            <TaskModule
              v-else-if="activeTab === 'task'"
              :training-classes="trainingClasses"
              :enrollments="enrollments"
              :tasks="tasks"
              v-model:view-mode="taskViewMode"
              @refresh-list="fetchDashboard"
              @open-memos="activeTab = 'memo'"
            />

            <MemoModule
              v-else-if="activeTab === 'memo'"
              ref="memoModuleRef"
              @back="activeTab = 'dashboard'"
            />

            <TransactionModule
              v-else-if="activeTab === 'transaction'"
              :financials="financials"
              :flow-steps="transactionFlowSteps"
              v-model:view-mode="transactionViewMode"
              v-model:selected-transaction-id="selectedTransactionId"
              :is-checker-role="isCheckerRole"
              @refresh-list="fetchDashboard"
              @approve-voucher="handleApproveVoucher"
            />

            <CertificationModule
              v-else-if="activeTab === 'certification'"
              :enrollments="enrollments"
              @view-certificate="handleViewCertificate"
            />

            <ReportingModule
              v-else-if="activeTab === 'reporting'"
              :audit-logs="auditLogs"
            />

            <!-- User RBAC & Multi-Approval Settings -->
            <template v-else-if="activeTab === 'rbac'">
              <MultiApprovalSettingModule
                v-if="rbacSubTab === 'approvals' || rbacSubTab === 'approval_settings'"
              />
              <BusinessProcessFlowchartModule
                v-else-if="rbacSubTab === 'flowchart'"
              />
              <UserRbacModule
                v-else
                :sub-tab="rbacSubTab"
                @update:sub-tab="rbacSubTab = $event"
              />
            </template>
          </main>

        </div>

      </div>

    </div>

    <!-- Modals -->
    <TnaModal
      :show="showTnaModal"
      @close="showTnaModal = false"
      @submitted="handleModalSubmitted"
    />

    <ClassModal
      :show="showClassModal"
      :programs="trainingPrograms"
      @close="showClassModal = false"
      @submitted="handleModalSubmitted"
    />

    <CertificateModal
      :show="showCertModal"
      :certificate-data="activeCertData"
      @close="showCertModal = false"
    />

  </div>
</template>

<style scoped>
@keyframes scaleIn {
  from { opacity: 0; transform: scale(0.96); }
  to { opacity: 1; transform: scale(1); }
}
.animate-scaleIn {
  animation: scaleIn 0.18s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>
