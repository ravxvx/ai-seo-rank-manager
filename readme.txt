=== Serplio – SEO Workspace ===
Contributors: ravxvx
Tags: seo, ai seo, search console, keyword research, woocommerce seo
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 5.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI SEO for WordPress and WooCommerce: Search Console + GA4, keyword research, rank tracking, site crawler and AI content with approval and rollback.

== Description ==

Serplio is an SEO workspace inside WordPress, made by SmartSite.ie. It is not affiliated with Rank Math, Google, OpenAI, DataForSEO or WooCommerce. It works alongside Rank Math (it reads and writes Rank Math's SEO title, description and focus keyword fields) and also runs without it.

Every number comes from a real source. When a source is not connected or a request fails, the plugin shows that clearly – it never shows estimated or placeholder data.

**Google Search Console & GA4**

* Clicks, impressions, CTR and position with period comparison (7/28/90 days)
* Top queries and pages, striking-distance opportunities (positions 4–20)
* Content decay: pages losing clicks compared with the previous period
* URL Inspection, sitemap status and automatic index monitoring of top pages
* GA4 traffic by channel, organic landing pages, sources and key events (conversions)
* Daily snapshots for long-term history

**Keyword research & rank tracking (DataForSEO account required)**

* Search volume, keyword difficulty, CPC, search intent and 12-month trend
* Keyword ideas, keywords your site ranks for, organic competitors, keyword gaps
* Rank tracking in the live Google top 100 with position history
* Backlink summary and referring domains
* Real API cost logged per request, with a monthly budget cap

**Technical SEO**

* Background crawler: 4xx/5xx, broken internal and external links, redirect chains and loops, canonicals, noindex, titles, descriptions, H1, thin content, orphan pages, sitemap coverage, mixed content
* robots.txt and XML sitemap checks
* Core Web Vitals per URL from PageSpeed Insights (CrUX field data + Lighthouse)

**AI content intelligence (WordPress AI Client or an OpenAI API key)**

* SEO title, description and focus keyword suggestions grounded in the page's real Search Console queries
* Topic clusters, content gaps and a publishing plan, with planned keywords checked for real volume
* Article briefs based on the live Google top 10
* Internal linking: orphan pages, anchor suggestions from existing text, one-click link proposals
* Schema generator (Article, FAQ, HowTo, Service, LocalBusiness, Product, Event) with validation and Rank Math conflict detection
* Image audit (ALT, weight, dimensions, file names, formats), AI ALT text, compression with backup and restore
* WPML / Polylang: SEO coverage per language and AI translation of SEO metadata

**WooCommerce SEO (when WooCommerce is active)**

* Store audit: missing or thin descriptions, images, ALT, duplicates, thin categories
* AI product SEO titles, meta descriptions and short descriptions; AI category descriptions
* GTIN, brand and MPN added to WooCommerce's own Product structured data
* Out-of-stock noindex rule and 301 redirect of deleted products to their category
* GA4 e-commerce revenue per product and organic revenue
* Google Merchant Center feed readiness (local attribute check)

**Control and safety**

* Every change goes through an approval queue with before/after preview, history and one-click rollback; edits made elsewhere are detected before overwriting
* Roles: SEO Editor and read-only SEO Client
* API keys and tokens encrypted at rest; activity and API log
* Reports with period comparison, printable PDF view and scheduled e-mail; alerts by e-mail or Slack
* Background jobs (Action Scheduler when available, otherwise WP-Cron), REST API, WP-CLI and a block editor sidebar

== External services ==

This plugin connects to third-party services only after you configure them. Nothing is sent before that.

**WordPress AI Client (WordPress 7.0+)** – when the site owner has configured an AI provider in WordPress, AI features use it by default. The data listed below for OpenAI is then sent to that provider, under the provider's own terms, set up in WordPress.

**OpenAI API** – used only when no WordPress AI provider is configured or when you choose OpenAI in the plugin settings; used to generate SEO suggestions, ALT text, schema extraction, clusters, briefs and translations. Sent: the selected post's title, URL, text excerpt, existing SEO fields and, if Search Console is connected, its search queries; for ALT text, the image URL, title and caption. Sent only when you click an AI action or use a feature that needs it.
Terms: https://openai.com/policies/terms-of-use/ – Privacy: https://openai.com/policies/privacy-policy/

**Google APIs (Search Console API, Analytics Data API, Analytics Admin API, URL Inspection API, OAuth 2.0)** – used to read your Search Console and GA4 data with read-only access after you connect your Google account. Sent: OAuth tokens, your property identifiers, date ranges and the URLs you inspect.
Terms: https://developers.google.com/terms – Privacy: https://policies.google.com/privacy

**Google PageSpeed Insights API** – used for Core Web Vitals. Sent: the URL being tested (and your optional API key) when you run a test.
Terms: https://developers.google.com/terms – Privacy: https://policies.google.com/privacy

**DataForSEO API** – used for keyword data, rankings, competitors and backlinks. Sent: keywords, your domain or competitor domains, location and language codes, with your API credentials. Paid per request by your DataForSEO account.
Terms: https://dataforseo.com/terms-of-service – Privacy: https://dataforseo.com/privacy-policy

**Slack incoming webhooks (optional)** – alert messages are posted to the webhook URL you provide.
Terms: https://slack.com/terms-of-service – Privacy: https://slack.com/trust/privacy/privacy-policy

The crawler and robots/sitemap checks request pages of your own site only, plus a HEAD request to external links found on your pages to detect broken links.

== Installation ==

1. In WordPress, go to Plugins → Add New, search for "Serplio", then click Install Now and Activate. (Or upload the plugin ZIP in Plugins → Add New → Upload Plugin.)
2. Open Serplio → Settings.
3. AI: on WordPress 7.0+ with an AI provider configured, nothing else is needed. Otherwise add an OpenAI API key, then choose models and a monthly budget.
4. Google: create an OAuth client (Web application) in Google Cloud, enable Search Console API, Analytics Data API and Analytics Admin API, paste the Client ID and secret, add the redirect URI shown on the settings page, then click "Connect Google account" and choose your properties.
5. DataForSEO (optional): add your API login and password, location and language codes, and a monthly budget.
6. Optional: define `AISRM_ENCRYPTION_KEY` in wp-config.php so stored keys survive a change of WordPress salts.

Every module works on its own: you can start with Search Console only and add the other services later.

== Frequently Asked Questions ==

= Is Serplio free? =
Yes. The plugin is free and GPL licensed. Some connected services are paid by your own account: OpenAI (per request) and DataForSEO (per request). Google Search Console, GA4 and PageSpeed Insights are free. You can set a monthly budget cap for paid services.

= Do I need Rank Math? =
No, but it is recommended. SEO title, description and focus keyword are stored in Rank Math's fields so Rank Math outputs them.

= Does the plugin change my content automatically? =
No. AI suggestions and link insertions become pending changes. You approve them, and every applied change can be rolled back.

= Why is some data shown as "not available"? =
Because the related service is not connected, has no data for your site, or returned an error. The plugin never fills gaps with estimates.

= Does it work with WooCommerce? =
Yes. When WooCommerce is active, a WooCommerce SEO module appears with a store audit, AI product and category texts, extra product structured data and GA4 e-commerce revenue.

= Where is my data stored? =
In your own WordPress database. API keys and Google tokens are encrypted. Data is sent to an external service only when you connect it and use a feature that needs it (see "External services" below).

= Is Serplio made by Rank Math, Google or OpenAI? =
No. Serplio is an independent plugin by SmartSite.ie and is not affiliated with or endorsed by those companies.

= How do I export a PDF report? =
Reports → "Open printable / PDF", then use your browser's Print → Save as PDF.

= WP-CLI =
`wp aisrm crawl`, `wp aisrm ranks`, `wp aisrm report --days=28`, `wp aisrm changes list|apply|reject|rollback <id>`, `wp aisrm daily`, `wp aisrm images`.

== Screenshots ==

1. Dashboard: Search Console and GA4 key numbers, workspace status and Rank Math metadata coverage.
2. AI content optimiser: on-page checks, real Search Console queries and AI metadata suggestions.
3. Technical SEO: background site crawl with health score and issue list.
4. Changes & History: every AI suggestion waits for approval and can be rolled back.
5. Settings: AI provider (WordPress AI Client or OpenAI), Google and DataForSEO connections with encrypted keys.

== Changelog ==

= 5.1.1 =
* Fixed: removed a remote domain used as a form placeholder (Plugin Check).

= 5.1.0 =
* Changed: plugin renamed to Serplio (slug and text domain "serplio").
* New: AI features use the WordPress AI Client (WordPress 7.0+) when a provider is configured; OpenAI stays available as a fallback.
* Security: stricter sanitising of request data and schema JSON, escaped admin output, tighter REST API permissions.
* Changed: sitemap index is read from Rank Math or the WordPress sitemaps API.

= 5.0.3 =
* Changed: plugin name is now "AI SEO Rank Manager – AI SEO Optimizer & eCommerce SEO" (WordPress.org naming rules).

= 5.0.2 =
* Security: no variables left inside SQL strings; table names only through %i placeholders, LIKE patterns through esc_like().
* Changed: internal link graph reads posts through WP_Query.
* Changed: author shown as SmartSite.ie.

= 5.0.1 =
* Security: all custom-table SQL now uses $wpdb->prepare() with %i identifiers; IN() lists use placeholders.
* Improved: translator comments for every string with placeholders; ordered placeholders in plural strings.
* Tested with WordPress 7.1.

= 5.0.0 =
* New: Google Search Console (full) and GA4 integration with OAuth.
* New: DataForSEO keyword research, difficulty, intent, competitors, gaps, backlinks and rank tracking with history.
* New: technical crawler, Core Web Vitals, robots/sitemap checks, index monitoring.
* New: content intelligence (clusters, plan, briefs, decay, internal linking), schema intelligence, image audit and compression.
* New: approval queue with history and rollback, activity log, encrypted API keys, roles.
* New: reports (comparison, PDF view, e-mail), alerts (e-mail/Slack), REST API, WP-CLI, block editor sidebar.
* New: WooCommerce SEO module and WPML/Polylang support.
* Changed: plugin renamed and default AI model updated (older OpenAI models are retired on 14 January 2027).
* Fixed: "Needs attention" now counts items, not missing fields; page title readable on all admin colour schemes; AI output safely escaped in form fields.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 5.1.1 =
Small Plugin Check fix.

= 5.1.0 =
Renamed to Serplio. Security hardening and WordPress AI Client support.

= 5.0.3 =
Plugin name change only.

= 5.0.2 =
Database query hardening. Recommended for all users.

= 5.0.1 =
Security hardening of database queries. Recommended for all users.

= 5.0.0 =
Major release. Your OpenAI key from 1.x is moved to encrypted storage automatically.
