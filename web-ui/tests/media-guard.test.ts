/**
 * Hub media routing law ([review hub Major 39] + [phlix-hub-once-029]
 * + [phlix-hub-once-031]).
 *
 * Two path families share one pure module (`src/utils/mediaGuard.ts`, the
 * single source of the path law):
 *  - SERVER-SCOPED (mounted, honest only behind a selected server):
 *    search / music. `needsServerSelection` decides un-scoped visits.
 *  - NEVER MOUNTED ([phlix-hub-once-029] — the hub proxy's browse-scope
 *    allowlist excludes books/audiobooks/photo, so those vendored pages
 *    could never render data on the hub): `isHiddenMediaPath` lands every
 *    visit on the server directory, server selected or not.
 *
 * House-style two halves: a truth table over the pure predicates, and a
 * wiring-truth pass over `src/main.ts` — the guard must read BOTH predicates,
 * the live store flag, and the pinned landing (a predicate nobody mounts is
 * theater); the sessions page must actually be mounted
 * ([phlix-hub-once-031]); and no hidden-family page may be referenced by
 * the wiring file at all (a re-import is the exact regression 029 kills).
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, it } from 'node:test';

import {
    HIDDEN_MEDIA_PATH_PREFIXES,
    MEDIA_PATH_PREFIXES,
    isHiddenMediaPath,
    needsServerSelection,
    SERVER_DIRECTORY_PATH,
} from '../src/utils/mediaGuard.ts';

const MAIN_SOURCE = readFileSync(
    fileURLToPath(new URL('../src/main.ts', import.meta.url)),
    'utf8',
);

describe('media guard path law (server-scoped family)', () => {
    it('pins the guarded feature roots', () => {
        assert.deepEqual(
            [...MEDIA_PATH_PREFIXES].sort(),
            ['/app/music', '/app/search'],
        );
    });

    it('guards every feature root', () => {
        for (const root of MEDIA_PATH_PREFIXES) {
            assert.ok(needsServerSelection(root), `${root} must be guarded`);
        }
    });

    it('guards deep children', () => {
        for (const path of [
            '/app/search/anything',
            '/app/music/album/Dark%20Side',
            '/app/music/tracks',
        ]) {
            assert.ok(needsServerSelection(path), `${path} must be guarded`);
        }
    });

    it('never guards siblings glued to a prefix (boundary law)', () => {
        for (const path of [
            '/app/searchhistory',
            '/app/musicgen',
            '/app/servers',
            '/app/servers/42',
            '/app/watch-party',
            '/app/party/srv-1/ABCD',
            '/app/admin/dashboard',
        ]) {
            assert.ok(!needsServerSelection(path), `${path} must NOT be guarded`);
        }
    });
});

describe('hidden media family law ([phlix-hub-once-029])', () => {
    it('pins the never-mounted feature roots', () => {
        assert.deepEqual(
            [...HIDDEN_MEDIA_PATH_PREFIXES].sort(),
            ['/app/audiobooks', '/app/books', '/app/photo'],
        );
    });

    it('hides every feature root and deep child', () => {
        for (const path of [
            '/app/books',
            '/app/books/42',
            '/app/books/42/read',
            '/app/audiobooks',
            '/app/audiobooks/7',
            '/app/audiobooks/7/read',
            '/app/photo/albums',
            '/app/photo/album/9',
            '/app/photo/photo/9',
            '/app/photo/slideshow',
        ]) {
            assert.ok(isHiddenMediaPath(path), `${path} must be hidden on the hub`);
        }
    });

    it('never hides siblings glued to a prefix (boundary law)', () => {
        for (const path of [
            '/app/photomatic',
            '/app/bookshelf',
            '/app/audiobookshelf',
            '/app/settings/sessions',
            '/app/servers',
        ]) {
            assert.ok(!isHiddenMediaPath(path), `${path} must NOT be hidden`);
        }
    });

    it('keeps the two families disjoint and exhaustive of the 029 roots', () => {
        // A path cannot be both mounted-guarded and never-mounted hidden.
        for (const hidden of ['/app/books', '/app/audiobooks', '/app/photo/slideshow']) {
            assert.ok(!needsServerSelection(hidden), `${hidden} left the guarded list`);
        }
        for (const scoped of ['/app/search', '/app/music/tracks']) {
            assert.ok(!isHiddenMediaPath(scoped), `${scoped} must stay mountable`);
        }
    });

    it('lands on the servers directory', () => {
        assert.equal(SERVER_DIRECTORY_PATH, '/app/servers');
    });
});

describe('main.ts wiring truth', () => {
    it('mounts the guard over both predicates and the live store flag', () => {
        assert.match(MAIN_SOURCE, /needsServerSelection\(to\.path\)/, 'guard reads the scoped predicate');
        assert.match(MAIN_SOURCE, /isHiddenMediaPath\(to\.path\)/, 'guard reads the hidden predicate');
        assert.match(MAIN_SOURCE, /useServerStore\(\)\.hasCurrent/, 'guard reads the live selection');
        assert.match(MAIN_SOURCE, /path: SERVER_DIRECTORY_PATH/, 'redirect lands on the pinned constant');
        assert.match(MAIN_SOURCE, /router\.beforeEach\(/, 'the guard is actually registered');
    });

    it('keeps ONE source for the path law', () => {
        // The prefix lists may live only in mediaGuard.ts; a second copy in
        // main.ts is the drift this module exists to prevent.
        assert.ok(!/MEDIA_PATH_PREFIXES = /.test(MAIN_SOURCE), 'main.ts must not redeclare the law');
        assert.ok(!/HIDDEN_MEDIA_PATH_PREFIXES = /.test(MAIN_SOURCE), 'main.ts must not redeclare the hidden law');
        assert.match(MAIN_SOURCE, /from '\.\/utils\/mediaGuard/, 'main.ts imports the module');
    });

    it('never references the hidden-family vendored pages ([phlix-hub-once-029])', () => {
        for (const page of [
            'BooksPage',
            'BookDetailPage',
            'BookReaderPage',
            'AudiobooksPage',
            'AudiobookDetailPage',
            'AudiobookPlayerPage',
            'PhotoAlbumsPage',
            'PhotoAlbumPage',
            'PhotoViewPage',
            'PhotoSlideshowPage',
        ]) {
            assert.ok(
                !new RegExp(`\\b${page}\\b`).test(MAIN_SOURCE),
                `main.ts must not reference ${page} — the family is capability-hidden, not mounted`,
            );
        }
        assert.ok(!MAIN_SOURCE.includes("path: '/app/books'"), "books route must not be registered");
        assert.ok(!MAIN_SOURCE.includes("path: '/app/audiobooks'"), "audiobooks route must not be registered");
        assert.ok(!MAIN_SOURCE.includes("path: '/app/photo"), "photo routes must not be registered");
    });

    it('mounts the device-sessions page ([phlix-hub-once-031])', () => {
        assert.match(
            MAIN_SOURCE,
            /import \{[^}]*\bDeviceSessionsPage\b[^}]*\} from '@phlix\/ui'/,
            'main.ts imports DeviceSessionsPage from the pinned ui package',
        );
        assert.match(MAIN_SOURCE, /path: '\/app\/settings\/sessions'/, 'the sessions route is registered');
        assert.match(MAIN_SOURCE, /name: 'settings-sessions'/, 'the sessions route is named (stable deep-link)');
        assert.match(MAIN_SOURCE, /component: DeviceSessionsPage/, 'the route renders DeviceSessionsPage');
    });

    it('fails loud when the shell contract broke', () => {
        assert.match(MAIN_SOURCE, /did not install \$router/, 'missing router is a hard error, not silent dead-ends');
    });
});
