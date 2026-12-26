<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Wifi, WifiOff, Monitor, Sun, Moon } from 'lucide-vue-next'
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
  getTvDeviceUuid,
  getTvTheme,
  setTvTheme,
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

const MAIN_PERIODS = ['today', 'current_month', 'previous_month']

const enrolled = ref(Boolean(getTvToken()))
const enrollError = ref('')
const enrolling = ref(false)

const isDark = ref(getTvTheme() === 'dark')
const activeMenuIndex = ref(0)
const mainPeriod = ref('today') // 'today' | 'current_month' | 'previous_month'
const secondaryPeriod = ref('current') // 'current' | 'previous'
const activeMenuKey = computed(() => MENUS[activeMenuIndex.value].key)

const dashboard = ref(loadTvCache('dashboard_today')?.data || null)
const menuCache = ref({})
const loading = ref(false)
const lastUpdated = ref(loadTvCache('dashboard_today')?.savedAt || null)
const clockText = ref('')
const showKeyHint = ref(false)

let idleTimer = null
let clockTimer = null
let hintTimer = null
let okHoldTimer = null
let okHoldTriggered = false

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

const formatMonth = (ym) => {
  if (!ym) return ''
  const [y, m] = String(ym).split('-').map(Number)
  if (!y || !m) return ym
  return new Date(y, m - 1, 1).toLocaleDateString('id-ID', {
    month: 'long',
    year: 'numeric',
  })
}

const periodTitle = computed(() => {
  if (activeMenuKey.value === 'dashboard') {
    if (mainPeriod.value === 'current_month') {
      return `Bulan Ini · ${formatMonth(dashboard.value?.month)}`
    }
    if (mainPeriod.value === 'previous_month') {
      return `Bulan Lalu · ${formatMonth(dashboard.value?.month)}`
    }
    return `Hari Ini · ${formatBusinessDate(dashboard.value?.business_date)} (05.00 – 05.00 WIB)`
  }
  const label = MENUS[activeMenuIndex.value].label
  const pLabel = secondaryPeriod.value === 'previous' ? 'Bulan Lalu' : 'Bulan Ini'
  return `${label} · ${pLabel}`
})

const currentMenuPayload = computed(() => {
  const key = `${activeMenuKey.value}_${secondaryPeriod.value}`
  return menuCache.value[key] || null
})

const toggleTheme = () => {
  isDark.value = !isDark.value
  setTvTheme(isDark.value ? 'dark' : 'light')
  flashKeyHint()
}

const flashKeyHint = () => {
  showKeyHint.value = true
  if (hintTimer) clearTimeout(hintTimer)
  hintTimer = setTimeout(() => {
    showKeyHint.value = false
  }, 4000)
}

const tryAutoEnroll = async () => {
  enrolling.value = true
  enrollError.value = ''
  try {
    const userToken = localStorage.getItem('token') || ''
    const baseURL = import.meta.env.VITE_API_BASE_URL || '/api'
    const headers = userToken ? { Authorization: `Bearer ${userToken}` } : {}
    const res = await fetch(`${baseURL}/tv/enroll`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        ...headers,
      },
      body: JSON.stringify({
        device_uuid: getTvDeviceUuid(),
        platform: 'web',
        app_version: 'web-1.1.0',
      }),
    })
    const body = await res.json().catch(() => ({}))
    if (!res.ok) {
      enrollError.value = body.message || 'Gagal mendaftarkan TV. Login sebagai super_admin atau analist.'
      return false
    }
    setTvToken(body.token)
    enrolled.value = true
    return true
  } catch {
    enrollError.value = 'Tidak dapat terhubung ke server untuk mendaftarkan TV.'
    return false
  } finally {
    enrolling.value = false
  }
}

const fetchDashboard = async (client, periodKey = mainPeriod.value) => {
  const cacheKey = `dashboard_${periodKey}`
  const cached = loadTvCache(cacheKey)
  if (cached && (!dashboard.value || dashboard.value?.period !== periodKey)) {
    dashboard.value = cached.data
  }

  loading.value = true
  try {
    const res = await client.get('/tv/dashboard', { params: { period: periodKey } })
    dashboard.value = res.data
    lastUpdated.value = new Date().toISOString()
    saveTvCache(cacheKey, res.data)
    realtime.isOnline.value = true
  } catch (err) {
    if (err?.response?.status === 401 || err?.response?.status === 403) {
      setTvToken('')
      enrolled.value = false
      enrollError.value = 'Token TV dicabut atau tidak memiliki izin.'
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
      enrolled.value = false
      return
    }
    realtime.isOnline.value = false
  } finally {
    loading.value = false
  }
}

