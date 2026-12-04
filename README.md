# AI SEO Rank Manager – AI SEO Optimizer & WooCommerce SEO

WordPress plugin by [SmartSite](https://smartsite.ie) that works alongside Rank Math. It connects Google Search Console, GA4, DataForSEO, PageSpeed Insights and OpenAI. Every change it makes goes through an approval queue with history and rollback.

**Version:** 5.0.1 · **Requires:** WordPress 6.2+, PHP 7.4+ · **Text domain:** `ai-seo-rank-manager`

## Features

- **Google Search Console + GA4:** queries, pages, period comparison, sitemaps, URL Inspection, GA4 sessions and key events (read-only OAuth).
- **Keyword research (DataForSEO):** search volume, difficulty, keyword ideas, competitors, backlinks, and rank tracking with history.
- **Technical crawler:** runs in batches in the background and reports status codes, titles, meta, canonicals, headings, noindex, broken links and robots rules.
- **Core Web Vitals** from PageSpeed Insights.
- **Content intelligence:** internal link graph, orphan pages, link suggestions, content decay, topic clusters and AI briefs.
- **Automation with approval:** AI meta titles and descriptions, ALT text and schema are proposed first, then applied or rolled back from the change queue.
- **Reports and alerts:** HTML and email reports, snapshots, and alerts by email or Slack.
- **WooCommerce module:** product SEO audit and product schema.
- **Extras:** Gutenberg sidebar, WPML/Polylang support, roles (SEO editor, read-only client), REST API (`aisrm/v1`), WP-CLI (`wp aisrm`), Action Scheduler or WP-Cron jobs.

Data that could not be fetched is never faked. The plugin shows a clear empty or error state instead.

## Installation

1. Download the zip from [Releases](../../releases) or zip this repository as an `ai-seo-rank-manager/` folder.
2. In WordPress, open **Plugins → Add New → Upload Plugin**, then upload and activate it.
3. Open **AI SEO Rank Manager → Settings** and add your API keys and Google connection.

API keys are stored encrypted. You can set `AISRM_ENCRYPTION_KEY` in `wp-config.php` to use your own key.

## Development

```bash
# PHPUnit (needs a WordPress install; WP_LOAD points to its wp-load.php)
WP_LOAD=/path/to/wordpress/wp-load.php phpunit
```

Translations template: `languages/ai-seo-rank-manager.pot`.

## Releasing to WordPress.org

- `.wordpress-org/` holds the directory assets (icons, banners, screenshots). They go to SVN `/assets`, not into the plugin zip.
- `.distignore` lists files left out of the plugin zip (tests, dev config, this README).
- `.github/workflows/deploy-wordpress-org.yml` deploys to SVN when a GitHub release is published (tag `vX.Y.Z` must match `Version` and `Stable tag`).
- `.github/workflows/update-wordpress-org-assets.yml` updates readme and assets on WordPress.org after a push to `main`.
- Both workflows run only after you add the secrets `SVN_USERNAME` and `SVN_PASSWORD` and the variable `WPORG_LIVE=true` (Settings → Secrets and variables → Actions).

## External services

The plugin sends data to Google, DataForSEO, OpenAI and PageSpeed Insights only when you configure and use those features. See the *External services* section in `readme.txt` for details.

## License

GPL-2.0-or-later
