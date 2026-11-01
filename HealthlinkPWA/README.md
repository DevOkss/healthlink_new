# HealthLink PWA

Installable React PWA for **HealthLink**, the community health information system used by BHWs, RHMs, and PHNs in Tangub City.

- **Backend API:** https://healthlink.devokss.online/api
- **Backend runbook:** [`../HealthlinkBackend/DEPLOYMENT.md`](../HealthlinkBackend/DEPLOYMENT.md)
- **PWA deployment:** [DEPLOYMENT.md](DEPLOYMENT.md)

## Features

- Offline-first household, family, member, and family-planning collection using IndexedDB (Dexie) plus a queued sync layer.
- Role-scoped views for BHW, BHW Head, RHM, RHM Head, and PHN.
- Submission workflow and reviewer queues.
- Barangay, year, status, and period filters; barangay choices are limited to the caller's scope.
- Report generation modal (Excel/PDF) with per-barangay output when multiple barangays are selected.
- Installable PWA with an in-app install prompt and cached app shell/API reads.
- Persistent login: relaunching the app keeps the saved session and opens the
  dashboard until the user explicitly logs out.

## Stack

React 19 · Vite 8 · Tailwind CSS 4 · TanStack Query · Dexie · axios · lucide-react · vite-plugin-pwa.

## Local development

```bash
npm ci
npm run dev
```

`VITE_API_URL` is read at build time. If omitted, the app falls back to `http://localhost:8000/api`.

| Script | Purpose |
|---|---|
| `npm run dev` | Vite dev server (PWA service worker disabled in dev) |
| `npm run lint` | ESLint |
| `npm run build` | Production build with `sw.js` and `manifest.webmanifest` |
| `npm run preview` | Serve the built app locally, including the service worker |

## Install prompt

`src/components/status/InstallPrompt.jsx` listens for Chrome's `beforeinstallprompt` event and shows an install modal using the project logo. It hides after installation or when the app is already running in standalone mode.

Test installability with a production build over localhost/HTTPS:

```bash
npm run build
npm run preview
```

The manifest icons are generated from `public/icon.png`:

- `public/icon-192.png`
- `public/icon-512.png` (also used as maskable)

## Deployment

The PWA is a static `dist/` build and is **not** hosted on the backend VPS. See [DEPLOYMENT.md](DEPLOYMENT.md) for build, hosting, and verification requirements.
