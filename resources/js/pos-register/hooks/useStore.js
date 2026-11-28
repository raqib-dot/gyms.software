// @ts-check
import { createContext, useContext } from 'react';

export const StoreContext = createContext(null);

export function useStore(selector, equalityFn) {
    const store = useContext(StoreContext);
    if (!store) {
        throw new Error('useStore must be used inside <StoreProvider>');
    }
    return store(selector, equalityFn);
}

export function useStoreApi() {
    const store = useContext(StoreContext);
    if (!store) {
        throw new Error('useStoreApi must be used inside <StoreProvider>');
    }
    return store;
}
