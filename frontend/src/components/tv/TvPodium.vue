<script setup>
const props = defineProps({
  podium: { type: Array, default: () => [] },
  isDark: { type: Boolean, default: true },
})

const formatRupiah = (val) => 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')

const slotMeta = (index) => {
  // Exact sketch order: 2 (left) — 1 (center, tallest) — 3 (right)
  if (index === 1) {
    return {
      rank: 1,
      heightClass: 'h-full',
      accentClass: props.isDark
        ? 'border-[#4b602f] bg-[#1b2218]'
        : 'border-[#9ab574] bg-[#dfe8d2]',
      badgeClass: props.isDark
        ? 'bg-[#8db351] text-[#0f1210]'
        : 'bg-[#4f6d24] text-[#f4f6f3]',
      numberClass: props.isDark ? 'text-[#a3c46c]' : 'text-[#1a211c]',
    }
  }
  if (index === 0) {
    return {
      rank: 2,
      heightClass: 'h-[91%]',
      accentClass: props.isDark
        ? 'border-[#2c342e] bg-[#161a17]'
        : 'border-[#cbd2c8] bg-[#f4f6f3]',
      badgeClass: props.isDark
        ? 'bg-[#cbd4cd] text-[#141815]'
        : 'bg-[#2a332c] text-[#f4f6f3]',
      numberClass: props.isDark ? 'text-[#e3e8e4]' : 'text-[#1a211c]',
    }
  }
  return {
    rank: 3,
    heightClass: 'h-[85%]',
    accentClass: props.isDark
      ? 'border-[#262d28] bg-[#141815]'
      : 'border-[#cbd2c8] bg-[#f4f6f3]',
    badgeClass: props.isDark
      ? 'bg-[#47524a] text-[#e8ece9]'
      : 'bg-[#546158] text-[#f4f6f3]',
    numberClass: props.isDark ? 'text-[#d0d7d2]' : 'text-[#242c26]',
  }
}
</script>

<template>
  <div class="grid h-full min-h-0 grid-cols-3 items-end gap-[clamp(0.45rem,1vw,1.1rem)] overflow-hidden">
    <div
      v-for="(item, idx) in (podium.length === 3 ? podium : [podium[1], podium[0], podium[2]])"
      :key="item?.id ?? idx"
      class="relative flex min-h-0 flex-col justify-between gap-0.5 overflow-hidden rounded-2xl border px-[clamp(0.55rem,1vw,1.15rem)] py-[clamp(0.32rem,0.7dvh,0.85rem)] transition-colors"
      :class="[slotMeta(idx).heightClass, slotMeta(idx).accentClass]"
    >
      <!-- Watermark rank number -->
      <span
        class="pointer-events-none select-none absolute -right-1 -top-2 font-black leading-none"
        :class="isDark ? 'opacity-[0.06] text-[#e8ece9]' : 'opacity-[0.06] text-[#1a211c]'"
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
          :class="isDark ? 'text-[#87938a]' : 'text-[#556158]'"
        >
          TOP {{ item?.rank ?? slotMeta(idx).rank }}
        </span>
      </div>

      <!-- Bottom block: branch name + full nominal -->
      <div class="relative flex min-w-0 flex-col justify-end leading-tight">
        <p
          class="truncate font-bold uppercase tracking-wide text-[clamp(0.72rem,1.65dvh,1.4rem)]"
          :class="isDark ? 'text-[#e8ece9]' : 'text-[#1a211c]'"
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
