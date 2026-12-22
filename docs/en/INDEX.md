# This works with the front-end solution here

([@sunnysideup/npm-page-favourites-bookmarker](https://www.npmjs.com/package/@sunnysideup/npm-page-favourites-bookmarker))

# Limits and safety (`BookmarkController` config)

- `max_bookmarks_per_list` (500): the most bookmarks one list holds. `max_request_body_bytes` (200000): bigger JSON bodies are ignored.
- Request data is checked: wrong types (e.g. an array where a string is expected), bad JSON and over-long values are ignored or cut to the column size instead of causing a 500.
- `events` and `bookmarks` refuse a request that the browser says is `Sec-Fetch-Site: cross-site` (403), so another website can not change someone's favourites.
- `share/{ids}` only fills a list that is empty. It never replaces the favourites a visitor already has.
- `max_new_lists_per_window` (0 = off) and `new_lists_window_in_seconds` (3600): the most new lists one visitor IP can start (429 after that), so empty lists can not be created in bulk. Behind a CDN or proxy, add an extension with `updateVisitorIp(string &$ip)` so that it is the real visitor IP; the limit then uses the `pageFavouritesNewLists` cache.
