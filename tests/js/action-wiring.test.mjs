// The dispatcher's calling convention, checked against the real markup.
//
// The CSP forbids inline handlers, so every control in the shell carries `data-action` (click),
// `data-change` (change), `data-input` (input) or `data-submit` (submit) and is routed through
// `dispatchAction()` in main.js. That function calls the handler by a fixed rule:
//
//   data-arg-from="x"   ->  handler(element.dataset.x, element, event)
//   data-arg="v"        ->  handler(parseActionArg(v), element, event)
//   a submit            ->  handler(event, element)
//   anything else       ->  handler(element, event)
//
// The first argument is therefore a *value* on a data-arg / data-arg-from site, the *event* on a
// submit, and the *element* everywhere else -- and the element is always the second argument. A
// handler has to declare the parameter it actually means and be wired the way that parameter
// implies: `changeFiscalYear(element)` belongs on a bare data-change, `setDashboardView(view)`
// belongs on data-arg. Wired the other way round, the handler is handed the wrong thing (an
// element where it reads an id, an id where it reads an element) and the control quietly does
// nothing, or something subtly wrong, instead of failing.
//
// This runs over app.html and the markup main.js builds its rows from, so a mix-up is caught
// here rather than in the browser. It also fails when a new parameter name has not been
// classified, which keeps the convention deliberate rather than assumed.

import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const HTML_FILE = "app.html";
const SCRIPT_FILE = "assets/js/main.js";
const HTML = readFileSync(join(ROOT, HTML_FILE), "utf8");
const SCRIPT = readFileSync(join(ROOT, SCRIPT_FILE), "utf8");
// Budget rows, report cards and the other table bodies are built in their own modules, so a hook
// wired there is just as real as one written into the shell.
const MODULES = readdirSync(join(ROOT, "assets", "js"))
    .filter(name => name.endsWith(".js") && name !== "main.js")
    .map(name => ["assets/js/" + name, readFileSync(join(ROOT, "assets", "js", name), "utf8")]);

/** The hook attributes the dispatcher listens for, and the event each one rides on. */
const HOOKS = { action: "click", change: "change", input: "input", submit: "submit" };

/** Parameter names that mean "the control that fired", "the event", and "a value from markup". */
const ELEMENT_PARAMETERS = ["element", "el", "node", "target", "button", "card", "row", "wrap", "container", "select", "field", "form", "checkbox", "modal"];
const EVENT_PARAMETERS = ["event", "e", "ev", "evt", "domevent"];
const VALUE_PARAMETERS = ["id", "identifier", "entryid", "budgetid", "aipentryid", "userid", "value", "type", "view", "direction", "force", "page", "action", "name", "code", "year", "status", "payload", "index", "amount", "key", "text", "message", "query", "kind", "decision", "menu", "mode", "tab", "format"];

/** Without a default value, so `entryId = ""` classifies as `entryId`. */
const parameterName = parameter => parameter.split("=")[0].trim().replace(/^\.\.\./, "").toLowerCase();

/** Classifies a declared parameter by name, or explains that the name must be added here. */
function parameterKind(parameter) {
    const name = parameterName(parameter);
    if (ELEMENT_PARAMETERS.includes(name)) return "element";
    if (EVENT_PARAMETERS.includes(name)) return "event";
    if (VALUE_PARAMETERS.includes(name)) return "value";
    return null;
}

/** Every handler the dispatcher may call: the keys of the AIP_ACTIONS map. */
function handlerNames() {
    const block = SCRIPT.match(/const AIP_ACTIONS = \{([\s\S]*?)\n {8}\};/);
    assert.ok(block, "the AIP_ACTIONS map is where the dispatcher finds handlers");
    const names = block[1].split(",").map(entry => entry.trim()).filter(entry => /^[A-Za-z_$][\w$]*$/.test(entry));
    assert.ok(names.length > 0, "the map lists handlers");
    return names;
}

/** The parameters a handler declares, e.g. `function editEntry(id) {` -> ["id"]. */
function declarationOf(handler) {
    const declaration = SCRIPT.match(new RegExp(String.raw`(?:^|\n)[ \t]*(?:async\s+)?function ${handler}\s*\(([^)]*)\)`, "m"));
    assert.ok(declaration, handler + " is declared as a function in " + SCRIPT_FILE);
    return declaration[1].split(",").map(parameter => parameter.trim()).filter(Boolean);
}

