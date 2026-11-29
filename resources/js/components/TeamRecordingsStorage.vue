<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type RecordingsStorageSettings = {
    accountId: string | null;
    jurisdiction: 'default' | 'eu';
    bucket: string | null;
    accessKeyId: string | null;
    hasSecret: boolean;
    publicUrl: string | null;
    checkedAt: string | null;
    steps: StorageCheckStep[];
    problem: string | null;
    isPlatformBucket: boolean;
    corsRule: string;
};

export type StorageCheckStep = {
    key: string;
    label: string;
    passed: boolean | null;
    reason: string | null;
    optional?: boolean;
};

const props = defineProps<{
    teamSlug: string;
    settings: RecordingsStorageSettings;
}>();

const form = useForm({
    r2_account_id: props.settings.accountId ?? '',
    r2_jurisdiction: props.settings.jurisdiction,
    r2_bucket: props.settings.bucket ?? '',
    r2_access_key_id: props.settings.accessKeyId ?? '',
    r2_secret_access_key: '',
    clear_r2_secret_access_key: false,
    public_media_url: props.settings.publicUrl ?? '',
});

const secretPlaceholder = computed(() => {
    if (form.clear_r2_secret_access_key) {
        return 'Will be cleared on save';
    }

    return props.settings.hasSecret
        ? 'Saved. Leave blank to keep it.'
        : 'Not set';
});

const markSecretForClear = () => {
    form.clear_r2_secret_access_key = true;
    form.r2_secret_access_key = '';
};

const undoClearSecret = () => {
    form.clear_r2_secret_access_key = false;
};

const publicUrlExample = 'https://media.example.org';

const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const checking = ref(false);
const copied = ref(false);

const complete = computed(
    () =>
        !!props.settings.accountId &&
        !!props.settings.bucket &&
        !!props.settings.accessKeyId &&
        props.settings.hasSecret &&
        !!props.settings.publicUrl,
);

const checkedAt = computed(() =>
    props.settings.checkedAt
        ? new Date(props.settings.checkedAt).toLocaleString()
        : null,
);

const copyCors = async () => {
    await navigator.clipboard.writeText(props.settings.corsRule);
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
};

const check = () => {
    router.post(
        `/settings/teams/${props.teamSlug}/storage/check`,
        {},
        {
            preserveScroll: true,
            onStart: () => (checking.value = true),
            onFinish: () => (checking.value = false),
        },
    );
};

const submit = () => {
    form.patch(`/settings/teams/${props.teamSlug}/storage`, {
        preserveScroll: true,
        onSuccess: () =>
            form.reset('r2_secret_access_key', 'clear_r2_secret_access_key'),
    });
};
</script>

