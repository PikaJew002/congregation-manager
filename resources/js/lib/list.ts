import { router } from '@inertiajs/vue3';

/** One page of a list, as Laravel's paginator sends it. */
export type ListPage<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    /** Previous, the page numbers with "..." for gaps, then next. */
    links: Array<{ url: string | null; label: string; active: boolean }>;
};

/** A field a list can be sorted by. The kind words the direction. */
export type SortOption = {
    value: string;
    label: string;
    kind: 'date' | 'text' | 'number';
};

/** Where a visit still on its way is going. */
let pending: URL | null = null;

/**
 * Show the current list with a different order or filter, from its first page.
 * The choice is kept in the URL; null takes a parameter out. With replace, Back
 * skips the list as it was.
 */
export function visitList(
    changes: Record<string, string | null>,
    { replace = false } = {},
): void {
    // A second change before the first has loaded adds to it.
    const url = new URL(pending ?? window.location.href);
    url.searchParams.delete('page');

    for (const [name, value] of Object.entries(changes)) {
        if (value === null) {
            url.searchParams.delete(name);
        } else {
            url.searchParams.set(name, value);
        }
    }

    pending = url;
    router.visit(url, {
        preserveScroll: true,
        preserveState: true,
        replace,
        onFinish: () => {
            if (pending === url) {
                pending = null;
            }
        },
    });
}