function lineOf(text, index) {
    return text.slice(0, index).split("\n").length;
}

/**
 * Every place a hook is wired: each attribute in app.html, each attribute inside a string in
 * main.js and in the modules that build table rows and cards, and each `dataset` assignment it
 * makes.
 */
function wiringSites() {
    const sites = [];
    for (const [file, text] of [[HTML_FILE, HTML], [SCRIPT_FILE, SCRIPT], ...MODULES]) {
        for (const hook of Object.keys(HOOKS)) {
            const attribute = new RegExp(String.raw`data-${hook}="([A-Za-z_$][\w$]*)"`, "g");
            let match;
            while ((match = attribute.exec(text)) !== null) {
                const markup = markupAround(text, match.index);
                sites.push({
                    file,
                    line: lineOf(text, match.index),
                    hook,
                    handler: match[1],
                    argument: markup.match(/data-arg="([^"]*)"/)?.[1] ?? null,
                    hasArgument: /\bdata-arg=/.test(markup),
                    argumentFrom: markup.match(/data-arg-from="([^"]*)"/)?.[1] ?? null,
                    markup,
                });
            }
        }
    }
    // A card is wired from JavaScript instead of markup: `card.dataset.action = "selectReport"`
    // with `card.dataset.arg` set beside it. The window is symmetric because the argument may be
    // assigned before or after the action.
    for (const assignment of SCRIPT.matchAll(/\.dataset\.(action|change|input|submit)\s*=\s*"([A-Za-z_$][\w$]*)"/g)) {
        const window = SCRIPT.slice(Math.max(0, assignment.index - 300), assignment.index + 300);
        sites.push({
            file: SCRIPT_FILE,
            line: lineOf(SCRIPT, assignment.index),
            hook: assignment[1],
            handler: assignment[2],
            argument: null,
            hasArgument: /\.dataset\.(arg|argFrom)\s*=/.test(window),
            argumentFrom: /\.dataset\.argFrom\s*=/.test(window) ? "(dynamic)" : null,
            markup: window,
        });
    }
    return sites;
}

/** The element's own markup: the tag it is part of, or the string it is built from. */
function markupAround(text, index) {
    const tagStart = text.lastIndexOf("<", index);
    const tagEnd = text.indexOf(">", index);
    if (tagStart !== -1 && tagEnd !== -1 && tagEnd - tagStart < 4000) {
        return text.slice(tagStart, tagEnd);
    }
    return text.slice(Math.max(0, index - 400), index + 400);
}

/** What the dispatcher passes, per argument position, for a site of this shape. */
function providedArguments(site) {
    const first = site.hasArgument || site.argumentFrom ? "value" : site.hook === "submit" ? "event" : "element";
    // Every shape passes the element second; only the value shapes pass the event as a third.
    return [first, "element", first === "value" ? "event" : null];
}

function siteLabel(site) {
    return site.file + ":" + site.line + " data-" + site.hook + '="' + site.handler + '"' +
        (site.argumentFrom ? ' data-arg-from="' + site.argumentFrom + '"' : site.hasArgument ? " data-arg" : "");
}

function kebab(name) {
    return name.replace(/[A-Z]/g, letter => "-" + letter.toLowerCase());
}

test("the dispatcher still calls handlers the way this check assumes", () => {
    // The table at the top of this file is only true while dispatchAction reads the way it does.
    // If one of these fails, the call convention changed and this check has to be revisited --
    // which is the point of pinning it here rather than in a comment.
    const dispatch = SCRIPT.match(/(?:^|\n)[ \t]*function dispatchAction\(element, event, kind\) \{([\s\S]*?)\n {8}\}/);
    assert.ok(dispatch, "dispatchAction(element, event, kind) is declared in " + SCRIPT_FILE);
    const body = dispatch[1].replace(/\s+/g, " ");
    assert.ok(body.includes("handler(element.dataset[element.dataset.argFrom], element, event)"), "data-arg-from passes the element's own value first, then the element and the event");
    assert.ok(body.includes("handler(parseActionArg(element.dataset.arg), element, event)"), "data-arg passes its coerced value first, then the element and the event");
    assert.ok(body.includes('kind === "submit" ? handler(event, element) : handler(element, event)'), "a submit passes the event first and every other hook the element first, with the element second");
    for (const hook of Object.keys(HOOKS)) {
        const listener = new RegExp(String.raw`document\.addEventListener\("${HOOKS[hook]}",[\s\S]{0,400}?dispatchAction\(element, event, "${hook}"\)`);
        assert.ok(listener.test(SCRIPT), 'the "' + HOOKS[hook] + '" listener dispatches data-' + hook);
    }
});

