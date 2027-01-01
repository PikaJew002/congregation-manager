<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    complete as completeRoute,
    destroy as destroyRoute,
    parts as partsRoute,
    store as storeRoute,
} from '@/routes/zoom-recordings/uploads';
import { recordingListProps } from '../types';
import {
    appRequest,
    formatBytes,
    recordedAtFromFilename,
    uploadParts,
} from '../upload';
import type { UploadStart } from '../upload';

const props = defineProps<{
    open: boolean;
    timezone: string;
    defaultService: string;
    uploadProblem: string | null;
    storageSettingsUrl: string;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
}>();

const page = usePage();
const teamSlug = computed(() => page.props.currentTeam?.slug ?? '');

type Phase = 'form' | 'uploading' | 'finishing' | 'done' | 'error';

const phase = ref<Phase>('form');
const file = ref<File | null>(null);
const title = ref('');
const service = ref('');
const recordedAt = ref('');
const sent = ref(0);
const error = ref<string | null>(null);
let controller: AbortController | null = null;
let recordingId: number | null = null;

const busy = computed(
    () => phase.value === 'uploading' || phase.value === 'finishing',
);
const percent = computed(() =>
    file.value && file.value.size > 0
        ? Math.min(100, Math.floor((sent.value / file.value.size) * 100))
        : 0,
);

const reset = () => {
    phase.value = 'form';
    file.value = null;
    title.value = '';
    service.value = '';
    recordedAt.value = '';
    sent.value = 0;
    error.value = null;
    recordingId = null;
};

watch(
    () => props.open,
    (open) => {
        if (open && !busy.value) {
            reset();
        }
    },
);

const chooseFile = (event: Event) => {
    const chosen = (event.target as HTMLInputElement).files?.[0] ?? null;
    file.value = chosen;
    error.value = null;

    if (chosen) {
        if (!title.value) {
            title.value = props.defaultService;
        }
        recordedAt.value =
            recordedAtFromFilename(chosen.name, props.timezone) ??
            recordedAt.value;
    }
};

const warnBeforeLeaving = (event: BeforeUnloadEvent) => {
    event.preventDefault();
};

watch(busy, (isBusy) => {
    if (isBusy) {
        window.addEventListener('beforeunload', warnBeforeLeaving);
    } else {
        window.removeEventListener('beforeunload', warnBeforeLeaving);
    }
});

onUnmounted(() => {
    window.removeEventListener('beforeunload', warnBeforeLeaving);
    controller?.abort();
});

const upload = async () => {
    if (!file.value) {
        return;
    }

    phase.value = 'uploading';
    error.value = null;
    sent.value = 0;
    controller = new AbortController();

    try {
        const start = await appRequest<UploadStart>(
            storeRoute.url(teamSlug.value),
            'POST',
            {
                title: title.value,
                service: service.value || null,
                recorded_at: recordedAt.value,
                filename: file.value.name,
                bytes: file.value.size,
            },
        );
        recordingId = start.recording_id;

        const parts = await uploadParts(
            file.value,
            start,
            {
                parts: (id) => partsRoute.url([teamSlug.value, id]),
                complete: (id) => completeRoute.url([teamSlug.value, id]),
            },
            (bytes) => (sent.value = bytes),
            controller.signal,
        );

        phase.value = 'finishing';
        await appRequest(
            completeRoute.url([teamSlug.value, start.recording_id]),
            'POST',
            { parts },
        );

        phase.value = 'done';
        recordingId = null;
        router.reload({ only: recordingListProps });
    } catch (caught) {
        if (caught instanceof DOMException && caught.name === 'AbortError') {
            return;
        }
        controller?.abort();
        phase.value = 'error';
        error.value =
            caught instanceof Error ? caught.message : 'The upload failed.';

        // Drop the half-uploaded recording, so trying again starts clean.
        const id = recordingId;
        recordingId = null;
        if (id !== null) {
            appRequest(destroyRoute.url([teamSlug.value, id]), 'DELETE').catch(
                () => {},
            );
        }
    }
};

