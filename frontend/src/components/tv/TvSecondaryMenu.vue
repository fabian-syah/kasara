<script setup>
import { ref, computed, watch, onMounted, onUnmounted, nextTick } from 'vue'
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

// Measure actual list container height via ResizeObserver (never guess from window.innerHeight)
const listBoxRef = ref(null)
const containerHeight = ref(0)
let resizeObserver = null

const measureContainer = () => {
  const el = listBoxRef.value
  if (!el) return
  const h = el.clientHeight
  if (h > 0) containerHeight.value = h
}

const isListMenu = computed(() =>
  props.menu === 'branch_summary' || props.menu === 'angkat_barang' || props.menu === 'best_product'
)

// Target tall, readable row height (~60-72px at 1080p, scaled smoothly for 720p/4K)
const rowsPerCol = computed(() => {
  const h = containerHeight.value
  if (h <= 0) return 6
  const vmin = Math.min(window.innerWidth || 1920, window.innerHeight || 1080) / 100
  const rowGap = Math.max(6, Math.min(22, vmin * 1.0))
  const targetRowH = Math.max(48, Math.min(115, (window.innerHeight || 1080) * 0.072))
  return Math.max(4, Math.min(12, Math.floor((h + rowGap) / (targetRowH + rowGap))))
})

const pageSize = computed(() => rowsPerCol.value * 2)
const activePage = ref(0)
let rotateTimer = null

const allBestProducts = computed(() => (props.menu === 'best_product' ? (props.payload?.data || []) : []))
const allAngkatBranches = computed(() => (props.menu === 'angkat_barang' ? (props.payload?.data?.branches || []) : []))
const allBranches = computed(() => (props.menu === 'branch_summary' ? (props.payload?.data || []) : []))

const activeItems = computed(() => {
  if (props.menu === 'best_product') return allBestProducts.value
  if (props.menu === 'angkat_barang') return allAngkatBranches.value
  if (props.menu === 'branch_summary') return allBranches.value
  return []
})

const totalPages = computed(() => Math.max(1, Math.ceil(activeItems.value.length / pageSize.value)))

const visibleItems = computed(() => {
  const start = activePage.value * pageSize.value
  return activeItems.value.slice(start, start + pageSize.value)
})

// Pad trailing empty slots so the final page keeps identical row height, aligned to the top
const emptySlots = computed(() => Math.max(0, pageSize.value - visibleItems.value.length))

const gridStyle = computed(() => ({
  gridTemplateRows: `repeat(${rowsPerCol.value}, minmax(0, 1fr))`,
  columnGap: 'var(--tv-gap)',
  rowGap: 'clamp(6px, 1vmin, 22px)',
}))

watch(() => [props.menu, props.period], async () => {
  activePage.value = 0
  await nextTick()
  attachObserver()
  measureContainer()
})

watch(pageSize, () => {
  if (activePage.value >= totalPages.value) activePage.value = 0
})

const attachObserver = () => {
  if (resizeObserver) {
    resizeObserver.disconnect()
  }
  if (typeof ResizeObserver !== 'undefined' && listBoxRef.value) {
    resizeObserver = new ResizeObserver(() => measureContainer())
    resizeObserver.observe(listBoxRef.value)
  }
}

onMounted(async () => {
  await nextTick()
  attachObserver()
  measureContainer()
  rotateTimer = setInterval(() => {
    if (isListMenu.value && totalPages.value > 1) {
      activePage.value = (activePage.value + 1) % totalPages.value
    }
  }, 10000)
})

