<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Wifi, WifiOff, Monitor } from 'lucide-vue-next'
import TvPodium from '../../components/tv/TvPodium.vue'
import TvHourlyChart from '../../components/tv/TvHourlyChart.vue'
import TvCategoryDonut from '../../components/tv/TvCategoryDonut.vue'
import TvBestSeller from '../../components/tv/TvBestSeller.vue'
import TvRankingBoard from '../../components/tv/TvRankingBoard.vue'
import TvSecondaryMenu from '../../components/tv/TvSecondaryMenu.vue'
import {
  useTvRealtime,
  getTvToken,
  setTvToken,
  saveTvCache,
  loadTvCache,
  createTvClient,
} from '../../composables/useTvRealtime'

const MENUS = [
  { key: 'dashboard', label: 'Utama' },
  { key: 'monthly_omset', label: 'Omset Bulanan' },
  { key: 'best_product', label: 'Best Product' },
  { key: 'angkat_barang', label: 'Angkat Barang' },
  { key: 'branch_summary', label: 'Rangkuman Cabang' },
]

const paired = ref(Boolean(getTvToken()))
const pairingCode = ref('')
const pairingError = ref('')
const pairingBusy = ref(false)

const activeMenuIndex = ref(0)
const period = ref('current') // 'current' | 'previous'
const activeMenuKey = computed(() => MENUS[activeMenuIndex.value].key)

const dashboard = ref(loadTvCache('dashboard')?.data || null)
const menuCache = ref({})
const loading = ref(false)
const lastUpdated = ref(loadTvCache('dashboard')?.savedAt || null)
const clockText = ref('')

let idleTimer = null
let clockTimer = null

const formatRupiah = (val) => 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')

const formatBusinessDate = (isoDate) => {
  if (!isoDate) return ''
  const [y, m, d] = String(isoDate).split('-').map(Number)
  if (!y || !m || !d) return isoDate
  return new Date(y, m - 1, d).toLocaleDateString('id-ID', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  })
}

const currentMenuPayload = computed(() => {
  const key = `${activeMenuKey.value}_${period.value}`
  return menuCache.value[key] || null
})

const fetchDashboard = async (client) => {
  loading.value = true
  try {
    const res = await client.get('/tv/dashboard')
    dashboard.value = res.data
    lastUpdated.value = new Date().toISOString()
    saveTvCache('dashboard', res.data)
    realtime.isOnline.value = true
  } catch (err) {
    if (err?.response?.status === 401 || err?.response?.status === 403) {
      setTvToken('')
      paired.value = false
      pairingError.value = 'Token TV dicabut atau tidak memiliki izin. Silakan pairing ulang.'
      return
    }
    realtime.isOnline.value = false
  } finally {
    loading.value = false
  }
}

const fetchSecondaryMenu = async (client, menuKey, periodKey) => {
  if (menuKey === 'dashboard') return
  const cacheKey = `${menuKey}_${periodKey}`
  const cached = loadTvCache(cacheKey)
  if (cached && !menuCache.value[cacheKey]) {
    menuCache.value[cacheKey] = cached.data
  }

  loading.value = true
  try {
    const res = await client.get(`/tv/menu/${menuKey}`, { params: { period: periodKey } })
    menuCache.value[cacheKey] = res.data
    saveTvCache(cacheKey, res.data)
    lastUpdated.value = new Date().toISOString()
    realtime.isOnline.value = true
  } catch (err) {
    if (err?.response?.status === 401 || err?.response?.status === 403) {
      setTvToken('')
      paired.value = false
      return
    }
    realtime.isOnline.value = false
  } finally {
    loading.value = false
  }
}

const refreshCurrent = async (reason) => {
  if (!paired.value) return
  if (reason === 'unauthorized') {
    setTvToken('')
    paired.value = false
    return
  }
  await fetchDashboard(realtime.tvClient)
  if (activeMenuKey.value !== 'dashboard') {
    await fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, period.value)
  }
}

const realtime = useTvRealtime({
  onUpdate: refreshCurrent,
  getCurrentPage: () => activeMenuKey.value,
})

const submitPairing = async () => {
  pairingError.value = ''
  const code = pairingCode.value.trim().toUpperCase()
  if (!code) {
    pairingError.value = 'Masukkan kode pairing 6 karakter.'
    return
  }
  pairingBusy.value = true
  try {
    const client = createTvClient()
    const res = await client.post('/tv/pair', {
      pairing_code: code,
      app_version: 'web-1.0.0',
    })
    setTvToken(res.data.token)
    paired.value = true
    pairingCode.value = ''
    realtime.start()
    await refreshCurrent('paired')
  } catch (err) {
    pairingError.value = err?.response?.data?.message || 'Gagal pairing TV. Periksa kode.'
  } finally {
    pairingBusy.value = false
  }
}

