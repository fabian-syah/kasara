<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip } from 'chart.js'
import {
  getTvPalette,
  formatRupiah,
  formatAxisCurrency,
  cleanProductLabel,
  getTodayWibBusinessDate,
} from './tvTokens'

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip)

const props = defineProps({
  menu: { type: String, required: true },
  period: { type: String, default: 'current' },
  payload: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  isDark: { type: Boolean, default: true },
})

const tokens = computed(() => getTvPalette(props.isDark))
const periodLabel = computed(() => (props.period === 'previous' ? 'Bulan Lalu' : 'Bulan Ini'))

const titleMap = {
  monthly_omset: 'Omset Bulanan',
  best_product: 'Best Product',
  angkat_barang: 'Report Angkat Barang',
  branch_summary: 'Rangkuman Per Cabang',
}

// Dynamic rows per column based on viewport height so NO row is ever clipped at 1920x935, 1080p, 720p, 4K
const viewportHeight = ref(typeof window !== 'undefined' ? window.innerHeight : 900)
const updateHeight = () => {
  viewportHeight.value = window.innerHeight
}

const rowsPerCol = computed(() => {
  // Reserve 2.5% top+bottom safe area + header + card padding; reduce row count instead of shrinking text
  const safeY = Math.min(54, Math.max(14, viewportHeight.value * 0.025)) * 2
  const headerAndChrome = props.menu === 'angkat_barang' ? 270 : 165
  const usable = Math.max(200, viewportHeight.value - safeY - headerAndChrome)
  return Math.max(5, Math.min(18, Math.floor(usable / 44)))
})

const pageSize = computed(() => rowsPerCol.value * 2)
const activePage = ref(0)
let rotateTimer = null

const allBranches = computed(() => (props.menu === 'branch_summary' ? (props.payload?.data || []) : []))
const allAngkatBranches = computed(() => (props.menu === 'angkat_barang' ? (props.payload?.data?.branches || []) : []))

const activeListLength = computed(() => {
  if (props.menu === 'branch_summary') return allBranches.value.length
  if (props.menu === 'angkat_barang') return allAngkatBranches.value.length
  return 0
})

const totalPages = computed(() => Math.max(1, Math.ceil(activeListLength.value / pageSize.value)))

const visibleBranches = computed(() => {
  const start = activePage.value * pageSize.value
  return allBranches.value.slice(start, start + pageSize.value)
})

const visibleAngkatBranches = computed(() => {
  const start = activePage.value * pageSize.value
  return allAngkatBranches.value.slice(start, start + pageSize.value)
})

watch(() => [props.menu, props.period, pageSize.value], () => {
  activePage.value = 0
})

onMounted(() => {
  window.addEventListener('resize', updateHeight)
  rotateTimer = setInterval(() => {
    if ((props.menu === 'branch_summary' || props.menu === 'angkat_barang') && totalPages.value > 1) {
      activePage.value = (activePage.value + 1) % totalPages.value
    }
  }, 10000)
})

onUnmounted(() => {
  window.removeEventListener('resize', updateHeight)
  if (rotateTimer) clearInterval(rotateTimer)
})

const monthlyBarData = computed(() => {
  const daily = props.payload?.data?.daily || []
  const todayWib = getTodayWibBusinessDate()
  return {
    labels: daily.map((d) => String(d.date || '').slice(-2)),
    datasets: [
      {
        label: 'Omset Harian',
        data: daily.map((d) => (props.period === 'current' && d.date && d.date > todayWib ? null : Number(d.sales_omset || 0))),
        backgroundColor: tokens.value.accent,
        borderRadius: 6,
      },
    ],
  }
})

const barOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#1a1917',
      borderColor: '#3a342c',
      borderWidth: 1,
      bodyColor: '#e0b56a',
      callbacks: { label: (ctx) => formatRupiah(ctx.parsed.y) },
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: tokens.value.textSecondary, font: { size: 12, weight: '700' } } },
    y: {
      beginAtZero: true,
      min: 0,
      grid: { color: tokens.value.gridLine },
      ticks: {
        color: tokens.value.textSecondary,
        callback: (v) => formatAxisCurrency(v),
      },
    },
  },
}))
</script>

