# Media worker

Cloudflare Worker + Durable Objects + container that run the Zoom recording media steps for Laravel. The design is in `docs/plans/zoom-recording-container.md`.

- `src/index.ts`: the Worker (`POST /jobs`, signed by Laravel) and the `MediaSmall` (`basic`) / `MediaLarge` (`standard-1`) container objects. 720p and 1080p go to `MediaLarge`. Everything else goes to `MediaSmall`.
- `container/`: PHP + FFmpeg. One request runs one step (`download`, `rendition`, `poster`) through `scripts/hls_package.sh`, which is copied in at deploy time.

Each object reports the result to Laravel at `CALLBACK_URL`, then destroys its container so billing stops. A watchdog alarm restarts a step whose run was lost (up to 3 tries), and Laravel fails any step with no report after 6 hours.

Recordings run in parallel, up to `max_instances` containers of each size. When none is free, the step waits and tries again every minute for up to 2 hours before it is reported as failed.

## Deploy

Docker must be running.

```bash
npm install
npm run deploy
```

Secret: `MEDIA_WORKER_SECRET` only. Change it with `npx wrangler secret put MEDIA_WORKER_SECRET`, and set the same value on Laravel Cloud.

The Worker and containers hold no storage keys. Laravel signs a temporary R2 credential for each job, scoped to the recording's folder in the congregation's own bucket, and sends it in the job. Do not log jobs.

After deploying this version, delete the old secrets: `npx wrangler secret delete R2_ACCESS_KEY_ID` and `npx wrangler secret delete R2_SECRET_ACCESS_KEY`.

Logs: `npx wrangler tail`.
