<script setup lang="ts">
import { ref } from "vue";
import { Head, router } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import PeriodPicker from "@/Components/Admin/Insights/PeriodPicker.vue";
import StatTile from "@/Components/Admin/Insights/StatTile.vue";
import LineChart from "@/Components/Admin/Insights/LineChart.vue";
import BarList from "@/Components/Admin/Insights/BarList.vue";
import LogList, { type LogEntry } from "@/Components/Admin/Insights/LogList.vue";
import SimplePagination from "@/Components/Admin/Insights/SimplePagination.vue";
import { countryName, formatDateTime, METHODS, number, percent, REASONS, type Point, type Slice } from "@/Components/Admin/Insights/format";

const props = defineProps<{
    period: { key: string };
    filters: { statut: string; q: string };
    summary: { reussies: number; echecs: number; comptes: number; ips: number; taux_echec: number | null };
    methods: Slice[];
    reasons: Slice[];
    series: { reussies: Point[]; echecs: Point[] };
    suspects: { ip: string; failures: number; targets: number; successes: number; country: string | null; lastAt: string | null }[];
    entries: LogEntry[];
    pagination: { page: number; lastPage: number; total: number };
}>();

const statut = ref(props.filters.statut);
const q = ref(props.filters.q);
function apply() {
    router.get("/admin/logins", { periode: props.period.key, statut: statut.value || undefined, q: q.value || undefined }, { preserveScroll: true, preserveState: true });
}
function searchIp(ip: string) {
    q.value = ip;
    statut.value = "";
    apply();
}
</script>

<template>
    <Head title="Connexions - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Connexions"
            description="Connexions réussies et refusées, adresses IP et appareils. Les IP sont effacées du journal après 90 jours."
            section="SÉCURITÉ / CONNEXIONS"
        />
        <div class="ins-toolbar"><PeriodPicker :value="period.key" /></div>
        <div class="ins-grid-tiles">
            <StatTile label="Connexions réussies" :value="number(summary.reussies)" />
            <StatTile label="Connexions refusées" :value="number(summary.echecs)" :tone="summary.echecs ? 'attention' : undefined" />
            <StatTile label="Taux de refus" :value="percent(summary.taux_echec)" />
            <StatTile label="Comptes et adresses IP" :value="`${number(summary.comptes)} · ${number(summary.ips)}`" help="Comptes différents connectés · adresses IP différentes vues." />
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="lg-title">
            <header><h2 id="lg-title">Au fil du temps</h2></header>
            <LineChart
                :lines="[
                    { name: 'Réussies', points: series.reussies, color: '#187a57' },
                    { name: 'Refusées', points: series.echecs, color: '#b5452f' },
                ]"
                label="Connexions réussies et refusées"
                :area="false"
            />
        </section>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="mt-title">
                <header><h2 id="mt-title">Moyens de connexion</h2></header>
                <BarList :items="methods" :name="(l) => METHODS[l] ?? l" label="Moyens de connexion" />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="rs-title">
                <header><h2 id="rs-title">Raisons des refus</h2></header>
                <BarList :items="reasons" :name="(l) => REASONS[l] ?? l" label="Raisons des refus" empty="Aucun refus sur la période." />
            </section>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="sp-title">
            <header><h2 id="sp-title">Adresses IP suspectes</h2><p>3 refus ou plus sur la période</p></header>
            <p v-if="!suspects.length" class="ins-empty">Aucune adresse suspecte.</p>
            <div v-else class="ins-table-wrap">
                <table class="ins-table">
                    <thead><tr><th>IP</th><th>Pays</th><th class="num">Refus</th><th class="num">Comptes visés</th><th class="num">Réussies</th><th class="num">Dernière tentative</th></tr></thead>
                    <tbody>
                        <tr v-for="s in suspects" :key="s.ip">
                            <td><button type="button" class="ins-name-link" @click="searchIp(s.ip)">{{ s.ip }}</button></td>
                            <td>{{ s.country ? countryName(s.country) : "—" }}</td>
                            <td class="num"><span class="ins-badge is-alert">{{ s.failures }}</span></td>
                            <td class="num">{{ s.targets }}</td>
                            <td class="num">{{ s.successes }}</td>
                            <td class="num">{{ formatDateTime(s.lastAt) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="ls-title">
            <header><h2 id="ls-title">Toutes les connexions</h2></header>
            <form class="ins-filters" role="search" @submit.prevent="apply">
                <label><span class="ins-sr-only">Résultat</span>
                    <select v-model="statut" @change="apply">
                        <option value="">Réussies et refusées</option>
                        <option value="reussie">Réussies</option>
                        <option value="echec">Refusées</option>
                    </select>
                </label>
                <label><span class="ins-sr-only">Rechercher</span><input v-model="q" type="search" placeholder="Nom, courriel ou début d’IP" /></label>
                <button type="submit" class="eq-button eq-button-secondary" style="min-height: 38px; padding: 6px 16px">Filtrer</button>
            </form>
            <LogList :entries="entries" empty="Aucune connexion ne correspond." />
            <SimplePagination v-if="pagination.lastPage > 1" :pagination="pagination" />
        </section>
    </AdminLayout>
</template>
