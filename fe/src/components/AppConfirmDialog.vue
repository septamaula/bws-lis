<script setup>
import { onMounted, onBeforeUnmount } from 'vue'
import { Save, Trash2, AlertTriangle, X } from 'lucide-vue-next'
import { useConfirm } from '@/composables/useConfirm'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const { confirmState, resolveConfirm } = useConfirm()

function onKeyDown(e) {
  if (e.key === 'Escape' && confirmState.isOpen) {
    resolveConfirm(false)
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeyDown)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeyDown)
})
</script>

<template>
  <Teleport to="body">
    <div
      v-if="confirmState.isOpen"
      @click.self="resolveConfirm(false)"
      class="fixed inset-0 z-[9999] flex items-center justify-center p-4 bg-black/45 backdrop-blur-xs transition-opacity"
    >
      <div class="bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 space-y-4">
        <!-- Header -->
        <div class="flex items-start justify-between gap-3">
          <div class="flex items-center gap-3">
            <div
              class="w-11 h-11 rounded-2xl flex items-center justify-center shrink-0"
              :class="confirmState.variant === 'danger' ? 'bg-rose-50 text-rose-600' : 'bg-blue-50 text-[#0067AC]'"
            >
              <Trash2 v-if="confirmState.variant === 'danger'" class="w-5 h-5" />
              <Save v-else class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-[#002855]">
                {{ confirmState.title || (confirmState.variant === 'danger' ? l('Confirm Deletion', 'Konfirmasi Hapus') : l('Confirm Save', 'Konfirmasi Simpan')) }}
              </h3>
              <p class="text-[11px] text-gray-400 font-medium">
                {{ confirmState.variant === 'danger' ? l('This action cannot be undone', 'Tindakan ini perlu konfirmasi Anda') : l('Please review before proceeding', 'Pastikan data sudah sesuai sebelum disimpan') }}
              </p>
            </div>
          </div>

          <button
            type="button"
            @click="resolveConfirm(false)"
            class="p-1.5 rounded-xl text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition cursor-pointer"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Body -->
        <div
          class="p-3.5 rounded-2xl border text-xs leading-relaxed flex items-start gap-2.5"
          :class="confirmState.variant === 'danger' ? 'bg-rose-50/60 border-rose-100 text-rose-900' : 'bg-[#f8fafc] border-gray-100 text-gray-700'"
        >
          <AlertTriangle
            v-if="confirmState.variant === 'danger'"
            class="w-4 h-4 text-rose-500 shrink-0 mt-0.5"
          />
          <span>
            {{ confirmState.message || (confirmState.variant === 'danger' ? l('Are you sure you want to delete this item?', 'Apakah Anda yakin ingin menghapus data ini?') : l('Are you sure you want to save these changes?', 'Apakah Anda yakin ingin menyimpan perubahan ini?')) }}
          </span>
        </div>

        <!-- Actions -->
        <div class="flex items-center justify-end gap-2.5 pt-1">
          <button
            type="button"
            @click="resolveConfirm(false)"
            class="px-4 py-2 rounded-xl border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 transition cursor-pointer"
          >
            {{ confirmState.cancelText || l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            @click="resolveConfirm(true)"
            class="px-5 py-2 rounded-xl text-xs font-bold text-white shadow-xs transition flex items-center gap-1.5 cursor-pointer"
            :class="confirmState.variant === 'danger' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-[#0067AC] hover:bg-[#00558F]'"
          >
            <Trash2 v-if="confirmState.variant === 'danger'" class="w-3.5 h-3.5" />
            <Save v-else class="w-3.5 h-3.5" />
            <span>
              {{ confirmState.confirmText || (confirmState.variant === 'danger' ? l('Yes, Delete', 'Ya, Hapus') : l('Yes, Save', 'Ya, Simpan')) }}
            </span>
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
