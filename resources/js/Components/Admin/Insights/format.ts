// Mise en forme des chiffres du tableau de bord admin (fr-CA, heure de Toronto).
export type Point = { key: string; value: number };
export type Slice = { label: string; value: number };

export const TIMEZONE = "America/Toronto";
const nf = new Intl.NumberFormat("fr-CA");

export function number(value: number | null | undefined): string {
    return value === null || value === undefined ? "—" : nf.format(value);
}

export function percent(value: number | null | undefined, digits = 1): string {
    if (value === null || value === undefined) return "—";
    return `${(value * 100).toLocaleString("fr-CA", { maximumFractionDigits: digits })} %`;
}

export function duration(seconds: number | null | undefined): string {
    if (seconds === null || seconds === undefined) return "—";
    if (seconds < 60) return `${Math.round(seconds)} s`;
    const m = Math.floor(seconds / 60);
    const s = Math.round(seconds % 60);
    if (m < 60) return s ? `${m} min ${s} s` : `${m} min`;
    return `${Math.floor(m / 60)} h ${m % 60} min`;
}

export type Variation = { text: string; trend: "up" | "down" | "flat"; good: boolean | null } | null;

/**
 * Variation par rapport à la période précédente. « inverse » : une baisse est
 * une bonne nouvelle (échecs, départs). « points » : écart en points de
 * pourcentage pour les taux.
 */
export function variation(current: number | null | undefined, previous: number | null | undefined, opts: { inverse?: boolean; points?: boolean } = {}): Variation {
    if (current === null || current === undefined || previous === null || previous === undefined) return null;
    const diff = current - previous;
    const trend = diff > 0 ? "up" : diff < 0 ? "down" : "flat";
    const good = trend === "flat" ? null : (trend === "up") !== Boolean(opts.inverse);
    if (opts.points) {
        const pts = (diff * 100).toLocaleString("fr-CA", { maximumFractionDigits: 1, signDisplay: "exceptZero" });
        return { text: `${pts} pt`, trend, good };
    }
    if (previous === 0) return current === 0 ? { text: "=", trend, good } : { text: "nouveau", trend, good };
    const pct = (diff / previous) * 100;
    return { text: `${pct.toLocaleString("fr-CA", { maximumFractionDigits: Math.abs(pct) < 10 ? 1 : 0, signDisplay: "exceptZero" })} %`, trend, good };
}

const dateTime = new Intl.DateTimeFormat("fr-CA", { timeZone: TIMEZONE, dateStyle: "medium", timeStyle: "short" });
const dateOnly = new Intl.DateTimeFormat("fr-CA", { timeZone: TIMEZONE, dateStyle: "medium" });
const relative = new Intl.RelativeTimeFormat("fr-CA", { numeric: "auto" });

export function formatDateTime(iso: string | null | undefined): string {
    return iso ? dateTime.format(new Date(iso)) : "—";
}

export function formatDate(iso: string | null | undefined): string {
    return iso ? dateOnly.format(new Date(iso)) : "—";
}

export function ago(iso: string | null | undefined, now = Date.now()): string {
    if (!iso) return "jamais";
    const seconds = Math.round((new Date(iso).getTime() - now) / 1000);
    const abs = Math.abs(seconds);
    if (abs < 60) return "à l’instant";
    if (abs < 3600) return relative.format(Math.round(seconds / 60), "minute");
    if (abs < 86400) return relative.format(Math.round(seconds / 3600), "hour");
    if (abs < 86400 * 30) return relative.format(Math.round(seconds / 86400), "day");
    return formatDate(iso);
}

/** Étiquette courte d'un point de série (« 2026-12-21 », « 2026-12-21T14:00 », « 2026-12 »). */
export function bucketLabel(key: string, long = false): string {
    if (/^\d{2}:\d{2}$/.test(key)) return key;
    const months = ["janv.", "févr.", "mars", "avr.", "mai", "juin", "juil.", "août", "sept.", "oct.", "nov.", "déc."];
    if (/^\d{4}-\d{2}$/.test(key)) {
        const [y, m] = key.split("-").map(Number);
        return long ? `${months[m - 1]} ${y}` : months[m - 1];
    }
    const hour = key.match(/T(\d{2}):/);
    const [, m, d] = key.slice(0, 10).split("-").map(Number);
    if (hour) return long ? `${d} ${months[m - 1]}, ${Number(hour[1])} h` : `${Number(hour[1])} h`;
    return `${d} ${months[m - 1]}`;
}

const regionNames = typeof Intl.DisplayNames === "function" ? new Intl.DisplayNames(["fr-CA"], { type: "region" }) : null;

export function countryName(code: string): string {
    if (!/^[A-Z]{2}$/.test(code)) return code === "?" ? "Inconnu" : code;
    try {
        return regionNames?.of(code) ?? code;
    } catch {
        return code;
    }
}

export const SOURCES: Record<string, string> = {
    direct: "Accès direct",
    recherche: "Moteurs de recherche",
    reseaux: "Réseaux sociaux",
    courriel: "Courriel",
    site: "Autres sites",
};

