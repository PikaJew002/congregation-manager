<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import ListPagination from '@/components/ListPagination.vue';
import ListSearch from '@/components/ListSearch.vue';
import ListSort from '@/components/ListSort.vue';
import { Badge } from '@/components/ui/badge';
import { visitList } from '@/lib/list';
import type { ListPage, SortOption } from '@/lib/list';
import { runs as runsRoute } from '@/routes/email';
import { show } from '@/routes/email/runs';
import type { Team } from '@/types';
import { formatDateTime, statusVariant } from '../format';
import type { EmailRun } from '../types';

const props = defineProps<{
    runs: ListPage<EmailRun>;
    sort: string;
    search: string;
}>();

defineOptions({
    layout: (props: { currentTeam?: Team | null }) => ({
        breadcrumbs: [
            {
                title: 'Sent',
                href: runsRoute(props.currentTeam?.slug ?? ''),
            },
        ],
    }),
});

const page = usePage();

let teamSlug = computed(() => page.props.currentTeam?.slug ?? '');

const sortOptions: SortOption[] = [
    { value: 'scheduled_for', label: 'Send date', kind: 'date' },
    { value: 'subject', label: 'Subject', kind: 'text' },
];

// Refining a search replaces it, so Back leaves it in one step.
const searchFor = (term: string) =>
    visitList({ q: term || null }, { replace: props.search !== '' });
</script>

<template>
    <Head title="Sent" />

    <div class="flex flex-col space-y-6 p-4">
        <Heading title="Sent" description="Every send of every email" />

        <div
            v-if="runs.total > 0 || search"
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <ListSearch
                :model-value="search"
                placeholder="Search email, subject or date"
                class="h-8 w-64"
                @update:model-value="searchFor"
            />
            <ListSort
                v-if="runs.total > 1 || search"
                :model-value="sort"
                :options="sortOptions"
                @update:model-value="(value) => visitList({ sort: value })"
            />
        </div>

        <p
            v-if="runs.total === 0"
            class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
        >
            {{
                search
                    ? `No sends match “${search}”.`
                    : "Nothing has been sent yet. Each send appears here once an email's send time arrives."
            }}
        </p>

        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-2 font-medium">Date</th>
                        <th class="px-4 py-2 font-medium">Email</th>
                        <th class="px-4 py-2 font-medium">Subject</th>
                        <th class="px-4 py-2 font-medium">Status</th>
                        <th class="px-4 py-2 text-right font-medium">Sent</th>
                        <th class="px-4 py-2 text-right font-medium">Failed</th>
                        <th class="px-4 py-2 text-right font-medium">Total</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="run in runs.data"
                        :key="run.id"
                        class="border-t hover:bg-muted/30"
                    >
                        <td class="px-4 py-2 whitespace-nowrap">
                            <Link
                                :href="show([teamSlug, run.id])"
                                class="font-medium underline-offset-4 hover:underline"
                            >
                                {{ formatDateTime(run.scheduled_for) }}
                            </Link>
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">
                            {{ run.email?.name ?? 'Deleted email' }}
                        </td>
                        <td class="px-4 py-2">{{ run.subject }}</td>
                        <td class="px-4 py-2">
                            <Badge :variant="statusVariant(run.status)">
                                {{ run.status }}
                            </Badge>
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums">
                            {{ run.sent_count ?? 0 }}
                        </td>
                        <td
                            class="px-4 py-2 text-right tabular-nums"
                            :class="{ 'text-destructive': run.failed_count }"
                        >
                            {{ run.failed_count ?? 0 }}
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums">
                            {{ run.deliveries_count ?? 0 }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <ListPagination :page="runs" label="Sent pages" />
    </div>
</template>
