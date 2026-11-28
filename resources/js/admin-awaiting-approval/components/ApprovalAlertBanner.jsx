import React from 'react';
import { AlertCircle } from 'lucide-react';

export default function ApprovalAlertBanner({ manualCount = 0, onReviewNow }) {
    if (Number(manualCount) <= 0) {
        return null;
    }

    return (
        <section className="aap-urgent-notice" aria-label="Manual approval warning">
            <span>
                <AlertCircle size={22} aria-hidden="true" />
            </span>
            <div>
                <strong>Urgent: Manual approvals required</strong>
                <p>Gym owners who haven&apos;t completed package selection require Manual Approval before they can access their gym.</p>
            </div>
            <button type="button" onClick={onReviewNow}>Review Now</button>
        </section>
    );
}
