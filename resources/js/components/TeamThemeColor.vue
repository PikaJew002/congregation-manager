<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isColor, themeShades } from '@/lib/themeColor';
import { update } from '@/routes/teams/theme-color';
import type { Team } from '@/types';

const props = defineProps<{
    team: Team & { themeColor?: string | null };
}>();

const form = useForm({ theme_color: props.team.themeColor ?? '' });

const typed = computed(() => {
    const value = form.theme_color.trim();

    return value === '' || value.startsWith('#') ? value : `#${value}`;
});

const previews = computed(() =>
    isColor(typed.value)
        ? (['light', 'dark'] as const).map((mode) => ({
              mode,
              ...themeShades(typed.value, mode),
          }))
        : [],
);

const save = () =>
    form.patch(update(props.team.slug).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.theme_color = props.team.themeColor ?? '';
            form.defaults();
        },
    });

const remove = () => {
    form.theme_color = '';
    save();
};
</script>

<template>
    <form class="space-y-6" @submit.prevent="save">
        <Heading
            variant="small"
            title="Theme color"
            description="Buttons and links on the unsubscribe and invitation pages"
        />

        <div
            v-if="previews.length"
            class="grid gap-3 sm:grid-cols-2"
            data-test="theme-color-preview"
        >
            <div
                v-for="preview in previews"
                :key="preview.mode"
                class="flex h-24 items-center justify-center gap-5 rounded-lg border p-4 text-sm font-medium"
                :class="preview.mode === 'dark' ? 'bg-neutral-950' : 'bg-white'"
            >
                <span
                    class="rounded-md px-4 py-2"
                    :style="{
                        backgroundColor: preview.button,
                        color: preview.buttonText,
                    }"
                    >Button</span
                >
                <span
                    class="underline underline-offset-4"
                    :style="{ color: preview.link }"
                    >Link</span
                >
            </div>
        </div>

        <div class="grid gap-2">
            <Label for="theme_color">Color</Label>
            <div class="flex items-center gap-3">
                <input
                    type="color"
                    aria-label="Pick a color"
                    class="h-9 w-12 shrink-0 cursor-pointer rounded-md border bg-transparent p-1"
                    :value="isColor(typed) ? typed : '#171717'"
                    @input="
                        form.theme_color = (
                            $event.target as HTMLInputElement
                        ).value
                    "
                />
                <Input
                    id="theme_color"
                    v-model="form.theme_color"
                    class="w-32 font-mono"
                    placeholder="#173b63"
                    maxlength="7"
                    spellcheck="false"
                />
                <Button
                    type="submit"
                    :disabled="form.processing || !form.isDirty"
                    data-test="theme-color-save"
                    >Save</Button
                >
                <Button
                    v-if="team.themeColor"
                    type="button"
                    variant="ghost"
                    :disabled="form.processing"
                    @click="remove"
                    >Remove</Button
                >
            </div>
            <p class="text-xs text-muted-foreground">
                Button text switches between black and white, and links are
                darkened or lightened where needed, so both stay readable.
            </p>
            <InputError :message="form.errors.theme_color" />
        </div>
    </form>
</template>
