import { ref, onUnmounted } from 'vue'
import axios from 'axios'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

const TOKEN_KEY = 'kasara_tv_device_token'
const UUID_KEY = 'kasara_tv_device_uuid'
const THEME_KEY = 'kasara_tv_theme_v2'
const CACHE_KEY_PREFIX = 'kasara_tv_cache_'
const APP_VERSION = 'web-1.1.0'

export function getTvDeviceUuid() {
  try {
    let id = localStorage.getItem(UUID_KEY)
    if (!id) {
      id = (crypto?.randomUUID ? crypto.randomUUID() : `web-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`)
      localStorage.setItem(UUID_KEY, id)
    }
    return id
  } catch {
    return `web-${Date.now()}`
  }
}

export function getTvTheme() {
  try {
    return localStorage.getItem(THEME_KEY) === 'light' ? 'light' : 'dark'
  } catch {
    return 'dark'
  }
}

export function setTvTheme(theme) {
  try {
    localStorage.setItem(THEME_KEY, theme === 'dark' ? 'dark' : 'light')
  } catch {
    // ignore
  }
}

export function getTvToken() {
  try {
    return localStorage.getItem(TOKEN_KEY) || ''
  } catch {
    return ''
  }
}

export function setTvToken(token) {
  try {
    if (token) {
      localStorage.setItem(TOKEN_KEY, token)
    } else {
      localStorage.removeItem(TOKEN_KEY)
    }
  } catch {
    // ignore storage errors on restricted TV browsers
  }
}

export function saveTvCache(key, data) {
  try {
    localStorage.setItem(CACHE_KEY_PREFIX + key, JSON.stringify({ data, savedAt: new Date().toISOString() }))
  } catch {
    // ignore quota errors
  }
}

export function loadTvCache(key) {
  try {
    const raw = localStorage.getItem(CACHE_KEY_PREFIX + key)
    return raw ? JSON.parse(raw) : null
  } catch {
    return null
  }
}

export function clearAllTvCache() {
  try {
    const keysToRemove = []
    for (let i = 0; i < localStorage.length; i++) {
      const k = localStorage.key(i)
      if (k && k.startsWith(CACHE_KEY_PREFIX)) {
        keysToRemove.push(k)
      }
    }
    keysToRemove.forEach((k) => localStorage.removeItem(k))
  } catch {
    // ignore storage errors
  }
}

export function isTvRevokedError(err) {
  return err?.response?.status === 403 && err?.response?.data?.code === 'tv_revoked'
}

export function isTvReauthRequiredError(err) {
  return err?.response?.status === 403 && err?.response?.data?.code === 'tv_reauth_required'
}

export function createTvClient() {
  const baseURL = import.meta.env.VITE_API_BASE_URL || '/api'
  const instance = axios.create({ baseURL, timeout: 15000 })
  instance.interceptors.request.use((config) => {
    const token = getTvToken()
    if (token) {
      config.headers.Authorization = `Bearer ${token}`
    }
    return config
  })
  return instance
}

export function useTvRealtime({ onUpdate, getCurrentPage }) {
  const isOnline = ref(navigator.onLine)
  const wsConnected = ref(false)
  let echo = null
  let backupTimer = null
  let heartbeatTimer = null
  let reverbDebounceTimer = null

  const tvClient = createTvClient()

  const scheduleReverbUpdate = () => {
    if (reverbDebounceTimer) clearTimeout(reverbDebounceTimer)
    reverbDebounceTimer = setTimeout(() => {
      onUpdate?.('reverb')
    }, 250)
  }

  const handleBrowserOnline = () => {
    isOnline.value = true
    onUpdate?.('reconnect')
  }
  const handleBrowserOffline = () => {
    isOnline.value = false
    wsConnected.value = false
  }

  const sendHeartbeat = async () => {
    if (!getTvToken()) return
    try {
      await tvClient.post('/tv/heartbeat', {
        current_page: getCurrentPage?.() || 'dashboard',
        app_version: APP_VERSION,
        platform: 'web',
      })
      isOnline.value = true
    } catch (err) {
      if (isTvRevokedError(err)) {
        onUpdate?.('tv_revoked')
        return
      }
      if (isTvReauthRequiredError(err)) {
        onUpdate?.('tv_reauth_required')
        return
      }
      console.warn('[TV heartbeat failed]', err?.response?.status, err?.response?.data?.message || err?.message)
      isOnline.value = false
    }
  }

  const start = () => {
    window.addEventListener('online', handleBrowserOnline)
    window.addEventListener('offline', handleBrowserOffline)

    // Backup reload every 60 seconds regardless of WebSocket status
    backupTimer = setInterval(() => {
      onUpdate?.('interval_60s')
    }, 60000)

    // Heartbeat every 30 seconds
    sendHeartbeat()
    heartbeatTimer = setInterval(sendHeartbeat, 30000)

    // Connect Reverb private channel if enabled in env
    if (import.meta.env.VITE_ENABLE_REVERB === 'true') {
      try {
        const baseURL = import.meta.env.VITE_API_BASE_URL || '/api'
        const token = getTvToken()
        window.Pusher = Pusher
        echo = new Echo({
          broadcaster: 'reverb',
          key: import.meta.env.VITE_REVERB_APP_KEY,
          wsHost: import.meta.env.VITE_REVERB_HOST || window.location.hostname,
          wsPort: Number(import.meta.env.VITE_REVERB_PORT || 8080),
          wssPort: Number(import.meta.env.VITE_REVERB_PORT || 443),
          forceTLS: (import.meta.env.VITE_REVERB_SCHEME || 'https') === 'https',
          enabledTransports: ['ws', 'wss'],
          authEndpoint: `${baseURL}/tv/broadcasting/auth`,
          auth: {
            headers: {
              Authorization: token ? `Bearer ${token}` : '',
              Accept: 'application/json',
            },
          },
        })

        echo.private('tv-dashboard').listen('.tv.updated', () => {
          isOnline.value = true
          wsConnected.value = true
          scheduleReverbUpdate()
        })

        const pusher = echo.connector?.pusher
        if (pusher?.connection) {
          pusher.connection.bind('connected', () => {
            wsConnected.value = true
            isOnline.value = true
            onUpdate?.('ws_reconnect')
          })
          pusher.connection.bind('disconnected', () => {
            wsConnected.value = false
          })
        }
      } catch {
        wsConnected.value = false
      }
    }
  }

  const stop = () => {
    window.removeEventListener('online', handleBrowserOnline)
    window.removeEventListener('offline', handleBrowserOffline)
    if (backupTimer) clearInterval(backupTimer)
    if (heartbeatTimer) clearInterval(heartbeatTimer)
    if (reverbDebounceTimer) clearTimeout(reverbDebounceTimer)
    if (echo) {
      try {
        echo.leave('private-tv-dashboard')
        echo.disconnect()
      } catch {
        // ignore cleanup errors
      }
      echo = null
    }
  }

  onUnmounted(stop)

  return { isOnline, wsConnected, start, stop, sendHeartbeat, tvClient }
}
