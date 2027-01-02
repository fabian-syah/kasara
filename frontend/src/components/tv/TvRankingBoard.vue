<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import TvFlipText from './TvFlipText.vue'

const props = defineProps({
  ranking: { type: Array, default: () => [] },
  pageSize: { type: Number, default: 20 },
  isDark: { type: Boolean, default: true },
})

const currentPage = ref(0)
const pageFlipKey = ref(0)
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
  currentPage.value = (currentPage.value + 1) % totalPages.value
  pageFlipKey.value++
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
  <!-- Solari / Airport departures board: strictly RANK | CABANG | OMSET, 20 rows, split-flap on page change -->
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border transition-colors"
    :class="isDark ? 'border-[#292622] bg-[#0f0e0c]' : 'border-[#d6d0c4] bg-[#f6f4ef]'"
    style="padding: calc(var(--tv-pad) * 0.75) var(--tv-pad); gap: var(--tv-row-gap);"
  >
    <div
      class="flex shrink-0 items-center justify-between gap-3 border-b"
      :class="isDark ? 'border-[#26231f]' : 'border-[#dad4c9]'"
      style="padding-bottom: calc(var(--tv-row-gap) * 1.6);"
    >
      <h2
        class="font-mono text-[clamp(0.66rem,1.4dvh,1.1rem)] font-bold uppercase tracking-[0.18em]"
        :class="isDark ? 'text-[#dbd6cc]' : 'text-[#1e1b16]'"
      >
        All Ranking Cabang
      </h2>
      <span
        class="rounded-md px-2.5 py-0.5 font-mono text-[clamp(0.58rem,1.2dvh,0.9rem)] font-bold"
        :class="isDark ? 'bg-[#211c14] text-[#e0b56a]' : 'bg-[#efe3c8] text-[#1e1b16]'"
      >
        {{ currentPage + 1 }}/{{ totalPages }}
      </span>
    </div>

    <div
      class="grid shrink-0 grid-cols-[2.8rem_1fr_auto] gap-3 px-2 font-mono text-[clamp(0.58rem,1.1dvh,0.9rem)] uppercase tracking-[0.16em]"
      :class="isDark ? 'text-[#8a847a]' : 'text-[#595247]'"
    >
      <span>Rank</span>
      <span>Cabang</span>
      <span class="text-right">Omset (Rp)</span>
    </div>

    <div
      :key="pageFlipKey"
      class="grid min-h-0 flex-1 grid-rows-[repeat(20,minmax(0,1fr))] overflow-hidden"
      style="gap: var(--tv-row-gap);"
    >
      <div
        v-for="(row, i) in visibleRows"
        :key="row ? `r-${pageFlipKey}-${row.id}` : `empty-${pageFlipKey}-${i}`"
        class="relative grid min-h-0 grid-cols-[2.8rem_1fr_auto] items-center gap-3 overflow-hidden rounded border px-2 font-mono"
        :class="[
          pageFlipKey > 0 ? 'solari-row-enter' : '',
          isDark
            ? (i % 2 === 0 ? 'bg-[#171614] border-[#23201c]' : 'bg-[#131210] border-[#23201c]')
            : (i % 2 === 0 ? 'bg-[#edeae3] border-[#dcd6cb]' : 'bg-[#f6f4ef] border-[#dcd6cb]'),
          row && row.rank <= 3 && row.sales_omset > 0
            ? (isDark ? 'border-l-2 border-l-[#d4a04a] bg-[#1e1a13]' : 'border-l-4 border-l-[#8f6218] bg-[#efe3c8]')
            : '',
        ]"
        :style="pageFlipKey > 0 ? { animationDelay: `${i * 22}ms` } : null"
      >
        <!-- Subtle Solari horizontal center split seam -->
        <span
          class="pointer-events-none absolute left-0 right-0 top-1/2 h-[1px]"
          :class="isDark ? 'bg-black/35' : 'bg-black/[0.04]'"
        ></span>

        <span
          class="relative font-black tabular-nums leading-none text-[clamp(0.75rem,1.85dvh,1.45rem)]"
          :class="row && row.rank <= 3 && row.sales_omset > 0
            ? (isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]')
            : (isDark ? 'text-[#8a847a]' : 'text-[#595247]')"
        >
          {{ row ? String(row.rank).padStart(2, '0') : '--' }}
        </span>
        <span
          class="relative truncate font-bold uppercase leading-none tracking-wide text-[clamp(0.78rem,1.9dvh,1.5rem)]"
          :class="isDark ? 'text-[#ebe8e2]' : 'text-[#1e1b16]'"
        >
          <TvFlipText v-if="row" :text="row.name" :animate-on-change="pageFlipKey > 0" :stagger-ms="12" />
        </span>
        <span
          class="relative whitespace-nowrap text-right font-black tabular-nums leading-none text-[clamp(0.78rem,1.9dvh,1.5rem)]"
          :class="row && row.sales_omset > 0
            ? (row.rank <= 3 ? (isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]') : (isDark ? 'text-[#dbd6cc]' : 'text-[#1e1b16]'))
            : (isDark ? 'text-[#4d4841]' : 'text-[#a39b8e]')"
        >
          <TvFlipText v-if="row" :text="formatCompact(row.sales_omset)" :animate-on-change="pageFlipKey > 0" :stagger-ms="10" />
        </span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.solari-row-enter {
  animation: row-flap-in 0.34s cubic-bezier(0.22, 1, 0.36, 1) both;
  transform-origin: center top;
}

@keyframes row-flap-in {
  0% {
    transform: perspective(700px) rotateX(-65deg);
    opacity: 0;
  }
  100% {
    transform: perspective(700px) rotateX(0deg);
    opacity: 1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .solari-row-enter {
    animation: none !important;
  }
}
</style>
