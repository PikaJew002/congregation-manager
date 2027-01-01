import { Container } from '@cloudflare/containers';

/*
 * Media worker for Zoom recordings.
 *
 * Laravel POSTs one signed step to /jobs. The Worker answers 202 and hands the
 * step to one Durable Object per recording (per instance size). That object
 * starts the container, keeps the PHP request open until the command exits,
 * posts the result back to Laravel, and stops the container so it stops
 * billing. Zoom never calls this Worker.
 *
 * The Worker holds no storage keys. Each job carries a temporary R2 credential
 * for the congregation's own bucket, scoped to that recording's folder and a
 * few hours, which Laravel signs. Never log a job: it holds that credential.
 */

export interface Env {
    MEDIA_SMALL: DurableObjectNamespace<MediaSmall>;
    MEDIA_LARGE: DurableObjectNamespace<MediaLarge>;
    MEDIA_WORKER_SECRET: string;
    CALLBACK_URL: string;
}

type Step = 'download' | 'rendition' | 'poster';

interface Job {
    recording_id: number;
    step: Step;
    rendition?: '360p' | '480p' | '720p' | '1080p' | null;
    directory: string;
    download_url?: string | null;
    download_token?: string | null;
    storage: JobStorage;
    sent_at: number;
}

/** A temporary credential for the congregation's bucket, from Laravel. */
interface JobStorage {
    endpoint: string;
    bucket: string;
    access_key_id: string;
    secret_access_key: string;
    session_token: string;
    expires_at: number;
}

interface Running {
    key: string;
    job: Job;
    started_at: number;
    attempts: number;
    /** No container was free on the last try; the watchdog tries again. */
    waiting?: boolean;
    /** When the first try found no free container. */
    waiting_since?: number;
}

const SIGNATURE_HEADER = 'X-Media-Signature';
const MAX_SKEW_SECONDS = 300;
const MAX_ATTEMPTS = 3;
// Laravel's STALL_HOURS must cover this wait plus the longest encode.
const MAX_WAIT_HOURS = 2;

export default {
    async fetch(request: Request, env: Env): Promise<Response> {
        const url = new URL(request.url);
        if (request.method !== 'POST' || url.pathname !== '/jobs') {
            return new Response('Not found', { status: 404 });
        }

        const body = await request.text();
        if (
            !(await verify(
                body,
                request.headers.get(SIGNATURE_HEADER),
                env.MEDIA_WORKER_SECRET,
            ))
        ) {
            return new Response('Bad signature', { status: 401 });
        }

        let job: Job;
        try {
            job = JSON.parse(body) as Job;
        } catch {
            return new Response('Bad JSON', { status: 400 });
        }

        if (
            Math.abs(Date.now() / 1000 - Number(job.sent_at)) > MAX_SKEW_SECONDS
        ) {
            return new Response('Stale request', { status: 401 });
        }
        if (
            !Number.isInteger(job.recording_id) ||
            !job.directory ||
            !['download', 'rendition', 'poster'].includes(job.step)
        ) {
            return new Response('Bad job', { status: 422 });
        }
        if (!validStorage(job.storage)) {
            return new Response('Bad storage credential', { status: 422 });
        }
        if (
            job.step === 'rendition' &&
            !['360p', '480p', '720p', '1080p'].includes(job.rendition ?? '')
        ) {
            return new Response('Bad rendition', { status: 422 });
        }

        const namespace = needsLargeInstance(job)
            ? env.MEDIA_LARGE
            : env.MEDIA_SMALL;
        const stub = namespace.get(
            namespace.idFromName(String(job.recording_id)),
        );

        return stub.accept(job);
    },
};

function validStorage(storage: JobStorage | undefined): boolean {
    if (!storage || typeof storage !== 'object') {
        return false;
    }

    const fields: (keyof JobStorage)[] = [
        'endpoint',
        'bucket',
        'access_key_id',
        'secret_access_key',
        'session_token',
    ];
    if (
        fields.some(
            (field) =>
                typeof storage[field] !== 'string' || storage[field] === '',
        )
    ) {
        return false;
    }

    return (
        storage.endpoint.startsWith('https://') &&
        Number(storage.expires_at) > Date.now() / 1000
    );
}

