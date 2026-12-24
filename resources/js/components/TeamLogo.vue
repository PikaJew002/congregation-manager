<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import CongregationLogoImage from '@/components/CongregationLogoImage.vue';
import CongregationMark from '@/components/CongregationMark.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { prepareLogo } from '@/lib/logo';
import { destroy, update } from '@/routes/teams/logo';
import type { Team } from '@/types';

const props = defineProps<{
    team: Team;
}>();

const picker = ref<HTMLInputElement | null>(null);
const busy = ref(false);
const error = ref<string>();

const choose = async (event: Event) => {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    // So choosing the same file again still counts as a change.
    input.value = '';

    if (!file) {
        return;
    }

    busy.value = true;
    error.value = undefined;

    let logo: File;

    try {
        logo = await prepareLogo(file);
    } catch {
        busy.value = false;
        error.value =
            'This file could not be opened as an image. Use an SVG, PNG, WebP or JPEG. If you have a PDF or a design file, ask whoever made it for one of those.';

        return;
    }

    router.post(
        update(props.team.slug),
        { logo },
        {
            forceFormData: true,
            preserveScroll: true,
            onError: (errors) => (error.value = errors.logo),
            onFinish: () => (busy.value = false),
        },
    );
};

const remove = () => {
    error.value = undefined;
    router.delete(destroy(props.team.slug), {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
};
</script>

<template>
    <div class="space-y-6">
        <Heading
            variant="small"
            title="Logo"
            description="Shown in the app, and on the unsubscribe and invitation pages"
        />

        <!-- The same finished image is used in light and dark mode, so show both. -->
        <div
            v-if="team.logo"
            class="grid gap-3 sm:grid-cols-2"
            data-test="team-logo-preview"
        >
            <div
                v-for="mode in ['light', 'dark']"
                :key="mode"
                class="flex h-32 items-center justify-center gap-5 rounded-lg border p-4"
                :class="mode === 'dark' ? 'bg-neutral-950' : 'bg-white'"
            >
                <CongregationLogoImage
                    :logo="team.logo"
                    :alt="`${team.name} logo in ${mode} mode`"
                    class="max-h-20 max-w-[70%]"
                />
                <CongregationMark
                    :name="team.name"
                    :logo="team.logo"
                    :class="{ dark: mode === 'dark' }"
                />
            </div>
        </div>

        <div class="grid gap-2">
            <div class="flex items-center gap-3">
                <input
                    ref="picker"
                    type="file"
                    accept="image/*,.svg"
                    class="sr-only"
                    tabindex="-1"
                    aria-label="Logo file"
                    data-test="team-logo-input"
                    @change="choose"
                />
                <Button
                    type="button"
                    :variant="team.logo ? 'outline' : 'default'"
                    :disabled="busy"
                    @click="picker?.click()"
                >
                    {{
                        busy
                            ? 'Working…'
                            : team.logo
                              ? 'Replace logo'
                              : 'Choose logo'
                    }}
                </Button>
                <Button
                    v-if="team.logo"
                    type="button"
                    variant="ghost"
                    :disabled="busy"
                    data-test="team-logo-remove"
                    @click="remove"
                >
                    Remove
                </Button>
            </div>
            <p class="text-xs text-muted-foreground">
                SVG is best, then PNG with a transparent background. WebP and
                JPEG work too. Empty space around the logo is trimmed, and a
                background it shows up on is chosen for you.
            </p>
            <InputError :message="error" />
        </div>
    </div>
</template>
