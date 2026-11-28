import React from 'react';
import { Clock, FolderOpen, Mail, PenLine, Send } from 'lucide-react';

const ICONS = {
    total: Mail,
    in_use: Send,
    categories: FolderOpen,
    custom: PenLine,
    updated: Clock,
};

export default function MetricGrid({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="tpl-metric-grid" aria-label="Template overview">
            {metrics.map((metric) => {
                const Icon = ICONS[metric.key] ?? Mail;

                return (
                    <article className="tpl-metric" data-metric={metric.key} key={metric.key}>
                        <span className="tpl-metric-icon" aria-hidden="true"><Icon size={17} /></span>
                        <div className="tpl-metric-body">
                            <span className="tpl-metric-label">{metric.label}</span>
                            <span className="tpl-metric-value">{metric.value}</span>
                            <span className="tpl-metric-foot">{metric.foot}</span>
                        </div>
                    </article>
                );
            })}
        </section>
    );
}
