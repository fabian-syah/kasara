<script setup>
defineProps({
  podium: {
    type: Array,
    default: () => [],
  },
})

const formatRupiah = (val) => {
  const num = Number(val || 0)
  return 'Rp ' + Math.round(num).toLocaleString('id-ID')
}

const slotMeta = (index) => {
  // Exact sketch order: 2 (left) — 1 (center, tallest) — 3 (right)
  if (index === 1) {
    return {
      rank: 1,
      heightClass: 'h-full',
      accentClass: 'border-lime-400/70 bg-[#1a1f18]',
      badgeClass: 'bg-lime-400 text-[#0d0f0d]',
      numberClass: 'text-lime-400',
    }
  }
  if (index === 0) {
    return {
      rank: 2,
      heightClass: 'h-[86%]',
      accentClass: 'border-zinc-700 bg-[#161816]',
      badgeClass: 'bg-zinc-200 text-zinc-900',
      numberClass: 'text-zinc-300',
    }
  }
  return {
    rank: 3,
    heightClass: 'h-[78%]',
    accentClass: 'border-zinc-800 bg-[#141614]',
    badgeClass: 'bg-zinc-600 text-zinc-100',
    numberClass: 'text-zinc-400',
  }
}
</script>

<template>
  <div class="grid grid-cols-3 items-end gap-[clamp(0.5rem,1.2vw,1.25rem)] h-full">
    <div
      v-for="(item, idx) in (podium.length === 3 ? podium : [podium[1], podium[0], podium[2]])"
      :key="item?.id ?? idx"
      class="relative flex flex-col justify-between rounded-2xl border p-[clamp(0.6rem,1.1vw,1.2rem)] overflow-hidden transition-all"
      :class="[slotMeta(idx).heightClass, slotMeta(idx).accentClass]"
    >
      <!-- Watermark rank number (Diana Larussa style) -->
      <span
        class="pointer-events-none select-none absolute -right-1 -top-3 font-black leading-none opacity-[0.08]"
        style="font-size: clamp(4.5rem, 8vw, 9rem);"
      >
        {{ slotMeta(idx).rank }}
      </span>

      <div class="relative flex items-center justify-between gap-2">
        <span
          class="inline-flex h-[clamp(1.6rem,2.4vw,2.6rem)] w-[clamp(1.6rem,2.4vw,2.6rem)] items-center justify-center rounded-xl font-black text-[clamp(0.9rem,1.4vw,1.5rem)]"
          :class="slotMeta(idx).badgeClass"
        >
          {{ item?.rank ?? slotMeta(idx).rank }}
        </span>
        <span class="text-[clamp(0.65rem,0.9vw,1rem)] font-semibold uppercase tracking-[0.16em] text-zinc-500">
          TOP {{ item?.rank ?? slotMeta(idx).rank }}
        </span>
      </div>

      <div class="relative mt-auto min-w-0">
        <p class="truncate font-bold uppercase tracking-wide text-zinc-100 text-[clamp(0.85rem,1.3vw,1.5rem)]">
          {{ item?.name || '—' }}
        </p>
        <p
          class="mt-0.5 font-black tabular-nums tracking-tight text-[clamp(1rem,1.65vw,2.1rem)] leading-tight"
          :class="slotMeta(idx).numberClass"
        >
          {{ item ? formatRupiah(item.sales_omset) : 'Rp 0' }}
        </p>
      </div>
    </div>
  </div>
</template>
