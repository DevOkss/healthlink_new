# HealthLink PWA - Deployment (manual)

**Backend API:** https://healthlink.devokss.online/api
**Backend runbook:** `../HealthlinkBackend/DEPLOYMENT.md`
**Live PWA:** deployed manually by the project owner (not on the VPS)

The PWA is a static Vite build (`dist/`). It talks to the Laravel API over
HTTPS using a bearer token. It is not served by the VPS and must not be added to
the LabSync proxy.

## API URL

`VITE_API_URL` is read at **build time** and baked into the bundle.

`.env` and `.env.example`:

```dotenv
VITE_API_URL=https://healthlink.devokss.online/api
```

`src/services/api.js` uses it as the axios `baseURL` and falls back to
`http://localhost:8000/api` only when the variable is missing. After changing
the URL, rebuild - editing `dist/` by hand does nothing.

## Build

```powershell
cd "D:\2026 FREELANCE\NEW-ESLIT\HealthlinkPWA"
npm ci
npm run build
```

Output: `dist/` (gitignored). The current local build already points at the
production API.

## Deploy

Upload the contents of `dist/` to the static host. Requirements:

- HTTPS (the API is HTTPS; mixed content is blocked)
- SPA fallback: every unknown path returns `index.html` (React Router routes
  such as `/login` and `/dashboard` are client-side)
- serve `sw.js` and `manifest.webmanifest` from the site root
- root base path `/` (the current `vite.config.js` has no `base` override)

If the PWA is hosted under a subpath (for example
`https://devokss.github.io/healthlink/`), set `base: '/healthlink/'` in
`vite.config.js` and change Workbox `navigateFallback` to
`/healthlink/index.html`, then rebuild. Without that, assets and the service
worker 404 under the subpath.

Do not deploy the PWA until the backend is reachable at
`https://healthlink.devokss.online/up`.

## CORS and auth

- Backend CORS is open (`allowed_origins => ['*']`, no credentials); the PWA
  authenticates with `Authorization: Bearer <token>`, not cookies.
- If backend CORS is tightened, add the exact PWA origin (scheme + host, no
  trailing slash) to `config/cors.php` and rebuild the backend config cache.
- Login uses `username` + `password` against `POST /api/login`; the token is
  stored in `localStorage` as `healthlink_token`.

## Offline cache

`vite.config.js` uses Workbox `NetworkFirst` for any URL matching
`/^https?:\/\/[^/]+\/api\/.*/i`, so API reads are cached regardless of whether
the PWA runs against localhost or production. Mutations are queued by the app's
own offline layer. If the API path prefix ever changes, update this pattern too.

## Verify after deploying

1. Open the PWA and log in with a backend account (the first-deploy `admin`
   account, or a user created by an admin).
2. Browser DevTools -> Network: API calls must go to
   `https://healthlink.devokss.online/api/...` and return 200.
3. Reload once, go offline, reload again: the app shell should still load and
   recent reads should come from cache.
4. Download a report (Excel/PDF): it must use the authenticated request path,
   not `window.open`.

## Rollback

Keep the previous `dist/` output (or rebuild from the previous commit) and
re-upload it. No backend change is required.
