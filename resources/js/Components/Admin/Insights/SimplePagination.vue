<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { number } from "./format";

const props = defineProps<{ pagination: { page: number; lastPage: number; total: number } }>();
function href(page: number) {
    const url = new URL(window.location.href);
    url.searchParams.set("page", String(page));
    return url.pathname + url.search;
}
const prev = computed(() => (props.pagination.page > 1 ? href(props.pagination.page - 1) : null));
const next = computed(() => (props.pagination.page < props.pagination.lastPage ? href(props.pagination.page + 1) : null));
</script>
<template>
    <nav class="admin-pagination" aria-label="Pages">
        <span class="admin-count">{{ number(pagination.total) }} entrée(s)</span>
        <span>Page {{ pagination.page }} sur {{ pagination.lastPage }}</span>
        <Link v-if="prev" :href="prev" preserve-scroll class="eq-link">Précédente</Link>
        <Link v-if="next" :href="next" preserve-scroll class="eq-link">Suivante</Link>
    </nav>
</template>
