// @ts-check
import { setTillCurrency } from '../../util/money.js';

export function createBootstrapSlice(set, _get, _store) {
    return {
        ready: false,
        config: null,
        init(config) {
            // Before `ready` flips, so the first screen with a price on it
            // already shows the gym's own currency.
            setTillCurrency(config?.currency);
            set((state) => {
                state.bootstrap.config = config;
                state.bootstrap.ready = true;
                state.ui.theme = state.ui.theme || 'light';
            });
        },
    };
}
