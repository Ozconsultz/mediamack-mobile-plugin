=== Mediamack Mobile ===
Contributors: Ozconsultz
Tags: mediamack, mobile, android, rest-api, authentication
Requires at least: 5.9
Tested up to: 6.9
Stable tag: 1.7.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Companion plugin for the Mediamack Android app: token authentication, native sign-in, full review data, app configuration, ad settings and Expo push registration.

== Description ==

This plugin is optional for reading public content, but version 1.1.0 or later is required for the Mediamack app features. Version 1.2.0 adds app-verifiable social login state and a combined editorial/community review feed. Version 1.3.0 adds native-app handoffs for the site's existing passkey and Telegram sign-in flows. Version 1.4.0 adds app parity fields for editorial scoring, FAQ, verification provenance, request attribution, viewer state, review forms and community actions. Version 1.5.0 added schema review categories, community leaders and signed message push relay. Version 1.5.1 added native review requests, richer public request transparency and the complete case-sensitive schema category list. Version 1.5.2 added schema-specific review request fields. Version 1.5.3 adds server-managed app feature flags and an account-scoped push test endpoint. Version **1.6.0** adds aggregate push diagnostics and signed broadcast relay support for community activity. Version **1.7.0** adds the public homepage community activity feed. When active, it adds:

* Bearer-token authentication accepted by core WordPress and Gistwheel REST endpoints
* In-app registration when WordPress allows registration
* Email one-time-code sign-in that reuses the existing Reviews Pro email login when available
* Server-side Google/LinkedIn code exchange using the site's GWR_* credentials or gwr_social_auth_config filter
* Browser handoffs that reuse Reviews Pro WebAuthn passkeys and the Telegram Login Widget, returning a signed app session
* Bridge-token upgrade for Gistwheel messages, with the shared secret kept on the server
* Full review detail with rating criteria, media and aggregate rating
* Editorial verdict, At a Glance, breakdown, pros/cons, links and FAQ on review responses
* Community score, verified-badge provenance, request attribution and viewer follow/report state
* Authenticated review-form, viewer-state, follow and report routes for app actions
* Combined editorial and community review feed at /wp-json/mediamack/v1/app/reviews, with optional schema filtering
* Schema review categories and cards at /wp-json/mediamack/v1/config
* Reviewer and requester leaderboards at /wp-json/mediamack/v1/app/community-leaders
* Signed message push relay at /wp-json/mediamack/v1/push/relay
* Remote feature flags, provider config and ad settings at /wp-json/mediamack/v1/config
* Upload permission for token-authenticated app users so reviews can include photos
* Expo push-token registration, push notifications on new posts and an authenticated push test for the signed-in account

The plugin reads from existing plugins through availability checks. It never edits WordPress core, themes, BuddyNext, Jetonomy, WPMediaVerse or Reviews Pro, and it never writes to their tables.

== Installation ==

1. Upload the plugin ZIP through Plugins > Add New > Upload Plugin.
2. Activate Mediamack Mobile.
3. Visit Settings > Mediamack Mobile > Quick setup and follow the status table.
4. Visit /wp-json/mediamack/v1/config to confirm it is responding.

== Frequently Asked Questions ==

= Does this call the login plugins already configured on the site? =

Yes. Social sign-in reads the same GWR_GOOGLE_* and GWR_LINKEDIN_* constants and gwr_social_auth_config filter used by Reviews Pro. Email OTP delegates to Reviews Pro's existing email login when available. Passkey and Telegram handoffs run the same Reviews Pro WebAuthn and Telegram widget flows in the browser, then return a plugin token to the app. The REST endpoints wrap those flows in tokens that a native app can use.

= Does the app need its own passkey or Telegram credentials? =

No. Passkey availability comes from Reviews Pro's GWR_Passkeys class. Telegram uses the site's existing GWR_TELEGRAM_BOT_USERNAME and GWR_TELEGRAM_BOT_TOKEN configuration. The app only receives a usable handoff URL when those website flows are actually enabled. Telegram login still requires an account that was first created with email or a supported social provider and then linked to Telegram.

= Do I need the Gistwheel Mobile Bridge plugin? =

