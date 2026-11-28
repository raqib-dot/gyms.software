// @ts-check
// App-singleton wrapper around the existing PosOfflineEngine. The engine is
// framework-agnostic; the React app owns one instance per browser tab. Never
// construct inside a component — that would open a second IDB connection.
//
// In Phase 1 this is a deferred init: the singleton is built but not started
// until later phases wire the actual catalog/cart consumers. The shape is
// frozen here so consumers can import from a stable path.

let instance = null;
let bootPromise = null;

/**
 * @typedef {Object} OfflineEngineConfig
 * @property {string} bootstrapUrl
 * @property {string} syncUrl
 * @property {string} pullUrl
 * @property {string} tokenStorageKey
 * @property {string} clientStorageKey
 * @property {(payload:Object)=>void} [onSyncState]
 * @property {(payload:Object)=>void} [onChanges]
 * @property {(payload:Object)=>void} [onRuntimeState]
 */

/**
 * Lazy-load the engine module the first time it's requested. Avoids pulling
 * the IndexedDB code path into bundles that don't use it (e.g. settings pages
 * that import other parts of the React shell).
 *
 * @param {OfflineEngineConfig} config
 */
export async function getOfflineEngine(config) {
    if (instance) return instance;
    if (bootPromise) return bootPromise;

    bootPromise = import('../../pos-offline-engine.js')
        .then((module) => {
            const Engine = module.PosOfflineEngine || module.default;
            if (!Engine) {
                throw new Error('PosOfflineEngine export not found');
            }
            instance = new Engine(config);
            return instance;
        })
        .catch((err) => {
            bootPromise = null;
            throw err;
        });

    return bootPromise;
}

export function peekOfflineEngine() {
    return instance;
}
