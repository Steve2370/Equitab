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
import { formatMoney } from "@/utils/money";
import { formatDateTime, number, percent, variation, type Point, type Slice } from "@/Components/Admin/Insights/format";

type Money = { currency: string; payments: number; volume: number; fees: number; refunds: number; refunded: number };
const props = defineProps<{
    period: { key: string };
    current: Money[];
    previous: Money[];
    attempts: { current: { completed: number; failed: number }; previous: { completed: number; failed: number } };
    series: Record<string, { volume: Point[]; fees: Point[] }>;
    recurring: { currency: string; members: number; amount: number }[];
    disputes: { reasons: Slice[]; statuses: Slice[]; resolution_hours: number | null };
    failures: { id: number; amount: number; currency: string; retries: number; date: string | null; group: string | null; user: { id: number; name: string } | null }[];
}>();

const rows = computed(() =>
    props.current.map((m) => {
        const before = props.previous.find((x) => x.currency === m.currency);
        return {
            ...m,
            average: m.payments ? Math.round(m.volume / m.payments) : null,
            vVolume: variation(m.volume, before?.volume ?? 0),
            vFees: variation(m.fees, before?.fees ?? 0),
            vPayments: variation(m.payments, before?.payments ?? 0),
            vRefunded: variation(m.refunded, before?.refunded ?? 0, { inverse: true }),
        };
    }),
);
const failureRate = (a: { completed: number; failed: number }) => (a.completed + a.failed ? a.failed / (a.completed + a.failed) : null);
const reasonLabels: Record<string, string> = { no_access: "Pas d’accès au service", invalid_credentials: "Identifiants invalides", service_down: "Service suspendu ou annulé", other: "Autre" };
const cents = (currency: string) => (v: number) => formatMoney(Math.round(v), currency);
</script>

<template>
    <Head title="Finances - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Finances"
            description="Montants réels encaissés, par devise. Aucune conversion entre devises, aucune projection."
            section="ANALYSE / FINANCES"
        >
            <Link href="/admin/payments" class="eq-button eq-button-secondary">Toutes les transactions</Link>
        </AdminPageHeader>
        <div class="ins-toolbar"><PeriodPicker :value="period.key" /></div>

        <div class="ins-grid-tiles">
            <StatTile label="Paiements réussis" :value="number(attempts.current.completed)" :variation="variation(attempts.current.completed, attempts.previous.completed)" />
            <StatTile label="Paiements échoués" :value="number(attempts.current.failed)" :variation="variation(attempts.current.failed, attempts.previous.failed, { inverse: true })" />
            <StatTile label="Taux d’échec" :value="percent(failureRate(attempts.current))" :variation="variation(failureRate(attempts.current), failureRate(attempts.previous), { inverse: true, points: true })" />
            <StatTile label="Délai moyen de résolution d’un litige" :value="disputes.resolution_hours === null ? '—' : `${number(disputes.resolution_hours)} h`" href="/admin/disputes" />
        </div>

        <p v-if="!rows.length" class="eq-panel ins-panel ins-stack ins-empty">Aucun paiement sur cette période.</p>
        <section v-for="m in rows" :key="m.currency" class="eq-panel ins-panel ins-stack" :aria-labelledby="`cur-${m.currency}`">
            <header><h2 :id="`cur-${m.currency}`">En {{ m.currency }}</h2><p>{{ number(m.payments) }} paiement(s) sur la période</p></header>
            <div class="ins-grid-tiles">
                <StatTile label="Volume des paiements" :value="formatMoney(m.volume, m.currency)" :variation="m.vVolume" />
                <StatTile label="Commissions Equitab" :value="formatMoney(m.fees, m.currency)" :variation="m.vFees" />
                <StatTile label="Paiement moyen" :value="m.average === null ? '—' : formatMoney(m.average, m.currency)" />
                <StatTile label="Remboursé" :value="formatMoney(m.refunded, m.currency)" :variation="m.vRefunded" :help="`${m.refunds} remboursement(s).`" />
            </div>
            <div v-if="series[m.currency]" class="ins-stack">
                <LineChart
                    :lines="[
                        { name: 'Volume', points: series[m.currency].volume, color: '#187a57' },
                        { name: 'Commissions', points: series[m.currency].fees, color: '#303b37', dashed: true },
                    ]"
                    :label="`Volume et commissions en ${m.currency}`"
                    :format="cents(m.currency)"
                    :area="false"
                />
            </div>
        </section>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="recurring-title">
            <header><h2 id="recurring-title">Parts mensuelles en cours</h2><p>Membres actifs des groupes ouverts ou complets, si rien ne change</p></header>
            <p v-if="!recurring.length" class="ins-empty">Aucun membre actif.</p>
            <div v-else class="ins-grid-tiles cols-3">
                <StatTile v-for="r in recurring" :key="r.currency" :label="`Par mois en ${r.currency}`" :value="formatMoney(r.amount, r.currency)" :help="`${r.members} membre(s) actif(s).`" />
            </div>
        </section>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="dreason-title">
                <header><h2 id="dreason-title">Motifs des litiges</h2><p>Sur la période</p></header>
                <BarList :items="disputes.reasons" :name="(l) => reasonLabels[l] ?? l" label="Motifs des litiges" empty="Aucun litige sur la période." />
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="dstatus-title">
                <header><h2 id="dstatus-title">État des litiges</h2><p>Tous</p></header>
                <BarList :items="disputes.statuses" :name="adminLabel" label="État des litiges" empty="Aucun litige." />
            </section>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="fail-title">
            <header><h2 id="fail-title">Derniers paiements échoués</h2></header>
            <p v-if="!failures.length" class="ins-empty">Aucun paiement échoué.</p>
            <div v-else class="ins-table-wrap">
                <table class="ins-table">
                    <thead><tr><th>Membre</th><th>Groupe</th><th class="num">Montant</th><th class="num">Relances</th><th class="num">Date</th></tr></thead>
                    <tbody>
                        <tr v-for="f in failures" :key="f.id">
                            <td><Link v-if="f.user" :href="`/admin/members/${f.user.id}`" class="ins-name-link">{{ f.user.name }}</Link><span v-else>Compte supprimé</span></td>
                            <td>{{ f.group ?? "—" }}</td>
                            <td class="num">{{ formatMoney(f.amount, f.currency) }}</td>
                            <td class="num">{{ f.retries }}</td>
                            <td class="num">{{ formatDateTime(f.date) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminLayout>
</template>
