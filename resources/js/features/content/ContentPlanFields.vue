<script setup lang="ts">
import FormField from '@/components/shared/FormField.vue';
import { Input } from '@/components/ui/input';
import type { PlanOptions } from '@/types/content';
import { computed, ref } from 'vue';

/**
 * Title, planned time, theme, campaign, and topic of an item. Inactive themes and campaigns are offered only when
 * the item already has them, matching what the server accepts. With `newTheme` bound, a theme can also be added by
 * name: themes are labels (ADR-0017, ADR-0018).
 */
const props = defineProps<{
    idPrefix: string;
    options: PlanOptions;
    errors: Partial<Record<'title' | 'planned_at' | 'theme' | 'new_theme' | 'campaign' | 'topic', string>>;
    allowNewTheme?: boolean;
}>();
const NEW_THEME = '__new__';
const title = defineModel<string>('title', { required: true });
const plannedAt = defineModel<string>('plannedAt', { required: true });
const theme = defineModel<string>('theme', { required: true });
const campaign = defineModel<string>('campaign', { required: true });
const topic = defineModel<string>('topic', { required: true });
const newTheme = defineModel<string>('newTheme', { default: '' });
// Picking "Tema baru…" keeps the select's value local; the form sends the name, never the marker.
const choice = computed({
    get: () => (adding.value ? NEW_THEME : theme.value),
    set: (value: string) => {
        adding.value = value === NEW_THEME;
        theme.value = adding.value ? '' : value;
        if (!adding.value) newTheme.value = '';
    },
});
const adding = ref(false);

const initialTheme = theme.value;
const initialCampaign = campaign.value;
const themes = computed(() => props.options.themes.filter((t) => t.isActive || t.id === initialTheme));
const campaigns = computed(() => props.options.campaigns.filter((c) => c.isActive || c.id === initialCampaign));
const selectClass = 'h-11 w-full rounded-md border border-input bg-card px-3 text-sm aria-invalid:border-destructive';
</script>

<template>
    <div class="space-y-4">
        <FormField
            :id="`${idPrefix}-title`"
            v-slot="{ describedBy, invalid }"
            label="Judul kerja"
            :error="errors.title"
            hint="Untuk tim saja; tidak ikut diposting."
        >
            <Input
                :id="`${idPrefix}-title`"
                v-model="title"
                class="h-11"
                maxlength="160"
                autocomplete="off"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
            />
        </FormField>
        <FormField :id="`${idPrefix}-planned`" v-slot="{ describedBy, invalid }" label="Rencana posting (WIB)" :error="errors.planned_at">
            <Input :id="`${idPrefix}-planned`" v-model="plannedAt" type="datetime-local" class="h-11" :aria-describedby="describedBy" :aria-invalid="invalid" />
        </FormField>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField :id="`${idPrefix}-theme`" v-slot="{ describedBy, invalid }" label="Tema" :error="errors.theme">
                <select :id="`${idPrefix}-theme`" v-model="choice" :class="selectClass" :aria-describedby="describedBy" :aria-invalid="invalid">
                    <option value="">Tanpa tema</option>
                    <option v-for="option in themes" :key="option.id" :value="option.id">{{ option.name }}{{ option.isActive ? '' : ' (nonaktif)' }}</option>
                    <option v-if="allowNewTheme" :value="NEW_THEME">Tema baru…</option>
                </select>
            </FormField>
            <FormField
                v-if="adding"
                :id="`${idPrefix}-new-theme`"
                v-slot="{ describedBy, invalid }"
                label="Nama tema baru"
                :error="errors.new_theme"
                class="sm:col-span-2 sm:row-start-2"
            >
                <Input
                    :id="`${idPrefix}-new-theme`"
                    v-model="newTheme"
                    class="h-11"
                    maxlength="80"
                    autocomplete="off"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                />
            </FormField>
            <FormField :id="`${idPrefix}-campaign`" v-slot="{ describedBy, invalid }" label="Campaign" :error="errors.campaign">
                <select :id="`${idPrefix}-campaign`" v-model="campaign" :class="selectClass" :aria-describedby="describedBy" :aria-invalid="invalid">
                    <option value="">Tanpa campaign</option>
                    <option v-for="option in campaigns" :key="option.id" :value="option.id">{{ option.name }}{{ option.isActive ? '' : ' (nonaktif)' }}</option>
                </select>
            </FormField>
        </div>
        <FormField
            :id="`${idPrefix}-topic`"
            v-slot="{ describedBy, invalid }"
            label="Topik"
            :error="errors.topic"
            hint="Kata kunci singkat, misalnya SEO. Dipakai untuk memeriksa jarak pengulangan topik."
        >
            <Input
                :id="`${idPrefix}-topic`"
                v-model="topic"
                class="h-11"
                maxlength="80"
                autocomplete="off"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
            />
        </FormField>
    </div>
</template>
