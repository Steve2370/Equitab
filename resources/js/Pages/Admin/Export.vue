<script setup lang="ts">
import { computed, ref } from "vue";
import { Head } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AdminPageHeader from "@/Components/Admin/AdminPageHeader.vue";
import { Download, ShieldAlert } from "lucide-vue-next";

const props = defineProps<{ periods: { key: string; label: string }[] }>();

const period = ref(props.periods.some((p) => p.key === "30j") ? "30j" : props.periods[0]?.key);
const identities = ref(false);
const href = computed(() => {
    const params = new URLSearchParams({ periode: period.value ?? "30j" });
    if (identities.value) params.set("identites", "1");
    return `/admin/export/excel?${params}`;
});

const sheets = [
    { name: "Résumé", scope: "Période", text: "Indicateurs clés comparés à la période précédente de même durée." },
    { name: "Par jour", scope: "Période", text: "Une ligne par jour : visiteurs, pages vues, inscriptions, membres actifs, connexions, adhésions, paiements." },
    { name: "Revenus par jour", scope: "Période", text: "Par jour et par devise : volume encaissé, commissions, net propriétaires, remboursements." },
    { name: "Membres", scope: "État actuel", text: "Un compte par ligne : inscription, pays, vérifications, dernier passage, groupes, paiements." },
    { name: "Groupes", scope: "État actuel", text: "Un groupe par ligne : service, statut, places, remplissage, volume et commissions." },
    { name: "Adhésions", scope: "État actuel", text: "Chaque participation à un groupe : arrivée, départ, durée, part mensuelle." },
    { name: "Services", scope: "État actuel", text: "Un service par ligne : groupes, places, adhésions et départs de la période." },
    { name: "Paiements", scope: "Période", text: "Chaque paiement créé, encaissé ou remboursé : montant, commission, statut." },
    { name: "Litiges", scope: "Période", text: "Chaque litige ouvert : motif, statut, délai de résolution, montant en jeu." },
    { name: "Pages vues", scope: "Période", text: "Chaque page vue (anonyme) : page, source, pays, appareil, navigateur." },
    { name: "Connexions", scope: "Période", text: "Chaque tentative de connexion : résultat, méthode, raison de l’échec, appareil." },
];
</script>

<template>
    <Head title="Exporter - Admin Equitab" />
    <AdminLayout>
        <AdminPageHeader
            title="Exporter les données"
            description="Un fichier Excel propre pour l’analyse : une feuille par sujet, une ligne par enregistrement, des vraies dates et des vrais nombres."
            section="ANALYSE / EXPORTER"
        />

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="export-options">
            <header><h2 id="export-options">Fichier à générer</h2><p>Format .xlsx (Excel, Numbers, Google Sheets)</p></header>

            <fieldset class="ins-export-field">
                <legend>Période</legend>
                <div class="eq-pills ins-period" role="group" aria-label="Période exportée">
                    <button v-for="p in periods" :key="p.key" type="button" :aria-pressed="p.key === period" @click="period = p.key">{{ p.label }}</button>
                </div>
            </fieldset>

            <label class="ins-export-check">
                <input v-model="identities" type="checkbox" />
                <span>
                    <strong>Inclure les noms, courriels et adresses IP</strong>
                    <small>Par défaut, les membres sont désignés par leur numéro : c’est suffisant pour l’analyse.</small>
                </span>
            </label>
            <p v-if="identities" class="ins-export-warning" role="status">
                <ShieldAlert :size="16" /> Ce fichier contiendra des renseignements personnels (Loi 25) : gardez-le pour vous et supprimez-le après usage. L’export est noté dans le journal.
            </p>

            <a :href="href" class="eq-button ins-export-button" download><Download :size="17" /> Télécharger le fichier Excel</a>
        </section>

        <section class="eq-panel ins-panel ins-stack" aria-labelledby="export-content">
            <header><h2 id="export-content">Ce que contient le fichier</h2><p>Une première feuille « À lire » explique chaque colonne</p></header>
            <div class="ins-table-wrap">
                <table class="ins-table">
                    <thead><tr><th>Feuille</th><th>Portée</th><th>Contenu</th></tr></thead>
                    <tbody>
                        <tr v-for="s in sheets" :key="s.name">
                            <td><strong>{{ s.name }}</strong></td>
                            <td>{{ s.scope }}</td>
                            <td>{{ s.text }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="ins-export-note">Les montants sont en dollars (ou en euros) avec la devise sur chaque ligne, les dates à l’heure de Toronto. Chaque feuille est prête pour un tableau croisé dynamique.</p>
        </section>
    </AdminLayout>
</template>
