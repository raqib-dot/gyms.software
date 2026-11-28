// @ts-check

export const SAVED_MESSAGE = 'Gym saved successfully.';

/**
 * What the admin is told after a gym save that the server accepted.
 *
 * The gym row saves even when a later step fails, such as the sync to the
 * gym's hosting node or the Cloudflare hostname. The server still answers
 * 200 and lists those failures as `warnings`, so they must show, or the
 * admin thinks the change reached the gym.
 *
 * @param {{ warnings?: unknown } | null | undefined} response
 * @returns {{ tone: '' | 'warning', message: string }}
 */
export function describeSaveResult(response) {
    const warnings = (Array.isArray(response?.warnings) ? response.warnings : [])
        .map((warning) => String(warning ?? '').trim())
        .filter(Boolean);

    if (warnings.length > 0) {
        return { tone: 'warning', message: `Gym saved with warnings. ${warnings.join(' ')}` };
    }

    return { tone: '', message: SAVED_MESSAGE };
}