<template>
    <div class="space-y-6">
        <Heading
            variant="small"
            title="Recordings storage"
            description="The congregation's own Cloudflare R2 bucket. Recordings are processed by this app and saved there, and your website plays them from it."
        />

        <ol class="list-decimal space-y-2 pl-5 text-sm text-muted-foreground">
            <li>
                In Cloudflare, open <strong>R2</strong> and create a bucket.
                Turning on R2 needs a card on file, even on the free plan.
            </li>
            <li>
                In the bucket's <strong>Settings</strong>, connect a custom
                domain such as <code>media.example.org</code> (recommended), or
                turn on the r2.dev address, which Cloudflare limits and does not
                recommend for websites.
            </li>
            <li>
                In the same Settings, under <strong>CORS policy</strong>, add
                this rule so browsers can play recordings on your website:
            </li>
        </ol>

        <div class="relative rounded-lg border bg-muted/40 p-4">
            <pre
                class="overflow-x-auto text-xs"
            ><code>{{ settings.corsRule }}</code></pre>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                class="absolute top-2 right-2"
                aria-label="Copy CORS rule"
                @click="copyCors"
            >
                <Check v-if="copied" class="h-4 w-4" />
                <Copy v-else class="h-4 w-4" />
            </Button>
        </div>

        <ol
            start="4"
            class="list-decimal space-y-2 pl-5 text-sm text-muted-foreground"
        >
            <li>
                Under <strong>R2 → Manage API tokens</strong>, create an API
                token with <strong>Object Read &amp; Write</strong>, applied to
                <strong>this bucket only</strong>. Copy its access key ID and
                secret access key below. Cloudflare shows the secret once.
            </li>
            <li>Save, then check.</li>
        </ol>

        <form class="space-y-6" @submit.prevent="submit">
            <div class="grid gap-4 sm:grid-cols-[1fr_12rem]">
                <div class="grid gap-2">
                    <Label for="r2_account_id">Account ID</Label>
                    <Input
                        id="r2_account_id"
                        v-model="form.r2_account_id"
                        autocomplete="off"
                    />
                    <p class="text-xs text-muted-foreground">
                        On the R2 overview page in Cloudflare.
                    </p>
                    <InputError :message="form.errors.r2_account_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="r2_jurisdiction">Jurisdiction</Label>
                    <select
                        id="r2_jurisdiction"
                        v-model="form.r2_jurisdiction"
                        class="h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                    >
                        <option value="default">Default</option>
                        <option value="eu">European Union</option>
                    </select>
                    <InputError :message="form.errors.r2_jurisdiction" />
                </div>
            </div>

            <div class="grid gap-2">
                <Label for="r2_bucket">Bucket name</Label>
                <Input
                    id="r2_bucket"
                    v-model="form.r2_bucket"
                    autocomplete="off"
                />
                <InputError :message="form.errors.r2_bucket" />
            </div>

            <div class="grid gap-2">
                <Label for="public_media_url">Public address</Label>
                <Input
                    id="public_media_url"
                    v-model="form.public_media_url"
                    :placeholder="publicUrlExample"
                    autocomplete="off"
                />
                <p class="text-xs text-muted-foreground">
                    The bucket's custom domain or r2.dev address. Links to
                    recordings on your website start with it.
                </p>
                <InputError :message="form.errors.public_media_url" />
            </div>

            <div class="grid gap-2">
                <Label for="r2_access_key_id">Access key ID</Label>
                <Input
                    id="r2_access_key_id"
                    v-model="form.r2_access_key_id"
                    autocomplete="off"
                />
                <InputError :message="form.errors.r2_access_key_id" />
            </div>

            <div class="grid gap-2">
                <Label for="r2_secret_access_key">Secret access key</Label>
                <div class="flex gap-2">
                    <Input
                        id="r2_secret_access_key"
                        v-model="form.r2_secret_access_key"
                        type="password"
                        autocomplete="off"
                        :disabled="form.clear_r2_secret_access_key"
                        :placeholder="secretPlaceholder"
                    />
                    <Button
                        v-if="
                            settings.hasSecret &&
                            !form.clear_r2_secret_access_key
                        "
                        type="button"
                        variant="outline"
                        @click="markSecretForClear"
                    >
                        Clear
                    </Button>
                    <Button
                        v-else-if="form.clear_r2_secret_access_key"
                        type="button"
                        variant="outline"
                        @click="undoClearSecret"
                    >
                        Undo
                    </Button>
                </div>
                <p class="text-xs text-muted-foreground">
                    Kept encrypted and never shown again. The app uses it to
                    give each recording job access to that recording's folder
                    only, for a few hours.
                </p>
                <InputError :message="form.errors.r2_secret_access_key" />
            </div>

            <Button type="submit" :disabled="form.processing">Save</Button>
        </form>

        <div v-if="complete" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-medium">Check</h3>
                    <p class="text-xs text-muted-foreground">
                        Writes a small test file, opens it the way your website
                        will, then deletes it. Recordings stay off until every
                        step passes.
                        <template v-if="checkedAt">
                            Last checked {{ checkedAt }}.
                        </template>
                    </p>
                </div>
                <Badge :variant="settings.problem ? 'secondary' : 'default'">
                    {{ settings.problem ? 'Not ready' : 'Ready' }}
                </Badge>
            </div>

            <p
                v-if="settings.isPlatformBucket"
                class="rounded-lg border p-3 text-sm text-muted-foreground"
            >
                This is the platform's former public recordings bucket. It now
                belongs to this congregation: the move and cleanup commands will
                not copy onto it or delete from it.
            </p>

            <div
                v-for="step in settings.steps"
                :key="step.key"
                class="space-y-1 rounded-lg border p-4"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium">
                        {{ step.label }}
                        <span
                            v-if="step.optional"
                            class="font-normal text-muted-foreground"
                            >(optional)</span
                        >
                    </span>
                    <Badge
                        v-if="step.passed !== null"
                        :variant="
                            step.passed
                                ? 'default'
                                : step.optional
                                  ? 'secondary'
                                  : 'destructive'
                        "
                    >
                        {{ step.passed ? 'Passing' : 'Not passing' }}
                    </Badge>
                    <Badge v-else variant="outline">Not checked</Badge>
                </div>
                <p
                    v-if="step.passed === false && step.reason"
                    class="text-xs"
                    :class="
                        step.optional
                            ? 'text-muted-foreground'
                            : 'text-destructive'
                    "
                >
                    {{ step.reason }}
                </p>
            </div>

            <p v-if="settings.problem" class="text-sm text-muted-foreground">
                {{ settings.problem }}
            </p>

            <Button
                type="button"
                variant="outline"
                :disabled="checking"
                @click="check"
            >
                {{ settings.checkedAt ? 'Check again' : 'Check' }}
            </Button>
            <InputError :message="errors.storage_check" />
        </div>
    </div>
</template>
