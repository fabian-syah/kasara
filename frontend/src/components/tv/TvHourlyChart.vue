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
  hourly: {
    type: Array,
    default: () => [],
  },
})

const chartData = computed(() => ({
  labels: props.hourly.map((h) => h.hour),
  datasets: [
    {
      label: 'Omset',
      data: props.hourly.map((h) => Number(h.sales_omset || 0)),
      borderColor: '#a3e635',
      backgroundColor: (ctx) => {
        const chart = ctx.chart
        const { ctx: c, chartArea } = chart
        if (!chartArea) return 'rgba(163, 230, 53, 0.14)'
        const gradient = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom)
        gradient.addColorStop(0, 'rgba(163, 230, 53, 0.28)')
        gradient.addColorStop(1, 'rgba(163, 230, 53, 0.0)')
        return gradient
      },
      borderWidth: 3,
      fill: true,
      tension: 0.35,
      pointRadius: 2.5,
      pointHoverRadius: 5,
      pointBackgroundColor: '#a3e635',
      pointBorderColor: '#0e110e',
    },
  ],
}))

const chartOptions = {
  responsive: true,
  maintainAspectRatio: false,
  animation: { duration: 400 },
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#171a17',
      borderColor: '#3f463a',
      borderWidth: 1,
      titleColor: '#d4d4d8',
      bodyColor: '#a3e635',
      callbacks: {
        label: (ctx) => 'Rp ' + Math.round(ctx.parsed.y || 0).toLocaleString('id-ID'),
      },
    },
  },
  scales: {
    x: {
      grid: { color: 'rgba(255,255,255,0.04)' },
      ticks: { color: '#a1a1aa', font: { size: 12, weight: '600' }, maxRotation: 0 },
    },
    y: {
      grid: { color: 'rgba(255,255,255,0.06)' },
      ticks: {
        color: '#71717a',
        font: { size: 11 },
        callback: (val) => {
          if (val >= 1_000_000_000) return (val / 1_000_000_000).toFixed(1) + 'M'
          if (val >= 1_000_000) return Math.round(val / 1_000_000) + 'jt'
          return val
        },
      },
    },
  },
}
</script>

<template>
  <div class="flex h-full flex-col rounded-2xl border border-zinc-800 bg-[#141714] px-[clamp(0.75rem,1.2vw,1.25rem)] py-[clamp(0.5rem,0.9vw,1rem)]">
    <div class="mb-1 flex items-center justify-between">
      <h2 class="text-[clamp(0.72rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.16em] text-zinc-400">
        Omset Per Jam (05.00 – 04.59 WIB)
      </h2>
      <span class="h-2 w-2 rounded-full bg-lime-400"></span>
    </div>
    <div class="relative min-h-0 flex-1">
      <Line :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>
