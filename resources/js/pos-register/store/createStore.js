// @ts-check
import { create } from 'zustand';
import { immer } from 'zustand/middleware/immer';
import { subscribeWithSelector } from 'zustand/middleware';
import { createBootstrapSlice } from './slices/bootstrap.slice.js';
import { createUiSlice } from './slices/ui.slice.js';
import { createOfflineSlice } from './slices/offline.slice.js';
import { createCartSlice } from './slices/cart.slice.js';
import { createCatalogSlice } from './slices/catalog.slice.js';
import { createCheckoutSlice } from './slices/checkout.slice.js';
import { createCustomerSlice } from './slices/customer.slice.js';
import { createOrderHubSlice } from './slices/orderHub.slice.js';
import { createShiftSlice } from './slices/shift.slice.js';
import { createTerminalSlice } from './slices/terminal.slice.js';
import { createPrintJobsSlice } from './slices/printJobs.slice.js';
import { createStockAlertsSlice } from './slices/stockAlerts.slice.js';
import { createDeviceHubSlice } from './slices/deviceHub.slice.js';
import { createCashDrawerSlice } from './slices/cashDrawer.slice.js';
import { createRecentTransactionsSlice } from './slices/recentTransactions.slice.js';
import { createQuickKeysSlice } from './slices/quickKeys.slice.js';
import { createShiftActivitySlice } from './slices/shiftActivity.slice.js';
import { createPosSessionSlice } from './slices/posSession.slice.js';
import { createManagerOverrideSlice } from './slices/managerOverride.slice.js';

export function createPosRegisterStore() {
    return create(
        subscribeWithSelector(
            immer((set, get, store) => ({
                bootstrap: createBootstrapSlice(set, get, store),
                ui: createUiSlice(set, get, store),
                offline: createOfflineSlice(set, get, store),
                cart: createCartSlice(set, get, store),
                catalog: createCatalogSlice(set, get, store),
                checkout: createCheckoutSlice(set, get, store),
                customer: createCustomerSlice(set, get, store),
                orderHub: createOrderHubSlice(set, get, store),
                shift: createShiftSlice(set, get, store),
                terminal: createTerminalSlice(set, get, store),
                printJobs: createPrintJobsSlice(set, get, store),
                stockAlerts: createStockAlertsSlice(set, get, store),
                deviceHub: createDeviceHubSlice(set, get, store),
                cashDrawer: createCashDrawerSlice(set, get, store),
                recentTransactions: createRecentTransactionsSlice(set, get, store),
                quickKeys: createQuickKeysSlice(set, get, store),
                shiftActivity: createShiftActivitySlice(set, get, store),
                posSession: createPosSessionSlice(set, get, store),
                managerOverride: createManagerOverrideSlice(set, get, store),
            })),
        ),
    );
}
