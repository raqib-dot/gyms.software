import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { posix } from 'node:path';
import test from 'node:test';

const root = new URL('../../', import.meta.url);

// CI builds the assets from a bare checkout, with no vendor/ and no compiled
// views. A node builds them with both present, and its storage/framework/views
// holds whatever pages that node has rendered. A stylesheet that reads classes
// from an ignored path therefore comes out different on every machine.
const stylesheets = ['resources/css/app.css', 'resources/css/kiosk.css'];

function ignoredByGit(path) {
    try {
        execFileSync('git', ['check-ignore', '--quiet', path], { cwd: root, stdio: 'ignore' });
        return true;
    } catch (error) {
        if (error.status === 1) return false;
        throw error;
    }
}

test('Tailwind only reads classes from tracked paths', () => {
    for (const stylesheet of stylesheets) {
        const css = readFileSync(new URL(stylesheet, root), 'utf8');
        const globs = [...css.matchAll(/^@source\s+['"]([^'"]+)['"]/gm)].map(([, glob]) => glob);
        assert.ok(globs.length > 0, `${stylesheet} has no @source lines`);

        for (const glob of globs) {
            // git check-ignore takes paths, not globs, so probe a file in the
            // directory the glob starts from.
            const fixed = glob.split(/[*?{[]/)[0];
            const path = posix.join(posix.dirname(stylesheet), fixed === glob ? glob : posix.join(fixed, 'probe'));
            assert.equal(ignoredByGit(path), false, `${stylesheet} reads ${glob}, which git ignores, so CI and each node would build different CSS`);
        }
    }
});

test('the pagination views that ->links() renders are published where Tailwind reads them', () => {
    // Laravel renders pagination::tailwind, or simple-tailwind for
    // simplePaginate(). Without these copies the views come from vendor/,
    // which the test above keeps Tailwind out of, and pagination loses its
    // hover, active, focus and dark styles.
    for (const view of ['tailwind', 'simple-tailwind']) {
        const path = `resources/views/vendor/pagination/${view}.blade.php`;
        assert.ok(existsSync(new URL(path, root)), `${path} is missing`);
    }
});