/** 720p and 1080p need the 4 GiB / 8 GB instance; everything else fits on basic. */
function needsLargeInstance(job: Job): boolean {
    return (
        job.step === 'rendition' &&
        (job.rendition === '720p' || job.rendition === '1080p')
    );
}

function stepKey(job: Job): string {
    return job.step === 'rendition' ? `rendition:${job.rendition}` : job.step;
}

class MediaContainer extends Container<Env> {
    defaultPort = 8080;
    // FFmpeg inside the container does not count as activity, so the idle window
    // must outlast the longest encode. The container is stopped explicitly as
    // soon as the step finishes, so this only matters if something goes wrong.
    sleepAfter = '4h';

    /**
     * Runs this instance has in memory. A count, not a flag: the next step is
     * accepted while the previous run is still reporting to Laravel, so two
     * runs overlap briefly and the first to finish must not mark the other
     * as gone. A reset loses the runs and this count together.
     */
    private activeRuns = 0;

    private get active(): boolean {
        return this.activeRuns > 0;
    }

    /** Called by the Worker. Returns at once; the step keeps running here. */
    async accept(job: Job): Promise<Response> {
        const key = stepKey(job);
        let running = await this.ctx.storage.get<Running>('running');

        // A reset (deploy, eviction, library abort) loses the in-memory run but
        // not the stored flag. A flag with no run behind it is not a duplicate.
        if (running && !this.active) {
            await this.ctx.storage.delete('running');
            running = undefined;
        }

        if (running) {
            if (running.key === key) {
                return Response.json(
                    { accepted: true, duplicate: true, step: key },
                    { status: 202 },
                );
            }

            return Response.json(
                { accepted: false, running: running.key },
                { status: 409 },
            );
        }

        await this.ctx.storage.put<Running>('running', {
            key,
            job,
            started_at: Date.now(),
            attempts: 1,
        });
        await this.armWatchdog();
        this.launch(job);

        return Response.json({ accepted: true, step: key }, { status: 202 });
    }

    /**
     * Runs from the alarm every minute while a step is stored as running. If the
     * run behind it was lost, start it again (twice at most), then give up and
     * report a failure so Laravel shows the retry button instead of hanging.
     * A step waiting for a free container is also started again from here, and
     * that does not count as a lost run.
     */
    async watchdog(): Promise<void> {
        const running = await this.ctx.storage.get<Running>('running');
        if (!running) {
            return;
        }

        if (!this.active && running.waiting) {
            await this.ctx.storage.put<Running>('running', {
                ...running,
                waiting: false,
                started_at: Date.now(),
            });
            this.launch(running.job);
        } else if (!this.active) {
            if (running.attempts >= MAX_ATTEMPTS) {
                await this.ctx.storage.delete('running');
                const [step, rendition] = running.key.split(':') as [
                    Step,
                    Job['rendition'],
                ];
                await this.report(
                    running.job.recording_id,
                    step,
                    rendition ?? null,
                    {
                        ok: false,
                        error: `The media worker lost this step ${MAX_ATTEMPTS} times.`,
                    },
                );

                return;
            }

            console.log(
                `Restarting lost step ${running.key} for recording ${running.job.recording_id}`,
            );
            await this.ctx.storage.put<Running>('running', {
                ...running,
                started_at: Date.now(),
                attempts: running.attempts + 1,
            });
            this.launch(running.job);
        }

        await this.armWatchdog();
    }

    private async armWatchdog(): Promise<void> {
        this.deleteSchedules('watchdog');
        await this.schedule(60, 'watchdog');
    }

    private launch(job: Job): void {
        this.activeRuns++;
        this.ctx.waitUntil(
            this.run(job).finally(() => {
                this.activeRuns--;
            }),
        );
    }