Only for messages and bridge-backed features. Install and activate the private bridge plugin and set BRIDGE_SECRET in wp-config.php.

= How do I activate ads? =

Fill the AdMob app ID and ad unit IDs in Settings > Mediamack Mobile > Quick setup > Ad spaces, then enable Send ad configuration to the app. The native app still needs the AdMob SDK and app ID in its build before real ads render.

== Changelog ==

= 1.7.8 =
* Add a secret-protected REST cron runner for hosts that rewrite direct wp-cron.php requests.
* Run due events directly under the WordPress cron lock and return the run count and latest push receipt diagnostic.

= 1.7.7 =
* Preserve redacted FCM receipt messages and safe provider details to diagnose DeveloperError.
* Report overdue receipt cron events and the actual latest receipt check time.

= 1.7.6 =
* Route Reviews Pro review/request/discussion events to involved users and expose the authenticated app notification inbox.
* Notify followers of new member follows through both the app route and the theme's existing follow helper.
* Report aggregate source-event counters and scheduled receipt-check diagnostics.

= 1.7.5 =
* Expose counts for Expo tickets with/missing receipt IDs and receipt scheduling failures.
* Return the sanitized Expo rejection code through signed push relay errors.

= 1.7.4 =
* Push diagnostics expose the installed plugin version, whether built-in WP-Cron is disabled, and the next scheduled Expo receipt check.

= 1.7.3 =
* Schedules Expo receipt checks after the recommended 15-minute availability window and retries pending receipts with longer delays.

= 1.7.2 =
* Push tests target the authenticated device token and asynchronously check Expo delivery receipts.
* Aggregate diagnostics report receipt outcomes and safe error codes without storing raw tokens.

= 1.7.1 =
* Push-token registration now reports a database write failure instead of falsely confirming registration.

= 1.7.0 =
* Added public `GET /mediamack/v1/app/community-activity`, which mirrors the homepage activity feed from Reviews Pro's public community hub API (reviews, review requests, new members and comments).
* Activity rows expose only the public actor name, public profile URL, action, title, public link, CTA and timestamp. No email or private profile field is read or returned.
* Returns `available: false` on sites without the Reviews Pro community hub, so older installs degrade gracefully.
* Push delivery now removes tokens Expo reports as `DeviceNotRegistered`, `MismatchedSenderId` or `InvalidExpoToken`, and prunes tokens not refreshed by app use in 90 days. This stops old installs from failing every batch.
* A rejected push test now explains when the device token was invalid, and the admin diagnostics record the Expo error code.

= 1.6.0 =
* Added aggregate, non-sensitive push diagnostics to `/wp-json/mediamack/v1/config` and relay/Expo outcome counters for admin troubleshooting.
* Extended the signed relay to accept additive `broadcast` pushes and a broader safe notification-data whitelist.
* Updated push delivery diagnostics to record accepted/rejected Expo batches, messages and invalid-token cleanup without storing tokens or payloads.

= 1.5.3 =
* Added `pushTest`, `aiAssist` and `memberSearch` flags to `/wp-json/mediamack/v1/config`, with checkboxes on Settings > Mediamack Mobile so each site can turn them off without an APK release.
* Added authenticated `POST /mediamack/v1/push/test`. It sends one notification to the signed-in account's registered devices only and returns no tokens or user data.
* Cross-site messaging still requires Gistwheel Bridge 0.5.0 or later; the app enables it only when both plugins advertise the capability.

= 1.5.2 =
* Added public `GET /mediamack/v1/app/review-request-fields?schema=...`, exposing the selected schema's own item-detail fields with exact case-sensitive names such as `byArtist`.
* Kept `POST /mediamack/v1/app/request-review` compatible with optional `fields`, still submitting through Reviews Pro's guarded API without granting moderator capabilities to app users.
* Older app builds continue to use the generic note/reference form when this endpoint is unavailable.

= 1.5.1 =
* Added authenticated `POST /mediamack/v1/app/request-review`, submitting through Reviews Pro's guarded API without granting moderator capabilities to app users.
* Expanded public `GET /mediamack/v1/app/request-transparency` to 50 items with `id`, case-sensitive `schema`, `note`, `votes` and `requestedBy`.
* `schemaCategories` now unions every public schema source, including deprecated keys, and preserves exact key case for native chips.

