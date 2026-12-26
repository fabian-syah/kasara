<script setup>
defineProps({
  items: {
    type: Array,
    default: () => [],
  },
})
</script>

<template>
  <div class="flex h-full flex-col rounded-2xl border border-zinc-800 bg-[#141714] p-[clamp(0.65rem,1.1vw,1.15rem)]">
    <h2 class="mb-2 text-[clamp(0.72rem,0.95vw,1.1rem)] font-bold uppercase tracking-[0.16em] text-zinc-400">
      Best Seller
    </h2>

    <div v-if="items.length === 0" class="flex flex-1 items-center justify-center text-zinc-600 text-[clamp(0.8rem,1vw,1.1rem)]">
      Belum ada data produk
    </div>

    <ul v-else class="flex min-h-0 flex-1 flex-col justify-between gap-1 overflow-hidden">
      <li
        v-for="(item, idx) in items.slice(0, 5)"
        :key="item.name"
        class="flex items-center justify-between gap-3 rounded-xl border border-zinc-800/80 bg-[#191d19] px-[clamp(0.6rem,0.9vw,1rem)] py-[clamp(0.32rem,0.55vw,0.65rem)]"
      >
        <div class="flex min-w-0 items-center gap-[clamp(0.5rem,0.8vw,0.9rem)]">
          <span
            class="w-6 shrink-0 text-center font-black tabular-nums text-[clamp(0.85rem,1.15vw,1.35rem)]"
            :class="idx === 0 ? 'text-lime-400' : 'text-zinc-500'"
          >
            {{ idx + 1 }}
          </span>
          <span class="truncate font-semibold text-zinc-100 text-[clamp(0.75rem,1.02vw,1.2rem)]">
            {{ item.name }}
          </span>
        </div>
        <span class="shrink-0 font-black tabular-nums text-lime-400 text-[clamp(0.78rem,1.05vw,1.25rem)]">
          {{ item.units }} <span class="text-[0.8em] font-medium text-zinc-500">unit</span>
        </span>
      </li>
    </ul>
  </div>
</template>
