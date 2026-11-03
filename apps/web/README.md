# FatooraBridge dashboard (`apps/web`)

Merchant dashboard for FatooraBridge: React 19, TypeScript, Vite, TanStack Router and Query, Tailwind CSS v4, Radix primitives, i18next. Decision D2 in [docs/architecture](../../docs/architecture/README.md).

```bash
npm install
npm run dev        # http://localhost:5173, proxies /app, /api, /sanctum to the API
npm test           # vitest
npm run typecheck && npm run lint && npm run build
```

Local setup with the API and queue worker: [docs/development/local-setup.md](../../docs/development/local-setup.md).

## How it talks to the API

- Sanctum cookie session on the same origin. `lib/api.ts` fetches the CSRF cookie once, echoes `X-XSRF-TOKEN` on unsafe requests, and retries once on 419.
- Tenant-scoped requests carry `X-Organization-Id`. Query keys for tenant data start with `['org', organizationId, …]`, and switching organization drops them all.
- `Accept-Language` follows the UI language, so server-side explanations come back in Arabic when they exist.
- Permissions per organization come with `/app/auth/me` and only decide what is shown. Every action is authorized again on the server.

## Design rules

- **Arabic first.** `ar` is the default language and RTL the default direction. Layout uses logical properties only (`ps-`, `me-`, `start-`, `border-s`), so English mirrors without separate styles. Directional icons carry `flip-rtl`. The 30-day chart runs right-to-left in Arabic.
- **ZATCA's own Arabic terms**: اعتماد (clearance), إبلاغ (reporting), إشعار دائن / مدين, معرّف ختم التشفير, وحدة الفوترة (EGS). Arabic plurals use all six i18next plural forms.
- **Numbers**: Western digits in both languages, as on Saudi tax invoices; tabular figures (`.num`) wherever numbers line up.
- **Currency**: the Saudi Riyal sign U+20C1 from the OFL-licensed `@emran-alhaddad/saudi-riyal-font`, loaded only for that code point. The amount group is isolated LTR so the sign stays left of the number.
- **Dates**: Gregorian with the Umm al-Qura Hijri date alongside, calendar days in `Asia/Riyadh`.
- **Type**: IBM Plex Sans Arabic / IBM Plex Sans / IBM Plex Mono, self-hosted (no third-party font requests).
- **Palette**: warm sand neutrals, deep palm green (`brand-*`) and a restrained gold used for the test environment. The tokens live in `src/styles/app.css`. White-labelling later overrides only `--color-brand-*`.
- **Mark**: an arch that reads both as a bridge and as a Najdi doorway. The sign-in panel uses a fine eight-pointed-star (khatam) lattice at low opacity.
- **Honesty in the UI**: local validation, the official SDK and ZATCA's answer are three separate results. ZATCA messages are shown verbatim. Our explanations of unverified codes are labelled as our interpretation. Health is described as a technical check, not legal compliance. A non-affiliation note sits in the sidebar and on the sign-in page.
- **Test vs live**: the environment switch is always in the header, and the test environment shows a gold banner.

## Structure

```
src/
  auth/session.tsx        signed-in user, organization, environment, permissions
  components/shell/       app shell, sidebar, top bar, wordmark
  components/ui/          Button, Field, Panel, Badge, Money, Dialog, notices
  features/               one folder per area (overview, documents, egs, business, developers, settings, auth)
  i18n/                   ar.ts (primary), en.ts
  lib/                    api client, types, formatting, storage
  test/                   vitest
```
