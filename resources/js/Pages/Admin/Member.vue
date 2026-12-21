<script setup lang="ts">
import { computed } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import { ArrowUpRight } from "lucide-vue-next";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import StatTile from "@/Components/Admin/Insights/StatTile.vue";
import LogList, { type LogEntry } from "@/Components/Admin/Insights/LogList.vue";
import { adminLabel } from "@/Components/Admin/adminPresentation";
import { formatMoney } from "@/utils/money";
import { ago, countryName, DEVICES, formatDate, formatDateTime, number } from "@/Components/Admin/Insights/format";

const props = defineProps<{
    member: {
        id: number; name: string; email: string; avatar: string | null; isAdmin: boolean; status: string; isSuspended: boolean;
        suspendedUntil: string | null; suspensionReason: string | null; createdAt: string | null; deletedAt: string | null;
        lastLoginAt: string | null; lastSeenAt: string | null; emailVerified: boolean; identityStatus: string | null;
        connectStatus: string | null; trustScore: number | null; country: string | null; providers: string[];
    };
    figures: Record<string, number>;
    paidByCurrency: { currency: string; amount: number }[];
    memberships: { id: number; name: string; service: string | null; role: string; status: string; groupStatus: string; share: number | null; currency: string | null; joinedAt: string | null }[];
    payments: { id: number; amount: number; currency: string; status: string; date: string | null; group: string | null }[];
    ips: { ip: string; events: number; failures: number; country: string | null; firstAt: string | null; lastAt: string | null; others: { id: number; name: string }[] }[];
    devices: { device: string | null; browser: string | null; os: string | null; events: number; lastAt: string | null }[];
    events: LogEntry[];
}>();

const initials = computed(() => props.member.name.split(/\s+/).map((w) => w[0]).join("").slice(0, 2).toUpperCase());
const tiles = computed(() => [
    { label: "Groupes possédés", value: number(props.figures.groupes_possedes) },
    { label: "Adhésions actives", value: number(props.figures.adhesions_actives) },
    { label: "Paiements réussis", value: number(props.figures.paiements_reussis) },
    { label: "Paiements échoués", value: number(props.figures.paiements_echoues), tone: props.figures.paiements_echoues ? ("attention" as const) : undefined },
    { label: "Remboursements", value: number(props.figures.remboursements) },
    { label: "Litiges ouverts par ce membre", value: number(props.figures.litiges), tone: props.figures.litiges ? ("attention" as const) : undefined },
    { label: "Messages envoyés", value: number(props.figures.messages) },
    { label: "Score de confiance", value: props.member.trustScore === null ? "—" : `${number(props.member.trustScore)} / 100` },
]);
const sharedIps = computed(() => props.ips.filter((i) => i.others.length));
</script>

