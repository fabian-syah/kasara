<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Tv, Ban, ShieldCheck, Pencil, Check, X } from 'lucide-vue-next'
import api from '../../api/axios'

const devices = ref([])
const branches = ref([])
const error = ref('')

const editingId = ref(null)
const editName = ref('')
const editBranchId = ref('')
const saving = ref(false)

let pollTimer = null

const onlineCount = computed(() => devices.value.filter((d) => !d.is_revoked && d.status === 'online').length)
const offlineCount = computed(() => devices.value.filter((d) => !d.is_revoked && d.status !== 'online').length)
const revokedCount = computed(() => devices.value.filter((d) => d.is_revoked).length)

const fetchDevices = async () => {
  try {
    const res = await api.get('/admin/tv-devices')
    devices.value = res.data || []
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal memuat daftar TV.'
  }
}

const fetchBranches = async () => {
  try {
    const res = await api.get('/branches')
    branches.value = res.data?.data || res.data || []
  } catch {
    // non-fatal
  }
}

const startEdit = (d) => {
  editingId.value = d.id
  editName.value = d.name
  editBranchId.value = d.branch?.id ?? ''
}

const cancelEdit = () => {
  editingId.value = null
}

const saveEdit = async (deviceId) => {
  if (!editName.value.trim()) return
  saving.value = true
  error.value = ''
  try {
    await api.patch(`/admin/tv-devices/${deviceId}`, {
      name: editName.value.trim(),
      branch_id: editBranchId.value ? Number(editBranchId.value) : null,
    })
    editingId.value = null
    await fetchDevices()
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal menyimpan perubahan TV.'
  } finally {
    saving.value = false
  }
}

const revokeDevice = async (device) => {
  if (!confirm(`Cabut akses perangkat TV "${device.name}"? Perangkat akan diblokir sampai dibuka kembali oleh super_admin.`)) return
  try {
    await api.post(`/admin/tv-devices/${device.id}/revoke`)
    await fetchDevices()
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal mencabut token TV.'
  }
}

