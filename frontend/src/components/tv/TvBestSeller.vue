<script setup>
defineProps({
  items: { type: Array, default: () => [] },
  isDark: { type: Boolean, default: false },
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
    class="flex h-full min-h-0 flex-col overflow-hidden rounded-2xl border p-[clamp(0.45rem,0.95dvh,1.1rem)] shadow-sm transition-colors"
    :class="isDark ? 'border-zinc-800 bg-[#141714]' : 'border-zinc-300 bg-white'"
  >
    <h2
      class="mb-[clamp(0.25rem,0.6dvh,0.65rem)] shrink-0 text-[clamp(0.65rem,1.4dvh,1.1rem)] font-bold uppercase tracking-[0.16em]"
      :class="isDark ? 'text-zinc-400' : 'text-zinc-700'"
    >
      Best Seller
    </h2>

    <div
      v-if="items.length === 0"
      class="flex flex-1 items-center justify-center text-[clamp(0.75rem,1.4dvh,1.1rem)]"
      :class="isDark ? 'text-zinc-600' : 'text-zinc-400'"
    >
      Belum ada data produk
    </div>

    <ul v-else class="grid min-h-0 flex-1 grid-rows-5 gap-[clamp(0.2rem,0.45dvh,0.45rem)] overflow-hidden">
      <li
        v-for="(item, idx) in items.slice(0, 5)"
        :key="item.name"
        class="flex min-h-0 items-center justify-between gap-2 overflow-hidden rounded-xl border px-[clamp(0.5rem,0.85vw,1rem)]"
        :class="isDark
          ? 'border-zinc-800/80 bg-[#191d19]'
          : idx === 0
            ? 'border-lime-400 bg-lime-100/75'
            : 'border-zinc-200 bg-zinc-50'"
      >
        <div class="flex min-w-0 items-center gap-[clamp(0.4rem,0.7vw,0.85rem)]">
          <span
            class="w-5 shrink-0 text-center font-black tabular-nums text-[clamp(0.7rem,1.5dvh,1.25rem)]"
            :class="idx === 0
              ? (isDark ? 'text-lime-400' : 'text-zinc-950')
              : (isDark ? 'text-zinc-500' : 'text-zinc-500')"
          >
            {{ idx + 1 }}
          </span>
          <span
            class="truncate font-semibold text-[clamp(0.66rem,1.42dvh,1.15rem)]"
            :class="isDark ? 'text-zinc-100' : 'text-zinc-900'"
          >
            {{ cleanLabel(item.name) }}
          </span>
        </div>
        <span
          class="shrink-0 font-black tabular-nums text-[clamp(0.68rem,1.45dvh,1.2rem)]"
          :class="isDark ? 'text-lime-400' : 'text-zinc-950'"
        >
          {{ item.units }} <span class="text-[0.8em] font-medium" :class="isDark ? 'text-zinc-500' : 'text-zinc-600'">unit</span>
        </span>
      </li>
    </ul>
  </div>
</template>
