<script setup lang="ts">
import { computed, ref } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import { ArrowUpRight } from "lucide-vue-next";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import PeriodPicker from "@/Components/Admin/Insights/PeriodPicker.vue";
import StatTile from "@/Components/Admin/Insights/StatTile.vue";
import LineChart from "@/Components/Admin/Insights/LineChart.vue";
import BarList from "@/Components/Admin/Insights/BarList.vue";
import { formatMoney } from "@/utils/money";
import {
    countryName,
    DEVICES,
    duration,
    number,
    percent,
    sourceName,
    variation,
    type Point,
    type Slice,
} from "@/Components/Admin/Insights/format";

type Indicators = Record<
    | "visiteurs" | "visites" | "pages_vues" | "duree_moyenne" | "taux_rebond" | "inscriptions" | "membres_actifs"
    | "connexions" | "echecs_connexion" | "groupes_crees" | "adhesions" | "departs" | "paiements_reussis"
    | "paiements_echoues" | "remboursements" | "litiges",
    number | null
>;
type Money = { currency: string; payments: number; volume: number; fees: number; refunds: number; refunded: number };

const props = defineProps<{
    period: { key: string; unit: string };
    current: Indicators;
    previous: Indicators;
    money: { current: Money[]; previous: Money[] };
    series: Record<string, Point[]>;
    pages: { path: string; name: string; views: number; visitors: number }[];
    sources: Slice[];
    pays: Slice[];
    geoip?: boolean;
    appareils: Slice[];
    navigateurs: Slice[];
    live: { visiteurs: number; membres: number };
    watch: Record<string, number>;
    stats: {
        totalUsers: number;
        totalPayments: number;
        paymentTotalsByCurrency: { currency: string; totalRevenue: number; equitabEarnings: number }[];
    };
}>();

const c = computed(() => props.current);
const p = computed(() => props.previous);
const v = (key: keyof Indicators, opts = {}) => variation(c.value[key], p.value[key], opts);

const metrics = [
    { key: "visiteurs", label: "Visiteurs" },
    { key: "pages_vues", label: "Pages vues" },
    { key: "membres_actifs", label: "Membres actifs" },
    { key: "inscriptions", label: "Inscriptions" },
    { key: "connexions", label: "Connexions" },
    { key: "adhesions", label: "Adhésions à un groupe" },
    { key: "paiements", label: "Paiements réussis" },
];
const metric = ref("visiteurs");
const metricLabel = computed(() => metrics.find((m) => m.key === metric.value)?.label ?? "");

const tiles = computed(() => [
    { label: "Visites", value: number(c.value.visites), variation: v("visites"), help: "Une visite = des pages vues sans pause de plus de 30 minutes." },
    { label: "Pages vues", value: number(c.value.pages_vues), variation: v("pages_vues"), trend: props.series.pages_vues },
    { label: "Durée moyenne d’une visite", value: duration(c.value.duree_moyenne), variation: v("duree_moyenne"), help: "Temps entre la première et la dernière page d’une visite. Une visite d’une seule page compte pour 0 s." },
    { label: "Taux de rebond", value: percent(c.value.taux_rebond), variation: v("taux_rebond", { inverse: true, points: true }), help: "Part des visites qui n’ont vu qu’une seule page." },
    { label: "Inscriptions", value: number(c.value.inscriptions), variation: v("inscriptions"), trend: props.series.inscriptions },
    { label: "Membres actifs", value: number(c.value.membres_actifs), variation: v("membres_actifs"), trend: props.series.membres_actifs, help: "Membres qui se sont connectés, ont agi, écrit, payé ou rejoint un groupe.", href: "/admin/audience" },
    { label: "Connexions", value: number(c.value.connexions), variation: v("connexions"), trend: props.series.connexions, href: "/admin/logins" },
    { label: "Connexions refusées", value: number(c.value.echecs_connexion), variation: v("echecs_connexion", { inverse: true }), href: "/admin/logins?statut=echec" },
    { label: "Groupes créés", value: number(c.value.groupes_crees), variation: v("groupes_crees"), href: "/admin/activity" },
    { label: "Adhésions", value: number(c.value.adhesions), variation: v("adhesions"), trend: props.series.adhesions, href: "/admin/activity" },
    { label: "Départs de groupe", value: number(c.value.departs), variation: v("departs", { inverse: true }), href: "/admin/activity" },
    { label: "Paiements réussis", value: number(c.value.paiements_reussis), variation: v("paiements_reussis"), trend: props.series.paiements, href: "/admin/finances" },
    { label: "Paiements échoués", value: number(c.value.paiements_echoues), variation: v("paiements_echoues", { inverse: true }), href: "/admin/finances" },
    { label: "Remboursements", value: number(c.value.remboursements), variation: v("remboursements", { inverse: true }), href: "/admin/finances" },
    { label: "Litiges ouverts", value: number(c.value.litiges), variation: v("litiges", { inverse: true }), href: "/admin/disputes" },
]);

const moneyRows = computed(() =>
    props.money.current.map((m) => {
        const before = props.money.previous.find((x) => x.currency === m.currency);
        return { ...m, vVolume: variation(m.volume, before?.volume ?? 0), vFees: variation(m.fees, before?.fees ?? 0) };
    }),
);