<template>
  <div class="flex h-full min-h-0 flex-col overflow-hidden" style="gap: var(--tv-gap);">
    <!-- Header -->
    <div
      class="flex shrink-0 items-center justify-between gap-4 rounded-2xl border"
      :style="{
        backgroundColor: tokens.bgCard,
        borderColor: tokens.border,
        padding: 'calc(var(--tv-pad) * 0.7) var(--tv-pad)',
      }"
    >
      <div>
        <p
          class="text-[clamp(0.65rem,1.3dvh,0.95rem)] font-semibold uppercase tracking-[0.18em]"
          :style="{ color: tokens.textSecondary }"
        >
          {{ periodLabel }} · {{ payload?.month || '' }}
        </p>
        <h2
          class="font-black uppercase tracking-wide text-[clamp(1.1rem,2.4dvh,2.2rem)] leading-tight"
          :style="{ color: tokens.textPrimary }"
        >
          {{ titleMap[menu] || menu }}
        </h2>
      </div>
      <div class="flex items-center gap-2">
        <span
          v-if="(menu === 'branch_summary' || menu === 'angkat_barang') && totalPages > 1"
          class="rounded-full px-3 py-1 font-mono text-[clamp(0.62rem,1.2dvh,0.9rem)] font-bold"
          :style="{ backgroundColor: tokens.bgHero, color: tokens.accentBright, border: `1px solid ${tokens.borderHero}` }"
        >
          Hal {{ activePage + 1 }}/{{ totalPages }}
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.62rem,1.2dvh,0.92rem)]"
          :style="period === 'current'
            ? { backgroundColor: tokens.badgeBg, borderColor: tokens.borderHero, color: tokens.badgeText }
            : { borderColor: tokens.border, color: tokens.textMuted }"
        >
          Bulan Ini
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.62rem,1.2dvh,0.92rem)]"
          :style="period === 'previous'
            ? { backgroundColor: tokens.badgeBg, borderColor: tokens.borderHero, color: tokens.badgeText }
            : { borderColor: tokens.border, color: tokens.textMuted }"
        >
          Bulan Lalu
        </span>
      </div>
    </div>

    <div
      v-if="loading && !payload"
      class="flex flex-1 items-center justify-center rounded-2xl border text-xl"
      :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border, color: tokens.textSecondary }"
    >
      Memuat data...
    </div>

    <!-- 1. Monthly Omset -->
    <template v-else-if="menu === 'monthly_omset'">
      <div
        class="shrink-0 rounded-2xl border px-[clamp(1rem,1.8vw,2rem)] py-[clamp(0.65rem,1.1dvh,1.25rem)]"
        :style="{ backgroundColor: tokens.bgHero, borderColor: tokens.borderHero }"
      >
        <p
          class="text-[clamp(0.65rem,1.3dvh,0.95rem)] font-bold uppercase tracking-[0.18em]"
          :style="{ color: tokens.textSecondary }"
        >
          Total Omset {{ periodLabel }}
        </p>
        <p
          class="mt-1 font-black tabular-nums tracking-tight leading-none text-[clamp(1.8rem,4.5dvh,3.8rem)]"
          :style="{ color: tokens.accentBright }"
        >
          {{ formatRupiah(payload?.data?.total_omset) }}
        </p>
      </div>
      <div
        class="relative min-h-0 flex-1 rounded-2xl border p-[clamp(0.65rem,1.1dvh,1.2rem)]"
        :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border }"
      >
        <Bar :data="monthlyBarData" :options="barOptions" />
      </div>
    </template>

    <!-- 2. Best Product -->
    <div
      v-else-if="menu === 'best_product'"
      class="grid min-h-0 flex-1 grid-cols-2 grid-rows-[repeat(10,minmax(0,1fr))] gap-[clamp(0.3rem,0.65dvh,0.65rem)] overflow-hidden rounded-2xl border p-[clamp(0.6rem,1dvh,1.1rem)]"
      :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border }"
    >
      <div
        v-for="item in (payload?.data || []).slice(0, 20)"
        :key="`${item.rank}-${item.name}`"
        class="flex min-h-0 items-center justify-between gap-3 overflow-hidden rounded-xl border px-4"
        :style="{ backgroundColor: item.rank <= 3 ? tokens.bgHero : tokens.bgSlat, borderColor: item.rank <= 3 ? tokens.borderHero : tokens.border }"
      >
        <div class="flex min-w-0 items-center gap-3">
          <span
            class="w-7 shrink-0 font-mono font-black text-[clamp(0.75rem,1.55dvh,1.2rem)]"
            :style="{ color: item.rank <= 3 ? tokens.accentBright : tokens.textSecondary }"
          >
            {{ String(item.rank).padStart(2, '0') }}
          </span>
          <span
            class="truncate font-semibold text-[clamp(0.72rem,1.5dvh,1.15rem)]"
            :style="{ color: tokens.textPrimary }"
          >
            {{ cleanProductLabel(item.name) }}
          </span>
        </div>
        <span
          class="shrink-0 font-black tabular-nums text-[clamp(0.72rem,1.5dvh,1.15rem)]"
          :style="{ color: tokens.accentBright }"
        >
          {{ item.units }} unit
        </span>
      </div>
    </div>

    <!-- 3. Report Angkat Barang (ALL branches paginated dynamically) -->
    <template v-else-if="menu === 'angkat_barang'">
      <div class="grid shrink-0 grid-cols-2 gap-[clamp(0.5rem,1vw,1rem)]">
        <div
          class="rounded-2xl border px-6 py-[clamp(0.5rem,0.9dvh,1rem)]"
          :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border }"
        >
          <p class="text-[clamp(0.62rem,1.25dvh,0.95rem)] uppercase tracking-[0.16em]" :style="{ color: tokens.textSecondary }">
            Total Transaksi
          </p>
          <p class="font-black tabular-nums text-[clamp(1.4rem,3.4dvh,2.8rem)] leading-tight" :style="{ color: tokens.textPrimary }">
            {{ payload?.data?.total_count ?? 0 }}
          </p>
        </div>
        <div
          class="rounded-2xl border px-6 py-[clamp(0.5rem,0.9dvh,1rem)]"
          :style="{ backgroundColor: tokens.bgHero, borderColor: tokens.borderHero }"
        >
          <p class="text-[clamp(0.62rem,1.25dvh,0.95rem)] uppercase tracking-[0.16em]" :style="{ color: tokens.textSecondary }">
            Total Nilai Angkat Barang
          </p>
          <p class="font-black tabular-nums text-[clamp(1.4rem,3.4dvh,2.8rem)] leading-tight" :style="{ color: tokens.accentBright }">
            {{ formatRupiah(payload?.data?.total_amount) }}
          </p>
        </div>
      </div>

      <div
        class="grid min-h-0 flex-1 grid-cols-2 content-start overflow-hidden rounded-2xl border"
        :style="{
          backgroundColor: tokens.bgCard,
          borderColor: tokens.border,
          padding: 'var(--tv-pad)',
          columnGap: 'var(--tv-gap)',
          rowGap: 'var(--tv-row-gap)',
        }"
      >
        <div
          v-for="b in visibleAngkatBranches"
          :key="b.branch_id"
          class="flex items-center justify-between rounded-xl border px-4 py-1.5 overflow-hidden"
          :style="{ backgroundColor: tokens.bgSlat, borderColor: tokens.border }"
        >
          <span class="truncate font-semibold text-[clamp(0.72rem,1.45dvh,1.1rem)]" :style="{ color: tokens.textPrimary }">
            {{ b.branch_name }}
          </span>
          <span
            class="shrink-0 font-mono font-bold tabular-nums text-[clamp(0.7rem,1.4dvh,1.05rem)]"
            :style="{ color: tokens.accentBright }"
          >
            {{ b.ab_count }}x · {{ formatRupiah(b.ab_amount) }}
          </span>
        </div>
      </div>
    </template>

    <!-- 4. Branch Summary (ALL branches paginated dynamically, ZERO clipping) -->
    <div
      v-else-if="menu === 'branch_summary'"
      class="grid min-h-0 flex-1 grid-cols-2 content-start overflow-hidden rounded-2xl border font-mono"
      :style="{
        backgroundColor: tokens.bgCard,
        borderColor: tokens.border,
        padding: 'var(--tv-pad)',
        columnGap: 'var(--tv-gap)',
        rowGap: 'var(--tv-row-gap)',
      }"
    >
      <div
        v-for="b in visibleBranches"
        :key="b.id"
        class="grid grid-cols-[2.6rem_1fr_auto_auto] items-center gap-3 overflow-hidden rounded border px-3 py-1.5"
        :style="{ backgroundColor: b.rank <= 3 ? tokens.bgHero : tokens.bgSlat, borderColor: b.rank <= 3 ? tokens.borderHero : tokens.border }"
      >
        <span
          class="font-bold tabular-nums text-[clamp(0.7rem,1.4dvh,1.05rem)]"
          :style="{ color: b.rank <= 3 ? tokens.accentBright : tokens.textSecondary }"
        >
          {{ String(b.rank).padStart(2, '0') }}
        </span>
        <span
          class="truncate font-semibold uppercase text-[clamp(0.68rem,1.38dvh,1.02rem)]"
          :style="{ color: tokens.textPrimary }"
        >
          {{ b.name }}
        </span>
        <span class="text-right tabular-nums text-[clamp(0.65rem,1.25dvh,0.92rem)]" :style="{ color: tokens.textSecondary }">
          {{ b.unit_count }}u
        </span>
        <span
          class="whitespace-nowrap text-right font-bold tabular-nums text-[clamp(0.68rem,1.38dvh,1.02rem)]"
          :style="{ color: b.rank <= 3 ? tokens.accentBright : tokens.textPrimary }"
        >
          {{ formatRupiah(b.sales_omset) }}
        </span>
      </div>
    </div>
  </div>
</template>
