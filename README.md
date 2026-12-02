# Mediamack Mobile — WordPress companion plugin

Public companion plugin for the public [Mediamack Android app](https://github.com/Ozconsultz/mediamack-mobile). The app works with core WordPress REST APIs without it, but the companion plugin is required for native full review details, email OTP, server-managed social login, bridge-token upgrade and server-driven configuration. Version **1.2.0** is required for app-verifiable social login and the combined review feed because it reuses the site's already-registered OAuth callback URL. Version **1.5.3** adds server-managed app feature flags and an account-scoped push test endpoint. Version **1.6.0** adds aggregate push diagnostics and signed broadcast relay support for community activity. Version **1.7.0** adds the public homepage community activity feed (`/mediamack/v1/app/community-activity`). Version **1.7.1** makes push-token registration fail explicitly when the database write fails. Version **1.7.2** targets push tests at the current device and checks Expo delivery receipts asynchronously, recording credential/device errors without storing raw tokens. Version **1.7.3** schedules receipt checks after Expo's recommended 15-minute availability window. Version **1.7.4** exposes the installed version, WP-Cron setting and next scheduled receipt check in app diagnostics. Version **1.7.5** reports Expo ticket IDs, receipt scheduling failures and the safe Expo rejection reason returned to the bridge. Version **1.7.6** routes Reviews Pro review, request, helpful-vote, fulfillment, discussion and mention events to the directly involved users, and reports event counters without exposing user data. Version **1.7.7** captures redacted FCM receipt messages/details and flags overdue receipt cron events. Version **1.7.8** adds a secret-protected REST cron dispatcher for hosts that redirect direct PHP requests.

## Install

1. Download `mediamack-mobile-plugin-1.7.8.zip` from this repository's public **Releases** page.
2. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload that ZIP.
3. Activate **Mediamack Mobile**.
4. Open **Settings → Mediamack Mobile → Quick setup** and follow the Ready / Action needed table.
5. Confirm `https://mediamack.gistwheel.com/wp-json/mediamack/v1/config` returns `features`, `auth` and `ads`.

Activation creates `wp_mediamack_tokens` and `wp_mediamack_push_tokens`. The app detects the plugin from the public `/wp-json/` index and reads `/mediamack/v1/config` on next launch — no APK rebuild is needed for server-side changes.

When `DISABLE_WP_CRON` is enabled and the host redirects direct PHP requests, define a secret of at least 32 characters in `wp-config.php`:

```php
define( 'MEDIAMACK_CRON_SECRET', 'replace-with-a-random-secret-of-at-least-32-characters' );
```

Generate a secret with `openssl rand -hex 32`. Then configure the hosting provider's cron to request `https://mediamack.gistwheel.com/wp-json/mediamack/v1/cron/run?key=YOUR_SECRET` every five minutes. The endpoint runs up to 50 due WordPress events directly and returns `ran` and `lastReceipt`; a request header named `X-MM-Cron-Key` can be used instead of the query string when supported to avoid putting the secret in URL logs. Keep the secret private and rotate it by changing the wp-config.php value.

## 1.7.8 changelog

- Add authenticated `GET` and `POST /mediamack/v1/cron/run` to dispatch due WordPress events directly when requests to `wp-cron.php` are rewritten by the host.
- Protect the dispatcher with `MEDIAMACK_CRON_SECRET`, use WordPress's cron lock, cap each run at 50 events, and return receipt diagnostics.

## 1.7.7 changelog

- Preserve the provider's redacted receipt message and safe error detail fields so `DeveloperError` can be diagnosed instead of only counted.
- Report the receipt-check time, overdue scheduled checks and next future check separately.

## 1.7.6 changelog

- Routes Reviews Pro review, request, helpful-vote, fulfillment, approved discussion and explicit mention events to the involved users and moderators. Authenticated `GET /mediamack/v1/app/notifications` merges the Reviews Pro inbox with app-only activity, and `POST /mediamack/v1/app/notifications/read` marks selected items read.
- Sends a targeted follower alert when a Mediamack member is followed through either the app route or the theme's existing community-follow helper.
- Reports aggregate source-event counters and finds scheduled Expo receipt checks even when they were scheduled with arguments.

## 1.7.5 changelog

- Push totals report accepted Expo tickets with receipt IDs, tickets missing IDs, attempted receipt schedules and schedule failures.
- Reviews Pro review decisions, helpful votes, request decisions/upvotes/fulfillment, and approved item discussions send targeted pushes to the reviewer, requester, moderator, commenter, reply author or explicitly mentioned member as appropriate.
- Signed relay errors include only a sanitized Expo delivery code, so bridge diagnostics can distinguish missing account tokens from ticket rejections.

## 1.7.4 changelog

- Push diagnostics include the installed companion version, whether built-in WordPress Cron is disabled, and the next scheduled Expo receipt check. This distinguishes stale plugin installs and missing/disabled receipt scheduling from Expo ticket results.

## 1.7.3 changelog

- Schedules Expo receipt checks 15 minutes after sending, as recommended by Expo, and retries pending receipts with longer delays.

## 1.7.2 changelog

- Push tests now target the authenticated device token, so stale tokens on other account devices cannot make the result ambiguous.
- Accepted Expo tickets are checked asynchronously through the Expo receipt API. Aggregate diagnostics record successful FCM handoffs, rejected receipts, pending receipts, and safe error codes; raw tokens are not stored in scheduled events.
- Receipt checks are scheduled through WordPress Cron 15 minutes after Expo accepts a ticket, matching Expo's recommendation. The site needs traffic after the due time or an external cron runner; disabling WP-Cron can leave receipts pending.
- Permanent receipt token errors remove only the matching token hash. Credential errors such as `InvalidCredentials` remain visible in aggregate diagnostics and do not delete device registrations.

## 1.7.1 changelog

- Push-token registration now returns an explicit server error when WordPress fails to persist the token instead of falsely confirming registration.

## 1.7.0 changelog

- Added public `GET /mediamack/v1/app/community-activity`, which mirrors the homepage activity feed from Reviews Pro's public `GWR_Community_Hub::activity()` API: reviews, review requests, new members and comments.
- Activity rows expose only the public actor name, public profile URL, action, title, public link, CTA and timestamp. No email or private profile field is read or returned.
- Returns `available: false` when the Reviews Pro community hub is absent, so older installs degrade gracefully.
- Push delivery now removes tokens Expo reports as `DeviceNotRegistered`, `MismatchedSenderId` or `InvalidExpoToken`, and prunes tokens not refreshed by app use in 90 days. This stops old installs from failing every batch.
- A rejected push test now explains when the device token was invalid, and the diagnostics record the Expo error code.

## 1.6.0 changelog

- Added aggregate, non-sensitive push diagnostics to `/wp-json/mediamack/v1/config` and relay/ Expo outcome counters for admin troubleshooting.
- Extended the signed relay to accept additive `broadcast` pushes and a broader safe notification-data whitelist.
- Updated push delivery diagnostics to record accepted/rejected Expo batches, messages and invalid-token cleanup without storing tokens or payloads.

## 1.5.3 changelog

- Added `pushTest`, `aiAssist` and `memberSearch` flags to `/wp-json/mediamack/v1/config`, with checkboxes on **Settings → Mediamack Mobile** so each site can disable them without an APK release.
- Added authenticated `POST /mediamack/v1/push/test`. It sends one notification to the signed-in account's registered devices only, rate-limits repeat requests, and returns no token or user data.
- Cross-site messaging still requires Gistwheel Bridge 0.6.0 or later; the app enables it only when both plugins advertise the capability.

## 1.5.2 changelog

- Added public `GET /mediamack/v1/app/review-request-fields?schema=...`, exposing the selected Reviews Pro schema's own item-detail fields with exact case-sensitive names such as `byArtist`.
- Kept `POST /mediamack/v1/app/request-review` compatible with optional `fields`, still submitting through Reviews Pro's guarded API without granting app users moderator capabilities.
- Older app builds continue to use the generic note/reference form when this endpoint is unavailable.

## 1.5.1 changelog

- Added authenticated `POST /mediamack/v1/app/request-review`, which submits through Reviews Pro's own guarded API without granting app users moderator capabilities.
- Expanded public `GET /mediamack/v1/app/request-transparency`: limit now allows 50 items, and items include `id`, case-sensitive `schema`, `note`, `votes` and `requestedBy`.
- `schemaCategories` now unions every public schema source, including deprecated keys, while preserving exact key case. Older app builds continue to use `schemaCards` when needed.

## 1.5.0 changelog

- Added `schemaCategories` and `schemaCards` to `/mediamack/v1/config`, plus optional `?schema=` filtering on `/mediamack/v1/app/reviews` with corrected totals.
- Added public `GET /mediamack/v1/app/community-leaders?limit=5` (maximum 12) with reviewer and requester leaderboards.
- Added public `POST /mediamack/v1/push/relay` for signed message push forwarding, with a `push` feature flag in app config.

Third-party helpers are availability-guarded. No secret values are included in this repository or in any app response.

## Quick setup for a non-technical admin

The **Quick setup** table checks each integration automatically:

| Row | Ready when |
| --- | --- |
| Token login and registration | Companion plugin is active |
| Email one-time codes | OTP is not turned off; existing Reviews Pro email login is reused when available |
| Google sign-in | `GWR_GOOGLE_CLIENT_ID` and `GWR_GOOGLE_CLIENT_SECRET` exist, or the `gwr_social_auth_config` filter supplies them, or IDs/secrets are saved below |
| LinkedIn sign-in | Same pattern with the `GWR_LINKEDIN_*` constants |
| Gistwheel community bridge | Bridge plugin is active and a shared secret exists |
| Advanced reviews | Reviews Pro is active, enabling full rating criteria |

The form below the table saves only app-facing, non-secret configuration:

- email OTP on/off;
- Google/LinkedIn client IDs and secrets (the constants still win; leave a secret field blank to keep the saved value);
- passkey and Telegram handoff URLs;
- ad enable switch and AdMob app/unit IDs.

Never paste `BRIDGE_SECRET` here. It belongs in `wp-config.php` or the bridge plugin's own secret setting.

## How existing site configuration is reused

### Social sign-in

`MM_Settings::oauth_config()` reads the same sources as Reviews Pro:

1. `GWR_GOOGLE_CLIENT_ID` / `GWR_GOOGLE_CLIENT_SECRET`
2. `GWR_LINKEDIN_CLIENT_ID` / `GWR_LINKEDIN_CLIENT_SECRET`
3. the `gwr_social_auth_config` filter if another plugin supplies credentials that way
4. values saved in this plugin's admin form as a fallback

Client IDs are exposed in `/mediamack/v1/config` so the app knows which provider is configured. Client secrets stay on the server.

For native sign-in the app calls `POST /mediamack/v1/auth/social-start` with `{ "provider": "google" }` and may supply its own `mmapp_` state. The plugin creates or accepts a one-time state, stores it in a ten-minute transient and returns an authorization URL whose `redirect_uri` is the web callback already registered by Reviews Pro (`/?gwr_oauth=google` or `/?gwr_oauth=linkedin`). Google also receives an S256 PKCE challenge; the verifier stays on the server.

After the provider redirects back to that web URL, this plugin consumes only callbacks whose `state` begins with `mmapp_` and matches a valid transient. It exchanges the code, issues a normal Mediamack token session and redirects to `mediamack://auth` with the token and user fields. Website social logins have no `mmapp_` state and are left entirely to Reviews Pro.

### Email OTP

When Reviews Pro's `GWR_Email_Login` class is available, the companion plugin reuses its private challenge flow with an app-scoped auth state:

1. `/auth/otp/request` stores a 64-character state, calls the site's existing `send_code()`, and returns a generic success message.
2. `/auth/otp/verify` calls the site's existing `complete_with_code()`, uses the returned user ID, and issues Mediamack tokens.
3. If Reviews Pro is not active, the plugin falls back to its own hashed six-digit code sent with `wp_mail()`.

This keeps the site's email template, expiry and registration policy intact while giving the native app a REST-only flow. No browser cookie or nonce is required from the app.

## REST endpoints

| Method | Route | Auth | Request / result |
| --- | --- | --- | --- |
| `GET` | `/mediamack/v1/config` | Public | Site info + `features`, `auth`, `ads`, `schemaCategories`, `schemaCards` |
| `POST` | `/mediamack/v1/auth/otp/request` | Public | `{ "email": "..." }` → `{ sent, message, expiresIn, source? }` |
| `POST` | `/mediamack/v1/auth/otp/verify` | Public | `{ "email": "...", "code": "000000" }` → plugin session |
| `POST` | `/mediamack/v1/auth/social-start` | Public | `{ "provider": "google", "state"?: "mmapp_..." }` → `{ authorizationUrl, provider, state, expiresIn }` |
| `POST` | `/mediamack/v1/auth/social-exchange` | Public | `{ provider, credential: { code, codeVerifier?, redirectUri }, redirectUri }` → plugin session with `mode: "token"` (legacy direct flow) |
| `POST` | `/mediamack/v1/auth/bridge-token` | Plugin bearer token | → `{ token, expiresAt, user? }` |
| `GET` | `/mediamack/v1/app/reviews` | Public | Combined editorial/community feed with `items`, `page`, `per_page`, `total`, `totalPages` |
| `GET` | `/mediamack/v1/app/reviews/{id}` | Public, with owner/admin visibility for unreviewed items | `{ review, aggregate, targetPost }` including criteria, media, permalink and aggregate rating |
| `GET` | `/mediamack/v1/app/community-leaders` | Public | `?limit=5` (max 12) → `{ reviewers, requesters }` |
| `POST` | `/mediamack/v1/push/relay` | Public, signed payload | `{ payload, signature }` → `{ ok, sent }` |

The bridge-token endpoint signs an SSO payload with the shared secret and sends it by server-to-server POST to `/wp-json/gistwheel-bridge/v1/auth/sso-exchange` on the site set in **Settings → Mediamack Mobile → Gistwheel bridge site URL** (or the `GISTWHEEL_SITE_URL` constant; default `https://gistwheel.com`). The bridge plugin itself runs on that site, not on the Mediamack site. The secret never leaves the server and bridge tokens are not accepted on `/mediamack/v1`, `/gistwheel/v1` or `/wp/v2`.

`MM_App_Data` reads review detail through `GWR_Repository::get()`, `hydrate()`, `get_criteria()` and `get_aggregate()` only when that class exists. It never writes to Reviews Pro tables and never edits the plugin.

## Ad configuration

The plugin exposes ad IDs publicly because ad unit IDs are not secrets. To activate real ads in the app:

1. Create an AdMob app and Android ad units in [AdMob](https://apps.admob.com/).
2. Fill **Settings → Mediamack Mobile → Quick setup → Ad spaces** and tick **Send ad configuration to the app**.
3. Confirm `/wp-json/mediamack/v1/config` shows `ads.enabled: true` with the expected IDs.
4. The native app still needs the AdMob SDK and the app ID in its Expo config before a signed build can render real ads; see the app README for the exact steps.

The plugin only stores and exposes configuration. It does not inject ad scripts into the website.

## WordPress self-updater

Version 1.0.1 added a WordPress admin updater for this repository. The repository is now public, so a token is optional; it can still be supplied to raise GitHub API limits.

1. In WP Admin, go to **Settings → Mediamack Mobile**.
2. Optionally paste a GitHub fine-grained personal access token with **Contents: Read-only** access to `Ozconsultz/mediamack-mobile-plugin`. A classic token with `repo` scope also works.
3. Click **Save token**, then **Check for updates**.

Any saved token is encrypted with the site's `AUTH_KEY` before being stored. It is only sent to GitHub's REST API for this repository and its release assets, and it is stripped before GitHub redirects the asset download to its CDN. Normal plugin updates then appear on **Plugins → Installed Plugins**. Releases are cached for six hours.

Version 1.1.1 fixed installs that reported "not found" after WordPress detected an available update: private release browser URLs return 404, so the updater now uses the authenticated REST asset URL. Version 1.1.2 additionally clears stale update transients on activation/upgrade. Version 1.1.3 reports the bridge as ready from `BRIDGE_SECRET` alone; the bridge plugin itself belongs on the Gistwheel site. Version 1.1.4 adds server-managed social login so the app uses the same registered Google/LinkedIn callback URL as the website. Version 1.2.0 lets the app supply and verify the OAuth state and serves a combined editorial/community review feed.

The first install of the updater version is manual because the updater has to exist before it can update itself. Future releases can be installed from WP Admin.

## Build an installable ZIP locally

```powershell
powershell -File scripts/build-zip.ps1 -Version 1.7.8
```

The generated ZIP is written to `dist/mediamack-mobile-plugin-1.7.8.zip` with this required structure:

```text
mediamack-mobile/mediamack-mobile.php
mediamack-mobile/includes/...
```

WordPress rejects ZIPs with an extra outer folder such as `wordpress-plugin/mediamack-mobile/...`.

## Release a new version

Push a tag:

```bash
git tag v1.7.8 && git push origin v1.7.8
```

The `Release plugin` workflow builds the installable ZIP and attaches it to the public GitHub release.

## Privacy notes

- This repository and the app repository are public; the Gistwheel bridge repository is private.
- Never commit GitHub tokens, WordPress application passwords, Expo credentials, OAuth client secrets or `BRIDGE_SECRET` here.
- Provider secrets are read from wp-config or the private filter and are never included in `/mediamack/v1/config`.
