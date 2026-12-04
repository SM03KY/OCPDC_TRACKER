// The application header's navigation, as data.
//
// The header used to be a dozen buttons that each carried their own `classList.toggle("hidden", ...)`
// in `updateRoleUI()`: every new role or capability meant another line there, the badges competed
// with each other, and on a narrow window the row wrapped into three. This module replaces that
// with one catalogue. Which section an item belongs to, what it is called, what icon it carries and
// the capability that unlocks it are declared here once, and the shell assembles the menus from the
// items the account may open -- so a role that is not permitted an item never sees it, a section
// with nothing left never appears, and no code in the shell mentions a role name.
//
// The controls themselves live in app.html (`#navControls`, one button per item, addressed by its
// `data-nav-item` id). The markup keeps the `data-action` wiring where the CSP-safe dispatcher
// convention and the static wiring check expect to find it; this module decides only whether the
// item is shown, which menu it lands in and how it is labelled.
//
// Deliberately dependency-free and pure: it answers "which sections does this account get?" from
// the capability map and role alone, which is what makes it testable without a browser (see
// tests/js/navigation.test.mjs). Hiding a control is presentation only -- every request is
// re-checked server-side, so an item wrongly shown would still be refused.

import { capabilityAllows } from "./session.js";

/**
 * The sections, in the order they appear in the center of the header.
 *
 * An item either switches a dashboard `view` (and is therefore the one the header marks as the
 * current section) or opens a dialog, in which case it declares no view: opening a dialog is not
 * being in a section, so the header never marks itself as "there".
 */
export const NAV_GROUPS = [
    {
        id: "review",
        label: "Review Inbox",
        icon: "fa-solid fa-inbox",
        direct: true,
        items: [
            {
                id: "reviewInbox",
                label: "Review Inbox",
                icon: "fa-solid fa-inbox",
                description: "Submissions waiting for a decision",
                view: "review",
                anyOf: ["aip.review", "review.comment"]
            }
        ]
    },
    {
        id: "budgetInbox",
        label: "Budget Inbox",
        icon: "fa-solid fa-inbox",
        direct: true,
        items: [
            {
                id: "budgetInbox",
                label: "Budget Inbox",
                icon: "fa-solid fa-inbox",
                description: "Budget work items requiring attention",
                view: "budgetInbox",
                allOf: ["budget.augmentation.decide"]
            }
        ]
    },
    {
        id: "plans",
        label: "Plans & Registers",
        icon: "fa-solid fa-folder-tree",
        directRoles: ["BUDGET_ADMIN", "ENCODER", "CPDC_ADMIN"],
        items: [
            {
                id: "ledger",
                label: "Annual Investment Program",
                icon: "fa-solid fa-table-list",
                description: "The city's Annual Investment Program",
                view: "ledger",
                allOf: ["view.ledger"]
            }
        ]
    },
    {
        id: "objects",
        label: "Expenditure Objects",
        icon: "fa-solid fa-list-check",
        directRoles: ["BUDGET_ADMIN", "ENCODER", "CPDC_ADMIN"],
        items: [
            {
                id: "objectExpenditure",
                label: "Object of Expenditure",
                icon: "fa-solid fa-list-check",
                description: "AIP-linked expenditure objects by fund category",
                view: "objectExpenditure",
                allOf: ["view.budget.objects"]
            }
        ]
    },
    {
        id: "finance",
        label: "Finance & Reports",
        icon: "fa-solid fa-chart-pie",
        items: [
            {
                id: "budget",
                label: "Budget Dashboard",
                icon: "fa-solid fa-chart-line",
                description: "Office budget entries and what they are linked to",
                view: "role",
                allOf: ["view.budget"]
            },
            {
                id: "reports",
                label: "Reports",
                icon: "fa-solid fa-file-lines",
                description: "The register, rendered to print or export",
                view: "reports",
                allOf: ["view.reports"]
            },
            {
                id: "analytics",
                label: "Analytics",
                icon: "fa-solid fa-triangle-exclamation",
                description: "Exceptions in the program",
                view: "analytics",
                allOf: ["view.analytics"]
            }
        ]
    },
    {
        id: "management",
        label: "Management",
        icon: "fa-solid fa-sliders",
        items: [
            {
                id: "users",
                label: "Users",
                icon: "fa-solid fa-users-gear",
                description: "Accounts, roles and office assignment",
                allOf: ["manage.users"]
            },
            {
                id: "import",
                label: "Import",
                icon: "fa-solid fa-file-import",
                description: "Import AIP, budget, or monitoring data",
                anyOf: ["import.aip", "import.budget", "import.monitoring"]
            },
            {
                id: "audit",
                label: "Audit Trail",
                icon: "fa-solid fa-list-check",
                description: "Every recorded action, newest first",
                allOf: ["view.audit"]
            }
        ]
    }
];

/**
 * Is one item offered to this account?
 *
 * Every capability in `allOf` has to be held; when `anyOf` is present at least one of them has to
 * be held; and a role listed in `roles` is offered the item whatever its capabilities say, which is
 * how the monitoring officer reaches a dashboard no capability of theirs names.
 */
export function navItemAllowed(item, capabilities, role) {
    const required = Array.isArray(item.allOf) ? item.allOf : [];
    const anyOf = Array.isArray(item.anyOf) ? item.anyOf : [];
    const roles = Array.isArray(item.roles) ? item.roles : [];
    if (required.every(capability => capabilityAllows(capabilities, capability))
        && (anyOf.length === 0 || anyOf.some(capability => capabilityAllows(capabilities, capability)))) {
        return true;
    }
    return roles.includes(String(role || ""));
}

/**
 * The sections this account sees, each holding only the items it may open.
 *
 * A section none of whose items survive the filter is dropped rather than rendered empty: an
 * empty "Management" menu for an account that administers nothing is exactly the noise the header
 * was rebuilt to remove.
 */
export function headerNavigation({ capabilities = {}, role = "" } = {}) {
    return NAV_GROUPS
        .map(group => ({
            ...group,
            direct: !!group.direct || (Array.isArray(group.directRoles) && group.directRoles.includes(String(role || ""))),
            items: group.items.filter(item => navItemAllowed(item, capabilities, role))
        }))
        .filter(group => group.items.length > 0);
}

/** Every item the catalogue declares, in order, whatever the account may see. */
export function navItems() {
    return NAV_GROUPS.flatMap(group => group.items);
}

/** One item by its id, or null. */
export function navItem(itemId) {
    return navItems().find(item => item.id === itemId) || null;
}

/** The section an item belongs to, or null. */
export function navGroupOf(itemId) {
    return NAV_GROUPS.find(group => group.items.some(item => item.id === itemId)) || null;
}

/** The label an item shows, which is the role's alternate wording when it declares one. */
export function navLabel(item, role) {
    const alternate = (item && item.alternateLabels) || {};
    return String(alternate[String(role || "")] || (item && item.label) || "");
}

/**
 * Is this item read-only for the account -- shown, but unable to change anything?
 *
 * The register an account may read but not write says so in its menu entry, rather than the item
 * being hidden (the data is the point) or a save being refused later without warning.
 */
export function navItemReadOnly(item, capabilities) {
    return !!item && !!item.writeCapability && !capabilityAllows(capabilities, item.writeCapability);
}

/** Is this item the section currently on screen? A dialog item has no view, so it never is. */
export function navItemIsCurrent(item, view) {
    return !!item && !!item.view && item.view === view;
}