const refreshCurrent = async (reason) => {
  if (!enrolled.value) return
  if (reason === 'unauthorized') {
    setTvToken('')
    enrolled.value = false
    return
  }
  await fetchDashboard(realtime.tvClient, mainPeriod.value)
  if (activeMenuKey.value !== 'dashboard') {
    await fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value)
  }
}

const realtime = useTvRealtime({
  onUpdate: refreshCurrent,
  getCurrentPage: () => activeMenuKey.value,
})

const resetIdleTimer = () => {
  if (idleTimer) clearTimeout(idleTimer)
  idleTimer = setTimeout(() => {
    activeMenuIndex.value = 0
    mainPeriod.value = 'today'
    secondaryPeriod.value = 'current'
    fetchDashboard(realtime.tvClient, 'today')
  }, 5 * 60 * 1000)
}

const handleKeyDown = (e) => {
  if (!enrolled.value) return
  resetIdleTimer()
  flashKeyHint()

  // Keyboard shortcut 'D' to toggle Light / Dark mode
  if (e.key === 'd' || e.key === 'D') {
    e.preventDefault()
    toggleTheme()
    return
  }

  // Hold Enter/OK for 2 seconds -> toggle Light / Dark mode
  if ((e.key === 'Enter' || e.key === 'OK') && !e.repeat) {
    okHoldTriggered = false
    if (okHoldTimer) clearTimeout(okHoldTimer)
    okHoldTimer = setTimeout(() => {
      okHoldTriggered = true
      toggleTheme()
    }, 2000)
    return
  }

  if (e.key === 'ArrowRight') {
    e.preventDefault()
    activeMenuIndex.value = (activeMenuIndex.value + 1) % MENUS.length
    if (activeMenuKey.value === 'dashboard') {
      fetchDashboard(realtime.tvClient, mainPeriod.value)
    } else {
      fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value)
    }
  } else if (e.key === 'ArrowLeft') {
    e.preventDefault()
    activeMenuIndex.value = (activeMenuIndex.value - 1 + MENUS.length) % MENUS.length
    if (activeMenuKey.value === 'dashboard') {
      fetchDashboard(realtime.tvClient, mainPeriod.value)
    } else {
      fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value)
    }
  } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    if (activeMenuKey.value === 'dashboard') {
      const idx = MAIN_PERIODS.indexOf(mainPeriod.value)
      const next = e.key === 'ArrowDown'
        ? (idx + 1) % MAIN_PERIODS.length
        : (idx - 1 + MAIN_PERIODS.length) % MAIN_PERIODS.length
      mainPeriod.value = MAIN_PERIODS[next]
      fetchDashboard(realtime.tvClient, mainPeriod.value)
    } else {
      secondaryPeriod.value = e.key === 'ArrowUp' ? 'current' : 'previous'
      fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value)
    }
  }
}

