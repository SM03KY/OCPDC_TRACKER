// Node tests for the header's navigation catalogue.
//
// The header renders only what the catalogue offers an account, so this is where "a role sees
// exactly its own sections" is decided -- and therefore where it is checked, without a browser.
// Every case here is stated as a capability map plus a role, which is exactly what the server
// sends with the session; the map is the same one the API enforces (permissions.php).
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

import {
  NAV_GROUPS,
  headerNavigation,
  navGroupOf,
  navItem,
  navItemAllowed,
  navItemIsCurrent,
  navItemReadOnly,
  navItems,
  navLabel
} from "../../assets/js/navigation.js";

/**
 * Every capability the server's matrix declares.
 *
 * Listed once so a name a navigation item requires can be held to it, and so a role's map is
 * written as the list it holds rather than as thirty booleans that drift.
 */
const ALL_CAPABILITIES = [
  "view.ledger", "view.audit", "view.budget", "view.budget.objects", "view.ppa.budget", "view.obligations",
  "view.analytics", "view.analytics.all", "view.users", "view.approvals", "budget.augmentation.decide",
  "aip.create", "aip.edit", "aip.submit", "aip.review", "aip.delete", "aip.delete.entry",
  "aip.remarks", "aip.plan", "aip.performance", "review.comment",
  "view.reports", "fiscal.select", "fiscal.manage",
  "budget.write", "budget.delete.bulk", "obligation.write",
  "obligation.request.create", "obligation.request.decide", "obligation.request.delete",
  "approval.submit", "approval.decide",
  "import.aip", "import.budget", "import.monitoring",
  "manage.users"
];

/** The capability map a role really holds, as the matrix in permissions.php answers it. */
const grants = held => Object.fromEntries(ALL_CAPABILITIES.map(name => [name, held.includes(name)]));

const ROLE_CAPABILITIES = {
  // Accounts and the audit trail, and nothing else.
  IT_ADMIN: grants(["view.users", "manage.users", "view.audit"]),
  CPDC_ADMIN: grants([
    "view.ledger", "view.budget", "view.budget.objects", "view.ppa.budget", "view.obligations", "view.analytics",
    "view.analytics.all", "view.approvals", "aip.create", "aip.edit", "aip.submit", "aip.review",
    "aip.delete", "aip.delete.entry", "aip.remarks", "aip.plan", "review.comment", "view.reports",
    "fiscal.select", "fiscal.manage", "budget.write", "obligation.write", "obligation.request.create",
    "approval.decide", "import.aip", "import.budget", "import.monitoring",
  ]),
  BUDGET_ADMIN: grants([
    "view.ledger", "view.budget", "view.budget.objects", "view.ppa.budget", "view.obligations", "view.analytics",
    "view.analytics.all", "view.approvals", "aip.plan", "view.reports", "fiscal.select",
    "budget.write", "budget.delete.bulk", "obligation.write", "obligation.request.create",
    "budget.augmentation.decide", "approval.decide", "import.budget"
  ]),
  MONITORING: grants([
    "view.ledger", "view.audit", "view.ppa.budget", "view.obligations", "view.analytics",
    "view.analytics.all", "aip.performance", "view.reports", "fiscal.select", "import.monitoring"
  ]),
  ENCODER: grants([
    "view.ledger", "view.budget.objects", "view.obligations", "view.analytics", "view.approvals", "aip.create",
    "aip.edit", "aip.submit", "fiscal.select", "obligation.request.create", "approval.submit"
  ])
};

const sections = role => headerNavigation({ capabilities: ROLE_CAPABILITIES[role], role });
const itemsOf = group => group.items.map(item => item.id);

test("the administrator is offered accounts and the audit trail, and no program section", () => {
  const navigation = sections("IT_ADMIN");
  assert.deepEqual(navigation.map(group => group.id), ["management"]);
  assert.deepEqual(navigation.map(itemsOf), [["users", "audit"]]);
});

test("the planning administrator is offered the program it maintains", () => {
  const navigation = sections("CPDC_ADMIN");
  assert.deepEqual(navigation.map(group => group.id), ["review", "plans", "objects", "finance", "management"]);
  assert.deepEqual(navigation.map(itemsOf), [
    ["reviewInbox"],
    ["ledger", "obligation"],
    ["objectExpenditure"],
    ["budget", "approvals", "reports", "analytics"],
    ["import"]
  ]);
});

