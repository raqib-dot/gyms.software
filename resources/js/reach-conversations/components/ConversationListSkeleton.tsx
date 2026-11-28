import React from 'react';

interface ConversationListSkeletonProps {
    rows?: number;
}

export function ConversationListSkeleton({
    rows = 4,
}: ConversationListSkeletonProps): JSX.Element {
    return (
        <div className="space-y-3 px-3 py-3">
            {Array.from({ length: rows }).map((_, index) => (
                <div
                    key={`conversation-skeleton-${index}`}
                    className="rounded-2xl border border-slate-200/70 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900"
                >
                    <div className="flex items-start justify-between gap-3">
                        <div className="h-4 w-28 animate-pulse rounded-full bg-slate-200 dark:bg-slate-700" />
                        <div className="h-3.5 w-12 animate-pulse rounded-full bg-slate-100 dark:bg-slate-800" />
                    </div>
                    <div className="mt-3 h-4 w-3/4 animate-pulse rounded-full bg-slate-200 dark:bg-slate-700" />
                    <div className="mt-2 h-3.5 w-full animate-pulse rounded-full bg-slate-100 dark:bg-slate-800" />
                    <div className="mt-2 h-3.5 w-5/6 animate-pulse rounded-full bg-slate-100 dark:bg-slate-800" />
                </div>
            ))}
        </div>
    );
}
