# Analytics & Observability Components

To keep the AI platform transparent and performant, several components are dedicated purely to data visualization.

## `AnalyticsChart.jsx`
- **Library:** Recharts.
- **Usage:** Displays a beautiful, responsive area chart inside the Dashboard showing daily traffic, token burn rate, or active subscribers.
- **Styling:** Uses Tailwind classes combined with Recharts' `<ResponsiveContainer>` to ensure it doesn't break flex layouts on mobile devices.

## `Observability.jsx` & `GeminiUsage.jsx`
These components consume JSON data from the backend representing API call logs and latency metrics.
- They render dynamic Markdown tables.
- **Crucial Mobile Rule:** Markdown tables are wrapped in an `overflow-x-auto` container to prevent them from causing horizontal scrolling (overflow) on mobile viewports.

## `FactCheckDashboard.jsx`
Visualizes the results of `FactCheck` model runs. Displays confidence scores via color-coded progress bars (Green = High Confidence, Red = Hallucination detected).

## `Honest Analytics & Monetization System`
- **Bot Filtering**: Employs `App\Services\BotDetector` and `TrackPageView` middleware (restricted to `200 OK` HTML responses, ignoring authenticated admins, `/studio*`, `/feed`, `/sponsor-frame*`, and Inertia partial reloads) to isolate crawlers into `crawler_logs`.
- **JS-Verified Human Views**: `resources/js/app.jsx` sends a non-blocking `POST /api/pv/confirm` beacon on public page loads and Inertia navigations to set `page_views.js_verified_at`, aligning Studio metrics with Google Analytics 4 (which only counts JS-executing browsers). `app.jsx` also fires `gtag('event', 'page_view', ...)` on Inertia SPA transitions.
- **Studio Analytics Performance**: `App\Services\AnalyticsService` computes all dashboard metrics in SQL (including session bounce rate and duration), caches results for 2 minutes per period, and avoids loading full `Article` HTML/translation payloads on `/studio/analytics`.
- **Verified Readers**: Marked asynchronously by `useEngagementBeacon.js` when a user interacts and dwells on an article for >= 4 seconds.
- **Engagement Events**: Recorded in `engagement_events` table for `reel_view` (requiring >= 2.5s dwell) and `ad_view`.
- **Dynamic Adsterra Frames**: `SponsorFrameController` (`GET /sponsor-frame/{slot}`) renders Adsterra iframe scripts dynamically from `config/services.php` with `Cache-Control: no-store`, avoiding static `public/sponsors/*.html` files being stripped by cPanel malware scanners.
- **Adsterra Real Revenue**: Integrates with Adsterra API (`App\Services\AdsterraStatsService`, 4s timeout) to display actual publisher revenue, impressions, clicks, and eCPM instead of speculative projections.
