<script setup>
import TvFlipText from './TvFlipText.vue'

const props = defineProps({
  podium: { type: Array, default: () => [] },
  isDark: { type: Boolean, default: true },
  emptyLabel: { type: String, default: 'Belum ada transaksi hari ini' },
})

const formatRupiah = (val) => 'Rp ' + Math.round(Number(val || 0)).toLocaleString('id-ID')

const slotMeta = (item, idx) => {
  const rank = item?.rank ?? (idx === 1 ? 1 : idx === 0 ? 2 : 3)
  if (rank === 1) {
    return {
      rank: 1,
      heightClass: 'h-full',
      accentClass: props.isDark
        ? 'border-[#6b532b] bg-[#1c1812]'
        : 'border-[#c4a163] bg-[#efe3c8]',
      badgeClass: props.isDark
        ? 'bg-[#d4a04a] text-[#14110c]'
        : 'bg-[#8f6218] text-[#f6f4ef]',
      numberClass: props.isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]',
    }
  }
  if (rank === 2) {
    return {
      rank: 2,
      heightClass: 'h-[92%]',
      accentClass: props.isDark
        ? 'border-[#332f29] bg-[#161513]'
        : 'border-[#d6d0c4] bg-[#f6f4ef]',
      badgeClass: props.isDark
        ? 'bg-[#d8d2c7] text-[#141311]'
        : 'bg-[#36312a] text-[#f6f4ef]',
      numberClass: props.isDark ? 'text-[#ebe8e2]' : 'text-[#1e1b16]',
    }
  }
  return {
    rank: 3,
    heightClass: 'h-[86%]',
    accentClass: props.isDark
      ? 'border-[#292622] bg-[#141311]'
      : 'border-[#d6d0c4] bg-[#f6f4ef]',
    badgeClass: props.isDark
      ? 'bg-[#4f483e] text-[#ebe8e2]'
      : 'bg-[#635b4f] text-[#f6f4ef]',
    numberClass: props.isDark ? 'text-[#d8d2c7]' : 'text-[#2b2620]',
  }
}
</script>

<template>
  <!-- Empty state: never show random 0-revenue branches -->
  <div
    v-if="!podium || podium.length === 0"
    class="flex h-full min-h-0 flex-col items-center justify-center rounded-2xl border px-6 text-center transition-colors"
    :class="isDark ? 'border-[#292622] bg-[#141412] text-[#9c968c]' : 'border-[#d6d0c4] bg-[#f6f4ef] text-[#595247]'"
  >
    <p class="text-[clamp(0.85rem,1.9dvh,1.45rem)] font-bold uppercase tracking-[0.14em]">
      {{ emptyLabel }}
    </p>
  </div>

  <!-- Balanced 2 — 1 — 3 Podium -->
  <div v-else class="grid h-full min-h-0 grid-cols-3 items-end overflow-hidden" style="gap: var(--tv-gap);">
    <div
      v-for="(item, idx) in podium"
      :key="item.id"
      class="podium-rise relative flex min-h-0 flex-col justify-between gap-[clamp(0.2rem,0.6dvh,0.55rem)] overflow-hidden rounded-2xl border transition-colors"
      :class="[slotMeta(item, idx).heightClass, slotMeta(item, idx).accentClass]"
      :style="{
        padding: 'calc(var(--tv-pad) * 0.7) var(--tv-pad)',
        animationDelay: `${slotMeta(item, idx).rank === 1 ? 120 : slotMeta(item, idx).rank === 2 ? 200 : 280}ms`,
      }"
    >
      <!-- Subtle watermark numeral -->
      <span
        class="pointer-events-none select-none absolute right-2 top-1 font-black leading-none"
        :class="isDark ? 'opacity-[0.06] text-[#ebe8e2]' : 'opacity-[0.06] text-[#1e1b16]'"
        style="font-size: clamp(3rem, 8dvh, 7.5rem);"
      >
        {{ slotMeta(item, idx).rank }}
      </span>

      <!-- Top row: badge + TOP label with generous edge spacing -->
      <div class="relative flex shrink-0 items-center justify-between gap-2">
        <span
          class="inline-flex h-[clamp(1.35rem,3.2dvh,2.5rem)] w-[clamp(1.35rem,3.2dvh,2.5rem)] items-center justify-center rounded-lg font-black leading-none text-[clamp(0.78rem,1.8dvh,1.4rem)]"
          :class="slotMeta(item, idx).badgeClass"
        >
          {{ slotMeta(item, idx).rank }}
        </span>
        <span
          class="text-[clamp(0.6rem,1.3dvh,0.95rem)] font-bold uppercase tracking-[0.16em] leading-none"
          :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'"
        >
          TOP {{ slotMeta(item, idx).rank }}
        </span>
      </div>

      <!-- Center branch name (balances card height evenly) -->
      <p
        class="relative my-auto truncate font-bold uppercase tracking-wide text-[clamp(0.78rem,1.85dvh,1.55rem)] leading-tight"
        :class="isDark ? 'text-[#ebe8e2]' : 'text-[#1e1b16]'"
      >
        {{ item.name }}
      </p>

      <!-- Bottom nominal with flip animation on value change -->
      <p
        class="relative whitespace-nowrap font-black tabular-nums tracking-tight text-[clamp(0.86rem,2.45dvh,2.05rem)] leading-none"
        :class="slotMeta(item, idx).numberClass"
      >
        <TvFlipText :text="formatRupiah(item.sales_omset)" :stagger-ms="14" />
      </p>
    </div>
  </div>
</template>

<style scoped>
.podium-rise {
  animation: podium-in 0.48s cubic-bezier(0.22, 1, 0.36, 1) both;
  transform-origin: center bottom;
}

@keyframes podium-in {
  0% {
    transform: translateY(18px) scale(0.96);
    opacity: 0;
  }
  100% {
    transform: translateY(0) scale(1);
    opacity: 1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .podium-rise {
    animation: none !important;
  }
}
</style>
