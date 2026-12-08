<script setup lang="ts">
// Pages d'erreur (rendues en production pour 403, 404, 419, 500 et 503).
// Illustrations « Teal Spot » aux verts Equitab : le disque d'abonnement auquel il manque une part (404),
// ou dont les parts sont sorties de leur place (500). Elles flottent doucement, sauf si l'utilisateur
// a demandé moins d'animations. Aucune donnée partagée n'est nécessaire : la page doit s'afficher
// même quand le reste de l'application a un problème.
import { computed, ref } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import { ArrowLeft, ArrowUpRight, RotateCcw } from "lucide-vue-next";
import EquitabWordmark from "@/Components/Experience/EquitabWordmark.vue";
import missingPart from "../../svg/errors/404.svg?raw";
import scatteredParts from "../../svg/errors/500.svg?raw";

const props = defineProps<{ status: number }>();

type Action = "home" | "services" | "back" | "retry";
interface ErrorPage {
    eyebrow: string;
    title: string;
    accent: string;
    description: string;
    art: "missing" | "scattered";
    actions: Action[];
}

const pages: Record<number, ErrorPage> = {
    403: {
        eyebrow: "Erreur 403",
        title: "Cette part ne vous",
        accent: "est pas réservée.",
        description:
            "Vous n’avez pas les permissions nécessaires pour accéder à cette page.",
        art: "missing",
        actions: ["home", "back"],
    },
    404: {
        eyebrow: "Erreur 404",
        title: "Il manque",
        accent: "une part.",
        description:
            "La page que vous cherchez n’existe pas ou a été déplacée. Le reste d’Equitab, lui, est bien là.",
        art: "missing",
        actions: ["home", "services", "back"],
    },
    419: {
        eyebrow: "Session expirée",
        title: "La page a",
        accent: "pris une pause.",
        description:
            "Votre session a expiré. Rafraîchissez la page pour continuer.",
        art: "missing",
        actions: ["retry", "home"],
    },
    500: {
        eyebrow: "Erreur 500",
        title: "Un petit pépin",
        accent: "de notre côté.",
        description:
            "Ce n’est pas vous, c’est nous. Réessayez dans un instant. Si le problème continue, écrivez-nous à support@equitab.ca.",
        art: "scattered",
        actions: ["retry", "home"],
    },
    503: {
        eyebrow: "Maintenance",
        title: "On peaufine",
        accent: "Equitab.",
        description:
            "Le site est en maintenance pour quelques minutes. Merci de votre patience.",
        art: "scattered",
        actions: ["retry"],
    },
};

const page = computed(() => pages[props.status] ?? pages[500]);
const artSvg = computed(() =>
    page.value.art === "missing" ? missingPart : scatteredParts,
);

function retry(): void {
    window.location.reload();
}
function goBack(): void {
    if (window.history.length > 1) window.history.back();
    else window.location.href = "/";
}

// Léger effet de profondeur : l'illustration suit le pointeur (souris seulement).
const tilt = ref({ "--px": "0", "--py": "0" });
function follow(event: PointerEvent): void {
    if (event.pointerType !== "mouse") return;
    const box = (event.currentTarget as HTMLElement).getBoundingClientRect();
    tilt.value = {
        "--px": ((event.clientX - box.left) / box.width - 0.5).toFixed(3),
        "--py": ((event.clientY - box.top) / box.height - 0.5).toFixed(3),
    };
}
function rest(): void {
    tilt.value = { "--px": "0", "--py": "0" };
}
</script>

<template>
    <Head :title="page.eyebrow" />

    <div class="eq-experience error-page">
        <header class="error-header eq-container">
            <Link href="/" aria-label="Equitab - accueil"><EquitabWordmark /></Link>
        </header>

        <main class="error-main eq-container">
            <section class="error-copy">
                <p class="eq-eyebrow error-eyebrow eq-reveal" style="--reveal-index: 0">
                    <span aria-hidden="true" />{{ page.eyebrow }}
                </p>
                <h1 class="eq-title eq-reveal" style="--reveal-index: 1">
                    {{ page.title }} <em>{{ page.accent }}</em>
                </h1>
                <p class="error-text eq-reveal" style="--reveal-index: 2">
                    {{ page.description }}
                </p>
                <div class="error-actions eq-reveal" style="--reveal-index: 3">
                    <template v-for="(action, i) in page.actions" :key="action">
                        <button
                            v-if="action === 'retry'"
                            type="button"
                            class="eq-button"
                            :class="{ 'eq-button-secondary': i > 0 }"
                            @click="retry"
                        >
                            <RotateCcw :size="16" aria-hidden="true" />Réessayer
                        </button>
                        <Link
                            v-else-if="action === 'home'"
                            href="/"
                            class="eq-button"
                            :class="{ 'eq-button-secondary': i > 0 }"
                            >Retour à l’accueil<ArrowUpRight :size="16" aria-hidden="true"
                        /></Link>
                        <Link
                            v-else-if="action === 'services'"
                            href="/services"
                            class="eq-button eq-button-secondary"
                            >Voir les services</Link
                        >
                        <button
                            v-else-if="action === 'back'"
                            type="button"
                            class="eq-link error-back"
                            @click="goBack"
                        >
                            <ArrowLeft :size="15" aria-hidden="true" />Page précédente
                        </button>
                    </template>
                </div>
            </section>

            <div
                class="error-art eq-reveal"
                :class="`is-${page.art}`"
                style="--reveal-index: 1"
                :style="tilt"
                aria-hidden="true"
                @pointermove="follow"
                @pointerleave="rest"
                v-html="artSvg"
            />
        </main>

        <footer class="error-footer eq-container">
            Une question ?
            <a href="mailto:support@equitab.ca">support@equitab.ca</a>
        </footer>
    </div>