test("a section that offers an account nothing is not rendered at all", () => {
  // Audit access is limited to Monitoring and IT_ADMIN, so an encoder has no Management section.
  const encoder = sections("ENCODER");
  assert.deepEqual(encoder.map(group => group.id), ["plans", "objects", "finance"]);
  assert.deepEqual(itemsOf(encoder[0]), ["ledger", "obligation"]);
  assert.deepEqual(itemsOf(encoder[1]), ["objectExpenditure"]);
  assert.deepEqual(itemsOf(encoder[2]), ["approvals", "analytics"]);

  const registerOnly = headerNavigation({ capabilities: { "view.ledger": true }, role: "ENCODER" });
  assert.deepEqual(registerOnly.map(group => group.id), ["plans"]);
  assert.deepEqual(registerOnly.map(itemsOf), [["ledger"]]);
});

test("an item is offered only to the capability that unlocks it", () => {
  const encoder = sections("ENCODER");
  assert.deepEqual(encoder.map(group => group.id), ["plans", "objects", "finance"]);
  assert.deepEqual(itemsOf(encoder[0]), ["ledger", "obligation"]);
  assert.deepEqual(itemsOf(encoder[1]), ["objectExpenditure"]);
  assert.deepEqual(itemsOf(encoder[2]), ["approvals", "analytics"]);
});

test("a role reaches a view its capabilities do not name", () => {
  // MONITOR holds no view.budget, yet the monitoring dashboard is its landing view: the item
  // declares the role as an alternative, and its label follows the role.
  const monitor = sections("MONITORING");
  const finance = monitor.find(group => group.id === "finance");
  assert.deepEqual(itemsOf(finance), ["budget", "reports", "analytics"]);
  // Monitoring holds import.monitoring, which is one of the ways the Import item opens.
  assert.deepEqual(itemsOf(monitor.find(group => group.id === "management")), ["import", "audit"]);
  const budget = navItem("budget");
  assert.equal(navLabel(budget, "MONITORING"), "Monitoring Dashboard");
  assert.equal(navLabel(budget, "IT_ADMIN"), "Budget Dashboard");
  assert.equal(navItem("obligation").alternateLabels, undefined);
  assert.equal(navItem("objectExpenditure").label, "Object of Expenditure");
  assert.equal(navGroupOf("objectExpenditure").id, "objects");
  assert.ok(sections("ENCODER").find(group => group.id === "plans").items.some(item => item.id === "obligation"));
});

test("the approver is offered the budget it maintains and the queue it decides", () => {
  const approver = sections("BUDGET_ADMIN");
  const finance = approver.find(group => group.id === "finance");
  assert.deepEqual(itemsOf(finance), ["budget", "approvals", "reports", "analytics"]);
  assert.deepEqual(approver.map(group => group.id), ["budgetInbox", "plans", "objects", "finance", "management"]);
  assert.deepEqual(itemsOf(approver[0]), ["budgetInbox"]);
  assert.deepEqual(itemsOf(approver[4]), ["import"]);
  assert.equal(approver.find(group => group.id === "plans").direct, true);
  assert.equal(approver.find(group => group.id === "objects").direct, true);
});

test("direct program links are shown to program administrators and Encoders", () => {
  const cpdc = sections("CPDC_ADMIN");
  assert.equal(cpdc.find(group => group.id === "plans").direct, true);
  assert.equal(cpdc.find(group => group.id === "objects").direct, true);

  const encoder = sections("ENCODER");
  assert.equal(encoder.find(group => group.id === "plans").direct, true);
  assert.equal(encoder.find(group => group.id === "objects").direct, true);
});

test("the Budget Inbox is only offered to Budget Admin", () => {
  assert.ok(sections("BUDGET_ADMIN").some(group => itemsOf(group).includes("budgetInbox")));
  for (const role of ["CPDC_ADMIN", "ENCODER", "IT_ADMIN", "MONITORING"]) {
    assert.ok(!sections(role).some(group => itemsOf(group).includes("budgetInbox")));
  }
});

test("CPDC receives the review inbox and ObR request list", () => {
  const cpdc = sections("CPDC_ADMIN");
  assert.ok(cpdc.find(group => group.id === "review").items.some(item => item.id === "reviewInbox"));
  assert.ok(cpdc.find(group => group.id === "finance").items.some(item => item.id === "approvals"));
});

