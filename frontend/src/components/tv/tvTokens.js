// Single source of truth for TV Dashboard amber palette tokens, spacing tokens, formatters, and shared helpers.

export const TV_SPACING_VARS = {
  '--tv-safe-x': 'clamp(16px, 2.5vw, 96px)',
  '--tv-safe-y': 'clamp(14px, 2.5vh, 54px)',
  '--tv-gap': 'clamp(8px, 1.4vmin, 30px)',
  '--tv-pad': 'clamp(10px, 1.8vmin, 36px)',
  '--tv-row-gap': 'clamp(2px, 0.5vmin, 10px)',
}

export function getTvPalette(isDark) {
  if (isDark) {
    return {
      bgCanvas: '#0d0d0c',
      bgCard: '#141412',
      bgSlat: '#1a1917',
      bgHero: '#1c1812',
      border: '#292622',
      borderHero: '#6b532b',
      textPrimary: '#ebe8e2',
      textSecondary: '#9c968c',
      textMuted: '#6d6860',
      accent: '#d4a04a',
      accentBright: '#e0b56a',
      accentSoftBg: 'rgba(212, 160, 74, 0.22)',
      accentZeroBg: 'rgba(212, 160, 74, 0.0)',
      badgeBg: '#d4a04a',
      badgeText: '#14110c',
      gridLine: 'rgba(235, 232, 226, 0.06)',
    }
  }

  return {
    bgCanvas: '#edeae3',
    bgCard: '#f6f4ef',
    bgSlat: '#edeae3',
    bgHero: '#efe3c8',
    border: '#d6d0c4',
    borderHero: '#c4a163',
    textPrimary: '#1e1b16',
    textSecondary: '#595247',
    textMuted: '#736b5e',
    accent: '#8f6218',
    accentBright: '#8f6218',
    accentSoftBg: 'rgba(143, 98, 24, 0.18)',
    accentZeroBg: 'rgba(143, 98, 24, 0.0)',
    badgeBg: '#8f6218',
    badgeText: '#f6f4ef',
    gridLine: 'rgba(30, 27, 22, 0.08)',
  }
}

export function formatRupiah(val) {
  return 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')
}

export function formatAxisCurrency(val) {
  const n = Number(val || 0)
  if (n >= 1_000_000_000) return (n / 1_000_000_000).toFixed(1).replace(/\.0$/, '') + 'M'
  if (n >= 1_000_000) return Math.round(n / 1_000_000) + 'jt'
  if (n >= 1_000) return Math.round(n / 1_000) + 'rb'
  return String(Math.round(n))
}

export function cleanProductLabel(name) {
  return String(name || '')
    .replace(/\u2122|™/g, '')
    .replace(/\biphone\b/gi, 'iPhone')
    .replace(/\s{2,}/g, ' ')
    .trim()
}

export function getTodayWibBusinessDate() {
  // WIB (UTC+7) minus 5 hours = UTC+2
  const shifted = new Date(Date.now() + 2 * 60 * 60 * 1000)
  return shifted.toISOString().slice(0, 10)
}
