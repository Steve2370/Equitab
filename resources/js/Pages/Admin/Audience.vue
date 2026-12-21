<script setup lang="ts">
import { computed } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import StatTile from "@/Components/Admin/Insights/StatTile.vue";
import LineChart from "@/Components/Admin/Insights/LineChart.vue";
import Heatmap from "@/Components/Admin/Insights/Heatmap.vue";
import { formatDate, number, percent, type Point } from "@/Components/Admin/Insights/format";

const props = defineProps<{
    active: { jour: number; semaine: number; mois: number; fidelite: number | null; quotidiens: Point[] };
    cohorts: { week: string; signups: number; retention: number[] }[];
    heatmap: number[][];
    members: Record<string, number>;
    mostActive: { id: number; name: string; actions: number }[];
    signups: Point[];
}>();

const memberTiles = computed(() => [
    { label: "Membres inscrits", value: number(props.members.total) },
    { label: "Courriel vérifié", value: number(props.members.courriel_verifie) },
    { label: "Identité vérifiée (Stripe)", value: number(props.members.identite_verifiee) },
    { label: "Propriétaires de groupe", value: number(props.members.proprietaires) },
    { label: "Compte Stripe actif", value: number(props.members.stripe_actif) },
    { label: "Connexion Google", value: number(props.members.avec_google) },
    { label: "Membres actifs dans un groupe", value: number(props.members.membres_actifs_groupe) },
    { label: "Jamais revenus", value: number(props.members.jamais_revenus), help: "Inscrits depuis plus de 7 jours, jamais revus après leur premier jour." },
]);

function cell(rate: number) {
    const alpha = Math.min(1, 0.12 + rate * 0.88);
    return { background: `rgba(24, 122, 87, ${alpha.toFixed(2)})`, color: rate > 0.45 ? "white" : "#303b37" };
}
</script>

<template>
    <Head title="Audience - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Audience"
            description="Qui revient, qui reste, et à quel moment Equitab est le plus fréquenté."
            section="ANALYSE / AUDIENCE"
        />
        <div class="ins-grid-tiles">
            <StatTile label="Actifs aujourd’hui" :value="number(active.jour)" />
            <StatTile label="Actifs sur 7 jours" :value="number(active.semaine)" />
            <StatTile label="Actifs sur 30 jours" :value="number(active.mois)" />
            <StatTile label="Fidélité" :value="percent(active.fidelite)" help="Actifs du jour ÷ actifs du mois. Plus c’est haut, plus les membres reviennent souvent." />
        </div>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="daily-title">
                <header><h2 id="daily-title">Membres actifs par jour</h2><p>30 derniers jours</p></header>
                <LineChart :lines="[{ name: 'Membres actifs', points: active.quotidiens }]" label="Membres actifs par jour" :height="200" />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="signup-title">
                <header><h2 id="signup-title">Inscriptions par jour</h2><p>90 derniers jours</p></header>
                <LineChart :lines="[{ name: 'Inscriptions', points: signups }]" label="Inscriptions par jour" :height="200" />
            </section>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="cohort-title">
            <header>
                <h2 id="cohort-title">Rétention des inscrits</h2>
                <p>Part des inscrits d’une semaine encore actifs les semaines suivantes</p>
            </header>
            <p v-if="!cohorts.length" class="ins-empty">Aucune inscription sur les 8 dernières semaines.</p>
            <div v-else class="ins-table-wrap">
                <table class="ins-table ins-cohort">
                    <thead>
                        <tr>
                            <th scope="col">Semaine du</th>
                            <th scope="col" class="num">Inscrits</th>
                            <th v-for="k in 7" :key="k" scope="col" class="num">S+{{ k }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in cohorts" :key="row.week">
                            <th scope="row">{{ formatDate(`${row.week}T12:00:00`) }}</th>
                            <td class="num">{{ number(row.signups) }}</td>
                            <td v-for="k in 7" :key="k" class="cell" :style="row.retention[k - 1] !== undefined ? cell(row.retention[k - 1]) : {}">
                                {{ row.retention[k - 1] !== undefined ? percent(row.retention[k - 1], 0) : "" }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="heat-title">
            <header><h2 id="heat-title">Heures de pointe</h2><p>Pages vues, 30 derniers jours, heure de Toronto</p></header>
            <Heatmap :grid="heatmap" />
        </section>

        <div class="ins-grid-tiles ins-stack">
            <StatTile v-for="t in memberTiles" :key="t.label" v-bind="t" />
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="top-title">
            <header><h2 id="top-title">Membres les plus actifs</h2><p>30 derniers jours, hors administrateurs</p></header>
            <p v-if="!mostActive.length" class="ins-empty">Pas encore d’activité.</p>
            <table v-else class="ins-table">
                <thead><tr><th>Membre</th><th class="num">Actions</th></tr></thead>
                <tbody>
                    <tr v-for="m in mostActive" :key="m.id">
                        <td><Link :href="`/admin/members/${m.id}`" class="ins-name-link">{{ m.name }}</Link></td>
                        <td class="num">{{ number(m.actions) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </AdminLayout>
</template>
