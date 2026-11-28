import React, { useCallback, useRef, useState } from 'react';
import { ArrowLeft, Calendar, CircleSlash, Clock, Pencil, Trash2 } from 'lucide-react';
import BookingsTable from './components/BookingsTable';
import EditSessionModal from './components/EditSessionModal';
import InsightsCard from './components/InsightsCard';
import OccupancyCard from './components/OccupancyCard';
import OverviewCard from './components/OverviewCard';
import { SubscribersCard, WaitlistCard } from './components/PeopleCards';
import SessionActionsCard from './components/SessionActionsCard';
import StatsStrip from './components/StatsStrip';
import { Badge, Modal, postJson } from './components/bits';

export default function ScheduleShowApp({ initialPayload }) {
    const [data, setData] = useState(initialPayload);
    const [busy, setBusy] = useState(false);
    const [toast, setToast] = useState(null);
    const toastTimer = useRef(null);
    const actionsCardRef = useRef(null);

    const [editOpen, setEditOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleteScope, setDeleteScope] = useState('single');
    const [deleteError, setDeleteError] = useState('');

    // The unpaid drop-in staff are recording a payment for, and how it was paid.
    const [dropInBooking, setDropInBooking] = useState(null);
    const [dropInMethod, setDropInMethod] = useState('cash');
    const [dropInError, setDropInError] = useState('');

    const notify = useCallback((message, tone = 'green') => {
        setToast({ message, tone });
        window.clearTimeout(toastTimer.current);
        toastTimer.current = window.setTimeout(() => setToast(null), 4000);
    }, []);

    if (!data) {
        return (
            <div className="schedule-show">
                <section className="ssd-card">
                    <div className="ssd-card-body">
                        <h1 style={{ margin: 0, fontSize: 18, fontWeight: 700 }}>Session details</h1>
                        <p className="ssd-empty-note">The page data could not be loaded. Refresh the page to try again.</p>
                    </div>
                </section>
            </div>
        );
    }

    const { session, trainer, isSubstitute, location, stats, bookings, series, permissions, editOptions, urls } = data;

    /** Fire a staff action; endpoints answer with a fresh page payload. */
    const runAction = async (url, body = null, method = 'POST') => {
        setBusy(true);
        try {
            const result = await postJson(url, body, method);
            if (result.payload) {
                setData(result.payload);
            }
            notify(result.message ?? 'Done.');
            return result;
        } catch (error) {
            notify(error.message, 'red');
            throw error;
        } finally {
            setBusy(false);
        }
    };

    const deleteSession = async () => {
        setBusy(true);
        setDeleteError('');
        try {
            const result = await postJson(
                urls.destroy,
                deleteScope === 'future' ? { scope: 'future' } : null,
                'DELETE',
            );
            window.location.assign(result.redirect ?? urls.back);
        } catch (error) {
            setDeleteError(error.message);
            setBusy(false);
        }
    };

    const openDropIn = (booking) => {
        setDropInBooking(booking);
        setDropInMethod('cash');
        setDropInError('');
    };

    const recordDropIn = async () => {
        setDropInError('');
        try {
            await runAction(dropInBooking.urls.dropInPaid, { payment_method: dropInMethod });
            setDropInBooking(null);
        } catch (error) {
            setDropInError(error.message);
        }
    };

    const openDelete = (scope) => {
        setDeleteScope(scope);
        setDeleteError('');
        setDeleteOpen(true);
    };

    const focusCancelForm = () => {
        actionsCardRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        window.setTimeout(() => document.getElementById('ssd-cancel-reason')?.focus({ preventScroll: true }), 350);
    };

    const canManage = permissions.canManage;
    const isCancelled = session.status === 'cancelled';

    return (
        <div className="schedule-show">
            <nav aria-label="Breadcrumb">
                <ol className="ssd-breadcrumb">
                    <li><a href={urls.classes}>Classes</a></li>
                    <li className="ssd-crumb-sep" aria-hidden="true">/</li>
                    <li><a href={urls.schedule}>Schedule</a></li>
                    <li className="ssd-crumb-sep" aria-hidden="true">/</li>
                    <li aria-current="page">{session.name}</li>
                </ol>
            </nav>

            <header className="ssd-page-head">
                <div className="ssd-page-head-main">
                    <div className="ssd-title-row">
                        <h1>{session.name}</h1>
                        <Badge tone={session.statusTone} dot>{session.statusLabel}</Badge>
                    </div>
                    <div className="ssd-meta-row">
                        <span className="ssd-meta-item">
                            <Calendar size={14} aria-hidden="true" />
                            {session.dateLabel}
                        </span>
                        <span className="ssd-meta-item">
                            <Clock size={14} aria-hidden="true" />
                            {session.timeLabel}
                            <span className="ssd-meta-soft">({session.durationLabel})</span>
                        </span>
                    </div>
                </div>
                <div className="ssd-page-head-actions">
                    <a className="ssd-button" href={urls.back}>
                        <ArrowLeft size={14} aria-hidden="true" />
                        Back to schedule
                    </a>
                    {canManage && !isCancelled && (
                        <>
                            <button type="button" className="ssd-button" onClick={() => setEditOpen(true)}>
                                <Pencil size={14} aria-hidden="true" />
                                Edit session
                            </button>
                            <button type="button" className="ssd-button" data-variant="danger-ghost" onClick={focusCancelForm}>
                                <CircleSlash size={14} aria-hidden="true" />
                                Cancel session
                            </button>
                        </>
                    )}
                    {canManage && (
                        <button type="button" className="ssd-button" data-variant="danger" onClick={() => openDelete('single')}>
                            <Trash2 size={14} aria-hidden="true" />
                            Delete session
                        </button>
                    )}
                </div>
            </header>

            <StatsStrip trainer={trainer} isSubstitute={isSubstitute} location={location} stats={stats} urls={urls} />

            <div className="ssd-grid">
                <div className="ssd-column">
                    <div className="ssd-main-pair">
                        <OverviewCard session={session} stats={stats} />
                        <InsightsCard stats={stats} />
                    </div>
                    <BookingsTable
                        bookings={bookings}
                        canManage={canManage}
                        busy={busy}
                        onAction={(url) => runAction(url).catch(() => {})}
                        onRecordDropIn={openDropIn}
                    />
                </div>
                <div className="ssd-column">
                    {canManage && (
                        <SessionActionsCard
                            ref={actionsCardRef}
                            session={session}
                            stats={stats}
                            series={series}
                            urls={urls}
                            busy={busy}
                            onCancelSession={(body) => runAction(urls.cancel, body).catch(() => {})}
                            onDeleteFuture={() => openDelete('future')}
                            onEdit={() => setEditOpen(true)}
                        />
                    )}
                    <SubscribersCard bookings={bookings} />
                    <WaitlistCard bookings={bookings} />
                    <OccupancyCard stats={stats} />
                </div>
            </div>

            {editOpen && canManage && (
                <EditSessionModal
                    editOptions={editOptions}
                    onSubmit={(body) => runAction(urls.update, body, 'PUT')}
                    onClose={() => setEditOpen(false)}
                />
            )}

            {deleteOpen && canManage && (
                <Modal
                    title={deleteScope === 'future' ? `Delete this + future sessions (${series.futureCount})` : 'Delete this session?'}
                    subtitle={deleteScope === 'future'
                        ? (series.keptPastCount > 0
                            ? 'This session and the sessions still to come in the same recurring series will be removed from the timetable, and their bookings cancelled. Later sessions that have already taken place are kept. Members who booked or are on the waitlist will be told. This cannot be undone.'
                            : 'This session and every later one in the same recurring series will be removed from the timetable, and their bookings cancelled. Members who booked or are on the waitlist will be told. This cannot be undone.')
                        : 'All bookings will be cancelled and the session removed from the timetable. Members who booked or are on the waitlist will be told. This cannot be undone.'}
                    onClose={() => !busy && setDeleteOpen(false)}
                >
                    {deleteError && <p className="ssd-form-error">{deleteError}</p>}
                    <div className="ssd-modal-actions">
                        <button type="button" className="ssd-button" disabled={busy} onClick={() => setDeleteOpen(false)}>
                            Go back
                        </button>
                        <button type="button" className="ssd-button" data-variant="danger" disabled={busy} onClick={deleteSession}>
                            {busy ? 'Deleting…' : (deleteScope === 'future' ? `Delete ${series.futureCount} sessions` : 'Delete session')}
                        </button>
                    </div>
                </Modal>
            )}

            {dropInBooking && canManage && (
                <Modal
                    title="Record drop-in payment"
                    subtitle={`Only do this once you have taken ${dropInBooking.dropInPriceLabel ?? 'the drop-in price'} from ${dropInBooking.member?.name ?? 'the member'}. It records the drop-in sale for this class.`}
                    onClose={() => !busy && setDropInBooking(null)}
                >
                    <div className="ssd-field">
                        <label htmlFor="ssd-drop-in-method">How did they pay?</label>
                        <select
                            id="ssd-drop-in-method"
                            className="ssd-select"
                            value={dropInMethod}
                            onChange={(event) => setDropInMethod(event.target.value)}
                        >
                            <option value="cash">Cash</option>
                            <option value="card">Card</option>
                        </select>
                    </div>
                    {dropInError && <p className="ssd-form-error">{dropInError}</p>}
                    <div className="ssd-modal-actions">
                        <button type="button" className="ssd-button" disabled={busy} onClick={() => setDropInBooking(null)}>
                            Go back
                        </button>
                        <button type="button" className="ssd-button" data-variant="primary" disabled={busy} onClick={recordDropIn}>
                            {busy ? 'Saving…' : (dropInBooking.dropInPriceLabel ? `Record ${dropInBooking.dropInPriceLabel} payment` : 'Record payment')}
                        </button>
                    </div>
                </Modal>
            )}

            {toast && (
                <div className="ssd-toast" data-tone={toast.tone} role="status">
                    {toast.message}
                </div>
            )}
        </div>
    );
}
