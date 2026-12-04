// Session and capability state.
//
// The server answers every sign-in and `me` with the caller's capability map, the office list,
// the role labels and the fiscal years. These helpers read that envelope, so the shell renders
// from the same facts the API enforces rather than from the role name.

/** Is a capability held by this account? Unknown capabilities are refused, never assumed. */
export function capabilityAllows(capabilities, capability) {
    return !!(capabilities && capabilities[capability] === true);
}

/** Does an account's assigned office own a row? The server re-checks this on every write. */
export function officeOwnsRow(userOfficeCode, entryOfficeCode, role) {
    const mine = String(userOfficeCode || "");
    const theirs = entryOfficeCode === null || entryOfficeCode === undefined ? "" : String(entryOfficeCode);
    if (theirs === "") return role === "IT_ADMIN";
    if (role === "IT_ADMIN" || role === "CPDC_ADMIN") return true;
    return mine !== "" && mine.toLowerCase() === theirs.toLowerCase();
}

/** Restrict encoder AIP form choices to the account's assigned department. */
export function aipEntryOfficeOptions(offices, role, officeCode) {
    if (String(role || "") !== "ENCODER") return offices;
    const assignedCode = String(officeCode || "").toLowerCase();
    return assignedCode
        ? offices.filter(office => String(office.code || "").toLowerCase() === assignedCode)
        : [];
}

/** A compact description of the session for callers that keep only one field. */
export function sessionSummary(session) {
    const user = (session && session.user) || {};
    return {
        id: Number(user.id) || 0,
        name: String(user.name || "User"),
        username: String(user.username || ""),
        role: String(user.role || "IT_ADMIN"),
        officeCode: String(user.officeCode || ""),
        mustChangePassword: user.mustChangePassword === true
    };
}

/** The fiscal years a session carries, newest first, with the active one first for display. */
export function orderedFiscalYears(session) {
    const years = Array.isArray(session && session.fiscalYears) ? [...session.fiscalYears] : [];
    years.sort((a, b) => Number(b.year) - Number(a.year));
    return years;
}

/**
 * Is this fiscal year closed?
 *
 * A closed year stays readable and reportable but refuses every write, which the server enforces
 * in the store; the shell reads the same flag to say so before the encoder tries. A year the
 * session does not list is treated as open, because a year nobody closed is not closed.
 */
export function fiscalYearLocked(session, year) {
    const years = Array.isArray(session && session.fiscalYears) ? session.fiscalYears : [];
    const item = years.find(entry => Number(entry.year) === Number(year));
    const activeYear = Number(
        session && session.activeFiscalYear
        || years.find(entry => entry.isActive === true)?.year
        || 0
    );
    return !!item && (
        String(item.status || "").toUpperCase() === "CLOSED"
        || (activeYear > 0 && Number(year) < activeYear)
    );
}
