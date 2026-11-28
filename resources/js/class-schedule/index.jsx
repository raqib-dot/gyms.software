import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Clock, LayoutGrid, Plus } from 'lucide-react';

import MetricRow from './components/MetricRow';
import MonthGrid from './components/MonthGrid';
import TimeGrid from './components/TimeGrid';
import Toolbar from './components/Toolbar';
import { TodaysClasses, TopClasses, TrainerWorkload, UpcomingWaitlist } from './components/Panels';
import { countActiveFilters, useScheduleBoard } from './hooks/useScheduleBoard';
import { withQuery } from './services/scheduleApi';
import '../../css/class-schedule.css';

const readPayload = () => {
    const node = document.getElementById('class-schedule-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the class schedule payload.', error);
        return {};
    }
};

function PageHeader({ meta, routes, permissions }) {
    return (
        <header className="sch-page-head">
            <div>
                <h1>{meta?.title ?? 'Class Schedule'}</h1>
                <p>{meta?.subtitle}</p>
            </div>
            <div className="sch-page-actions">
                <a className="sch-button" href={routes.catalog}>
                    <LayoutGrid size={15} aria-hidden="true" />
                    Class catalog
                </a>
                {permissions.create && (
                    <a className="sch-button" href={routes.create_class}>
                        <Plus size={15} aria-hidden="true" />
                        Add class
                    </a>
                )}
                {permissions.manage && (
                    <a className="sch-button sch-button-primary" href={routes.create_session}>
                        <Plus size={16} aria-hidden="true" />
                        Schedule class
                    </a>
                )}
            </div>
        </header>
    );
}

function Legend({ rows = [], note }) {
    if (rows.length === 0) {
        return null;
    }

    return (
        <footer className="sch-legend">
            <ul>
                {rows.map((row) => (
                    <li key={row.id}>
                        <span className="sch-legend-swatch" style={{ background: row.color }} aria-hidden="true" />
                        {row.label}
                    </li>
                ))}
            </ul>
            <p>{note}</p>
        </footer>
    );
}

function SchedulePage({ payload }) {
    const { board, filters, isLoading, error, updateFilters, clearFilters, goToDate, setView, retry } =
        useScheduleBoard(payload);
    const [filtersOpen, setFiltersOpen] = useState(() => countActiveFilters(payload.board?.filters ?? {}) > 0);

    const routes = payload.routes ?? {};
    const permissions = payload.permissions ?? {};
    const range = board.range ?? {};
    const isMonth = range.view === 'month';
    const dayUrl = (date) => withQuery(routes.index ?? '', { view: 'day', date });

    return (
        <div className="class-schedule-react" data-loading={isLoading ? 'true' : 'false'}>
            <PageHeader meta={payload.meta} routes={routes} permissions={permissions} />

            <Toolbar
                filters={filters}
                options={payload.filterOptions ?? {}}
                range={range}
                activeFilters={countActiveFilters(filters)}
                filtersOpen={filtersOpen}
                onToggleFilters={() => setFiltersOpen((open) => !open)}
                onChange={updateFilters}
                onClear={clearFilters}
                onDate={goToDate}
                onView={setView}
            />

            {error && (
                <div className="sch-panel sch-error" role="alert">
                    <p>{error.message}</p>
                    <button type="button" className="sch-button" onClick={retry}>Try again</button>
                </div>
            )}

            <section className="sch-board">
                {isMonth
                    ? <MonthGrid days={board.days} sessions={board.sessions} dayUrl={dayUrl} />
                    : (
                        <TimeGrid
                            days={board.days}
                            timeRows={board.timeRows}
                            sessions={board.sessions}
                            createUrl={routes.create_session}
                            canCreate={permissions.manage}
                        />
                    )}

                <Legend rows={board.legend} note="Numbers show confirmed bookings out of the seats on offer." />
            </section>

            <MetricRow metrics={board.metrics} />

            <div className="sch-panels">
                <TodaysClasses today={board.todaysClasses} />
                <UpcomingWaitlist rows={board.waitlist} />
                <TopClasses rows={board.topClasses} window={range.short_label} />
                <TrainerWorkload
                    rows={board.trainerWorkload}
                    window={range.short_label}
                    trainersUrl={routes.trainers}
                />
            </div>

            <p className="sch-timezone">
                <Clock size={13} aria-hidden="true" />
                {payload.meta?.timezone_note}
            </p>
        </div>
    );
}

export const mountClassSchedule = (mountNode = document.getElementById('class-schedule-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SchedulePage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountClassSchedule());
} else {
    mountClassSchedule();
}