test("the Workspace entry and dashboard are removed", () => {
  assert.equal(navItem("myWork"), null);
  const html = readFileSync(join(ROOT, "app.html"), "utf8");
  assert.doesNotMatch(html, /Workspace|workspaceActions|myWorkView/);
});

test("an account holding nothing is offered nothing", () => {
  assert.deepEqual(headerNavigation({ capabilities: {}, role: "" }), []);
  assert.deepEqual(headerNavigation(), []);
});

test("every item is labelled, grouped once, and either switches a view or opens a dialog", () => {
  // `view` is what the header marks as the section on screen; an item without one opens a dialog
  // and never marks the header as being "in" it. A view must be one the shell really switches.
  const views = ["review", "budgetInbox", "ledger", "obligation", "objectExpenditure", "role", "reports", "analytics"];
  for (const item of navItems()) {
    assert.ok(item.label, item.id + " has no label");
    assert.ok(item.icon, item.id + " has no icon");
    assert.ok(item.description, item.id + " cannot explain itself to a reader");
    if (item.view !== undefined) assert.ok(views.includes(item.view), item.id + " names an unknown view: " + item.view);
    assert.equal(navGroupOf(item.id) !== null, true, item.id + " belongs to no section");
  }
  assert.equal(navItem("ledger").label, "Annual Investment Program");
  assert.equal(navItem("obligation").label, "Obligation Request");
  const ids = navItems().map(item => item.id);
  assert.equal(new Set(ids).size, ids.length, "two items share an id");
  assert.equal(new Set(navItems().map(item => item.label)).size, ids.length, "two items share a label");
  assert.deepEqual(navGroupOf("ledger").id, "plans");
  assert.equal(navGroupOf("nothingByThatName"), null);
});

test("a declared capability is required in the form the matrix uses", () => {
  // A typo here would silently lock an item away from every role, so the names are held to the
  // shape the server's matrix uses and to the ones these roles really hold.
  const known = new Set(ALL_CAPABILITIES);
  for (const item of navItems()) {
    for (const capability of [...(item.allOf || []), ...(item.anyOf || [])]) {
      assert.ok(known.has(capability), item.id + " names an unknown capability: " + capability);
    }
  }
  assert.ok(navItemAllowed(navItem("users"), { "manage.users": true }, "IT_ADMIN"), "a held capability must open its item");
  assert.ok(!navItemAllowed(navItem("users"), { "manage.users": "yes" }, "IT_ADMIN"), "only a true capability counts");
});

test("a register the account cannot write says so instead of hiding", () => {
  const obligation = navItem("obligation");
  assert.equal(navItemReadOnly(obligation, ROLE_CAPABILITIES.BUDGET_ADMIN), false);
  assert.equal(navItemReadOnly(obligation, ROLE_CAPABILITIES.MONITORING), true);
  assert.equal(navItemReadOnly(navItem("ledger"), ROLE_CAPABILITIES.MONITORING), false, "an item with no write capability is never read-only");
});

test("only a view marks itself as the section on screen", () => {
  assert.equal(navItemIsCurrent(navItem("ledger"), "ledger"), true);
  assert.equal(navItemIsCurrent(navItem("ledger"), "reports"), false);
  // A dialog item has no view, so walking through modals never marks the header as being there.
  assert.equal(navItemIsCurrent(navItem("users"), "ledger"), false);
  assert.equal(navItemIsCurrent(null, "ledger"), false);
});

test("an item declared in the catalogue is one the markup carries a control for", () => {
  // The catalogue names the item; app.html carries the control, its id and its dispatcher wiring
  // (`data-nav-item`). One without the other is a section that cannot be opened, or a button that
  // renders nowhere -- so the two lists are held equal here, and the wiring itself is checked in
  // tests/js/action-wiring.test.mjs against the markup.
  const html = readFileSync(join(ROOT, "app.html"), "utf8");
  const declared = [...html.matchAll(/data-nav-item="([A-Za-z]+)"/g)].map(match => match[1]);
  assert.deepEqual([...declared].sort(), navItems().map(item => item.id).sort());
  assert.equal(new Set(declared).size, declared.length, "two controls claim the same nav item");
  assert.equal(NAV_GROUPS.length, 5);
});
