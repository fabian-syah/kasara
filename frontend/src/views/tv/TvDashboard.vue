<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import QRCode from 'qrcode'
import { Wifi, WifiOff, Monitor, Sun, Moon, RefreshCw } from 'lucide-vue-next'
import TvPodium from '../../components/tv/TvPodium.vue'
import TvHourlyChart from '../../components/tv/TvHourlyChart.vue'
import TvCategoryDonut from '../../components/tv/TvCategoryDonut.vue'
import TvBestSeller from '../../components/tv/TvBestSeller.vue'
import TvRankingBoard from '../../components/tv/TvRankingBoard.vue'
import TvSecondaryMenu from '../../components/tv/TvSecondaryMenu.vue'
import TvFlipText from '../../components/tv/TvFlipText.vue'
import { TV_SPACING_VARS } from '../../components/tv/tvTokens'
import {
  useTvRealtime,
  getTvToken,
  setTvToken,
  getTvDeviceUuid,
  getTvTheme,
  setTvTheme,
  saveTvCache,
  loadTvCache,
  clearAllTvCache,
  isTvRevokedError,
  isTvReauthRequiredError,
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
const tvRevoked = ref(false)

// QR pairing state
const pairingCode = ref('')
const pairingSecret = ref('')
const pairingExpiresAt = ref(null)
const pairingQrDataUrl = ref('')
const pairingRemainingSec = ref(0)
let pairingPollTimer = null
let pairingTickTimer = null

// Responsive HP/tablet detection (TV 1080p/4K >= 1024px landscape stays unchanged)
const isCompact = ref(false)
let touchStartX = 0
let touchStartY = 0
const updateIsCompact = () => {
  const w = window.innerWidth
  const h = window.innerHeight
  isCompact.value = w < 1024 || h > w
}
const onTouchStart = (e) => {
  if (!isCompact.value || !e.touches?.[0]) return
  touchStartX = e.touches[0].clientX
  touchStartY = e.touches[0].clientY
}
const onTouchEnd = (e) => {
  if (!isCompact.value || !e.changedTouches?.[0]) return
  const dx = e.changedTouches[0].clientX - touchStartX
  const dy = e.changedTouches[0].clientY - touchStartY
  if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.4) {
    if (dx < 0) {
      activeMenuIndex.value = (activeMenuIndex.value + 1) % MENUS.length
    } else {
      activeMenuIndex.value = (activeMenuIndex.value - 1 + MENUS.length) % MENUS.length
    }
    if (activeMenuKey.value === 'dashboard') {
      fetchDashboard(realtime.tvClient, mainPeriod.value)
    } else {
      fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value)
    }
  }
}
const cyclePeriodCompact = () => {
  if (activeMenuKey.value === 'dashboard') {
    const idx = MAIN_PERIODS.indexOf(mainPeriod.value)
    mainPeriod.value = MAIN_PERIODS[(idx + 1) % MAIN_PERIODS.length]
    fetchDashboard(realtime.tvClient, mainPeriod.value)
  } else {
    secondaryPeriod.value = secondaryPeriod.value === 'current' ? 'previous' : 'current'
    fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value)
  }
}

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
const saleDelta = ref(0)
const saleFlashKey = ref(0)

let idleTimer = null
let clockTimer = null
let hintTimer = null
let deltaTimer = null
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
}

const flashKeyHint = (ms = 8000) => {
  showKeyHint.value = true
  if (hintTimer) clearTimeout(hintTimer)
  hintTimer = setTimeout(() => {
    showKeyHint.value = false
  }, ms)
}

const toggleKeyHint = () => {
  if (showKeyHint.value) {
    showKeyHint.value = false
    if (hintTimer) clearTimeout(hintTimer)
  } else {
    flashKeyHint(8000)
  }
}

const stopPairingTimers = () => {
  if (pairingPollTimer) {
    clearInterval(pairingPollTimer)
    pairingPollTimer = null
  }
  if (pairingTickTimer) {
    clearInterval(pairingTickTimer)
    pairingTickTimer = null
  }
}

