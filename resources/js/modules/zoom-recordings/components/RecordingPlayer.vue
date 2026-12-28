<script setup lang="ts">
import type { PlayerRecording } from '../types';

/**
 * The browser plays the first source it can: the stream the website uses
 * where HLS is built in, otherwise the MP4.
 */
defineProps<{ recording: PlayerRecording }>();
</script>

<template>
    <video
        v-if="recording.hls && recording.mp4"
        controls
        playsinline
        preload="metadata"
        :poster="recording.poster ?? undefined"
        :aria-label="recording.title"
        class="aspect-video w-full rounded-lg bg-black"
    >
        <source :src="recording.hls" type="application/vnd.apple.mpegurl" />
        <source :src="recording.mp4" type="video/mp4" />
    </video>
</template>
