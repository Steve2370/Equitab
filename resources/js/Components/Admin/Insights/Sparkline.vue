<script setup lang="ts">
import { computed } from "vue";
import type { Point } from "./format";

const props = defineProps<{ points: Point[] }>();
const d = computed(() => {
    const pts = props.points;
    if (pts.length < 2) return "";
    const max = Math.max(1, ...pts.map((p) => p.value));
    return "M" + pts.map((p, i) => `${((i / (pts.length - 1)) * 100).toFixed(1)},${(28 - (p.value / max) * 26).toFixed(1)}`).join("L");
});
</script>
<template>
    <svg class="ins-spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true">
        <path :d="d" fill="none" stroke="#187a57" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round" />
    </svg>
</template>