const resetIdleTimer = () => {
  if (idleTimer) clearTimeout(idleTimer)
  idleTimer = setTimeout(() => {
    if (activeMenuIndex.value !== 0 || period.value !== 'current') {
      activeMenuIndex.value = 0
      period.value = 'current'
    }
  }, 5 * 60 * 1000) // 5 minutes idle -> back to Utama
}

const handleKeyDown = (e) => {
  if (!paired.value) return
  resetIdleTimer()

  if (e.key === 'ArrowRight') {
    e.preventDefault()
    activeMenuIndex.value = (activeMenuIndex.value + 1) % MENUS.length
    if (activeMenuKey.value !== 'dashboard') {
      fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, period.value)
    }
  } else if (e.key === 'ArrowLeft') {
    e.preventDefault()
    activeMenuIndex.value = (activeMenuIndex.value - 1 + MENUS.length) % MENUS.length
    if (activeMenuKey.value !== 'dashboard') {
      fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, period.value)
    }
  } else if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
    e.preventDefault()
    if (activeMenuKey.value === 'dashboard') return
    period.value = e.key === 'ArrowUp' ? 'current' : 'previous'
    fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, period.value)
  } else if (e.key === 'Enter' || e.key === 'OK') {
    e.preventDefault()
    activeMenuIndex.value = 0
    period.value = 'current'
    fetchDashboard(realtime.tvClient)
  }
}

const updateClock = () => {
  clockText.value = new Date().toLocaleTimeString('id-ID', {
    timeZone: 'Asia/Jakarta',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  }) + ' WIB'
}

onMounted(() => {
  updateClock()
  clockTimer = setInterval(updateClock, 1000)
  window.addEventListener('keydown', handleKeyDown)
  window.addEventListener('mousemove', resetIdleTimer)
  resetIdleTimer()

  if (paired.value) {
    realtime.start()
    refreshCurrent('initial')
  }
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeyDown)
  window.removeEventListener('mousemove', resetIdleTimer)
  if (idleTimer) clearTimeout(idleTimer)
  if (clockTimer) clearInterval(clockTimer)
})
</script>