test("every hook in the shell names a handler the dispatcher knows", () => {
    const handlers = handlerNames();
    const sites = wiringSites();
    assert.ok(sites.length > 50, "the shell wires its controls through the dispatcher (" + sites.length + " sites found)");

    const unknown = sites.filter(site => !handlers.includes(site.handler)).map(siteLabel);
    assert.deepEqual(unknown, [], "a hook naming something that is not in AIP_ACTIONS is logged to the console and does nothing:\n  " + unknown.join("\n  "));

    // The other direction: an entry nobody wires is dead weight, and usually means a control was
    // renamed on one side only.
    const wired = new Set(sites.map(site => site.handler));
    const unwired = handlers.filter(handler => !wired.has(handler));
    assert.deepEqual(unwired, [], "these handlers are in the dispatcher's map but no control is wired to them:\n  " + unwired.join("\n  "));
});

test("every handler is called with the arguments it declares", () => {
    const problems = [];
    for (const site of wiringSites()) {
        const provided = providedArguments(site);
        const declared = declarationOf(site.handler);
        // The other direction: the control hands over a value the handler never takes. It is not
        // an error yet, but it means the two sides disagree about the control's job.
        if (provided[0] === "value" && declared.length === 0) {
            problems.push(siteLabel(site) + ": the control passes a value the handler does not declare -- drop data-arg / data-arg-from from the control, or give the handler the parameter it means");
            continue;
        }
        declared.forEach((parameter, position) => {
            const kind = parameterKind(parameter);
            if (kind === null) {
                problems.push(siteLabel(site) + ": the parameter `" + parameter + "` is not classified in this check. Add its name to ELEMENT_PARAMETERS, EVENT_PARAMETERS or VALUE_PARAMETERS so the wiring stays deliberate.");
                return;
            }
            if (kind === provided[position]) return;
            const received = provided[position];
            const fix = received === null
                ? "the dispatcher passes only " + provided.filter(Boolean).length + " arguments, so this one is always undefined"
                : received === "element"
                    ? "add data-arg or data-arg-from to carry the value (or drop the argument from the handler and read the element)"
                    : received === "value"
                        ? "remove data-arg / data-arg-from from the control (or change the handler to read the element)"
                        : "a submit passes the event, so wire this handler with data-arg to pass a value instead";
            problems.push(siteLabel(site) + ": declares `" + parameter + "` (a " + kind + " argument) but is called with a " + received + " as argument " + (position + 1) + " -- " + fix);
        });
    }
    assert.deepEqual(problems, [], "handlers wired with an argument shape they do not declare:\n  " + problems.join("\n  "));
});

test("a data-arg-from names an attribute the control actually carries", () => {
    // `data-arg-from="entryId"` is read as `element.dataset.entryId`, so the element has to carry
    // `data-entry-id`. Misspelled, the handler is called with undefined and does nothing.
    const missing = [];
    for (const site of wiringSites()) {
        if (!site.argumentFrom) continue;
        const attribute = new RegExp(String.raw`data-${kebab(site.argumentFrom)}="`);
        if (!attribute.test(site.markup)) {
            missing.push(siteLabel(site) + ": the element carries no data-" + kebab(site.argumentFrom) + ", so the handler receives undefined");
        }
    }
    assert.deepEqual(missing, [], "data-arg-from pointing at an attribute that is not there:\n  " + missing.join("\n  "));
});

test("unlisted offices are created on import without requiring Apply", () => {
    const render = SCRIPT.match(/function renderImportRows\(result\) \{([\s\S]*?)\n {8}\}/)?.[1] || "";
    const handler = SCRIPT.match(/async function editImportOffice\(element\) \{([\s\S]*?)\n {8}\}/)?.[1] || "";
    assert.ok(render.includes("Will be created when you import:"), "the preview explains when a new office is created");
    assert.ok(!render.includes('value="__create__"'), "new offices do not require a separate create-office selection");
    assert.ok(handler.includes('apiRequest("import-validate"'), "Apply remains limited to choosing an existing office");
});

