# NativeAnalytics

First-party analytics for ProcessWire. All tracking data stays in your own database: no Google Analytics, no external scripts, no remote APIs.

**Current version: 1.0.53** · [Changelog](https://github.com/Roychgod/NativeAnalytics/blob/main/CHANGELOG.md) · [Forum thread](https://processwire.com/talk/topic/31808-native-analytics-%E2%80%94-a-native-analytics-module-for-processwire/)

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

## Latest release: 1.0.53

- **The page no longer jumps when you open a tab.** While a tab was loading the page got short, the scrollbar disappeared and the layout moved sideways until the content arrived. A loading tab now keeps the height of the tab shown before it. Reported by [@matjazp](https://processwire.com/talk/profile/2202-matjazp/).
- The session reports (session quality, landing and exit pages) need about a third of the memory for their grouping, so on large ranges the database is less likely to move that work to disk. The results are unchanged.

## Previous release: 1.0.52

- **Faster reports on large sites.** Measured on a test site with about 1 million page views (30-day range, nothing cached): all dashboard reports together took 46 s in 1.0.51 and take 13.5 s now. The numbers are the same as before - every report was compared with 1.0.51 on the same data.
- A new index on the hits table answers the summary, top pages, templates and the session reports (session quality, landing and exit pages) without reading the full rows.
- Days that are closed (older than yesterday) come from the daily totals that the module already keeps: the daily chart, browsers, devices, operating systems and referrers no longer count those days again from the raw hits.
- Visitor and session identifiers are compared byte by byte, which is faster and exact.
- The session reports may use more memory for their temporary table while they run (up to 256 MB, restored afterwards) instead of writing it to disk.
- Referrers with the same number of views are listed in alphabetical order.

Most of these changes were proposed, written and measured by [@matjazp](https://processwire.com/talk/profile/2202-matjazp/) - thank you.

**Upgrade note:** the new index is built once during the upgrade. On a hits table with a million rows this took about 7 seconds on the test server and it needs about 20 % more disk space for that table. Small sites will not notice it.

## Release 1.0.47

- Dashboard data cache (*Data retention & performance → Dashboard data cache (minutes)*), lighter live updates, and a fix for double-encoded text on translated screens.

Full history: [CHANGELOG.md](https://github.com/Roychgod/NativeAnalytics/blob/main/CHANGELOG.md)

---

Made by [Pyxios](https://www.pyxios.com)
