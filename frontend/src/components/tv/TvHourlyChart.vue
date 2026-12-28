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
  chartMode: { type: String, default: 'hourly' },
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
      borderColor: props.isDark ? '#d4a04a' : '#8f6218',
      backgroundColor: (ctx) => {
        const chart = ctx.chart
        const { ctx: c, chartArea } = chart
        if (!chartArea) return 'rgba(212, 160, 74, 0.14)'
        const gradient = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom)
        gradient.addColorStop(0, props.isDark ? 'rgba(212, 160, 74, 0.22)' : 'rgba(143, 98, 24, 0.18)')
        gradient.addColorStop(1, 'rgba(212, 160, 74, 0.0)')
        return gradient
      },
      borderWidth: 2.5,
      fill: true,
      tension: 0.35,
      pointRadius: 2.5,
      pointHoverRadius: 5,
      pointBackgroundColor: props.isDark ? '#d4a04a' : '#8f6218',
      pointBorderColor: props.isDark ? '#141412' : '#f6f4ef',
    },
  ],
}))

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: { duration: 650, easing: 'easeOutQuart' },
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#1a1917',
      borderColor: '#3a342c',
      borderWidth: 1,
      titleColor: '#ebe8e2',
      bodyColor: '#e0b56a',
      callbacks: {
        label: (ctx) => 'Rp ' + Math.round(ctx.parsed.y || 0).toLocaleString('id-ID'),
      },
    },
  },
  scales: {
    x: {
      grid: { color: props.isDark ? 'rgba(235,232,226,0.05)' : 'rgba(30,27,22,0.06)' },
      ticks: { color: props.isDark ? '#9c968c' : '#595247', font: { size: 12, weight: '600' }, maxRotation: 0 },
    },
    y: {
      beginAtZero: true,
      min: 0,
      grid: { color: props.isDark ? 'rgba(235,232,226,0.06)' : 'rgba(30,27,22,0.08)' },
      ticks: {
        color: props.isDark ? '#8a847a' : '#635b4f',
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
    :class="isDark ? 'border-[#292622] bg-[#141412]' : 'border-[#d6d0c4] bg-[#f6f4ef]'"
  >
    <div class="mb-1 flex shrink-0 items-center justify-between">
      <h2
        class="text-[clamp(0.68rem,1.4dvh,1.05rem)] font-bold uppercase tracking-[0.16em]"
        :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'"
      >
        {{ chartTitle }}
      </h2>
      <span
        class="h-2.5 w-2.5 rounded-full"
        :class="isDark ? 'bg-[#d4a04a]' : 'bg-[#8f6218]'"
      ></span>
    </div>
    <div class="relative min-h-0 flex-1">
      <Line :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>
