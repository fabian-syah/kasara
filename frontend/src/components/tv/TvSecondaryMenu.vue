<script setup>
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip } from 'chart.js'

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip)

const props = defineProps({
  menu: { type: String, required: true },
  period: { type: String, default: 'current' },
  payload: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})

const formatRupiah = (val) => 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')

const periodLabel = computed(() => (props.period === 'previous' ? 'Bulan Lalu' : 'Bulan Ini'))

const titleMap = {
  monthly_omset: 'Omset Bulanan',
  best_product: 'Best Product',
  angkat_barang: 'Report Angkat Barang',
  branch_summary: 'Rangkuman Per Cabang',
}

const monthlyBarData = computed(() => {
  const daily = props.payload?.data?.daily || []
  return {
    labels: daily.map((d) => String(d.date || '').slice(-2)),
    datasets: [
      {
        label: 'Omset Harian',
        data: daily.map((d) => Number(d.sales_omset || 0)),
        backgroundColor: '#a3e635',
        borderRadius: 6,
      },
    ],
  }
})

const barOptions = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#171a17',
      borderColor: '#3f463a',
      borderWidth: 1,
      bodyColor: '#a3e635',
      callbacks: {
        label: (ctx) => formatRupiah(ctx.parsed.y),
      },
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: '#a1a1aa', font: { size: 12 } } },
    y: {
      grid: { color: 'rgba(255,255,255,0.06)' },
      ticks: {
        color: '#71717a',
        callback: (v) => (v >= 1_000_000_000 ? (v / 1_000_000_000).toFixed(1) + 'M' : Math.round(v / 1_000_000) + 'jt'),
      },
    },
  },
}
</script>