const pollPairing = async () => {
  if (!pairingCode.value || !pairingSecret.value || enrolled.value) return
  try {
    const baseURL = import.meta.env.VITE_API_BASE_URL || '/api'
    const res = await fetch(`${baseURL}/tv/pairing/poll`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        device_uuid: getTvDeviceUuid(),
        pairing_code: pairingCode.value,
        pairing_secret: pairingSecret.value,
      }),
    })
    const body = await res.json().catch(() => ({}))
    if (res.status === 403 && body.code === 'tv_revoked') {
      stopPairingTimers()
      tvRevoked.value = true
      enrollError.value = body.message || 'Akses dicabut. Hubungi super_admin untuk membuka blokir.'
      return
    }
    if (res.status === 410 || res.status === 409) {
      await startPairingSession()
      return
    }
    if (res.ok && body.status === 'approved' && body.token) {
      stopPairingTimers()
      tvRevoked.value = false
      setTvToken(body.token)
      enrolled.value = true
      flashKeyHint(8000)
      realtime.start()
      await refreshCurrent('enrolled')
    }
  } catch {
    // Retry silently on next tick
  }
}

const startPairingSession = async () => {
  stopPairingTimers()
  enrolling.value = true
  enrollError.value = ''
  tvRevoked.value = false
  try {
    const baseURL = import.meta.env.VITE_API_BASE_URL || '/api'
    const res = await fetch(`${baseURL}/tv/pairing/session`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        device_uuid: getTvDeviceUuid(),
        platform: 'web',
        app_version: 'web-2.0.0',
      }),
    })
    const body = await res.json().catch(() => ({}))
    if (!res.ok) {
      if (res.status === 403 && body.code === 'tv_revoked') {
        tvRevoked.value = true
      }
      enrollError.value = body.message || 'Gagal membuat sesi aktivasi QR.'
      return false
    }
    pairingCode.value = body.pairing_code
    pairingSecret.value = body.pairing_secret
    pairingExpiresAt.value = body.expires_at
    const activationUrl = body.activation_url || `${window.location.origin}/tv/activate?code=${body.pairing_code}`
    pairingQrDataUrl.value = await QRCode.toDataURL(activationUrl, {
      width: 280,
      margin: 2,
      color: { dark: '#0d0d0c', light: '#f6f4ef' },
    })

    const updateRemaining = () => {
      if (!pairingExpiresAt.value) return
      const sec = Math.max(0, Math.floor((new Date(pairingExpiresAt.value).getTime() - Date.now()) / 1000))
      pairingRemainingSec.value = sec
      if (sec <= 0) {
        startPairingSession()
      }
    }
    updateRemaining()
    pairingTickTimer = setInterval(updateRemaining, 1000)
    pairingPollTimer = setInterval(pollPairing, (body.poll_interval_seconds || 3) * 1000)
    return true
  } catch {
    enrollError.value = 'Tidak dapat terhubung ke server untuk membuat kode QR.'
    return false
  } finally {
    enrolling.value = false
  }
}

const handleRevokedState = (message) => {
  realtime.stop()
  setTvToken('')
  clearAllTvCache()
  dashboard.value = null
  menuCache.value = {}
  enrolled.value = false
  tvRevoked.value = true
  enrollError.value = message || 'Akses dicabut. Hubungi super_admin untuk membuka blokir.'
}

const handleReauthRequired = async () => {
  realtime.stop()
  setTvToken('')
  clearAllTvCache()
  dashboard.value = null
  menuCache.value = {}
  enrolled.value = false
  tvRevoked.value = false
  enrollError.value = ''
  await startPairingSession()
}

const hasSamePayload = (a, b) => {
  if (!a || !b) return false
  try {
    const normalize = (obj) => {
      const { generated_at: _g, ...rest } = obj || {}
      return JSON.stringify(rest)
    }
    return normalize(a) === normalize(b)
  } catch {
    return false
  }
}

