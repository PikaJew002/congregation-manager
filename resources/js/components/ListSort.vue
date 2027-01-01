<script setup lang="ts">
import { ArrowDown, ArrowUp } from '@lucide/vue';
import { computed, useId } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { SortOption } from '@/lib/list';

const props = defineProps<{
    options: SortOption[];
}>();

/** A field name for ascending, or "-" and the name for descending. */
const sort = defineModel<string>({ required: true });

const labelId = useId();

const directions: Record<SortOption['kind'], { asc: string; desc: string }> = {
    date: { asc: 'Oldest first', desc: 'Newest first' },
    text: { asc: 'A–Z', desc: 'Z–A' },
    number: { asc: 'Lowest first', desc: 'Highest first' },
};

let descending = computed(() => sort.value.startsWith('-'));
let field = computed(() => sort.value.replace(/^-/, ''));
let kind = computed(
    () => props.options.find((o) => o.value === field.value)?.kind ?? 'text',
);
let direction = computed(
    () => directions[kind.value][descending.value ? 'desc' : 'asc'],
);

// Names start at A; dates and numbers start at the newest or highest.
const chooseField = (value: unknown) => {
    const option = props.options.find((o) => o.value === value);

    if (option && option.value !== field.value) {
        sort.value = option.kind === 'text' ? option.value : `-${option.value}`;
    }
};

const reverse = () => {
    sort.value = descending.value ? field.value : `-${field.value}`;
};
</script>

<template>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <span :id="labelId" class="text-muted-foreground">Sort by</span>
        <Select :model-value="field" @update:model-value="chooseField">
            <SelectTrigger size="sm" :aria-labelledby="labelId">
                <SelectValue />
            </SelectTrigger>
            <SelectContent align="end">
                <SelectItem
                    v-for="option in options"
                    :key="option.value"
                    :value="option.value"
                >
                    {{ option.label }}
                </SelectItem>
            </SelectContent>
        </Select>
        <Button
            variant="outline"
            size="sm"
            :aria-label="`${direction}. Reverse the order`"
            @click="reverse"
        >
            <ArrowDown v-if="descending" />
            <ArrowUp v-else />
            {{ direction }}
        </Button>
    </div>
</template>
