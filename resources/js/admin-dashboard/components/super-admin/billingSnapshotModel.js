const toNumber = (value) => {
    const number = Number(value);
    return Number.isFinite(number) ? number : 0;
};

const singularize = (count, singular, plural) => `${count} ${count === 1 ? singular : plural}`;

const planName = (item = {}) => {
    const rawName = item.name ?? item.plan ?? item.packageName ?? item.package;
    const name = typeof rawName === 'string' ? rawName.trim() : '';
    return name || 'Unassigned';
};

const paymentAmount = (payment = {}) => toNumber(
    payment.amount
    ?? payment.total
    ?? payment.value
    ?? payment.collected
    ?? payment.collectedAmount
    ?? 0,
);

const paymentCount = (payment = {}) => toNumber(
    payment.count
    ?? payment.transactions
    ?? payment.successfulCount
    ?? payment.paymentCount
    ?? 0,
);

export function buildBillingSnapshotModel(data = {}) {
    const rawPlans = Array.isArray(data?.planDistribution) ? data.planDistribution : [];
    const groupedPlans = rawPlans.reduce((groups, item) => {
        const name = planName(item);
        groups.set(name, (groups.get(name) ?? 0) + toNumber(item?.count ?? item?.gyms ?? 0));
        return groups;
    }, new Map());
    const planTotal = Array.from(groupedPlans.values()).reduce((sum, count) => sum + count, 0);
    const totalGyms = planTotal || toNumber(data?.totalGyms);
    const planGroups = Array.from(groupedPlans.entries()).map(([name, count]) => ({
        name,
        count,
        percentage: totalGyms > 0 ? Number(((count / totalGyms) * 100).toFixed(1)) : 0,
    }));

    const outstandingInvoices = data?.outstandingInvoices ?? {};
    const successfulPayments = data?.successfulPayments ?? {};
    const failedPayments = data?.failedPayments ?? {};
    const outstandingAmount = toNumber(outstandingInvoices.amount);
    const outstandingCount = toNumber(outstandingInvoices.count);
    const collectedAmount = paymentAmount(successfulPayments);
    const collectedCount = paymentCount(successfulPayments);
    const failedCount = toNumber(failedPayments.count);
    const hasPayments = collectedAmount > 0 || collectedCount > 0;
    const hasFailedPayments = failedCount > 0;
    const unassignedCount = planGroups
        .filter((group) => group.name.toLowerCase() === 'unassigned')
        .reduce((sum, group) => sum + group.count, 0);

    return {
        collectedAmount,
        failedCount,
        failedMeta: hasFailedPayments ? singularize(failedCount, 'failed transaction', 'failed transactions') : 'No failed transactions',
        hasBilling: Boolean(data) && (
            outstandingCount > 0
            || outstandingAmount > 0
            || hasPayments
            || hasFailedPayments
            || planGroups.length > 0
        ),
        hasFailedPayments,
        hasOutstandingInvoices: outstandingCount > 0,
        hasPayments,
        outstandingAmount,
        outstandingCount,
        outstandingCurrency: outstandingInvoices.currency || 'GBP',
        outstandingMeta: singularize(outstandingCount, 'open invoice', 'open invoices'),
        paymentMeta: hasPayments ? singularize(collectedCount, 'successful payment', 'successful payments') : 'No successful payments yet',
        planGroups,
        totalGyms,
        unassignedCount,
    };
}