const fetchDashboard = async (client, periodKey = mainPeriod.value, { silent = false } = {}) => {
  const cacheKey = `dashboard_${periodKey}`
  const cached = loadTvCache(cacheKey)
  if (cached && (!dashboard.value || dashboard.value?.period !== periodKey)) {
    dashboard.value = cached.data
  }

  const showLoading = !silent && !dashboard.value
  if (showLoading) loading.value = true
  try {
    const res = await client.get('/tv/dashboard', { params: { period: periodKey } })
    const unchanged = hasSamePayload(dashboard.value, res.data)
    if (!unchanged) {
      const prevOmset = dashboard.value?.period === periodKey ? Number(dashboard.value?.total_omset || 0) : null
      const nextOmset = Number(res.data?.total_omset || 0)
      if (prevOmset !== null && nextOmset > prevOmset) {
        saleDelta.value = nextOmset - prevOmset
        saleFlashKey.value++
        if (deltaTimer) clearTimeout(deltaTimer)
        deltaTimer = setTimeout(() => {
          saleDelta.value = 0
        }, 4500)
      }
      dashboard.value = res.data
    }
    lastUpdated.value = new Date().toISOString()
    saveTvCache(cacheKey, res.data)
    if (!realtime.isOnline.value) realtime.isOnline.value = true
  } catch (err) {
    if (isTvRevokedError(err)) {
      handleRevokedState(err?.response?.data?.message)
      return
    }
    if (isTvReauthRequiredError(err)) {
      await handleReauthRequired()
      return
    }
    realtime.isOnline.value = false
  } finally {
    if (showLoading) loading.value = false
  }
}

const fetchSecondaryMenu = async (client, menuKey, periodKey, { silent = false } = {}) => {
  if (menuKey === 'dashboard') return
  const cacheKey = `${menuKey}_${periodKey}`
  const cached = loadTvCache(cacheKey)
  if (cached && !menuCache.value[cacheKey]) {
    menuCache.value[cacheKey] = cached.data
  }

  const showLoading = !silent && !menuCache.value[cacheKey]
  if (showLoading) loading.value = true
  try {
    const res = await client.get(`/tv/menu/${menuKey}`, { params: { period: periodKey } })
    if (!hasSamePayload(menuCache.value[cacheKey], res.data)) {
      menuCache.value[cacheKey] = res.data
    }
    saveTvCache(cacheKey, res.data)
    lastUpdated.value = new Date().toISOString()
    if (!realtime.isOnline.value) realtime.isOnline.value = true
  } catch (err) {
    if (isTvRevokedError(err)) {
      handleRevokedState(err?.response?.data?.message)
      return
    }
    if (isTvReauthRequiredError(err)) {
      await handleReauthRequired()
      return
    }
    realtime.isOnline.value = false
  } finally {
    if (showLoading) loading.value = false
  }
}

const SILENT_REASONS = new Set(['reverb', 'interval_60s', 'ws_reconnect', 'reconnect', 'idle'])

const refreshCurrent = async (reason) => {
  if (!enrolled.value) return
  if (reason === 'tv_revoked') {
    handleRevokedState()
    return
  }
  if (reason === 'tv_reauth_required') {
    await handleReauthRequired()
    return
  }
  const silent = SILENT_REASONS.has(reason)
  await fetchDashboard(realtime.tvClient, mainPeriod.value, { silent })
  if (activeMenuKey.value !== 'dashboard') {
    await fetchSecondaryMenu(realtime.tvClient, activeMenuKey.value, secondaryPeriod.value, { silent })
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

  // Toggle remote hint overlay on 'H' or remote 'Menu' / 'ContextMenu'
  if (e.key === 'h' || e.key === 'H' || e.key === 'ContextMenu' || e.key === 'Menu') {
    e.preventDefault()
    toggleKeyHint()
    return
  }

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
  updateIsCompact()
  clockTimer = setInterval(updateClock, 1000)
  window.addEventListener('resize', updateIsCompact)
  window.addEventListener('keydown', handleKeyDown)
  window.addEventListener('keyup', handleKeyUp)
  resetIdleTimer()

  if (!enrolled.value) {
    await startPairingSession()
  }
  if (enrolled.value) {
    flashKeyHint(8000) // Show once on open for 8 seconds
    realtime.start()
    await refreshCurrent('initial')
  }
})

