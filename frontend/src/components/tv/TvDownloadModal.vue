<script setup>
import { ref, computed, watch, onUnmounted } from 'vue'
import { X, Download, Link2, Copy, Check, Tv, Clock } from 'lucide-vue-next'
import api from '../../api/axios'

const props = defineProps({
  open: { type: Boolean, default: false },
})
const emit = defineEmits(['close'])

const info = ref(null)
const loadingInfo = ref(false)
const downloading = ref(false)
const creatingLink = ref(false)
const shortLink = ref(null)
const copied = ref(false)
const error = ref('')
const nowMs = ref(Date.now())
let tickTimer = null

const remainingText = computed(() => {
  if (!shortLink.value?.expires_at) return ''
  const diffSec = Math.max(0, Math.floor((new Date(shortLink.value.expires_at).getTime() - nowMs.value) / 1000))
  if (diffSec === 0) return 'Kedaluwarsa'
  const m = Math.floor(diffSec / 60)
  const s = diffSec % 60
  return `${m}m ${String(s).padStart(2, '0')}d`
})

const formatSize = (bytes) => {
  if (!bytes) return '—'
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

const fetchInfo = async () => {
  loadingInfo.value = true
  error.value = ''
  try {
    const res = await api.get('/tv/download/info')
    info.value = res.data
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal memeriksa ketersediaan APK.'
  } finally {
    loadingInfo.value = false
  }
}

const downloadDirect = async () => {
  downloading.value = true
  error.value = ''
  try {
    // Reuse a fresh real HTTPS download URL instead of blob: so Android TV
    // Downloader WebView and low-RAM browsers can download the APK directly.
    const res = await api.post('/tv/download/short-link')
    const url = res.data?.url
    if (!url) {
      throw new Error('Link unduhan tidak tersedia.')
    }
    const a = document.createElement('a')
    a.href = url
    a.rel = 'noopener'
    a.download = info.value?.filename || 'kasara-tv.apk'
    document.body.appendChild(a)
    a.click()
    a.remove()
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal mengunduh APK.'
  } finally {
    downloading.value = false
  }
}

const generateShortLink = async () => {
  creatingLink.value = true
  error.value = ''
  copied.value = false
  try {
    const res = await api.post('/tv/download/short-link')
    shortLink.value = res.data
  } catch (err) {
    error.value = err?.response?.data?.message || 'Gagal membuat link pendek.'
  } finally {
    creatingLink.value = false
  }
}

const copyUrl = async () => {
  if (!shortLink.value?.url) return
  try {
    await navigator.clipboard.writeText(shortLink.value.url)
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
  } catch {
    error.value = 'Tidak bisa menyalin otomatis. Silakan salin link secara manual.'
  }
}

watch(() => props.open, (isOpen) => {
  if (isOpen) {
    fetchInfo()
    nowMs.value = Date.now()
    if (tickTimer) clearInterval(tickTimer)
    tickTimer = setInterval(() => { nowMs.value = Date.now() }, 1000)
  } else if (tickTimer) {
    clearInterval(tickTimer)
    tickTimer = null
  }
})

onUnmounted(() => {
  if (tickTimer) clearInterval(tickTimer)
})
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="fixed inset-0 z-[120] flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm" @click.self="emit('close')">
      <div class="w-full max-w-md rounded-2xl border border-neutral-200 dark:border-surface-700 bg-white dark:bg-surface-900 p-6 shadow-2xl">
        <div class="flex items-start justify-between gap-3">
          <div class="flex items-center gap-3">
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-500/15 text-amber-500">
              <Tv :size="22" />
            </div>
            <div>
              <h2 class="text-lg font-bold text-text-primary">Download Kasara TV App</h2>
              <p class="text-xs text-text-secondary">Aplikasi Android TV Dashboard</p>
            </div>
          </div>
          <button type="button" class="rounded-lg p-1.5 text-text-secondary hover:bg-surface-100 dark:hover:bg-surface-800" @click="emit('close')">
            <X :size="18" />
          </button>
        </div>

        <div v-if="error" class="mt-4 rounded-xl border border-red-500/40 bg-red-500/10 px-3 py-2 text-xs text-red-500">
          {{ error }}
        </div>

        <div v-if="loadingInfo" class="mt-5 text-sm text-text-secondary">Memeriksa file APK...</div>

        <div v-else-if="info && !info.available" class="mt-5 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-600 dark:text-amber-400">
          File APK belum tersedia di server. Hubungi admin untuk mengunggah file ke volume storage.
        </div>

        <div v-else-if="info" class="mt-5 space-y-4">
          <div class="flex items-center justify-between rounded-xl bg-surface-50 dark:bg-surface-800 px-4 py-3 text-sm">
            <span class="font-medium text-text-secondary">{{ info.filename }}</span>
            <span class="font-bold text-text-primary tabular-nums">{{ formatSize(info.size_bytes) }}</span>
          </div>

          <button
            type="button"
            :disabled="downloading"
            class="flex w-full items-center justify-center gap-2 rounded-xl bg-amber-500 px-4 py-3 text-sm font-bold text-black hover:bg-amber-400 disabled:opacity-60"
            @click="downloadDirect"
          >
            <Download :size="16" />
            {{ downloading ? 'Mengunduh...' : 'Unduh Langsung APK' }}
          </button>

          <button
            type="button"
            :disabled="creatingLink"
            class="flex w-full items-center justify-center gap-2 rounded-xl border border-neutral-300 dark:border-surface-600 px-4 py-2.5 text-sm font-semibold text-text-primary hover:bg-surface-50 dark:hover:bg-surface-800 disabled:opacity-60"
            @click="generateShortLink"
          >
            <Link2 :size="16" />
            {{ creatingLink ? 'Membuat link...' : `Buat Link Pendek (${info.short_link_ttl_minutes || 30} menit)` }}
          </button>

          <div v-if="shortLink" class="space-y-2 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4">
            <div class="flex items-center justify-between text-xs font-semibold text-amber-700 dark:text-amber-300">
              <span>Ketik link ini di Downloader TV</span>
              <span class="inline-flex items-center gap-1 tabular-nums">
                <Clock :size="12" /> {{ remainingText }}
              </span>
            </div>
            <p class="break-all rounded-lg bg-white/80 dark:bg-surface-950/70 px-3 py-2 font-mono text-sm font-bold text-text-primary select-all">
              {{ shortLink.url }}
            </p>
            <button
              type="button"
              class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-900 dark:bg-white px-3 py-1.5 text-xs font-bold text-white dark:text-black"
              @click="copyUrl"
            >
              <Check v-if="copied" :size="13" />
              <Copy v-else :size="13" />
              {{ copied ? 'Tersalin' : 'Salin Link' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
