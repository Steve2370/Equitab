<script setup lang="ts">
import { Head, Link, usePoll } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import StatTile from "@/Components/Admin/Insights/StatTile.vue";
import LineChart from "@/Components/Admin/Insights/LineChart.vue";
import BarList from "@/Components/Admin/Insights/BarList.vue";
import LogList, { type LogEntry } from "@/Components/Admin/Insights/LogList.vue";
import { ago, number, type Point } from "@/Components/Admin/Insights/format";

defineProps<{
    summary: { visiteurs: number; membres: number; pages_30min: number };
    pages: { path: string; name: string; visitors: number }[];
    members: { id: number; name: string; email: string; avatar: string | null; seenAt: string | null }[];
    perMinute: Point[];
    actions: LogEntry[];
}>();

// Rafraîchi toutes les 20 secondes tant que la page est ouverte.
usePoll(20000);
</script>

<template>
    <Head title="En direct - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="En direct"
            description="Ce qui se passe sur Equitab en ce moment. La page se met à jour toute seule toutes les 20 secondes."
            section="ANALYSE / EN DIRECT"
        />
        <div class="ins-grid-tiles cols-3">
            <StatTile label="Visiteurs (5 dernières minutes)" :value="number(summary.visiteurs)" />
            <StatTile label="Membres connectés (5 dernières minutes)" :value="number(summary.membres)" />
            <StatTile label="Pages vues (30 dernières minutes)" :value="number(summary.pages_30min)" />
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="minute-title">
            <header><h2 id="minute-title">Pages vues par minute</h2><p>30 dernières minutes</p></header>
            <LineChart :lines="[{ name: 'Pages vues', points: perMinute }]" label="Pages vues par minute" :height="180" />
        </section>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="now-pages-title">
                <header><h2 id="now-pages-title">Pages ouvertes</h2><p>Visiteurs, 5 dernières minutes</p></header>
                <BarList :items="pages.map((p) => ({ label: p.name, value: p.visitors }))" label="Pages ouvertes" empty="Personne sur le site en ce moment." :show-share="false" />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="online-title">
                <header><h2 id="online-title">Membres en ligne</h2><p>Vus dans les 15 dernières minutes</p></header>
                <p v-if="!members.length" class="ins-empty">Aucun membre connecté.</p>
                <table v-else class="ins-table">
                    <thead><tr><th>Membre</th><th class="num">Vu</th></tr></thead>
                    <tbody>
                        <tr v-for="m in members" :key="m.id">
                            <td><Link :href="`/admin/members/${m.id}`" class="ins-name-link">{{ m.name }}</Link><br /><small>{{ m.email }}</small></td>
                            <td class="num">{{ ago(m.seenAt) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="actions-title">
            <header><h2 id="actions-title">Dernières actions</h2><Link href="/admin/journal" class="eq-link">Tout le journal</Link></header>
            <LogList :entries="actions" compact />
        </section>
    </AdminLayout>
</template>
