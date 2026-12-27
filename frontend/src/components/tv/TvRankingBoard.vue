<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'

const props = defineProps({
  ranking: { type: Array, default: () => [] },
  pageSize: { type: Number, default: 20 },
  isDark: { type: Boolean, default: true },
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
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border px-[clamp(0.5rem,0.85vw,1rem)] py-[clamp(0.4rem,0.75dvh,0.85rem)] transition-colors"
    :class="isDark ? 'border-[#262d28] bg-[#111512]' : 'border-[#cbd2c8] bg-[#f4f6f3]'"
  >
    <div
      class="mb-[clamp(0.2rem,0.45dvh,0.5rem)] flex shrink-0 items-center justify-between gap-2 border-b pb-[clamp(0.2rem,0.45dvh,0.5rem)]"
      :class="isDark ? 'border-[#242b26]' : 'border-[#d3d9d1]'"
    >
      <h2
        class="font-mono text-[clamp(0.66rem,1.4dvh,1.1rem)] font-bold uppercase tracking-[0.18em]"
        :class="isDark ? 'text-[#d5dcd7]' : 'text-[#1a211c]'"
      >
        All Ranking Cabang
      </h2>
      <span
        class="rounded-md px-2 py-0.5 font-mono text-[clamp(0.58rem,1.2dvh,0.9rem)] font-bold"
        :class="isDark ? 'bg-[#1f261d] text-[#a3c46c]' : 'bg-[#dfe8d2] text-[#1a211c]'"
      >
        {{ currentPage + 1 }}/{{ totalPages }}
      </span>
    </div>

    <div
      class="mb-[clamp(0.15rem,0.3dvh,0.35rem)] grid shrink-0 grid-cols-[2.8rem_1fr_auto] gap-2 px-1 font-mono text-[clamp(0.58rem,1.1dvh,0.9rem)] uppercase tracking-[0.16em]"
      :class="isDark ? 'text-[#7f8b82]' : 'text-[#556158]'"
    >
      <span>Rank</span>
      <span>Cabang</span>
      <span class="text-right">Omset (Rp)</span>
    </div>

    <div
      class="grid min-h-0 flex-1 grid-rows-[repeat(20,minmax(0,1fr))] gap-[2px] overflow-hidden"
      :class="{ 'flip-page': isFlipping }"
    >
      <div
        v-for="(row, i) in visibleRows"
        :key="row ? `r-${row.id}` : `empty-${currentPage}-${i}`"
        class="grid min-h-0 grid-cols-[2.8rem_1fr_auto] items-center gap-2 overflow-hidden rounded border px-1.5 font-mono"
        :class="[
          isDark
            ? (i % 2 === 0 ? 'bg-[#161a17] border-[#1f2621]' : 'bg-[#131714] border-[#1f2621]')
            : (i % 2 === 0 ? 'bg-[#e9ece8] border-[#d8ded6]' : 'bg-[#f4f6f3] border-[#d8ded6]'),
          row && row.rank <= 3
            ? (isDark ? 'border-l-2 border-l-[#8db351] bg-[#1a2117]' : 'border-l-4 border-l-[#4f6d24] bg-[#dfe8d2]')
            : '',
        ]"
      >
        <span
          class="font-black tabular-nums leading-none text-[clamp(0.75rem,1.85dvh,1.45rem)]"
          :class="row && row.rank <= 3
            ? (isDark ? 'text-[#a3c46c]' : 'text-[#1a211c]')
            : (isDark ? 'text-[#7f8b82]' : 'text-[#556158]')"
        >
          {{ row ? String(row.rank).padStart(2, '0') : '--' }}
        </span>
        <span
          class="truncate font-bold uppercase leading-none tracking-wide text-[clamp(0.78rem,1.9dvh,1.5rem)]"
          :class="isDark ? 'text-[#e8ece9]' : 'text-[#1a211c]'"
        >
          {{ row ? row.name : '' }}
        </span>
        <span
          class="whitespace-nowrap text-right font-black tabular-nums leading-none text-[clamp(0.78rem,1.9dvh,1.5rem)]"
          :class="row && row.sales_omset > 0
            ? (row.rank <= 3 ? (isDark ? 'text-[#a3c46c]' : 'text-[#1a211c]') : (isDark ? 'text-[#d5dcd7]' : 'text-[#1a211c]'))
            : (isDark ? 'text-[#434d46]' : 'text-[#a7b0a9]')"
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
