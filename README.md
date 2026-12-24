# Nyeri Club App — plugin

One plugin for the Nyeri Club app.

It holds every rule and every piece of data: tee times and the tee sheet, members,
reciprocal golfers, guests and visits, the gate desk (sign in and sign out),
suppliers, accommodation, reciprocating clubs, reports, exports, SMS and email,
staff, settings and the audit log.

The interface lives in the theme: [nyeri-club-app](https://github.com/Wyllymk/nyeri-club-app).

- **Version:** 2.9.33
- **Requires:** WordPress 6.4+, PHP 8.0+
- **REST namespace:** `nyeri-club/v1`
- **Repo:** https://github.com/Wyllymk/nyeri-club-plugin

## Install

1. Put the folder `nyeri-club-plugin` in `wp-content/plugins/`.
2. Activate it in **Plugins**.
3. Activate the theme `nyeri-club-app`.

The plugin makes its own tables on first load.

## Updates

The plugin updates itself from GitHub releases. The release asset is downloaded
straight from GitHub, so the update works even when this site is not reachable
from the internet. When the repo is private, set a server-side token so the
download can authenticate:

```php
// wp-config.php
define( 'NCA_GITHUB_TOKEN', 'github_pat_...' );
```

The token stays on the server and is attached to the download request only. The
update screen asks GitHub on every check, so a new release appears at once.

## Release a new version

1. Change the version in `nyeri-club.php` in two places: the `Version:` header and `NCA_VERSION`.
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
tools/check-routes.php      route guard check
```

## Checks

```bash
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
php tools/check-routes.php
```

The route check fails if any club REST route has no permission callback, or if an open route
appears outside the allow list. Six routes may be open: four sign in routes, the device token route
and the SMS provider callback. The last two check the password or a shared token inside.

CI runs both checks on every push, plus a check that the header version matches `NCA_VERSION`.

## Pages

Every page is a virtual route served by the plugin and drawn by the theme. No WordPress pages are needed.

| Address | Page | Who can open it |
|---|---|---|
| `/login`, `/login/verify` | Sign in | Anyone not signed in |
| `/home` | Member home (tee times) | Members |
| `/my-guests` | My guests and their visits | Members (needs the guests module) |
| `/profile` | Profile | Any signed-in user |
| `/book` | Book a tee time | Members with booking rights (needs the golf module) |
| `/dashboard` | Dashboard | Staff |
| `/tee-sheet` | Tee sheet | Staff with sheet rights (needs the golf module) |
| `/members` | Members | Staff |
| `/reciprocal` | Reciprocal Members | Staff (needs the reciprocal module) |
| `/team` | Staff accounts | General manager only |
| `/settings` | Settings | Staff |
| `/sms-logs` | SMS logs | Staff |
| `/audit-logs` | Audit logs | Staff |
| `/desk` | Desk home | Desk, visitor or sheet rights |
| `/visitors` | Front desk | Desk, visitor or sheet rights |
| `/guests` | Guest register | Visitor or sheet rights (needs the guests module) |
| `/suppliers` | Supplier register | Visitor or sheet rights (needs the suppliers module) |
| `/accommodation` | Accommodation | Visitor or sheet rights (needs the accommodation module) |
| `/clubs` | Reciprocating clubs | Visitor or sheet rights (needs the reciprocal module) |
| `/reports` | Reports | Reports right (needs the reports module) |
| `/help` | Help | Any signed-in user |
| `/privacy`, `/terms` | Privacy and terms | Anyone |
| `/offline` | Offline page | Anyone |

Old `/staff/...` links redirect to the new addresses.

## Roles and permissions

The app has eight roles. The chairman is a member with extra rights, not a staff role.

| Role | What they can do |
|---|---|
| Member | Book tee times for themselves and their guests, view their bookings, manage their profile and guests. |
| Reception | View the tee sheet, sign visitors in and out, register visits, manage guests, suppliers, accommodation and reciprocal members, export data. |
| Gate | View the tee sheet, view visitors, sign visitors in and out. Cannot register visits or edit records. |
| Golf admin | Full golf rights: book for others, manage members, schedule, blocks, reserved slots, settings and logs. No visitor rights. |
| Club admin | Full visitor rights: guests, suppliers, accommodation, reciprocal, reports and export. No golf or staff rights. |
| Chairman | All golf and visitor rights, plus staff management, audit log, visitor settings and courtesy guests. |
| General manager | Same as the chairman. |
| Administrator | Everything, including deleting members, visitors and logs and managing WordPress. |

Modules (golf, guests, suppliers, accommodation, reciprocal, reports) can be switched off in Settings. When a module is off, its pages redirect away.

## Data imported from VMS

The one-time importer in Admin tools moves data from the old VMS system. It imports:

- User accounts for members and staff, with their roles and all metadata
- Guests
- Reciprocal clubs
- Reciprocal Members
- Settings data

It does not import audit history or SMS history.

## Changelog

### 2.9.33 — 24 December 2026

- Accommodation stays no longer show as visitors on every day. A stay shows on its arrival day, and today while the guest is checked in. The dashboard, Today page and Front desk use this list. A stay with no check-out date counts as a one-day stay.
- Accommodation stays are checked out automatically after the days set in Settings, Visitors. The default is 7 days. A guest who is still checked in is closed and marked completed, and each automatic check-out is written to the audit log.
- Reports and room date checks treat a missing check-out date as the check-in day.

### 2.9.32 — 23 December 2026

- Version aligned with theme 2.9.32 for the faster Accommodation tab loading.

### 2.9.31 — 23 December 2026

- Club API responses now send the same security headers as app pages: nosniff, no framing, strict referrer, permissions, COOP/CORP, no cross-domain policy, HSTS and a locked-down CSP.

### 2.9.30 — 23 December 2026

- Version aligned with theme 2.9.30 for the Turnstile sign in fix.

### 2.9.29 — 22 December 2026

- Version aligned with theme 2.9.29 for the dashboard card and accommodation tab update.

### 2.9.28 — 22 December 2026

- Version aligned with theme 2.9.28 for the light mode and sign in layout update.

### 2.9.27 — 22 December 2026

- `security.txt` now uses the working club mailbox `info@nyericlub.co.ke`.

### 2.9.26 — 22 December 2026

- Email From now uses the root domain, never the app subdomain.
- `wp-login.php` redirects to `/login`; the custom sign-in page is unaffected.
- Added `X-Permitted-Cross-Domain-Policies`, `Cross-Origin-Resource-Policy` and `upgrade-insecure-requests` to the app headers, and removed `X-Powered-By`.
- Added `/.well-known/security.txt` at the app address.
- First-screen data for the dashboard, desk, tee sheet, book, member home, front desk and settings is now in the HTML boot block. Those screens draw at once without a second API request.
- Dashboard now uses a lighter summary query instead of building the full tee sheet.
- `/reserved` and `/blocks` responses are cached for 45 seconds and cleared on writes.
- Desk home loads roster, header counts and tee sheet in one `/desk/home` request. `/desk/roster` also returns the summary counts.
- Database 1.6.0 adds composite indexes for audit and message log filters.
- Transient cache skips timed values larger than 64 KB so the options table stays small.

### 2.9.25 — 21 December 2026

- Cache now lasts across requests without Redis by using WordPress transients. With Redis or Memcached it still uses the object cache.
- Dashboard is cached for 30 seconds per user and reports for 60 seconds. Any booking, visitor, member or settings write clears them at once.
- The unfiltered audit and message log totals are cached for 30 seconds and clear on delete and new entries.
- New reciprocal-bootstrap and clubs-bootstrap routes load the Reciprocal Members page and Clubs page in one API call each instead of two.

### 2.9.15 — 16 December 2026

- Editing now works for legacy VMS records with duplicate or invalid phone or ID values; validation checks only changed values and keeps unchanged legacy values.
- Reciprocal visits use casual and tournament reasons; only casual visits have monthly and yearly limits, enforced at sign-in, matching old VMS.
- Reciprocal casual visit limits use settings keys `max_recip_casual_visits_month` and `max_recip_casual_visits_year` (default 4 and 24).
- Reciprocal visit reasons are normalized in visitor reports and exports.
- Added a list of pages and role permissions in the documentation.

### 2.9.14 — 16 December 2026

- All sign-ins require an ID number. The ID must match the record on file, and sign-in is blocked before the visit date.
- Accommodation check-in and re-entry check the ID and the stay dates.
- Creating a guest, supplier, accommodation guest or reciprocal member with a phone or ID already on record returns the existing record with a 409, so the desk can reuse it.
- New route `GET /club-members/{id}` returns one reciprocal member with visit history.
- The reciprocal member duplicate check covers the ID number and the phone.

### 2.9.13 — 15 December 2026

- Version aligned with the theme. No plugin changes.

### 2.9.12 — 15 December 2026

- New Golf admin role for golf bookings, the tee sheet, schedule, blocks, reserved slots, members, settings and logs.
- Club admin now handles visitors, guests, suppliers, accommodation, reciprocal, reports and export.
- Staff management stays with the general manager.

### 2.9.11 — 15 December 2026

- WordPress can now auto-update the plugin, like the theme.

### 2.9.10 — 15 December 2026

- Plugin updates now ask GitHub on every check, so a new release appears at once.
- The plugin site link points to the GitHub repository.

### 2.9.9 — 15 December 2026

- Added a View details link on the Plugins screen.
- Added a Check for updates link that runs a fresh check.
- The details panel has a banner, screenshots, description, FAQ and changelog.
- The plugin reports the current WordPress version as tested.
- The author is Wilson Mbuthia, with a link to wilsondevops.com.
- Email names use Nyeri Club App.

### 2.9.8 — 15 December 2026

- Version aligned with the theme. No plugin changes.

### 2.9.7 — 15 December 2026

- Version aligned with the theme. No plugin changes.

### 2.9.6 — 14 December 2026

- Fixed updates: download from the direct release URL instead of the GitHub API URL, so the package installs correctly.

### 2.9.5 — 14 December 2026

- Suite version alignment release.

### 2.9.4 — 14 December 2026

- The plugin details screen now shows a banner, screenshots, an FAQ and a full changelog, with author and home page links.

### 2.9.3 — 14 December 2026

- Updates now download the release asset straight from GitHub instead of through this site. This removes the "Service Unavailable" failure when the site is not live, and lets the update work on a local or offline site.
- The server-side token is attached to the download request only, when the repo is private.

### 2.9.2 — 14 December 2026

- The activity trail now covers clubs, suppliers and accommodation as well as members and guests. It lists every visit and stay, the time in and out, the result, and the staff member who changed a record.
- New route `GET /accommodation/guests/{id}` returns one guest with the full stay history.
- Reciprocal member history reads the reciprocal table and shows the real check-in time.
- Registering a guest with a phone number already on record returns that guest with a 409, so the desk can register the visit against the existing record.
- The bundled logo fallback is the tab icon.

### 2.9.1 — 13 December 2026

- The manifest now lists a maskable icon at 192px and at 512px. Android padded the plain icon with a white plate, which showed as a ring on the splash screen and on the home screen icon.

### 2.9.0 — 13 December 2026

- Sign in sends one six-digit code by email and by SMS. The email also holds the sign-in link. SMS goes out when a gateway is set and the account has a phone, even if the normal SMS switch is off.
- A staff account can no longer be given rights above its role. Reception and gate are created from the staff page, and a staff member sees only what the role allows.
- A profile PDF or CSV follows the permission of the person it is about.
- Exports are sent as a file with the right type, CSV cells that start with `=` or `+` cannot run as a formula, and CSV export no longer warns on PHP 8.4.
- The update check no longer keeps a stale release answer.
- The manifest starts in portrait with the club green `#0f6145` splash.

### 2.8.6 — 13 December 2026

- The update check asks GitHub on every run, so a new release shows at once.
- The chairman stays a member and is not a staff role. The general manager or administrator can make a member chairman and change him back.
- The VMS importer moves an old chairman account to the member role and keeps the chairman flag.
- Emails, SMS defaults, the manifest and the test message now describe the Nyeri Club app for golf and visitor management. Saved sites get the old default wording replaced once.

### 2.8.4 — 12 December 2026

- Added a one-time VMS data importer in the admin tools page for guests, reciprocal clubs, reciprocal members and user meta.
- Fixed the login trouble-signing-in box contrast in dark mode and simplified the club office call button.
- Kept the plugin and theme versions in step at 2.8.4.

### 2.8.1 — 12 December 2026

- Sign in now works behind Cloudflare. Turnstile verification no longer sends the visitor IP, which was the Cloudflare edge node and made every check fail.
- The Cloudflare widget sits below the password field on the sign in page.
- The sign in page has a clear, clickable phone number for the club office.
- GitHub updater token handling is the same in the plugin and the theme.

### 2.8.0 — 12 December 2026

- Every report PDF is now HTML and CSS rendered by dompdf. Long words wrap, the table header
  repeats on each page, the club logo sits at the top, and the footer carries the page number.
  The old hand-built writer cut long values and printed only one line per row.
- New activity trail for a person: what they did, what staff did to their record, the visits they
  hosted, the visits they made and the flights they played. `GET /activity` serves it and
  `GET /export/pdf?type=profile` prints a one person profile with the whole trail.
- Club details in Settings now cover phone, email, website and postal address. They appear on the
  sign in page, in the footer and at the top of every PDF.
- The SMS page watches the balance. Set the warning level and a red notice appears when the credit
  falls below it. Balance and test send still come from SMS Leopard.
- The chairman is a member and the administrator owns the site, so neither is counted as staff.
- Member and guest search takes a scope: name, member number, phone, email or identity number.
- A booking can take one place or the whole flight. The flight closes only when the whole flight
  is chosen and filled.
- dompdf is installed in `vendor/`. Run `composer install` after a fresh clone.

### 2.7.0 — 12 December 2026

- The dashboard shows golf and visitors together: flights, players, open spots and members next
  to visitors expected, inside, not arrived and waiting for approval, plus who is coming today.
- Staff page works again. It lists every staff account and registers reception, gate, club admin
  and general manager. Only the administrator can make a general manager.
- A member becomes chairman on the Members page. The administrator ticks "Chairman of the club".
  The chairman keeps his member account and gains the senior rights. Untick to go back to member.
- A guest visit now needs a host: an active member, or a courtesy host. Courtesy visits are only
  for the chairman, the general manager and the administrator (new `nca_courtesy_guest` capability).
- Search finds phone numbers typed in any format, and also matches email, identity number, vehicle,
  member number, aliases and notes.
- Branded PDF export at `GET /export/pdf` for members, staff, guests, suppliers, accommodation,
  reciprocal visitors, tee times, the audit trail and the combined report. The file carries the
  club logo, the period and page numbers.
- The visitor report also shows golf numbers for the same period.
- Roles pick up new capabilities on upgrade, so existing accounts get them without a reset.

### 2.6.0 — 11 December 2026

- Every club API answer now sends `Cache-Control: no-store, private`, so no proxy or browser
  keeps a copy of member data.
- New route guard check in `tools/check-routes.php`, run by CI. It fails when a route has no
  permission callback or an open route appears outside the allow list.
- Security pass: headers, cookies, token hashing and rate limits checked on the running app.
- Load check on the sheet route: 58 ms average for 20 requests, under 180 ms with 10 at once.

### 2.5.0 — 11 December 2026

- Desk home `/desk` is now the landing page for reception and gate. It shows today's visitors
  and today's flights in one place.
- The visitors settings group is editable from the settings screen: visit limits per month and
  year, guests per host per day, identity checks, auto sign out and the near-limit warning.

### 2.4.0 — 11 December 2026

- Member routes: `GET|POST /me/visits`, `DELETE /me/visits/{id}`, `GET|POST /me/guests`.
  A member sees only their own visitors, and hosts the visit themselves.
- Member home `/home` is the landing page for the member role.

### 2.3.0 — 11 December 2026

- Visitor module: guests, visits, the gate desk, suppliers, accommodation, reciprocating clubs and visitor reports.
- Nine new tables, all `wp_nca_*`: `guests`, `guest_visits`, `suppliers`, `supplier_visits`,
  `recip_clubs`, `recip_members`, `recip_visits`, `accom_guests`, `accom_visits`. Database version 1.4.0.
- Guest routes: `GET|POST /guests`, `GET /guests/search`, `GET|PATCH|DELETE /guests/{id}`, `GET /hosts`.
- Visit routes: `GET|POST /visits`, `GET|PATCH|DELETE /visits/{id}`, `POST /visits/{id}/signin`,
  `/signout`, `/cancel`, `/approve`, `GET /desk/roster`, `GET /desk/summary`.
- Supplier routes: `GET|POST /suppliers`, `GET|PATCH|DELETE /suppliers/{id}`, `POST /suppliers/{id}/visits`,
  `GET|POST /supplier-visits`, `POST /supplier-visits/{id}/signin`, `/signout`.
- Club routes: `GET|POST /clubs`, `PATCH|DELETE /clubs/{id}`, `GET|POST /club-members`,
  `PATCH|DELETE /club-members/{id}`, `GET|POST /club-visits`, `POST /club-visits/{id}/signin`, `/signout`.
- Accommodation routes: `GET|POST /accommodation/guests`, `PATCH|DELETE /accommodation/guests/{id}`,
  `GET|POST /accommodation/stays`, `PATCH /accommodation/stays/{id}`, `POST /accommodation/stays/{id}/punch`
  with `in`, `out`, `away`, `back`.
- Report routes: `GET /reports/visitors`, `GET /reports/visitors/export` (CSV: guests, suppliers,
  reciprocal, accommodation).
- Visitor settings: visit limits per month and year, guests per host per day, ID requirement,
  auto sign-out hour, last-visit warning.
- New capabilities: `nca_view_visitors`, `nca_desk_signin`, `nca_register_visits`,
  `nca_manage_guests`, `nca_manage_suppliers`, `nca_manage_accommodation`, `nca_manage_reciprocal`,
  `nca_view_reports`, `nca_export`.
- Rate limits on guest and visit writes, desk punches and exports.

### 2.2.0 — 11 December 2026

- Clean rename: namespace `NCA`, tables `wp_nca_*`, REST `nyeri-club/v1`, options and meta `nca_*`.
  A one-time upgrade renames old tables and accounts on load.
- Seven roles: member, reception, gate, club admin, chairman, general manager, administrator,
  each with its own capability set (`includes/Core/Roles.php`).
- Device tokens for the phone app: `POST /auth/app-token`, `POST /auth/app-token/refresh`,
  `POST /auth/signout`, `GET /auth/devices`, `DELETE /auth/devices/{id}`. Only the hash is stored;
  a password change revokes every token.
- `GET /me/capabilities` returns the role and the capabilities the app may show.
- The tee sheet is readable by the desk and gate, who do not book.
- New table `wp_nca_app_tokens`; database version 1.3.0.

### 2.1.0 — 10 December 2026

- Add self-updates from GitHub releases, with a signed download link for the private repo.
- Add CI (PHP lint and version check) and a release workflow that builds the zip on a tag.
- Add this README.

### 2.0.0 — 10 December 2026

- First version of the Nyeri Club App plugin: the booking engine with a new name and folder.