/** Stop sending and drop the half-uploaded recording. */
const cancel = async () => {
    controller?.abort();
    const id = recordingId;
    recordingId = null;

    if (id !== null) {
        try {
            await appRequest(destroyRoute.url([teamSlug.value, id]), 'DELETE');
        } catch {
            // The hourly cleanup aborts it if this did not reach the app.
        }
    }

    router.reload({ only: recordingListProps });
    reset();
    emit('update:open', false);
};

const close = (open: boolean) => {
    if (!open && busy.value) {
        return;
    }
    emit('update:open', open);
};
</script>

<template>
    <Dialog :open="props.open" @update:open="close">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Upload a recording</DialogTitle>
                <DialogDescription>
                    For when Zoom does not send a recording. Download the MP4
                    from Zoom, then upload it here. It is converted like any
                    other recording, then waits for you to publish it.
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="uploadProblem"
                class="rounded-lg border p-4 text-sm"
                data-test="upload-problem"
            >
                {{ uploadProblem }}
                <a
                    :href="storageSettingsUrl"
                    class="underline underline-offset-4"
                    >Open congregation settings</a
                >
            </div>

            <form
                v-else-if="phase === 'form' || phase === 'error'"
                id="upload-recording"
                class="grid gap-4"
                @submit.prevent="upload"
            >
                <div class="grid gap-2">
                    <Label for="upload-file">MP4 file</Label>
                    <Input
                        id="upload-file"
                        type="file"
                        accept="video/mp4,.mp4"
                        @change="chooseFile"
                    />
                    <p v-if="file" class="text-xs text-muted-foreground">
                        {{ file.name }} · {{ formatBytes(file.size) }}
                    </p>
                </div>

                <div class="grid gap-2">
                    <Label for="upload-title">Title</Label>
                    <Input id="upload-title" v-model="title" required />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="upload-recorded-at">Recorded</Label>
                        <Input
                            id="upload-recorded-at"
                            v-model="recordedAt"
                            type="datetime-local"
                            required
                        />
                        <p class="text-xs text-muted-foreground">
                            In {{ timezone }}. Filled in from a Zoom file name.
                        </p>
                    </div>
                    <div class="grid gap-2">
                        <Label for="upload-service">Service</Label>
                        <Input
                            id="upload-service"
                            v-model="service"
                            :placeholder="defaultService"
                        />
                        <p class="text-xs text-muted-foreground">
                            Blank uses the calendar, as for Zoom recordings.
                        </p>
                    </div>
                </div>

                <p
                    v-if="error"
                    class="text-sm text-destructive"
                    data-test="upload-error"
                >
                    {{ error }}
                </p>
            </form>

            <div v-else-if="busy" class="space-y-3">
                <div class="h-2 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full bg-primary transition-[width]"
                        :style="{ width: `${percent}%` }"
                    />
                </div>
                <p class="text-sm text-muted-foreground">
                    <template v-if="phase === 'uploading' && file">
                        {{ percent }}% · {{ formatBytes(sent) }} of
                        {{ formatBytes(file.size) }}. Keep this page open.
                    </template>
                    <template v-else>Finishing…</template>
                </p>
            </div>

            <p v-else-if="phase === 'done'" class="text-sm">
                Uploaded. The recording is being converted. You can publish it
                to the website when it is done.
            </p>

            <DialogFooter class="gap-2">
                <Button
                    v-if="busy"
                    variant="secondary"
                    :disabled="phase === 'finishing'"
                    @click="cancel"
                >
                    Cancel upload
                </Button>
                <template v-else-if="phase === 'done' || uploadProblem">
                    <Button @click="emit('update:open', false)">Close</Button>
                </template>
                <template v-else>
                    <Button
                        variant="secondary"
                        @click="emit('update:open', false)"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="upload-recording"
                        :disabled="!file"
                    >
                        {{ phase === 'error' ? 'Try again' : 'Upload' }}
                    </Button>
                </template>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
