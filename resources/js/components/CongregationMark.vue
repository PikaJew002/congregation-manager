<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { computed } from 'vue';
import { getInitials } from '@/composables/useInitials';
import { logoFitsSquare } from '@/lib/logo';
import { cn } from '@/lib/utils';
import type { CongregationLogo } from '@/types';

/**
 * A congregation in a small square: its logo, or its initials when it has no
 * logo or the logo is too wide to read at this size.
 */
const props = defineProps<{
    name: string;
    logo?: CongregationLogo | null;
    class?: HTMLAttributes['class'];
}>();

const square = computed(() =>
    props.logo && logoFitsSquare(props.logo) ? props.logo : null,
);
</script>

<template>
    <span
        aria-hidden="true"
        :class="
            cn(
                'flex aspect-square size-8 shrink-0 items-center justify-center overflow-hidden rounded-md text-xs font-semibold',
                !square && 'bg-muted text-muted-foreground',
                square?.backdrop && 'ring-1 ring-black/10 dark:ring-white/10',
                props.class,
            )
        "
        :style="
            square?.backdrop ? { backgroundColor: square.backdrop } : undefined
        "
    >
        <img
            v-if="square"
            :src="square.url"
            :width="square.width"
            :height="square.height"
            alt=""
            class="size-full object-contain"
        />
        <template v-else>{{ getInitials(name) }}</template>
    </span>
</template>
