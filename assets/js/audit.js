// Pure audit-log filtering logic so date/time and text matching can be tested without a browser.
export function filterAuditLogs(logs, { from = "", to = "", action = "", query = "" } = {}) {
    const start = from ? new Date(from).getTime() : null;
    const end = to ? new Date(to).getTime() + 60_000 : null;
    const needle = query.trim().toLocaleLowerCase();

    return logs.filter(log => {
        const timestamp = new Date(String(log.timestamp || "").replace(" ", "T")).getTime();
        if (start !== null && (!Number.isFinite(timestamp) || timestamp < start)) return false;
        if (end !== null && (!Number.isFinite(timestamp) || timestamp >= end)) return false;
        if (action && log.action !== action) return false;
        if (needle) {
            const searchable = [log.timestamp, log.user, log.role, log.action, log.refCode, log.details]
                .map(value => String(value ?? ""))
                .join(" ")
                .toLocaleLowerCase();
            if (!searchable.includes(needle)) return false;
        }
        return true;
    });
}
