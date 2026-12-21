<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { actionName, actionTone, ago, detailText, deviceText, formatDateTime } from "./format";

export type LogEntry = {
    id: number;
    action: string;
    date: string | null;
    member: { id: number; name: string | null } | null;
    ip: string | null;
    details: Record<string, unknown>;
    target: { type: "member" | "group"; id: number; name: string | null } | null;
};
withDefaults(defineProps<{ entries: LogEntry[]; compact?: boolean; empty?: string }>(), {
    compact: false,
    empty: "Rien dans le journal pour l’instant.",
});
</script>
<template>
    <p v-if="!entries.length" class="ins-empty">{{ empty }}</p>
    <ol v-else class="ins-log" :class="{ 'is-compact': compact }">
        <li v-for="e in entries" :key="e.id" :class="`tone-${actionTone(e.action)}`">
            <span class="ins-log-dot" aria-hidden="true" />
            <div class="ins-log-main">
                <p>
                    <strong>{{ actionName(e.action) }}</strong>
                    <template v-if="e.member">
                        ·
                        <Link :href="`/admin/members/${e.member.id}`" class="ins-name-link">{{ e.member.name ?? `Compte n° ${e.member.id}` }}</Link>
                    </template>
                    <template v-if="e.target">
                        →
                        <Link v-if="e.target.type === 'member'" :href="`/admin/members/${e.target.id}`" class="ins-name-link">{{ e.target.name ?? `compte n° ${e.target.id}` }}</Link>
                        <span v-else>{{ e.target.name ?? `groupe n° ${e.target.id}` }}</span>
                    </template>
                </p>
                <p v-if="detailText(e.details)" class="ins-log-detail">{{ detailText(e.details) }}</p>
                <p v-if="!compact && (e.ip || deviceText(e.details))" class="ins-log-meta">
                    <span v-if="e.ip">IP {{ e.ip }}</span><span v-if="e.ip && deviceText(e.details)"> · </span>{{ deviceText(e.details) }}
                </p>
            </div>
            <time :datetime="e.date ?? undefined" :title="formatDateTime(e.date)">{{ compact ? ago(e.date) : formatDateTime(e.date) }}</time>
        </li>
    </ol>
</template>
