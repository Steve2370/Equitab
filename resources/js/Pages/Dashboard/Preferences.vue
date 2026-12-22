<script setup lang="ts">
import { ref, computed } from "vue";
import { Head, router, usePage } from "@inertiajs/vue3";
import TwoFactorSettings from "@/Components/Dashboard/TwoFactorSettings.vue";
import DashboardLayout from "@/Layouts/DashboardLayout.vue";
import {
    User,
    Bell,
    Shield,
    KeyRound,
    Trash2,
    Camera,
    Check,
    AlertTriangle,
} from "lucide-vue-next";

interface Props {
    user: {
        name: string;
        username: string | null;
        avatar: string | null;
        email: string;
        has_password: boolean;
        locale: string;
        currency: string;
        timezone: string;
        notif_member_joined: boolean;
        notif_payment_received: boolean;
        notif_renewal_reminder: boolean;
        notif_payment_failed: boolean;
        show_real_name: boolean;
        allow_direct_contact: boolean;
    };
    twoFactor: { enabled: boolean; recoveryCodesLeft: number };
}

const props = defineProps<Props>();
const page = usePage();
const deleteError = computed(() => {
    const errors = page.props.errors as Record<string, string> | undefined;
    return errors?.password ?? errors?.confirmation ?? null;
});
const successMessage = computed(() => (page.props as any).flash?.success);

const activeTab = ref<"profile" | "notifications" | "privacy" | "security" | "danger">(
    "profile",
);

const tabs = [
    { key: "profile", label: "Profil public", icon: User },
    { key: "notifications", label: "Notifications", icon: Bell },
    { key: "privacy", label: "Confidentialité", icon: Shield },
    { key: "security", label: "Sécurité", icon: KeyRound },
    { key: "danger", label: "Danger", icon: Trash2 },
] as const;

const form = ref({
    username: props.user.username ?? "",
    locale: props.user.locale,
    currency: props.user.currency,
    timezone: props.user.timezone,
    notif_member_joined: props.user.notif_member_joined,
    notif_payment_received: props.user.notif_payment_received,
    notif_renewal_reminder: props.user.notif_renewal_reminder,
    notif_payment_failed: props.user.notif_payment_failed,
    show_real_name: props.user.show_real_name,
    allow_direct_contact: props.user.allow_direct_contact,
});

const deletePassword = ref("");
const isSaving = ref(false);
const isDeleting = ref(false);
const avatarPreview = ref<string | null>(props.user.avatar);
const avatarFile = ref<File | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);

function onAvatarChange(e: Event): void {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    avatarFile.value = file;
    avatarPreview.value = URL.createObjectURL(file);
}

function uploadAvatar(): void {
    if (!avatarFile.value) return;
    const formData = new FormData();
    formData.append("avatar", avatarFile.value);
    router.post("/dashboard/preferences/avatar", formData, {
        forceFormData: true,
        onSuccess: () => {
            avatarFile.value = null;
        },
    });
}

function savePreferences(): void {
    isSaving.value = true;
    router.patch("/dashboard/preferences", form.value, {
        onFinish: () => {
            isSaving.value = false;
        },
    });
}

function deleteAccount(): void {
    if (!deletePassword.value) return;
    isDeleting.value = true;
    router.delete("/dashboard/preferences/account", {
        // Un compte Google n'a pas de mot de passe : il confirme avec son courriel.
        data: props.user.has_password
            ? { password: deletePassword.value }
            : { confirmation: deletePassword.value },
        onFinish: () => {
            isDeleting.value = false;
        },
    });
}

</script>

