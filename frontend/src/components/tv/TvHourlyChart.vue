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
  isDark: { type: Boolean, default: true },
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
      borderColor: props.isDark ? '#8db351' : '#4f6d24',
      backgroundColor: (ctx) => {
        const chart = ctx.chart
        const { ctx: c, chartArea } = chart
        if (!chartArea) return 'rgba(141, 179, 81, 0.14)'
        const gradient = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom)
        gradient.addColorStop(0, props.isDark ? 'rgba(141, 179, 81, 0.22)' : 'rgba(79, 109, 36, 0.20)')
        gradient.addColorStop(1, 'rgba(141, 179, 81, 0.0)')
        return gradient
      },
      borderWidth: 2.5,
      fill: true,
      tension: 0.35,
      pointRadius: 2.5,
      pointHoverRadius: 5,
      pointBackgroundColor: props.isDark ? '#8db351' : '#4f6d24',
      pointBorderColor: props.isDark ? '#161a17' : '#f4f6f3',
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
      backgroundColor: props.isDark ? '#1c211d' : '#1a211c',
      borderColor: props.isDark ? '#323b34' : '#323b34',
      borderWidth: 1,
      titleColor: '#e8ece9',
      bodyColor: '#a3c46c',
      callbacks: {
        label: (ctx) => 'Rp ' + Math.round(ctx.parsed.y || 0).toLocaleString('id-ID'),
      },
    },
  },
  scales: {
    x: {
      grid: { color: props.isDark ? 'rgba(232,236,233,0.05)' : 'rgba(26,33,28,0.06)' },
      ticks: { color: props.isDark ? '#9aa59d' : '#4a554d', font: { size: 12, weight: '600' }, maxRotation: 0 },
    },
    y: {
      beginAtZero: true,
      min: 0,
      grid: { color: props.isDark ? 'rgba(232,236,233,0.06)' : 'rgba(26,33,28,0.08)' },
      ticks: {
        color: props.isDark ? '#87938a' : '#556158',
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
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border px-[clamp(0.75rem,1.2vw,1.25rem)] py-[clamp(0.45rem,0.85dvh,0.95rem)] transition-colors"
    :class="isDark ? 'border-[#262d28] bg-[#161a17]' : 'border-[#cbd2c8] bg-[#f4f6f3]'"
  >
    <div class="mb-1 flex shrink-0 items-center justify-between">
      <h2
        class="text-[clamp(0.68rem,1.4dvh,1.05rem)] font-bold uppercase tracking-[0.16em]"
        :class="isDark ? 'text-[#9aa59d]' : 'text-[#4a554d]'"
      >
        {{ chartTitle }}
      </h2>
      <span
        class="h-2.5 w-2.5 rounded-full"
        :class="isDark ? 'bg-[#8db351]' : 'bg-[#4f6d24]'"
      ></span>
    </div>
    <div class="relative min-h-0 flex-1">
      <Line :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>