onUnmounted(() => {
  if (resizeObserver) resizeObserver.disconnect()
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
          class="text-[clamp(0.68rem,1.35dvh,1rem)] font-semibold uppercase tracking-[0.18em]"
          :style="{ color: tokens.textSecondary }"
        >
          {{ periodLabel }} · {{ payload?.month || '' }}
        </p>
        <h2
          class="font-black uppercase tracking-wide text-[clamp(1.2rem,2.6dvh,2.4rem)] leading-tight"
          :style="{ color: tokens.textPrimary }"
        >
          {{ titleMap[menu] || menu }}
        </h2>
      </div>
      <div class="flex items-center gap-2">
        <span
          v-if="isListMenu && totalPages > 1"
          class="rounded-full px-3.5 py-1 font-mono text-[clamp(0.7rem,1.35dvh,1rem)] font-bold"
          :style="{ backgroundColor: tokens.bgHero, color: tokens.accentBright, border: `1px solid ${tokens.borderHero}` }"
        >
          Hal {{ activePage + 1 }}/{{ totalPages }}
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.66rem,1.25dvh,0.95rem)]"
          :style="period === 'current'
            ? { backgroundColor: tokens.badgeBg, borderColor: tokens.borderHero, color: tokens.badgeText }
            : { borderColor: tokens.border, color: tokens.textMuted }"
        >
          Bulan Ini
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.66rem,1.25dvh,0.95rem)]"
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

    <!-- 2. Best Product (ResizeObserver, full height 1fr, 1.5x text) -->
    <div
      v-else-if="menu === 'best_product'"
      class="flex min-h-0 flex-1 overflow-hidden rounded-2xl border"
      :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border, padding: 'var(--tv-pad)' }"
    >
      <div ref="listBoxRef" class="grid min-h-0 flex-1 grid-cols-2 grid-flow-col overflow-hidden" :style="gridStyle">
        <div
          v-for="item in visibleItems"
          :key="`${item.rank}-${item.name}`"
          class="flex min-h-0 items-center justify-between gap-4 overflow-hidden rounded-xl border px-[clamp(1rem,1.6vw,2.2rem)]"
          :style="{ backgroundColor: item.rank <= 3 ? tokens.bgHero : tokens.bgSlat, borderColor: item.rank <= 3 ? tokens.borderHero : tokens.border }"
        >
          <div class="flex min-w-0 items-center gap-4">
            <span
              class="w-9 shrink-0 font-mono font-black text-[clamp(0.95rem,2.15dvh,1.9rem)]"
              :style="{ color: item.rank <= 3 ? tokens.accentBright : tokens.textSecondary }"
            >
              {{ String(item.rank).padStart(2, '0') }}
            </span>
            <span
              class="truncate font-bold text-[clamp(0.95rem,2.35dvh,2.1rem)]"
              :style="{ color: tokens.textPrimary }"
            >
              {{ cleanProductLabel(item.name) }}
            </span>
          </div>
          <span
            class="shrink-0 whitespace-nowrap font-black tabular-nums text-[clamp(0.95rem,2.35dvh,2.1rem)]"
            :style="{ color: tokens.accentBright }"
          >
            {{ item.units }} <span class="font-semibold text-[0.75em]" :style="{ color: tokens.textSecondary }">unit</span>
          </span>
        </div>
        <div v-for="n in emptySlots" :key="`bp-empty-${n}`" aria-hidden="true"></div>
      </div>
    </div>

    <!-- 3. Report Angkat Barang (ResizeObserver, full height 1fr, 1.5x text) -->
    <template v-else-if="menu === 'angkat_barang'">
      <div class="grid shrink-0 grid-cols-2" style="gap: var(--tv-gap);">
        <div
          class="rounded-2xl border px-[clamp(1rem,1.6vw,2rem)] py-[clamp(0.55rem,1dvh,1.1rem)]"
          :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border }"
        >
          <p class="text-[clamp(0.66rem,1.3dvh,1rem)] font-bold uppercase tracking-[0.16em]" :style="{ color: tokens.textSecondary }">
            Total Transaksi
          </p>
          <p class="font-black tabular-nums text-[clamp(1.6rem,3.8dvh,3.2rem)] leading-tight" :style="{ color: tokens.textPrimary }">
            {{ payload?.data?.total_count ?? 0 }}
          </p>
        </div>
        <div
          class="rounded-2xl border px-[clamp(1rem,1.6vw,2rem)] py-[clamp(0.55rem,1dvh,1.1rem)]"
          :style="{ backgroundColor: tokens.bgHero, borderColor: tokens.borderHero }"
        >
          <p class="text-[clamp(0.66rem,1.3dvh,1rem)] font-bold uppercase tracking-[0.16em]" :style="{ color: tokens.textSecondary }">
            Total Nilai Angkat Barang
          </p>
          <p class="font-black tabular-nums text-[clamp(1.6rem,3.8dvh,3.2rem)] leading-tight" :style="{ color: tokens.accentBright }">
            {{ formatRupiah(payload?.data?.total_amount) }}
          </p>
        </div>
      </div>

      <div
        class="flex min-h-0 flex-1 overflow-hidden rounded-2xl border"
        :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border, padding: 'var(--tv-pad)' }"
      >
        <div ref="listBoxRef" class="grid min-h-0 flex-1 grid-cols-2 grid-flow-col overflow-hidden" :style="gridStyle">
          <div
            v-for="b in visibleItems"
            :key="b.branch_id"
            class="flex min-h-0 items-center justify-between gap-4 overflow-hidden rounded-xl border px-[clamp(1rem,1.6vw,2.2rem)]"
            :style="{ backgroundColor: tokens.bgSlat, borderColor: tokens.border }"
          >
            <span class="truncate font-bold uppercase tracking-wide text-[clamp(0.95rem,2.3dvh,2.05rem)]" :style="{ color: tokens.textPrimary }">
              {{ b.branch_name }}
            </span>
            <div class="flex shrink-0 items-baseline gap-3 whitespace-nowrap font-mono tabular-nums">
              <span class="font-bold text-[clamp(0.85rem,1.95dvh,1.7rem)]" :style="{ color: tokens.textSecondary }">
                {{ b.ab_count }}x
              </span>
              <span class="font-black text-[clamp(0.95rem,2.3dvh,2.05rem)]" :style="{ color: tokens.accentBright }">
                {{ formatRupiah(b.ab_amount) }}
              </span>
            </div>
          </div>
          <div v-for="n in emptySlots" :key="`ab-empty-${n}`" aria-hidden="true"></div>
        </div>
      </div>
    </template>

    <!-- 4. Branch Summary (ResizeObserver, full height 1fr, 1.5x text) -->
    <div
      v-else-if="menu === 'branch_summary'"
      class="flex min-h-0 flex-1 overflow-hidden rounded-2xl border font-mono"
      :style="{ backgroundColor: tokens.bgCard, borderColor: tokens.border, padding: 'var(--tv-pad)' }"
    >
      <div ref="listBoxRef" class="grid min-h-0 flex-1 grid-cols-2 grid-flow-col overflow-hidden" :style="gridStyle">
        <div
          v-for="b in visibleItems"
          :key="b.id"
          class="grid min-h-0 grid-cols-[3.2rem_1fr_auto_auto] items-center gap-4 overflow-hidden rounded-xl border px-[clamp(1rem,1.6vw,2.2rem)]"
          :style="{ backgroundColor: b.rank <= 3 ? tokens.bgHero : tokens.bgSlat, borderColor: b.rank <= 3 ? tokens.borderHero : tokens.border }"
        >
          <span
            class="font-black tabular-nums text-[clamp(0.9rem,2.1dvh,1.85rem)]"
            :style="{ color: b.rank <= 3 ? tokens.accentBright : tokens.textSecondary }"
          >
            {{ String(b.rank).padStart(2, '0') }}
          </span>
          <span
            class="truncate font-bold uppercase tracking-wide text-[clamp(0.95rem,2.3dvh,2.05rem)]"
            :style="{ color: tokens.textPrimary }"
          >
            {{ b.name }}
          </span>
          <span
            class="whitespace-nowrap text-right font-bold tabular-nums text-[clamp(0.85rem,1.95dvh,1.7rem)]"
            :style="{ color: tokens.textSecondary }"
          >
            {{ b.unit_count }}u
          </span>
          <span
            class="whitespace-nowrap text-right font-black tabular-nums text-[clamp(0.95rem,2.3dvh,2.05rem)]"
            :style="{ color: b.rank <= 3 ? tokens.accentBright : tokens.textPrimary }"
          >
            {{ formatRupiah(b.sales_omset) }}
          </span>
        </div>
        <div v-for="n in emptySlots" :key="`bs-empty-${n}`" aria-hidden="true"></div>
      </div>
    </div>
  </div>
</template>
