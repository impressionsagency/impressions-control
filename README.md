# impressions-control

WordPress plugin: the server-to-server control channel between the Impressions hub/CLI and each client site. One copy per client site.

**Current release: v0.11.2** (built 2026-12-16, **pending GitHub release**; the latest published is v0.11.0, v0.11.1 was tagged separately). v0.11.2 reads troubleshooting mode, the protected-plugin list and the revert store straight from the database, because WP Engine's persistent object cache could serve a stale "option does not exist" right after the option was first created (troubleshooting mode looked off one request after being turned on). v0.11.1 fixed Gravity Forms notification ids containing `_` or `-` and made `/aioseo` find a section in whichever store holds it. v0.11.0 added WP Engine cache purge, Gravity Forms notifications, AIOSEO global settings, WordPress settings, plugin management and redirects, all revertible. This repo (`main` + GitHub Releases) is the only source of truth for the plugin. Check the latest release before starting any plugin work. Update this line at every release.

## Releasing
1. Bump `Version:` in `impressions-control.php` and `IMP_VERSION` (both).
2. Zip so the top-level folder is `impressions-control/` and name it `impressions-control-vX.Y.Z.zip`.
3. Create a GitHub Release tagged `vX.Y.Z` and attach that zip. Sites on v0.5.5+ self-update from it (bundled plugin-update-checker).
4. Update this README's "Current release" line and `PLUGIN-REFERENCE.md` in `impressionsagency/imp-hub`.

Cloud Claude sessions cannot create releases (blocked by GitHub); do step 3 from a local session or github.com.

## Host allowlists (both are global, shared by every client site)
- `/media-import`: `MEDIA_IMPORT_ALLOWLIST` in `includes/class-imp-content.php`. Entries starting with `.` are suffix matches; others are exact hostnames. Prefer exact hosts.
- `/design/asset-import`: `IMPORT_HOSTS` in `includes/class-imp-design.php`. A separate list; adding a host to one does not add it to the other.
- The `imp-hub` Worker does no host check of its own.

v0.11.0 added no host to either list (Drive import is handled in the Worker, not the plugin).

Full reference: `PLUGIN-REFERENCE.md` in `impressionsagency/imp-hub`.
