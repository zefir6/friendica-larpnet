# Outage page (Cloudflare Worker)

Shows `outage.html` to browsers when nginx, Traefik or the Cloudflare tunnel is
down. While nginx runs, its own maintenance pages (`larpnet-config/maintenance`,
sent as 503) are passed through. Apps and federation get the original error.

`outage.html` is `larpnet-config/maintenance/error.html` with the logo inlined:
nothing on the page may load from the site, which is down when it is shown.

## Deploy

```bash
export CLOUDFLARE_API_TOKEN=... CLOUDFLARE_ACCOUNT_ID=...
npx wrangler deploy --env test   # larpnet-outage-test, test.larpnet.pl
npx wrangler deploy --env=""     # larpnet-outage, larpnet.pl
```

The token needs Workers Scripts: Edit on the account. Merging does not deploy.

## Routes

Set once on the larpnet.pl zone (Workers Routes); a deploy doesn't change them.

- `larpnet.pl/*` -> `larpnet-outage` and `test.larpnet.pl/*` ->
  `larpnet-outage-test`, both **fail open**: the free plan allows 100,000 Worker
  requests a day, and going over must only lose the outage page, not the site.
- Without a Worker, so they don't count towards the limit: `/api/*`,
  `/_matrix/*`, `/inbox*`, `/photo/*`, `/avatar/*`, `/view/*`; on prod also
  `/ping*`, `/.well-known/*`, `/nodeinfo/*`, `/robots.txt`,
  `/larpnet_matrix/unread*`.
- `/sw.js*` also has no Worker: nginx sends it with two Content-Type headers,
  which a Worker merges into one invalid value.

To switch the outage page off, delete the `larpnet.pl/*` route.
