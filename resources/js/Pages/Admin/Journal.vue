<script setup lang="ts">
import { ref } from "vue";
import { Head, router } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import LogList, { type LogEntry } from "@/Components/Admin/Insights/LogList.vue";
import SimplePagination from "@/Components/Admin/Insights/SimplePagination.vue";
import { CATEGORY_NAMES } from "@/Components/Admin/Insights/format";

const props = defineProps<{
    filters: { categorie: string; membre: string; q: string };
    categories: string[];
    entries: LogEntry[];
    pagination: { page: number; lastPage: number; total: number };
}>();

const categorie = ref(props.filters.categorie);
const q = ref(props.filters.q);
function apply() {
    router.get(
        "/admin/journal",
        { categorie: categorie.value || undefined, membre: props.filters.membre || undefined, q: q.value || undefined },
        { preserveScroll: true, preserveState: true },
    );
}
function clearMember() {
    router.get("/admin/journal", { categorie: categorie.value || undefined, q: q.value || undefined });
}
</script>

<template>
    <Head title="Journal - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Journal"
            description="Toutes les actions des membres et de l’administration. Le contenu des formulaires (mots de passe, identifiants, messages) n’est jamais conservé."
            section="SÉCURITÉ / JOURNAL"
        />
        <section class="eq-panel ins-panel">
            <form class="ins-filters" role="search" @submit.prevent="apply">
                <label><span class="ins-sr-only">Catégorie</span>
                    <select v-model="categorie" @change="apply">
                        <option value="">Toutes les catégories</option>
                        <option v-for="c in categories" :key="c" :value="c">{{ CATEGORY_NAMES[c] ?? c }}</option>
                    </select>
                </label>
                <label><span class="ins-sr-only">Rechercher</span><input v-model="q" type="search" placeholder="Nom, courriel, IP ou action" /></label>
                <button type="submit" class="eq-button eq-button-secondary" style="min-height: 38px; padding: 6px 16px">Filtrer</button>
                <button v-if="filters.membre" type="button" class="ins-badge" @click="clearMember">Membre n° {{ filters.membre }} ✕</button>
            </form>
            <LogList :entries="entries" empty="Aucune entrée ne correspond." />
            <SimplePagination v-if="pagination.lastPage > 1" :pagination="pagination" />
        </section>
    </AdminLayout>
</template>
