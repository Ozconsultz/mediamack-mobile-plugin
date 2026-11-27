# Mediamack Mobile — WordPress companion plugin

Private companion plugin for the public [Mediamack Android app](https://github.com/Ozconsultz/mediamack-mobile). The app works without it, but this plugin enables in-app registration, native photo uploads and push notifications.

## Install

1. Download `mediamack-mobile-plugin-<version>.zip` from this repository's private **Releases** page.
2. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload that ZIP.
3. Activate **Mediamack Mobile**.
4. Confirm `https://mediamack.gistwheel.com/wp-json/mediamack/v1/config` returns site info.

Activation creates `wp_mediamack_tokens` and `wp_mediamack_push_tokens`. The app detects the plugin from the public `/wp-json/` index on next launch — no APK rebuild is needed.

## Build an installable ZIP locally

```powershell
powershell -File scripts/build-zip.ps1 -Version 1.0.0
```

The generated ZIP is written to `dist/mediamack-mobile-plugin-<version>.zip` with this required structure:

```text
mediamack-mobile/mediamack-mobile.php
mediamack-mobile/includes/...
```

WordPress rejects ZIPs with an extra outer folder such as `wordpress-plugin/mediamack-mobile/...`.

## Private self-updater

Version 1.0.1 adds a WordPress admin updater for this private repository.

1. In WP Admin, go to **Settings → Mediamack Mobile**.
2. Paste a GitHub fine-grained personal access token with **Contents: Read-only** access to `Ozconsultz/mediamack-mobile-plugin`. A classic token with `repo` scope also works.
3. Click **Save token**, then **Check for updates**.

The token is encrypted with the site's `AUTH_KEY` before being stored. It is only sent to GitHub for this repository and its release assets.

After that, normal plugin updates appear on **Plugins → Installed Plugins**. Use **Check for updates** there to refresh the cached release immediately. Releases are cached for six hours.

The first install of the updater version (1.0.1 or newer) is manual because the updater has to exist before it can update itself. Future releases can be installed from WP Admin.

## Release a new version

Push a tag:

```bash
git tag v1.0.0 && git push origin v1.0.0
```

The `Release plugin` workflow builds the installable ZIP and attaches it to the private GitHub release.

## Privacy notes

- This repository is private while the app repository is public.
- Never commit GitHub tokens, WordPress application passwords or Expo credentials here.
- If self-updates are added later, store any access token in a WordPress option or server environment variable, not in plugin source.