onUnmounted(() => {
  stopPairingTimers()
  window.removeEventListener('resize', updateIsCompact)
  window.removeEventListener('keydown', handleKeyDown)
  window.removeEventListener('keyup', handleKeyUp)
  if (idleTimer) clearTimeout(idleTimer)
  if (clockTimer) clearInterval(clockTimer)
  if (hintTimer) clearTimeout(hintTimer)
  if (deltaTimer) clearTimeout(deltaTimer)
  if (okHoldTimer) clearTimeout(okHoldTimer)
})
</script>

<template>
  <!-- QR Pairing / Revoked Screen (replaces TV_ENROLL_KEY) -->
  <div
    v-if="!enrolled"
    class="flex min-h-[100dvh] w-screen items-center justify-center p-4 sm:p-8 select-none overflow-y-auto transition-colors"
    :class="isDark ? 'bg-[#0d0d0c] text-[#ebe8e2]' : 'bg-[#edeae3] text-[#1e1b16]'"
  >
    <div
      class="w-full max-w-lg rounded-3xl border p-6 sm:p-10 text-center"
      :class="isDark ? 'border-[#292622] bg-[#141412]' : 'border-[#d6d0c4] bg-[#f6f4ef]'"
    >
      <div
        class="mx-auto mb-4 flex h-14 w-14 sm:h-16 sm:w-16 items-center justify-center rounded-2xl"
        :class="tvRevoked ? 'bg-red-500/20 text-red-400' : (isDark ? 'bg-[#d4a04a] text-[#14110c]' : 'bg-[#8f6218] text-[#f6f4ef]')"
      >
        <Monitor class="h-8 w-8 sm:h-9 sm:w-9" />
      </div>
      <h1 class="text-2xl sm:text-3xl font-black uppercase tracking-wider">
        {{ tvRevoked ? 'Akses Dicabut' : 'Aktivasi Kasara TV' }}
      </h1>

      <template v-if="tvRevoked">
        <p class="mt-3 text-sm sm:text-base font-semibold text-red-400">
          {{ enrollError || 'Perangkat TV ini telah dicabut oleh administrator.' }}
        </p>
        <p class="mt-2 text-xs sm:text-sm opacity-75">
          Hubungi <strong>super_admin</strong> di menu Monitoring TV untuk membuka blokir, lalu tekan Coba Lagi.
        </p>
        <button
          type="button"
          class="mt-6 inline-flex items-center gap-2 rounded-2xl px-7 py-3 text-sm font-black uppercase tracking-wider"
          :class="isDark ? 'bg-[#d4a04a] text-[#14110c] hover:bg-[#e0b56a]' : 'bg-[#8f6218] text-[#f6f4ef] hover:bg-[#a67521]'"
          @click="startPairingSession"
        >
          <RefreshCw class="h-4 w-4" />
          Coba Lagi
        </button>
      </template>

      <template v-else-if="enrolling">
        <p class="mt-4 text-sm sm:text-base opacity-70">Menyiapkan kode QR aktivasi...</p>
      </template>

      <template v-else-if="pairingQrDataUrl">
        <p class="mt-2 text-xs sm:text-sm opacity-75">
          Scan QR dengan HP, login sebagai <strong>super_admin / analist / audit / leader</strong>, lalu tekan <strong>Hubungkan TV</strong>.
        </p>
        <div class="mx-auto mt-5 inline-block rounded-2xl border-2 border-[#6b532b] bg-[#f6f4ef] p-3 shadow-lg">
          <img :src="pairingQrDataUrl" alt="QR Aktivasi Kasara TV" class="h-52 w-52 sm:h-64 sm:w-64" />
        </div>
        <div class="mt-4">
          <p class="text-[11px] font-bold uppercase tracking-[0.2em] opacity-65">Kode Aktivasi</p>
          <p
            class="mt-1 font-mono text-2xl sm:text-3xl font-black tracking-[0.25em]"
            :class="isDark ? 'text-[#e0b56a]' : 'text-[#8f6218]'"
          >
            {{ pairingCode }}
          </p>
          <p class="mt-1 text-xs opacity-65 tabular-nums">
            Diperbarui otomatis dalam {{ Math.floor(pairingRemainingSec / 60) }}:{{ String(pairingRemainingSec % 60).padStart(2, '0') }}
          </p>
        </div>
      </template>

      <template v-else>
        <p class="mt-3 text-sm sm:text-base font-semibold text-red-400">
          {{ enrollError || 'Gagal memuat kode QR aktivasi.' }}
        </p>
        <button
          type="button"
          class="mt-6 rounded-2xl px-8 py-3 text-sm font-black uppercase tracking-wider"
          :class="isDark ? 'bg-[#d4a04a] text-[#14110c] hover:bg-[#e0b56a]' : 'bg-[#8f6218] text-[#f6f4ef] hover:bg-[#a67521]'"
          @click="startPairingSession"
        >
          Coba Lagi
        </button>
      </template>
    </div>
  </div>

  <!-- Fullscreen 1080p/4K TV Dashboard (unchanged zero-scroll) + HP/tablet responsive scrollable stack -->
  <div
    v-else
    class="relative flex w-screen flex-col select-none transition-colors"
    :class="[
      isDark ? 'bg-[#0d0d0c] text-[#ebe8e2]' : 'bg-[#edeae3] text-[#1e1b16]',
      isCompact ? 'min-h-[100dvh] overflow-y-auto overflow-x-hidden p-3 gap-3' : 'h-[100dvh] overflow-hidden',
    ]"
    :style="isCompact ? TV_SPACING_VARS : {
      ...TV_SPACING_VARS,
      padding: 'var(--tv-safe-y) var(--tv-safe-x)',
      gap: 'var(--tv-gap)',
    }"
    @touchstart.passive="onTouchStart"
    @touchend.passive="onTouchEnd"
  >
    <!-- Minimal Header: ALWAYS-visible Period Title + Live/Offline + Clock -->
    <header class="flex shrink-0 items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <span
          class="h-2.5 w-2.5 shrink-0 rounded-full"
          :class="isDark ? 'bg-[#d4a04a]' : 'bg-[#8f6218]'"
        ></span>
        <span
          class="font-black uppercase tracking-[0.14em] text-[clamp(0.75rem,1.6dvh,1.35rem)] leading-none"
          :class="isDark ? 'text-[#ebe8e2]' : 'text-[#1e1b16]'"
        >
          {{ periodTitle }}
        </span>
      </div>

      <div class="flex items-center gap-2 sm:gap-3 font-mono text-[clamp(0.65rem,1.35dvh,1.05rem)] leading-none">
        <!-- Touch controls only visible on HP/tablet (hidden on TV 1080p/4K) -->
        <button
          v-if="isCompact"
          type="button"
          class="rounded-full border px-2.5 py-1 text-[11px] font-bold uppercase"
          :class="isDark ? 'border-[#292622] bg-[#141412] text-[#e0b56a]' : 'border-[#d6d0c4] bg-[#f6f4ef] text-[#8f6218]'"
          @click="cyclePeriodCompact"
        >
          Periode
        </button>
        <button
          v-if="isCompact"
          type="button"
          class="inline-flex items-center rounded-full border p-1.5"
          :class="isDark ? 'border-[#292622] bg-[#141412] text-[#e0b56a]' : 'border-[#d6d0c4] bg-[#f6f4ef] text-[#8f6218]'"
          @click="toggleTheme"
        >
          <Sun v-if="isDark" class="h-3.5 w-3.5" />
          <Moon v-else class="h-3.5 w-3.5" />
        </button>
        <span
          v-if="saleDelta > 0"
          :key="saleFlashKey"
          class="delta-pop inline-flex items-center rounded-full border border-[#6b532b] bg-[#1c1812] px-3 py-0.5 font-bold tabular-nums text-[#e0b56a]"
        >
          +{{ formatRupiah(saleDelta) }}
        </span>
        <span
          class="inline-flex items-center gap-1.5 rounded-full border px-3 py-0.5 font-bold uppercase tracking-wider"
          :class="realtime.isOnline.value
            ? (isDark ? 'border-[#6b532b] bg-[#1c1812] text-[#e0b56a]' : 'border-[#c4a163] bg-[#efe3c8] text-[#1e1b16]')
            : 'border-red-500/60 bg-red-500/15 text-red-400'"
        >
          <Wifi v-if="realtime.isOnline.value" class="h-3.5 w-3.5" />
          <WifiOff v-else class="h-3.5 w-3.5" />
          {{ realtime.isOnline.value ? 'Live' : 'Offline' }}
        </span>
        <span
          class="font-bold tabular-nums"
          :class="isDark ? 'text-[#d8d2c7]' : 'text-[#36312a]'"
        >
          {{ clockText }}
        </span>
      </div>
    </header>

    <!-- Main View: UTAMA (100% Sketch Layout) with crisp slide transition -->
    <Transition name="view-slide" mode="out-in">
    <main
      v-if="activeMenuKey === 'dashboard'"
      :key="`main-${mainPeriod}`"
      :class="isCompact
        ? 'flex flex-col gap-3 pb-6'
        : 'grid min-h-0 flex-1 grid-cols-[minmax(0,2.15fr)_minmax(240px,1fr)] overflow-hidden'"
      :style="isCompact ? {} : { gap: 'var(--tv-gap)' }"
    >
      <div
        :class="isCompact
          ? 'flex flex-col gap-3'
          : 'grid min-h-0 grid-rows-[minmax(0,14fr)_minmax(0,24fr)_minmax(0,26fr)_minmax(0,36fr)] overflow-hidden'"
        :style="isCompact ? {} : { gap: 'var(--tv-gap)' }"
      >
        <!-- 1. Total Omset: NEVER remount on sale update; only TvFlipText digits animate -->
        <div
          class="tv-enter-1 flex min-h-0 items-center justify-between gap-4 overflow-hidden rounded-2xl border transition-colors"
          :class="isDark ? 'border-[#6b532b] bg-[#1c1812]' : 'border-[#c4a163] bg-[#efe3c8]'"
          style="padding: calc(var(--tv-pad) * 0.75) calc(var(--tv-pad) * 1.15);"
        >
          <div class="min-w-0">
            <p
              class="text-[clamp(0.65rem,1.5dvh,1.15rem)] font-bold uppercase tracking-[0.18em]"
              :class="isDark ? 'text-[#b3a895]' : 'text-[#3b342b]'"
            >
              Total Omset
            </p>
            <p
              class="mt-0.5 text-[clamp(0.55rem,1.15dvh,0.9rem)] font-semibold uppercase tracking-widest"
              :class="isDark ? 'text-[#8c8475]' : 'text-[#595247]'"
            >
              {{ mainPeriod === 'today' ? 'Periode 05.00 – 05.00 WIB' : formatMonth(dashboard?.month) }}
            </p>
          </div>
          <p
            class="font-black tabular-nums tracking-tight leading-none text-[clamp(1.6rem,5.2dvh,4.5rem)]"
            :class="isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]'"
          >
            <TvFlipText :text="formatRupiah(dashboard?.total_omset)" :stagger-ms="16" />
          </p>
        </div>

        <!-- 2. Podium Top 3 (Order: 2 — 1 — 3) -->
        <div class="min-h-0 overflow-hidden">
          <TvPodium
            :podium="dashboard?.podium || []"
            :is-dark="isDark"
            :empty-label="mainPeriod === 'today' ? 'Belum ada transaksi hari ini' : 'Belum ada transaksi periode ini'"
          />
        </div>

        <!-- 3. Hourly / Daily Line Chart -->
        <div class="min-h-0 overflow-hidden">
          <TvHourlyChart
            :hourly="dashboard?.hourly || []"
            :chart-mode="dashboard?.chart_mode || 'hourly'"
            :is-dark="isDark"
          />
        </div>

        <!-- 4. Bottom Row: Donut + Best Seller -->
        <div
          :class="isCompact ? 'grid grid-cols-1 sm:grid-cols-2 gap-3' : 'grid min-h-0 grid-cols-2 overflow-hidden'"
          :style="isCompact ? {} : { gap: 'var(--tv-gap)' }"
        >
          <TvCategoryDonut
            :categories="dashboard?.categories || []"
            :total-units="dashboard?.total_units || 0"
            :is-dark="isDark"
          />
          <TvBestSeller :items="dashboard?.best_sellers || []" :is-dark="isDark" />
        </div>
      </div>

      <!-- RIGHT FULL-HEIGHT COLUMN: All Ranking Cabang (20 per page, airport flip) -->
      <div class="min-h-0 overflow-hidden">
        <TvRankingBoard
          :ranking="dashboard?.ranking || []"
          :page-size="dashboard?.ranking_page_size || 20"
          :is-dark="isDark"
        />
      </div>
    </main>

    <!-- Secondary Menus (Bulan Ini / Bulan Lalu) -->
    <main v-else :key="`sec-${activeMenuKey}-${secondaryPeriod}`" class="min-h-0 flex-1 overflow-hidden">
      <TvSecondaryMenu
        :menu="activeMenuKey"
        :period="secondaryPeriod"
        :payload="currentMenuPayload"
        :loading="loading"
        :is-dark="isDark"
      />
    </main>
    </Transition>

    <!-- Docked Non-Overlapping Key Hint Strip: shows ONCE on open (8s) or on H / Menu key -->
    <footer
      v-if="showKeyHint"
      class="flex shrink-0 items-center justify-center gap-6 rounded-xl border border-[#332f29] bg-[#161513] px-5 font-mono text-[clamp(0.62rem,1.25dvh,0.95rem)] text-[#d8d2c7]"
      style="padding-top: calc(var(--tv-pad) * 0.45); padding-bottom: calc(var(--tv-pad) * 0.45);"
    >
      <span><strong class="text-[#e0b56a]">← / →</strong> Menu</span>
      <span>
        <strong class="text-[#e0b56a]">↑ / ↓</strong>
        {{ activeMenuKey === 'dashboard' ? 'Hari Ini / Bulan Ini / Bulan Lalu' : 'Bulan Ini / Bulan Lalu' }}
      </span>
      <span><strong class="text-[#e0b56a]">OK</strong> Utama</span>
      <span class="inline-flex items-center gap-1">
        <Sun v-if="isDark" class="h-3.5 w-3.5 text-[#e0b56a]" />
        <Moon v-else class="h-3.5 w-3.5 text-[#e0b56a]" />
        <strong class="text-[#e0b56a]">Tahan OK 2d / D</strong> Tema
      </span>
      <span><strong class="text-[#e0b56a]">Menu / H</strong> Sembunyikan</span>
    </footer>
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

.view-slide-enter-active,
.view-slide-leave-active {
  transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease;
}
.view-slide-enter-from {
  transform: translateX(18px) scale(0.99);
  opacity: 0;
}
.view-slide-leave-to {
  transform: translateX(-18px) scale(0.99);
  opacity: 0;
}

.tv-enter-1 {
  animation: tv-lift 0.42s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.sale-flash {
  animation: amber-pulse 0.9s ease-out both;
}

.delta-pop {
  animation: delta-in 0.36s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes tv-lift {
  0% {
    transform: translateY(12px) scale(0.985);
    opacity: 0;
  }
  100% {
    transform: translateY(0) scale(1);
    opacity: 1;
  }
}

@keyframes amber-pulse {
  0% {
    transform: scale(1.012);
    opacity: 0.88;
  }
  100% {
    transform: scale(1);
    opacity: 1;
  }
}

@keyframes delta-in {
  0% {
    transform: translateY(-8px) scale(0.92);
    opacity: 0;
  }
  100% {
    transform: translateY(0) scale(1);
    opacity: 1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .view-slide-enter-active,
  .view-slide-leave-active,
  .tv-enter-1,
  .sale-flash,
  .delta-pop {
    animation: none !important;
    transition: none !important;
  }
}
</style>
