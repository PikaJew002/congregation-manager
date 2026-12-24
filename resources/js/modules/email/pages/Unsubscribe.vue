<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { store } from '@/routes/email/unsubscribe';
import type { PageCongregation } from '@/types';

const props = defineProps<{
    /** Null when the congregation has been deleted. */
    congregation: PageCongregation | null;
    token: string;
    run: number | null;
    email: string;
    unsubscribed: boolean;
    /** Lists the email went to that this person is still on. */
    lists: string[];
    /** Lists the email went to that this person has left. */
    left: string[];
}>();

defineOptions({
    layout: (props: { congregation: PageCongregation | null }) => ({
        title: props.congregation?.name ?? 'Email',
        description: 'Manage your email subscription',
    }),
});

const sender = computed(() => props.congregation?.name ?? 'the congregation');

let action = computed(() =>
    store.form(
        props.run === null
            ? { token: props.token }
            : { token: props.token, run: props.run },
    ),
);

const names = (lists: string[]) =>
    lists.length <= 1
        ? (lists[0] ?? '')
        : `${lists.slice(0, -1).join(', ')} and ${lists[lists.length - 1]}`;
</script>

<template>
    <Head title="Unsubscribe" />

    <div class="flex flex-col gap-6 text-center">
        <template v-if="unsubscribed">
            <p class="text-sm text-muted-foreground">
                <strong class="text-foreground">{{ email }}</strong> has been
                unsubscribed and won't receive emails from {{ sender }}
                anymore.
            </p>
            <p class="text-sm text-muted-foreground">
                Changed your mind? Contact {{ sender }} and ask to be added
                back.
            </p>
        </template>

        <template v-else>
            <p
                v-if="left.length > 0"
                class="rounded-lg bg-muted/40 p-4 text-sm text-muted-foreground"
            >
                <strong class="text-foreground">{{ email }}</strong> is off
                {{ names(left) }}. You may still get other emails from
                {{ sender }}.
            </p>

            <template v-if="lists.length > 0">
                <p class="text-sm text-muted-foreground">
                    This email went to
                    <strong class="text-foreground">{{ email }}</strong>
                    because you are on {{ names(lists) }}.
                </p>
                <Form v-bind="action" v-slot="{ processing }">
                    <input type="hidden" name="scope" value="lists" />
                    <Button
                        type="submit"
                        class="h-auto min-h-9 w-full whitespace-normal"
                        :disabled="processing"
                    >
                        Unsubscribe from {{ names(lists) }}
                    </Button>
                </Form>
            </template>

            <p
                v-else-if="left.length === 0"
                class="text-sm text-muted-foreground"
            >
                Stop sending emails from {{ sender }} to
                <strong class="text-foreground">{{ email }}</strong
                >?
            </p>

            <Form v-bind="action" v-slot="{ processing }">
                <input type="hidden" name="scope" value="all" />
                <Button
                    type="submit"
                    class="h-auto min-h-9 w-full whitespace-normal"
                    :variant="
                        lists.length > 0 || left.length > 0
                            ? 'outline'
                            : 'default'
                    "
                    :disabled="processing"
                >
                    {{
                        lists.length > 0 || left.length > 0
                            ? `Stop all emails from ${sender}`
                            : 'Unsubscribe'
                    }}
                </Button>
            </Form>
        </template>
    </div>
</template>
