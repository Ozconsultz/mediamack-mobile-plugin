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
