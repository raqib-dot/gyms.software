import React from 'react';
import { createRoot } from 'react-dom/client';
import { CalendarDays, Plus } from 'lucide-react';

import ClassTypesTable from './components/ClassTypesTable';
import FilterBar from './components/FilterBar';
import MetricGrid from './components/MetricGrid';
import SessionsTable from './components/SessionsTable';
import WeekCalendar from './components/WeekCalendar';
import { LegendPanel, TopClassesPanel, UtilisationPanel, WaitlistPanel } from './components/InsightPanels';
import { countActiveFilters, useClassBoard } from './hooks/useClassBoard';
import '../../css/classes.css';

const readPayload = () => {
    const node = document.getElementById('classes-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the classes payload.', error);
        return {};
    }
};

function PageHeader({ meta, routes, permissions }) {
    return (
        <header className="cls-page-head">
            <div>
                <h1>{meta?.title ?? 'Classes'}</h1>
                <p>{meta?.subtitle}</p>
            </div>
            <div className="cls-page-actions">
                <a className="cls-button cls-button-secondary" href={routes.schedule}>
                    <CalendarDays size={15} aria-hidden="true" />
                    View schedule
                </a>
                {permissions.create && (
                    <a className="cls-button cls-button-primary" href={routes.create}>
                        <Plus size={16} aria-hidden="true" />
                        Create class
                    </a>
                )}
            </div>
        </header>
    );
}

function ClassesPage({ payload }) {
    const { board, filters, isLoading, error, updateFilters, clearFilters, goToWeek, setView, setTableMode, retry } =
        useClassBoard(payload);

    const routes = payload.routes ?? {};
    const permissions = payload.permissions ?? {};
    const canCreateSession = permissions.manage;

    return (
        <div className="classes-react" data-loading={isLoading ? 'true' : 'false'}>
            <PageHeader meta={payload.meta} routes={routes} permissions={permissions} />

            <MetricGrid metrics={board.metrics} />

            <FilterBar
                filters={filters}
                options={payload.filterOptions ?? {}}
                week={board.week}
                activeFilters={countActiveFilters(filters)}
                onChange={updateFilters}
                onClear={clearFilters}
                onWeek={goToWeek}
                onView={setView}
            />

            {error && (
                <div className="cls-panel cls-error" role="alert">
                    <p>{error.message}</p>
                    <button type="button" className="cls-button cls-button-secondary" onClick={retry}>
                        Try again
                    </button>
                </div>
            )}

            <section className="cls-panel cls-board">
                {filters.view === 'table' && (
                    <div className="cls-table-modes" role="group" aria-label="Table contents">
                        <button
                            type="button"
                            data-active={filters.table !== 'types'}
                            onClick={() => setTableMode('sessions')}
                        >
                            Sessions this week
                        </button>
                        <button
                            type="button"
                            data-active={filters.table === 'types'}
                            onClick={() => setTableMode('types')}
                        >
                            Class types
                        </button>
                    </div>
                )}

                {filters.view === 'calendar' && (
                    <WeekCalendar
                        days={board.days}
                        timeRows={board.timeRows}
                        sessions={board.sessions}
                        createUrl={routes.create_session}
                        canCreate={canCreateSession}
                    />
                )}

                {filters.view === 'table' && filters.table === 'types' && (
                    <ClassTypesTable
                        types={board.classTypes}
                        permissions={permissions}
                        csrf={payload.csrf}
                        createUrl={routes.create}
                    />
                )}

                {filters.view === 'table' && filters.table !== 'types' && (
                    <SessionsTable
                        sessions={board.sessions}
                        createUrl={routes.create_session}
                        canCreate={canCreateSession}
                    />
                )}
            </section>

            <div className="cls-insights">
                <WaitlistPanel rows={board.waitlist} scheduleUrl={routes.schedule} />
                <TopClassesPanel rows={board.topClasses} weekLabel={board.week?.label} />
                <UtilisationPanel utilisation={board.utilisation} />
                <LegendPanel rows={board.legend} />
            </div>
        </div>
    );
}

export const mountClasses = (mountNode = document.getElementById('classes-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ClassesPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountClasses());
} else {
    mountClasses();
}
