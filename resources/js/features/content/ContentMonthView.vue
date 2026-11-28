<script setup lang="ts">
import { contentStatuses, formatTime, formatWeekday } from '@/lib/content';
import { routes } from '@/lib/routes';
import type { StatusTone } from '@/lib/status';
import type { ContentMonth } from '@/types/content';
import { Link } from '@inertiajs/vue3';
import { PhotoIcon } from '@heroicons/vue/24/outline';
import { computed } from 'vue';

/**
 * One month (DESIGN.md): a six-row, Monday-first grid, each day a cell built the same way as the week view — a `tint-100`
 * band (today's carrying the live-orange rule and the words *Hari ini*) over the day's posts as rows of time, title, and
 * status as a word in its tone. Days outside the month fill the grid but stay muted.
 */
const props = defineProps<{ month: ContentMonth; loading?: boolean }>();

const statusText: Record<StatusTone, string> = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
    info: 'text-info',
    neutral: 'text-sidebar-foreground',
};

const weekdays = computed(() => props.month.weeks[0]?.map((day) => formatWeekday(day.date, true).replace(/ \d+$/, '')) ?? []);
</script>

<template>
    <!-- relative: keeps the grid's absolutely positioned sr-only text inside the scroller, not widening the page. -->
    <div class="relative overflow-x-auto">
        <div class="min-w-[46rem]" :aria-busy="loading" :class="{ 'opacity-60': loading }">
            <div class="grid grid-cols-7 gap-x-3 pb-2">
                <div
                    v-for="label in weekdays"
                    :key="label"
                    class="px-3 text-center text-[11px] font-extrabold tracking-[0.07em] text-sidebar-foreground uppercase"
                >
                    {{ label }}
                </div>
            </div>
            <ol class="grid grid-cols-7 items-start gap-x-3 gap-y-4" aria-label="Konten bulan ini per hari">
                <template v-for="(week, w) in month.weeks" :key="w">
                    <li v-for="day in week" :key="day.date" class="flex min-w-0 flex-col" :data-day="day.date">
                        <!-- Muted by colour and an untinted band, never opacity: faded text fails AA contrast. -->
                        <h3
                            class="flex h-10 items-center justify-between gap-2 rounded-[10px] px-3 text-[11px] font-extrabold tracking-[0.07em] uppercase"
                            :class="
                                day.isToday
                                    ? 'border-t-[3px] border-primary bg-tint-100 text-foreground'
                                    : day.inMonth
                                      ? 'bg-tint-100 text-sidebar-foreground'
                                      : 'border border-border text-muted-foreground'
                            "
                        >
                            <span class="truncate">{{ formatWeekday(day.date, true) }}</span>
                            <span v-if="day.isToday" class="tracking-normal whitespace-nowrap normal-case">Hari ini</span>
                        </h3>
                        <ul v-if="day.items.length" class="divide-y divide-border">
                            <li v-for="item in day.items" :key="item.id">
                                <Link
                                    :href="routes.contentItem(item.id)"
                                    class="block space-y-1 rounded-md px-2 py-3 transition-colors hover:bg-tint-50 motion-reduce:transition-none"
                                >
                                    <span class="flex items-center justify-between gap-2 text-xs text-muted-foreground tabular">
                                        <time :datetime="item.plannedAt">{{ formatTime(item.plannedAt) }}</time>
                                        <span v-if="item.hasImage" class="inline-flex"
                                            ><PhotoIcon class="size-3.5 stroke-2" aria-hidden="true" /><span class="sr-only">Ada gambar</span></span
                                        >
                                    </span>
                                    <span class="line-clamp-4 block text-sm font-semibold hyphens-auto" lang="id">{{ item.title }}</span>
                                    <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs">
                                        <span class="font-bold" :class="statusText[contentStatuses[item.status].tone]">{{
                                            contentStatuses[item.status].label
                                        }}</span>
                                        <span v-if="item.dueState === 'overdue'" class="font-semibold text-danger">Terlambat diposting</span>
                                        <span v-else-if="item.dueState === 'today'" class="font-semibold text-warning">Jadwal hari ini</span>
                                        <span v-if="!item.hasImage" class="text-muted-foreground">Tanpa gambar</span>
                                    </span>
                                </Link>
                            </li>
                        </ul>
                        <p v-else class="px-2 py-3 text-xs text-muted-foreground">Belum ada konten</p>
                    </li>
                </template>
            </ol>
        </div>
    </div>
</template>
