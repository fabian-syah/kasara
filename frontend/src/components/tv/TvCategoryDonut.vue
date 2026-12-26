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
    class="flex h-full flex-col rounded-2xl border p-[clamp(0.65rem,1.1vw,1.15rem)] shadow-sm transition-colors"
    :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
  >
    <h2
      class="mb-2 text-[clamp(0.72rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-zinc-400' : 'text-zinc-700'"
    >
      Unit Terjual
    </h2>

    <div
      v-if="categories.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.8rem,1vw,1.1rem)]"
      :class="isDark ? 'text-zinc-600' : 'text-zinc-400'"
    >
      Belum ada data unit
    </div>

    <div v-else class="grid min-h-0 flex-1 grid-cols-[44%_1fr] items-center gap-[clamp(0.6rem,1.1vw,1.25rem)]">
      <div class="relative aspect-square max-h-full w-full justify-self-center">
        <Doughnut :data="chartData" :options="chartOptions" />
        <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
          <span
            class="font-black tabular-nums leading-none text-[clamp(1.25rem,2vw,2.6rem)]"
            :class="isDark ? 'text-zinc-100' : 'text-zinc-950'"
          >
            {{ totalUnits }}
          </span>
          <span
            class="mt-0.5 text-[clamp(0.6rem,0.75vw,0.9rem)] font-semibold uppercase tracking-widest"
            :class="isDark ? 'text-zinc-500' : 'text-zinc-600'"
          >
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
              class="h-3 w-3 shrink-0 rounded-full"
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
