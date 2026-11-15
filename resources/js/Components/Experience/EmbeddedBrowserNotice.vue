<script setup lang="ts">
// Remplace le bouton Google dans les navigateurs de Facebook, Instagram, etc.
// Google y refuse la connexion : on oriente vers le courriel ou vers Safari / Chrome.
import { ref } from "vue";
import { Check, Copy, Info } from "lucide-vue-next";

defineProps<{ action: "register" | "login" }>();

const copied = ref(false);
const manualUrl = ref("");

async function copyLink(): Promise<void> {
    // Sans fbclid ni autres paramètres de suivi.
    const url = window.location.origin + window.location.pathname;
    try {
        await navigator.clipboard.writeText(url);
        copied.value = true;
        manualUrl.value = "";
    } catch {
        // Certains navigateurs intégrés refusent le presse-papiers :
        // on affiche l'adresse pour la copier à la main.
        manualUrl.value = url;
    }
}

function selectAll(event: FocusEvent): void {
    (event.target as HTMLInputElement).select();
}
</script>

<template>
    <div
        class="embedded-notice"
        role="note"
        aria-labelledby="embedded-notice-title"
    >
        <p id="embedded-notice-title" class="embedded-notice-title">
            <Info :size="16" aria-hidden="true" />Connexion Google indisponible
            ici
        </p>
        <p class="embedded-notice-text">
            Google bloque sa connexion dans les navigateurs de Facebook,
            Instagram et d’autres applications.
            {{
                action === "register" ? "Créez votre compte" : "Connectez-vous"
            }}
            avec votre courriel <span class="nowrap">ci-dessous</span>, ou
            ouvrez cette page dans Safari ou Chrome depuis le menu ⋯ de
            l’application.
        </p>
        <button type="button" class="embedded-notice-copy" @click="copyLink">
            <Check v-if="copied" :size="15" aria-hidden="true" /><Copy
                v-else
                :size="15"
                aria-hidden="true"
            />{{ copied ? "Lien copié" : "Copier le lien" }}
        </button>
        <span class="sr-only" aria-live="polite">{{
            copied ? "Lien copié" : ""
        }}</span>
        <input
            v-if="manualUrl"
            class="embedded-notice-url"
            type="text"
            readonly
            :value="manualUrl"
            aria-label="Adresse de la page à ouvrir dans Safari ou Chrome"
            @focus="selectAll"
        />
    </div>
</template>

<style scoped>
.embedded-notice {
    margin-top: 24px;
    padding: 14px 16px 16px;
    border: 1px solid #eadfbe;
    border-radius: 12px;
    background: #fbf7ec;
    color: #33301f;
}
.embedded-notice-title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 14px;
    font-weight: 600;
}
.embedded-notice-title svg {
    flex: none;
    color: #9a7b1c;
}
.embedded-notice-text {
    margin-top: 6px;
    font-size: 13px;
    line-height: 1.55;
    color: #5b5643;
}
.nowrap {
    white-space: nowrap;
}
.embedded-notice-copy {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    margin-top: 12px;
    padding: 0 16px;
    border: 1px solid #d9cfae;
    border-radius: 10px;
    background: #fff;
    color: #2b2a22;
    font-size: 13px;
    font-weight: 500;
}
.embedded-notice-copy:hover {
    border-color: #b9a96f;
}
.embedded-notice-copy:focus-visible,
.embedded-notice-url:focus-visible {
    outline: 2px solid #187a57;
    outline-offset: 2px;
}
.embedded-notice-url {
    display: block;
    width: 100%;
    min-height: 44px;
    margin-top: 10px;
    padding: 0 12px;
    border: 1px solid #d9cfae;
    border-radius: 10px;
    background: #fff;
    /* 16 px : évite le zoom automatique d'iOS au focus. */
    font-size: 16px;
}
@media (forced-colors: active) {
    .embedded-notice,
    .embedded-notice-copy,
    .embedded-notice-url {
        border: 1px solid CanvasText;
    }
}
</style>
