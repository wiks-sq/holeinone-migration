<p align="center">
  <img src="docs/evenbetter_hero.png" alt="Hole-in-One Migration: move your whole WordPress site to a new host in one shot" width="100%">
</p>

<p align="center">
  <a href="https://github.com/wiks-sq/holeinone-migration/releases/latest/download/hole-in-one-migration.zip"><img src="https://img.shields.io/badge/Download-plugin%20zip-2e9a5b?style=for-the-badge&logo=wordpress&logoColor=white" alt="Download the plugin"></a>
</p>

<p align="center">
  Guides: <a href="https://holeinone.marginnotes.me/wordpress-import-upload-limit/">import upload limit</a> · <a href="https://holeinone.marginnotes.me/fix-wordpress-migration-504-timeout/">504 timeouts</a> · <a href="https://holeinone.marginnotes.me/move-wordpress-to-new-host-free/">move to a new host for free</a> · <a href="https://holeinone.marginnotes.me/">website</a>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/WordPress-6.2%2B-21759b?logo=wordpress&logoColor=white" alt="WordPress 6.2+">
  <img src="https://img.shields.io/badge/PHP-7.4%20to%208.5-777bb4?logo=php&logoColor=white" alt="PHP 7.4 to 8.5">
  <img src="https://img.shields.io/badge/license-GPLv2%2B-blue" alt="License GPLv2 or later">
  <img src="https://img.shields.io/badge/price-free%20forever-3ddc97" alt="Free forever">
  <a href="https://buymeacoffee.com/wikssq"><img src="https://img.shields.io/badge/Buy%20me%20a%20coffee-support-ffdd00?logo=buymeacoffee&logoColor=black" alt="Buy me a coffee"></a>
</p>

---

**Moving a WordPress site to a new host shouldn't fail at 87% with a "504 Gateway Timeout".**
Hole-in-One Migration packs your whole site (database, media, plugins and themes) into **one standard `.tar.gz` or `.zip` file** and unpacks it on the new host. It works in small chunks that finish long before any server limit, so cheap shared hosting with a 30-second time limit and a 2 MB upload limit is no problem.

No account, no cloud service, no paid "unlimited" upgrade. Your data goes straight from your old host to your new one.

<p align="center">
  <img src="docs/screenshot-export.png" alt="The export screen: choose website + database, files only or database only, and tar.gz or zip" width="900">
</p>

## Why this one, and when it is not the right tool

