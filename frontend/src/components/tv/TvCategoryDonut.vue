<script setup>
import { computed } from 'vue'
import { Doughnut } from 'vue-chartjs'
import { Chart as ChartJS, ArcElement, Tooltip } from 'chart.js'

ChartJS.register(ArcElement, Tooltip)

const props = defineProps({
  categories: { type: Array, default: () => [] },
  totalUnits: { type: Number, default: 0 },
  isDark: { type: Boolean, default: false },
})

const palette = computed(() =>
  props.isDark
    ? ['#a3e635', '#65a30d', '#d9f99d', '#3f6212', '#71717a', '#3f3f46']
    : ['#65a30d', '#84cc16', '#3f6212', '#a3e635', '#52525b', '#a1a1aa']
)

const chartData = computed(() => ({
  labels: props.categories.map((c) => c.label),
  datasets: [
    {
      data: props.categories.map((c) => Number(c.units || 0)),
      backgroundColor: props.categories.map((_, i) => palette.value[i % palette.value.length]),
      borderColor: props.isDark ? '#141714' : '#ffffff',
      borderWidth: 3,
      hoverOffset: 4,
    },
  ],
}))

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  cutout: '66%',
  plugins: {
    legend: { display: false },
    tooltip: {
      backgroundColor: '#18181b',
      borderColor: '#3f3f46',
      borderWidth: 1,
      bodyColor: '#a3e635',
    },
  },
}))
</script>

<template>
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border p-[clamp(0.45rem,0.95dvh,1.1rem)] shadow-sm transition-colors"
    :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
  >
    <h2
      class="mb-[clamp(0.25rem,0.6dvh,0.65rem)] shrink-0 text-[clamp(0.65rem,1.4dvh,1.1rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-zinc-400' : 'text-zinc-700'"
    >
      Unit Terjual
    </h2>

    <div
      v-if="categories.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.75rem,1.4dvh,1.1rem)]"
      :class="isDark ? 'text-zinc-600' : 'text-zinc-400'"
    >
      Belum ada data unit
    </div>

    <div v-else class="grid min-h-0 flex-1 grid-cols-[minmax(0,44%)_minmax(0,1fr)] items-center gap-[clamp(0.5rem,1vw,1.2rem)] overflow-hidden">
      <div class="relative h-full max-h-full w-full min-h-0 flex items-center justify-center">
        <div class="relative aspect-square h-[92%] max-h-full max-w-full">
          <Doughnut :data="chartData" :options="chartOptions" />
          <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
            <span
              class="font-black tabular-nums leading-none text-[clamp(1rem,3dvh,2.4rem)]"
              :class="isDark ? 'text-zinc-100' : 'text-zinc-950'"
            >
              {{ totalUnits }}
            </span>
            <span
              class="mt-0.5 text-[clamp(0.55rem,1dvh,0.85rem)] font-semibold uppercase tracking-widest"
              :class="isDark ? 'text-zinc-500' : 'text-zinc-600'"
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
            <span class="truncate font-semibold" :class="isDark ? 'text-zinc-200' : 'text-zinc-900'">
              {{ cat.label }}
            </span>
          </span>
          <span class="shrink-0 font-bold tabular-nums" :class="isDark ? 'text-lime-400' : 'text-zinc-950'">
            {{ cat.units }} <span class="font-normal" :class="isDark ? 'text-zinc-500' : 'text-zinc-600'">unit</span>
          </span>
        </li>
      </ul>
    </div>
  </div>
</template>
