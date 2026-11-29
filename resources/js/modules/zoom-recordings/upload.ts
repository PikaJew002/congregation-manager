/*
 * Uploads an MP4 straight to the congregation's bucket, one part at a time,
 * over URLs the app presigns. The file never passes through the app, so a
 * 2 GB recording is not held back by request size limits.
 */

export type UploadStart = {
    recording_id: number;
    part_size: number;
    parts: number;
};

export type UploadEndpoints = {
    parts: (recordingId: number) => string;
    complete: (recordingId: number) => string;
};

export class UploadError extends Error {}

const CONCURRENCY = 3;
const URL_BATCH = 20;
const ATTEMPTS = 4;

const xsrfToken = () =>
    decodeURIComponent(
        document.cookie
            .split('; ')
            .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );

/** POST or DELETE JSON to the app, throwing its message on failure. */
export async function appRequest<T>(
    url: string,
    method: 'POST' | 'DELETE',
    body?: unknown,
): Promise<T> {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        const errors = data?.errors
            ? Object.values(data.errors as Record<string, string[]>).flat()
            : [];
        throw new UploadError(
            errors[0] ??
                data?.message ??
                `The app answered ${response.status}.`,
        );
    }

    return data as T;
}

/** PUT one part to its presigned URL and return the ETag R2 gives it. */
function putPart(
    url: string,
    blob: Blob,
    onProgress: (loaded: number) => void,
    signal: AbortSignal,
): Promise<string> {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('PUT', url);
        xhr.upload.onprogress = (event) => onProgress(event.loaded);
        xhr.onload = () => {
            if (xhr.status < 200 || xhr.status >= 300) {
                reject(new PartError(xhr.status));

                return;
            }

            const etag = xhr.getResponseHeader('ETag');
            if (!etag) {
                reject(
                    new UploadError(
                        'The bucket did not share the part’s ETag. Add ETag to ExposeHeaders in its CORS rule.',
                    ),
                );

                return;
            }

            resolve(etag);
        };
        xhr.onerror = () => reject(new PartError(0));
        signal.addEventListener('abort', () => {
            xhr.abort();
            reject(new DOMException('Upload cancelled', 'AbortError'));
        });
        xhr.send(blob);
    });
}

class PartError extends Error {
    constructor(public status: number) {
        super(`Part upload failed (${status || 'network error'}).`);
    }
}

const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Send every part, three at a time, retrying each a few times. A 403 means
 * the presigned URL expired, so it is signed again before the next try.
 */
export async function uploadParts(
    file: File,
    start: UploadStart,
    endpoints: UploadEndpoints,
    onProgress: (sentBytes: number) => void,
    signal: AbortSignal,
): Promise<Array<{ number: number; etag: string }>> {
    const urls = new Map<number, string>();
    const pending = new Map<number, Promise<void>>();
    const loaded = new Map<number, number>();
    const done: Array<{ number: number; etag: string }> = [];
    let next = 1;

    const report = () =>
        onProgress([...loaded.values()].reduce((sum, n) => sum + n, 0));

    const sign = async (number: number, fresh = false): Promise<string> => {
        if (fresh) {
            urls.delete(number);
        }
        if (!urls.has(number)) {
            if (!pending.has(number)) {
                const batch = [];
                for (
                    let n = number;
                    n <= start.parts && batch.length < URL_BATCH;
                    n++
                ) {
                    if (!urls.has(n) && !pending.has(n)) {
                        batch.push(n);
                    }
                }
                const request = appRequest<{ urls: Record<string, string> }>(
                    endpoints.parts(start.recording_id),
                    'POST',
                    { parts: batch },
                ).then((data) => {
                    for (const [n, url] of Object.entries(data.urls)) {
                        urls.set(Number(n), url);
                    }
                });
                batch.forEach((n) => pending.set(n, request));
                try {
                    await request;
                } finally {
                    batch.forEach((n) => pending.delete(n));
                }
            } else {
                await pending.get(number);
            }
        }

        const url = urls.get(number);
        if (!url) {
            throw new UploadError(`The app did not sign part ${number}.`);
        }

        return url;
    };

    const sendPart = async (number: number) => {
        const from = (number - 1) * start.part_size;
        const blob = file.slice(
            from,
            Math.min(from + start.part_size, file.size),
        );

        for (let attempt = 1; ; attempt++) {
            if (signal.aborted) {
                throw new DOMException('Upload cancelled', 'AbortError');
            }

            try {
                const url = await sign(number, attempt > 1);
                const etag = await putPart(
                    url,
                    blob,
                    (bytes) => {
                        loaded.set(number, bytes);
                        report();
                    },
                    signal,
                );
                loaded.set(number, blob.size);
                report();
                done.push({ number, etag });

                return;
            } catch (error) {
                if (!(error instanceof PartError) || attempt >= ATTEMPTS) {
                    if (error instanceof PartError && error.status === 0) {
                        throw new UploadError(
                            'Parts could not reach the bucket. Check your connection, and that the bucket’s CORS rule allows PUT.',
                        );
                    }
                    throw error;
                }
                loaded.set(number, 0);
                report();
                await wait(1000 * 2 ** attempt);
            }
        }
    };

    const worker = async () => {
        while (next <= start.parts) {
            const number = next++;
            await sendPart(number);
        }
    };

    await Promise.all(
        Array.from({ length: Math.min(CONCURRENCY, start.parts) }, worker),
    );

    return done.sort((a, b) => a.number - b.number);
}

/**
 * Zoom names downloads like "GMT20261121-143012_Recording_1920x1080.mp4".
 * Returns that moment as a datetime-local value in the congregation's time
 * zone, or null when the name has no Zoom timestamp.
 */
export function recordedAtFromFilename(
    name: string,
    timezone: string,
): string | null {
    const match = name.match(/GMT(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})/);
    if (!match) {
        return null;
    }

    const [, y, mo, d, h, mi, s] = match.map(Number);
    const moment = new Date(Date.UTC(y, mo - 1, d, h, mi, s));
    if (Number.isNaN(moment.getTime())) {
        return null;
    }

    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', {
            timeZone: timezone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        })
            .formatToParts(moment)
            .map((part) => [part.type, part.value]),
    );

    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export const formatBytes = (bytes: number) =>
    bytes >= 1024 ** 3
        ? `${(bytes / 1024 ** 3).toFixed(2)} GB`
        : `${(bytes / 1024 ** 2).toFixed(0)} MB`;
