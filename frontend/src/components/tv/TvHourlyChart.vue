<script setup>
import { computed } from 'vue'
import { Line } from 'vue-chartjs'
import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  PointElement,
  LineElement,
  Filler,
  Tooltip,
} from 'chart.js'

ChartJS.register(CategoryScale, LinearScale, PointElement, LineElement, Filler, Tooltip)

const props = defineProps({
  hourly: { type: Array, default: () => [] },
  chartMode: { type: String, default: 'hourly' }, // 'hourly' | 'daily'
  isDark: { type: Boolean, default: false },
})

const chartTitle = computed(() =>
  props.chartMode === 'daily'
    ? 'Omset Per Tanggal'
    : 'Omset Per Jam (05.00 – 04.59 WIB)'
)

const chartData = computed(() => ({
  labels: props.hourly.map((h) => h.hour),
  datasets: [
    {
      label: 'Omset',
      data: props.hourly.map((h) => Number(h.sales_omset || 0)),
      borderColor: props.isDark ? '#a3e635' : '#4d7c0f',
      backgroundColor: (ctx) => {
        const chart = ctx.chart
        const { ctx: c, chartArea } = chart
        if (!chartArea) return 'rgba(163, 230, 53, 0.2)'
        const gradient = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom)
        gradient.addColorStop(0, props.isDark ? 'rgba(163, 230, 53, 0.28)' : 'rgba(132, 204, 22, 0.34)')
        gradient.addColorStop(1, 'rgba(163, 230, 53, 0.0)')
        return gradient
      },
      borderWidth: 3,
      fill: true,
      tension: 0.35,
      pointRadius: 2.5,
      pointHoverRadius: 5,
      pointBackgroundColor: props.isDark ? '#a3e635' : '#4d7c0f',
      pointBorderColor: props.isDark ? '#0e110e' : '#ffffff',
    },
  ],
}))

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: { duration: 350 },
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: props.isDark ? '#171a17' : '#18181b',
      borderColor: props.isDark ? '#3f463a' : '#27272a',
      borderWidth: 1,
      titleColor: '#e4e4e7',
      bodyColor: '#a3e635',
      callbacks: {
        label: (ctx) => 'Rp ' + Math.round(ctx.parsed.y || 0).toLocaleString('id-ID'),
      },
    },
  },
  scales: {
    x: {
      grid: { color: props.isDark ? 'rgba(255,255,255,0.04)' : 'rgba(0,0,0,0.05)' },
      ticks: { color: props.isDark ? '#a1a1aa' : '#3f3f46', font: { size: 12, weight: '700' }, maxRotation: 0 },
    },
    y: {
      beginAtZero: true,
      min: 0,
      grid: { color: props.isDark ? 'rgba(255,255,255,0.06)' : 'rgba(0,0,0,0.07)' },
      ticks: {
        color: props.isDark ? '#71717a' : '#52525b',
        font: { size: 11, weight: '600' },
        callback: (val) => {
          if (val >= 1_000_000_000) return (val / 1_000_000_000).toFixed(1) + 'M'
          if (val >= 1_000_000) return Math.round(val / 1_000_000) + 'jt'
          return val
        },
      },
    },
  },
}))
</script>

<template>
  <div
    class="flex h-full flex-col rounded-2xl border px-[clamp(0.75rem,1.2vw,1.25rem)] py-[clamp(0.5rem,0.9vw,1rem)] shadow-sm transition-colors"
    :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
  >
    <div class="mb-1 flex items-center justify-between">
      <h2
        class="text-[clamp(0.72rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.16em]"
        :class="isDark ? 'text-zinc-400' : 'text-zinc-700'"
      >
        {{ chartTitle }}
      </h2>
      <span class="h-2.5 w-2.5 rounded-full bg-lime-400"></span>
    </div>
    <div class="relative min-h-0 flex-1">
      <Line :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>
