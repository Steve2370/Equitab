<script setup lang="ts">
import { computed } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import PeriodPicker from "@/Components/Admin/Insights/PeriodPicker.vue";
import StatTile from "@/Components/Admin/Insights/StatTile.vue";
import LineChart from "@/Components/Admin/Insights/LineChart.vue";
import BarList from "@/Components/Admin/Insights/BarList.vue";
import { adminLabel } from "@/Components/Admin/adminPresentation";
import { formatDate, number, percent, variation, type Point, type Slice } from "@/Components/Admin/Insights/format";

type GroupIndicators = Record<"groupes_crees" | "groupes_fermes" | "adhesions" | "departs" | "acces_partages" | "messages", number>;

const props = defineProps<{
    period: { key: string };
    totals: Record<string, number | null>;
    current: GroupIndicators;
    previous: GroupIndicators;
    series: { groupes: Point[]; adhesions: Point[]; departs: Point[] };
    services: { id: number; name: string; slug: string; groups: number; open: number; full: number; fill: number | null; joins: number; leaves: number }[];
    groupStatuses: Slice[];
    memberStatuses: Slice[];
    recentGroups: { id: number; name: string; status: string; service: string | null; members: number; max: number; createdAt: string | null; owner: { id: number; name: string } | null }[];
}>();

const v = (key: keyof GroupIndicators, inverse = false) => variation(props.current[key], props.previous[key], { inverse });
const periodTiles = computed(() => [
    { label: "Groupes créés", value: number(props.current.groupes_crees), variation: v("groupes_crees"), trend: props.series.groupes },
    { label: "Adhésions", value: number(props.current.adhesions), variation: v("adhesions"), trend: props.series.adhesions },
    { label: "Départs", value: number(props.current.departs), variation: v("departs", true), trend: props.series.departs },
    { label: "Groupes fermés", value: number(props.current.groupes_fermes), variation: v("groupes_fermes", true) },
    { label: "Accès partagés par les propriétaires", value: number(props.current.acces_partages), variation: v("acces_partages") },
    { label: "Messages entre membres", value: number(props.current.messages), variation: v("messages") },
]);
const memberLabels: Record<string, string> = { active: "Actif", pending_payment: "Paiement en attente", suspended: "Suspendu", left: "A quitté", kicked: "Retiré" };
const groupLabels: Record<string, string> = { open: "Ouvert", full: "Complet", closed: "Fermé", suspended: "Suspendu" };
</script>

<template>
    <Head title="Groupes et services - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Groupes et services"
            description="Les services qui marchent, les groupes qui se remplissent, les membres qui arrivent et ceux qui partent."
            section="ANALYSE / GROUPES ET SERVICES"
        />
        <div class="ins-grid-tiles">
            <StatTile label="Groupes actifs" :value="number(totals.groupes_actifs)" href="/admin/groups" />
            <StatTile label="Places libres" :value="number(totals.places_libres)" help="Places encore disponibles dans les groupes ouverts." />
            <StatTile label="Membres payants actifs" :value="number(totals.membres_actifs)" />
            <StatTile label="Taux de départ" :value="percent(totals.taux_depart)" help="Départs de la période ÷ (membres actifs + départs de la période)." />
        </div>

        <div class="ins-toolbar ins-stack">
            <PeriodPicker :value="period.key" />
            <p>{{ number(totals.brouillons) }} brouillon(s) de groupe en cours · {{ number(totals.brouillons_publies) }} publié(s) sur la période</p>
        </div>
        <div class="ins-grid-tiles cols-3">
            <StatTile v-for="t in periodTiles" :key="t.label" v-bind="t" />
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="flow-title">
            <header><h2 id="flow-title">Arrivées et départs</h2><p>Membres, par {{ period.key === "24h" ? "heure" : period.key === "12m" ? "mois" : "jour" }}</p></header>
            <LineChart
                :lines="[
                    { name: 'Adhésions', points: series.adhesions, color: '#187a57' },
                    { name: 'Départs', points: series.departs, color: '#b5452f' },
                ]"
                label="Adhésions et départs"
                :area="false"
            />
        </section>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="services-title">
            <header><h2 id="services-title">Par service</h2><p>Remplissage : places prises ÷ places des groupes ouverts ou complets</p></header>
            <p v-if="!services.length" class="ins-empty">Aucun groupe pour l’instant.</p>
            <div v-else class="ins-table-wrap">
                <table class="ins-table">
                    <thead>
                        <tr>
                            <th scope="col">Service</th>
                            <th scope="col" class="num">Groupes</th>
                            <th scope="col" class="num">Ouverts</th>
                            <th scope="col" class="num">Complets</th>
                            <th scope="col" class="num">Remplissage</th>
                            <th scope="col" class="num">Adhésions (période)</th>
                            <th scope="col" class="num">Départs (période)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in services" :key="s.id">
                            <th scope="row"><Link :href="`/groups/service/${s.slug}`" class="ins-name-link">{{ s.name }}</Link></th>
                            <td class="num">{{ number(s.groups) }}</td>
                            <td class="num">{{ number(s.open) }}</td>
                            <td class="num">{{ number(s.full) }}</td>
                            <td class="num">{{ percent(s.fill, 0) }}</td>
                            <td class="num">{{ number(s.joins) }}</td>
                            <td class="num">{{ number(s.leaves) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="gstatus-title">
                <header><h2 id="gstatus-title">État des groupes</h2></header>
                <BarList :items="groupStatuses" :name="(l) => groupLabels[l] ?? adminLabel(l)" label="État des groupes" />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="mstatus-title">
                <header><h2 id="mstatus-title">État des adhésions</h2></header>
                <BarList :items="memberStatuses" :name="(l) => memberLabels[l] ?? adminLabel(l)" label="État des adhésions" />
            </section>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="recent-title">
            <header><h2 id="recent-title">Derniers groupes créés</h2><Link href="/admin/groups" class="eq-link">Tous les groupes</Link></header>
            <p v-if="!recentGroups.length" class="ins-empty">Aucun groupe pour l’instant.</p>
            <div v-else class="ins-table-wrap">
                <table class="ins-table">
                    <thead><tr><th>Groupe</th><th>Service</th><th>Propriétaire</th><th>État</th><th class="num">Membres</th><th class="num">Créé le</th></tr></thead>
                    <tbody>
                        <tr v-for="g in recentGroups" :key="g.id">
                            <td>{{ g.name }}</td>
                            <td>{{ g.service ?? "—" }}</td>
                            <td><Link v-if="g.owner" :href="`/admin/members/${g.owner.id}`" class="ins-name-link">{{ g.owner.name }}</Link><span v-else>Compte supprimé</span></td>
                            <td><span class="ins-badge">{{ groupLabels[g.status] ?? adminLabel(g.status) }}</span></td>
                            <td class="num">{{ g.members }} / {{ g.max }}</td>
                            <td class="num">{{ formatDate(g.createdAt) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminLayout>
</template>