</template>

<style scoped>
.error-page {
    display: flex;
    flex-direction: column;
    min-height: 100dvh;
}
.error-header {
    padding-block: 28px 0;
}
.error-main {
    flex: 1;
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr);
    align-items: center;
    gap: clamp(32px, 6vw, 88px);
    padding-block: 40px;
}
.error-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    color: var(--color-eq-green);
}
.error-eyebrow span {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--color-eq-brand);
}
h1 {
    margin-top: 18px;
    font-size: clamp(40px, 5.2vw, 68px);
    font-weight: 500;
}
h1 em {
    display: block;
    font-family: Georgia, serif;
    font-weight: 400;
    letter-spacing: -0.035em;
    color: var(--color-eq-green);
}
.error-text {
    max-width: 460px;
    margin-top: 22px;
    font-size: 16px;
    line-height: 1.65;
    color: var(--color-eq-muted);
}
.error-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px 14px;
    margin-top: 34px;
}
.error-back {
    min-height: 44px;
    padding-inline: 6px;
    background: none;
    border: 0;
    cursor: pointer;
}
.error-art {
    border-radius: 32px;
    background: #e4ece7;
    overflow: hidden;
}
.error-art :deep(svg) {
    display: block;
    width: 100%;
    height: auto;
}
/* le fond de l'illustration est porté par le panneau */
.error-art :deep([id$="-bg"]) {
    fill: transparent;
}
.error-footer {
    padding-block: 0 28px;
    font-size: 13px;
    color: var(--color-eq-muted);
}
.error-footer a {
    color: var(--color-eq-green);
    font-weight: 600;
}

@media (prefers-reduced-motion: no-preference) {
    /* la pièce flotte, l'autre suit plus lentement, les étincelles scintillent */
    .error-art :deep(#e4-float) {
        animation: error-bob 3.2s ease-in-out infinite;
    }
    /* la clé hésite : elle flotte en se balançant */
    .error-art :deep(#e5-float) {
        transform-box: fill-box;
        transform-origin: center;
        animation: error-bob-tilt 3.2s ease-in-out infinite;
    }
    .error-art :deep(#e4-float2),
    .error-art :deep(#e5-float2) {
        animation: error-bob 4.4s ease-in-out -1.2s infinite;
    }
    .error-art :deep(#e5-part-0) {
        animation: error-bob 3.6s ease-in-out -0.6s infinite;
    }
    .error-art :deep(#e5-part-2) {
        animation: error-bob-small 4.2s ease-in-out -2s infinite;
    }
    .error-art :deep([id$="-spark"] path) {
        transform-box: fill-box;
        transform-origin: center;
        animation: error-twinkle 2.2s ease-in-out infinite;
    }
    .error-art :deep([id$="-spark"] path:nth-child(2)) {
        animation-delay: -0.8s;
    }
    .error-art :deep([id$="-spark"] path:nth-child(3)) {
        animation-delay: -1.5s;
    }
    /* profondeur au pointeur : les pièces bougent plus que le disque */
    .error-art :deep([id$="-scene"]) {
        translate: calc(var(--px) * -6px) calc(var(--py) * -4px);
        transition: translate 0.4s cubic-bezier(0.22, 0.61, 0.36, 1);
    }
    .error-art :deep([id$="-float"]),
    .error-art :deep([id$="-float2"]) {
        translate: calc(var(--px) * 14px) calc(var(--py) * 10px);
        transition: translate 0.4s cubic-bezier(0.22, 0.61, 0.36, 1);
    }
}
@keyframes error-bob {
    0%,
    100% {
        transform: translateY(0);
    }
    50% {
        transform: translateY(-9px);
    }
}
@keyframes error-bob-small {
    0%,
    100% {
        transform: translateY(0);
    }
    50% {
        transform: translateY(-4px);
    }
}
@keyframes error-bob-tilt {
    0%,
    100% {
        transform: translateY(0) rotate(0deg);
    }
    25% {
        transform: translateY(-5px) rotate(-8deg);
    }
    50% {
        transform: translateY(-9px) rotate(0deg);
    }
    75% {
        transform: translateY(-5px) rotate(6deg);
    }
}
@keyframes error-twinkle {
    0%,
    100% {
        transform: scale(1);
    }
    50% {
        transform: scale(0.5);
    }
}

@media (max-width: 860px) {
    .error-main {
        grid-template-columns: 1fr;
        gap: 28px;
        padding-block: 24px 32px;
    }
    .error-art {
        order: -1;
        border-radius: 24px;
    }
    .error-actions :deep(.eq-button) {
        flex: 1 1 auto;
    }
}
</style>
