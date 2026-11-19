import test from "node:test";
import assert from "node:assert/strict";

import { filterAuditLogs } from "../../assets/js/audit.js";

const logs = [
    { timestamp: "2026-10-19 08:15:00", user: "Alice", role: "ADMIN", action: "LOGIN", refCode: "A-1", details: "Signed in" },
    { timestamp: "2026-10-19 08:15:45", user: "Bob", role: "AUDITOR", action: "EXPORT_CSV", refCode: "A-2", details: "Exported report" },
    { timestamp: "2026-10-20 09:00:00", user: "Alice", role: "ADMIN", action: "LOGOUT", refCode: "A-1", details: "Signed out" },
];

test("filters audit logs by inclusive date and time range", () => {
    assert.deepEqual(
        filterAuditLogs(logs, { from: "2026-10-19T08:15", to: "2026-10-19T08:15" }),
        logs.slice(0, 2)
    );
});

test("filters audit logs by action and text across user, role, reference and details", () => {
    assert.deepEqual(filterAuditLogs(logs, { action: "EXPORT_CSV", query: "auditor" }), [logs[1]]);
    assert.deepEqual(filterAuditLogs(logs, { query: "a-1" }), [logs[0], logs[2]]);
    assert.deepEqual(filterAuditLogs(logs, { query: "report" }), [logs[1]]);
});

test("returns all logs when filters are empty", () => {
    assert.deepEqual(filterAuditLogs(logs), logs);
});
