<script setup lang="ts">
import axios from "axios";
import { computed, nextTick, ref } from "vue";
import { router } from "@inertiajs/vue3";
import { Check, Copy, Download, ShieldCheck, ShieldOff } from "lucide-vue-next";

const props = defineProps<{
    hasPassword: boolean;
    enabled: boolean;
    recoveryCodesLeft: number;
}>();

type Step = "idle" | "password" | "scan" | "codes" | "disable" | "renew";

const base = "/dashboard/preferences/two-factor";
const step = ref<Step>("idle");
const password = ref("");
const code = ref("");
const error = ref<string | null>(null);
const busy = ref(false);
const copied = ref<"secret" | "codes" | null>(null);
const setup = ref<{ secret: string; uri: string; qr: string } | null>(null);
const recoveryCodes = ref<string[]>([]);
const field = ref<HTMLInputElement | null>(null);

const groupedSecret = computed(() => setup.value?.secret.match(/.{1,4}/g)?.join(" ") ?? "");

async function go(next: Step): Promise<void> {
    step.value = next;
    password.value = "";
    code.value = "";
    error.value = null;
    copied.value = null;
    if (next === "idle") setup.value = null;
    await nextTick();
    field.value?.focus();
}

/** Appel JSON : le secret et les codes restent en mémoire, jamais dans l’historique du navigateur. */
async function send<T>(method: "post" | "delete", url: string, data: Record<string, string>): Promise<T | null> {
    if (busy.value) return null;
    busy.value = true;
    error.value = null;
    try {
        return (await axios.request<T>({ method, url, data, headers: { Accept: "application/json" } })).data;
    } catch (e: unknown) {
        const response = axios.isAxiosError<{ errors?: Record<string, string[]> }>(e) ? e.response : undefined;
        const message = Object.values(response?.data?.errors ?? {})[0]?.[0];
        if (message) error.value = message;
        else if (response?.status === 401 || response?.status === 419)
            error.value = "Votre session a expiré. Rechargez la page et reconnectez-vous.";
        else if (response?.status === 429) error.value = "Trop de demandes. Patientez une minute avant de réessayer.";
        else error.value = "La demande n’a pas abouti. Vérifiez votre connexion et réessayez.";
        code.value = "";
        return null;
    } finally {
        busy.value = false;
        if (error.value) {
            await nextTick();
            field.value?.focus();
        }
    }
}

async function start(): Promise<void> {
    if (props.hasPassword && step.value !== "password") return go("password");
    const data = await send<{ secret: string; uri: string; qr: string }>("post", base, { password: password.value });
    if (!data) return;
    setup.value = data;
    await go("scan");
}

async function confirm(): Promise<void> {
    const data = await send<{ recovery_codes: string[] }>("post", `${base}/confirm`, { code: code.value });
    if (data) await showCodes(data.recovery_codes);
}

async function renew(): Promise<void> {
    const data = await send<{ recovery_codes: string[] }>("post", `${base}/recovery-codes`, { code: code.value });
    if (data) await showCodes(data.recovery_codes);
}

async function disable(): Promise<void> {
    if (await send("delete", base, { code: code.value })) {
        await go("idle");
        router.reload({ only: ["twoFactor"] });
    }
}

async function showCodes(codes: string[]): Promise<void> {
    recoveryCodes.value = codes;
    setup.value = null;
    await go("codes");
    router.reload({ only: ["twoFactor"] });
}

async function finish(): Promise<void> {
    recoveryCodes.value = [];
    await go("idle");
}

async function copy(what: "secret" | "codes"): Promise<void> {
    try {
        await navigator.clipboard.writeText(what === "secret" ? (setup.value?.secret ?? "") : recoveryCodes.value.join("\n"));
        copied.value = what;
    } catch {
        error.value = "La copie n’a pas fonctionné. Sélectionnez le texte pour le copier.";
    }
}

function download(): void {
    const text = `Codes de secours Equitab\nChaque code ne sert qu’une fois.\n\n${recoveryCodes.value.join("\n")}\n`;
    const url = URL.createObjectURL(new Blob([text], { type: "text/plain;charset=utf-8" }));
    const link = document.createElement("a");
    link.href = url;
    link.download = "equitab-codes-de-secours.txt";
    link.click();
    URL.revokeObjectURL(url);
}
</script>

