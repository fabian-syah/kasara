<script setup>
import { computed } from 'vue'
import { Doughnut } from 'vue-chartjs'
import { Chart as ChartJS, ArcElement, Tooltip } from 'chart.js'

ChartJS.register(ArcElement, Tooltip)

const props = defineProps({
  categories: { type: Array, default: () => [] },
  totalUnits: { type: Number, default: 0 },
  isDark: { type: Boolean, default: true },
})

// Warm amber & neutral stone stops (calm, high legibility, zero neon)
const palette = computed(() =>
  props.isDark
    ? ['#d4a04a', '#a67a32', '#e6c583', '#6e5022', '#8a847a', '#4a453e']
    : ['#8f6218', '#b88435', '#5e3f0f', '#c9a96e', '#6d6558', '#a39b8e']
)

const chartData = computed(() => ({
  labels: props.categories.map((c) => c.label),
  datasets: [
    {
      data: props.categories.map((c) => Number(c.units || 0)),
      backgroundColor: props.categories.map((_, i) => palette.value[i % palette.value.length]),
      borderColor: props.isDark ? '#141412' : '#f6f4ef',
      borderWidth: 3,
      hoverOffset: 4,
    },
  ],
}))

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  cutout: '66%',
  animation: { animateRotate: true, animateScale: true, duration: 700, easing: 'easeOutCubic' },
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#1a1917',
      borderColor: '#3a342c',
      borderWidth: 1,
      bodyColor: '#e0b56a',
    },
  },
}))
</script>

<template>
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border transition-colors"
    :class="isDark ? 'border-[#292622] bg-[#141412]' : 'border-[#d6d0c4] bg-[#f6f4ef]'"
    style="padding: calc(var(--tv-pad) * 0.85) var(--tv-pad); gap: calc(var(--tv-row-gap) * 1.8);"
  >
    <h2
      class="shrink-0 text-[clamp(0.65rem,1.4dvh,1.05rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'"
    >
      Unit Terjual
    </h2>

    <div
      v-if="categories.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.75rem,1.4dvh,1.1rem)]"
      :class="isDark ? 'text-[#6d6860]' : 'text-[#736b5e]'"
    >
      Belum ada data unit
    </div>

    <div v-else class="grid min-h-0 flex-1 grid-cols-[minmax(0,44%)_minmax(0,1fr)] items-center gap-[clamp(0.5rem,1vw,1.2rem)] overflow-hidden">
      <div class="relative flex h-full max-h-full min-h-0 w-full items-center justify-center">
        <div class="relative aspect-square h-[92%] max-h-full max-w-full">
          <Doughnut :data="chartData" :options="chartOptions" />
          <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
            <span
              class="font-black tabular-nums leading-none text-[clamp(1rem,3dvh,2.4rem)]"
              :class="isDark ? 'text-[#ebe8e2]' : 'text-[#1e1b16]'"
            >
              {{ totalUnits }}
            </span>
            <span
              class="mt-0.5 text-[clamp(0.55rem,1dvh,0.85rem)] font-semibold uppercase tracking-widest"
              :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'"
            >
              unit
            </span>
          </div>
        </div>
      </div>

      <ul class="flex min-h-0 flex-col justify-center gap-[clamp(0.18rem,0.55dvh,0.6rem)] overflow-hidden">
        <li
          v-for="(cat, i) in categories"
          :key="cat.label"
          class="flex items-center justify-between gap-2 text-[clamp(0.65rem,1.42dvh,1.12rem)] leading-tight"
        >
          <span class="flex min-w-0 items-center gap-2">
            <span
              class="h-2.5 w-2.5 shrink-0 rounded-full"
              :style="{ backgroundColor: palette[i % palette.length] }"
            ></span>
            <span class="truncate font-semibold" :class="isDark ? 'text-[#dbd6cc]' : 'text-[#1e1b16]'">
              {{ cat.label }}
            </span>
          </span>
          <span class="shrink-0 font-bold tabular-nums" :class="isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]'">
            {{ cat.units }} <span class="font-normal" :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'">unit</span>
          </span>
        </li>
      </ul>
    </div>
  </div>
</template>
