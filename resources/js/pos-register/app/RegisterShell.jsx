// @ts-check
import React from 'react';
import TopBar from '../topbar/TopBar.jsx';
import LeftPanel from '../catalog/LeftPanel.jsx';
import CartPanel from '../cart/CartPanel.jsx';
import CheckoutModal from '../checkout/CheckoutModal.jsx';
import CashConfirmModal from '../checkout/CashConfirmModal.jsx';
import CustomerModal from '../customer/CustomerModal.jsx';
import OrderHubDrawer from '../orderhub/OrderHubDrawer.jsx';
import { CartDiscountModal, LineDiscountModal } from '../cart/DiscountModals.jsx';
import { RefundModal, VoidConfirmModal } from '../orderhub/RefundVoidModals.jsx';
import EndOfDaySummary from '../shift/EndOfDaySummary.jsx';
import CashCountModal from '../shift/CashCountModal.jsx';
import ShiftGate from '../shift/ShiftGate.jsx';
import ShortcutsModal from './ShortcutsModal.jsx';
import { useKeyboardShortcuts } from '../hooks/useShortcuts.js';
import AlertBanner from './AlertBanner.jsx';
import SyncLogModal from './SyncLogModal.jsx';
import Toast from './Toast.jsx';
import PrintJobsModal from '../operations/PrintJobsModal.jsx';
import StockAlertsModal from '../operations/StockAlertsModal.jsx';
import DeviceHubModal from '../operations/DeviceHubModal.jsx';
import RecentTransactionsModal from '../operations/RecentTransactionsModal.jsx';
import QuickKeysModal from '../operations/QuickKeysModal.jsx';
import CashDrawerModal from '../operations/CashDrawerModal.jsx';
import ShiftActivityModal from '../operations/ShiftActivityModal.jsx';
import TerminalStatusModal from '../operations/TerminalStatusModal.jsx';
import ManagerOverrideModal from '../cart/ManagerOverrideModal.jsx';

/**
 * Top-level shell layout: topbar above, then the 2-column grid of left panel
 * (products) + cart panel. All modals are mounted at the same level so they
 * portal cleanly over the shell.
 */
export default function RegisterShell() {
    useKeyboardShortcuts();
    return (
        <ShiftGate>
        <div className="pos-react-app">
            <AlertBanner />
            <TopBar />
            <div className="pos-react-grid-layout">
                <LeftPanel />
                <CartPanel />
            </div>
            <CheckoutModal />
            <CashConfirmModal />
            <CustomerModal />
            <CartDiscountModal />
            <LineDiscountModal />
            <OrderHubDrawer />
            <RefundModal />
            <VoidConfirmModal />
            <EndOfDaySummary />
            <CashCountModal />
            <ShortcutsModal />
            <SyncLogModal />
            <PrintJobsModal />
            <StockAlertsModal />
            <DeviceHubModal />
            <RecentTransactionsModal />
            <QuickKeysModal />
            <CashDrawerModal />
            <ShiftActivityModal />
            <TerminalStatusModal />
            <ManagerOverrideModal />
            <Toast />
        </div>
        </ShiftGate>
    );
}
