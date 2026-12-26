<script setup>
import { ref, onMounted, onUnmounted } from 'vue'
import { Tv, Plus, Ban, RefreshCw, Copy, Check } from 'lucide-vue-next'
import api from '../../api/axios'

const devices = ref([])
const branches = ref([])
const loading = ref(false)
const error = ref('')

const newName = ref('')
const newBranchId = ref('')
const creating = ref(false)
const copiedCode = ref('')

let pollTimer = null

const fetchAll = async () => {
  loading.value = true
  error.value = ''
  try {
    const [devRes, brRes] = await Promise.all([
      api.get('/admin/tv-devices'),
      api.get('/branches'),
    ])
    devices.value = devRes.data || []
    branches.value = brRes.data?.data || brRes.data || []
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal memuat daftar TV.'
  } finally {
    loading.value = false
  }
}

const createDevice = async () => {
  if (!newName.value.trim()) return
  creating.value = true
  error.value = ''
  try {
    await api.post('/admin/tv-devices', {
      name: newName.value.trim(),
      branch_id: newBranchId.value ? Number(newBranchId.value) : null,
    })
    newName.value = ''
    newBranchId.value = ''
    await fetchAll()
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal membuat perangkat TV.'
  } finally {
    creating.value = false
  }
}

const revokeDevice = async (device) => {
  if (!confirm(`Cabut token perangkat TV "${device.name}"?`)) return
  try {
    await api.post(`/admin/tv-devices/${device.id}/revoke`)
    await fetchAll()
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal mencabut token TV.'
  }
}

const copyCode = async (code) => {
  try {
    await navigator.clipboard.writeText(code)
    copiedCode.value = code
    setTimeout(() => (copiedCode.value = ''), 2000)
  } catch {
    // ignore clipboard errors
  }
}

const formatTime = (iso) => {
  if (!iso) return '—'
  return new Date(iso).toLocaleString('id-ID', {
    timeZone: 'Asia/Jakarta',
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  })
}

onMounted(() => {
  fetchAll()
  pollTimer = setInterval(fetchAll, 15000)
})

onUnmounted(() => {
  if (pollTimer) clearInterval(pollTimer)
})
</script>

<template>
  <div class="space-y-6 p-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-lime-500/15 text-lime-500">
          <Tv class="h-6 w-6" />
        </div>
        <div>
          <h1 class="text-2xl font-bold text-text-primary">Monitoring TV Dashboard</h1>
          <p class="text-sm text-text-secondary">
            Pantau status online/offline TV (heartbeat 30s, offline jika &gt;90s tanpa kabar), pairing kode, dan cabut token.
          </p>
        </div>
      </div>

      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xl border border-gray-200 dark:border-surface-600 px-4 py-2 text-sm font-semibold text-text-primary hover:bg-gray-50 dark:hover:bg-surface-700"
        @click="fetchAll"
      >
        <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': loading }" />
        Refresh
      </button>
    </div>

    <div v-if="error" class="rounded-xl border border-red-500/40 bg-red-500/10 px-4 py-3 text-sm text-red-500">
      {{ error }}
    </div>

    <!-- Form Tambah TV / Kode Pairing -->
    <form
      class="grid grid-cols-1 gap-3 rounded-2xl border border-gray-200 dark:border-surface-700 bg-white dark:bg-surface-800 p-4 md:grid-cols-[1fr_1fr_auto]"
      @submit.prevent="createDevice"
    >
      <input
        v-model="newName"
        type="text"
        required
        placeholder="Nama TV (mis. TV Ruang Pusat 1)"
        class="rounded-xl border border-gray-300 dark:border-surface-600 bg-transparent px-4 py-2.5 text-sm text-text-primary outline-none focus:border-lime-500"
      />
      <select
        v-model="newBranchId"
        class="rounded-xl border border-gray-300 dark:border-surface-600 bg-white dark:bg-surface-800 px-4 py-2.5 text-sm text-text-primary outline-none focus:border-lime-500"
      >
        <option value="">Semua Cabang / Pusat</option>
        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
      </select>
      <button
        type="submit"
        :disabled="creating"
        class="inline-flex items-center justify-center gap-2 rounded-xl bg-lime-500 px-5 py-2.5 text-sm font-bold text-black hover:bg-lime-400 disabled:opacity-50"
      >
        <Plus class="h-4 w-4" />
        Buat Kode Pairing
      </button>
    </form>

    <!-- Tabel Daftar TV -->
    <div class="overflow-x-auto rounded-2xl border border-gray-200 dark:border-surface-700 bg-white dark:bg-surface-800">
      <table class="min-w-full divide-y divide-gray-200 dark:divide-surface-700 text-sm">
        <thead class="bg-gray-50 dark:bg-surface-900/50 text-left text-xs uppercase tracking-wider text-text-secondary">
          <tr>
            <th class="px-4 py-3">Nama TV</th>
            <th class="px-4 py-3">Cabang</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3">Online Sejak</th>
            <th class="px-4 py-3">Terakhir Terlihat</th>
            <th class="px-4 py-3">Versi / Halaman</th>
            <th class="px-4 py-3">Pairing Code</th>
            <th class="px-4 py-3 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-surface-700">
          <tr v-if="devices.length === 0">
            <td colspan="8" class="px-4 py-10 text-center text-text-secondary">
              Belum ada perangkat TV terdaftar.
            </td>
          </tr>
          <tr v-for="d in devices" :key="d.id">
            <td class="px-4 py-3 font-semibold text-text-primary">{{ d.name }}</td>
            <td class="px-4 py-3 text-text-secondary">{{ d.branch?.name || 'Pusat / Semua' }}</td>
            <td class="px-4 py-3">
              <span
                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-bold uppercase"
                :class="d.is_revoked
                  ? 'bg-zinc-500/20 text-zinc-400'
                  : d.status === 'online'
                    ? 'bg-lime-500/15 text-lime-500'
                    : 'bg-red-500/15 text-red-500'"
              >
                {{ d.is_revoked ? 'Dicabut' : d.status }}
              </span>
            </td>
            <td class="px-4 py-3 tabular-nums text-text-secondary">{{ formatTime(d.online_since) }}</td>
            <td class="px-4 py-3 tabular-nums text-text-secondary">{{ formatTime(d.last_seen_at) }}</td>
            <td class="px-4 py-3 text-text-secondary">
              {{ d.app_version || '—' }} / {{ d.current_page || '—' }}
            </td>
            <td class="px-4 py-3 font-mono">
              <div v-if="d.pairing_code" class="inline-flex items-center gap-2 rounded-lg bg-lime-500/10 px-2.5 py-1 font-bold text-lime-500">
                <span>{{ d.pairing_code }}</span>
                <button type="button" class="hover:text-lime-400" @click="copyCode(d.pairing_code)">
                  <Check v-if="copiedCode === d.pairing_code" class="h-3.5 w-3.5" />
                  <Copy v-else class="h-3.5 w-3.5" />
                </button>
              </div>
              <span v-else class="text-xs text-text-secondary">—</span>
            </td>
            <td class="px-4 py-3 text-right">
              <button
                v-if="!d.is_revoked"
                type="button"
                class="inline-flex items-center gap-1 rounded-lg border border-red-500/40 px-3 py-1.5 text-xs font-semibold text-red-500 hover:bg-red-500/10"
                @click="revokeDevice(d)"
              >
                <Ban class="h-3.5 w-3.5" />
                Cabut Token
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
