<script setup>
import { ref, watch } from 'vue'

const props = defineProps({
  text: { type: String, default: '' },
  animateOnChange: { type: Boolean, default: true },
  staggerMs: { type: Number, default: 18 },
})

const flipTick = ref(0)

watch(
  () => props.text,
  (next, prev) => {
    if (props.animateOnChange && prev !== undefined && next !== prev) {
      flipTick.value++
    }
  }
)
</script>

<template>
  <span :key="flipTick" class="inline-flex items-baseline overflow-hidden">
    <span
      v-for="(ch, i) in String(text).split('')"
      :key="`${flipTick}-${i}`"
      class="inline-block"
      :class="flipTick > 0 ? 'solari-char-flip' : ''"
      :style="flipTick > 0 ? { animationDelay: `${Math.min(i * staggerMs, 260)}ms` } : null"
    >{{ ch === ' ' ? '\u00A0' : ch }}</span>
  </span>
</template>

<style scoped>
.solari-char-flip {
  animation: char-flap 0.34s cubic-bezier(0.22, 1, 0.36, 1) both;
  transform-origin: center center;
}

@keyframes char-flap {
  0% {
    transform: perspective(420px) rotateX(-85deg);
    opacity: 0.15;
  }
  100% {
    transform: perspective(420px) rotateX(0deg);
    opacity: 1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .solari-char-flip {
    animation: none !important;
  }
}
</style>
