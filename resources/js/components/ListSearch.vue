<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { Input } from '@/components/ui/input';

const props = defineProps<{
    /** The search the list is showing. */
    modelValue: string;
    /** What can be searched, such as "Search title, speaker or date". */
    placeholder: string;
}>();

const emit = defineEmits<{
    /** Sent once typing pauses. */
    'update:modelValue': [value: string];
}>();

const DELAY_MS = 300;

let term = ref(props.modelValue);
let sent = props.modelValue;
let timer: ReturnType<typeof setTimeout> | undefined;

watch(term, (value) => {
    clearTimeout(timer);

    if (value.trim() !== sent) {
        timer = setTimeout(() => {
            sent = value.trim();
            emit('update:modelValue', sent);
        }, DELAY_MS);
    }
});

// The list changed some other way, such as the Back button. The answer to our
// own search is left alone: more may have been typed since.
watch(
    () => props.modelValue,
    (value) => {
        if (value !== sent) {
            sent = value;
            term.value = value;
        }
    },
);

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Input
        v-model="term"
        type="search"
        maxlength="200"
        :placeholder="placeholder"
        :aria-label="placeholder"
    />
</template>
