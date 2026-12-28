<script setup>
defineProps({
  items: { type: Array, default: () => [] },
  isDark: { type: Boolean, default: true },
})

const cleanLabel = (name) =>
  String(name || '')
    .replace(/\u2122|™/g, '')
    .replace(/\biphone\b/gi, 'iPhone')
    .replace(/\s{2,}/g, ' ')
    .trim()
</script>

<template>
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border p-[clamp(0.45rem,0.95dvh,1.1rem)] transition-colors"
    :class="isDark ? 'border-[#292622] bg-[#141412]' : 'border-[#d6d0c4] bg-[#f6f4ef]'"
  >
    <h2
      class="mb-[clamp(0.25rem,0.6dvh,0.65rem)] shrink-0 text-[clamp(0.65rem,1.4dvh,1.05rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'"
    >
      Best Seller
    </h2>

    <div
      v-if="items.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.75rem,1.4dvh,1.1rem)]"
      :class="isDark ? 'text-[#6d6860]' : 'text-[#736b5e]'"
    >
      Belum ada data produk
    </div>

    <ul v-else class="grid min-h-0 flex-1 grid-rows-5 gap-[clamp(0.2rem,0.45dvh,0.45rem)] overflow-hidden">
      <li
        v-for="(item, idx) in items.slice(0, 5)"
        :key="item.name"
        class="best-row-in flex min-h-0 items-center justify-between gap-2 overflow-hidden rounded-xl border px-[clamp(0.5rem,0.85vw,1rem)]"
        :style="{ animationDelay: `${idx * 55}ms` }"
        :class="isDark
          ? (idx === 0 ? 'border-[#6b532b] bg-[#1c1812]' : 'border-[#26231f] bg-[#1a1917]')
          : (idx === 0 ? 'border-[#c4a163] bg-[#efe3c8]' : 'border-[#dad4c9] bg-[#edeae3]')"
      >
        <div class="flex min-w-0 items-center gap-[clamp(0.4rem,0.7vw,0.85rem)]">
          <span
            class="w-5 shrink-0 text-center font-black tabular-nums text-[clamp(0.7rem,1.5dvh,1.25rem)]"
            :class="idx === 0
              ? (isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]')
              : (isDark ? 'text-[#7d776d]' : 'text-[#635b4f]')"
          >
            {{ idx + 1 }}
          </span>
          <span
            class="truncate font-semibold text-[clamp(0.66rem,1.42dvh,1.15rem)]"
            :class="isDark ? 'text-[#ebe8e2]' : 'text-[#1e1b16]'"
          >
            {{ cleanLabel(item.name) }}
          </span>
        </div>
        <span
          class="shrink-0 font-black tabular-nums text-[clamp(0.68rem,1.45dvh,1.2rem)]"
          :class="isDark ? 'text-[#e0b56a]' : 'text-[#1e1b16]'"
        >
          {{ item.units }} <span class="text-[0.8em] font-medium" :class="isDark ? 'text-[#9c968c]' : 'text-[#595247]'">unit</span>
        </span>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.best-row-in {
  animation: best-slide 0.36s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes best-slide {
  0% {
    transform: translateX(-14px);
    opacity: 0;
  }
  100% {
    transform: translateX(0);
    opacity: 1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .best-row-in {
    animation: none !important;
  }
}
</style>
