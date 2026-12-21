<script setup lang="ts">
import { computed } from "vue";
import { number, type Slice } from "./format";

const props = withDefaults(
    defineProps<{
        items: Slice[];
        label: string;
        name?: (label: string) => string;
        format?: (value: number) => string;
        empty?: string;
        showShare?: boolean;
    }>(),
    { empty: "Pas encore de données.", showShare: true },
);
const labelFor = (label: string) => (props.name ? props.name(label) : label);
const fmt = (value: number) => (props.format ?? number)(value);
const total = computed(() => props.items.reduce((s, i) => s + i.value, 0));
const max = computed(() => Math.max(1, ...props.items.map((i) => i.value)));
</script>
<template>
    <div class="ins-bars">
        <p v-if="!items.length" class="ins-empty">{{ empty }}</p>
        <ul v-else :aria-label="label">
            <li v-for="item in items" :key="item.label" :title="`${labelFor(item.label)} : ${fmt(item.value)}`">
                <div class="ins-bar-track"><span :style="{ width: `${Math.max(1.5, (item.value / max) * 100)}%` }" /></div>
                <span class="ins-bar-name"><slot name="name" :item="item">{{ labelFor(item.label) }}</slot></span>
                <span class="ins-bar-value">
                    {{ fmt(item.value) }}
                    <small v-if="showShare && total">{{ Math.round((item.value / total) * 100) }} %</small>
                </span>
            </li>
        </ul>
    </div>
</template>
