<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import CongregationLogoImage from '@/components/CongregationLogoImage.vue';
import type { PageCongregation } from '@/types';
import RecordingDetails from '../components/RecordingDetails.vue';
import RecordingPlayer from '../components/RecordingPlayer.vue';
import type { PlayerRecording } from '../types';

defineProps<{
    congregation: PageCongregation;
    recording: PlayerRecording;
}>();
</script>

<template>
    <Head :title="recording.title" />

    <main
        class="mx-auto flex min-h-svh max-w-4xl flex-col gap-6 p-4 sm:p-6 md:p-10"
    >
        <CongregationLogoImage
            v-if="congregation.logo"
            :logo="congregation.logo"
            :alt="congregation.name"
            class="max-h-16 max-w-48 self-start"
        />
        <p v-else class="font-medium">{{ congregation.name }}</p>

        <RecordingPlayer :recording="recording" />
        <RecordingDetails :recording="recording" />
    </main>
</template>
