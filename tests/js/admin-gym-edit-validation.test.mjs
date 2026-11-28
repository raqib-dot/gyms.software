import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';

const page = readFileSync('resources/js/admin-gym-edit/index.jsx', 'utf8');

// validateGymForm runs before the save request is sent, so it must not refuse
// a gym that AdminGymController::update accepts. The function lives inside the
// page module (which imports React and CSS), so it is read out of the source.
const sliceSource = (startMarker, endMarker) => {
    const start = page.indexOf(startMarker);
    assert.notEqual(start, -1, `${startMarker} should exist`);
    const end = page.indexOf(endMarker, start);
    assert.notEqual(end, -1, `${startMarker} should end`);

    return page.slice(start, end + endMarker.length);
};

const validateGymForm = new Function(`
    const asString = (value) => (value === null || value === undefined ? '' : String(value));
    ${sliceSource('const normalizedHost = ', '\n')}
    ${sliceSource('function validateGymForm(formState, savedState = {}) {', '\n}\n')}
    return validateGymForm;
`)();

const savedGym = {
    name: 'Premium Fitness',
    slug: 'premium-fitness',
    email: 'hello@premiumfitness.one',
    support_email: '',
    website: '',
    domain_mode: 'subdomain',
    subdomain: 'premiumfitness',
    custom_domain: '',
    address_line_1: '123 Kingsway',
    city: 'London',
    postcode: 'WC2B 6NH',
    country: 'GB',
    timezone: 'Europe/London',
    currency: 'GBP',
    subscription_status: 'trial',
    gym_package_id: '',
};

// A gym that signed up but has not finished onboarding: nothing saved for the
// subdomain, gym email or address.
const signupGym = {
    ...savedGym,
    email: '',
    subdomain: '',
    address_line_1: '',
    city: '',
    postcode: '',
};

// The page checks the form against the gym as it was loaded (or last saved).
const validate = (changes = {}, loaded = savedGym) => validateGymForm({ ...loaded, ...changes }, loaded);

test('a complete gym passes', () => {
    assert.deepEqual(validate(), {});
});

test('a signup gym with no address, subdomain or gym email can be saved', () => {
    assert.deepEqual(validate({}, signupGym), {});
    assert.deepEqual(validate({ name: 'Premium Fitness Club' }, signupGym), {});
});

test('the read-only slug never blocks a save', () => {
    for (const slug of ['', '-leading-hyphen', `${'a'.repeat(70)}-gym`]) {
        assert.deepEqual(validate({ slug }), {}, `slug "${slug}" should not block the save`);
    }
});

test('a custom-domain gym does not need a subdomain', () => {
    assert.deepEqual(
        validate({ domain_mode: 'custom_domain', custom_domain: 'premiumfitness.one' }, signupGym),
        {},
    );
});

test('a saved subdomain cannot be emptied', () => {
    const message = "Enter the gym subdomain. This gym's web address uses it.";

    assert.deepEqual(validate({ subdomain: '' }), { subdomain: [message] });
    assert.deepEqual(validate({ subdomain: '   ' }), { subdomain: [message] });
    assert.deepEqual(
        validate({ domain_mode: 'custom_domain', subdomain: '', custom_domain: 'premiumfitness.one' }),
        { subdomain: [message] },
    );

    const customDomainGym = { ...savedGym, domain_mode: 'custom_domain', custom_domain: 'premiumfitness.one' };
    assert.deepEqual(validate({}, customDomainGym), {});
    assert.deepEqual(validate({ subdomain: '' }, customDomainGym), { subdomain: [message] });

    // Changing it to another valid subdomain is still allowed.
    assert.deepEqual(validate({ subdomain: 'premiumfitnessclub' }), {});
});

test('the save handler checks the form against the saved gym', () => {
    assert.match(page, /validateGymForm\(formState, initialState\)/);
});

test('values the server would reject are still caught', () => {
    assert.deepEqual(Object.keys(validate({ name: '  ' })), ['name']);
    assert.deepEqual(Object.keys(validate({ email: 'not-an-email' })), ['email']);
    assert.deepEqual(Object.keys(validate({ subdomain: '-bad-' })), ['subdomain']);
    assert.deepEqual(Object.keys(validate({ subdomain: 'a'.repeat(64) })), ['subdomain']);
    assert.deepEqual(Object.keys(validate({ subdomain: '-bad-' }, signupGym)), ['subdomain']);
    assert.deepEqual(
        Object.keys(validate({ domain_mode: 'custom_domain', custom_domain: '' })),
        ['custom_domain'],
    );
});

test('optional fields are not starred as required', () => {
    for (const label of ['Owner Email', 'Gym Subdomain', 'Address Line 1', 'City', 'Postcode']) {
        const field = page.match(new RegExp(`<FormField errors=\\{errors\\} label="${label}"[^>]*>`));
        assert.ok(field, `${label} field should exist`);
        assert.doesNotMatch(field[0], /\brequired\b/, `${label} should not be marked required`);
    }

    assert.match(page, /<FormField errors=\{errors\} label="Gym Name" name="name" required>/);
});
