/**
 * [phlix-hub-once-088] — the honest boot-failure half of the blank-portal law.
 *
 * The served shell carries a boot placeholder inside `#phlix-app` (M-HUB-10)
 * whose copy blames the browser support floor. That blame is correct for
 * exactly ONE arm: a browser below `build.target` (vite.config.ts) never RUNS
 * the module script, so the placeholder is all it can show. Before this module,
 * `main.ts` ended in a bare `void boot();` with no catch, so every OTHER
 * blank-boot path landed on the same sentence while having nothing to do with
 * the floor — the media-guard shell-contract throw, a locale chunk that fails
 * to load, a render error inside `mount()`. A modern browser was told to
 * upgrade, and the real reason went to the console with nothing on screen
 * pointing at it.
 *
 * The cure is a catch on the boot promise that SWAPS the placeholder for what
 * actually happened. Law of the swap, pinned by tests/boot-failure.test.ts:
 *
 *  - the on-screen copy is FIXED (`BOOT_FAILURE_MESSAGE` + `BOOT_FAILURE_HINT`)
 *    — the rejection reason goes to the console only, never interpolated into
 *    the DOM, because it can carry server- or chunk-supplied fragments;
 *  - the floor wording stays in the static shell untouched, so the no-module
 *    arm keeps its (correct) explanation and the two arms stay distinguishable;
 *  - a missing mount is inert: `app.mount()` replaces `#phlix-app` with the
 *    app's own root, so a failure AFTER a successful mount has no placeholder
 *    to swap, and inventing a body node would fight whatever is on screen;
 *  - inert outside a browser (the `src/utils/maintenanceNotice.ts` posture),
 *    which is also what lets the headless `node --test` pins drive it with a
 *    fake global `document`.
 */

/** The mount point whose placeholder this notice replaces (`index.html`). */
export const BOOT_MOUNT_ID = 'phlix-app';

/** On-screen truth for a caught boot rejection. The console carries the detail. */
export const BOOT_FAILURE_MESSAGE = 'Phlix Hub portal failed to start — see console.';

/** Follow-on line: what to do about it, without blaming the browser. */
export const BOOT_FAILURE_HINT = ' The portal threw while booting; reloading retries it.';

/** Console prefix so the thrown reason is findable among boot noise. */
export const BOOT_FAILURE_CONSOLE_PREFIX = '[phlix-hub] portal failed to start';

/**
 * Replace the boot placeholder with the honest failure notice and leave the
 * rejection reason in the console. Wire it as the `.catch` of `boot()` in
 * `src/main.ts`; it is deliberately safe to call twice (each call re-swaps the
 * mount; no listeners, no state).
 *
 * @param reason the value `boot()` rejected with — console-only, see the law
 * @param log    console sink, defaulted so a caller never has to pass one
 */
export function showBootFailure(
    reason: unknown,
    log: (message: string, reason?: unknown) => void = console.error,
): void {
    // The reason is for the console ONLY — see the module law above.
    log(BOOT_FAILURE_CONSOLE_PREFIX, reason);

    if (typeof document === 'undefined') {
        return;
    }

    const mount = document.getElementById(BOOT_MOUNT_ID);
    if (mount === null) {
        return;
    }

    const notice = document.createElement('p');
    const lead = document.createElement('strong');
    lead.textContent = BOOT_FAILURE_MESSAGE;
    notice.append(lead, document.createTextNode(BOOT_FAILURE_HINT));
    mount.replaceChildren(notice);
}
