<script setup lang="ts">
import { nextTick, ref } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import GuestLayout from "@/Layouts/GuestLayout.vue";
import InputError from "@/Components/InputError.vue";

const useRecovery = ref(false);
const input = ref<HTMLInputElement | null>(null);
const form = useForm({ code: "" });

async function focusInput(): Promise<void> {
    await nextTick();
    input.value?.focus();
}

function toggle(): void {
    useRecovery.value = !useRecovery.value;
    form.reset();
    form.clearErrors();
    void focusInput();
}

function submit(): void {
    if (form.processing) return;
    form.post("/two-factor-challenge", {
        onError: () => {
            form.reset("code");
            void focusInput();
        },
    });
}
</script>

<template>
    <GuestLayout>
        <Head title="Vérification en deux étapes" />

        <h1 class="mb-4 text-2xl font-semibold text-equitab-navy">
            {{ useRecovery ? "Votre code de secours." : "Votre code de vérification." }}
        </h1>
        <p id="code-help" class="mb-6 text-sm leading-relaxed text-gray-600">
            {{
                useRecovery
                    ? "Entrez l’un des codes de secours que vous avez conservés. Chaque code ne sert qu’une fois."
                    : "Ouvrez votre application d’authentification et entrez le code à 6 chiffres affiché pour Equitab."
            }}
        </p>

        <form :aria-busy="form.processing" @submit.prevent="submit">
            <label for="code" class="mb-2 block text-sm font-medium text-equitab-navy">
                {{ useRecovery ? "Code de secours" : "Code à 6 chiffres" }}
            </label>
            <input
                id="code"
                ref="input"
                :key="useRecovery ? 'recovery' : 'totp'"
                v-model="form.code"
                type="text"
                :inputmode="useRecovery ? 'text' : 'numeric'"
                :autocomplete="useRecovery ? 'off' : 'one-time-code'"
                :maxlength="useRecovery ? 16 : 7"
                :placeholder="useRecovery ? 'ABCDE-FGHJK' : '123456'"
                autocapitalize="characters"
                spellcheck="false"
                required
                autofocus
                class="w-full border border-gray-200 px-4 text-lg tracking-[0.2em] focus:border-equitab-emerald focus:outline-none"
                :aria-invalid="!!form.errors.code"
                :aria-describedby="form.errors.code ? 'code-help code-error' : 'code-help'"
            />
            <InputError id="code-error" class="mt-2" role="alert" :message="form.errors.code" />

            <button
                type="submit"
                class="mt-6 w-full px-5 text-sm font-semibold disabled:opacity-60"
                :disabled="form.processing || !form.code"
            >
                {{ form.processing ? "Vérification…" : "Vérifier et me connecter" }}
            </button>
        </form>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-x-4 text-sm">
            <button
                type="button"
                class="min-h-11 cursor-pointer font-medium text-equitab-emerald underline underline-offset-4"
                @click="toggle"
            >
                {{ useRecovery ? "Utiliser mon application" : "Utiliser un code de secours" }}
            </button>
            <Link href="/login" class="inline-flex min-h-11 items-center text-gray-600 underline underline-offset-4">
                Recommencer
            </Link>
        </div>
        <p class="mt-4 text-xs leading-relaxed text-gray-600">
            Vous n’avez plus ni votre téléphone ni vos codes de secours ? Écrivez-nous à
            <a href="mailto:support@equitab.ca" class="underline underline-offset-4">support@equitab.ca</a>.
        </p>
    </GuestLayout>
</template>