<template>
  <!-- TV Pairing Screen (no sidebar, charcoal + lime) -->
  <div
    v-if="!paired"
    class="flex h-screen w-screen items-center justify-center bg-[#0d0f0d] p-8 text-zinc-100 select-none overflow-hidden"
  >
    <div class="w-full max-w-lg rounded-3xl border border-zinc-800 bg-[#141714] p-10 text-center">
      <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-lime-400/15 text-lime-400">
        <Monitor class="h-9 w-9" />
      </div>
      <h1 class="text-3xl font-black uppercase tracking-wider text-zinc-100">Pairing TV Kasara</h1>
      <p class="mt-2 text-base text-zinc-400">
        Masukkan kode pairing 6 karakter dari halaman Monitoring TV (Super Admin).
      </p>

      <form class="mt-8 space-y-4" @submit.prevent="submitPairing">
        <input
          v-model="pairingCode"
          type="text"
          maxlength="12"
          autocomplete="off"
          placeholder="CONTOH: A1B2C3"
          class="w-full rounded-2xl border border-zinc-700 bg-[#0d0f0d] px-6 py-4 text-center font-mono text-3xl font-black uppercase tracking-[0.3em] text-lime-400 outline-none focus:border-lime-400"
        />
        <p v-if="pairingError" class="text-sm font-semibold text-red-400">{{ pairingError }}</p>
        <button
          type="submit"
          :disabled="pairingBusy"
          class="w-full rounded-2xl bg-lime-400 py-4 text-lg font-black uppercase tracking-widest text-[#0d0f0d] transition hover:bg-lime-300 disabled:opacity-50"
        >
          {{ pairingBusy ? 'Menghubungkan...' : 'Hubungkan TV' }}
        </button>
      </form>
    </div>
  </div>

  <!-- Fullscreen 1080p/4K TV Dashboard (NO scroll, NO sidebar, NO search, NO export) -->
  <div
    v-else
    class="flex h-screen w-screen flex-col overflow-hidden bg-[#0d0f0d] p-[clamp(0.6rem,1.1vw,1.25rem)] text-zinc-100 select-none"
  >
    <!-- Top Thin Header: Menu Pills + Live/Offline + Clock -->
    <header class="mb-[clamp(0.5rem,0.9vw,1rem)] flex items-center justify-between gap-4">
      <nav class="flex items-center gap-1.5">
        <button
          v-for="(m, idx) in MENUS"
          :key="m.key"
          type="button"
          class="rounded-full px-[clamp(0.65rem,1vw,1.15rem)] py-[clamp(0.25rem,0.4vw,0.45rem)] text-[clamp(0.65rem,0.82vw,0.95rem)] font-bold uppercase tracking-wider transition"
          :class="idx === activeMenuIndex
            ? 'bg-lime-400 text-[#0d0f0d]'
            : 'bg-[#161916] text-zinc-400 border border-zinc-800'"
          @click="activeMenuIndex = idx; if (m.key !== 'dashboard') fetchSecondaryMenu(realtime.tvClient, m.key, period)"
        >
          {{ m.label }}
        </button>
      </nav>

      <div class="flex items-center gap-3 font-mono text-[clamp(0.68rem,0.85vw,1rem)]">
        <span
          class="inline-flex items-center gap-1.5 rounded-full border px-3 py-0.5 font-bold uppercase tracking-wider"
          :class="realtime.isOnline.value
            ? 'border-lime-400/50 bg-lime-400/10 text-lime-400'
            : 'border-red-500/60 bg-red-500/15 text-red-400'"
        >
          <Wifi v-if="realtime.isOnline.value" class="h-3.5 w-3.5" />
          <WifiOff v-else class="h-3.5 w-3.5" />
          {{ realtime.isOnline.value ? 'Live' : 'Offline' }}
        </span>
        <span class="font-bold tabular-nums text-zinc-300">{{ clockText }}</span>
      </div>
    </header>

    <!-- Main View: UTAMA (100% Sketch Layout) -->
    <main
      v-if="activeMenuKey === 'dashboard'"
      class="grid min-h-0 flex-1 grid-cols-[minmax(0,2.15fr)_minmax(260px,1fr)] gap-[clamp(0.6rem,1.1vw,1.2rem)]"
    >
      <!-- LEFT MAIN AREA (Top Omset -> Podium 2-1-3 -> Hourly Line -> Donut + Best Seller) -->
      <div class="grid min-h-0 grid-rows-[16%_24%_27%_1fr] gap-[clamp(0.5rem,0.95vw,1rem)]">
        <!-- 1. Total Omset Harian -->
        <div class="flex items-center justify-between rounded-2xl border border-lime-400/50 bg-[#151a14] px-[clamp(0.9rem,1.8vw,2.2rem)]">
          <div>
            <p class="text-[clamp(0.68rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.18em] text-zinc-400">
              Total Omset · {{ formatBusinessDate(dashboard?.business_date) }}
            </p>
            <p class="mt-0.5 text-[clamp(0.6rem,0.78vw,0.9rem)] font-medium uppercase tracking-widest text-zinc-500">
              Periode 05.00 – 05.00 WIB
            </p>
          </div>
          <p class="font-black tabular-nums tracking-tight text-lime-400 leading-none text-[clamp(1.7rem,3.6vw,4.5rem)]">
            {{ formatRupiah(dashboard?.total_omset) }}
          </p>
        </div>

        <!-- 2. Podium Top 3 (Order: 2 — 1 — 3) -->
        <TvPodium :podium="dashboard?.podium || []" />

        <!-- 3. Grafik Garis Omset Per Jam (05..04) -->
        <TvHourlyChart :hourly="dashboard?.hourly || []" />

        <!-- 4. Bottom Row: Donut Unit + Best Seller -->
        <div class="grid min-h-0 grid-cols-2 gap-[clamp(0.5rem,0.95vw,1rem)]">
          <TvCategoryDonut
            :categories="dashboard?.categories || []"
            :total-units="dashboard?.total_units || 0"
          />
          <TvBestSeller :items="dashboard?.best_sellers || []" />
        </div>
      </div>

      <!-- RIGHT FULL-HEIGHT COLUMN: All Ranking Cabang (20 per page, airport flip) -->
      <TvRankingBoard
        :ranking="dashboard?.ranking || []"
        :page-size="dashboard?.ranking_page_size || 20"
      />
    </main>

    <!-- Secondary Menus (Bulan Ini / Bulan Lalu) -->
    <main v-else class="min-h-0 flex-1">
      <TvSecondaryMenu
        :menu="activeMenuKey"
        :period="period"
        :payload="currentMenuPayload"
        :loading="loading"
      />
    </main>

    <!-- Bottom Remote Key Hint Bar -->
    <footer class="mt-[clamp(0.4rem,0.7vw,0.75rem)] flex items-center justify-between text-[clamp(0.58rem,0.76vw,0.9rem)] font-mono text-zinc-500">
      <div class="flex items-center gap-4">
        <span><strong class="text-zinc-300">← / →</strong> Ganti Menu</span>
        <span><strong class="text-zinc-300">↑ / ↓</strong> Bulan Ini / Bulan Lalu</span>
        <span><strong class="text-zinc-300">ENTER / OK</strong> Kembali ke Utama</span>
      </div>
      <div v-if="lastUpdated" class="tabular-nums">
        Update: {{ new Date(lastUpdated).toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta' }) }} WIB
        <span v-if="!realtime.isOnline.value" class="ml-2 font-bold text-red-400">(menampilkan cache terakhir)</span>
      </div>
    </footer>
  </div>
</template>
