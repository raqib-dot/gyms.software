import React, { useCallback, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { CalendarDays, Users } from 'lucide-react';

import FilterBar from './components/FilterBar';
import MetricGrid from './components/MetricGrid';
import TrainerCard from './components/TrainerCard';
import TrainerDetail from './components/TrainerDetail';
import TrainerTable from './components/TrainerTable';
import { countActiveFilters, useTrainerDirectory } from './hooks/useTrainerDirectory';
import '../../css/trainers.css';

const readPayload = () => {
    const node = document.getElementById('trainers-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the trainers payload.', error);
        return {};
    }
};

function PageHeader({ meta, routes }) {
    return (
        <header className="trn-page-head">
            <div>
                <h1>{meta?.title ?? 'Trainers'}</h1>
                <p>{meta?.subtitle}</p>
            </div>
            <div className="trn-page-actions">
                <a className="trn-button" href={routes.schedule}>
                    <CalendarDays size={15} aria-hidden="true" />
                    View schedule
                </a>
                {routes.staff && (
                    <a className="trn-button trn-button-primary" href={routes.staff}>
                        <Users size={15} aria-hidden="true" />
                        Manage staff
                    </a>
                )}
            </div>
        </header>
    );
}

function EmptyState({ total, hasFilters, onClear, staffUrl }) {
    if (total === 0) {
        return (
            <div className="trn-empty">
                <p className="trn-empty-title">No trainers yet</p>
                <p>Add someone as a trainer in Settings and they will show up here.</p>
                {staffUrl && <a className="trn-button trn-button-primary" href={staffUrl}>Go to staff settings</a>}
            </div>
        );
    }

    return (
        <div className="trn-empty">
            <p className="trn-empty-title">No trainers match these filters</p>
            <p>{total === 1 ? '1 trainer is' : `${total} trainers are`} hidden by the current filters.</p>
            {hasFilters && (
                <button type="button" className="trn-button" onClick={onClear}>Clear filters</button>
            )}
        </div>
    );
}

function TrainersPage({ payload }) {
    const { board, filters, isLoading, error, updateFilters, clearFilters, setView, retry } =
        useTrainerDirectory(payload);
    const [selectedId, setSelectedId] = useState(null);

    const routes = payload.routes ?? {};
    const trainers = board.trainers ?? [];
    const activeFilters = countActiveFilters(filters);
    const selected = trainers.find((trainer) => trainer.id === selectedId) ?? null;

    const openTrainer = useCallback((trainer) => setSelectedId(trainer.id), []);
    const closeTrainer = useCallback(() => setSelectedId(null), []);

    return (
        <div className="trainers-react" data-loading={isLoading ? 'true' : 'false'}>
            <PageHeader meta={payload.meta} routes={routes} />

            <MetricGrid metrics={board.metrics} />

            <FilterBar
                filters={filters}
                options={payload.filterOptions ?? {}}
                activeFilters={activeFilters}
                onChange={updateFilters}
                onClear={clearFilters}
                onView={setView}
            />

            {error && (
                <div className="trn-panel trn-error" role="alert">
                    <p>{error.message}</p>
                    <button type="button" className="trn-button" onClick={retry}>Try again</button>
                </div>
            )}

            <p className="trn-count" aria-live="polite">
                {trainers.length === board.total
                    ? `${board.total} ${board.total === 1 ? 'trainer' : 'trainers'}`
                    : `${trainers.length} of ${board.total} trainers`}
                {board.week?.label ? ` · week of ${board.week.label}` : ''}
            </p>

            {trainers.length === 0 && (
                <EmptyState
                    total={board.total ?? 0}
                    hasFilters={activeFilters > 0}
                    onClear={clearFilters}
                    staffUrl={routes.staff}
                />
            )}

            {trainers.length > 0 && filters.view === 'list' && (
                <section className="trn-panel">
                    <TrainerTable trainers={trainers} onOpen={openTrainer} />
                </section>
            )}

            {trainers.length > 0 && filters.view !== 'list' && (
                <section className="trn-grid">
                    {trainers.map((trainer) => (
                        <TrainerCard key={trainer.id} trainer={trainer} onOpen={openTrainer} />
                    ))}
                </section>
            )}

            {selected && <TrainerDetail trainer={selected} onClose={closeTrainer} />}
        </div>
    );
}

export const mountTrainers = (mountNode = document.getElementById('trainers-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<TrainersPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountTrainers());
} else {
    mountTrainers();
}
