<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Tv, AlertTriangle, CheckCircle2, LogIn, Monitor } from 'lucide-vue-next'
import api from '../../api/axios'
import { useAuthStore } from '../../store/auth'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const code = computed(() => String(route.query.code || '').trim().toUpperCase())
const session = ref(null)
const selectedBranchId = ref('')
const loading = ref(false)
const approving = ref(false)
const error = ref('')
const successDevice = ref(null)

const isLoggedIn = computed(() => authStore.isAuthenticated || Boolean(localStorage.getItem('auth_token')))

const loadSession = async () => {
  if (!code.value) {
    error.value = 'Kode aktivasi tidak ditemukan. Scan ulang QR dari layar TV.'
    return
  }
  if (!isLoggedIn.value) return

  loading.value = true
  error.value = ''
  try {
    const res = await api.get(`/tv/pairing/session/${encodeURIComponent(code.value)}`)
    session.value = res.data
    if (!res.data.can_choose_branch && res.data.assigned_branch?.id) {
      selectedBranchId.value = res.data.assigned_branch.id
    }
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal memuat informasi aktivasi TV.'
    session.value = null
  } finally {
    loading.value = false
  }
}

const approve = async () => {
  if (!session.value || approving.value) return
  approving.value = true
  error.value = ''
  try {
    const payload = { pairing_code: session.value.pairing_code }
    if (session.value.can_choose_branch && selectedBranchId.value) {
      payload.branch_id = Number(selectedBranchId.value)
    }
    const res = await api.post('/tv/pairing/approve', payload)
    successDevice.value = res.data?.device || { name: 'TV Kasara' }
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal menghubungkan TV.'
  } finally {
    approving.value = false
  }
}

const goToLogin = () => {
  router.push({ path: '/login', query: { redirect: route.fullPath } })
}

onMounted(() => {
  if (isLoggedIn.value && !authStore.user) {
    authStore.initialize?.()
  }
  loadSession()
})
</script>

<template>
  <div class="flex min-h-[100dvh] items-center justify-center bg-[#0d0d0c] p-4 text-[#ebe8e2]">
    <div class="w-full max-w-md rounded-3xl border border-[#292622] bg-[#141412] p-6 sm:p-8 shadow-2xl">
      <div class="flex items-center gap-3">
        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-[#d4a04a]/20 text-[#e0b56a]">
          <Tv :size="26" />
        </div>
        <div>
          <h1 class="text-xl font-black tracking-tight">Aktivasi Kasara TV</h1>
          <p class="text-xs text-[#9c968c]">Hubungkan layar TV menggunakan kode QR</p>
        </div>
      </div>

      <!-- Not logged in -->
      <div v-if="!isLoggedIn" class="mt-6 space-y-4">
        <div class="rounded-2xl border border-[#6b532b] bg-[#1c1812] p-4 text-sm text-[#e0b56a]">
          Silakan login terlebih dahulu untuk menghubungkan TV kode <strong class="font-mono">{{ code || '—' }}</strong>.
        </div>
        <button
          type="button"
          class="flex w-full items-center justify-center gap-2 rounded-2xl bg-[#d4a04a] px-5 py-3.5 text-sm font-black uppercase tracking-wider text-[#14110c]"
          @click="goToLogin"
        >
          <LogIn :size="18" />
          Login Sekarang
        </button>
      </div>

      <!-- Success -->
      <div v-else-if="successDevice" class="mt-6 space-y-4 text-center">
        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-400">
          <CheckCircle2 :size="36" />
        </div>
        <h2 class="text-lg font-black">TV Berhasil Dihubungkan</h2>
        <p class="text-sm text-[#9c968c]">
          <strong class="text-[#ebe8e2]">{{ successDevice.name }}</strong>
          <span v-if="successDevice.branch?.name"> · {{ successDevice.branch.name }}</span>
          <br />Layar TV akan otomatis masuk ke dashboard dalam beberapa detik.
        </p>
      </div>

      <!-- Loading -->
      <div v-else-if="loading" class="mt-8 text-center text-sm text-[#9c968c]">
        Memeriksa kode aktivasi TV...
      </div>

      <!-- Error -->
      <div v-else-if="error && !session" class="mt-6 space-y-4">
        <div class="rounded-2xl border border-red-500/40 bg-red-500/10 p-4 text-sm text-red-400">
          {{ error }}
        </div>
        <button
          type="button"
          class="w-full rounded-2xl border border-[#292622] px-4 py-3 text-sm font-bold text-[#ebe8e2]"
          @click="loadSession"
        >
          Coba Lagi
        </button>
      </div>

      <!-- Confirm pairing -->
      <div v-else-if="session" class="mt-6 space-y-5">
        <div class="rounded-2xl border border-[#6b532b] bg-[#1c1812] p-4 text-center">
          <p class="text-[11px] font-bold uppercase tracking-[0.2em] text-[#9c968c]">Kode di Layar TV</p>
          <p class="mt-1 font-mono text-3xl font-black tracking-[0.25em] text-[#e0b56a]">
            {{ session.pairing_code }}
          </p>
          <p class="mt-2 inline-flex items-center gap-1.5 rounded-full bg-[#292622] px-3 py-1 text-xs font-semibold text-[#ebe8e2]">
            <Monitor :size="13" />
            {{ session.platform_label }}
          </p>
        </div>

        <div class="flex items-start gap-3 rounded-2xl border border-amber-500/50 bg-amber-500/10 p-3.5 text-xs font-semibold text-amber-300">
          <AlertTriangle :size="18" class="mt-0.5 shrink-0 text-amber-400" />
          <span>Tekan hanya jika TV ini ada di depan Anda.</span>
        </div>

        <div v-if="session.can_choose_branch" class="space-y-1.5">
          <label class="text-xs font-bold uppercase tracking-wider text-[#9c968c]">Pilih Cabang TV</label>
          <select
            v-model="selectedBranchId"
            class="w-full rounded-xl border border-[#292622] bg-[#0d0d0c] px-4 py-3 text-sm font-semibold text-[#ebe8e2] outline-none focus:border-[#d4a04a]"
          >
            <option value="">Pusat / Semua Cabang</option>
            <option v-for="b in session.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
        </div>

        <div v-else class="rounded-xl border border-[#292622] bg-[#0d0d0c] px-4 py-3 text-sm">
          <p class="text-[11px] font-bold uppercase tracking-wider text-[#9c968c]">Lokasi Akun Anda</p>
          <p class="mt-0.5 font-bold text-[#ebe8e2]">{{ session.assigned_location_label || session.assigned_branch?.name || '—' }}</p>
        </div>

        <div v-if="error" class="rounded-xl border border-red-500/40 bg-red-500/10 px-3 py-2 text-xs text-red-400">
          {{ error }}
        </div>

        <button
          type="button"
          :disabled="approving"
          class="w-full rounded-2xl bg-[#d4a04a] px-5 py-3.5 text-sm font-black uppercase tracking-wider text-[#14110c] hover:bg-[#e0b56a] disabled:opacity-60"
          @click="approve"
        >
          {{ approving ? 'Menghubungkan...' : 'Hubungkan TV' }}
        </button>
      </div>
    </div>
  </div>
</template>
