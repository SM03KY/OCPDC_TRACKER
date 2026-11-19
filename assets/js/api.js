// API access.
//
// One place that knows how to talk to api.php: the CSRF header, the JSON body, the query string
// and the "please sign in again" redirect. Extracted from main.js so every module makes requests
// the same way instead of reaching for fetch directly.

/**
 * @param {object} options
 * @param {string} [options.base]            the router path, `api.php` by default
 * @param {() => string} options.getCsrfToken  read the current CSRF token lazily
 * @param {() => void} options.onUnauthorized  called when the session is gone
 */
export function createApiClient({ base = "api.php", getCsrfToken, onUnauthorized }) {
    return async function apiRequest(action, options = {}) {
        const { query, ...requestOptions } = options;
        const headers = { ...(options.headers || {}) };
        if (options.body) headers["Content-Type"] = "application/json";
        const token = getCsrfToken ? getCsrfToken() : "";
        if (token && options.method === "POST") headers["X-CSRF-Token"] = token;
        const queryString = query ? `&${new URLSearchParams(query).toString()}` : "";
        const response = await fetch(`${base}?action=${encodeURIComponent(action)}${queryString}`, { ...requestOptions, headers });
        const result = await response.json().catch(() => ({}));
        if (response.status === 401 || response.status === 419) {
            if (onUnauthorized) onUnauthorized();
            throw Object.assign(new Error("Please sign in again."), { status: response.status });
        }
        if (!response.ok) {
            throw Object.assign(new Error(result.error || "Request failed."), { status: response.status, current: result.current });
        }
        return result;
    };
}