<template>
    <section class="two-factor rounded-xl border border-gray-100 bg-white p-6" aria-labelledby="two-factor-title">
        <div class="mb-3 flex flex-wrap items-center gap-3">
            <h2 id="two-factor-title" class="font-semibold text-equitab-navy">Double authentification</h2>
            <span
                class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium"
                :class="enabled ? 'border-equitab-emerald/30 text-equitab-emerald-dark' : 'border-gray-200 text-gray-600'"
            >
                <component :is="enabled ? ShieldCheck : ShieldOff" class="h-3.5 w-3.5" aria-hidden="true" />
                {{ enabled ? "Activée" : "Désactivée" }}
            </span>
        </div>

        <!-- Repos -->
        <template v-if="step === 'idle'">
            <template v-if="!enabled">
                <p class="text-sm leading-relaxed text-gray-600">
                    À chaque connexion, y compris avec Google, Equitab vous demandera un code à 6 chiffres généré par
                    votre téléphone. Même avec votre mot de passe, personne d’autre ne pourra entrer.
                </p>
                <p class="mt-2 text-sm leading-relaxed text-gray-600">
                    Il vous faut une application comme Google Authenticator, Microsoft Authenticator ou 1Password.
                </p>
                <p v-if="error" class="mt-3 text-sm text-red-700" role="alert">{{ error }}</p>
                <button type="button" class="eq-button mt-5" :disabled="busy" @click="start">
                    {{ busy ? "Préparation…" : "Activer" }}
                </button>
            </template>
            <template v-else>
                <p class="text-sm leading-relaxed text-gray-600">
                    Un code de votre application est demandé à chaque connexion.
                </p>
                <p class="mt-2 text-sm" :class="recoveryCodesLeft <= 2 ? 'font-medium text-red-700' : 'text-gray-600'">
                    {{
                        recoveryCodesLeft === 0
                            ? "Il ne vous reste aucun code de secours. Créez-en de nouveaux."
                            : `Codes de secours restants : ${recoveryCodesLeft}.`
                    }}
                </p>
                <div class="mt-5 flex flex-wrap gap-3">
                    <button type="button" class="eq-button eq-button-secondary" @click="go('renew')">Nouveaux codes de secours</button>
                    <button type="button" class="eq-button eq-button-secondary !text-red-700" @click="go('disable')">Désactiver</button>
                </div>
            </template>
        </template>

        <!-- Mot de passe -->
        <form v-else-if="step === 'password'" @submit.prevent="start">
            <label for="tf-password" class="mb-2 block text-sm text-gray-600">
                Confirmez votre mot de passe pour continuer.
            </label>
            <input
                id="tf-password"
                ref="field"
                v-model="password"
                type="password"
                autocomplete="current-password"
                required
                class="eq-input tf-input"
                :aria-invalid="!!error"
                :aria-describedby="error ? 'tf-error' : undefined"
            />
            <p v-if="error" id="tf-error" class="mt-2 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="submit" class="eq-button" :disabled="busy || !password">
                    {{ busy ? "Vérification…" : "Continuer" }}
                </button>
                <button type="button" class="eq-button eq-button-secondary" @click="go('idle')">Annuler</button>
            </div>
        </form>

        <!-- Code QR -->
        <form v-else-if="step === 'scan' && setup" @submit.prevent="confirm">
            <ol class="space-y-6 text-sm text-gray-600">
                <li>
                    <p class="font-medium text-equitab-navy">1. Scannez ce code avec votre application</p>
                    <div class="mt-3 flex flex-wrap items-center gap-6">
                        <img
                            :src="setup.qr"
                            width="200"
                            height="200"
                            class="rounded-xl border border-gray-200 bg-white"
                            alt="Code QR à scanner. La clé à saisir à la main est indiquée à côté."
                        />
                        <div class="min-w-0 max-w-xs flex-1 basis-56">
                            <p>
                                Sur ce téléphone ?
                                <a :href="setup.uri" class="font-medium text-equitab-emerald-dark underline underline-offset-4">
                                    Ouvrir mon application</a
                                >
                            </p>
                            <p class="mt-3">Ou entrez cette clé à la main :</p>
                            <p class="mt-1 select-all break-words font-mono text-sm text-equitab-navy">{{ groupedSecret }}</p>
                            <button type="button" class="eq-button eq-button-secondary mt-2" @click="copy('secret')">
                                <component :is="copied === 'secret' ? Check : Copy" class="h-4 w-4" aria-hidden="true" />
                                {{ copied === "secret" ? "Copiée" : "Copier la clé" }}
                            </button>
                        </div>
                    </div>
                </li>
                <li>
                    <label for="tf-code" class="block font-medium text-equitab-navy">
                        2. Entrez le code à 6 chiffres affiché
                    </label>
                    <input
                        id="tf-code"
                        ref="field"
                        v-model="code"
                        type="text"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        maxlength="7"
                        placeholder="123456"
                        required
                        class="eq-input tf-input tf-code mt-2"
                        :aria-invalid="!!error"
                        :aria-describedby="error ? 'tf-error' : undefined"
                    />
                    <p v-if="error" id="tf-error" class="mt-2 text-sm text-red-700" role="alert">{{ error }}</p>
                </li>
            </ol>
            <p class="mt-4 text-xs leading-relaxed text-gray-600">
                Par sécurité, vos autres appareils seront déconnectés d’Equitab.
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="submit" class="eq-button" :disabled="busy || !code">
                    {{ busy ? "Vérification…" : "Activer" }}
                </button>
                <button type="button" class="eq-button eq-button-secondary" @click="go('idle')">Annuler</button>
            </div>
        </form>

        <!-- Codes de secours, montrés une seule fois -->
        <div v-else-if="step === 'codes'">
            <p class="text-sm font-medium text-equitab-navy" role="status">Conservez ces codes de secours maintenant.</p>
            <p class="mt-2 text-sm leading-relaxed text-gray-600">
                Ils ne seront plus affichés. Si vous perdez votre téléphone, chacun permet de vous connecter une seule
                fois. Rangez-les ailleurs que sur ce téléphone.
            </p>
            <ul class="my-5 grid max-w-sm grid-cols-2 gap-x-6 gap-y-2 rounded-xl border border-gray-200 p-4 font-mono text-sm text-equitab-navy">
                <li v-for="item in recoveryCodes" :key="item" class="select-all">{{ item }}</li>
            </ul>
            <p v-if="error" class="mb-3 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="flex flex-wrap gap-3">
                <button type="button" class="eq-button eq-button-secondary" @click="copy('codes')">
                    <component :is="copied === 'codes' ? Check : Copy" class="h-4 w-4" aria-hidden="true" />
                    {{ copied === "codes" ? "Copiés" : "Copier" }}
                </button>
                <button type="button" class="eq-button eq-button-secondary" @click="download">
                    <Download class="h-4 w-4" aria-hidden="true" /> Télécharger
                </button>
                <button type="button" class="eq-button" @click="finish">J’ai conservé mes codes</button>
            </div>
        </div>

        <!-- Désactiver ou remplacer les codes : un code est exigé -->
        <form v-else @submit.prevent="step === 'disable' ? disable() : renew()">
            <label for="tf-code" class="mb-2 block text-sm leading-relaxed text-gray-600">
                {{
                    step === "disable"
                        ? "Pour désactiver la protection, entrez un code de votre application ou un code de secours."
                        : "Vos anciens codes de secours cesseront de fonctionner. Entrez un code de votre application pour en créer de nouveaux."
                }}
            </label>
            <input
                id="tf-code"
                ref="field"
                v-model="code"
                type="text"
                autocomplete="one-time-code"
                maxlength="16"
                placeholder="123456"
                required
                class="eq-input tf-input tf-code"
                :aria-invalid="!!error"
                :aria-describedby="error ? 'tf-error' : undefined"
            />
            <p v-if="error" id="tf-error" class="mt-2 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="submit" :class="step === 'disable' ? 'eq-button tf-danger' : 'eq-button'" :disabled="busy || !code">
                    {{ busy ? "Vérification…" : step === "disable" ? "Désactiver" : "Créer de nouveaux codes" }}
                </button>
                <button type="button" class="eq-button eq-button-secondary" @click="go('idle')">Annuler</button>
            </div>
        </form>
    </section>
</template>

<style scoped>
.tf-danger,
.tf-danger:hover {
    background: #b91c1c;
}
.tf-input {
    display: block;
    max-width: 320px;
    font-size: 16px;
}
.tf-code {
    letter-spacing: 0.15em;
}
@media (max-width: 800px) {
    .two-factor {
        padding: 20px;
    }
}
</style>
