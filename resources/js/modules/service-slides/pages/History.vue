<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import ListPagination from '@/components/ListPagination.vue';
import ListSearch from '@/components/ListSearch.vue';
import ListSort from '@/components/ListSort.vue';
import { Badge } from '@/components/ui/badge';
import { formatDate } from '@/lib/format';
import { visitList } from '@/lib/list';
import type { ListPage, SortOption } from '@/lib/list';
import { history as historyRoute } from '@/routes/service-slides';
import { show } from '@/routes/service-slides/services';
import type { Team } from '@/types';
import type { HistoryItem, HistoryService, SlideKinds } from '../types';

const props = defineProps<{
    view: 'items' | 'dates';
    /** Only the view being shown is sent. */
    items: ListPage<HistoryItem> | null;
    services: ListPage<HistoryService> | null;
    sort: string;
    search: string;
}>();

defineOptions({
    layout: (props: { currentTeam?: Team | null }) => ({
        breadcrumbs: [
            {
                title: 'Slide history',
                href: historyRoute(props.currentTeam?.slug ?? ''),
            },
        ],
    }),
});

const page = usePage();
const kinds: SlideKinds = {
    song: 'Song',
    liturgy: 'Liturgy',
    other: 'Other',
};

let teamSlug = computed(() => page.props.currentTeam?.slug ?? '');

const sortOptions: Record<'items' | 'dates', SortOption[]> = {
    items: [
        { value: 'count', label: 'Times used', kind: 'number' },
        { value: 'last_used', label: 'Last used', kind: 'date' },
        { value: 'first_used', label: 'First used', kind: 'date' },
        { value: 'title', label: 'Title', kind: 'text' },
    ],
    dates: [
        { value: 'service_date', label: 'Service date', kind: 'date' },
        { value: 'title', label: 'Title', kind: 'text' },
    ],
};

let total = computed(() => (props.items ?? props.services)?.total ?? 0);

// Each view has its own orders; a search is kept.
const showView = (next: 'items' | 'dates') =>
    visitList({ view: next === 'dates' ? next : null, sort: null });

// Refining a search replaces it, so Back leaves it in one step.
const searchFor = (term: string) =>
    visitList({ q: term || null }, { replace: props.search !== '' });
</script>

<template>
    <Head title="Slide history" />

    <div class="flex flex-col space-y-6 p-4">
        <Heading
            title="Slide history"
            description="Library items used in history-tracked templates"
        />

        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                class="rounded-md px-3 py-1.5 text-sm"
                :class="
                    view === 'items'
                        ? 'bg-muted font-medium'
                        : 'text-muted-foreground'
                "
                :aria-pressed="view === 'items'"
                @click="showView('items')"
            >
                By item
            </button>
            <button
                type="button"
                class="rounded-md px-3 py-1.5 text-sm"
                :class="
                    view === 'dates'
                        ? 'bg-muted font-medium'
                        : 'text-muted-foreground'
                "
                :aria-pressed="view === 'dates'"
                @click="showView('dates')"
            >
                By date
            </button>
        </div>

        <div
            v-if="total > 0 || search"
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <ListSearch
                :model-value="search"
                :placeholder="
                    view === 'items'
                        ? 'Search title or alias'
                        : 'Search item, service or date'
                "
                class="h-8 w-64"
                @update:model-value="searchFor"
            />
            <ListSort
                v-if="total > 1 || search"
                :model-value="sort"
                :options="sortOptions[view]"
                @update:model-value="(value) => visitList({ sort: value })"
            />
        </div>

        <div v-if="items" class="space-y-4">
            <p
                v-if="items.total === 0"
                class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                {{
                    search
                        ? `No items match “${search}”.`
                        : 'Nothing has been used in a history-tracked template yet.'
                }}
            </p>

            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-2 font-medium">Title</th>
                            <th class="px-4 py-2 font-medium">Kind</th>
                            <th class="px-4 py-2 text-right font-medium">
                                Uses
                            </th>
                            <th class="px-4 py-2 font-medium">First</th>
                            <th class="px-4 py-2 font-medium">Last</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="item in items.data"
                            :key="item.id"
                            class="border-t"
                            :class="{ 'opacity-60': item.archived }"
                        >
                            <td class="px-4 py-2 font-medium">
                                {{ item.title }}
                                <Badge
                                    v-if="item.archived"
                                    variant="outline"
                                    class="ml-2"
                                    >Archived</Badge
                                >
                            </td>
                            <td class="px-4 py-2">
                                {{ kinds[item.kind] ?? item.kind }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ item.count }}
                            </td>
                            <td class="px-4 py-2">
                                {{ formatDate(item.first_used) }}
                            </td>
                            <td class="px-4 py-2">
                                {{ formatDate(item.last_used) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <ListPagination :page="items" label="Items pages" />
        </div>

        <div v-else-if="services" class="space-y-3">
            <p
                v-if="services.total === 0"
                class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                {{
                    search
                        ? `No services match “${search}”.`
                        : 'No services yet.'
                }}
            </p>

            <div
                v-for="service in services.data"
                :key="service.id"
                class="rounded-lg border p-4"
            >
                <Link
                    :href="show([teamSlug, service.id])"
                    class="font-medium underline-offset-4 hover:underline"
                >
                    {{ formatDate(service.service_date) }}
                    <span
                        v-if="service.title !== service.service_date"
                        class="text-muted-foreground"
                    >
                        · {{ service.title }}
                    </span>
                </Link>
                <div class="mt-3 space-y-2 text-sm">
                    <div v-for="(deck, index) in service.decks" :key="index">
                        <p class="font-medium text-muted-foreground">
                            {{ deck.name }}
                        </p>
                        <p>
                            {{
                                deck.items.length
                                    ? deck.items.join(' · ')
                                    : 'No library items'
                            }}
                        </p>
                    </div>
                </div>
            </div>

            <ListPagination :page="services" label="Services pages" />
        </div>
    </div>
</template>