const watchItems = computed(() => [
    { label: "Litiges à traiter", value: props.watch.litiges_ouverts, href: "/admin/disputes" },
    { label: "Paiements échoués (7 j)", value: props.watch.paiements_echoues_7j, href: "/admin/finances" },
    { label: "Membres en attente de paiement depuis 24 h", value: props.watch.membres_en_attente, href: "/admin/activity" },
    { label: "Propriétaires sans compte Stripe actif", value: props.watch.proprietaires_sans_stripe, href: "/admin/users" },
    { label: "Comptes suspendus", value: props.watch.comptes_suspendus, href: "/admin/users" },
    { label: "IP suspectes (24 h)", value: props.watch.ip_suspectes_24h, href: "/admin/logins?periode=24h" },
]);
</script>

<template>
    <Head title="Vue d’ensemble - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Vue d’ensemble"
            description="Trafic, membres, groupes et argent, comparés à la période précédente de même durée."
            section="ANALYSE / VUE D’ENSEMBLE"
        />
        <div class="ins-toolbar">
            <PeriodPicker :value="period.key" />
            <p>Heure de Toronto · visiteurs comptés sans cookie</p>
        </div>

        <div class="ins-grid-main">
            <StatTile
                large
                label="Visiteurs"
                :value="number(current.visiteurs)"
                :variation="v('visiteurs')"
                :trend="series.visiteurs"
                help="Comptés une fois par jour, sans cookie ni IP conservée : la même personne revenue un autre jour compte de nouveau."
            />
            <Link href="/admin/live" class="ins-tile is-link">
                <p class="ins-tile-label">
                    <span class="ins-live-dot" :class="live.visiteurs || live.membres ? 'is-on' : 'is-off'"><i /><i /></span>
                    En ce moment
                </p>
                <strong>{{ number(live.visiteurs) }} visiteur{{ live.visiteurs > 1 ? "s" : "" }}</strong>
                <p class="ins-variation is-flat">{{ number(live.membres) }} membre(s) connecté(s) dans les 5 dernières minutes</p>
                <p class="ins-variation is-good">Voir en direct <ArrowUpRight :size="14" /></p>
            </Link>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="watch-title">
            <header><h2 id="watch-title">À surveiller</h2><p>Toutes périodes confondues</p></header>
            <div class="ins-watch">
                <Link v-for="w in watchItems" :key="w.label" :href="w.href" :class="{ 'is-alert': w.value > 0 }">
                    <span>{{ w.label }}</span><strong>{{ number(w.value) }}</strong>
                </Link>
            </div>
        </section>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="trend-title">
            <header>
                <h2 id="trend-title">Évolution</h2>
                <label>
                    <span class="ins-sr-only">Mesure affichée</span>
                    <select v-model="metric">
                        <option v-for="m in metrics" :key="m.key" :value="m.key">{{ m.label }}</option>
                    </select>
                </label>
            </header>
            <LineChart :lines="[{ name: metricLabel, points: series[metric] ?? [] }]" :label="`${metricLabel} sur la période`" />
        </section>

        <div class="ins-grid-tiles ins-stack">
            <StatTile v-for="t in tiles" :key="t.label" v-bind="t" />
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="money-title">
            <header>
                <h2 id="money-title">Argent encaissé sur la période</h2>
                <Link href="/admin/finances" class="eq-link">Finances <ArrowUpRight :size="15" /></Link>
            </header>
            <p v-if="!moneyRows.length" class="ins-empty">Aucun paiement sur cette période.</p>
            <div v-else class="ins-grid-tiles cols-3">
                <template v-for="m in moneyRows" :key="m.currency">
                    <StatTile :label="`Volume des paiements (${m.currency})`" :value="formatMoney(m.volume, m.currency)" :variation="m.vVolume" />
                    <StatTile :label="`Commissions Equitab (${m.currency})`" :value="formatMoney(m.fees, m.currency)" :variation="m.vFees" />
                    <StatTile :label="`Remboursé (${m.currency})`" :value="formatMoney(m.refunded, m.currency)" :help="`${m.refunds} remboursement(s) sur la période.`" />
                </template>
            </div>
            <p class="ins-log-detail" style="margin-top: 14px">
                Depuis le début : {{ number(stats.totalPayments) }} paiement(s) réussi(s)<template v-for="t in stats.paymentTotalsByCurrency" :key="t.currency">
                    · {{ formatMoney(t.totalRevenue, t.currency) }} encaissés, dont {{ formatMoney(t.equitabEarnings, t.currency) }} de commissions</template
                >.
            </p>
        </section>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="pages-title">
                <header><h2 id="pages-title">Pages les plus vues</h2><p>Pages vues</p></header>
                <BarList :items="pages.map((pg) => ({ label: pg.name, value: pg.views }))" label="Pages les plus vues" />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="sources-title">
                <header><h2 id="sources-title">Provenance</h2><p>Visites</p></header>
                <BarList :items="sources" :name="sourceName" label="Provenance des visites" />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="pays-title">
                <header><h2 id="pays-title">Pays</h2><p>Visiteurs, d’après Cloudflare ou l’adresse IP</p></header>
                <BarList :items="pays" :name="countryName" label="Pays des visiteurs" />
                <p v-if="!geoip" class="ins-note">
                    Base de pays absente : lancez <code>php artisan equitab:update-geoip</code> sur le serveur.
                </p>
                <p v-else class="ins-note">
                    <a class="eq-link" href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a>
                </p>
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="devices-title">
                <header><h2 id="devices-title">Appareils et navigateurs</h2><p>Visites</p></header>
                <BarList :items="appareils" :name="(l) => DEVICES[l] ?? l" label="Appareils" />
                <div style="height: 14px" />
                <BarList :items="navigateurs" label="Navigateurs" />
            </section>
        </div>
    </AdminLayout>
</template>