<template>
    <Head title="Préférences - Equitab" />

    <DashboardLayout>
        <div class="eq-page-heading">
            <div>
                <p class="eq-eyebrow">À VOTRE FAÇON</p>
                <h1>Votre expérience.</h1>
                <p class="mt-1 text-sm text-gray-500">
                    Personnalisez votre expérience Equitab
                </p>
            </div>
        </div>

        <div
            v-if="successMessage"
            class="mb-4 rounded-xl border border-equitab-emerald/20 bg-equitab-emerald/5 p-4 text-sm font-medium text-equitab-emerald"
        >
            {{ successMessage }}
        </div>

        <div class="preferences-layout">
            <aside class="preferences-tabs">
                <nav aria-label="Rubriques des préférences">
                    <button
                        v-for="tab in tabs"
                        :key="tab.key"
                        :aria-pressed="activeTab === tab.key"
                        @click="activeTab = tab.key"
                        class="flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors"
                        :class="
                            activeTab === tab.key
                                ? tab.key === 'danger'
                                    ? 'bg-red-50 text-red-600'
                                    : 'bg-equitab-navy text-white'
                                : tab.key === 'danger'
                                  ? 'text-red-500 hover:bg-red-50'
                                  : 'text-gray-500 hover:bg-gray-50 hover:text-equitab-navy'
                        "
                    >
                        <component :is="tab.icon" class="h-4 w-4 shrink-0" />
                        {{ tab.label }}
                    </button>
                </nav>
            </aside>

            <div class="min-w-0 flex-1 space-y-4">
                <!-- Profil public -->
                <div v-if="activeTab === 'profile'" class="space-y-4">
                    <div class="rounded-xl border border-gray-100 bg-white p-6">
                        <h2 class="mb-5 font-semibold text-equitab-navy">
                            Avatar
                        </h2>

                        <div class="flex flex-wrap items-center gap-6">
                            <div
                                class="h-20 w-20 overflow-hidden rounded-full bg-equitab-navy/10 shrink-0"
                            >
                                <img
                                    v-if="avatarPreview"
                                    :src="avatarPreview"
                                    class="h-full w-full object-cover"
                                    alt="Avatar"
                                />
                                <span
                                    v-else
                                    class="flex h-full w-full items-center justify-center text-2xl font-bold text-equitab-navy"
                                >
                                    {{ user.name.charAt(0).toUpperCase() }}
                                </span>
                            </div>
                            <div class="space-y-2">
                                <p
                                    class="text-sm font-medium text-equitab-navy"
                                >
                                    {{ user.name }}
                                </p>
                                <p class="text-xs text-gray-400">
                                    JPG, PNG ou WebP · Max 2 Mo
                                </p>
                                <input
                                    ref="fileInput"
                                    id="avatar-upload"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    class="hidden"
                                    @change="onAvatarChange"
                                />
                                <button
                                    type="button"
                                    @click="fileInput?.click()"
                                    class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600 hover:border-equitab-emerald hover:text-equitab-emerald"
                                >
                                    <Camera class="h-3.5 w-3.5" />
                                    Choisir une photo
                                </button>
                                <button
                                    v-if="avatarFile"
                                    type="button"
                                    @click="uploadAvatar"
                                    class="ml-2 inline-flex items-center gap-1.5 rounded-lg bg-equitab-emerald px-3 py-1.5 text-xs font-medium text-white hover:bg-equitab-emerald-dark"
                                >
                                    <Check class="h-3.5 w-3.5" />
                                    Sauvegarder
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border border-gray-100 bg-white p-6">
                        <h2 class="mb-5 font-semibold text-equitab-navy">
                            Pseudo public
                        </h2>
                        <p class="mb-3 text-sm text-gray-500">
                            Votre pseudo est affiché à la place de votre vrai
                            nom dans les groupes publics.
                        </p>
                        <div class="flex flex-wrap items-center gap-3">
                            <div class="relative flex-1">
                                <span
                                    class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-gray-400"
                                    >@</span
                                >
                                <input
                                    aria-label="Pseudo public"
                                    v-model="form.username"
                                    type="text"
                                    placeholder="mon_pseudo"
                                    maxlength="30"
                                    class="w-full rounded-lg border border-gray-200 pl-7 pr-3 py-2.5 text-sm focus:border-equitab-emerald focus:outline-none"
                                />
                            </div>
                            <button
                                @click="savePreferences"
                                :disabled="isSaving"
                                class="rounded-lg bg-equitab-navy px-4 py-2.5 text-sm font-medium text-white hover:bg-equitab-navy-light disabled:opacity-60"
                            >
                                {{ isSaving ? "Sauvegarde..." : "Sauvegarder" }}
                            </button>
                        </div>
                    </div>
                </div>

                <div
                    v-if="activeTab === 'notifications'"
                    class="rounded-xl border border-gray-100 bg-white p-6"
                >
                    <h2 class="mb-5 font-semibold text-equitab-navy">
                        Notifications par email
                    </h2>

                    <div class="space-y-4">
                        <div
                            v-for="(label, key) in {
                                notif_member_joined:
                                    'Un membre rejoint votre groupe',
                                notif_payment_received: 'Un paiement est reçu',
                                notif_renewal_reminder:
                                    'Rappel avant renouvellement (3 jours)',
                                notif_payment_failed: 'Un paiement échoue',
                            }"
                            :key="key"
                            class="flex items-center justify-between rounded-lg border border-gray-100 p-4 cursor-pointer hover:bg-gray-50"
                        >
                            <span class="text-sm text-gray-700">{{
                                label
                            }}</span>
                            <button
                                type="button"
                                role="switch"
                                :aria-label="label"
                                :aria-checked="
                                    Boolean(form[key as keyof typeof form])
                                "
                                class="relative h-7 w-12 shrink-0 rounded-full transition-colors cursor-pointer"
                                :class="
                                    form[key as keyof typeof form]
                                        ? 'bg-equitab-emerald'
                                        : 'bg-gray-200'
                                "
                                @click="
                                    (form[
                                        key as keyof typeof form
                                    ] as boolean) = !(form[
                                        key as keyof typeof form
                                    ] as boolean)
                                "
                            >
                                <div
                                    class="absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform"
                                    :class="
                                        form[key as keyof typeof form]
                                            ? 'translate-x-5'
                                            : 'translate-x-0.5'
                                    "
                                />
                            </button>
                        </div>
                    </div>

                    <button
                        @click="savePreferences"
                        :disabled="isSaving"
                        class="mt-6 rounded-lg bg-equitab-navy px-4 py-2.5 text-sm font-medium text-white hover:bg-equitab-navy-light disabled:opacity-60"
                    >
                        {{ isSaving ? "Sauvegarde..." : "Sauvegarder" }}
                    </button>
                </div>

                <div
                    v-if="activeTab === 'privacy'"
                    class="rounded-xl border border-gray-100 bg-white p-6"
                >
                    <h2 class="mb-5 font-semibold text-equitab-navy">
                        Confidentialité
                    </h2>

                    <div class="space-y-4">
                        <div
                            v-for="(label, key) in {
                                show_real_name:
                                    'Afficher mon vrai nom dans les groupes publics',
                                allow_direct_contact:
                                    'Autoriser les membres à me contacter directement',
                            }"
                            :key="key"
                            class="flex items-center justify-between rounded-lg border border-gray-100 p-4 cursor-pointer hover:bg-gray-50"
                        >
                            <span class="text-sm text-gray-700">{{
                                label
                            }}</span>
                            <button
                                type="button"
                                role="switch"
                                :aria-label="label"
                                :aria-checked="
                                    Boolean(form[key as keyof typeof form])
                                "
                                class="relative h-7 w-12 shrink-0 rounded-full transition-colors cursor-pointer"
                                :class="
                                    form[key as keyof typeof form]
                                        ? 'bg-equitab-emerald'
                                        : 'bg-gray-200'
                                "
                                @click="
                                    (form[
                                        key as keyof typeof form
                                    ] as boolean) = !(form[
                                        key as keyof typeof form
                                    ] as boolean)
                                "
                            >
                                <div
                                    class="absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform"
                                    :class="
                                        form[key as keyof typeof form]
                                            ? 'translate-x-5'
                                            : 'translate-x-0.5'
                                    "
                                />
                            </button>
                        </div>
                    </div>

                    <button
                        @click="savePreferences"
                        :disabled="isSaving"
                        class="mt-6 rounded-lg bg-equitab-navy px-4 py-2.5 text-sm font-medium text-white hover:bg-equitab-navy-light disabled:opacity-60"
                    >
                        {{ isSaving ? "Sauvegarde..." : "Sauvegarder" }}
                    </button>
                </div>

                <TwoFactorSettings
                    v-if="activeTab === 'security'"
                    :has-password="props.user.has_password"
                    :enabled="props.twoFactor.enabled"
                    :recovery-codes-left="props.twoFactor.recoveryCodesLeft"
                />

                <div
                    v-if="activeTab === 'danger'"
                    class="rounded-xl border border-red-100 bg-white p-6"
                >
                    <div class="flex items-center gap-2 mb-5">
                        <AlertTriangle class="h-5 w-5 text-red-500" />
                        <h2 class="font-semibold text-red-600">
                            Zone de danger
                        </h2>
                    </div>

                    <p class="mb-4 text-sm text-gray-500">
                        La suppression de votre compte est irréversible. Vos
                        groupes seront fermés et tous vos abonnements Equitab
                        résiliés : plus aucun prélèvement ne sera fait.
                    </p>

                    <div class="rounded-xl border border-red-100 bg-red-50 p-4">
                        <p class="mb-3 text-sm font-medium text-red-700">
                            {{
                                props.user.has_password
                                    ? "Confirmez votre mot de passe pour supprimer votre compte"
                                    : "Saisissez votre adresse courriel pour supprimer votre compte"
                            }}
                        </p>
                        <input
                            :aria-label="props.user.has_password ? 'Mot de passe actuel pour confirmer la suppression' : 'Adresse courriel pour confirmer la suppression'"
                            v-model="deletePassword"
                            :type="props.user.has_password ? 'password' : 'email'"
                            :placeholder="props.user.has_password ? 'Votre mot de passe actuel' : props.user.email"
                            class="w-full rounded-lg border border-red-200 bg-white px-3 py-2.5 text-sm focus:border-red-400 focus:outline-none"
                        />
                        <p v-if="deleteError" class="mt-2 text-sm text-red-700" role="alert">
                            {{ deleteError }}
                        </p>
                        <button
                            @click="deleteAccount"
                            :disabled="isDeleting || !deletePassword"
                            class="mt-3 flex items-center gap-2 rounded-lg bg-red-500 px-4 py-2.5 text-sm font-medium text-white hover:bg-red-600 disabled:opacity-50"
                        >
                            <Trash2 class="h-4 w-4" />
                            {{
                                isDeleting
                                    ? "Suppression..."
                                    : "Supprimer définitivement mon compte"
                            }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </DashboardLayout>
</template>
<style scoped>
.preferences-layout {
    display: flex;
    gap: 28px;
}
.preferences-tabs {
    width: 185px;
    flex: none;
}
.preferences-tabs nav {
    display: grid;
    gap: 6px;
}
.preferences-tabs button {
    border-radius: 15px;
    font-size: 12px;
}
@media (max-width: 800px) {
    .preferences-layout {
        flex-direction: column;
    }
    .preferences-tabs {
        width: 100%;
    }
    .preferences-tabs nav {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }
    .preferences-tabs button {
        border: 1px solid #dce5df;
    }
    .p-6 {
        padding: 20px;
    }
}
</style>
