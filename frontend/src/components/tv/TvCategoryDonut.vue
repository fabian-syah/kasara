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

// Calm desaturated sage-lime & slate stops (zero harsh neon glare)
const palette = computed(() =>
  props.isDark
    ? ['#8db351', '#5f7d34', '#b4cc8a', '#3d5222', '#7a877e', '#434d46']
    : ['#4f6d24', '#6d8f38', '#364b19', '#9ab574', '#5c6960', '#96a199']
)

const chartData = computed(() => ({
  labels: props.categories.map((c) => c.label),
  datasets: [
    {
      data: props.categories.map((c) => Number(c.units || 0)),
      backgroundColor: props.categories.map((_, i) => palette.value[i % palette.value.length]),
      borderColor: props.isDark ? '#161a17' : '#f4f6f3',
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
      backgroundColor: '#1c211d',
      borderColor: '#323b34',
      borderWidth: 1,
      bodyColor: '#a3c46c',
    },
  },
}))
</script>

<template>
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border p-[clamp(0.45rem,0.95dvh,1.1rem)] transition-colors"
    :class="isDark ? 'border-[#262d28] bg-[#161a17]' : 'border-[#cbd2c8] bg-[#f4f6f3]'"
  >
    <h2
      class="mb-[clamp(0.25rem,0.6dvh,0.65rem)] shrink-0 text-[clamp(0.65rem,1.4dvh,1.05rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-[#9aa59d]' : 'text-[#4a554d]'"
    >
      Unit Terjual
    </h2>

    <div
      v-if="categories.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.75rem,1.4dvh,1.1rem)]"
      :class="isDark ? 'text-[#6f7a72]' : 'text-[#6f7a72]'"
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
              :class="isDark ? 'text-[#e8ece9]' : 'text-[#1a211c]'"
            >
              {{ totalUnits }}
            </span>
            <span
              class="mt-0.5 text-[clamp(0.55rem,1dvh,0.85rem)] font-semibold uppercase tracking-widest"
              :class="isDark ? 'text-[#87938a]' : 'text-[#556158]'"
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
            <span class="truncate font-semibold" :class="isDark ? 'text-[#d5dcd7]' : 'text-[#1a211c]'">
              {{ cat.label }}
            </span>
          </span>
          <span class="shrink-0 font-bold tabular-nums" :class="isDark ? 'text-[#a3c46c]' : 'text-[#1a211c]'">
            {{ cat.units }} <span class="font-normal" :class="isDark ? 'text-[#87938a]' : 'text-[#556158]'">unit</span>
          </span>
        </li>
      </ul>
    </div>
  </div>
</template>
