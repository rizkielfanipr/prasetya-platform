<script setup lang="ts">
import SeparatorDot from '@/components/shared/SeparatorDot.vue';
import { Button } from '@/components/ui/button';
import ContentProposalSheet from '@/features/content/ContentProposalSheet.vue';
import { formatDate } from '@/lib/format';
import type { ProposalSummary } from '@/types/content';
import { SparklesIcon } from '@heroicons/vue/24/outline';
import { ref } from 'vue';

/**
 * Usulan Hermes (ADR-0019 §5): weekly plans Hermes proposed that still wait for a person, on top of the Kalender
 * whatever month is shown. Nothing becomes content until someone accepts an entry in the sheet.
 */
defineProps<{ proposals: ProposalSummary[] }>();

const openId = ref<string | null>(null);
const open = ref(false);

function review(id: string): void {
    openId.value = id;
    open.value = true;
}
</script>

<template>
    <section v-if="proposals.length" class="rounded-xl bg-tint-50 px-5 py-4" aria-labelledby="hermes-proposals" data-testid="hermes-proposals">
        <h2 id="hermes-proposals" class="flex items-center gap-2 text-sm font-extrabold">
            <SparklesIcon class="size-4 stroke-2 text-primary-text" aria-hidden="true" />Usulan Hermes ({{ proposals.length }})
        </h2>
        <p class="text-[13px] text-muted-foreground">Rencana mingguan dari Hermes. Hanya usulan yang Anda jadikan draft yang masuk ke Kalender.</p>
        <ul class="mt-2 divide-y divide-border">
            <li v-for="proposal in proposals" :key="proposal.id" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-2.5">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-bold break-words">{{ proposal.objective }}</p>
                    <p class="text-xs text-muted-foreground tabular">
                        {{ proposal.brand }}<SeparatorDot />{{ formatDate(`${proposal.weekStart}T00:00:00+07:00`) }} –
                        {{ formatDate(`${proposal.weekEnd}T00:00:00+07:00`) }}<SeparatorDot />{{ proposal.pending }} dari {{ proposal.total }} menunggu
                    </p>
                </div>
                <Button type="button" variant="outline" class="h-11 border-input" @click="review(proposal.id)">Tinjau usulan</Button>
            </li>
        </ul>
    </section>
    <!-- Outside the section: deciding the last entry closes the proposal, and the sheet must stay until it is closed. -->
    <ContentProposalSheet v-if="openId" v-model:open="open" :proposal-id="openId" />
</template>