test("Executive Budget groups objects under only the categories with amounts", () => {
    const recap = HTML.match(/<section id="executiveBudgetReport"[\s\S]*?<tbody id="executiveBudgetRows"/)?.[0] || "";
    const render = SCRIPT.match(/function renderExecutiveBudget\(\) \{([\s\S]*?)\n        function updateExecutiveBudgetEntryTotal/)?.[1] || "";
    assert.ok(recap.includes(">AIP Ref Code</th>"));
    assert.ok(recap.includes(">Object of Expenditure</th>"));
    assert.ok(recap.includes(">Amount</th>"));
    assert.ok(recap.includes('id="executiveBudgetOfficeFilter"'), "the recap exposes its office filter");
    assert.equal((HTML.match(/id="executiveBudgetOfficeFilter"/g) || []).length, 1, "there is one shared office filter");
    assert.ok(render.includes("orderExecutiveBudgetRecapEntries(filteredEntries)"), "sheet row order is used when available");
    assert.ok(render.includes("getExecutiveBudgetRecapCategories(orderedEntries)"), "categories are rendered in fixed type order");
    assert.ok(SCRIPT.includes('rows.push(["", "", label, ""])'), "the export includes category section headings");
    assert.ok(!recap.includes("Proposed Budget FY 2026"));
});

test("CPDO budget category cards open a preselected appropriation index form", () => {
    const summary = SCRIPT.match(/function updateCpdoRegisterSummary\(\) \{([\s\S]*?)\n        let cpdoActiveEntry/)?.[1] || "";
    const addIndex = SCRIPT.match(/function addCpdoIndex\([\s\S]*?\n        function openCpdoRegister/)?.[0] || "";
    assert.ok(summary.includes('document.createElement(canAddIndex ? "button" : "div")'));
    assert.ok(summary.includes("panel.disabled = remaining <= 0.005"));
    assert.ok(summary.includes("panel.addEventListener(\"click\", () => addCpdoIndex(category.key))"));
    assert.ok(addIndex.includes("createCpdoIndex({ category: category.key"));
    assert.ok(addIndex.includes('card.querySelector(\'[data-cpdo-field="accountCode"]\')'));
    assert.ok(!HTML.includes('id="addCpdoIndex"'), "the plus button is replaced by the budget category cards");
});

test("ObR dashboard uses the budget manager instead of separate office register lists", () => {
    const manager = SCRIPT.match(/function renderExecutiveBudgetManagerEntries\(\) \{([\s\S]*?)\n        function formatCpdoRegister/)?.[1] || "";
    assert.ok(!HTML.includes("Office Object of Expenditure Registers") && !HTML.includes('id="cpdoExecutiveBudgetCards"'), "the separate office register list is removed");
    assert.ok(!HTML.includes("AIP-Linked Register Details") && !HTML.includes('id="cpdoProjectCards"'), "AIP-linked register details remain removed");
    assert.ok(HTML.includes('id="executiveBudgetManagerOfficeFilter"') && HTML.includes('id="executiveBudgetManagerSearch"'), "budget management has office and text filters");
    assert.ok(manager.includes("executiveBudgetManagerOfficeFilter") && manager.includes("executiveBudgetManagerSearch"), "manager rows use the dedicated filters");
    assert.ok(manager.includes("executiveBudgetEntries.filter") && manager.includes("officeKey !== office") && manager.includes("entry.accountCode"), "the filters narrow entries by office, account code, and object details");
});

test("PPA monitoring retains the workbook's grouped formats", () => {
    assert.match(HTML, /Annual Budget Amount/);
    assert.match(HTML, /colspan="5"[^>]*>Target Output/);
    assert.match(HTML, /colspan="5"[^>]*>Actual Output \/ Performance/);
    for (const heading of ["Allotment Released", "Actual Obligations Incurred", "Absorptive Capacity", "Proof of Payment / Check No."]) {
        assert.ok(SCRIPT.includes(heading), "PPA monitoring includes " + heading);
    }
    assert.ok(HTML.includes("1st Quarter") && HTML.includes(">Annual</th>"), "PPA monitoring displays quarterly and annual columns");
});

test("ObR requests are scoped by office and use its itemized Executive Budget", () => {
    for (const control of ["obrOfficeSelect", "obrObjectSelect", "obrDetailsForm", "obrAnnualBudget"]) {
        assert.ok(HTML.includes(`id="${control}"`), "ObR form includes " + control);
    }
    assert.ok(!HTML.includes('id="obrExpenseLineSelect"'), "office selection leads directly to its object expenditures");
    assert.match(HTML, /id="obrDetailsForm" class="hidden/, "obligation fields wait until an object is selected");
    for (const heading of ["Budget Basis", "Type / Object of Expenditure", "Annual Budget"]) {
        assert.ok(HTML.includes(`>${heading}</th>`) || HTML.includes(`>${heading}</label>`), "ObR view includes " + heading);
    }
    assert.ok(!HTML.includes('id="obrAipSelect"') && !HTML.includes('id="obrRegisterIndex"'), "new requests do not require an AIP or appropriation index");
    assert.ok(SCRIPT.includes('officeCode: document.getElementById("obrOfficeSelect")?.value || ""') &&
        SCRIPT.includes('budgetBasis: "OFFICE_BUDGET"') &&
        SCRIPT.includes('aipEntryId: document.getElementById("obrObjectSelect")?.selectedOptions?.[0]?.dataset.aipEntryId || ""') &&
        SCRIPT.includes('expenseLine: document.getElementById("obrObjectSelect")?.selectedOptions?.[0]?.dataset.category || ""'), "ObR creation derives its expenditure type from the selected object");
    assert.ok(SCRIPT.includes("office?.objects") && SCRIPT.includes('accountCode: document.getElementById("obrObjectSelect")'), "ObR requests select and submit an office's itemized object of expenditure");
    assert.ok(SCRIPT.includes("group.label = line.label") && SCRIPT.includes("option.dataset.category = object.category"), "office objects are grouped by expenditure category and retain their category for submission");
    assert.ok(SCRIPT.includes('detailsForm.classList.toggle("hidden", !office || !object || object.category !== expenseLine)'), "the obligation form is shown only for a valid office object");
    assert.ok(SCRIPT.includes("budget.remaining"), "the form validates against the office's remaining category budget");
    assert.ok(HTML.includes('id="utilizationChart"'), "dashboard uses the budget utilization chart");
    assert.ok(SCRIPT.includes("getBudgetUtilization(aipEntries, budgetPlanCategories)"), "chart compares posted budgets with register obligations");
});

test("Executive Budget objects are grouped by office and managed on the ObR view", () => {
    const recap = SCRIPT.match(/function renderExecutiveBudget\(\) \{([\s\S]*?)\n        function updateExecutiveBudgetEntryTotal/)?.[1] || "";
    const manager = SCRIPT.match(/function renderExecutiveBudgetManagerEntries\(\) \{([\s\S]*?)\n        function formatCpdoRegister/)?.[1] || "";
    assert.ok(recap.includes("officeGroups") && recap.includes("Office Total"), "the Executive Budget recap has office groupings and subtotals");
    assert.ok(HTML.includes('id="executiveBudgetManagerPanel"') && HTML.includes('id="executiveBudgetEntryRows"'), "the manager table is available in the ObR dashboard");
    assert.ok(HTML.indexOf('id="executiveBudgetManagerPanel"') > HTML.indexOf('id="cpdoDashboardView"'), "budget management has moved out of the Executive Budget report");
    assert.ok(manager.includes('can("budget.write")') && manager.includes("executiveBudgetManagerOfficeFilter") && manager.includes("executiveBudgetManagerSearch"), "manager actions preserve permissions and use its dedicated filters");
    assert.ok(HTML.includes('id="executiveBudgetAccountCode"'), "budget entries can be assigned an account-code index");
});

test("project office filtering also scopes overview KPIs and historical comparisons", () => {
    const dashboard = SCRIPT.match(/function renderMonitoringDashboard\(\) \{([\s\S]*?)\n        function renderProjectMonitoringTable/)?.[1] || "";
    const comparison = SCRIPT.match(/function renderMonitoringComparisonTable\([\s\S]*?\n        function populateExecutiveBudgetFilters/)?.[0] || "";
    assert.ok(dashboard.includes("officeEntries") && dashboard.includes("for (const entry of officeEntries)"), "overview KPIs use only entries from the selected office");
    assert.ok(dashboard.includes("renderMonitoringComparisonTable(officeEntries)"), "current-year comparisons use the selected office");
    assert.ok(comparison.includes("matchesOffice(entry)"), "historical/proposed comparison rows use the same office filter");
});