= 1.5.0 =
* Added `schemaCategories` and `schemaCards` to /wp-json/mediamack/v1/config and optional `?schema=` filtering on /wp-json/mediamack/v1/app/reviews with filtered totals and headers.
* Added public `GET /mediamack/v1/app/community-leaders?limit=5` (maximum 12) with reviewer and requester leaderboards.
* Added public `POST /mediamack/v1/push/relay` for signed message push forwarding and a `push` feature flag in app config.
* All third-party lookups remain availability-guarded; no secret values are stored in or returned by the plugin.

= 1.4.0 =
* Added editorial score, verdict, At a Glance, breakdown, pros/cons, review links and FAQ to `GET /mediamack/v1/app/reviews/{id}` and compact fields to `GET /mediamack/v1/app/reviews`.
* Added community score, verification provenance and `requestedBy` attribution to review responses, with an explicit `aggregate.max` on every aggregate object.
* Added `GET /mediamack/v1/app/review-form`, `GET /mediamack/v1/app/viewer-state`, `POST /mediamack/v1/app/follow`, `POST|GET /mediamack/v1/app/reports` and public `GET /mediamack/v1/app/request-transparency`.
* All third-party helpers are guarded; follow and report actions return a 503 response when the theme community wrappers are unavailable.

= 1.3.0 =
* Added `?mmapp_auth=passkey|telegram` browser handoffs that drive the existing Reviews Pro WebAuthn and Telegram Login Widget flows and return a signed plugin-token session to `mediamack://auth`.
* Detected passkey availability from `gwrp_passkeys_enabled()`/`GWR_Passkeys` and Telegram availability from `gwrp_telegram_auth_config()`, instead of app-specific or wp-config-only flags.
* Published usable built-in handoff URLs in `/wp-json/mediamack/v1/config` when the custom handoff URL fields are blank, so the app can show working passkey and Telegram buttons.

= 1.2.0 =
* Added optional app-generated `state` to `POST /mediamack/v1/auth/social-start`, returned in the response and echoed with the provider in every `mediamack://auth` callback for verification.
* Added public `GET /mediamack/v1/app/reviews`, a paginated feed combining editorial WordPress reviews with approved community reviews from Reviews Pro.
* Added a `targetPost` object and review permalink to `GET /mediamack/v1/app/reviews/{id}` without breaking existing response fields.

= 1.1.4 =
* Added `POST /mediamack/v1/auth/social-start`, which builds an authorization URL using the callback URL already registered with Google and LinkedIn by Reviews Pro.
* Added an early `init` callback handler that consumes only app-generated `mmapp_` OAuth states, leaving normal website social login untouched.
* Added Google PKCE support and safe `mediamack://auth` return redirects carrying plugin tokens.
* Fixed provider token exchanges to use form-encoded requests, as required by Google and LinkedIn.
* Fixed bridge-token issuance: it now posts a correctly canonicalized signed SSO payload to the Gistwheel site instead of looking for bridge routes on the Mediamack site.

= 1.1.3 =
* Fixed bridge readiness being reported as not configured when BRIDGE_SECRET was set but the bridge plugin was not installed on the Mediamack site.

= 1.1.2 =
* Cleared stale WordPress update transients on activation/upgrade so "Download failed. Not Found" cannot persist from an older package URL.

= 1.1.1 =
* Fixed private self-updates failing with "not found" by using GitHub's authenticated REST asset URL.
* Stopped forwarding the GitHub token when an asset download redirects to GitHub's CDN.

= 1.1.0 =
* Added Quick setup admin page with automatic status checks for every integration.
* Added REST email OTP request/verify that reuses Reviews Pro email login when available.
* Added server-side Google/LinkedIn social exchange using the site's configured credentials.
* Added bridge-token endpoint for Gistwheel messages.
* Added full review detail endpoint with criteria, media and aggregate rating.
* Added features, auth and ads sections to /mediamack/v1/config.

= 1.0.2 =
* Fixed GitHub API requests being sent with the wrong Accept header.

= 1.0.1 =
* Added private GitHub self-updater and Settings > Mediamack Mobile page.

= 1.0.0 =
* Initial release.
