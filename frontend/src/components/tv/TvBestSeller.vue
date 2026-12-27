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
    :class="isDark ? 'border-[#262d28] bg-[#161a17]' : 'border-[#cbd2c8] bg-[#f4f6f3]'"
  >
    <h2
      class="mb-[clamp(0.25rem,0.6dvh,0.65rem)] shrink-0 text-[clamp(0.65rem,1.4dvh,1.05rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-[#9aa59d]' : 'text-[#4a554d]'"
    >
      Best Seller
    </h2>

    <div
      v-if="items.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.75rem,1.4dvh,1.1rem)]"
      :class="isDark ? 'text-[#6f7a72]' : 'text-[#6f7a72]'"
    >
      Belum ada data produk
    </div>

    <ul v-else class="grid min-h-0 flex-1 grid-rows-5 gap-[clamp(0.2rem,0.45dvh,0.45rem)] overflow-hidden">
      <li
        v-for="(item, idx) in items.slice(0, 5)"
        :key="item.name"
        class="flex min-h-0 items-center justify-between gap-2 overflow-hidden rounded-xl border px-[clamp(0.5rem,0.85vw,1rem)]"
        :class="isDark
          ? (idx === 0 ? 'border-[#4b602f] bg-[#1b2218]' : 'border-[#242b26] bg-[#1c211d]')
          : (idx === 0 ? 'border-[#9ab574] bg-[#dfe8d2]' : 'border-[#d3d9d1] bg-[#e9ece8]')"
      >
        <div class="flex min-w-0 items-center gap-[clamp(0.4rem,0.7vw,0.85rem)]">
          <span
            class="w-5 shrink-0 text-center font-black tabular-nums text-[clamp(0.7rem,1.5dvh,1.25rem)]"
            :class="idx === 0
              ? (isDark ? 'text-[#a3c46c]' : 'text-[#1a211c]')
              : (isDark ? 'text-[#6f7a72]' : 'text-[#556158]')"
          >
            {{ idx + 1 }}
          </span>
          <span
            class="truncate font-semibold text-[clamp(0.66rem,1.42dvh,1.15rem)]"
            :class="isDark ? 'text-[#e8ece9]' : 'text-[#1a211c]'"
          >
            {{ cleanLabel(item.name) }}
          </span>
        </div>
        <span
          class="shrink-0 font-black tabular-nums text-[clamp(0.68rem,1.45dvh,1.2rem)]"
          :class="isDark ? 'text-[#a3c46c]' : 'text-[#1a211c]'"
        >
          {{ item.units }} <span class="text-[0.8em] font-medium" :class="isDark ? 'text-[#87938a]' : 'text-[#556158]'">unit</span>
        </span>
      </li>
    </ul>
  </div>
</template>
