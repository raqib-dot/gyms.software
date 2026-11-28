// Saved support drafts, kept in the browser per member.
//
// Drafts used to sit under one fixed key, so on a shared phone or family PC
// the next member to sign in got the last member's private case text
// restored into their form. Each member now has their own key, and the old
// shared one is thrown away because nobody can tell whose it was.

export const LEGACY_DRAFT_KEY = 'member-support-draft';
const DRAFT_PREFIX = 'member-support-draft:';

// Reading window.localStorage itself throws when the browser blocks storage.
function browserStorage() {
    try {
        return typeof window !== 'undefined' ? window.localStorage : null;
    } catch {
        return null;
    }
}

/** The storage key for this member's draft, or null when we cannot tell who they are. */
export function draftKey(account) {
    const memberNumber = String(account?.member_number ?? '').trim();

    return memberNumber === '' ? null : `${DRAFT_PREFIX}${memberNumber}`;
}

/** The saved draft, or null. Never throws. */
export function readDraft(key, storage = browserStorage()) {
    if (!storage) {
        return null;
    }

    try {
        storage.removeItem(LEGACY_DRAFT_KEY);

        if (!key) {
            return null;
        }

        const raw = storage.getItem(key);
        if (!raw) {
            return null;
        }
        const draft = JSON.parse(raw);

        return draft && typeof draft === 'object' ? draft : null;
    } catch {
        return null;
    }
}

/** Saves the draft. Returns false when it could not be kept. */
export function writeDraft(key, draft, storage = browserStorage()) {
    if (!key || !storage) {
        return false;
    }

    try {
        storage.setItem(key, JSON.stringify(draft));

        return true;
    } catch {
        return false;
    }
}

export function clearDraft(key, storage = browserStorage()) {
    if (!storage) {
        return;
    }

    try {
        storage.removeItem(LEGACY_DRAFT_KEY);
        if (key) {
            storage.removeItem(key);
        }
    } catch {
        // Nothing to do when storage is blocked.
    }
}

/** Removes every saved support draft, for when the member logs out. */
export function clearAllDrafts(storage = browserStorage()) {
    if (!storage) {
        return;
    }

    try {
        const keys = [];
        for (let index = 0; index < storage.length; index += 1) {
            const key = storage.key(index);
            if (key === LEGACY_DRAFT_KEY || (typeof key === 'string' && key.startsWith(DRAFT_PREFIX))) {
                keys.push(key);
            }
        }
        keys.forEach((key) => storage.removeItem(key));
    } catch {
        // Nothing to do when storage is blocked.
    }
}
