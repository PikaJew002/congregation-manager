<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import type { ListPage } from '@/lib/list';

const props = defineProps<{
    page: ListPage<unknown>;
    /** Names the links for screen readers, such as "Recordings pages". */
    label: string;
}>();

let numbers = computed(() => props.page.links.slice(1, -1));
</script>

<template>
    <div
        v-if="page.last_page > 1"
        class="flex flex-wrap items-center justify-between gap-3 text-sm"
    >
        <p class="text-muted-foreground tabular-nums">
            Showing {{ page.from }}–{{ page.to }} of {{ page.total }}
        </p>
        <nav class="flex flex-wrap items-center gap-1" :aria-label="label">
            <Button
                v-if="page.prev_page_url"
                variant="ghost"
                size="sm"
                as-child
            >
                <Link :href="page.prev_page_url" rel="prev">
                    <ChevronLeft /> Previous
                </Link>
            </Button>
            <Button v-else variant="ghost" size="sm" disabled>
                <ChevronLeft /> Previous
            </Button>
            <template v-for="(link, i) in numbers" :key="i">
                <Button
                    v-if="link.url"
                    :variant="link.active ? 'secondary' : 'ghost'"
                    size="sm"
                    class="tabular-nums"
                    as-child
                >
                    <Link
                        :href="link.url"
                        :aria-label="`Page ${link.label}`"
                        :aria-current="link.active ? 'page' : undefined"
                    >
                        {{ link.label }}
                    </Link>
                </Button>
                <span v-else class="px-1 text-muted-foreground">…</span>
            </template>
            <Button
                v-if="page.next_page_url"
                variant="ghost"
                size="sm"
                as-child
            >
                <Link :href="page.next_page_url" rel="next">
                    Next <ChevronRight />
                </Link>
            </Button>
            <Button v-else variant="ghost" size="sm" disabled>
                Next <ChevronRight />
            </Button>
        </nav>
    </div>
</template>
