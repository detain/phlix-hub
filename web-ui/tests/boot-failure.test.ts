/**
 * [phlix-hub-once-088] boot-failure law pins (headless, `npm test`).
 *
 * The finding: `web-ui/src/main.ts` ended in a bare `void boot();` with no
 * catch, so EVERY blank-boot path left the served placeholder on screen —
 * copy that blames the browser support floor. That blame is honest for one
 * arm only (a below-floor browser that never runs the module script); the
 * media-guard shell-contract throw, a failed locale chunk and a render error
 * in mount() all landed on "upgrade your browser" too.
 *
 * House-style two halves (media-guard.test.ts / maintenance-notice.test.ts):
 * a truth table over the module driven with a fake global `document`, and a
 * wiring-truth pass over `src/main.ts` + the static shell — a swap nobody
 * calls is theater, and the floor wording must survive untouched for the
 * no-module arm.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

import {
    BOOT_FAILURE_CONSOLE_PREFIX,
    BOOT_FAILURE_HINT,
    BOOT_FAILURE_MESSAGE,
    BOOT_MOUNT_ID,
    showBootFailure,
} from '../src/utils/bootFailure.ts';

const REPO = (rel: string): string =>
    readFileSync(fileURLToPath(new URL(rel, import.meta.url)), 'utf8');

const MAIN_SOURCE = REPO('../src/main.ts');
const TEMPLATE = REPO('../index.html');

/** Fake DOM node: records structure, no browser. */
interface FakeNode {
    tag?: string;
    textContent: string | null;
    children: FakeNode[];
    append(...nodes: unknown[]): void;
    replaceChildren(...nodes: unknown[]): void;
}

function fakeNode(tag?: string): FakeNode {
    return {
        tag,
        textContent: null,
        children: [],
        append(...nodes: unknown[]): void {
            this.children.push(...(nodes as FakeNode[]));
        },
        replaceChildren(...nodes: unknown[]): void {
            this.children = nodes.slice() as FakeNode[];
        },
    };
}

/** Flatten every textContent in a subtree (the honest "what the user reads"). */
function renderedText(node: FakeNode | undefined): string {
    if (node === undefined) {
        return '';
    }
    return (node.textContent ?? '') + node.children.map(renderedText).join('');
}

/**
 * Install a fake `document` global exposing `mount` (null = the mount point is
 * gone), run `fn`, and restore. The module reads the global `document` at call
 * time, so this drives the real swap path headlessly.
 */
function withFakeDocument<T>(mount: FakeNode | null, fn: () => T): T {
    const created: FakeNode[] = [];
    const doc = {
        getElementById: (id: string) => (id === BOOT_MOUNT_ID ? mount : null),
        createElement: (tag: string) => {
            const el = fakeNode(tag);
            created.push(el);
            return el;
        },
        createTextNode: (data: string) => {
            const text = fakeNode();
            text.textContent = data;
            return text;
        },
    };
    const had = 'document' in globalThis;
    const previous = (globalThis as Record<string, unknown>).document;
    (globalThis as Record<string, unknown>).document = doc;
    try {
        return fn();
    } finally {
        if (had) {
            (globalThis as Record<string, unknown>).document = previous;
        } else {
            delete (globalThis as Record<string, unknown>).document;
        }
    }
}

describe('boot-failure swap ([phlix-hub-once-088])', () => {
    it('swaps the placeholder for the honest notice', () => {
        const mount = fakeNode('div');
        mount.children = [fakeNode('p')]; // the served placeholder sits there

        const logged: Array<[string, unknown]> = [];
        withFakeDocument(mount, () => {
            showBootFailure(new Error('boom'), (message, reason) => logged.push([message, reason]));
        });

        assert.equal(mount.children.length, 1, 'the placeholder is replaced, not appended to');
        const notice = mount.children[0]!;
        assert.equal(notice.tag, 'p');
        assert.equal(notice.children[0]!.tag, 'strong', 'the lead is emphasised');
        assert.equal(notice.children[0]!.textContent, BOOT_FAILURE_MESSAGE);
        assert.equal(notice.children[1]!.textContent, BOOT_FAILURE_HINT);

        assert.equal(logged.length, 1, 'exactly one console line');
        assert.equal(logged[0]![0], BOOT_FAILURE_CONSOLE_PREFIX);
        assert.match(String(logged[0]![1]), /boom/, 'the rejection reason goes to the console');
    });

    it('states the acceptance copy verbatim', () => {
        // The seat's acceptance names this sentence; a reword drifts the pin.
        assert.equal(BOOT_FAILURE_MESSAGE, 'Phlix Hub portal failed to start — see console.');
        assert.equal(BOOT_MOUNT_ID, 'phlix-app', 'the swap targets the served mount id');
    });

    it('never interpolates the reason into the DOM', () => {
        const mount = fakeNode('div');
        const sentinel = 'SERVER-SUPPLIED-FRAGMENT-<img src=x>';

        withFakeDocument(mount, () => {
            showBootFailure(new Error(sentinel), () => {});
        });

        const onScreen = renderedText(mount.children[0]);
        assert.ok(!onScreen.includes(sentinel), 'the reason is console-only (XSS posture)');
        assert.ok(onScreen.includes('portal failed to start'), 'the fixed copy still renders');
    });

    it('is inert when the mount is gone', () => {
        const logged: unknown[] = [];

        assert.doesNotThrow(() => {
            withFakeDocument(null, () => {
                showBootFailure('late failure', (message, reason) => logged.push([message, reason]));
            });
        });
        assert.equal(logged.length, 1, 'the reason is still reported to the console');
    });

    it('is inert outside a browser', () => {
        // maintenanceNotice.ts posture: importable under plain node --test
        // without a document global, and calling it must not throw. Node has
        // no `document` unless a sibling test installed one — assert the
        // module's own guard, not the ambient absence.
        assert.doesNotThrow(() => showBootFailure(new Error('no dom'), () => {}));
    });
});

describe('main.ts + shell wiring truth', () => {
    it('catches the boot promise with the swap', () => {
        assert.match(
            MAIN_SOURCE,
            /import \{ showBootFailure \} from '\.\/utils\/bootFailure'/,
            'main.ts imports the module (one source for the law)',
        );
        assert.match(
            MAIN_SOURCE,
            /void boot\(\)\.catch\(showBootFailure\);/,
            'boot() has a catch — the 088 defect was the bare void boot();',
        );
        assert.ok(!/void boot\(\);/.test(MAIN_SOURCE), 'the uncaught form must not return');
    });

    it('keeps the floor wording for the no-module arm', () => {
        // The static shell must keep explaining the support floor: a below-
        // floor browser never runs main.ts, so the JS swap cannot help it.
        assert.match(TEMPLATE, /<noscript>/);
        assert.match(TEMPLATE, /support floor/);
        assert.match(TEMPLATE, /id="phlix-app"/);
        assert.ok(
            !TEMPLATE.includes(BOOT_FAILURE_MESSAGE),
            'the honest-fail copy lives in bootFailure.ts only — the shell stays the floor arm',
        );
        assert.match(TEMPLATE, /phlix-hub-once-088/, 'the shell records which arm is which');
    });

    it('keeps the swap law in one place', () => {
        // A second hand-rolled swap in main.ts is the drift this module exists
        // to prevent (media-guard.test.ts uses the same one-source idiom).
        assert.ok(!/getElementById\(/.test(MAIN_SOURCE), 'main.ts must not re-implement the swap');
        assert.match(MAIN_SOURCE, /did not install \$router/, 'the shell-contract throw stays loud');
    });
});
