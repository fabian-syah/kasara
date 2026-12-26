<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip } from 'chart.js'

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip)

const props = defineProps({
  menu: { type: String, required: true },
  period: { type: String, default: 'current' },
  payload: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  isDark: { type: Boolean, default: false },
})

const summaryPage = ref(0)
const SUMMARY_PAGE_SIZE = 40
let summaryTimer = null

const formatRupiah = (val) => 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')
const periodLabel = computed(() => (props.period === 'previous' ? 'Bulan Lalu' : 'Bulan Ini'))

const titleMap = {
  monthly_omset: 'Omset Bulanan',
  best_product: 'Best Product',
  angkat_barang: 'Report Angkat Barang',
  branch_summary: 'Rangkuman Per Cabang',
}

const allBranches = computed(() => (props.menu === 'branch_summary' ? (props.payload?.data || []) : []))
const summaryTotalPages = computed(() => Math.max(1, Math.ceil(allBranches.value.length / SUMMARY_PAGE_SIZE)))
const visibleBranches = computed(() => {
  const start = summaryPage.value * SUMMARY_PAGE_SIZE
  return allBranches.value.slice(start, start + SUMMARY_PAGE_SIZE)
})

watch(() => [props.menu, props.period], () => {
  summaryPage.value = 0
})

onMounted(() => {
  summaryTimer = setInterval(() => {
    if (props.menu === 'branch_summary' && summaryTotalPages.value > 1) {
      summaryPage.value = (summaryPage.value + 1) % summaryTotalPages.value
    }
  }, 10000)
})

onUnmounted(() => {
  if (summaryTimer) clearInterval(summaryTimer)
})

const monthlyBarData = computed(() => {
  const daily = props.payload?.data?.daily || []
  return {
    labels: daily.map((d) => String(d.date || '').slice(-2)),
    datasets: [
      {
        label: 'Omset Harian',
        data: daily.map((d) => Number(d.sales_omset || 0)),
        backgroundColor: props.isDark ? '#a3e635' : '#84cc16',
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
      backgroundColor: '#18181b',
      borderColor: '#3f463a',
      borderWidth: 1,
      bodyColor: '#a3e635',
      callbacks: { label: (ctx) => formatRupiah(ctx.parsed.y) },
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: props.isDark ? '#a1a1aa' : '#3f3f46', font: { size: 12, weight: '700' } } },
    y: {
      beginAtZero: true,
      min: 0,
      grid: { color: props.isDark ? 'rgba(255,255,255,0.06)' : 'rgba(0,0,0,0.07)' },
      ticks: {
        color: props.isDark ? '#71717a' : '#52525b',
        callback: (v) => (v >= 1_000_000_000 ? (v / 1_000_000_000).toFixed(1) + 'M' : Math.round(v / 1_000_000) + 'jt'),
      },
    },
  },
}))
</script>