    private async run(job: Job): Promise<void> {
        let result: Record<string, unknown>;

        try {
            // A container from an earlier step may still be shutting down.
            for (let i = 0; i < 60 && this.ctx.container?.running; i++) {
                await new Promise((resolve) => setTimeout(resolve, 500));
            }
            if (this.ctx.container?.running) {
                await this.destroy();
            }

            const response = await this.containerFetch(
                new Request('http://container/run', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(job),
                }),
                this.defaultPort,
            );
            const text = await response.text();

            // The container itself always answers 200. These come from the
            // library: 503 when no instance is free, 429 when starts are rate
            // limited. Neither is a failure of the step, so wait for a slot.
            if (response.status === 503 || response.status === 429) {
                if (await this.waitForCapacity(job, response.status)) {
                    return;
                }
                throw new Error(
                    `no container was free for ${MAX_WAIT_HOURS} hours`,
                );
            }

            const last = text.trim().split('\n').pop() ?? '';

            try {
                result = JSON.parse(last);
            } catch {
                result = {
                    ok: false,
                    error:
                        last === ''
                            ? 'The container connection closed before the step finished.'
                            : `Container answered ${response.status}: ${last.slice(0, 500)}`,
                };
            }
        } catch (error) {
            result = {
                ok: false,
                error: `Container request failed: ${String(error)}`,
            };
        }

        // Shut the container down before reporting: Laravel answers the report by
        // sending the next step, which may land on this same object and must get
        // a fresh container. The work is done, so kill it and stop billing now
        // rather than after sleepAfter.
        await this.ctx.storage.delete('running');
        this.deleteSchedules('watchdog');
        try {
            await this.destroy();
        } catch (error) {
            console.error('Could not stop container', error);
        }

        await this.report(
            job.recording_id,
            job.step,
            job.rendition ?? null,
            result,
        );
    }

    /**
     * Leave the step stored as waiting so the watchdog starts it again within a
     * minute. Returns false once it has waited too long.
     */
    private async waitForCapacity(job: Job, status: number): Promise<boolean> {
        const running = await this.ctx.storage.get<Running>('running');
        const since = running?.waiting_since ?? Date.now();
        if (!running || Date.now() - since >= MAX_WAIT_HOURS * 3_600_000) {
            return false;
        }

        // A start that timed out may still come up later and hold a slot.
        try {
            await this.destroy();
        } catch (error) {
            console.error('Could not stop container', error);
        }

        await this.ctx.storage.put<Running>('running', {
            ...running,
            waiting: true,
            waiting_since: since,
        });
        console.log(
            `Recording ${job.recording_id} ${running.key} is waiting for a free container (${status})`,
        );

        return true;
    }

    override onError(error: unknown): void {
        console.error('Container error', error);
    }

    private async report(
        recordingId: number,
        step: Step,
        rendition: Job['rendition'] | null,
        result: Record<string, unknown>,
    ) {
        console.log(
            `Recording ${recordingId} ${step}${rendition ? ` ${rendition}` : ''}: ${JSON.stringify(result).slice(0, 1000)}`,
        );
        const body = JSON.stringify({
            ...result,
            recording_id: recordingId,
            step,
            rendition,
            sent_at: Math.floor(Date.now() / 1000),
        });
        const signature = await sign(body, this.env.MEDIA_WORKER_SECRET);

        for (let attempt = 0; attempt < 5; attempt++) {
            try {
                const response = await fetch(this.env.CALLBACK_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        [SIGNATURE_HEADER]: signature,
                    },
                    body,
                });
                if (response.ok) {
                    return;
                }
                console.error(
                    `Callback answered ${response.status}: ${(await response.text()).slice(0, 300)}`,
                );
                if (response.status < 500) {
                    return;
                }
            } catch (error) {
                console.error('Callback failed', error);
            }
            await new Promise((resolve) =>
                setTimeout(resolve, 2000 * 2 ** attempt),
            );
        }
    }
}

export class MediaSmall extends MediaContainer {}
export class MediaLarge extends MediaContainer {}

async function hmac(secret: string): Promise<CryptoKey> {
    return crypto.subtle.importKey(
        'raw',
        new TextEncoder().encode(secret),
        { name: 'HMAC', hash: 'SHA-256' },
        false,
        ['sign'],
    );
}

async function sign(body: string, secret: string): Promise<string> {
    const digest = await crypto.subtle.sign(
        'HMAC',
        await hmac(secret),
        new TextEncoder().encode(body),
    );

    return [...new Uint8Array(digest)]
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');
}

async function verify(
    body: string,
    header: string | null,
    secret: string,
): Promise<boolean> {
    if (!header || !secret) {
        return false;
    }
    const expected = new TextEncoder().encode(await sign(body, secret));
    const given = new TextEncoder().encode(header.trim().toLowerCase());
    if (expected.length !== given.length) {
        return false;
    }

    return crypto.subtle.timingSafeEqual(expected, given);
}
