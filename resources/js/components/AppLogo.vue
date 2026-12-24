<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import CongregationLogoImage from '@/components/CongregationLogoImage.vue';
import CongregationMark from '@/components/CongregationMark.vue';
import { logoIsWide } from '@/lib/logo';

const page = usePage();
const name = page.props.name;
const team = computed(() => page.props.currentTeam);
const logo = computed(() => team.value?.logo ?? null);
</script>

<template>
    <!-- A wide logo gets the whole row, and initials when the sidebar is collapsed. -->
    <template v-if="team && logo && logoIsWide(logo)">
        <CongregationLogoImage
            :logo="logo"
            :alt="team.name"
            class="max-h-10 max-w-full min-w-0 group-data-[collapsible=icon]:hidden"
        />
        <CongregationMark
            :name="team.name"
            :logo="logo"
            class="hidden group-data-[collapsible=icon]:flex"
        />
    </template>
    <template v-else>
        <CongregationMark v-if="team && logo" :name="team.name" :logo="logo" />
        <div
            v-else
            class="flex aspect-square size-8 items-center justify-center rounded-md bg-sidebar-primary text-sidebar-primary-foreground"
        >
            <AppLogoIcon
                class="size-5 fill-current text-white dark:text-black"
            />
        </div>
        <div class="ml-1 grid flex-1 text-left text-sm">
            <span class="mb-0.5 truncate leading-tight font-semibold">{{
                name
            }}</span>
        </div>
    </template>
</template>
