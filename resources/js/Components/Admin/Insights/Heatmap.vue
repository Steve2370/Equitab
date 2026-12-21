<script setup lang="ts">
import { computed } from "vue";
import { number } from "./format";

const props = defineProps<{ grid: number[][] }>();
const days = ["Lun.", "Mar.", "Mer.", "Jeu.", "Ven.", "Sam.", "Dim."];
const max = computed(() => Math.max(1, ...props.grid.flat()));
const total = computed(() => props.grid.flat().reduce((s, v) => s + v, 0));
// Une seule teinte, du clair au foncé (verts Equitab).
const steps = ["#eef4f0", "#cfe8da", "#9fd3b6", "#5fb38b", "#2c8f64", "#126344"];
function color(v: number) {
    if (!v) return steps[0];
    return steps[Math.min(steps.length - 1, 1 + Math.floor((v / max.value) * (steps.length - 1.01)))];
}
</script>
<template>
    <div class="ins-heat">
        <p v-if="!total" class="ins-empty">Pas encore de visites sur 30 jours.</p>
        <table v-else>
            <caption class="ins-sr-only">Pages vues par jour et par heure, 30 derniers jours</caption>
            <thead>
                <tr><th /><th v-for="h in 24" :key="h" scope="col"><span v-if="(h - 1) % 3 === 0">{{ h - 1 }} h</span></th></tr>
            </thead>
            <tbody>
                <tr v-for="(row, d) in grid" :key="d">
                    <th scope="row">{{ days[d] }}</th>
                    <td v-for="(v, h) in row" :key="h" :style="{ background: color(v) }" :title="`${days[d]} ${h} h : ${number(v)} page(s) vue(s)`">
                        <span class="ins-sr-only">{{ number(v) }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="total" class="ins-heat-legend" aria-hidden="true">Moins <i v-for="s in steps" :key="s" :style="{ background: s }" /> Plus</p>
    </div>
</template>