<template>
  <div class="flex h-full min-h-0 flex-col gap-[clamp(0.6rem,1.1vw,1.15rem)]">
    <div
      class="flex items-center justify-between rounded-2xl border px-[clamp(0.9rem,1.5vw,1.6rem)] py-[clamp(0.65rem,1vw,1.1rem)] shadow-sm"
      :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
    >
      <div>
        <p
          class="text-[clamp(0.68rem,0.9vw,1rem)] font-semibold uppercase tracking-[0.18em]"
          :class="isDark ? 'text-zinc-500' : 'text-zinc-600'"
        >
          {{ periodLabel }} · {{ payload?.month || '' }}
        </p>
        <h2
          class="font-black uppercase tracking-wide text-[clamp(1.2rem,2.1vw,2.6rem)]"
          :class="isDark ? 'text-zinc-100' : 'text-zinc-950'"
        >
          {{ titleMap[menu] || menu }}
        </h2>
      </div>
      <div class="flex items-center gap-2">
        <span
          v-if="menu === 'branch_summary' && summaryTotalPages > 1"
          class="rounded-full px-3 py-1 font-mono text-[clamp(0.65rem,0.85vw,0.95rem)] font-bold"
          :class="isDark ? 'bg-zinc-900 text-lime-400' : 'bg-zinc-200 text-zinc-900'"
        >
          Hal {{ summaryPage + 1 }}/{{ summaryTotalPages }}
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.68rem,0.88vw,1rem)]"
          :class="period === 'current'
            ? (isDark ? 'border-lime-400 bg-lime-400/15 text-lime-400' : 'border-lime-500 bg-lime-400 text-zinc-950')
            : (isDark ? 'border-zinc-700 text-zinc-500' : 'border-zinc-300 text-zinc-500')"
        >
          Bulan Ini
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.68rem,0.88vw,1rem)]"
          :class="period === 'previous'
            ? (isDark ? 'border-lime-400 bg-lime-400/15 text-lime-400' : 'border-lime-500 bg-lime-400 text-zinc-950')
            : (isDark ? 'border-zinc-700 text-zinc-500' : 'border-zinc-300 text-zinc-500')"
        >
          Bulan Lalu
        </span>
      </div>
    </div>

    <div
      v-if="loading && !payload"
      class="flex flex-1 items-center justify-center rounded-2xl border text-xl"
      :class="isDark ? 'border-zinc-800 bg-[#141714] text-zinc-500' : 'border-zinc-300 bg-white text-zinc-500'"
    >
      Memuat data...
    </div>

    <!-- 1. Monthly Omset -->
    <template v-else-if="menu === 'monthly_omset'">
      <div
        class="rounded-2xl border px-[clamp(1rem,1.8vw,2rem)] py-[clamp(0.8rem,1.3vw,1.4rem)] shadow-sm"
        :class="isDark ? 'border-lime-400/40 bg-[#161a14]' : 'border-lime-500 bg-lime-100/80'"
      >
        <p
          class="text-[clamp(0.7rem,0.9vw,1rem)] font-bold uppercase tracking-[0.18em]"
          :class="isDark ? 'text-zinc-400' : 'text-zinc-700'"
        >
          Total Omset {{ periodLabel }}
        </p>
        <p
          class="mt-1 font-black tabular-nums tracking-tight leading-none text-[clamp(1.8rem,3.4vw,4rem)]"
          :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
        >
          {{ formatRupiah(payload?.data?.total_omset) }}
        </p>
      </div>
      <div
        class="relative min-h-0 flex-1 rounded-2xl border p-[clamp(0.75rem,1.2vw,1.4rem)] shadow-sm"
        :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
      >
        <Bar :data="monthlyBarData" :options="barOptions" />
      </div>
    </template>

    <!-- 2. Best Product -->
    <div
      v-else-if="menu === 'best_product'"
      class="grid min-h-0 flex-1 grid-cols-2 gap-[clamp(0.5rem,1vw,1rem)] overflow-hidden rounded-2xl border p-[clamp(0.75rem,1.2vw,1.25rem)] shadow-sm"
      :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
    >
      <div
        v-for="item in (payload?.data || []).slice(0, 20)"
        :key="`${item.rank}-${item.name}`"
        class="flex items-center justify-between gap-3 overflow-hidden rounded-xl border px-4 py-1.5"
        :class="isDark ? 'border-zinc-800 bg-[#191d19]' : 'border-zinc-200 bg-zinc-50'"
      >
        <div class="flex min-w-0 items-center gap-3">
          <span
            class="w-7 shrink-0 font-mono font-black text-[clamp(0.85rem,1.1vw,1.3rem)]"
            :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
          >
            {{ String(item.rank).padStart(2, '0') }}
          </span>
          <span
            class="truncate font-semibold text-[clamp(0.78rem,1.02vw,1.2rem)]"
            :class="isDark ? 'text-zinc-100' : 'text-zinc-900'"
          >
            {{ item.name }}
          </span>
        </div>
        <span
          class="shrink-0 font-black tabular-nums text-[clamp(0.8rem,1.05vw,1.25rem)]"
          :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
        >
          {{ item.units }} unit
        </span>
      </div>
    </div>

    <!-- 3. Report Angkat Barang -->
    <template v-else-if="menu === 'angkat_barang'">
      <div class="grid grid-cols-2 gap-[clamp(0.6rem,1.1vw,1.2rem)]">
        <div
          class="rounded-2xl border px-6 py-4 shadow-sm"
          :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
        >
          <p class="text-[clamp(0.7rem,0.9vw,1rem)] uppercase tracking-[0.16em]" :class="isDark ? 'text-zinc-500' : 'text-zinc-600'">
            Total Transaksi
          </p>
          <p class="font-black tabular-nums text-[clamp(1.6rem,2.6vw,3.2rem)]" :class="isDark ? 'text-zinc-100' : 'text-zinc-950'">
            {{ payload?.data?.total_count ?? 0 }}
          </p>
        </div>
        <div
          class="rounded-2xl border px-6 py-4 shadow-sm"
          :class="isDark ? 'border-lime-400/40 bg-[#161a14]' : 'border-lime-500 bg-lime-100/80'"
        >
          <p class="text-[clamp(0.7rem,0.9vw,1rem)] uppercase tracking-[0.16em]" :class="isDark ? 'text-zinc-400' : 'text-zinc-700'">
            Total Nilai Angkat Barang
          </p>
          <p class="font-black tabular-nums text-[clamp(1.6rem,2.6vw,3.2rem)]" :class="isDark ? 'text-lime-400' : 'text-zinc-950'">
            {{ formatRupiah(payload?.data?.total_amount) }}
          </p>
        </div>
      </div>
      <div
        class="grid min-h-0 flex-1 grid-cols-2 gap-2 overflow-hidden rounded-2xl border p-4 shadow-sm"
        :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
      >
        <div
          v-for="b in (payload?.data?.branches || []).slice(0, 20)"
          :key="b.branch_id"
          class="flex items-center justify-between rounded-xl border px-4 py-1.5"
          :class="isDark ? 'border-zinc-800 bg-[#191d19]' : 'border-zinc-200 bg-zinc-50'"
        >
          <span class="truncate font-semibold text-[clamp(0.78rem,1vw,1.15rem)]" :class="isDark ? 'text-zinc-100' : 'text-zinc-900'">
            {{ b.branch_name }}
          </span>
          <span
            class="shrink-0 font-mono font-bold tabular-nums text-[clamp(0.75rem,0.95vw,1.1rem)]"
            :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
          >
            {{ b.ab_count }}x · {{ formatRupiah(b.ab_amount) }}
          </span>
        </div>
      </div>
    </template>

    <!-- 4. Branch Summary (Rank 1..last, auto-paginates 40 per page so ALL branches are reachable) -->
    <div
      v-else-if="menu === 'branch_summary'"
      class="grid min-h-0 flex-1 grid-cols-2 gap-x-4 gap-y-1 overflow-hidden rounded-2xl border p-4 font-mono shadow-sm"
      :class="isDark ? 'border-zinc-800 bg-[#0b0d0b]' : 'border-zinc-300 bg-white'"
    >
      <div
        v-for="b in visibleBranches"
        :key="b.id"
        class="grid grid-cols-[2.6rem_1fr_auto_auto] items-center gap-3 rounded border px-3 py-1"
        :class="isDark ? 'bg-[#141714] border-zinc-900' : 'bg-zinc-50 border-zinc-200'"
      >
        <span
          class="font-bold tabular-nums"
          :class="b.rank <= 3 ? (isDark ? 'text-lime-400' : 'text-zinc-950') : 'text-zinc-500'"
        >
          {{ String(b.rank).padStart(2, '0') }}
        </span>
        <span
          class="truncate font-semibold uppercase text-[clamp(0.68rem,0.85vw,1rem)]"
          :class="isDark ? 'text-zinc-100' : 'text-zinc-900'"
        >
          {{ b.name }}
        </span>
        <span class="text-right tabular-nums text-[clamp(0.65rem,0.78vw,0.92rem)]" :class="isDark ? 'text-zinc-400' : 'text-zinc-600'">
          {{ b.unit_count }}u
        </span>
        <span
          class="text-right font-bold tabular-nums text-[clamp(0.68rem,0.85vw,1rem)]"
          :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
        >
          {{ formatRupiah(b.sales_omset) }}
        </span>
      </div>
    </div>
  </div>
</template>
