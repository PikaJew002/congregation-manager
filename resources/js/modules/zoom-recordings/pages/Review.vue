<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { index, publish } from '@/routes/zoom-recordings';
import type { Team } from '@/types';
import RecordingDetails from '../components/RecordingDetails.vue';
import RecordingPlayer from '../components/RecordingPlayer.vue';
import type { PlayerRecording } from '../types';

defineProps<{
    recording: PlayerRecording & { id: number };
    published: boolean;
    /** Why it cannot be published, or null when it can. */
    problem: string | null;
    previewUrl: string | null;
}>();

defineOptions({
    layout: (props: { currentTeam?: Team | null }) => ({
        breadcrumbs: [
            {
                title: 'Recordings',
                href: index(props.currentTeam?.slug ?? ''),
            },
            { title: 'Publish', href: '#' },
        ],
    }),
});

const page = usePage();
let teamSlug = computed(() => page.props.currentTeam?.slug ?? '');
</script>

<template>
    <Head :title="`Publish ${recording.title}`" />

    <div class="flex max-w-4xl flex-col gap-6 p-4">
        <RecordingPlayer :recording="recording" />
        <RecordingDetails :recording="recording" />

        <p v-if="problem" class="rounded-lg border p-4 text-sm">
            {{ problem }}
        </p>
        <p v-else-if="published" class="rounded-lg border p-4 text-sm">
            This recording is published. It is on the website.
        </p>
        <p v-else class="text-sm text-muted-foreground">
            This recording is not on the website yet. To change its title,
            speaker or Torah portion first, edit it on the Recordings page.
        </p>

        <div class="flex flex-wrap items-center gap-3">
            <Form
                v-if="!problem && !published"
                v-bind="publish.form([teamSlug, recording.id])"
                v-slot="{ processing }"
            >
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="publish-recording"
                >
                    Publish to the website
                </Button>
            </Form>
            <Button variant="outline" as-child>
                <Link :href="index(teamSlug)">Go to Recordings</Link>
            </Button>
            <a
                v-if="previewUrl"
                :href="previewUrl"
                target="_blank"
                rel="noopener"
                class="text-sm underline underline-offset-4"
            >
                Open the preview link
            </a>
        </div>
    </div>
</template>
