<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'

const props = defineProps({
  ranking: { type: Array, default: () => [] },
  pageSize: { type: Number, default: 20 },
  isDark: { type: Boolean, default: false },
})

const currentPage = ref(0)
const isFlipping = ref(false)
let rotateTimer = null

const totalPages = computed(() => Math.max(1, Math.ceil(props.ranking.length / props.pageSize)))

const visibleRows = computed(() => {
  const start = currentPage.value * props.pageSize
  const slice = props.ranking.slice(start, start + props.pageSize)
  while (slice.length < props.pageSize) {
    slice.push(null)
  }
  return slice
})

const formatCompact = (val) => Math.round(Number(val || 0)).toLocaleString('id-ID')

const nextPage = () => {
  if (totalPages.value <= 1) return
  isFlipping.value = true
  setTimeout(() => {
    currentPage.value = (currentPage.value + 1) % totalPages.value
  }, 180)
  setTimeout(() => {
    isFlipping.value = false
  }, 420)
}

watch(totalPages, (pages) => {
  if (currentPage.value >= pages) currentPage.value = 0
})

onMounted(() => {
  rotateTimer = setInterval(nextPage, 12000)
})

onUnmounted(() => {
  if (rotateTimer) clearInterval(rotateTimer)
})
</script>

<template>
  <!-- Airport departures board (Nisa Nord): strictly 3 columns RANK | CABANG | OMSET, 20 rows no scroll -->
  <div
    class="flex h-full flex-col rounded-2xl border px-[clamp(0.6rem,0.9vw,1rem)] py-[clamp(0.5rem,0.8vw,0.9rem)] shadow-sm transition-colors"
    :class="isDark ? 'border-zinc-800 bg-[#0b0d0b]' : 'border-zinc-300 bg-white'"
  >
    <div
      class="mb-1.5 flex items-center justify-between gap-2 border-b pb-1.5"
      :class="isDark ? 'border-zinc-800' : 'border-zinc-200'"
    >
      <h2
        class="font-mono text-[clamp(0.72rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.18em]"
        :class="isDark ? 'text-zinc-200' : 'text-zinc-900'"
      >
        All Ranking Cabang
      </h2>
      <span
        class="rounded-md px-2 py-0.5 font-mono text-[clamp(0.62rem,0.78vw,0.9rem)] font-bold"
        :class="isDark ? 'bg-zinc-900 text-lime-400' : 'bg-lime-400 text-zinc-950'"
      >
        {{ currentPage + 1 }}/{{ totalPages }}
      </span>
    </div>

    <div
      class="mb-1 grid grid-cols-[2.6rem_1fr_auto] gap-2 px-1 font-mono text-[clamp(0.58rem,0.72vw,0.82rem)] uppercase tracking-[0.16em]"
      :class="isDark ? 'text-zinc-500' : 'text-zinc-600'"
    >
      <span>Rank</span>
      <span>Cabang</span>
      <span class="text-right">Omset (Rp)</span>
    </div>

    <div
      class="grid min-h-0 flex-1 grid-rows-[repeat(20,minmax(0,1fr))] gap-[2px]"
      :class="{ 'flip-page': isFlipping }"
    >
      <div
        v-for="(row, i) in visibleRows"
        :key="row ? `r-${row.id}` : `empty-${currentPage}-${i}`"
        class="grid grid-cols-[2.6rem_1fr_auto] items-center gap-2 overflow-hidden rounded border px-1.5 font-mono"
        :class="[
          isDark ? 'bg-[#141714] border-zinc-900/90' : (i % 2 === 0 ? 'bg-zinc-50 border-zinc-200/80' : 'bg-white border-zinc-200/80'),
          row && row.rank <= 3 ? (isDark ? 'border-l-2 border-l-lime-400' : 'border-l-4 border-l-lime-500 bg-lime-50') : '',
        ]"
      >
        <span
          class="font-bold tabular-nums text-[clamp(0.68rem,0.88vw,1.05rem)]"
          :class="row && row.rank <= 3
            ? (isDark ? 'text-lime-400' : 'text-zinc-950')
            : (isDark ? 'text-zinc-500' : 'text-zinc-500')"
        >
          {{ row ? String(row.rank).padStart(2, '0') : '--' }}
        </span>
        <span
          class="truncate font-semibold uppercase tracking-wide text-[clamp(0.66rem,0.85vw,1.02rem)]"
          :class="isDark ? 'text-zinc-100' : 'text-zinc-900'"
        >
          {{ row ? row.name : '' }}
        </span>
        <span
          class="text-right font-bold tabular-nums text-[clamp(0.66rem,0.85vw,1.02rem)]"
          :class="row && row.sales_omset > 0
            ? (row.rank <= 3 ? (isDark ? 'text-lime-400' : 'text-zinc-950') : (isDark ? 'text-zinc-200' : 'text-zinc-900'))
            : (isDark ? 'text-zinc-700' : 'text-zinc-300')"
        >
          {{ row ? formatCompact(row.sales_omset) : '' }}
        </span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.flip-page {
  animation: board-flip 0.42s ease-in-out;
  transform-origin: center;
}

@keyframes board-flip {
  0% {
    transform: perspective(900px) rotateX(0deg);
    opacity: 1;
  }
  45% {
    transform: perspective(900px) rotateX(-75deg);
    opacity: 0.2;
  }
  55% {
    transform: perspective(900px) rotateX(75deg);
    opacity: 0.2;
  }
  100% {
    transform: perspective(900px) rotateX(0deg);
    opacity: 1;
  }
}
</style>
