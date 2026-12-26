<script setup>
const props = defineProps({
  podium: { type: Array, default: () => [] },
  isDark: { type: Boolean, default: false },
})

const formatRupiah = (val) => 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')

const slotMeta = (index) => {
  // Exact sketch order: 2 (left) — 1 (center, tallest) — 3 (right)
  if (index === 1) {
    return {
      rank: 1,
      heightClass: 'h-full',
      accentClass: props.isDark
        ? 'border-lime-400/70 bg-[#1a1f18]'
        : 'border-lime-500 bg-lime-100/85',
      badgeClass: 'bg-lime-400 text-[#0d0f0d]',
      numberClass: props.isDark ? 'text-lime-400' : 'text-zinc-950',
    }
  }
  if (index === 0) {
    return {
      rank: 2,
      heightClass: 'h-[91%]',
      accentClass: props.isDark
        ? 'border-zinc-700 bg-[#161816]'
        : 'border-zinc-300 bg-white',
      badgeClass: props.isDark ? 'bg-zinc-200 text-zinc-900' : 'bg-zinc-900 text-white',
      numberClass: props.isDark ? 'text-zinc-200' : 'text-zinc-900',
    }
  }
  return {
    rank: 3,
    heightClass: 'h-[85%]',
    accentClass: props.isDark
      ? 'border-zinc-800 bg-[#141614]'
      : 'border-zinc-300 bg-white',
    badgeClass: props.isDark ? 'bg-zinc-600 text-zinc-100' : 'bg-zinc-700 text-white',
    numberClass: props.isDark ? 'text-zinc-300' : 'text-zinc-800',
  }
}
</script>

<template>
  <div class="grid h-full min-h-0 grid-cols-3 items-end gap-[clamp(0.45rem,1vw,1.1rem)] overflow-hidden">
    <div
      v-for="(item, idx) in (podium.length === 3 ? podium : [podium[1], podium[0], podium[2]])"
      :key="item?.id ?? idx"
      class="relative flex min-h-0 flex-col justify-between gap-0.5 overflow-hidden rounded-2xl border px-[clamp(0.55rem,1vw,1.15rem)] py-[clamp(0.32rem,0.7dvh,0.85rem)] shadow-sm transition-colors"
      :class="[slotMeta(idx).heightClass, slotMeta(idx).accentClass]"
    >
      <!-- Watermark rank number (Diana Larussa style) -->
      <span
        class="pointer-events-none select-none absolute -right-1 -top-2 font-black leading-none"
        :class="isDark ? 'opacity-[0.08] text-white' : 'opacity-[0.06] text-zinc-900'"
        style="font-size: clamp(3.5rem, 9dvh, 8.5rem);"
      >
        {{ slotMeta(idx).rank }}
      </span>

      <!-- Top row: badge aligned cleanly with TOP label -->
      <div class="relative flex shrink-0 items-center justify-between gap-2">
        <span
          class="inline-flex h-[clamp(1.25rem,3dvh,2.4rem)] w-[clamp(1.25rem,3dvh,2.4rem)] items-center justify-center rounded-lg font-black leading-none text-[clamp(0.75rem,1.8dvh,1.4rem)]"
          :class="slotMeta(idx).badgeClass"
        >
          {{ item?.rank ?? slotMeta(idx).rank }}
        </span>
        <span
          class="text-[clamp(0.58rem,1.3dvh,0.95rem)] font-bold uppercase tracking-[0.15em] leading-none"
          :class="isDark ? 'text-zinc-500' : 'text-zinc-600'"
        >
          TOP {{ item?.rank ?? slotMeta(idx).rank }}
        </span>
      </div>

      <!-- Bottom block: branch name + full nominal scaled strictly by viewport height -->
      <div class="relative flex min-w-0 flex-col justify-end leading-tight">
        <p
          class="truncate font-bold uppercase tracking-wide text-[clamp(0.72rem,1.65dvh,1.4rem)]"
          :class="isDark ? 'text-zinc-100' : 'text-zinc-900'"
        >
          {{ item?.name || '—' }}
        </p>
        <p
          class="whitespace-nowrap font-black tabular-nums tracking-tight text-[clamp(0.82rem,2.35dvh,1.95rem)] leading-tight"
          :class="slotMeta(idx).numberClass"
        >
          {{ item ? formatRupiah(item.sales_omset) : 'Rp 0' }}
        </p>
      </div>
    </div>
  </div>
</template>
