<script setup lang="ts">
import { Form, Head, router, usePage } from '@inertiajs/vue3';
import { Pencil, Trash2, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { VNode } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ListPagination from '@/components/ListPagination.vue';
import ListSearch from '@/components/ListSearch.vue';
import ListSort from '@/components/ListSort.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { visitList } from '@/lib/list';
import type { ListPage, SortOption } from '@/lib/list';
import { recipients as recipientsRoute } from '@/routes/email';
import {
    destroy as destroyList,
    store as storeList,
    update as updateList,
} from '@/routes/email/lists';
import {
    destroy as removeMember,
    store as addMember,
} from '@/routes/email/lists/members';
import { destroy, store, update } from '@/routes/email/recipients';
import type { Team } from '@/types';
import { formatDateTime, statusVariant } from '../format';
import type { EmailList, EmailRecipient } from '../types';

const props = defineProps<{
    recipients: ListPage<EmailRecipient>;
    sort: string;
    search: string;
    /** A list's id, 'none' for contacts on no list, or null for everyone. */
    list: number | 'none' | null;
    /** Of all contacts, whatever the list is showing. */
    counts: { total: number; subscribed: number };
    lists: EmailList[];
}>();

defineOptions({
    layout: (props: { currentTeam?: Team | null }) => ({
        breadcrumbs: [
            {
                title: 'Contacts & lists',
                href: recipientsRoute(props.currentTeam?.slug ?? ''),
            },
        ],
    }),
});

const page = usePage();

let teamSlug = computed(() => page.props.currentTeam?.slug ?? '');
let editingList = ref<number | null>(null);
let editingContact = ref<number | null>(null);

const selectClass =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';

let listNames = computed(
    () => new Map(props.lists.map((list) => [list.id, list.name])),
);

const sortOptions: SortOption[] = [
    { value: 'email', label: 'Email', kind: 'text' },
    { value: 'name', label: 'Name', kind: 'text' },
    { value: 'created_at', label: 'Added', kind: 'date' },
];

// Refining a search replaces it, so Back leaves it in one step.
const searchFor = (term: string) =>
    visitList({ q: term || null }, { replace: props.search !== '' });

const showList = (list: string) => visitList({ list: list || null });

const focusInput = (vnode: VNode) => {
    (vnode.el as HTMLInputElement | null)?.focus();
};

const listsNotOn = (recipient: EmailRecipient) => {
    const on = new Set(
        (recipient.lists ?? [])
            .filter((list) => !list.left_at)
            .map((list) => list.id),
    );

    return props.lists.filter((list) => !on.has(list.id));
};

const setStatus = (
    recipient: EmailRecipient,
    status: EmailRecipient['status'],
) => {
    router.visit(update([teamSlug.value, recipient.id]), {
        data: { status },
        preserveScroll: true,
        preserveState: true,
    });
};

const removeRecipient = (recipient: EmailRecipient) => {
    if (
        !confirm(
            `Remove ${recipient.email} from Contacts? They come off every list and every email.`,
        )
    ) {
        return;
    }

    router.visit(destroy([teamSlug.value, recipient.id]), {
        preserveScroll: true,
        preserveState: true,
    });
};

const addToList = (recipient: EmailRecipient, event: Event) => {
    const select = event.target as HTMLSelectElement;
    const listId = Number(select.value);
    select.value = '';

    if (!listId) {
        return;
    }

    router.visit(addMember([teamSlug.value, listId, recipient.id]), {
        preserveScroll: true,
        preserveState: true,
    });
};

const takeOffList = (recipient: EmailRecipient, listId: number) => {
    router.visit(removeMember([teamSlug.value, listId, recipient.id]), {
        preserveScroll: true,
        preserveState: true,
    });
};

const deleteList = (list: EmailList) => {
    const used =
        list.emails_count > 0
            ? ` ${list.emails_count} ${list.emails_count === 1 ? 'email goes' : 'emails go'} to it and will stop going to its members.`
            : '';

    if (!confirm(`Delete the list “${list.name}”?${used} Its contacts stay.`)) {
        return;
    }

    router.visit(destroyList([teamSlug.value, list.id]), {
        preserveScroll: true,
        preserveState: true,
    });
};
</script>

<template>
    <Head title="Contacts & lists" />

    <div class="flex flex-col space-y-10 p-4">
        <Heading
            title="Contacts & lists"
            :description="`${counts.subscribed} subscribed of ${counts.total} contacts. Each email goes to the lists and people you choose for it.`"
        />

        <div class="space-y-4">
            <Heading variant="small" title="Lists" />

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <div
                    v-for="list in lists"
                    :key="list.id"
                    class="space-y-3 rounded-lg border p-4"
                >
                    <Form
                        v-if="editingList === list.id"
                        v-bind="updateList.form([teamSlug, list.id])"
                        class="space-y-3"
                        :options="{ preserveScroll: true }"
                        @success="editingList = null"
                        v-slot="{ errors, processing }"
                    >
                        <Input
                            name="name"
                            :default-value="list.name"
                            required
                            aria-label="List name"
                        />
                        <InputError :message="errors.name" />
                        <Input
                            name="description"
                            :default-value="list.description ?? ''"
                            placeholder="Description (optional)"
                            aria-label="List description"
                        />
                        <div class="flex gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                :disabled="processing"
                            >
                                Save
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                @click="editingList = null"
                            >
                                Cancel
                            </Button>
                        </div>
                    </Form>

                    <template v-else>
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium">{{ list.name }}</div>
                                <div
                                    v-if="list.description"
                                    class="text-sm text-muted-foreground"
                                >
                                    {{ list.description }}
                                </div>
                            </div>
                            <div class="flex shrink-0">
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    :aria-label="`Rename ${list.name}`"
                                    @click="editingList = list.id"
                                >
                                    <Pencil class="h-4 w-4" />
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    :aria-label="`Delete ${list.name}`"
                                    @click="deleteList(list)"
                                >
                                    <Trash2 class="h-4 w-4" />
                                </Button>
                            </div>
                        </div>
                        <button
                            type="button"
                            class="text-sm text-muted-foreground underline-offset-4 hover:underline"
                            @click="showList(String(list.id))"
                        >
                            {{ list.members_count }}
                            {{ list.members_count === 1 ? 'person' : 'people' }}
                            · used by {{ list.emails_count }}
                            {{ list.emails_count === 1 ? 'email' : 'emails' }}
                        </button>
                    </template>
                </div>

                <Form
                    v-bind="storeList.form(teamSlug)"
                    class="space-y-3 rounded-lg border border-dashed p-4"
                    reset-on-success
                    :options="{ preserveScroll: true }"
                    v-slot="{ errors, processing }"
                >
                    <Label for="new-list-name">New list</Label>
                    <Input
                        id="new-list-name"
                        name="name"
                        placeholder="Board, Newsletter, Volunteers…"
                        required
                    />
                    <InputError :message="errors.name" />
                    <Input
                        name="description"
                        placeholder="Description (optional)"
                        aria-label="New list description"
                    />
                    <Button type="submit" size="sm" :disabled="processing">
                        Create list
                    </Button>
                </Form>
            </div>
        </div>

        <Form
            v-bind="store.form(teamSlug)"
            class="max-w-2xl space-y-4"
            reset-on-success
            :options="{ preserveScroll: true }"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="entries">Add contacts</Label>
                <textarea
                    id="entries"
                    name="entries"
                    rows="5"
                    required
                    placeholder="jane@example.com, Jane Doe&#10;john@example.com"
                    class="min-h-24 w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                />
                <p class="text-sm text-muted-foreground">
                    One per line, as an email address, optionally followed by a
                    comma and a name. Existing addresses are updated and
                    subscribed again, except people who reported an email as
                    spam (remove them first if they ask to get emails again).
                    Invalid lines are skipped.
                </p>
                <InputError :message="errors.entries" />
            </div>

            <div class="grid gap-2">
                <Label for="list_id">Add them to a list</Label>
                <select
                    id="list_id"
                    name="list_id"
                    :class="[selectClass, 'max-w-xs']"
                >
                    <option value="">No list</option>
                    <option
                        v-for="list in lists"
                        :key="list.id"
                        :value="list.id"
                    >
                        {{ list.name }}
                    </option>
                </select>
                <InputError :message="errors.list_id" />
            </div>

            <Button type="submit" :disabled="processing">Add contacts</Button>
        </Form>

        <div id="contacts" class="scroll-mt-4 space-y-4">
            <Heading variant="small" title="Contacts" />

            <div
                v-if="counts.total > 0"
                class="flex flex-wrap items-center justify-between gap-3"
            >
                <div class="flex flex-wrap items-center gap-3">
                    <ListSearch
                        :model-value="search"
                        placeholder="Search name or email"
                        class="h-8 w-64"
                        @update:model-value="searchFor"
                    />
                    <select
                        :value="list ?? ''"
                        :class="[selectClass, 'h-8 max-w-64']"
                        aria-label="Show contacts on"
                        @change="
                            showList(($event.target as HTMLSelectElement).value)
                        "
                    >
                        <option value="">All contacts</option>
                        <option
                            v-for="option in lists"
                            :key="option.id"
                            :value="option.id"
                        >
                            On {{ option.name }}
                        </option>
                        <option value="none">On no list</option>
                    </select>
                </div>
                <ListSort
                    :model-value="sort"
                    :options="sortOptions"
                    @update:model-value="(value) => visitList({ sort: value })"
                />
            </div>

            <p
                v-if="counts.total === 0"
                class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                No contacts yet.
            </p>

            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-2 font-medium">Email</th>
                            <th class="px-4 py-2 font-medium">Name</th>
                            <th class="px-4 py-2 font-medium">Lists</th>
                            <th class="px-4 py-2 font-medium">Status</th>
                            <th class="px-4 py-2 font-medium">Added</th>
                            <th class="px-4 py-2" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="recipient in recipients.data"
                            :key="recipient.id"
                            class="border-t align-top"
                        >
                            <td class="px-4 py-2 font-medium">
                                {{ recipient.email }}
                            </td>
                            <td class="px-4 py-2">
                                <Form
                                    v-if="editingContact === recipient.id"
                                    v-bind="
                                        update.form([teamSlug, recipient.id])
                                    "
                                    class="min-w-48 space-y-2"
                                    :options="{ preserveScroll: true }"
                                    @success="editingContact = null"
                                    @keydown.esc="editingContact = null"
                                    v-slot="{ errors, processing }"
                                >
                                    <Input
                                        name="name"
                                        :default-value="recipient.name ?? ''"
                                        maxlength="255"
                                        placeholder="Name"
                                        :aria-label="`Name for ${recipient.email}`"
                                        @vue:mounted="focusInput"
                                    />
                                    <InputError :message="errors.name" />
                                    <div class="flex gap-2">
                                        <Button
                                            type="submit"
                                            size="sm"
                                            :disabled="processing"
                                        >
                                            Save
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            @click="editingContact = null"
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                </Form>
                                <div
                                    v-else-if="recipient.name"
                                    class="flex items-center gap-1"
                                >
                                    {{ recipient.name }}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        :aria-label="`Edit the name for ${recipient.email}`"
                                        @click="editingContact = recipient.id"
                                    >
                                        <Pencil class="h-4 w-4" />
                                    </Button>
                                </div>
                                <Button
                                    v-else
                                    variant="ghost"
                                    size="sm"
                                    class="-ml-3 text-muted-foreground"
                                    :aria-label="`Add a name for ${recipient.email}`"
                                    @click="editingContact = recipient.id"
                                >
                                    <Pencil class="h-4 w-4" />
                                    Add name
                                </Button>
                            </td>
                            <td class="px-4 py-2">
                                <div class="flex flex-wrap items-center gap-1">
                                    <Badge
                                        v-for="membership in recipient.lists ??
                                        []"
                                        :key="membership.id"
                                        :variant="
                                            membership.left_at
                                                ? 'outline'
                                                : 'secondary'
                                        "
                                        class="gap-1"
                                        :title="
                                            membership.left_at
                                                ? `Unsubscribed from this list ${formatDateTime(membership.left_at)}`
                                                : undefined
                                        "
                                    >
                                        <span
                                            :class="{
                                                'line-through':
                                                    membership.left_at,
                                            }"
                                            >{{
                                                listNames.get(membership.id)
                                            }}</span
                                        >
                                        <button
                                            type="button"
                                            class="rounded-sm opacity-60 hover:opacity-100"
                                            :aria-label="`Take ${recipient.email} off ${listNames.get(membership.id)}`"
                                            @click="
                                                takeOffList(
                                                    recipient,
                                                    membership.id,
                                                )
                                            "
                                        >
                                            <X class="h-3 w-3" />
                                        </button>
                                    </Badge>
                                    <select
                                        v-if="listsNotOn(recipient).length > 0"
                                        :class="[
                                            selectClass,
                                            'h-7 px-2 text-xs',
                                        ]"
                                        :aria-label="`Add ${recipient.email} to a list`"
                                        @change="addToList(recipient, $event)"
                                    >
                                        <option value="">Add to list…</option>
                                        <option
                                            v-for="list in listsNotOn(
                                                recipient,
                                            )"
                                            :key="list.id"
                                            :value="list.id"
                                        >
                                            {{ list.name }}
                                        </option>
                                    </select>
                                </div>
                            </td>
                            <td class="px-4 py-2">
                                <Badge
                                    :variant="statusVariant(recipient.status)"
                                >
                                    {{ recipient.status }}
                                </Badge>
                                <div
                                    v-if="recipient.status_reason"
                                    class="mt-1 max-w-xs text-xs break-words text-muted-foreground"
                                >
                                    {{ recipient.status_reason }}
                                </div>
                                <div
                                    v-if="recipient.unsubscribed_at"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    {{
                                        formatDateTime(
                                            recipient.unsubscribed_at,
                                        )
                                    }}
                                </div>
                            </td>
                            <td class="px-4 py-2 text-muted-foreground">
                                {{ formatDateTime(recipient.created_at) }}
                            </td>
                            <td class="px-4 py-2">
                                <div class="flex justify-end gap-2">
                                    <Button
                                        v-if="recipient.status === 'subscribed'"
                                        variant="outline"
                                        size="sm"
                                        title="Stop all emails to this person"
                                        @click="
                                            setStatus(recipient, 'unsubscribed')
                                        "
                                    >
                                        Unsubscribe
                                    </Button>
                                    <Button
                                        v-else-if="
                                            recipient.status !== 'complained'
                                        "
                                        variant="outline"
                                        size="sm"
                                        @click="
                                            setStatus(recipient, 'subscribed')
                                        "
                                    >
                                        Resubscribe
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        :aria-label="`Remove ${recipient.email}`"
                                        @click="removeRecipient(recipient)"
                                    >
                                        <Trash2 class="h-4 w-4" />
                                    </Button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="recipients.total === 0">
                            <td
                                colspan="6"
                                class="px-4 py-6 text-center text-muted-foreground"
                            >
                                No contacts match.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <ListPagination
                :page="recipients"
                label="Contacts pages"
                list-id="contacts"
            />
        </div>
    </div>
</template>
