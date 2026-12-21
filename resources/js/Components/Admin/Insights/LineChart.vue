<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { bucketLabel, number, type Point } from "./format";

export type Line = { name: string; points: Point[]; color?: string; dashed?: boolean };

const props = withDefaults(
    defineProps<{
        lines: Line[];
        label: string;
        height?: number;
        format?: (value: number) => string;
        area?: boolean;
    }>(),
    { height: 220, area: true },
);

// Pas de fonction par défaut dans withDefaults : selon le compilateur, elle
// serait appelée comme une fabrique au lieu d'être gardée telle quelle.
const fmt = (value: number) => (props.format ?? number)(value);
const box = ref<HTMLDivElement>();
const width = ref(640);
const hover = ref<number | null>(null);
let observer: ResizeObserver | null = null;
onMounted(() => {
    if (!box.value) return;
    width.value = box.value.clientWidth || 640;
    observer = new ResizeObserver(([entry]) => (width.value = Math.max(240, entry.contentRect.width)));
    observer.observe(box.value);
});
onBeforeUnmount(() => observer?.disconnect());

// Marge gauche à la mesure de l'étiquette la plus longue (montants en devise).
const pad = computed(() => ({ top: 14, right: 14, bottom: 26, left: Math.max(36, 12 + 6.2 * fmt(max.value).length) }));
const count = computed(() => Math.max(...props.lines.map((l) => l.points.length), 1));
const max = computed(() => {
    const m = Math.max(0, ...props.lines.flatMap((l) => l.points.map((p) => p.value)));
    if (m <= 4) return 4;
    const step = Math.pow(10, Math.floor(Math.log10(m)));
    return Math.ceil(m / step) * step;
});
const innerW = computed(() => width.value - pad.value.left - pad.value.right);
const innerH = computed(() => props.height - pad.value.top - pad.value.bottom);
const x = (i: number) => pad.value.left + (count.value <= 1 ? innerW.value / 2 : (i / (count.value - 1)) * innerW.value);
const y = (v: number) => pad.value.top + innerH.value - (v / max.value) * innerH.value;

const paths = computed(() =>
    props.lines.map((line, index) => {
        const pts = line.points.map((p, i) => `${x(i).toFixed(1)},${y(p.value).toFixed(1)}`);
        const d = pts.length ? `M${pts.join("L")}` : "";
        const fill = props.area && index === 0 && pts.length
            ? `${d}L${x(line.points.length - 1).toFixed(1)},${y(0)}L${x(0).toFixed(1)},${y(0)}Z`
            : "";
        return { d, fill, color: line.color ?? "#187a57", dashed: line.dashed };
    }),
);
const ticks = computed(() => [0, 0.5, 1].map((r) => ({ y: y(max.value * r), label: fmt(Math.round(max.value * r)) })));
const xLabels = computed(() => {
    const pts = props.lines[0]?.points ?? [];
    const every = Math.max(1, Math.ceil(pts.length / Math.max(2, Math.floor(innerW.value / 70))));
    return pts.map((p, i) => ({ i, text: bucketLabel(p.key) })).filter((p) => p.i % every === 0);
});

function move(event: PointerEvent) {
    const rect = (event.currentTarget as SVGElement).getBoundingClientRect();
    const rel = event.clientX - rect.left - pad.value.left;
    hover.value = Math.min(count.value - 1, Math.max(0, Math.round((rel / innerW.value) * (count.value - 1))));
}
const tooltip = computed(() => {
    if (hover.value === null) return null;
    const i = hover.value;
    const left = x(i);
    return {
        left: Math.min(Math.max(left, 90), width.value - 90),
        x: left,
        title: bucketLabel(props.lines[0]?.points[i]?.key ?? "", true),
        rows: props.lines.map((l) => ({ name: l.name, color: l.color ?? "#187a57", dashed: l.dashed, value: l.points[i] ? fmt(l.points[i].value) : "—" })),
    };
});
</script>

<template>
    <figure class="ins-chart" :aria-label="label">
        <div v-if="lines.length > 1" class="ins-legend" aria-hidden="true">
            <span v-for="l in lines" :key="l.name"><i :class="{ dashed: l.dashed }" :style="{ borderColor: l.color ?? '#187a57' }" />{{ l.name }}</span>
        </div>
        <div ref="box" class="ins-chart-box" :style="{ height: `${height}px` }">
            <svg :width="width" :height="height" role="img" :aria-label="label" @pointermove="move" @pointerleave="hover = null">
                <g class="ins-grid">
                    <g v-for="t in ticks" :key="t.y">
                        <line :x1="pad.left" :x2="width - pad.right" :y1="t.y" :y2="t.y" />
                        <text :x="pad.left - 8" :y="t.y + 3" text-anchor="end">{{ t.label }}</text>
                    </g>
                    <text v-for="l in xLabels" :key="l.i" :x="x(l.i)" :y="height - 6" text-anchor="middle">{{ l.text }}</text>
                </g>
                <path v-for="(p, i) in paths" v-show="p.fill" :key="`f${i}`" :d="p.fill" :fill="p.color" fill-opacity="0.08" />
                <path
                    v-for="(p, i) in [...paths].reverse()"
                    :key="`l${i}`"
                    :d="p.d"
                    fill="none"
                    :stroke="p.color"
                    stroke-width="2"
                    stroke-linejoin="round"
                    stroke-linecap="round"
                    :stroke-dasharray="p.dashed ? '4 4' : undefined"
                />
                <g v-if="tooltip">
                    <line class="ins-cross" :x1="tooltip.x" :x2="tooltip.x" :y1="pad.top" :y2="height - pad.bottom" />
                    <circle
                        v-for="(l, i) in lines"
                        :key="i"
                        :cx="tooltip.x"
                        :cy="y(l.points[hover!]?.value ?? 0)"
                        r="4"
                        :fill="l.color ?? '#187a57'"
                        stroke="white"
                        stroke-width="2"
                    />
                </g>
            </svg>
            <div v-if="tooltip" class="ins-tooltip" :style="{ left: `${tooltip.left}px` }">
                <strong>{{ tooltip.title }}</strong>
                <span v-for="r in tooltip.rows" :key="r.name"><i :class="{ dashed: r.dashed }" :style="{ borderColor: r.color }" />{{ r.name }} <b>{{ r.value }}</b></span>
            </div>
        </div>
        <table class="ins-sr-only">
            <caption>{{ label }}</caption>
            <thead>
                <tr><th scope="col">Période</th><th v-for="l in lines" :key="l.name" scope="col">{{ l.name }}</th></tr>
            </thead>
            <tbody>
                <tr v-for="(p, i) in lines[0]?.points ?? []" :key="p.key">
                    <th scope="row">{{ bucketLabel(p.key, true) }}</th>
                    <td v-for="l in lines" :key="l.name">{{ l.points[i] ? fmt(l.points[i].value) : "—" }}</td>
                </tr>
            </tbody>
        </table>
    </figure>
</template>