const handleKeyUp = (e) => {
  if (e.key === 'Enter' || e.key === 'OK') {
    if (okHoldTimer) {
      clearTimeout(okHoldTimer)
      okHoldTimer = null
    }
    if (!okHoldTriggered && enrolled.value) {
      activeMenuIndex.value = 0
      mainPeriod.value = 'today'
      secondaryPeriod.value = 'current'
      fetchDashboard(realtime.tvClient, 'today')
    }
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

onMounted(async () => {
  updateClock()
  clockTimer = setInterval(updateClock, 1000)
  window.addEventListener('keydown', handleKeyDown)
  window.addEventListener('keyup', handleKeyUp)
  resetIdleTimer()

  if (!enrolled.value) {
    await tryAutoEnroll()
  }
  if (enrolled.value) {
    realtime.start()
    await refreshCurrent('initial')
  }
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeyDown)
  window.removeEventListener('keyup', handleKeyUp)
  if (idleTimer) clearTimeout(idleTimer)
  if (clockTimer) clearInterval(clockTimer)
  if (hintTimer) clearTimeout(hintTimer)
  if (okHoldTimer) clearTimeout(okHoldTimer)
})
</script>

<template>
  <!-- Auto-Enroll Status Screen (no manual pairing code) -->
  <div
    v-if="!enrolled"
    class="flex h-screen w-screen items-center justify-center p-8 select-none overflow-hidden transition-colors"
    :class="isDark ? 'bg-[#0d0f0d] text-zinc-100' : 'bg-[#f4f5f4] text-zinc-900'"
  >
    <div
      class="w-full max-w-lg rounded-3xl border p-10 text-center shadow-sm"
      :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
    >
      <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-lime-400 text-zinc-950">
        <Monitor class="h-9 w-9" />
      </div>
      <h1 class="text-3xl font-black uppercase tracking-wider">TV Dashboard Kasara</h1>
      <p v-if="enrolling" class="mt-3 text-base opacity-70">
        Mendaftarkan perangkat TV secara otomatis...
      </p>
      <template v-else>
        <p class="mt-3 text-base font-semibold text-red-500">
          {{ enrollError || 'Browser belum login sebagai super_admin atau analist.' }}
        </p>
        <p class="mt-2 text-sm opacity-70">
          Login terlebih dahulu di browser ini sebagai <strong>super_admin</strong> atau <strong>analist</strong>, lalu buka kembali halaman <code>/tv</code>.
        </p>
        <button
          type="button"
          class="mt-6 rounded-2xl bg-lime-400 px-8 py-3 text-base font-black uppercase tracking-wider text-zinc-950 hover:bg-lime-300"
          @click="tryAutoEnroll().then((ok) => { if (ok) { realtime.start(); refreshCurrent('enrolled') } })"
        >
          Coba Lagi
        </button>
      </template>
    </div>
  </div>

  <!-- Fullscreen 1080p/4K TV Dashboard (NO tab bar, NO scroll, default LIGHT, dark toggle via hold OK 2s / D) -->
  <div
    v-else
    class="relative flex h-screen w-screen flex-col overflow-hidden p-[clamp(0.6rem,1.1vw,1.25rem)] select-none transition-colors"
    :class="isDark ? 'bg-[#0d0f0d] text-zinc-100' : 'bg-[#f4f5f4] text-zinc-950'"
  >
    <!-- Minimal Header: ALWAYS-visible Period Title + Live/Offline + Clock -->
    <header class="mb-[clamp(0.45rem,0.8vw,0.9rem)] flex items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <span class="h-3 w-3 rounded-full bg-lime-400"></span>
        <span
          class="font-black uppercase tracking-[0.14em] text-[clamp(0.8rem,1.08vw,1.3rem)]"
          :class="isDark ? 'text-zinc-100' : 'text-zinc-900'"
        >
          {{ periodTitle }}
        </span>
      </div>

      <div class="flex items-center gap-3 font-mono text-[clamp(0.68rem,0.85vw,1rem)]">
        <span
          class="inline-flex items-center gap-1.5 rounded-full border px-3 py-0.5 font-bold uppercase tracking-wider"
          :class="realtime.isOnline.value
            ? (isDark ? 'border-lime-400/50 bg-lime-400/10 text-lime-400' : 'border-lime-500 bg-lime-400 text-zinc-950')
            : 'border-red-500/60 bg-red-500/15 text-red-500'"
        >
          <Wifi v-if="realtime.isOnline.value" class="h-3.5 w-3.5" />
          <WifiOff v-else class="h-3.5 w-3.5" />
          {{ realtime.isOnline.value ? 'Live' : 'Offline' }}
        </span>
        <span
          class="font-bold tabular-nums"
          :class="isDark ? 'text-zinc-300' : 'text-zinc-800'"
        >
          {{ clockText }}
        </span>
      </div>
    </header>

    <!-- Main View: UTAMA (100% Sketch Layout) -->
    <main
      v-if="activeMenuKey === 'dashboard'"
      class="grid min-h-0 flex-1 grid-cols-[minmax(0,2.15fr)_minmax(260px,1fr)] gap-[clamp(0.6rem,1.1vw,1.2rem)]"
    >
      <div class="grid min-h-0 grid-rows-[16%_24%_27%_1fr] gap-[clamp(0.5rem,0.95vw,1rem)]">
        <!-- 1. Total Omset -->
        <div
          class="flex items-center justify-between rounded-2xl border px-[clamp(0.9rem,1.8vw,2.2rem)] shadow-sm transition-colors"
          :class="isDark ? 'border-lime-400/50 bg-[#151a14]' : 'border-lime-500 bg-lime-300'"
        >
          <div>
            <p
              class="text-[clamp(0.68rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.18em]"
              :class="isDark ? 'text-zinc-400' : 'text-zinc-900'"
            >
              Total Omset
            </p>
            <p
              class="mt-0.5 text-[clamp(0.6rem,0.78vw,0.9rem)] font-semibold uppercase tracking-widest"
              :class="isDark ? 'text-zinc-500' : 'text-zinc-800'"
            >
              {{ mainPeriod === 'today' ? 'Periode 05.00 – 05.00 WIB' : formatMonth(dashboard?.month) }}
            </p>
          </div>
          <p
            class="font-black tabular-nums tracking-tight leading-none text-[clamp(1.7rem,3.6vw,4.5rem)]"
            :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
          >
            {{ formatRupiah(dashboard?.total_omset) }}
          </p>
        </div>

        <!-- 2. Podium Top 3 (Order: 2 — 1 — 3) -->
        <TvPodium :podium="dashboard?.podium || []" :is-dark="isDark" />

        <!-- 3. Hourly / Daily Line Chart -->
        <TvHourlyChart
          :hourly="dashboard?.hourly || []"
          :chart-mode="dashboard?.chart_mode || 'hourly'"
          :is-dark="isDark"
        />

        <!-- 4. Bottom Row: Donut + Best Seller -->
        <div class="grid min-h-0 grid-cols-2 gap-[clamp(0.5rem,0.95vw,1rem)]">
          <TvCategoryDonut
            :categories="dashboard?.categories || []"
            :total-units="dashboard?.total_units || 0"
            :is-dark="isDark"
          />
          <TvBestSeller :items="dashboard?.best_sellers || []" :is-dark="isDark" />
        </div>
      </div>

      <!-- RIGHT FULL-HEIGHT COLUMN: All Ranking Cabang (20 per page, airport flip) -->
      <TvRankingBoard
        :ranking="dashboard?.ranking || []"
        :page-size="dashboard?.ranking_page_size || 20"
        :is-dark="isDark"
      />
    </main>

    <!-- Secondary Menus (Bulan Ini / Bulan Lalu) -->
    <main v-else class="min-h-0 flex-1">
      <TvSecondaryMenu
        :menu="activeMenuKey"
        :period="secondaryPeriod"
        :payload="currentMenuPayload"
        :loading="loading"
        :is-dark="isDark"
      />
    </main>

    <!-- Remote Key Hint Overlay: ONLY visible briefly when a key is pressed -->
    <transition name="fade">
      <div
        v-if="showKeyHint"
        class="pointer-events-none fixed bottom-5 left-1/2 -translate-x-1/2 flex items-center gap-5 rounded-full border border-zinc-700 bg-zinc-950/90 px-6 py-2.5 font-mono text-sm text-zinc-200 shadow-2xl backdrop-blur"
      >
        <span><strong class="text-lime-400">← / →</strong> Menu</span>
        <span>
          <strong class="text-lime-400">↑ / ↓</strong>
          {{ activeMenuKey === 'dashboard' ? 'Hari Ini / Bulan Ini / Bulan Lalu' : 'Bulan Ini / Bulan Lalu' }}
        </span>
        <span><strong class="text-lime-400">OK</strong> Utama</span>
        <span class="inline-flex items-center gap-1">
          <Sun v-if="isDark" class="h-3.5 w-3.5 text-lime-400" />
          <Moon v-else class="h-3.5 w-3.5 text-lime-400" />
          <strong class="text-lime-400">Tahan OK 2d / D</strong> Tema
        </span>
      </div>
    </transition>
  </div>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.25s ease;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
