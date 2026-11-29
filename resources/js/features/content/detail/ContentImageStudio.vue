<script setup lang="ts">
import StatusBadge from '@/components/shared/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { imageGenerationStatuses } from '@/lib/content';
import { formatCurrency } from '@/lib/format';
import { routes } from '@/lib/routes';
import type { ContentItem, ContentRevision, ImageSlot, ItemImages } from '@/types/content';
import { router } from '@inertiajs/vue3';
import { ChevronDownIcon, PhotoIcon } from '@heroicons/vue/24/outline';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';

/**
 * Buat gambar (ADR-0022): a brand template carries every word and the logo; an optional AI background fills the
 * picture. The result is candidates only. A person chooses one with "Pakai gambar ini", which saves it like an upload.
 * `prepare` saves unsaved edits first and answers the revision to work from (null when saving failed).
 */
const props = withDefaults(defineProps<{ item: ContentItem; revision: ContentRevision; images: ItemImages; prepare?: () => Promise<string | null> }>(), {
    prepare: undefined,
});

const POLL_MS = 3000;
const open = ref(false);
const submitting = ref(false);
const choosing = ref<string | null>(null);
const announcement = ref('');
const templateCode = ref(props.images.templates[0]?.code ?? '');
const withBackground = ref(true);
const visualDirection = ref(props.images.defaults.visualDirection ?? '');
const text = reactive<Record<string, string>>({
    eyebrow: '',
    headline: props.images.defaults.headline,
    emphasis: '',
    subline: '',
    cta: props.images.ctas[0] ?? '',
});
const points = ref<string[]>(['', '', '']);

const template = computed(() => props.images.templates.find((t) => t.code === templateCode.value) ?? null);
const usesBackground = computed(() => template.value?.background === 'REQUIRED' || (template.value?.background === 'OPTIONAL' && withBackground.value));
const blockedReason = computed(() => props.images.unavailableReason ?? (usesBackground.value ? props.images.backgroundUnavailableReason : null));
const current = computed(() => props.images.current);
const active = computed(() => current.value?.status === 'QUEUED' || current.value?.status === 'RUNNING');
const listSlot = computed<ImageSlot | null>(() => template.value?.slots.find((s) => s.kind === 'list') ?? null);

let timer: number | null = null;
function stopPolling(): void {
    if (timer !== null) window.clearInterval(timer);
    timer = null;
}
watch(
    active,
    (running, wasRunning) => {
        stopPolling();
        if (running) {
            announcement.value = 'Gambar sedang dibuat.';
            timer = window.setInterval(() => router.reload({ only: ['images'] }), POLL_MS);
        } else if (wasRunning && current.value) {
            announcement.value = imageGenerationStatuses[current.value.status].label;
        }
    },
    { immediate: true },
);
onBeforeUnmount(stopPolling);

function addPoint(): void {
    if (points.value.length < (listSlot.value?.items?.[1] ?? 5)) points.value.push('');
}

async function generate(): Promise<void> {
    if (!template.value) return;
    submitting.value = true;
    const revision = props.prepare ? await props.prepare() : props.revision.id;
    if (revision === null) {
        submitting.value = false;
        return;
    }
    const names = template.value.slots.map((s) => s.name);
    const payload: Record<string, string | string[]> = {};
    for (const name of names) payload[name] = name === 'points' ? points.value : (text[name] ?? '');
    router.post(
        routes.contentImages(props.item.id),
        { revision, template: template.value.code, text: payload, visual_direction: visualDirection.value || null, with_background: usesBackground.value },
        { preserveScroll: true, onSuccess: () => (open.value = false), onFinish: () => (submitting.value = false) },
    );
}

async function use(candidateId: string): Promise<void> {
    choosing.value = candidateId;
    const revision = props.prepare ? await props.prepare() : props.revision.id;
    if (revision === null) {
        choosing.value = null;
        return;
    }
    router.post(routes.contentImageCandidateUse(candidateId), { revision }, { preserveScroll: true, onFinish: () => (choosing.value = null) });
}
</script>

