# Changelog

## [Unreleased] — from 1dfd1c0 to 81a246f (2026-11-29)

### Added
- A new configuration option, `show_user_specific_js` (off by default), controls whether the bookmark JavaScript config includes whether the visitor is logged in.

### Changed
- The "Delete all favourites" task now does a dry run by default. It reports what would be deleted and only deletes when `confirm=1` is supplied.
- Actually deleting now only works from the command line.
- The logged-in flag is no longer included in the page JavaScript unless `show_user_specific_js` is enabled. This keeps the output the same for every visitor, which is better for caching and avoids exposing user state.
- Bookmark URL validation is stricter. It now rejects URLs containing quotes, angle brackets, backslashes, backticks, spaces or control characters.

### Security
- Bookmark data embedded in page scripts and the share page is now JSON-encoded with HTML-safe flags. This closes a script-injection risk.
- Links and image sources shown in the CMS for bookmark URLs and pages are now escaped properly.

### Dependencies
- `sunnysideup/sswebpack_engine_only` (dev): `dev-master` -> `5.x-dev`. This aligns it with Silverstripe 5. It is not a major version bump.

### ⚠️ Review carefully
- **Behaviour change:** Front-end code that reads `userIsLoggedIn` from `window.npmPageFavouritesBookmarkerConfig` will no longer receive it unless `show_user_specific_js` is set to `true` in config.
- **Behaviour change:** Existing bookmark URLs or visitor submissions with spaces, quotes or similar characters will now fail validation.
- **Data-destructive task:** The `deleteallfavourites` task no longer deletes through the browser. Any scripts or workflows that relied on that must now use the CLI with `confirm=1`.
