<script setup lang="ts">
import DetailSheet from '@/components/shared/DetailSheet.vue';
import SeparatorDot from '@/components/shared/SeparatorDot.vue';
import { Button } from '@/components/ui/button';
import { useItemEvidence } from '@/composables/useItemEvidence';
import { formatTime, formatWeekday } from '@/lib/content';
import { routes } from '@/lib/routes';
import type { ProposalDetail, ProposalEntry } from '@/types/content';
import { ArrowTopRightOnSquareIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

/**
 * One Hermes weekly plan proposal (ADR-0019 §5), loaded when opened. Each entry is accepted as a Draft (created as the
 * signed-in person, with the entry's sources cited) or rejected. Every text here comes from Hermes and is untrusted:
 * it is rendered as plain text, never as HTML.
 */
const props = defineProps<{ proposalId: string }>();
const open = defineModel<boolean>('open', { default: false });
const proposal = useItemEvidence<ProposalDetail>(() => routes.contentProposal(props.proposalId), open);
const busy = ref<string | null>(null);

// The sheet refreshes itself after every successful visit while open (useItemEvidence).
function decide(url: string, key: string): void {
    busy.value = key;
    router.post(url, {}, { preserveScroll: true, onFinish: () => (busy.value = null) });
}

const decisionLabel: Record<Exclude<ProposalEntry['decision'], 'PENDING'>, string> = { ACCEPTED: 'Sudah jadi draft', REJECTED: 'Ditolak' };
</script>

<template>
    <DetailSheet
        v-model:open="open"
        title="Usulan Hermes"
        description="Jadikan draft usulan yang ingin Anda kerjakan. Draft dibuat atas nama Anda; usulan yang ditolak tidak membuat apa pun."
        :state="proposal.state.value"
        :error="proposal.error.value"
        testid="proposal-sheet"
        @retry="proposal.load()"
    >
        <div v-if="proposal.data.value" class="space-y-6">
            <section aria-labelledby="proposal-strategy" class="space-y-2">
                <h3 id="proposal-strategy" class="text-sm font-extrabold">{{ proposal.data.value.objective }}</h3>
                <p class="text-xs text-muted-foreground">{{ proposal.data.value.brand }}</p>
                <p class="text-sm whitespace-pre-line">{{ proposal.data.value.strategy }}</p>
                <details v-if="proposal.data.value.research.length" class="rounded-md bg-tint-50 px-3 py-2 text-sm">
                    <summary class="cursor-pointer font-bold">Riset yang dipakai ({{ proposal.data.value.research.length }})</summary>
                    <div v-for="run in proposal.data.value.research" :key="run.id" class="mt-2 space-y-1">
                        <p class="font-semibold">{{ run.query }}</p>
                        <p v-if="run.summary" class="whitespace-pre-line text-muted-foreground">{{ run.summary }}</p>
                    </div>
                </details>
            </section>

            <section aria-labelledby="proposal-entries" class="space-y-3 border-t border-border-strong pt-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="proposal-entries" class="text-sm font-extrabold">Usulan posting</h3>
                    <Button
                        v-if="proposal.data.value.status === 'PROPOSED' && proposal.data.value.pending > 0"
                        type="button"
                        variant="ghost"
                        class="h-11"
                        :disabled="busy !== null"
                        @click="decide(routes.contentProposalReject(proposal.data.value.id), 'all')"
                        >Tolak semua sisa</Button
                    >
                </div>
                <ol class="divide-y divide-border">
                    <li
                        v-for="entry in proposal.data.value.entries"
                        :key="entry.id"
                        class="space-y-2 py-3 first:pt-0"
                        :data-testid="`proposal-entry-${entry.id}`"
                    >
                        <p class="text-xs font-bold text-muted-foreground tabular">
                            {{ formatWeekday(entry.day) }}<SeparatorDot />{{ formatTime(entry.plannedAt) }}
                        </p>
                        <h4 class="text-sm font-extrabold break-words">{{ entry.title }}</h4>
                        <p class="text-sm break-words whitespace-pre-line">{{ entry.idea }}</p>
                        <p v-if="entry.theme || entry.campaign || entry.topic" class="text-xs text-muted-foreground">
                            <template v-if="entry.theme">Tema: {{ entry.theme }}</template
                            ><template v-if="entry.campaign"><SeparatorDot v-if="entry.theme" />Campaign: {{ entry.campaign }}</template
                            ><template v-if="entry.topic"><SeparatorDot v-if="entry.theme || entry.campaign" />Topik: {{ entry.topic }}</template>
                        </p>
                        <p v-if="entry.rationale" class="text-xs text-muted-foreground">Alasan: {{ entry.rationale }}</p>
                        <p v-for="warning in entry.warnings" :key="warning" class="flex items-start gap-1.5 text-xs font-semibold text-warning">
                            <ExclamationTriangleIcon class="mt-px size-3.5 shrink-0 stroke-2" aria-hidden="true" />{{ warning }}
                        </p>
                        <ul v-if="entry.sources.length" class="space-y-1">
                            <li v-for="source in entry.sources" :key="source.id">
                                <a
                                    :href="source.url"
                                    target="_blank"
                                    rel="noopener noreferrer nofollow"
                                    class="inline-flex items-center gap-1 text-xs font-bold break-words text-primary-text underline decoration-tint-300 decoration-2 underline-offset-4 hover:decoration-tint-600"
                                    >{{ source.title }}<ArrowTopRightOnSquareIcon class="size-3 shrink-0 stroke-2" aria-hidden="true" /><span class="sr-only">
                                        (tab baru, {{ source.domain }})</span
                                    ></a
                                >
                            </li>
                        </ul>
                        <div v-if="entry.decision === 'PENDING'" class="flex flex-wrap gap-2 pt-1">
                            <Button
                                type="button"
                                class="h-11"
                                :disabled="busy !== null"
                                :aria-label="`Jadikan draft: ${entry.title}`"
                                @click="decide(routes.contentProposalEntryAccept(proposal.data.value.id, entry.id), entry.id)"
                                >Jadikan draft</Button
                            >
                            <Button
                                type="button"
                                variant="outline"
                                class="h-11 border-input"
                                :disabled="busy !== null"
                                :aria-label="`Tolak: ${entry.title}`"
                                @click="decide(routes.contentProposalEntryReject(proposal.data.value.id, entry.id), entry.id)"
                                >Tolak</Button
                            >
                        </div>
                        <p v-else class="text-xs font-bold" :class="entry.decision === 'ACCEPTED' ? 'text-success' : 'text-muted-foreground'">
                            {{ decisionLabel[entry.decision] }}
                            <Link v-if="entry.item" :href="routes.contentItem(entry.item.id)" class="ml-1 text-primary-text underline underline-offset-4"
                                >Buka draft</Link
                            >
                        </p>
                    </li>
                </ol>
            </section>
        </div>
    </DetailSheet>
</template>