<template>
    <section aria-labelledby="image-studio-title" class="space-y-3" data-testid="image-studio">
        <div class="flex flex-wrap items-center gap-2">
            <h3 id="image-studio-title" class="sr-only">Buat gambar</h3>
            <Button
                type="button"
                variant="secondary"
                class="h-11 gap-2"
                :disabled="images.unavailableReason !== null || active"
                :aria-busy="active"
                aria-controls="image-studio-form"
                :aria-expanded="open"
                @click="open = !open"
            >
                <PhotoIcon class="size-4 stroke-2" aria-hidden="true" />{{ active ? 'Gambar sedang dibuat…' : 'Buat gambar dari template'
                }}<ChevronDownIcon
                    class="size-4 stroke-2 transition-transform motion-reduce:transition-none"
                    :class="{ 'rotate-180': open }"
                    aria-hidden="true"
                />
            </Button>
        </div>
        <p v-if="images.unavailableReason" class="text-xs text-muted-foreground">{{ images.unavailableReason }}</p>
        <p v-else class="text-xs text-muted-foreground">
            Template brand memuat semua tulisan dan logo; latar dari AI tanpa teks. Hasilnya kandidat, Anda yang memilih.
        </p>

        <form v-show="open && images.unavailableReason === null" id="image-studio-form" class="space-y-4 rounded-lg bg-tint-50 p-3" @submit.prevent="generate">
            <fieldset class="space-y-2">
                <legend class="text-sm font-semibold">Template</legend>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <label
                        v-for="option in images.templates"
                        :key="option.code"
                        class="cursor-pointer space-y-1 rounded-lg border bg-background p-2 has-[:checked]:border-primary has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-ring"
                    >
                        <input v-model="templateCode" type="radio" name="image-template" :value="option.code" class="sr-only" />
                        <img
                            :src="option.preview"
                            :alt="`Contoh template ${option.label}`"
                            width="432"
                            height="540"
                            class="aspect-[4/5] w-full rounded object-cover"
                        />
                        <span class="block text-sm font-semibold">{{ option.label }}</span>
                        <span class="block text-xs text-muted-foreground">{{ option.description }}</span>
                    </label>
                </div>
            </fieldset>

            <div v-if="template" class="grid gap-3">
                <template v-for="slot in template.slots" :key="slot.name">
                    <div v-if="slot.kind === 'text'" class="space-y-1.5">
                        <label :for="`image-slot-${slot.name}`" class="text-sm font-semibold">{{ slot.label }}{{ slot.required ? ' *' : '' }}</label>
                        <Input :id="`image-slot-${slot.name}`" v-model="text[slot.name]" :maxlength="slot.max" :required="slot.required" class="h-11" />
                    </div>
                    <div v-else-if="slot.kind === 'cta'" class="space-y-1.5">
                        <label :for="`image-slot-${slot.name}`" class="text-sm font-semibold">{{ slot.label }} *</label>
                        <select
                            v-if="images.ctas.length"
                            :id="`image-slot-${slot.name}`"
                            v-model="text.cta"
                            class="h-11 w-full rounded-md border bg-background px-3 text-sm"
                        >
                            <option v-for="cta in images.ctas" :key="cta" :value="cta">{{ cta }}</option>
                        </select>
                        <Input v-else :id="`image-slot-${slot.name}`" v-model="text.cta" :maxlength="slot.max" required class="h-11" />
                    </div>
                    <fieldset v-else class="space-y-2">
                        <legend class="text-sm font-semibold">{{ slot.label }} ({{ slot.items?.[0] }}–{{ slot.items?.[1] }}) *</legend>
                        <Input
                            v-for="(_, index) in points"
                            :key="index"
                            v-model="points[index]"
                            :aria-label="`Poin ${index + 1}`"
                            :maxlength="slot.max"
                            class="h-11"
                        />
                        <Button v-if="points.length < (slot.items?.[1] ?? 5)" type="button" variant="ghost" class="h-11" @click="addPoint">Tambah poin</Button>
                    </fieldset>
                </template>

                <div v-if="template.background === 'OPTIONAL'" class="flex min-h-11 items-center gap-2">
                    <Checkbox id="image-with-background" :model-value="withBackground" @update:model-value="withBackground = $event === true" />
                    <label for="image-with-background" class="cursor-pointer text-sm">Pakai gambar AI</label>
                </div>
                <div v-if="usesBackground" class="space-y-1.5">
                    <label for="image-visual-direction" class="text-sm font-semibold">Arahan visual untuk gambar AI *</label>
                    <Textarea id="image-visual-direction" v-model="visualDirection" :rows="2" :maxlength="1000" aria-describedby="image-visual-hint" />
                    <p id="image-visual-hint" class="text-xs text-muted-foreground">
                        Gambarkan suasana atau objeknya saja. AI diminta tidak menulis teks atau logo; tulisan berasal dari template.
                    </p>
                </div>

                <p class="text-xs text-muted-foreground" data-testid="image-cost">
                    <template v-if="usesBackground">
                        {{ images.candidatesPerRequest }} kandidat, sekitar {{ formatCurrency(images.costPerRequestRupiah) }}. Terpakai bulan ini
                        {{ formatCurrency(images.budget.spentRupiah) }} dari {{ formatCurrency(images.budget.limitRupiah) }}.
                    </template>
                    <template v-else>Satu gambar dari template saja, tanpa biaya AI.</template>
                </p>
                <p v-if="blockedReason" role="alert" class="text-xs font-medium text-danger">{{ blockedReason }}</p>
                <div>
                    <Button type="submit" class="h-11" :disabled="submitting || blockedReason !== null" :aria-busy="submitting">Buat gambar</Button>
                </div>
            </div>
        </form>

        <div v-if="current" class="space-y-2" data-testid="image-candidates">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <StatusBadge :status="imageGenerationStatuses[current.status]" />
                <span v-if="current.costRupiah > 0" class="text-muted-foreground">Biaya {{ formatCurrency(current.costRupiah) }}</span>
                <span v-if="current.errorMessage" class="text-danger">{{ current.errorMessage }}</span>
            </div>
            <ul v-if="current.candidates.length" class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <li v-for="candidate in current.candidates" :key="candidate.id" class="space-y-2">
                    <img
                        :src="candidate.url"
                        :alt="`Kandidat gambar ${candidate.position}`"
                        width="1080"
                        height="1350"
                        class="aspect-[4/5] w-full rounded-lg border object-cover"
                    />
                    <Button
                        type="button"
                        :variant="candidate.chosen ? 'ghost' : 'secondary'"
                        class="h-11 w-full"
                        :disabled="candidate.chosen || choosing !== null"
                        :aria-busy="choosing === candidate.id"
                        @click="use(candidate.id)"
                    >
                        {{ candidate.chosen ? 'Dipakai' : 'Pakai gambar ini' }}
                    </Button>
                </li>
            </ul>
        </div>
        <p class="sr-only" aria-live="polite">{{ announcement }}</p>
    </section>
</template>
