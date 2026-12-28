<script setup lang="ts">
import type { PlayerRecording } from '../types';

defineProps<{ recording: PlayerRecording }>();
</script>

<template>
    <div class="space-y-1">
        <h1 class="text-xl font-semibold">{{ recording.title }}</h1>
        <p>{{ recording.service_title }}</p>
        <p v-if="recording.speaker" class="text-sm text-muted-foreground">
            Speaker: {{ recording.speaker }}
        </p>
        <p v-if="recording.torah_portion" class="text-sm text-muted-foreground">
            Torah portion: {{ recording.torah_portion }}
        </p>
    </div>
</template>
