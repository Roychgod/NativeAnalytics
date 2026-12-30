# NativeAnalytics

First-party analytics for ProcessWire. All tracking data stays in your own database: no Google Analytics, no external scripts, no remote APIs.

**Current version: 1.0.54** · [Changelog](https://github.com/Roychgod/NativeAnalytics/blob/main/CHANGELOG.md) · [Forum thread](https://processwire.com/talk/topic/31808-native-analytics-%E2%80%94-a-native-analytics-module-for-processwire/)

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

## Latest release: 1.0.54

- **Dates follow your browser**, like the numbers and the date fields above the reports already do. "Data from 2026-12-24 22:09" now reads "24. 12. 2026, 22:09" in a Slovenian browser and "12/24/2026, 10:09 PM" in a US one. This is the new option "Same as your browser" under *Display date format*, and it is the default. A format you chose there, or a `$config->dateFormat` of your own, is kept. CSV, PDF, DOCX and e-mail reports use the site default as before.
- **Paths are links.** In Top pages, landing and exit pages, page trends, pages without visits and current visitors you can click the path to open the page. The link opens in the same tab unless you choose otherwise.
- Four-digit numbers are grouped like larger ones, on the chart axis too. In some languages (Slovenian, Spanish) the browser left them ungrouped, so "7696" stood next to "10.794".
- The dates under System → health (last hit, session, event) use the chosen date format too.
- A changed date format shows at once; before, stored results kept the old format for a few minutes.

Dates and links were suggested by [@matjazp](https://processwire.com/talk/profile/2202-matjazp/).

## Previous release: 1.0.53

- **The page no longer jumps when you open a tab.** While a tab was loading the page got short, the scrollbar disappeared and the layout moved sideways until the content arrived. A loading tab now keeps the height of the tab shown before it. Reported by [@matjazp](https://processwire.com/talk/profile/2202-matjazp/).
- The session reports (session quality, landing and exit pages) need about a third of the memory for their grouping, so on large ranges the database is less likely to move that work to disk. The results are unchanged.

## Release 1.0.47

- Dashboard data cache (*Data retention & performance → Dashboard data cache (minutes)*), lighter live updates, and a fix for double-encoded text on translated screens.

Full history: [CHANGELOG.md](https://github.com/Roychgod/NativeAnalytics/blob/main/CHANGELOG.md)

---

Made by [Pyxios](https://www.pyxios.com)
