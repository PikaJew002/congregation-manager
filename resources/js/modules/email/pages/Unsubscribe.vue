<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { store } from '@/routes/email/unsubscribe';

const props = defineProps<{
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
    layout: {
        title: 'Email',
        description: 'Manage your subscription',
    },
});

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
                unsubscribed and won't receive emails from the congregation
                anymore.
            </p>
            <p class="text-sm text-muted-foreground">
                Changed your mind? Contact the congregation and ask to be added
                back.
            </p>
        </template>

        <template v-else>
            <p
                v-if="left.length > 0"
                class="rounded-lg bg-muted/40 p-4 text-sm text-muted-foreground"
            >
                <strong class="text-foreground">{{ email }}</strong> is off
                {{ names(left) }}. You may still get other emails from the
                congregation.
            </p>

            <template v-if="lists.length > 0">
                <p class="text-sm text-muted-foreground">
                    This email went to
                    <strong class="text-foreground">{{ email }}</strong>
                    because you are on {{ names(lists) }}.
                </p>
                <Form v-bind="action" v-slot="{ processing }">
                    <input type="hidden" name="scope" value="lists" />
                    <Button type="submit" class="w-full" :disabled="processing">
                        Unsubscribe from {{ names(lists) }}
                    </Button>
                </Form>
            </template>

            <p
                v-else-if="left.length === 0"
                class="text-sm text-muted-foreground"
            >
                Stop sending congregation emails to
                <strong class="text-foreground">{{ email }}</strong
                >?
            </p>

            <Form v-bind="action" v-slot="{ processing }">
                <input type="hidden" name="scope" value="all" />
                <Button
                    type="submit"
                    class="w-full"
                    :variant="
                        lists.length > 0 || left.length > 0
                            ? 'outline'
                            : 'default'
                    "
                    :disabled="processing"
                >
                    {{
                        lists.length > 0 || left.length > 0
                            ? 'Stop all emails from the congregation'
                            : 'Unsubscribe'
                    }}
                </Button>
            </Form>
        </template>
    </div>
</template>
