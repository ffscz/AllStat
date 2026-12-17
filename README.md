# AllStat

**English** | [Čeština](README.cs.md)

[![Latest version](https://img.shields.io/github/v/release/ffscz/AllStat?label=version)](https://github.com/ffscz/AllStat/releases/latest)
[![License GPLv3](https://img.shields.io/github/license/ffscz/AllStat?label=license)](LICENSE)
[![Guide](https://img.shields.io/badge/guide-online-2563eb)](https://ffscz.github.io/AllStat/en/)

![AllStat: website and social media statistics in one place, in your own database](.github/social-preview.en.png)

[![AllStat 1.6.0: goal progress and channel overview on demo data](.github/tour-preview.webp)](https://ffscz.github.io/AllStat/en/#video)

[**90-second video tour (demo data): channel overview, data sources, goals, events, ads, funnels, social networks, alerts and the AI connector.**](https://ffscz.github.io/AllStat/en/#video)
Music: [Hero Immortal](https://opengameart.org/content/hero-immortal) by Trevor Lentz, [CC BY-SA 3.0](https://creativecommons.org/licenses/by-sa/3.0/).

A self-hosted analytics dashboard (PHP + MySQL) that collects the statistics of your website and social
networks in one place and stores them in **your own database**. It runs on ordinary web hosting with PHP and
MySQL, and it includes a read-only AI connector (MCP) for Claude and ChatGPT. The interface is available in
Czech, Slovak and English.

**Guide to installing, connecting services, connecting AI and updating: https://ffscz.github.io/AllStat/en/**

## Features

- **Data sources:** Google Analytics 4, Google Search Console, Microsoft Clarity, Facebook, Instagram,
  Meta Ads, LinkedIn, YouTube, Google Ads, Microsoft Ads, TikTok Ads, OpenAI Ads, Bing Webmaster Tools,
  Google Business Profile, Google Merchant Center, Seznam Webmaster, CSV import from Meta Business Suite.
- **Online shop:** WooCommerce orders, revenue, new and returning customers, what customers spend over time and
  a check of how many purchases GA4 caught. Read only; names, emails and addresses are never stored.
- **Email marketing:** Leadhub and Ecomail campaigns and automations (delivered, opens, clicks, unsubscribes,
  orders and revenue attributed to campaigns), contact lists and segments over time.
- **Advertising across platforms:** all ad accounts side by side (spend in each account's currency, CTR, CPC,
  CPM, CPA, ROAS) next to sessions, key events and revenue that GA4 attributes to each platform.
- **Multiple websites** under one installation, and for each user you can limit which websites they see.
- **Google accounts:** one or more Google accounts (an agency, clients) and a choice of websites from their
  GA4 and Search Console, with no need to copy Property IDs and Client IDs.
- **All websites** on one page: sessions, key events, revenue and clicks from Google, compared with the
  previous period.
- **Goals:** monthly and yearly website goals with their pace, a forecast for the end of the period and a state
  (a target to reach, or a cap for spend and cost per conversion). The pace follows the same period last year
  when there is enough data for it.
- **Events:** campaigns, website changes and outages as markers in charts, so swings in the data have an explanation.
- **Alerts and a weekly summary** by email (SMTP or PHP mail()), each user chooses what they get and on which
  day. Optionally also to a Microsoft Teams, Slack or Discord channel. Administrators also get system messages.
- **Channel growth** month by month across all sources (Seznam Webmaster as indexed pages), reports, shared
  links for AI analysis, data feeds.
- **Interface language:** Czech, Slovak and English, and each user chooses their own.
- **AI connection (MCP)** for Claude and ChatGPT: read-only, aggregated data without personal data,
  turned on and revoked by an administrator. Includes ad platform comparison and detection of unusual changes.
- **Security:** encrypted access tokens (AES-256-GCM), two-factor authentication, sign-in with passkeys, audit log.

## Requirements

- PHP 8.1 or newer (8.3 recommended) with the extensions `pdo_mysql`, `curl`, `openssl`, `mbstring`, `json`, `ctype`
- MySQL 5.7.8+ or MariaDB 10.3+
- Apache or LiteSpeed (rules in `.htaccess`), HTTPS
- cron (once a day is enough)

## Installation

1. Download the latest version from [Releases](https://github.com/ffscz/AllStat/releases): under Assets, the file
   `allstat-X.Y.Z.zip`, not “Source code” (and verify it against the `.sha256` file).
2. Unpack it and upload the `allstat` folder to your hosting over FTP.
3. Open the folder’s address in a browser and the installation wizard starts.
4. The wizard creates an `install-token.php` file in the folder. Open it over FTP or in a file manager
   and enter the code from the `KOD:` line into the Installation code field. Without it, nobody else can
   finish the installation.

A detailed guide with screenshots is at [ffscz.github.io/AllStat/en](https://ffscz.github.io/AllStat/en/), always for
the latest version. The whole installation is summarized on one page in the
[checklist](https://ffscz.github.io/AllStat/en/#karta), and the guide can be printed or saved as a PDF.

## Updating

**With one button since version 1.2.0.** AllStat detects a new version by itself (the [`update.json`](update.json) feed),
an administrator sees it in the sidebar and installs it from the Updates page. The package is signed
(ECDSA P-256, the public key is in `lib/updater.php`), and nothing is installed without a valid signature.
The files that get overwritten are backed up, and you can roll back to the previous version.

**Manually (version 1.1.0 and older, or when PHP is not allowed to write to the application folder):** upload the
new version over the existing installation (the same place, overwrite files). The package does not contain the
`config.php` and `config-keys.php` files, so they stay unchanged. The database is completed by itself the first
time you open the application (migrations only add tables and columns, they do not delete data). The procedure is
in [chapter 8 of the guide](https://ffscz.github.io/AllStat/en/#aktualizace).

## Repository

The repository contains exactly what the installation package contains: no credentials or keys.
Each version is a `vX.Y.Z` tag and a release with the installation ZIP and a checksum (up to version 1.2.5 also with
a PDF guide). The guide lives in the `gh-pages` branch and runs on GitHub Pages.
Line endings are not changed in git (`.gitattributes`), so that the checksums in `lib/manifest.json` match.

Report bugs and ideas through [Issues](https://github.com/ffscz/AllStat/issues/new/choose), and the form will ask
for your version and hosting. Please do not report a security vulnerability publicly, but through a
[private vulnerability report](https://github.com/ffscz/AllStat/security/advisories/new), see [SECURITY.md](.github/SECURITY.md).
If you want to contribute code, read [CONTRIBUTING.md](.github/CONTRIBUTING.md) first.

## License

[GNU GPL version 3](LICENSE).