Many migration plugins are good. Some keep one thing behind a paywall or a host-dependent setting: a free import size cap, or a single long request that a shared host kills. This plugin exists for that one situation: **your import fails because of the upload limit or a timeout, and you want a free way around it** (guides: [upload limit](https://holeinone.marginnotes.me/wordpress-import-upload-limit/), [504 timeouts](https://holeinone.marginnotes.me/fix-wordpress-migration-504-timeout/), [move to a new host for free](https://holeinone.marginnotes.me/move-wordpress-to-new-host-free/)).

**What you get:** chunked, resumable export, upload and import with no size cap; plain `.tar.gz` / `.zip` archives you can open yourself; the old site is never touched and the new database is switched in atomically; no account, no cloud, no tracking.

**What you don't get (yet):** Multisite, scheduled or off-site backups, direct site-to-site transfer, and the years of real-world host testing the big plugins have. This one is new (first release November 2026) and tested in Docker, not yet on a wide range of real hosts. If your migration already works with another tool, keep using it. If it doesn't, try this and [tell me what broke](https://github.com/wiks-sq/holeinone-migration/issues).

## Why it doesn't time out

Most migration plugins try to do everything in one long request, and hosts kill long requests. This plugin does the opposite:

- ⏱️ **Short steps.** Each request works for a few seconds (never more than half the PHP time limit), saves a checkpoint and stops.
- 🔁 **Crash-proof.** If a request dies anyway (timeout, error 500/502/503/504, lost connection), the browser retries from the last checkpoint with smaller chunks, then speeds up again once the server is happy. Nothing is lost, nothing is done twice.
- 📦 **No upload limit.** The archive is uploaded in small pieces, and an interrupted upload resumes where it stopped. Huge sites can be uploaded by FTP instead.
- 🟢 **The new site stays online.** The database is imported next to the live one and switched in with one atomic step at the very end. If anything goes wrong before that, the site is unchanged.

## Features

|  |  |
|---|---|
| **One file** | Website + database in a single archive by default. Or export the files only, or the database only. |
| **Standard formats** | `.tar.gz` (smaller, recommended) or `.zip`. Both open with any archive tool, so your backup is never locked in. |
| **Smart search & replace** | Old addresses and server paths are replaced everywhere, including serialized data (widgets, page builders, theme options), JSON and URL-encoded data. |
| **Different table prefix?** | Handled automatically, including user roles and capabilities. |
| **MySQL ↔ MariaDB** | Collations, storage engines, foreign keys, zero dates and generated columns are converted automatically. |
| **Close the tab?** | Open the Migration page again and click **Resume**. |
| **No dependencies** | Pure PHP. No `exec()`, no `mysqldump`, no `tar` binary, no external libraries. Works where hosts disable all of that. |

## How to migrate a site

1. **Old site:** install the plugin, go to **Migration → Export**, click **Start export**, then **Download**.
2. **New host:** install a fresh, empty WordPress and this plugin. Nothing else.
3. **New site:** go to **Migration → Import**, choose the file and click **Upload and import**.
   For very large files, upload the archive by FTP into the import folder shown on the Import page and click **Import this file**.
4. **Log in with the username and password of the OLD site.** The users came over with the database.
5. Point your domain's DNS to the new host, set up SSL, and delete the backup files on both sites.

The plugin's **Help & Instructions** tab has the full guide and troubleshooting.

## Installation

Download [`hole-in-one-migration.zip`](https://github.com/wiks-sq/holeinone-migration/releases/latest/download/hole-in-one-migration.zip), then in WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and activate it. You'll find it under **Migration** in the admin menu.

Or copy the [`hole-in-one-migration/`](hole-in-one-migration) folder into `wp-content/plugins/`.

## Tested the hard way

Tested on PHP 8.5 with deliberately bad limits: a **5-second** time limit, **64 MB** memory and a **2 MB** upload limit, from MySQL 8 to MariaDB, with a different domain and table prefix. During the tests the PHP processes were **force-killed** again and again mid-migration.

- 🗄️ **4.3 GB database** (1M posts, 4M postmeta rows, 2M term relationships): exported and imported while PHP was force-killed 13 times. Every table identical afterwards, apart from the intended address change.
- 📁 **5.2 GB of files**, including a single 4.3 GB file: uploaded in 2,783 chunks and imported while PHP was force-killed 12 times. Every file checksum identical.
- 🧪 No PHP warnings or deprecation notices with `WP_DEBUG` on.

These tests ran in Docker, not on real hosting providers. Reports from real hosts are very welcome: please [open an issue](https://github.com/wiks-sq/holeinone-migration/issues).

## FAQ

**What's included?**
The `wp-content` folder (uploads, plugins, themes, languages), plugin/theme/uploads folders the site keeps outside `wp-content`, and all database tables with your WordPress table prefix. WordPress core and `wp-config.php` aren't included: the new host has its own, with its own database login.

**Where are backups stored? Are they safe?**
In `wp-content/hole-in-one-migration-<random>/`, a folder with an unguessable name that denies all web access (`.htaccess`/`web.config`; on nginx the random name keeps it hidden). Archives are downloaded through WordPress by administrators only. Delete backups after downloading them. Uninstalling the plugin deletes all its backups.

**Is Multisite supported?**
No, single sites only.

**Can I open the archive myself?**
Yes. Inside are `wp-content/`, `hio-database.sql` and `hio-manifest.json` (plus `outside-wp-content/` if some folders live outside wp-content).

## For developers

How the chunking, resume logic, archive writers and atomic database swap work, plus the full test notes: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md).

**Automated tests.** Every push and pull request runs [CI](.github/workflows/ci.yml): a PHP 7.4–8.5 syntax check, a check that the version numbers match, and a full migration test in Docker on the newest WordPress with PHP 8.5 (plus WordPress.org Plugin Check) and on WordPress 6.2 (the oldest supported version) with PHP 7.4, and a smoke test on WordPress Playground (WordPress on SQLite, as the plugin reviewers use it). The migration test builds a site with tricky content (including `%` and `_` next to the site address, and a table with a two-column text and number primary key), exports it with version 1.0.2, imports it with the current code, then exports and imports again, with small batches so every table is read in many batches. It also cancels an import just before the database swap and checks that nothing changed, and moves the media outside `wp-content`. Finally it uses the admin page over HTTP the way a browser does (login cookie, nonce, the AJAX actions in `admin.js`): export and download, then a chunked upload and import, including the logout at the database swap. Then it compares every table and file. To run it locally (needs Docker):

```sh
tests/e2e/run.sh                    # seeded test site, about 2 minutes
tests/e2e/run.sh my-site.tar.gz     # or a real site archive
tests/playground/run.sh             # Playground smoke test (needs Node.js)
```

On Playground, the export works fully. The import runs up to the database swap and then stops, because WordPress on SQLite cannot rename tables. The test checks the imported tables, then cancels and checks that the site was not changed.

**Releases.** Push a tag that matches the plugin version (`git tag v1.1.1 && git push origin v1.1.1`). The [release workflow](.github/workflows/release.yml) runs the full CI on that commit, checks the version numbers, builds `hole-in-one-migration.zip` and publishes a GitHub release with it. To build the zip yourself: `bin/build-zip.sh`.

## Support

Hole-in-One Migration is free, with no paid version and no size limit. If it saved your day, you can [buy me a coffee ☕](https://buymeacoffee.com/wikssq).

Found a bug or tested it on a host? Please [open an issue](https://github.com/wiks-sq/holeinone-migration/issues).

## License

[GPLv2 or later](LICENSE), like WordPress itself. Free forever.
