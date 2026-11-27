=== Mediamack Mobile ===
Contributors: Ozconsultz
Tags: mediamack, mobile, android, rest-api, authentication
Requires at least: 5.9
Tested up to: 6.9
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Companion plugin for the Mediamack Android app: token authentication, app configuration and Expo push registration.

== Description ==

This plugin is optional. The Mediamack Android app works with core WordPress REST APIs and WordPress Application Passwords without it. When active, it adds:

* Bearer-token authentication accepted by core WordPress and Gistwheel REST endpoints
* In-app registration when WordPress allows registration
* Upload permission for token-authenticated app users so reviews can include photos
* Expo push-token registration and push notifications on new posts

== Installation ==

1. Upload the plugin ZIP through Plugins > Add New > Upload Plugin.
2. Activate Mediamack Mobile.
3. Visit /wp-json/mediamack/v1/config to confirm it is responding.

== Changelog ==

= 1.0.2 =
* Fixed GitHub API requests being sent with the wrong Accept header.

= 1.0.1 =
* Added private GitHub self-updater and Settings > Mediamack Mobile page.

= 1.0.0 =
* Initial release.
