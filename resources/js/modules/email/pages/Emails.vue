<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import ListPagination from '@/components/ListPagination.vue';
import ListSearch from '@/components/ListSearch.vue';
import ListSort from '@/components/ListSort.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { visitList } from '@/lib/list';
import type { ListPage, SortOption } from '@/lib/list';
import { create, edit, index as indexRoute } from '@/routes/email';
import { edit as editTeam } from '@/routes/teams';
import type { Team } from '@/types';
import { describeSchedule, formatDateTime } from '../format';
import type { Email } from '../types';

type EmailView = 'recurring' | 'once' | 'draft';

const props = defineProps<{
    emails: ListPage<Email>;
    sort: string;
    search: string;
    /** What the list is narrowed to, or null for every email. */
    view: EmailView | null;
    /** Whether there are any emails, whatever the list is showing. */
    hasEmails: boolean;
    sendingProblem: string | null;
}>();

defineOptions({
    layout: (props: { currentTeam?: Team | null }) => ({
        breadcrumbs: [
            {
                title: 'Emails',
                href: indexRoute(props.currentTeam?.slug ?? ''),
            },
        ],
    }),
});

const page = usePage();

let teamSlug = computed(() => page.props.currentTeam?.slug ?? '');

const views: { value: EmailView | null; label: string }[] = [
    { value: null, label: 'All' },
    { value: 'recurring', label: 'Recurring' },
    { value: 'once', label: 'One-time' },
    { value: 'draft', label: 'Drafts' },
];

const sortOptions: SortOption[] = [
    { value: 'name', label: 'Name', kind: 'text' },
    { value: 'last_sent_at', label: 'Last sent', kind: 'date' },
];

// Refining a search replaces it, so Back leaves it in one step.
const searchFor = (term: string) =>
    visitList({ q: term || null }, { replace: props.search !== '' });

const statusLabel = (email: Email) => {
    if (email.status === 'sent') {
        return 'Sent';
    }

    if (email.status === 'draft') {
        return email.send_mode === 'recurring' ? 'Off' : 'Draft';
    }

    return email.send_mode === 'recurring' ? 'On' : 'Scheduled';
};

const statusVariant = (email: Email) =>
    email.status === 'scheduled'
        ? 'default'
        : email.status === 'sent'
          ? 'secondary'
          : 'outline';
</script>

<template>
    <Head title="Emails" />

    <div class="flex flex-col space-y-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Emails"
                description="Recurring emails, like the Shabbat invite, and one-time emails, like a newsletter"
            />
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child>
                    <Link
                        :href="
                            create(teamSlug, { query: { template: 'letter' } })
                        "
                    >
                        New newsletter
                    </Link>
                </Button>
                <Button as-child>
                    <Link :href="create(teamSlug)">
                        <Plus class="size-4" /> New email
                    </Link>
                </Button>
            </div>
        </div>

        <div
            v-if="sendingProblem"
            class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-200/10 dark:bg-amber-700/10 dark:text-amber-100"
        >
            <p class="font-medium">Email sending isn't set up yet</p>
            <p>
                {{ sendingProblem }}
                <Link
                    v-if="teamSlug"
                    :href="editTeam(teamSlug)"
                    class="underline underline-offset-4"
                    >Open congregation settings</Link
                >
            </p>
        </div>

        <div
            v-if="hasEmails"
            class="flex flex-wrap gap-2"
            role="group"
            aria-label="Which emails to show"
        >
            <Button
                v-for="item in views"
                :key="item.label"
                type="button"
                size="sm"
                :aria-pressed="view === item.value"
                :variant="view === item.value ? 'secondary' : 'ghost'"
                @click="visitList({ view: item.value })"
            >
                {{ item.label }}
            </Button>
        </div>

        <div
            v-if="hasEmails"
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <ListSearch
                :model-value="search"
                placeholder="Search name or subject"
                class="h-8 w-64"
                @update:model-value="searchFor"
            />
            <ListSort
                :model-value="sort"
                :options="sortOptions"
                @update:model-value="(value) => visitList({ sort: value })"
            />
        </div>

        <p
            v-if="emails.total === 0"
            class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
        >
            <template v-if="!hasEmails">
                No emails yet. Start one with New email.
            </template>
            <template v-else-if="search">
                No emails match “{{ search }}”.
            </template>
            <template v-else>No emails here.</template>
        </p>

        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-2 font-medium">Name</th>
                        <th class="px-4 py-2 font-medium">When</th>
                        <th class="px-4 py-2 font-medium">Status</th>
                        <th class="px-4 py-2 font-medium">Next</th>
                        <th class="px-4 py-2 font-medium">Last sent</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="email in emails.data"
                        :key="email.id ?? 0"
                        class="border-t hover:bg-muted/30"
                    >
                        <td class="px-4 py-2">
                            <Link
                                :href="edit([teamSlug, email.id ?? 0])"
                                class="font-medium underline-offset-4 hover:underline"
                            >
                                {{ email.name }}
                            </Link>
                            <div class="text-muted-foreground">
                                {{ email.subject }}
                            </div>
                        </td>
                        <td class="px-4 py-2">
                            {{ describeSchedule(email) }}
                        </td>
                        <td class="px-4 py-2">
                            <Badge :variant="statusVariant(email)">
                                {{ statusLabel(email) }}
                            </Badge>
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap">
                            {{ formatDateTime(email.next_send_at) }}
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap">
                            {{ formatDateTime(email.last_sent_at ?? null) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <ListPagination :page="emails" label="Emails pages" />
    </div>
</template>
