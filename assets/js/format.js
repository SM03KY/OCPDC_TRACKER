// Pure formatting helpers shared by the app and its Node tests.
// Kept dependency-free so `node --test` can exercise them without a browser.

export function escapeHTML(value) {
  return String(value ?? "").replace(/[&<>"']/g, (character) => ({
    "&": "&amp;",
    "<": "&lt;",
    ">": "&gt;",
    '"': "&quot;",
    "'": "&#39;"
  })[character]);
}

export function formatCurrency(val) {
  return "₱" + (parseFloat(val) || 0).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** Formats a server timestamp (ISO or "YYYY-MM-DD HH:MM:SS") for display, or — when absent. */
export function formatTimestamp(value) {
  if (!value) return "—";
  const date = new Date(String(value).replace(" ", "T"));
  if (Number.isNaN(date.getTime())) return String(value);
  return date.toLocaleString("en-PH", { dateStyle: "short", timeStyle: "short" });
}
