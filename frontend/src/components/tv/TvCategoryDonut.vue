<script setup>
import { computed } from 'vue'
import { Doughnut } from 'vue-chartjs'
import { Chart as ChartJS, ArcElement, Tooltip } from 'chart.js'

ChartJS.register(ArcElement, Tooltip)

const props = defineProps({
  categories: {
    type: Array,
    default: () => [],
  },
  totalUnits: {
    type: Number,
    default: 0,
  },
})

// Single charcoal + lime palette with distinct luminance stops
const palette = ['#a3e635', '#65a30d', '#d9f99d', '#3f6212', '#71717a', '#3f3f46']

const chartData = computed(() => ({
  labels: props.categories.map((c) => c.label),
  datasets: [
    {
      data: props.categories.map((c) => Number(c.units || 0)),
      backgroundColor: props.categories.map((_, i) => palette[i % palette.length]),
      borderColor: '#141714',
      borderWidth: 3,
      hoverOffset: 4,
    },
  ],
}))

const chartOptions = {
  responsive: true,
  maintainAspectRatio: false,
  cutout: '66%',
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#171a17',
      borderColor: '#3f463a',
      borderWidth: 1,
      bodyColor: '#a3e635',
    },
  },
}
</script>

<template>
  <div class="flex h-full flex-col rounded-2xl border border-zinc-800 bg-[#141714] p-[clamp(0.65rem,1.1vw,1.15rem)]">
    <h2 class="mb-2 text-[clamp(0.72rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.16em] text-zinc-400">
      Unit Terjual
    </h2>

    <div v-if="categories.length === 0" class="flex flex-1 items-center justify-center text-zinc-600 text-[clamp(0.8rem,1vw,1.1rem)]">
      Belum ada data unit
    </div>

    <div v-else class="grid min-h-0 flex-1 grid-cols-[44%_1fr] items-center gap-[clamp(0.6rem,1.1vw,1.25rem)]">
      <div class="relative aspect-square max-h-full w-full justify-self-center">
        <Doughnut :data="chartData" :options="chartOptions" />
        <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
          <span class="font-black tabular-nums leading-none text-zinc-100 text-[clamp(1.25rem,2vw,2.6rem)]">
            {{ totalUnits }}
          </span>
          <span class="mt-0.5 text-[clamp(0.6rem,0.75vw,0.9rem)] font-semibold uppercase tracking-widest text-zinc-500">
            unit
          </span>
        </div>
      </div>

      <ul class="flex flex-col justify-center gap-[clamp(0.28rem,0.55vw,0.65rem)] overflow-hidden">
        <li
          v-for="(cat, i) in categories"
          :key="cat.label"
          class="flex items-center justify-between gap-2 text-[clamp(0.72rem,1vw,1.15rem)]"
        >
          <span class="flex min-w-0 items-center gap-2">
            <span
              class="h-2.5 w-2.5 shrink-0 rounded-full"
              :style="{ backgroundColor: palette[i % palette.length] }"
            ></span>
            <span class="truncate font-semibold text-zinc-200">{{ cat.label }}</span>
          </span>
          <span class="shrink-0 font-bold tabular-nums text-lime-400">
            {{ cat.units }} <span class="font-normal text-zinc-500">unit</span>
          </span>
        </li>
      </ul>
    </div>
  </div>
</template>
