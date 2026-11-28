// @ts-check
//
// The Plans page sends a plan's whole form back on every save, and the
// Activate/Deactivate button sends it too. The form does not carry trainer
// access, so the body must leave those fields out: the server only changes
// what it is sent, and a hard-coded "false" switched trainer access off on
// every plan an owner touched (audit rows 368, 495, 497).

import test from 'node:test';
import assert from 'node:assert/strict';

import { BLANK_PLAN, toRequestBody } from '../../resources/js/plans/services/planForm.js';

const savedForm = {
    ...BLANK_PLAN,
    name: 'Iron Performance',
    price: '59',
    is_active: false,
};

test('an activate/deactivate body does not touch trainer access', () => {
    const body = toRequestBody({ ...savedForm, is_active: !savedForm.is_active });

    assert.equal(body.is_active, true);
    assert.equal(Object.hasOwn(body, 'has_trainer_access'), false);
    assert.equal(Object.hasOwn(body, 'trainer_sessions_per_period'), false);
});

test('saving an unchanged plan does not touch trainer access', () => {
    const body = toRequestBody(savedForm);

    assert.equal(Object.hasOwn(body, 'has_trainer_access'), false);
    assert.equal(Object.hasOwn(body, 'trainer_sessions_per_period'), false);
});
