# Weather header candidate

Staging feature branch only. No host writes, migrations run on servers, subscription purchase or provider activation. Islamabad and Dubai are coarse city-centre presets, not inferred employee locations. Owner can add/edit/deactivate offices. Personal selection reuses `user_ui_preferences`; the separate additive `header_weather_settings` table stores Owner global controls and office configuration, default OFF/unapproved. No existing ERP tables or operational calculations change.

## Pre-implementation cost assessment / implementation limits

- Benefit: subtle local context/polish without consuming workspace space. It is decorative, never an operational weather alert.
- CPU: maximum 20 paints/s and 24 simple particles (rain); non-precipitation uses 8 FPS. No frame-loop DOM/style reads, blur filters, shadows or WebGL. Events/observers control activity. Hidden/unfocused/offscreen/occluded/reduced-motion/expired and 60-second idle states cancel timers/RAF and release canvas/particle resources. Focus/input resumes automatically.
- GPU/memory: one alpha canvas, max 1280×80 backing pixels regardless of device DPR: 0.39 MiB raw pixel data, roughly 0.78 MiB for two buffers, excluding browser/driver overhead. No full-page layer, no control z-index/layout changes. Real CPU/GPU/battery numbers remain hardware/browser dependent; these are budgets, not measured usage claims.
- Browser network: no weather requests, geolocation or analytics. Self-hosted existing Vite entry, cacheable normally. No polling. Cached weather expires after 30 minutes; navigation reads the next snapshot. Owner global/office changes affect other already-open tabs on navigation or expiry, not instant push.
- Server: cache-only render, plus small settings/preference reads. Scheduled background checks every five minutes only when globally enabled, approved and configured; refresh only active, opted-in employees' selected offices. The 30-minute attempt lock remains unchanged, so scheduler jitter may cause a short cache gap until the next check rather than a full additional 30-minute cycle. Atomic per-coordinate attempt/backoff is 30 minutes, no retries; fixed TLS provider, no redirects, 64 KiB response read cap. Two offices need at most 96 requests/day (~2,880/30-day month), independent of employee count; unused offices cost zero calls. Maximum 16 configured offices. No new queue/cron/service configuration.
- Risks: decorative distraction, some battery/paint cost while active, additional subscription/provider availability and maintenance, model-based data and up-to-30-minute caching lag. Personal opt-in, global OFF, reduced-motion priority, inactivity shutdown and silent no-effect fallback mitigate them.

## Provider activation decision (still OFF)

Open-Meteo [terms](https://open-meteo.com/en/terms), [pricing](https://open-meteo.com/en/pricing) and [API docs](https://open-meteo.com/en/docs) checked 14 December 2026. Free API is non-commercial, 10k/day, 5k/hour, 600/minute; do not activate that endpoint in this ERP. Commercial subscription supplies the fixed `customer-api.open-meteo.com` endpoint/API key; Standard has 1M calls/month, substantially above this feature's needs. Fixed monthly pricing applies; confirm the actual current checkout quote/currency with Owner before subscribing (no price is assumed or purchase initiated here).

The adapter requests WMO condition and provider `is_day`, not seasons or device timezone. Thunderstorm is distinct from rain. Unknown/malformed/stale source data produces no effect. Provider weather is model-based, not an on-site measurement.

Owner must separately approve commercial use and provision `OPEN_METEO_API_KEY` server-side before global enable. Key never enters UI properties, header state, preference rows or audit payload. Provider sees coarse city coordinates, ERP server IP/URL and subscription identity; its terms describe individual API logs retained up to 90 days. Employee identities, IPs and activity never go to it. Open-Meteo/CC BY attribution appears in preferences. Credentials/.env remain untouched in this PR.

## Focused evidence and Owner visual acceptance

- `node --test tests/Frontend/header-weather.test.mjs`: seven conditions, strict caps, visibility/focus/reduced motion, idle/expiry, and 50 navigation cycles with listener/observer/timer/canvas cleanup.
- `tests/Feature/Weather/HeaderWeatherTest.php`: disposable SQLite only, mocked HTTP; default OFF, Owner-only writes, personal isolation, offices, shared/backoff cache, invalid data, privacy, additive migration/retention. Mandatory existing CI owner executes both; no new job/build or weakened guard.
- Local preview (clearly labelled SAMPLE, never stored as real weather): `python tests/Frontend/fixtures/serve_weather_preview.py`, then http://127.0.0.1:8769. Server binds loopback and serves only the three whitelisted preview/source files, no ERP database or credentials. Do not deploy this preview server.
- Owner checklist: each state in light/dark; control/search usability; unchanged dimensions at desktop/laptop/mobile; blur/minimize/idle/reduced-motion stop; no duplicate canvas after navigation; disabling releases resources. Browser visual/performance acceptance is not implied by unit tests.

## Recovery / migration

New table only; old code safely ignores it. Empty-table rollback is covered; rollback refuses to delete saved Owner settings. A forward code-only recovery retains the table, personal preferences and audits, with global weather off. Never restore operational databases to revert decoration. Runtime refresh command does nothing until global approval, server credentials, active office and active opt-in selection exist. Do not merge/deploy alongside operational releases; use normal current-base CI and a separately coordinated Staging review/deployment window. No Main promotion is requested.

## WeatherAPI provider follow-up (2026-12-14)

Supersedes the Open-Meteo provider and subscription instructions above. WeatherAPI Free supports commercial use and 100,000 requests/month (https://www.weatherapi.com/pricing). Use only HTTPS current.json with key and coarse coordinate q, not premium endpoints. Store WEATHERAPI_API_KEY on the server only, with separate Owner authorization; no credentials in Git or chat. Provider-specific cache namespace prevents reuse of Open-Meteo data. Existing 30-minute attempt cap, five-minute scheduler check, privacy controls and seven effects remain unchanged. Two offices use at most 2,976 calls in a 31-day month per environment. No schema changes. Keep global enable off until approved and configured. No actual API calls or device performance acceptance claimed.
