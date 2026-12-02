/**
 * Hub media-surface routing law ([review hub Major 39] + [phlix-hub-once-029]).
 *
 * Two families of media paths answer a hub navigation with a redirect to
 * /app/servers, each for its own reason:
 *
 *  - MOUNTED BUT SERVER-SCOPED. The vendored Search/Music pages fetch through
 *    `useMediaApiBase()`: with a selected server they speak
 *    `{apiBase}/api/v1/servers/{id}/proxy`, and with NONE they fall back to the
 *    host's own base. On the hub that fallback is a guaranteed dead end — the
 *    hub registers zero media endpoints on its own API (full inventory:
 *    src/Application.php media-route grep = none) — so those pages rendered raw
 *    `{error:'Not found'}` 404 JSON, or silently broke when a persisted server
 *    id was later unlinked. main.ts answers every such un-scoped navigation
 *    with the redirect (the redirect IS the prompt; nav entries stay clickable).
 *
 *  - NOT MOUNTED AT ALL ([phlix-hub-once-029]). The hub's own proxy enforces a
 *    browse-scope allowlist (BROWSE_SCOPE_ALLOWLIST in
 *    src/Http/Controllers/ServerProxyController.php) that carries
 *    libraries/media/collections/music — and NOT books/audiobooks/photo. A hub
 *    mount of those ui pages was therefore a guaranteed 403 proxy.scope_denied
 *    even WITH a server selected: the pages could never render data on the hub.
 *    The capability-gated remedy chosen over widening the PHP allowlist (the
 *    allowlist docblock carries the estate's anti-widening doctrine, and the
 *    hub is a directory/relay, not a second media portal): main.ts does not
 *    import or mount those pages, and this module answers ANY navigation into
 *    the family — including pushes from vendored surfaces such as Search
 *    result cards — with the same redirect, so a hub user sees the server
 *    directory instead of an error body. The docblock above's Major-39 law
 *    still decides the landing; this family only broadens WHEN it lands.
 *
 * This module is the pure decision half of both laws (importable, testable);
 * main.ts owns the router wiring and the live `useServerStore().hasCurrent`
 * read.
 */

/** Prefix matcher shared by both families: the exact feature root or any child
 *  of it (prefix match requires the `/` boundary — `/app/photofoo` is NOT a
 *  photo route). */
function isUnder(path: string, prefixes: readonly string[]): boolean {
    return prefixes.some((prefix) => path === prefix || path.startsWith(prefix + '/'));
}

/** Features whose hub routes exist only behind a selected media server. */
export const MEDIA_PATH_PREFIXES: readonly string[] = [
    '/app/search',
    '/app/music',
];

/** Media families the hub SPA never mounts ([phlix-hub-once-029] — the proxy
 *  browse allowlist above is the capability that hides them). */
export const HIDDEN_MEDIA_PATH_PREFIXES: readonly string[] = [
    '/app/books',
    '/app/audiobooks',
    '/app/photo',
];

/**
 * True when `path` is a server-scoped media surface: a guarded feature root or
 * any child of it. Un-scoped visits must land on the server directory.
 */
export function needsServerSelection(path: string): boolean {
    return isUnder(path, MEDIA_PATH_PREFIXES);
}

/**
 * True when `path` belongs to a family the hub never mounts: the visit must
 * land on the server directory whether or not a server is selected.
 */
export function isHiddenMediaPath(path: string): boolean {
    return isUnder(path, HIDDEN_MEDIA_PATH_PREFIXES);
}

/** Where an un-scoped or hidden-family media navigation lands. */
export const SERVER_DIRECTORY_PATH = '/app/servers';
