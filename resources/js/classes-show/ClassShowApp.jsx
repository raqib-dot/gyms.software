import React, { useCallback, useRef, useState } from 'react';
import { Activity, ArrowLeft, Pencil, Trash2 } from 'lucide-react';
import DetailsCard from './components/DetailsCard';
import MetricCards from './components/MetricCards';
import OverviewCard from './components/OverviewCard';
import QuickActionsCard from './components/QuickActionsCard';
import SessionsTable from './components/SessionsTable';
import { Modal, postJson } from './components/bits';

export default function ClassShowApp({ payload }) {
    const [toast, setToast] = useState(null);
    const toastTimer = useRef(null);

    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleteBusy, setDeleteBusy] = useState(false);
    const [deleteError, setDeleteError] = useState('');

    const notify = useCallback((message, tone = 'green') => {
        setToast({ message, tone });
        window.clearTimeout(toastTimer.current);
        toastTimer.current = window.setTimeout(() => setToast(null), 4000);
    }, []);

    if (!payload) {
        return (
            <div className="class-show">
                <section className="csd-card">
                    <div className="csd-card-body">
                        <h1 style={{ margin: 0, fontSize: 18, fontWeight: 700 }}>Class details</h1>
                        <p className="csd-page-sub">The page data could not be loaded. Refresh the page to try again.</p>
                    </div>
                </section>
            </div>
        );
    }

    const { class: details, metrics, sessions, trainers, bookingRules, visibility, recurrence, notes, permissions, urls } = payload;

    const deleteClass = async () => {
        setDeleteBusy(true);
        setDeleteError('');
        try {
            const data = await postJson(urls.destroy, null, 'DELETE');
            window.location.assign(data.redirect ?? urls.back);
        } catch (error) {
            setDeleteError(error.message);
            setDeleteBusy(false);
        }
    };

    const shareBookingLink = async () => {
        try {
            await navigator.clipboard.writeText(urls.bookingLink);
            notify('Booking link copied to clipboard.');
        } catch {
            window.prompt('Copy the booking link:', urls.bookingLink);
        }
    };

    return (
        <div className="class-show">
            <header className="csd-page-head">
                <div className="csd-page-head-main">
                    <span className="csd-class-icon" style={{ background: details.color }} aria-hidden="true">
                        <Activity size={22} />
                    </span>
                    <div style={{ minWidth: 0 }}>
                        <h1>{details.name}</h1>
                        <p className="csd-page-sub">Class type details, performance, and upcoming sessions.</p>
                    </div>
                </div>
                <div className="csd-page-head-actions">
                    <a className="csd-button" href={urls.back}>
                        <ArrowLeft size={14} aria-hidden="true" />
                        Back to Classes
                    </a>
                    {permissions.canDelete && (
                        <button type="button" className="csd-button" data-variant="danger-ghost" onClick={() => setDeleteOpen(true)}>
                            <Trash2 size={14} aria-hidden="true" />
                            Delete
                        </button>
                    )}
                    {permissions.canEdit && (
                        <a className="csd-button" data-variant="primary" href={urls.edit}>
                            <Pencil size={14} aria-hidden="true" />
                            Edit
                        </a>
                    )}
                </div>
            </header>

            <div className="csd-grid">
                <div className="csd-column">
                    <OverviewCard details={details} />
                    <MetricCards metrics={metrics} />
                    <SessionsTable sessions={sessions} urls={urls} />
                </div>
                <div className="csd-column">
                    <QuickActionsCard urls={urls} onShareBookingLink={shareBookingLink} />
                    <DetailsCard
                        trainers={trainers}
                        bookingRules={bookingRules}
                        visibility={visibility}
                        recurrence={recurrence}
                        notes={notes}
                    />
                </div>
            </div>

            {deleteOpen && permissions.canDelete && (
                <Modal
                    title="Delete Class Type"
                    subtitle="Upcoming sessions for this class type will be cancelled and removed from the timetable. This cannot be undone."
                    onClose={() => !deleteBusy && setDeleteOpen(false)}
                >
                    {deleteError && <p className="csd-form-error">{deleteError}</p>}
                    <div className="csd-modal-actions">
                        <button type="button" className="csd-button" onClick={() => setDeleteOpen(false)} disabled={deleteBusy}>
                            Go Back
                        </button>
                        <button type="button" className="csd-button" data-variant="danger" onClick={deleteClass} disabled={deleteBusy}>
                            {deleteBusy ? 'Deleting…' : 'Delete Class Type'}
                        </button>
                    </div>
                </Modal>
            )}

            {toast && (
                <div className="csd-toast" data-tone={toast.tone} role="status">
                    {toast.message}
                </div>
            )}
        </div>
    );
}
