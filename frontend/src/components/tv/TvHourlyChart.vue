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

import { getTvPalette, formatRupiah, formatAxisCurrency, getTodayWibBusinessDate } from './tvTokens'

ChartJS.register(CategoryScale, LinearScale, PointElement, LineElement, Filler, Tooltip)

const props = defineProps({
  hourly: { type: Array, default: () => [] },
  chartMode: { type: String, default: 'hourly' },
  isDark: { type: Boolean, default: true },
})

const tokens = computed(() => getTvPalette(props.isDark))

const chartTitle = computed(() =>
  props.chartMode === 'daily'
    ? 'Omset Per Tanggal'
    : 'Omset Per Jam (05.00 – 04.59 WIB)'
)

const chartData = computed(() => {
  const todayWib = getTodayWibBusinessDate()
  return {
    labels: props.hourly.map((h) => h.hour),
    datasets: [
      {
        label: 'Omset',
        data: props.hourly.map((h) => {
          // On monthly charts, keep X-axis 01..31 but do not plot future dates as 0
          if (props.chartMode === 'daily' && h.date && h.date > todayWib) {
            return null
          }
          return Number(h.sales_omset || 0)
        }),
        borderColor: tokens.value.accent,
        backgroundColor: (ctx) => {
          const chart = ctx.chart
          const { ctx: c, chartArea } = chart
          if (!chartArea) return tokens.value.accentSoftBg
          const gradient = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom)
          gradient.addColorStop(0, tokens.value.accentSoftBg)
          gradient.addColorStop(1, tokens.value.accentZeroBg)
          return gradient
        },
        borderWidth: 2.5,
        fill: true,
        spanGaps: false,
        tension: 0.35,
        pointRadius: 2.5,
        pointHoverRadius: 5,
        pointBackgroundColor: tokens.value.accent,
        pointBorderColor: tokens.value.bgCard,
      },
    ],
  }
})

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
        label: (ctx) => formatRupiah(ctx.parsed.y),
      },
    },
  },
  scales: {
    x: {
      grid: { color: tokens.value.gridLine },
      ticks: { color: tokens.value.textSecondary, font: { size: 12, weight: '600' }, maxRotation: 0 },
    },
    y: {
      beginAtZero: true,
      min: 0,
      grid: { color: tokens.value.gridLine },
      ticks: {
        color: tokens.value.textSecondary,
        font: { size: 11, weight: '600' },
        callback: (val) => formatAxisCurrency(val),
      },
    },
  },
}))
</script>

<template>
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border transition-colors"
    :class="isDark ? 'border-[#292622] bg-[#141412]' : 'border-[#d6d0c4] bg-[#f6f4ef]'"
    style="padding: calc(var(--tv-pad) * 0.75) var(--tv-pad); gap: calc(var(--tv-row-gap) * 1.4);"
  >
    <div class="flex shrink-0 items-center justify-between gap-2">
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
