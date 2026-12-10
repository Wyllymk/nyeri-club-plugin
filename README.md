# Nyeri Club App — plugin

One plugin for the Nyeri Club app.

It holds every rule and every piece of data: tee times and the tee sheet, members,
reciprocal golfers, guests and visits, the gate desk (sign in and sign out),
suppliers, accommodation, reciprocating clubs, reports, exports, SMS and email,
staff, settings and the audit log.

The interface lives in the theme: [nyeri-club-app](https://github.com/Wyllymk/nyeri-club-app).

- **Version:** 2.1.0
- **Requires:** WordPress 6.4+, PHP 8.0+
- **REST namespace:** `nyeri-club/v1`
- **Repo:** https://github.com/Wyllymk/nyeri-club-plugin

## Install

1. Put the folder `nyeri-club-plugin` in `wp-content/plugins/`.
2. Activate it in **Plugins**.
3. Activate the theme `nyeri-club-app`.

The plugin makes its own tables on first load.

## Updates

The plugin updates itself from GitHub releases. The repo is private, so the site needs a token:

```php
// wp-config.php
define( 'NGB_GITHUB_TOKEN', 'github_pat_...' );
```

The token stays on the server. WordPress asks this site for the zip, and this site
fetches it from GitHub with the token. The link is signed and tied to a version.

Clear the check by deleting the transient `ngb_release_plugin` if you push a release
and want the update screen to see it at once.

## Release a new version

1. Change the version in `nyeri-club.php` in two places: the `Version:` header and `NGB_VERSION`.
2. Add the change to the changelog below.
3. Commit and push.
4. Tag it: `git tag v2.1.1 && git push origin v2.1.1`.
5. GitHub Actions builds `nyeri-club-plugin.zip` and makes the release.

The update screen then offers the new version.

## Structure

```
nyeri-club.php              plugin header and bootstrap
includes/Plugin.php         boot and REST registration
includes/Core/              Roles, Settings, Security, Cache, Clock, Updater
includes/Domain/            booking, sheet, members, reciprocal, notifications
includes/Rest/              API controllers
includes/Database/Schema.php  tables and schema version
includes/Frontend/          Router, Manifest, service worker, headers, update endpoint
templates/emails/           email layouts
```

## Checks

```bash
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
```

CI runs this on every push, plus a check that the header version matches `NGB_VERSION`.

## Changelog

### 2.1.0 — 10 December 2026

- Add self-updates from GitHub releases, with a signed download link for the private repo.
- Add CI (PHP lint and version check) and a release workflow that builds the zip on a tag.
- Add this README.

### 2.0.0 — 10 December 2026

- First version of the Nyeri Club App plugin: the booking engine with a new name and folder.