<template>
    <Head :title="`${member.name} - Admin Equitab`" />
    <AdminLayout>
        <AdminPageHeader :title="member.name" description="Tout ce qu’Equitab sait de ce compte. Votre consultation est notée dans le journal." section="GESTION / FICHE MEMBRE">
            <Link :href="`/admin/journal?membre=${member.id}`" class="eq-button eq-button-secondary">Journal du membre <ArrowUpRight :size="16" /></Link>
        </AdminPageHeader>

        <section class="eq-panel ins-panel">
            <div class="ins-member-head">
                <span class="ins-avatar"><img v-if="member.avatar" :src="member.avatar" alt="" /><template v-else>{{ initials }}</template></span>
                <div>
                    <p><strong>{{ member.name }}</strong></p>
                    <p class="ins-log-detail">{{ member.email }}</p>
                    <p style="display: flex; gap: 6px; flex-wrap: wrap; margin-top: 8px">
                        <span v-if="member.deletedAt" class="ins-badge is-alert">Supprimé le {{ formatDate(member.deletedAt) }}</span>
                        <span v-else-if="member.isSuspended" class="ins-badge is-alert">Suspendu{{ member.suspendedUntil ? ` jusqu’au ${formatDate(member.suspendedUntil)}` : "" }}</span>
                        <span v-else class="ins-badge is-good">Actif</span>
                        <span v-if="member.isAdmin" class="ins-badge">Administrateur</span>
                        <span class="ins-badge" :class="{ 'is-good': member.emailVerified }">{{ member.emailVerified ? "Courriel vérifié" : "Courriel non vérifié" }}</span>
                        <span v-for="p in member.providers" :key="p" class="ins-badge">Connexion {{ p === "google" ? "Google" : p }}</span>
                    </p>
                </div>
            </div>
            <dl class="ins-facts">
                <div><dt>Inscrit le</dt><dd>{{ formatDateTime(member.createdAt) }}</dd></div>
                <div><dt>Dernière connexion</dt><dd>{{ formatDateTime(member.lastLoginAt) }}</dd></div>
                <div><dt>Vu pour la dernière fois</dt><dd>{{ ago(member.lastSeenAt) }}</dd></div>
                <div><dt>Identité (Stripe)</dt><dd>{{ adminLabel(member.identityStatus) }}</dd></div>
                <div><dt>Compte de versement Stripe</dt><dd>{{ adminLabel(member.connectStatus) }}</dd></div>
                <div><dt>Pays</dt><dd>{{ member.country ? countryName(member.country) : "—" }}</dd></div>
                <div v-if="member.suspensionReason"><dt>Motif de suspension</dt><dd>{{ member.suspensionReason }}</dd></div>
                <div v-for="t in paidByCurrency" :key="t.currency"><dt>Total payé ({{ t.currency }})</dt><dd>{{ formatMoney(t.amount, t.currency) }}</dd></div>
            </dl>
        </section>

        <div class="ins-grid-tiles ins-stack">
            <StatTile v-for="t in tiles" :key="t.label" v-bind="t" />
        </div>

        <section v-if="sharedIps.length" class="eq-panel ins-panel ins-stack" aria-labelledby="shared-title" style="background: #fff9ed; border-color: #e7deca">
            <header><h2 id="shared-title">Autres comptes vus avec les mêmes adresses IP</h2><p>Comptes multiples ou appareil partagé (famille, colocation)</p></header>
            <ul class="ins-log">
                <li v-for="i in sharedIps" :key="i.ip" style="grid-template-columns: minmax(0, 1fr)">
                    <p>
                        <strong>{{ i.ip }}</strong> :
                        <template v-for="(o, n) in i.others" :key="o.id">
                            <Link :href="`/admin/members/${o.id}`" class="ins-name-link">{{ o.name }}</Link><span v-if="n < i.others.length - 1">, </span>
                        </template>
                    </p>
                </li>
            </ul>
        </section>

        <div class="ins-grid-2 ins-stack">
            <section class="eq-panel ins-panel" aria-labelledby="groups-title">
                <header><h2 id="groups-title">Groupes</h2></header>
                <p v-if="!memberships.length" class="ins-empty">Dans aucun groupe.</p>
                <table v-else class="ins-table">
                    <thead><tr><th>Groupe</th><th>Rôle</th><th>État</th><th class="num">Part</th></tr></thead>
                    <tbody>
                        <tr v-for="m in memberships" :key="m.id">
                            <td>{{ m.name }}<br /><small>{{ m.service ?? "—" }} · {{ formatDate(m.joinedAt) }}</small></td>
                            <td>{{ m.role === "owner" ? "Propriétaire" : "Membre" }}</td>
                            <td><span class="ins-badge">{{ m.groupStatus === "deleted" ? "Groupe supprimé" : adminLabel(m.status) }}</span></td>
                            <td class="num">{{ m.share !== null && m.currency ? formatMoney(m.share, m.currency) : "—" }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="pay-title">
                <header><h2 id="pay-title">Derniers paiements</h2></header>
                <p v-if="!payments.length" class="ins-empty">Aucun paiement.</p>
                <table v-else class="ins-table">
                    <thead><tr><th>Groupe</th><th>État</th><th class="num">Montant</th><th class="num">Date</th></tr></thead>
                    <tbody>
                        <tr v-for="p in payments" :key="p.id">
                            <td>{{ p.group ?? "—" }}</td>
                            <td><span class="ins-badge" :class="{ 'is-alert': p.status === 'failed', 'is-good': p.status === 'completed' }">{{ { completed: "Payé", failed: "Échoué", refunded: "Remboursé", pending: "En attente" }[p.status] ?? p.status }}</span></td>
                            <td class="num">{{ formatMoney(p.amount, p.currency) }}</td>
                            <td class="num">{{ formatDate(p.date) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="ip-title">
                <header><h2 id="ip-title">Adresses IP</h2><p>90 derniers jours</p></header>
                <p v-if="!ips.length" class="ins-empty">Aucune adresse enregistrée.</p>
                <table v-else class="ins-table">
                    <thead><tr><th>IP</th><th class="num">Événements</th><th class="num">Dernière fois</th></tr></thead>
                    <tbody>
                        <tr v-for="i in ips" :key="i.ip">
                            <td>{{ i.ip }}<br /><small>{{ i.country ? countryName(i.country) : "Pays inconnu" }}<template v-if="i.failures"> · {{ i.failures }} refus</template></small></td>
                            <td class="num">{{ i.events }}</td>
                            <td class="num">{{ formatDate(i.lastAt) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <section class="eq-panel ins-panel" aria-labelledby="dev-title">
                <header><h2 id="dev-title">Appareils</h2></header>
                <p v-if="!devices.length" class="ins-empty">Aucun appareil enregistré.</p>
                <table v-else class="ins-table">
                    <thead><tr><th>Appareil</th><th class="num">Événements</th><th class="num">Dernière fois</th></tr></thead>
                    <tbody>
                        <tr v-for="(d, n) in devices" :key="n">
                            <td>{{ (d.device && DEVICES[d.device]) || d.device || "—" }}<br /><small>{{ [d.browser, d.os].filter(Boolean).join(" · ") }}</small></td>
                            <td class="num">{{ d.events }}</td>
                            <td class="num">{{ formatDate(d.lastAt) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="ev-title">
            <header><h2 id="ev-title">Activité récente</h2><Link :href="`/admin/journal?membre=${member.id}`" class="eq-link">Tout voir</Link></header>
            <LogList :entries="events" empty="Aucune activité enregistrée pour ce compte." />
        </section>
    </AdminLayout>
</template>
