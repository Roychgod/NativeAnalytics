# NativeAnalytics

First-party analytics for ProcessWire. All tracking data stays in your own database: no Google Analytics, no external scripts, no remote APIs.

**Current version: 1.0.51** · [Changelog](https://github.com/Roychgod/NativeAnalytics/blob/main/CHANGELOG.md) · [Forum thread](https://processwire.com/talk/topic/31808-native-analytics-%E2%80%94-a-native-analytics-module-for-processwire/)

## Features

- **Traffic:** page views, unique visitors, sessions, current visitors, top/landing/exit pages, browsers, devices, OS
- **Acquisition:** referrers, UTM campaigns, first-touch channel attribution (Direct, Organic, Social, Referral, Paid, Email…)
- **Engagement:** events for forms, downloads, contact and outbound links, custom CTAs, plus internal site search terms
- **Goals and funnels:** event or path goals, conversion rates, multi-step funnels with drop-off
- **Compare:** previous period or same period last year
- **Content insights:** growing and declining pages, published pages without visits, smart 404 report
- **Bot filtering:** AI crawlers, SEO bots, scanners and probe URLs, optional Matomo device-detector, IP blocklist
- **Privacy:** cookie-less mode, consent gate, PrivacyWire helper, respects GPC and Do Not Track
- **Reports:** CSV, PDF and DOCX exports, optional monthly email reports
- **Admin:** dashboard with tabs, per-page stats in the page editor, data retention and cleanup tools
- **Languages:** fully translatable; Slovenian, German, Croatian, Spanish, French and Italian included and installed automatically
- **Developers:** hooks `shouldTrack`, `beforeSaveHit`, `beforeSaveEvent`, `honeypotTriggered`, optional form spam honeypot

## Requirements

- ProcessWire 3.0.173+
- PHP 7.4+ with the `json` and `mbstring` extensions
- MySQL / MariaDB with InnoDB
- LazyCron (ProcessWire core module) — installed automatically with NativeAnalytics
- Optional: a writable `site/assets/cache/`, `ZipArchive` for DOCX export

The installer checks all of this first. If a requirement is missing, nothing is installed and the message says what to fix. Afterwards, **System check** at the top of the module settings shows the same list and when the scheduled tasks last ran.

## Installation

1. Copy the `NativeAnalytics` folder to `/site/modules/`.
2. **Modules → Refresh**, then install **NativeAnalytics** (the dashboard and LazyCron install with it).
3. Open **Admin → Analytics**. Settings are under **Modules → Configure → NativeAnalytics**.

## Upgrading

Replace the module folder and run **Modules → Refresh**. Database changes are applied automatically.

## Latest release: 1.0.51

- Fix: funnel percentages (100 % was shown as 1 %).
- Same number format on all tabs, cleaner chart axis, more translated texts.
- Consistent number format on the dashboard cards; remaining English texts translated.
- Loading a tab no longer makes other admin requests wait (PHP session lock).

## Previous release: 1.0.48

- **Faster dashboard without relying on the cache.** Only the open tab is computed, and the slowest reports (top pages, session quality, landing/exit pages, browsers/devices/OS, referrers) were rewritten.
- Fix: a failed cache write could make the page reload repeatedly.
- Live updates request range totals at most once a minute, independently of the cache setting.

## Release 1.0.47

- Dashboard data cache (*Data retention & performance → Dashboard data cache (minutes)*), lighter live updates, and a fix for double-encoded text on translated screens.

Full history: [CHANGELOG.md](https://github.com/Roychgod/NativeAnalytics/blob/main/CHANGELOG.md)

---

Made by [Pyxios](https://www.pyxios.com)
