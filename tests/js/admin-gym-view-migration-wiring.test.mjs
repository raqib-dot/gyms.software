import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = (path) => readFileSync(path, 'utf8');

const pagePath = 'resources/js/admin-gym-view/index.jsx';
const controllerPath = 'app/Http/Controllers/Admin/AdminGymController.php';

test('migration select takes its name from the payload, not a hardcoded guess', () => {
    const page = read(pagePath);

    assert.match(
        page,
        /<select name=\{migration\.targetField \|\| 'target_server_id'\}/,
        'Select should name itself from migration.targetField'
    );
    assert.doesNotMatch(
        page,
        /target_server_node_id/,
        'target_server_node_id is not a field moveTenant validates'
    );
});

test('the fallback name matches the field the controller validates', () => {
    const controller = read(controllerPath);
    const match = controller.match(/MOVE_TENANT_TARGET_FIELD\s*=\s*'([^']+)'/);

    assert.ok(match, 'Controller should declare MOVE_TENANT_TARGET_FIELD');
    assert.match(
        read(pagePath),
        new RegExp(`\\|\\| '${match[1]}'`),
        `Page fallback should be '${match[1]}'`
    );
});
