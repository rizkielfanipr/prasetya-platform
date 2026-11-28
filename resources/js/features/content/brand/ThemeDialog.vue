<script setup lang="ts">
import ConfirmDialog from '@/components/shared/ConfirmDialog.vue';
import FormField from '@/components/shared/FormField.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { routes } from '@/lib/routes';
import type { ContentTheme } from '@/types/content';
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';

/**
 * A theme (ADR-0018): a name, a description, and whether it is offered. A theme is a label, not a target, so there is
 * no share to fill in. The description is the only thing the copy prompt reads besides the name, which is why it stays
 * editable. Switching a theme off keeps every post already planned with it.
 */
const props = defineProps<{ brandId: string; theme: ContentTheme | null }>();
const open = defineModel<boolean>('open', { default: false });
const form = useForm({ name: '', description: '', is_active: true });

watch(open, (value) => {
    if (!value) return;
    form.clearErrors();
    Object.assign(form, {
        name: props.theme?.name ?? '',
        description: props.theme?.description ?? '',
        is_active: props.theme?.isActive ?? true,
    });
});

function submit(): void {
    const options = { preserveScroll: true, onSuccess: () => (open.value = false) };
    const description = form.description.trim() === '' ? null : form.description;
    const send = form.transform((data) => ({ ...data, description }));
    if (props.theme) send.put(routes.contentTheme(props.brandId, props.theme.id), options);
    else send.post(routes.contentThemes(props.brandId), options);
}
</script>

<template>
    <ConfirmDialog
        v-model:open="open"
        :title="theme ? `Ubah tema ${theme.name}` : 'Tambah tema'"
        description="Tema hanya label untuk mengelompokkan konten, bukan target yang harus dicapai. Menonaktifkan tema tidak mengubah konten yang sudah memakainya."
        confirm-label="Simpan tema"
        :submitting="form.processing"
        @confirm="submit"
    >
        <div class="max-h-[60vh] space-y-4 overflow-y-auto pr-1">
            <FormField id="theme-name" v-slot="{ describedBy, invalid }" label="Nama *" :error="form.errors.name">
                <Input id="theme-name" v-model="form.name" class="h-11" maxlength="80" :aria-describedby="describedBy" :aria-invalid="invalid" />
            </FormField>
            <FormField
                id="theme-description"
                v-slot="{ describedBy, invalid }"
                label="Deskripsi"
                :error="form.errors.description"
                hint="Opsional. Dipakai AI sebagai konteks saat menulis caption."
            >
                <Textarea
                    id="theme-description"
                    v-model="form.description"
                    :rows="3"
                    :maxlength="1000"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                />
            </FormField>
            <div class="flex items-center gap-2">
                <Checkbox id="theme-active" :model-value="form.is_active" @update:model-value="form.is_active = $event === true" />
                <label for="theme-active" class="text-sm">Tawarkan tema ini untuk konten baru</label>
            </div>
        </div>
    </ConfirmDialog>
</template>
