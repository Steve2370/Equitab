<script setup lang="ts">
import { router } from "@inertiajs/vue3";

const props = defineProps<{ value: string }>();
const choices = [
    { key: "24h", label: "24 h" },
    { key: "7j", label: "7 jours" },
    { key: "30j", label: "30 jours" },
    { key: "90j", label: "90 jours" },
    { key: "12m", label: "12 mois" },
];
function pick(key: string) {
    if (key === props.value) return;
    const url = new URL(window.location.href);
    url.searchParams.set("periode", key);
    url.searchParams.delete("page");
    router.get(url.pathname + url.search, {}, { preserveScroll: true, preserveState: true });
}
</script>
<template>
    <div class="eq-pills ins-period" role="group" aria-label="Période affichée">
        <button v-for="c in choices" :key="c.key" type="button" :aria-pressed="c.key === value" @click="pick(c.key)">{{ c.label }}</button>
    </div>
</template>
