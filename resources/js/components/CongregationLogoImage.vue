<script setup lang="ts">
import type { CongregationLogo } from '@/types';

/** The whole logo at its own shape. Size it with max-h and max-w classes. */
defineProps<{
    logo: CongregationLogo;
    alt: string;
}>();
</script>

<template>
    <img
        :src="logo.url"
        :width="logo.width"
        :height="logo.height"
        :alt="alt"
        class="h-auto w-auto rounded-md object-contain"
    />
</template>
