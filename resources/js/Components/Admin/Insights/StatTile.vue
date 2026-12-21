<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { ArrowDownRight, ArrowUpRight, Minus } from "lucide-vue-next";
import Sparkline from "./Sparkline.vue";
import type { Point, Variation } from "./format";

defineProps<{
    label: string;
    value: string;
    variation?: Variation;
    help?: string;
    trend?: Point[];
    href?: string;
    large?: boolean;
    tone?: "attention";
}>();
</script>
<template>
    <component :is="href ? Link : 'div'" :href="href" class="ins-tile" :class="{ 'is-large': large, 'is-link': href, 'is-attention': tone === 'attention' }">
        <p class="ins-tile-label">
            {{ label }}
            <span v-if="help" class="ins-help" tabindex="0" :aria-label="help" :data-help="help">?</span>
        </p>
        <strong>{{ value }}</strong>
        <p v-if="variation" class="ins-variation" :class="variation.good === null ? 'is-flat' : variation.good ? 'is-good' : 'is-bad'">
            <ArrowUpRight v-if="variation.trend === 'up'" :size="14" aria-hidden="true" />
            <ArrowDownRight v-else-if="variation.trend === 'down'" :size="14" aria-hidden="true" />
            <Minus v-else :size="14" aria-hidden="true" />
            {{ variation.text }}<span> vs période précédente</span>
        </p>
        <Sparkline v-if="trend" :points="trend" />
    </component>
</template>