const unblockDevice = async (device) => {
  if (!confirm(`Buka blokir perangkat TV "${device.name}" agar bisa aktivasi ulang lewat QR?`)) return
  try {
    await api.post(`/admin/tv-devices/${device.id}/unblock`)
    await fetchDevices()
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal membuka blokir TV.'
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

const formatPlatform = (p) => (p === 'web' ? 'Web' : p === 'flutter' ? 'Flutter' : '—')

onMounted(() => {
  fetchDevices()
  fetchBranches()
  pollTimer = setInterval(fetchDevices, 10000)
})

onUnmounted(() => {
  if (pollTimer) clearInterval(pollTimer)
})
</script>

<template>
  <div class="space-y-6 p-4 sm:p-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-500/15 text-amber-500">
          <Tv class="h-6 w-6" />
        </div>
        <div>
          <h1 class="text-2xl font-bold text-text-primary">Monitoring TV Dashboard</h1>
          <p class="text-sm text-text-secondary">
            Aktivasi TV lewat QR sekali pakai. Daftar diperbarui otomatis setiap 10 detik.
          </p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2 text-xs font-bold uppercase">
        <span class="rounded-full bg-emerald-500/15 px-3 py-1 text-emerald-500">Online: {{ onlineCount }}</span>
        <span class="rounded-full bg-red-500/15 px-3 py-1 text-red-500">Offline: {{ offlineCount }}</span>
        <span class="rounded-full bg-zinc-500/20 px-3 py-1 text-zinc-400">Dicabut: {{ revokedCount }}</span>
      </div>
    </div>

    <div v-if="error" class="rounded-xl border border-red-500/40 bg-red-500/10 px-4 py-3 text-sm text-red-500">
      {{ error }}
    </div>

    <div class="overflow-x-auto rounded-2xl border border-gray-200 dark:border-surface-700 bg-white dark:bg-surface-800">
      <table class="min-w-full divide-y divide-gray-200 dark:divide-surface-700 text-sm">
        <thead class="bg-gray-50 dark:bg-surface-900/50 text-left text-xs uppercase tracking-wider text-text-secondary">
          <tr>
            <th class="px-4 py-3">Nama TV</th>
            <th class="px-4 py-3">Cabang</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3">Platform / Versi</th>
            <th class="px-4 py-3">Dihubungkan Oleh</th>
            <th class="px-4 py-3">Online Sejak</th>
            <th class="px-4 py-3">Terakhir Terlihat</th>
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
            <td class="px-4 py-3 font-semibold text-text-primary">
              <input
                v-if="editingId === d.id"
                v-model="editName"
                type="text"
                class="w-full rounded-lg border border-amber-500 bg-transparent px-2.5 py-1 text-sm outline-none"
              />
              <span v-else>{{ d.name }}</span>
            </td>
            <td class="px-4 py-3 text-text-secondary">
              <select
                v-if="editingId === d.id"
                v-model="editBranchId"
                class="rounded-lg border border-amber-500 bg-white dark:bg-surface-800 px-2.5 py-1 text-sm outline-none"
              >
                <option value="">Pusat / Semua</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
              <span v-else>{{ d.branch?.name || 'Pusat / Semua' }}</span>
            </td>
            <td class="px-4 py-3">
              <span
                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-bold uppercase"
                :class="d.is_revoked
                  ? 'bg-zinc-500/20 text-zinc-400'
                  : d.status === 'online'
                    ? 'bg-emerald-500/15 text-emerald-500'
                    : 'bg-red-500/15 text-red-500'"
              >
                {{ d.is_revoked ? 'Dicabut' : d.status }}
              </span>
            </td>
            <td class="px-4 py-3 text-text-secondary">
              <span class="font-semibold text-text-primary">{{ formatPlatform(d.platform) }}</span>
              · {{ d.app_version || '—' }}
              <span class="block text-xs opacity-75">{{ d.current_page || '—' }}</span>
            </td>
            <td class="px-4 py-3 text-text-secondary">
              <span class="font-medium text-text-primary">{{ d.paired_by?.name || '—' }}</span>
              <span class="block text-xs tabular-nums opacity-75">{{ formatTime(d.paired_at) }}</span>
            </td>
            <td class="px-4 py-3 tabular-nums text-text-secondary">{{ formatTime(d.online_since) }}</td>
            <td class="px-4 py-3 tabular-nums text-text-secondary">{{ formatTime(d.last_seen_at) }}</td>
            <td class="px-4 py-3 text-right">
              <div v-if="editingId === d.id" class="inline-flex items-center gap-2">
                <button
                  type="button"
                  :disabled="saving"
                  class="inline-flex items-center gap-1 rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-bold text-black"
                  @click="saveEdit(d.id)"
                >
                  <Check class="h-3.5 w-3.5" /> Simpan
                </button>
                <button
                  type="button"
                  class="inline-flex items-center gap-1 rounded-lg border border-gray-300 dark:border-surface-600 px-3 py-1.5 text-xs font-semibold"
                  @click="cancelEdit"
                >
                  <X class="h-3.5 w-3.5" /> Batal
                </button>
              </div>
              <div v-else class="inline-flex items-center gap-2">
                <button
                  type="button"
                  class="inline-flex items-center gap-1 rounded-lg border border-gray-300 dark:border-surface-600 px-3 py-1.5 text-xs font-semibold text-text-primary hover:bg-gray-50 dark:hover:bg-surface-700"
                  @click="startEdit(d)"
                >
                  <Pencil class="h-3.5 w-3.5" /> Edit
                </button>
                <button
                  v-if="!d.is_revoked"
                  type="button"
                  class="inline-flex items-center gap-1 rounded-lg border border-red-500/40 px-3 py-1.5 text-xs font-semibold text-red-500 hover:bg-red-500/10"
                  @click="revokeDevice(d)"
                >
                  <Ban class="h-3.5 w-3.5" /> Cabut
                </button>
                <button
                  v-else
                  type="button"
                  class="inline-flex items-center gap-1 rounded-lg border border-emerald-500/40 px-3 py-1.5 text-xs font-semibold text-emerald-500 hover:bg-emerald-500/10"
                  @click="unblockDevice(d)"
                >
                  <ShieldCheck class="h-3.5 w-3.5" /> Buka Blokir
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