export function sourceName(key: string): string {
    if (key.startsWith("campagne:")) return `Campagne « ${key.slice(9)} »`;
    return SOURCES[key] ?? key;
}

export const DEVICES: Record<string, string> = { ordinateur: "Ordinateur", mobile: "Mobile", tablette: "Tablette" };

export const METHODS: Record<string, string> = {
    mot_de_passe: "Mot de passe",
    google: "Google",
    session: "Session reprise",
    inscription: "Après inscription",
    api: "Application (API)",
    oauth: "Autre fournisseur",
};

export const REASONS: Record<string, string> = {
    identifiants: "Identifiants incorrects",
    trop_de_tentatives: "Trop de tentatives",
    code_2fa: "Code de vérification refusé",
};

export const ACTIONS: Record<string, string> = {
    "connexion.reussie": "Connexion",
    "connexion.echec": "Connexion refusée",
    deconnexion: "Déconnexion",
    "compte.inscription": "Inscription",
    "compte.courriel_verifie": "Courriel vérifié",
    "compte.mot_de_passe_reinitialise": "Mot de passe réinitialisé",
    "compte.reinitialisation_demandee": "Réinitialisation demandée",
    "compte.mot_de_passe_modifie": "Mot de passe modifié",
    "compte.profil_modifie": "Profil modifié",
    "compte.preferences_modifiees": "Préférences modifiées",
    "compte.photo_modifiee": "Photo modifiée",
    "compte.2fa_activee": "Double authentification activée",
    "compte.2fa_desactivee": "Double authentification désactivée",
    "compte.2fa_codes_remplaces": "Codes de secours remplacés",
    "compte.supprime": "Compte supprimé par le membre",
    "compte.stripe_connect": "Configuration Stripe lancée",
    "compte.verification_identite": "Vérification d’identité lancée",
    "groupe.cree": "Groupe créé",
    "groupe.publie": "Brouillon publié",
    "groupe.modifie": "Groupe modifié",
    "groupe.ferme": "Groupe fermé",
    "groupe.supprime": "Groupe supprimé",
    "groupe.rejoint": "Groupe rejoint",
    "groupe.quitte": "Groupe quitté",
    "acces.identifiants_consultes": "Identifiants consultés",
    "acces.partage": "Accès partagé",
    "acces.retire": "Accès retiré",
    "paiement.abonnement_demande": "Abonnement demandé",
    "paiement.abonnement_confirme": "Abonnement confirmé",
    "paiement.demande": "Paiement lancé",
    "litige.ouvert": "Litige ouvert",
    "admin.utilisateur_supprime": "Admin : compte supprimé",
    "admin.utilisateur_suspendu": "Admin : compte suspendu",
    "admin.utilisateur_reactive": "Admin : compte réactivé",
    "admin.litige_traite": "Admin : litige traité",
    "admin.message_envoye": "Admin : message envoyé",
    "admin.2fa_reinitialisee": "Admin : double authentification retirée",
    "admin.fiche_consultee": "Admin : fiche consultée",
};

export const CATEGORY_NAMES: Record<string, string> = {
    connexion: "Connexions",
    compte: "Comptes",
    groupe: "Groupes",
    acces: "Accès aux services",
    paiement: "Paiements",
    litige: "Litiges",
    admin: "Administration",
};

export function actionName(action: string): string {
    return ACTIONS[action] ?? action;
}

/** Ton d'une action dans les listes : alerte, admin ou neutre. */
export function actionTone(action: string): "alert" | "admin" | "neutral" {
    if (action === "connexion.echec" || action === "litige.ouvert" || action === "compte.supprime") return "alert";
    if (action.startsWith("admin.")) return "admin";
    return "neutral";
}

/** Détails lisibles d'une ligne du journal (sans les infos d'appareil, affichées à part). */
export function detailText(details: Record<string, unknown>): string {
    const parts: string[] = [];
    const d = details;
    if (typeof d.methode === "string") parts.push(METHODS[d.methode] ?? d.methode);
    if (typeof d.raison === "string") parts.push(REASONS[d.raison] ?? d.raison);
    if (typeof d.courriel === "string") parts.push(d.courriel);
    if (typeof d.jours === "number") parts.push(`${d.jours} jour${d.jours > 1 ? "s" : ""}`);
    if (d.statut === "resolved_refund") parts.push("remboursé");
    if (d.statut === "resolved_rejected") parts.push("rejeté");
    if (d.destinataires === "tous") parts.push("à tous les membres");
    else if (typeof d.destinataires === "number") parts.push(`${d.destinataires} destinataire(s)`);
    if (Array.isArray(d.champs) && d.champs.length) parts.push(`champs : ${d.champs.join(", ")}`);
    if (typeof d.payment === "number") parts.push(`paiement n° ${d.payment}`);
    if (typeof d.dispute === "number") parts.push(`litige n° ${d.dispute}`);
    return parts.join(" · ");
}

export function deviceText(details: Record<string, unknown>): string {
    return [details.appareil && DEVICES[String(details.appareil)], details.navigateur, details.systeme, details.pays && countryName(String(details.pays))]
        .filter(Boolean).join(" · ");
}