<template>
  <div class="flex h-full min-h-0 flex-col gap-[clamp(0.6rem,1.1vw,1.15rem)]">
    <div class="flex items-center justify-between rounded-2xl border border-zinc-800 bg-[#141714] px-[clamp(0.9rem,1.5vw,1.6rem)] py-[clamp(0.65rem,1vw,1.1rem)]">
      <div>
        <p class="text-[clamp(0.68rem,0.9vw,1rem)] font-semibold uppercase tracking-[0.18em] text-zinc-500">
          {{ periodLabel }} · {{ payload?.month || '' }}
        </p>
        <h2 class="font-black uppercase tracking-wide text-zinc-100 text-[clamp(1.2rem,2.1vw,2.6rem)]">
          {{ titleMap[menu] || menu }}
        </h2>
      </div>
      <div class="flex items-center gap-2">
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.68rem,0.88vw,1rem)]"
          :class="period === 'current' ? 'border-lime-400 bg-lime-400/15 text-lime-400' : 'border-zinc-700 text-zinc-500'"
        >
          Bulan Ini
        </span>
        <span
          class="rounded-full border px-4 py-1 font-bold uppercase tracking-wider text-[clamp(0.68rem,0.88vw,1rem)]"
          :class="period === 'previous' ? 'border-lime-400 bg-lime-400/15 text-lime-400' : 'border-zinc-700 text-zinc-500'"
        >
          Bulan Lalu
        </span>
      </div>
    </div>

    <div v-if="loading && !payload" class="flex flex-1 items-center justify-center rounded-2xl border border-zinc-800 bg-[#141714] text-zinc-500 text-xl">
      Memuat data...
    </div>

    <!-- 1. Monthly Omset -->
    <template v-else-if="menu === 'monthly_omset'">
      <div class="rounded-2xl border border-lime-400/40 bg-[#161a14] px-[clamp(1rem,1.8vw,2rem)] py-[clamp(0.8rem,1.3vw,1.4rem)]">
        <p class="text-[clamp(0.7rem,0.9vw,1rem)] font-bold uppercase tracking-[0.18em] text-zinc-400">
          Total Omset {{ periodLabel }}
        </p>
        <p class="mt-1 font-black tabular-nums tracking-tight text-lime-400 text-[clamp(1.8rem,3.4vw,4rem)] leading-none">
          {{ formatRupiah(payload?.data?.total_omset) }}
        </p>
      </div>
      <div class="relative min-h-0 flex-1 rounded-2xl border border-zinc-800 bg-[#141714] p-[clamp(0.75rem,1.2vw,1.4rem)]">
        <Bar :data="monthlyBarData" :options="barOptions" />
      </div>
    </template>

    <!-- 2. Best Product -->
    <div v-else-if="menu === 'best_product'" class="grid min-h-0 flex-1 grid-cols-2 gap-[clamp(0.5rem,1vw,1rem)] rounded-2xl border border-zinc-800 bg-[#141714] p-[clamp(0.75rem,1.2vw,1.25rem)] overflow-hidden">
      <div
        v-for="item in (payload?.data || []).slice(0, 20)"
        :key="`${item.rank}-${item.name}`"
        class="flex items-center justify-between gap-3 rounded-xl border border-zinc-800 bg-[#191d19] px-4 py-1.5 overflow-hidden"
      >
        <div class="flex min-w-0 items-center gap-3">
          <span class="w-7 shrink-0 font-mono font-black text-lime-400 text-[clamp(0.85rem,1.1vw,1.3rem)]">
            {{ String(item.rank).padStart(2, '0') }}
          </span>
          <span class="truncate font-semibold text-zinc-100 text-[clamp(0.78rem,1.02vw,1.2rem)]">
            {{ item.name }}
          </span>
        </div>
        <span class="shrink-0 font-black tabular-nums text-lime-400 text-[clamp(0.8rem,1.05vw,1.25rem)]">
          {{ item.units }} unit
        </span>
      </div>
    </div>

    <!-- 3. Report Angkat Barang -->
    <template v-else-if="menu === 'angkat_barang'">
      <div class="grid grid-cols-2 gap-[clamp(0.6rem,1.1vw,1.2rem)]">
        <div class="rounded-2xl border border-zinc-800 bg-[#141714] px-6 py-4">
          <p class="text-[clamp(0.7rem,0.9vw,1rem)] uppercase tracking-[0.16em] text-zinc-500">Total Transaksi</p>
          <p class="font-black tabular-nums text-zinc-100 text-[clamp(1.6rem,2.6vw,3.2rem)]">
            {{ payload?.data?.total_count ?? 0 }}
          </p>
        </div>
        <div class="rounded-2xl border border-lime-400/40 bg-[#161a14] px-6 py-4">
          <p class="text-[clamp(0.7rem,0.9vw,1rem)] uppercase tracking-[0.16em] text-zinc-400">Total Nilai Angkat Barang</p>
          <p class="font-black tabular-nums text-lime-400 text-[clamp(1.6rem,2.6vw,3.2rem)]">
            {{ formatRupiah(payload?.data?.total_amount) }}
          </p>
        </div>
      </div>
      <div class="grid min-h-0 flex-1 grid-cols-2 gap-2 rounded-2xl border border-zinc-800 bg-[#141714] p-4 overflow-hidden">
        <div
          v-for="b in (payload?.data?.branches || []).slice(0, 20)"
          :key="b.branch_id"
          class="flex items-center justify-between rounded-xl border border-zinc-800 bg-[#191d19] px-4 py-1.5"
        >
          <span class="truncate font-semibold text-zinc-100 text-[clamp(0.78rem,1vw,1.15rem)]">{{ b.branch_name }}</span>
          <span class="shrink-0 font-mono font-bold tabular-nums text-lime-400 text-[clamp(0.75rem,0.95vw,1.1rem)]">
            {{ b.ab_count }}x · {{ formatRupiah(b.ab_amount) }}
          </span>
        </div>
      </div>
    </template>

    <!-- 4. Branch Summary (Rank 1..last, 2 columns compact) -->
    <div v-else-if="menu === 'branch_summary'" class="grid min-h-0 flex-1 grid-cols-2 gap-x-4 gap-y-1 rounded-2xl border border-zinc-800 bg-[#0b0d0b] p-4 overflow-hidden font-mono">
      <div
        v-for="b in (payload?.data || []).slice(0, 40)"
        :key="b.id"
        class="grid grid-cols-[2.6rem_1fr_auto_auto] items-center gap-3 rounded bg-[#141714] px-3 py-1 border border-zinc-900"
      >
        <span class="font-bold tabular-nums" :class="b.rank <= 3 ? 'text-lime-400' : 'text-zinc-500'">
          {{ String(b.rank).padStart(2, '0') }}
        </span>
        <span class="truncate font-semibold uppercase text-zinc-100 text-[clamp(0.68rem,0.85vw,1rem)]">{{ b.name }}</span>
        <span class="text-right tabular-nums text-zinc-400 text-[clamp(0.65rem,0.78vw,0.92rem)]">{{ b.unit_count }}u</span>
        <span class="text-right font-bold tabular-nums text-lime-400 text-[clamp(0.68rem,0.85vw,1rem)]">
          {{ formatRupiah(b.sales_omset) }}
        </span>
      </div>
    </div>
  </div>
</template>
