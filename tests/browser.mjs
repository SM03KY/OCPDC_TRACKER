#!/usr/bin/env node
/**
 * Browser-level UI run: signs in and drives the real application in a real browser.
 *
 * The other gates stop short of the thing a person actually uses. `tests/run.php` proves the
 * domain rules, `tests/js/*.test.mjs` prove the pure browser helpers and the dispatcher wiring,
 * and `tests/smoke.sh` proves the HTTP surface by calling the API directly. None of them can see
 * what happens between a click and an API call: a control whose handler reads the wrong element,
 * a view that is switched to but never shown, a modal that opens and cannot be closed, a form
 * that saves but leaves the register stale, a guard that should have stopped a write, or an
 * uncaught TypeError thrown the moment a handler touches a missing id. Those are exactly the
 * failures this run exists to catch, so it drives the shell the way a person does and then holds
 * the page to two rules no other gate can: nothing was logged as an unhandled action, and
 * nothing threw.
 *
 * It runs the whole workflow end to end: sign-in, the guided AIP form (progress meter, summary,
 * draft save/restore/discard), the review loop (submit, a refused decision without a reason,
 * request changes, revise, resubmit, the approval's budget-plan guard, plan, approve), fiscal-year
 * switching (open a year, switch between years, close one and watch a write be refused, reopen),
 * carrying a finished year's posted program into the next one as drafts and adjusting them, a
 * read that fails (which must be reported in the shell, never answered with an endless bounce
 * between the shell and the sign-in page), a walk
 * over every navigation control and modal, and the deletion of everything it created.
 *
 * No npm packages and no build step: it speaks WebDriver BiDi over the WebSocket Node already
 * has, so it needs nothing but Node and a browser. Firefox is what it looks for, because BiDi is
 * its native remote protocol; point it at Chrome or Edge with `AIP_BROWSER` if that is what the
 * machine has. The run talks to whatever the web server is serving at AIP_BASE, so the app must
 * already be reachable there and the database up.
 *
 * Usage:
 *   node tests/browser.mjs                                  # headless, cleans up after itself
 *   AIP_BROWSER_HEADED=1 node tests/browser.mjs             # watch it work
 *   AIP_BASE=http://localhost/AIP AIP_BROWSER=/path/to/firefox node tests/browser.mjs
 *   AIP_KEEP=1 node tests/browser.mjs                       # keep the profile and logs for debugging
 *
 * Exit status is 0 only when every check passed. It is 2 when no browser could be found, so a
 * machine without one reports a blocker rather than a failure.
 */

import { spawn, spawnSync } from "node:child_process";
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { connect } from "node:net";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..");
const BASE = (process.env.AIP_BASE ?? "http://localhost/AIP").replace(/\/+$/, "");
const HEADED = process.env.AIP_BROWSER_HEADED === "1";
const KEEP = process.env.AIP_KEEP === "1";
const WORK = join(ROOT, ".browser-run");
const PROFILE = join(WORK, "firefox-profile");
const STATE_FILE = join(WORK, "state.json");

const ACCOUNT = "aip_browser_ui";
const PASSWORD = "BrowserTest1!x";
const REF_CODE = "BROWSER-UI-" + Date.now().toString().slice(-6);
const OPENED_YEAR = 2027;
// The two titles the entry carries through the review loop: the one written when it is returned
// for changes, and the one written after it is rejected. Named once so an assertion about the
// stored title cannot drift from the title the run actually typed.
const REVISED_TITLE = "Browser run probe: drainage improvement, revised";
const REJECTED_TITLE = "Browser run probe: drainage improvement, third revision";

// ---------------------------------------------------------------------------------------------
// Reporting, in the shape the other suites print
// ---------------------------------------------------------------------------------------------

let checks = 0;
const failures = [];

const step = title => console.log("\n== " + title + " ==");
const pass = label => { checks++; console.log("  [PASS] " + label); };
const fail = (label, detail) => {
    checks++;
    failures.push(label + (detail ? " -- " + detail : ""));
    console.log("  [FAIL] " + label + (detail ? " -- " + detail : ""));
};
const skip = label => console.log("  [SKIP] " + label);
const assertEq = (label, actual, expected) => {
    if (actual === expected) pass(label);
    else fail(label, "expected " + JSON.stringify(expected) + ", got " + JSON.stringify(actual));
};
const assertTrue = (label, condition, detail) => (condition ? pass(label) : fail(label, detail));
const assertIncludes = (label, haystack, needle) => {
    const text = String(haystack ?? "");
    if (text.includes(needle)) pass(label);
    else fail(label, "expected text containing " + JSON.stringify(needle) + ", got " + JSON.stringify(text.slice(0, 200)));
};

// Extra arguments handed to every PHP snippet after the project root, so a snippet can read the
// run's state file and reference code without re-deriving them.
let phpArguments = [];

/** Runs a PHP snippet against the project's own configuration, the way tests/smoke.sh does. */
function php(code) {
    // The CLI binary is not always on PATH (XAMPP installs it under /opt/lampp/bin), so the run
    // takes it from PHP when the shell provides one.
    const result = spawnSync(process.env.PHP || "php", ["-r", code, ROOT, ...phpArguments], { encoding: "utf8", cwd: ROOT });
    if (result.status !== 0) throw new Error("php failed: " + (result.stderr || result.stdout || "").trim());
    return (result.stdout || "").trim();
}

// ---------------------------------------------------------------------------------------------
// Finding and starting a browser
// ---------------------------------------------------------------------------------------------

function findBrowser() {
    if (process.env.AIP_BROWSER) return process.env.AIP_BROWSER;
    const candidates = process.platform === "win32"
        ? [
            "C:/Program Files/Mozilla Firefox/firefox.exe",
            "C:/Program Files (x86)/Mozilla Firefox/firefox.exe",
            "C:/Program Files/Google/Chrome/Application/chrome.exe",
            "C:/Program Files (x86)/Google/Chrome/Application/chrome.exe",
            "C:/Program Files/Microsoft/Edge/Application/msedge.exe",
            "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe"
        ]
        : process.platform === "darwin"
            ? [
                "/Applications/Firefox.app/Contents/MacOS/firefox",
                "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
                "/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge"
            ]
            : ["/usr/bin/firefox", "/usr/bin/firefox-esr", "/usr/bin/google-chrome", "/usr/bin/chromium", "/usr/bin/chromium-browser"];
    return candidates.find(existsSync) ?? null;
}

/** A TCP port nothing is listening on, so a stale browser from an aborted run cannot collide. */
function freePort(start = 9222) {
    return new Promise((resolve, reject) => {
        let port = start;
        const attempt = () => {
            if (port > start + 40) { reject(new Error("no free port near " + start)); return; }
            const probe = connect({ host: "127.0.0.1", port }, () => { probe.destroy(); port += 1; attempt(); });
            probe.on("error", () => { probe.destroy(); resolve(port); });
            probe.setTimeout(300, () => { probe.destroy(); resolve(port); });
        };
        attempt();
    });
}

/**
 * Starts the browser with a throwaway profile and returns its remote-debugging port.
 *
 * The profile lives inside the run's work directory on purpose: it keeps the run out of whatever
 * profile the person using the machine has, and it gives the cleanup an unambiguous handle for
 * killing only the processes this run started.
 */
async function startBrowser(browserPath) {
    rmSync(PROFILE, { recursive: true, force: true });
    mkdirSync(PROFILE, { recursive: true });
    const port = await freePort();
    const args = ["--profile", PROFILE, "--remote-debugging-port", String(port)];
    if (!HEADED) args.unshift("--headless");
    args.push("about:blank");
    const child = spawn(browserPath, args, { stdio: ["ignore", "pipe", "pipe"] });
    let log = "";
    child.stdout.on("data", chunk => { log += chunk; });
    child.stderr.on("data", chunk => { log += chunk; });
    const deadline = Date.now() + 30000;
    while (Date.now() < deadline) {
        if (/WebDriver BiDi listening|DevTools listening/.test(log)) break;
        if (child.exitCode !== null) throw new Error("the browser exited immediately:\n" + log.trim());
        await new Promise(resolve => setTimeout(resolve, 150));
    }
    // The banner can arrive a moment before the endpoint answers, so the port is polled too.
    for (let attempt = 0; attempt < 60; attempt++) {
        try {
            const response = await fetch("http://127.0.0.1:" + port + "/session");
            if (response.status < 500) return { child, port, log: () => log };
        } catch { /* not listening yet */ }
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    throw new Error("the browser started but its remote agent never answered on port " + port + ":\n" + log.trim());
}

/** Kills the browser this run started, and only that one. */
function stopBrowser(browser) {
    if (!browser) return;
    try { browser.child.kill("SIGKILL"); } catch { /* already gone */ }
    const profile = PROFILE.replace(/\\/g, "/");
    if (process.platform === "win32") {
        // Firefox spreads itself over several processes, all of them carrying the profile path.
        spawnSync("powershell", ["-NoProfile", "-Command",
            "Get-CimInstance Win32_Process -Filter \"name='firefox.exe' or name='chrome.exe' or name='msedge.exe'\" | Where-Object { $_.CommandLine -like '*" + profile + "*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }"
        ], { encoding: "utf8" });
    } else {
        spawnSync("pkill", ["-f", PROFILE], { encoding: "utf8" });
    }
}

// ---------------------------------------------------------------------------------------------
// A very small WebDriver BiDi client
// ---------------------------------------------------------------------------------------------

class Session {
    constructor(socket, context) {
        this.socket = socket;
        this.context = context;
        this.nextId = 1;
        this.pending = new Map();
        this.listeners = [];
        this.pageErrors = [];
        this.unhandledActions = [];
        this.consoleErrors = [];
        this.dialogErrors = [];
        this.prompts = [];
        this.answerPrompt = null;
    }

    static async open(port) {
        const socket = new WebSocket("ws://127.0.0.1:" + port + "/session");
        const session = new Session(socket, null);
        socket.addEventListener("message", message => session.receive(JSON.parse(message.data)));
        await new Promise((resolve, reject) => {
            socket.addEventListener("open", resolve);
            socket.addEventListener("error", () => reject(new Error("could not open the remote-debugging socket")));
        });
        // Prompts are left open (`ignore`) rather than auto-dismissed, so every dialog this run
        // meets is answered deliberately by the handler below and a confirm can be accepted. The
        // capability has to be nested in alwaysMatch; passed flat, Firefox silently keeps its
        // default, which dismisses a confirm before the client ever sees it.
        await session.send("session.new", { capabilities: { alwaysMatch: { unhandledPromptBehavior: "ignore" } } });
        await session.send("session.subscribe", {
            events: ["log.entryAdded", "browsingContext.userPromptOpened"]
        });
        const tree = await session.send("browsingContext.getTree", {});
        session.context = tree.contexts[0].context;
        return session;
    }

    receive(message) {
        if (message.id && this.pending.has(message.id)) {
            const { resolve, reject } = this.pending.get(message.id);
            this.pending.delete(message.id);
            if (message.type === "error" || message.error) reject(new Error(message.error + ": " + message.message));
            else resolve(message.result);
            return;
        }
        for (const listener of this.listeners) listener(message);
    }

    send(method, params = {}) {
        return new Promise((resolve, reject) => {
            const id = this.nextId++;
            this.pending.set(id, { resolve, reject });
            this.socket.send(JSON.stringify({ id, method, params }));
        });
    }

    on(listener) { this.listeners.push(listener); }

    close() { try { this.socket.close(); } catch { /* already closed */ } }

    /**
     * Navigates and waits for the *new* document to finish loading.
     *
     * The browser answers the navigate command before the new document commits, so a check that
     * merely looks at the address and readyState can read the page that is on its way out and
     * hand the next click a half-parsed document -- which is exactly how this run once clicked
     * into a page with no controls at all. The document being left is marked first, and the wait
     * is for that mark to be gone: only a genuinely new document can lose it.
     */
    async navigate(url) {
        const target = url.split('#')[0];
        let lastError = null;
        for (let attempt = 0; attempt < 3; attempt++) {
            const marker = "aip-run-" + Math.random().toString(36).slice(2);
            await this.evaluate("window.__aipRunDocument = " + JSON.stringify(marker)).catch(() => {});
            try {
                await this.send("browsingContext.navigate", { context: this.context, url, wait: "complete" });
            } catch (error) { lastError = error; }
            try {
                await this.waitFor(
                    "window.__aipRunDocument !== " + JSON.stringify(marker)
                    + " && document.readyState === 'complete' && location.href.split('#')[0] === " + JSON.stringify(target),
                    "the new page at " + target + " to load",
                    20000
                );
                return;
            } catch (error) { lastError = error; }
            await new Promise(resolve => setTimeout(resolve, 300));
        }
        throw new Error("could not reach " + target + (lastError ? " (" + lastError.message + ")" : ""));
    }

    /**
     * Waits until the shell is really the shell: the session is loaded and the account named.
     *
     * The year picker is the tell. It is filled from the session, and everything a year-scoped
     * action needs -- the selected year a draft key is built from, among others -- is set at the
     * same moment, so a click before this point would run against half-initialised state.
     */
    waitForShell(timeout = 25000) {
        return this.waitFor(
            "location.pathname.endsWith('app.php') && document.getElementById('fiscalYearSelect')?.options.length > 0 && (document.getElementById('signedInUser')?.textContent.trim().length ?? 0) > 0",
            "the shell to finish loading its session",
            timeout
        );
    }

    /**
     * Evaluates an expression in the page and returns its value; the expression may be async.
     *
     * Bounded on purpose: a dialog that nobody answered, or a handler stuck on a request that
     * never returns, leaves the evaluation pending forever, and a hung run is worse than a failed
     * one. The timeout turns that into a reported failure and lets the cleanup run.
     */
    async evaluate(expression) {
        const result = await Promise.race([
            this.send("script.evaluate", {
                expression,
                target: { context: this.context },
                awaitPromise: true,
                resultOwnership: "none"
            }),
            new Promise((_, reject) => setTimeout(() => reject(
                new Error("the page did not answer within 30s: " + expression.slice(0, 120))
            ), 30000))
        ]);
        if (result.type === "exception") {
            const details = result.exceptionDetails ?? {};
            throw new Error("the page threw: " + (details.exception?.description ?? details.text ?? "unknown"));
        }
        return result.result?.value;
    }

    /** Evaluates an expression that returns JSON, and parses it. */
    async json(expression) {
        const value = await this.evaluate("JSON.stringify((() => { " + expression + " })())");
        return JSON.parse(value ?? "null");
    }

    async waitFor(expression, description, timeout = 15000) {
        const deadline = Date.now() + timeout;
        let last = "";
        while (Date.now() < deadline) {
            try {
                if (await this.evaluate("!!(" + expression + ")")) return;
            } catch (error) { last = error.message; }
            await new Promise(resolve => setTimeout(resolve, 120));
        }
        throw new Error("timed out waiting for " + description + (last ? " (" + last + ")" : ""));
    }

    waitForText(selector, text, timeout = 15000) {
        return this.waitFor(
            "document.querySelector(" + JSON.stringify(selector) + ")?.textContent.includes(" + JSON.stringify(text) + ")",
            JSON.stringify(selector) + " to contain " + JSON.stringify(text),
            timeout
        );
    }

    waitForSelector(selector, timeout = 15000) {
        return this.waitFor("document.querySelector(" + JSON.stringify(selector) + ")", "the element " + selector, timeout);
    }

    /** Waits for an expression to equal a value, for state that has nothing visual to watch. */
    waitForValue(expression, expected, description, timeout = 15000) {
        return this.waitFor("String(" + expression + ") === " + JSON.stringify(String(expected)), description, timeout);
    }

    // ---- user-like interaction ------------------------------------------------------------

    /**
     * Clicks an element, dispatching a real click so the delegated listeners see it.
     *
     * A missing control is reported with the page it was missing from: if the shell navigated
     * itself somewhere else -- a refused session sends it back to the sign-in page -- that is the
     * fact worth having in the failure, not just the selector.
     */
    async click(selector) {
        const script = "const el = document.querySelector(" + JSON.stringify(selector) + ");"
            + " if (!el) return { ok: false, href: location.href, ready: document.readyState, controls: document.querySelectorAll('[data-action]').length };"
            + " el.scrollIntoView({block: 'center'}); el.click(); return { ok: true };";
        const clicked = await this.json(script);
        if (!clicked?.ok) throw new Error("no element matches " + selector + " to click -- the page is " + JSON.stringify(clicked));
    }

    /** Types into a field the way a person does: the value, then the events the handlers listen for. */
    async fill(selector, value) {
        const filled = await this.json(
            "const el = document.querySelector(" + JSON.stringify(selector) + "); if (!el) return false;" +
            "el.focus(); el.value = " + JSON.stringify(value) + ";" +
            "el.dispatchEvent(new Event('input', { bubbles: true }));" +
            "el.dispatchEvent(new Event('change', { bubbles: true }));" +
            "return el.value;"
        );
        if (filled === false) throw new Error("no element matches " + selector + " to fill");
        return filled;
    }

    /** Submits a form the way the browser does when a person presses Save. */
    async submit(selector) {
        const submitted = await this.json("const el = document.querySelector(" + JSON.stringify(selector) + "); if (!el) return false; el.requestSubmit ? el.requestSubmit() : el.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); return true;");
        if (!submitted) throw new Error("no form matches " + selector + " to submit");
    }

    text(selector) {
        return this.json("const el = document.querySelector(" + JSON.stringify(selector) + "); return el ? el.textContent.trim() : null;");
    }

    visible(selector) {
        return this.json("const el = document.querySelector(" + JSON.stringify(selector) + "); return !!el && !el.classList.contains('hidden');");
    }

    has(selector) {
        return this.json("return !!document.querySelector(" + JSON.stringify(selector) + ")");
    }

    /**
     * Waits for a review thread to finish loading: the history is a second request behind the
     * card or modal that shows it, so reading it too early sees "Loading".
     */
    waitForThread(selector, timeout = 25000) {
        return this.waitFor(
            "(() => { const el = document.querySelector(" + JSON.stringify(selector) + "); return !!el && el.textContent.trim().length > 0 && !/Loading/.test(el.textContent); })()",
            selector + " to finish loading its thread",
            timeout
        );
    }

    /** Waits for an element to be hidden, the way every dialog in the shell is dismissed. */
    waitForHidden(selector, timeout = 15000) {
        return this.waitFor("document.querySelector(" + JSON.stringify(selector) + ")?.classList.contains('hidden')", selector + " to be hidden", timeout);
    }

    waitForVisible(selector, timeout = 15000) {
        return this.waitFor("document.querySelector(" + JSON.stringify(selector) + ")?.classList.contains('hidden') === false", selector + " to be visible", timeout);
    }

    // ---- the register, as a person reads it ------------------------------------------------

    /** The id the register row for a reference code carries, from the buttons that hand it on. */
    entryId(refCode) {
        return this.json(`
            const row = [...document.querySelectorAll("#ledgerTableBody tr")].find(r => r.textContent.includes(${JSON.stringify(refCode)}));
            return row?.querySelector("[data-entry-id]")?.dataset.entryId ?? null;
        `);
    }

    rowText(refCode) {
        return this.json(`
            const row = [...document.querySelectorAll("#ledgerTableBody tr")].find(r => r.textContent.includes(${JSON.stringify(refCode)}));
            return row ? row.textContent.toLowerCase() : null;
        `);
    }

    waitForRow(refCode, timeout = 15000) {
        return this.waitFor(
            `[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(refCode)}))`,
            "the register to list " + refCode,
            timeout
        );
    }

    // ---- dialogs --------------------------------------------------------------------------

    /** The alert/confirm/prompt texts seen so far, newest last. */
    promptTexts() { return this.prompts.map(prompt => prompt.message); }
    lastPrompt() { return this.promptTexts().at(-1) ?? ""; }

    /** The next dialog is dismissed instead of accepted (a cancelled confirm). */
    dismissNextPrompt() { this.answerPrompt = "dismiss"; }
}

// ---------------------------------------------------------------------------------------------
// The run
// ---------------------------------------------------------------------------------------------

const browserPath = findBrowser();
if (!browserPath) {
    console.log("AIP browser run against " + BASE);
    console.log("  [SKIP] no browser found. Set AIP_BROWSER to a Firefox (or Chrome/Edge) binary,");
    console.log("         or install one, to run the browser-level UI checks.");
    process.exit(2);
}

rmSync(WORK, { recursive: true, force: true });
mkdirSync(WORK, { recursive: true });

let browser = null;
let session = null;
let prepared = null;

try {
    console.log("AIP browser run against " + BASE);
    console.log("  browser: " + browserPath + (HEADED ? " (headed)" : " (headless)"));

    // ---- the account this run owns, and the state it found ---------------------------------
    // Recorded before anything is created so cleanup removes only what this run added: the same
    // discipline tests/smoke.sh uses, because a test that changes what an operator sees is worse
    // than one that fails.
    try {
        prepared = JSON.parse(php(`
            require $argv[1] . "/config.php";
            $db = ledger_database_connection();
            $year = ${OPENED_YEAR};
            $active = $db->query("SELECT fiscal_year, status FROM fiscal_years WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
            $before = [
                "openedYearExisted" => (int)$db->query("SELECT COUNT(*) FROM fiscal_years WHERE fiscal_year = $year")->fetchColumn(),
                "activeYear" => (int)($active["fiscal_year"] ?? 0),
                "activeYearStatus" => (string)($active["status"] ?? "OPEN"),
                "office" => (string)$db->query("SELECT office_name FROM offices WHERE office_code = 'CPDO'")->fetchColumn(),
                // Filled in after the carry-forward walk with the drafts it created, so cleanup
                // removes exactly those rows by id, whatever else the target year held.
                "carryDraftIds" => [],
            ];
            $db->prepare("DELETE FROM login_attempts WHERE username = ?")->execute(["${ACCOUNT}"]);
            $db->prepare("DELETE FROM users WHERE username = ?")->execute(["${ACCOUNT}"]);
            $db->prepare("INSERT INTO users (username, display_name, role, office_code, password_hash, is_active, must_change_password) VALUES (?,?,?,?,?,1,0)")
               ->execute(["${ACCOUNT}", "Browser Check", "CPDC_ADMIN", "CPDO", password_hash("${PASSWORD}", PASSWORD_DEFAULT)]);
            echo json_encode($before);
        `));
    } catch (error) {
        console.log("  [SKIP] the temporary run account could not be created (is the database up?): " + error.message);
        process.exit(2);
    }
    writeFileSync(STATE_FILE, JSON.stringify(prepared, null, 2));
    phpArguments = [STATE_FILE, REF_CODE];
    const BASE_YEAR = String(prepared.activeYear);
    const OFFICE = prepared.office;

    browser = await startBrowser(browserPath);
    session = await Session.open(browser.port);
    session.on(message => {
        if (message.method === "browsingContext.userPromptOpened") {
            const answer = session.answerPrompt;
            session.answerPrompt = null;
            session.prompts.push({ type: message.params.type, message: message.params.message });
            session.send("browsingContext.handleUserPrompt", {
                context: message.params.context,
                accept: answer !== "dismiss"
            }).catch(error => { session.dialogErrors.push(error.message); });
            return;
        }
        if (message.method !== "log.entryAdded") return;
        const entry = message.params;
        const text = (entry.args ?? []).map(argument => argument.value ?? argument.type).join(" ");
        if (entry.type === "javascript") {
            session.pageErrors.push(text || entry.text || "uncaught error");
        } else if (entry.method === "warn" && text.includes("Unhandled action")) {
            session.unhandledActions.push(text);
        } else if (entry.type === "error" || entry.method === "error") {
            session.consoleErrors.push(text);
        }
    });

    // ---- 1. the driver itself --------------------------------------------------------------
    // The checks below are only worth anything if the driver can see what it claims to see, so it
    // is pointed at the app once and held to the basics before any of them runs.
    step("the browser driver");
    await session.navigate(BASE + "/login.php");
    assertEq("the sign-in page loaded in the browser", await session.json("return document.title"), "Sign In | OCPDC PPA Tracker");
    assertEq("an expression round-trips through the page", await session.json("return 6 * 7"), 42);
    assertEq("a confirm is accepted by default", await session.json("return window.confirm('the driver accepts this dialog')"), true);
    session.dismissNextPrompt();
    assertEq("and can be dismissed when a step needs it", await session.json("return window.confirm('the driver dismisses this dialog')"), false);
    assertEq("dialogs are captured for the checks that read them", session.promptTexts().length, 2);

    // ---- 2. signing in ---------------------------------------------------------------------
    step("signing in through the form");
    await session.fill("#username", ACCOUNT);
    await session.fill("#password", PASSWORD);
    await session.submit("#loginForm");
    await session.waitFor("location.pathname.endsWith('app.php')", "the shell to open after sign-in");
    await session.waitForShell();
    await session.waitForText("#signedInUser", "Browser Check");
    pass("the shell opens and names the signed-in account");
    assertEq("the role chip shows the account's role", await session.text("#signedInRole"), "CPDC_ADMIN");
    assertTrue("the fiscal-year picker offers the active year",
        (await session.json("return [...document.getElementById('fiscalYearSelect').options].map(o => o.value)")).includes(BASE_YEAR),
        "FY " + BASE_YEAR + " is missing from the picker");
    assertEq("no unhandled action was logged while the shell loaded", session.unhandledActions.length, 0);

    // ---- 3. the guided form ----------------------------------------------------------------
    step("the guided AIP form");
    await session.click("#btnAddNew");
    await session.waitForSelector("#formModal:not(.hidden)");
    // Three symptoms of the same wiring mistake are checked, not one: a control that hands its
    // element to a handler expecting an id opens the *edit* shape of the form, and the title
    // alone can look right because it is the markup's own default.
    assertEq("the new-entry button opens the new-entry form, not an edit", await session.text("#modalTitle"), "New AIP Project Entry");
    assertEq("and the form is not pinned to an existing entry", await session.json("return document.getElementById('entryId').value"), "");
    assertEq("and the review-thread section stays hidden for an entry with no history", await session.visible("#formSection4"), false);
    const initialProgress = await session.text("#formProgressLabel");
    assertTrue("the meter reports progress in the form's own words", /^\d{1,3}% complete$/.test(initialProgress), "the meter reads " + JSON.stringify(initialProgress));
    assertTrue("and a fresh form is not already complete", initialProgress !== "100% complete", "the meter starts at 100%");
    assertEq("the off-modal new-entry control was not counted as a second click", session.unhandledActions.length, 0);
    assertTrue("the office picker offers the run account's office", await session.has("#officeDepartment option[value='" + OFFICE + "']"), "no option for " + JSON.stringify(OFFICE));
    await session.fill("#aipRefCode", REF_CODE);
    await session.fill("#ppaDescription", "Browser run probe: drainage improvement");
    await session.fill("#officeDepartment", OFFICE);
    await session.fill("#startDate", "2026-01-15");
    await session.fill("#completionDate", "2026-11-30");
    await session.fill("#expectedOutputs", "300 linear metres of lined canal completed");
    await session.fill("#fundingSource", "General Fund");
    await session.fill("#psAmount", "1000");
    await session.fill("#mooeAmount", "2000");
    await session.fill("#coAmount", "3000");
    assertEq("the progress meter fills as the required fields are completed", await session.text("#formProgressLabel"), "100% complete");
    await session.fill("#ppaDescription", "");
    assertTrue("clearing a required field takes the meter back below complete", (await session.text("#formProgressLabel")) !== "100% complete", "the meter stayed at 100%");
    assertEq("and hides the summary with it", await session.visible("#formReviewSummary"), false);
    await session.fill("#ppaDescription", "Browser run probe: drainage improvement");
    assertEq("filling it again brings the meter and the summary back", await session.text("#formProgressLabel"), "100% complete");
    assertTrue("the pre-submission summary appears once the form is complete", await session.visible("#formReviewSummary"), "#formReviewSummary is still hidden");
    assertIncludes("the summary names the reference code", await session.text("#formReviewSummaryBody"), REF_CODE);
    await session.submit("#aipForm");
    await session.waitForHidden("#formModal", 20000);
    pass("saving closes the guided form");
    await session.waitForRow(REF_CODE);
    pass("the saved entry appears in the register");
    assertIncludes("the entry starts as a draft", await session.rowText(REF_CODE), "draft");
    const entryId = await session.entryId(REF_CODE);
    assertTrue("the row carries the entry id its buttons hand to their handlers", typeof entryId === "string" && entryId.length > 0, "no data-entry-id on the row");

    // ---- 4. the browser-kept draft ---------------------------------------------------------
    step("the browser-kept draft");
    const DRAFT_REF = REF_CODE + "-DRAFT";
    await session.click("#btnAddNew");
    await session.waitForSelector("#formModal:not(.hidden)");
    await session.fill("#aipRefCode", DRAFT_REF);
    await session.click("[data-action='saveFormDraft']");
    assertIncludes("saving a draft confirms it in the form", await session.text("#formDraftStatus"), "Draft saved in this browser");
    assertTrue("the draft is kept in the browser, not on the server",
        await session.json("return Object.values(localStorage).some(value => value.includes(" + JSON.stringify(DRAFT_REF) + "))"),
        "no draft in localStorage holds the typed reference code");
    await session.click("[data-action='closeFormModal']");
    await session.waitForHidden("#formModal");
    await session.navigate(BASE + "/app.php");
    await session.waitForShell();
    await session.click("#btnAddNew");
    await session.waitForSelector("#formModal:not(.hidden)");
    assertEq("a reload keeps the draft, and opening the form restores it", await session.json("return document.getElementById('aipRefCode').value"), DRAFT_REF);
    assertIncludes("and says where the values came from", await session.text("#formDraftStatus"), "Restored a draft");
    await session.click("[data-action='discardFormDraft']");
    assertIncludes("discarding says so", await session.text("#formDraftStatus"), "Draft discarded");
    assertTrue("and takes the stored draft with it",
        await session.json("return Object.values(localStorage).some(value => value.includes(" + JSON.stringify(DRAFT_REF) + "))") === false,
        "the discarded draft is still in localStorage");
    await session.click("[data-action='closeFormModal']");
    await session.navigate(BASE + "/app.php");
    await session.waitForShell();
    await session.click("#btnAddNew");
    await session.waitForSelector("#formModal:not(.hidden)");
    assertEq("and the discarded draft does not come back after a reload", await session.json("return document.getElementById('aipRefCode').value"), "");
    await session.click("[data-action='closeFormModal']");
    await session.waitForHidden("#formModal");

    // ---- 5. the review loop ----------------------------------------------------------------
    step("the review loop");
    const rowButton = action => "[data-entry-id='" + entryId + "'][data-action='" + action + "']";
    // The register itself arrives in a request behind the shell, so the row is waited for rather
    // than assumed: the picker being filled says the session is loaded, not that the ledger is.
    await session.waitForRow(REF_CODE);
    await session.click(rowButton("submitForApproval"));
    await session.waitForRow(REF_CODE);
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("pending review"))`, "the row to move to pending review", 20000);
    pass("submitting from the row moves the entry to pending review");

    await session.click("#btnReviewInbox");
    await session.waitForText("#reviewInboxRows", REF_CODE);
    pass("the review inbox lists the submission that is waiting");
    await session.waitForThread("#reviewThread-" + entryId);
    assertIncludes("the card shows the thread so far", await session.text("#reviewThread-" + entryId), "Submitted for review");
    const decideButton = decision => "#reviewInboxRows [data-review-id='" + entryId + "'][data-decision='" + decision + "']";
    await session.click(decideButton("request_changes"));
    assertIncludes("a decision without a reason is refused where the reviewer can see it", session.lastPrompt(), "reason is required");
    assertTrue("and the submission is still waiting for a decision", await session.has(decideButton("request_changes")), "the card disappeared after a refused decision");
    await session.fill("#reviewMessage-" + entryId, "Itemise the MOOE by quarter.");
    await session.click(decideButton("request_changes"));
    await session.waitFor("!document.querySelector(" + JSON.stringify(decideButton("request_changes")) + ")", "the decided card to leave the inbox");
    pass("a decision with a reason is recorded and the card leaves the inbox");
    assertIncludes("and the register shows it was returned", await session.rowText(REF_CODE), "changes requested");

    await session.click("#btnAipLedger");
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("changes requested"))`, "the register to show the returned entry", 20000);
    pass("the register shows the returned entry awaiting revision");
    await session.click(rowButton("editEntry"));
    await session.waitForSelector("#formModal:not(.hidden)");
    assertEq("revising opens the form on the stored entry", await session.json("return document.getElementById('entryId').value"), entryId);
    await session.fill("#ppaDescription", REVISED_TITLE);
    await session.submit("#aipForm");
    await session.waitForHidden("#formModal", 20000);
    await session.click("#btnAipLedger");
    await session.waitForRow(REF_CODE);
    assertIncludes("the revision is saved and shown in the register", await session.rowText(REF_CODE), REVISED_TITLE.toLowerCase());

    await session.click(rowButton("submitForApproval"));
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("pending review"))`, "the resubmission to move to pending review", 20000);
    pass("the revised entry is resubmitted for review");
    await session.click(rowButton("openReviewThread"));
    await session.waitForSelector("#reviewThreadModal:not(.hidden)");
    assertTrue("the reviewer is offered the decision buttons on a pending submission", await session.visible("#reviewThreadModalDecide"), "#reviewThreadModalDecide is hidden");
    await session.waitForThread("#reviewThreadModalEvents");
    const thread = await session.text("#reviewThreadModalEvents");
    assertIncludes("the thread keeps the reason the reviewer gave", thread, "Itemise the MOOE");
    assertIncludes("and the resubmission", thread, "Resubmitted");
    // The third decision, taken from the thread itself: a rejection is recorded with its reason
    // and the entry can still be revised and resubmitted, which is what keeps it from being a
    // dead end. The reason is already written in the thread's own message box.
    await session.fill("#reviewThreadModalMessage", "Obligations are not itemised well enough to post.");
    await session.click("#reviewThreadModalDecide [data-decision='reject']");
    await session.waitForHidden("#reviewThreadModal", 25000);
    assertIncludes("rejecting from the thread records it and closes the thread", await session.rowText(REF_CODE), "rejected");
    await session.click("#btnAipLedger");
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("rejected"))`, "the register to show the rejection", 20000);
    pass("and the register shows the rejection");
    await session.click(rowButton("editEntry"));
    await session.waitForSelector("#formModal:not(.hidden)");
    await session.fill("#ppaDescription", REJECTED_TITLE);
    await session.submit("#aipForm");
    await session.waitForHidden("#formModal", 20000);
    await session.click("#btnAipLedger");
    await session.waitForRow(REF_CODE);
    await session.click(rowButton("submitForApproval"));
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("pending review"))`, "the rejection's revision to move to pending review", 20000);
    pass("a rejected entry can be revised and resubmitted");
    await session.click(rowButton("openReviewThread"));
    await session.waitForSelector("#reviewThreadModal:not(.hidden)");
    await session.waitForThread("#reviewThreadModalEvents");
    const rejectedThread = await session.text("#reviewThreadModalEvents");
    assertIncludes("and its thread keeps the rejection", rejectedThread, "Rejected");
    assertIncludes("with the reason the reviewer gave", rejectedThread, "not itemised well enough");
    await session.click("#reviewThreadModal [data-action='closeReviewThreadModal']");
    await session.waitForHidden("#reviewThreadModal");

    // Approving needs a balanced quarterly plan, and the guard sends the reviewer to the
    // monitoring modal to make one. That detour is the behaviour, so the run takes it too.
    await session.click(rowButton("approveEntry"));
    await session.waitForSelector("#budgetPerformanceModal:not(.hidden)");
    pass("approving without a quarterly plan opens the monitoring modal instead of posting");
    assertIncludes("and says what is missing", await session.text("#budgetPlanValidation"), "Complete the quarterly budget plan");
    const planFilled = await session.json(`
        const annual = { psAmount: 1000, mooeAmount: 2000, feAmount: 0, coAmount: 3000 };
        let touched = 0;
        for (const input of document.querySelectorAll("#budgetPlanRows input[data-budget-plan-quarter][data-budget-plan-category]")) {
            input.value = String(input.dataset.budgetPlanQuarter === "Q1" ? annual[input.dataset.budgetPlanCategory] : 0);
            input.dispatchEvent(new Event("input", { bubbles: true }));
            touched += 1;
        }
        return touched;
    `);
    assertEq("the quarterly plan grid renders a field per quarter and category", planFilled, 16);
    assertTrue("the plan is editable by this account", await session.visible("#saveBudgetPerformance"), "#saveBudgetPerformance is hidden");
    await session.click("#saveBudgetPerformance");
    await session.waitForHidden("#budgetPerformanceModal", 25000);
    assertEq("a balanced plan saves without a validation error", await session.visible("#budgetPlanValidation"), false);
    await session.click(rowButton("approveEntry"));
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("posted"))`, "the row to be posted", 20000);
    pass("approving with a plan posts the entry");
    await session.click(rowButton("openReviewThread"));
    await session.waitForSelector("#reviewThreadModal:not(.hidden)");
    await session.waitForThread("#reviewThreadModalEvents");
    assertIncludes("the thread records the approval", await session.text("#reviewThreadModalEvents"), "Approved and posted");
    assertTrue("and the decision buttons are gone once it is no longer pending", await session.visible("#reviewThreadModalDecide") === false, "#reviewThreadModalDecide is still shown");
    await session.click("#reviewThreadModal [data-action='closeReviewThreadModal']");
    await session.waitForHidden("#reviewThreadModal");

    // ---- 6. the money movement the comparison reads ----------------------------------------
    // Released and obligated amounts are recorded through the monitoring modal, and it is those
    // figures the comparison report reads per year, so the run records some before reading it.
    step("recording releases and obligations");
    // Recording releases is the monitoring role's job. A run account that does not hold it sees no
    // control to click, so the section reports that plainly instead of failing on a missing button.
    const canRecordPerformance = await session.json("return !!document.querySelector(" + JSON.stringify(rowButton("openBudgetPerformance")) + ")");
    if (!canRecordPerformance) skip("performance recording belongs to the monitoring role, which this run account is not");
    else {
    await session.click(rowButton("openBudgetPerformance"));
    await session.waitForSelector("#budgetPerformanceModal:not(.hidden)");
    const fields = await session.json(`
        let counted = 0;
        for (const input of document.querySelectorAll("#budgetPerformanceRows [data-budget-quarter][data-budget-field]")) {
            const field = input.dataset.budgetField;
            if (field !== "released" && field !== "obligated") continue;
            counted += 1;
            // Only Q1 records amounts: the other quarters stay empty, so the year's figures are
            // what a person typed into one quarter rather than four times it.
            if (input.dataset.budgetQuarter !== "Q1") continue;
            input.value = field === "released" ? "1000" : "500";
            input.dispatchEvent(new Event("input", { bubbles: true }));
        }
        return counted;
    `);
    assertEq("the monitoring grid offers a released and an obligated field per quarter", fields, 8);
    await session.click("#saveBudgetPerformance");
    await session.waitForHidden("#budgetPerformanceModal", 25000);
    pass("the released and obligated amounts are recorded and the modal closes");
    }

    // ---- 7. fiscal-year switching ----------------------------------------------------------
    // Opening a year, freezing it and carrying a program forward are acts done a few times a year,
    // so they live in the fiscal-year dialog the header's year control opens rather than as
    // permanent buttons competing with the navigation.
    step("fiscal-year switching");
    await session.click("#btnFiscalYearManage");
    await session.waitForVisible("#fiscalYearModal", 25000);
    pass("the year control beside the picker opens the fiscal-year dialog");
    assertIncludes("which names the year it would act on", await session.text("#fiscalYearModalYear"), "FY " + BASE_YEAR);
    assertIncludes("and says what that year's state means", await session.text("#fiscalYearModalState"), "active");
    await session.fill("#fiscalYearOpenInput", String(OPENED_YEAR));
    await session.submit("#fiscalYearOpenWrap");
    await session.waitFor("[...document.getElementById('fiscalYearSelect').options].some(o => o.value === '" + OPENED_YEAR + "')", "the opened year to appear in the picker", 20000);
    pass("opening a year through the dialog adds it to the picker");
    await session.waitForHidden("#fiscalYearModal", 15000);
    pass("and the dialog closes once the year is open");
    assertTrue("the opened year becomes the active one", await session.visible("#fiscalYearActiveTag"), "#fiscalYearActiveTag is hidden");
    await session.waitForValue("document.querySelectorAll('#ledgerTableBody tr').length", 0, "the new year's empty register");
    assertIncludes("and its register says so", await session.text("#ledgerPageStatus"), "No projects to display");

    await session.fill("#fiscalYearSelect", BASE_YEAR);
    await session.waitForRow(REF_CODE);
    pass("switching the picker re-reads the register for that year");
    assertTrue("and the active tag is no longer shown for an older year", await session.visible("#fiscalYearActiveTag") === false, "#fiscalYearActiveTag is still shown");
    await session.fill("#fiscalYearSelect", String(OPENED_YEAR));
    await session.waitForValue("document.querySelectorAll('#ledgerTableBody tr').length", 0, "the opened year's empty register");
    pass("switching back shows the opened year again");

    await session.fill("#fiscalYearSelect", BASE_YEAR);
    await session.waitForRow(REF_CODE);
    await session.click("#btnFiscalYearManage");
    await session.waitForVisible("#fiscalYearModal", 25000);
    await session.click("#btnFiscalYearStatus");
    await session.waitForVisible("#fiscalYearClosedTag", 25000);
    pass("closing the year asks for confirmation and badges it CLOSED");
    assertIncludes("the confirmation warns what closing means", session.lastPrompt(), "readable");
    assertTrue("the picker still lists the closed year, so it stays readable",
        (await session.json("return [...document.getElementById('fiscalYearSelect').options].map(o => o.value)")).sort().join(",") === [BASE_YEAR, String(OPENED_YEAR)].sort().join(","),
        "the picker no longer lists both years");
    assertTrue("its register still reads", (await session.rowText(REF_CODE)) !== null, "the closed year's row is gone from the register");

    // The freeze is the server's decision, and the shortest way to it from the shell is an edit:
    // the row is already in the closed year, so the store refuses the save and the form has to
    // say why. (A brand-new entry does not reach this path at all -- the client sends no year, so
    // the server files it under the active one. That gap is noted in docs/hardening.md.)
    await session.click(rowButton("editEntry"));
    await session.waitForSelector("#formModal:not(.hidden)");
    assertEq("editing a closed year's entry opens the form on that entry", await session.json("return document.getElementById('entryId').value"), entryId);
    await session.fill("#ppaDescription", "Browser run probe: a write into a closed year");
    await session.submit("#aipForm");
    await session.waitForVisible("#formValidationError", 25000);
    const refusal = await session.text("#formValidationError");
    assertIncludes("a write into the closed year is refused, and the refusal names the year", refusal, "FY " + BASE_YEAR);
    assertIncludes("and says why", refusal, "closed");
    assertTrue("the form stays open on the refusal rather than closing as if it had saved", await session.visible("#formModal"), "#formModal closed as if the save succeeded");
    await session.click("[data-action='closeFormModal']");
    await session.waitForHidden("#formModal");
    assertIncludes("and the register still shows the stored title, not the refused edit", await session.rowText(REF_CODE), REJECTED_TITLE.toLowerCase());
    assertTrue("the year is still closed after the refused write", await session.visible("#fiscalYearClosedTag"), "#fiscalYearClosedTag is hidden");

    await session.click("#btnFiscalYearManage");
    await session.waitForVisible("#fiscalYearModal", 25000);
    await session.click("#btnFiscalYearStatus");
    await session.waitForHidden("#fiscalYearClosedTag", 25000);
    pass("reopening clears the closed badge");
    await session.click("#fiscalYearModal [data-action='closeFiscalYearModal']");
    await session.waitForHidden("#fiscalYearModal", 15000);
    pass("and the dialog closes again");
    assertIncludes("reopening asks before lifting the freeze", session.lastPrompt(), "Reopen");

    // ---- 7b. carrying the finished year's program forward -----------------------------------
    // The year that ended is the starting point for the next one: the control carries its posted
    // program into the year the dialog names, as drafts the offices adjust instead of retyping.
    step("carrying the posted program forward");

    /** The ids a fiscal year holds, read through the API the page is already signed in to. */
    const yearIds = year => session.evaluate(
        "(async () => { const response = await fetch('api.php?action=ledger&year=" + year + "', { credentials: 'same-origin' }); const data = await response.json(); return JSON.stringify((data.entries || []).map(entry => entry.id)); })()"
    ).then(text => JSON.parse(text));
    const ADJUSTED_TITLE = "Browser run probe: carried forward and adjusted";

    const targetIdsBefore = await yearIds(OPENED_YEAR);
    await session.fill("#fiscalYearSelect", BASE_YEAR);
    await session.waitForRow(REF_CODE);
    await session.click("#btnFiscalYearManage");
    await session.waitForVisible("#fiscalYearModal", 25000);
    assertTrue("the administrator is offered the carry control in the dialog", await session.visible("#btnCarryForward"), "#btnCarryForward is hidden");
    assertIncludes("and it names the pair it would act on", await session.json("return document.getElementById('btnCarryForward').title"), "FY " + BASE_YEAR + " into FY " + OPENED_YEAR);
    await session.click("#btnCarryForward");
    await session.waitForVisible("#carryForwardModal", 25000);
    assertEq("the dialog underneath closes instead of stacking", await session.visible("#fiscalYearModal"), false);
    assertEq("the dialog opens on the year on screen", await session.json("return document.getElementById('carryForwardSource').value"), "FY " + BASE_YEAR);
    assertEq("and proposes the next year the ledger holds", await session.json("return document.getElementById('carryForwardTarget').value"), String(OPENED_YEAR));
    await session.submit("#carryForwardForm");
    await session.waitFor("document.getElementById('carryForwardResult') && !document.getElementById('carryForwardResult').classList.contains('hidden')", "the carry to report what it did", 25000);
    assertEq("the carry is not refused", await session.visible("#carryForwardError"), false);
    assertIncludes("the dialog reports what it carried", await session.text("#carryForwardSummary"), "Carried forward");
    assertIncludes("and what it left behind", await session.text("#carryForwardSummary"), "Not carried");
    await session.click("#carryForwardModal [data-action='closeCarryForwardModal']");
    await session.waitForHidden("#carryForwardModal");
    assertEq("the register follows the drafts into the new year", await session.json("return document.getElementById('fiscalYearSelect').value"), String(OPENED_YEAR));
    // The picker changes before the new year's rows arrive, so wait for the carried draft itself
    // rather than for any row with this code -- the finished year's posted row is still on screen.
    await session.waitFor(`[...document.querySelectorAll("#ledgerTableBody tr")].some(r => r.textContent.includes(${JSON.stringify(REF_CODE)}) && r.textContent.toLowerCase().includes("draft"))`, "the register to reload the carried year", 25000);
    assertIncludes("the posted AIP is there as a draft, not a second posting", await session.rowText(REF_CODE), "draft");
    assertIncludes("with its schedule moved onto the new year", await session.rowText(REF_CODE), "2027-01-15");
    assertIncludes("and the completion date with it", await session.rowText(REF_CODE), "2027-11-30");

    const targetIdsAfter = await yearIds(OPENED_YEAR);
    const carriedIds = targetIdsAfter.filter(id => !targetIdsBefore.includes(id));
    assertTrue("the carry added a draft for every posted AIP of the finished year", carriedIds.length >= 1, "no new row appeared in the target year");
    assertTrue("and left everything the year already held alone", targetIdsBefore.every(id => targetIdsAfter.includes(id)), "a row the year already held disappeared");

    // The draft is the office's to adjust, so the guided form opens on it and the adjustment is
    // saved -- the whole point of carrying the program instead of retyping it.
    const carriedId = await session.entryId(REF_CODE);
    assertTrue("the carried draft is the row the register's buttons hand on", carriedIds.includes(carriedId), "the register row is not one of the drafts the carry created");
    await session.click("[data-entry-id='" + carriedId + "'][data-action='editEntry']");
    await session.waitForSelector("#formModal:not(.hidden)");
    assertEq("the guided form opens on the carried draft", await session.json("return document.getElementById('entryId').value"), carriedId);
    await session.fill("#ppaDescription", ADJUSTED_TITLE);
    await session.submit("#aipForm");
    await session.waitForHidden("#formModal", 25000);
    await session.waitForRow(REF_CODE);
    assertIncludes("and the office's adjustment is saved against it", await session.rowText(REF_CODE), ADJUSTED_TITLE.toLowerCase());
    const sourceTitle = await session.evaluate("fetch('api.php?action=entry&id=" + entryId + "', { credentials: 'same-origin' }).then(r => r.json()).then(d => d.entry.ppaDescription)");
    assertIncludes("so the finished year's copy is untouched", sourceTitle, "drainage improvement");

    // The draft can be removed again the way anything else in the register is, and the year is
    // left holding exactly what it held before the carry; the rest of the drafts the carry
    // created are recorded so cleanup removes precisely them, by id, at the end of the run.
    await session.click("[data-entry-id='" + carriedId + "'][data-action='deleteEntry']");
    await session.waitFor("![...document.querySelectorAll('#ledgerTableBody tr')].some(r => r.textContent.toLowerCase().includes(" + JSON.stringify(ADJUSTED_TITLE.toLowerCase()) + "))", "the carried draft to disappear", 20000);
    pass("the carried draft can be deleted through the register again");
    assertIncludes("and the confirmation names the reference code it is about to delete", session.lastPrompt(), REF_CODE);
    assertEq("leaving the year as it was found", (await yearIds(OPENED_YEAR)).filter(id => !targetIdsBefore.includes(id)).length, carriedIds.length - 1);
    prepared.carryDraftIds = carriedIds.filter(id => id !== carriedId);
    writeFileSync(STATE_FILE, JSON.stringify(prepared, null, 2));

    await session.fill("#fiscalYearSelect", BASE_YEAR);
    await session.waitForRow(REF_CODE);
    pass("and the picker is put back on the finished year");

    // ---- 8. the header's own structure ------------------------------------------------------
    // The header is assembled from the catalogue in assets/js/navigation.js rather than from a row
    // of loose buttons: one menu per section, every control placed inside one of them, and the rest
    // of the shell left alone. A control that is not offered an account stays in the pool rather
    // than appearing greyed out.
    step("the header's navigation");
    const sections = await session.json("return [...document.querySelectorAll('#primaryNav [data-menu-trigger]')].map(el => el.textContent.trim())");
    // Three dropdowns: Review Inbox is a direct control beside them, not a menu of its own.
    assertEq("the center of the header carries one menu per section", sections.length, 3);
    assertIncludes("the review inbox sits beside them as its own control", await session.text("#primaryNav"), "Review Inbox");
    assertIncludes("and for the registers", sections.join(" | "), "Plans & Registers");
    assertIncludes("the finance of it", sections.join(" | "), "Finance & Reports");
    assertIncludes("and the administration of it", sections.join(" | "), "Management");
    assertEq("no section control is left loose in the header", await session.json("return [...document.querySelectorAll('#navControls [data-nav-item]')].filter(el => !el.classList.contains('hidden')).length"), 0);
    assertEq("and every menu starts closed", await session.json("return [...document.querySelectorAll('#primaryNav [data-menu-panel]')].filter(el => !el.classList.contains('hidden')).length"), 0);
    const headerRow = await session.json("const header = document.querySelector('header'); const row = header.querySelector('#primaryNav'); return { header: Math.round(header.getBoundingClientRect().height), nav: Math.round(row.getBoundingClientRect().height) }");
    assertTrue("the navigation sits on the header's own row rather than wrapping under it", headerRow.nav <= headerRow.header && headerRow.nav > 0, JSON.stringify(headerRow));

    step("one menu at a time");
    await session.click('[data-menu="nav-plans"] [data-menu-trigger]');
    await session.waitForVisible("#navPanel-plans", 15000);
    pass("a section opens its menu");
    await session.click('[data-menu="nav-finance"] [data-menu-trigger]');
    await session.waitForVisible("#navPanel-finance", 15000);
    assertEq("opening a second section closes the first", await session.visible("#navPanel-plans"), false);
    await session.click('[data-menu="profile"] [data-menu-trigger]');
    await session.waitForVisible("#profileMenu", 15000);
    assertEq("and the account menu closes the section menu too", await session.visible("#navPanel-plans"), false);
    assertIncludes("the account menu names the account", await session.text("#profileMenu"), "Browser Check");
    assertIncludes("and its role", await session.text("#signedInRole"), "CPDC_ADMIN");
    await session.json("document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); return true;");
    await session.waitForHidden("#profileMenu", 15000);
    pass("Escape closes the open menu");
    await session.click('[data-menu="profile"] [data-menu-trigger]');
    await session.waitForVisible("#profileMenu", 15000);
    await session.click("#btnAipLedger");
    await session.waitForVisible("#ledgerDashboardView", 25000);
    assertEq("and acting on a control closes the menu behind it", await session.visible("#profileMenu"), false);
    assertEq("the section the register belongs to is marked in the header", await session.json("const panel = document.getElementById('navPanel-plans'); return panel.closest('[data-menu]').querySelector('[data-menu-trigger]').dataset.active;"), "true");

    // ---- 8b. every navigation control and modal --------------------------------------------
    // A walk, not a workflow: each control is clicked once and held to the thing it claims to do.
    // A control a role is not offered is skipped, so the walk stays honest for any account.
    step("walking the shell");

    /**
     * Opens the header menu a control lives in, and returns the panel's id.
     *
     * The sections and the account actions are dropdowns, so a control is only reachable once its
     * menu is open -- which is the behaviour worth holding to: the menu opens, and it is the one
     * that is open.
     */
    async function openHeaderMenuFor(selector) {
        return session.json(`
            const el = document.querySelector(${JSON.stringify(selector)});
            const root = el ? el.closest("[data-menu]") : null;
            if (!root) return null;
            const panel = root.querySelector("[data-menu-panel]");
            if (panel.classList.contains("hidden")) root.querySelector("[data-menu-trigger]").click();
            return panel.id;
        `);
    }

    const views = [
        ["#btnAipLedger", "#ledgerDashboardView"],
        ["#btnReviewInbox", "#reviewInboxView"],
        ["#btnRoleDashboard", "#roleDashboardView"],
        ["#btnCpdoDashboard", "#cpdoDashboardView"],
        ["#btnReports", "#reportsView"],
        ["#btnAnalytics", "#analyticsView"],
        ["#btnApprovals", "#approvalsModal"],
        ["#btnManageUsers", "#usersModal"],
        ["#btnImport", "#importModal"],
        ["#btnAuditTrail", "#auditModal"]
    ];
    const warned = session.unhandledActions.length;
    for (const [control, target] of views) {
        if (!(await session.has(control))) { skip(control + " is not in the shell"); continue; }
        const panel = await openHeaderMenuFor(control);
        if (panel) await session.waitForVisible("#" + panel, 15000);
        if (!(await session.visible(control))) { skip(control + " is not offered to this account"); continue; }
        await session.click(control);
        await session.waitForVisible(target, 25000).catch(() => {});
        assertTrue(control + " opens " + target, await session.visible(target), target + " did not become visible");
        if (panel) assertEq("and acting in " + panel + " closes it", await session.visible("#" + panel), false);
    }
    // The password dialog is the control whose wiring the static check first caught: opened bare,
    // it received the element as its `force` flag and claimed the password *must* be changed. The
    // browser proves which wording a voluntary click gets.
    if (await session.has("#btnChangePassword")) {
        const profilePanel = await openHeaderMenuFor("#btnChangePassword");
        if (profilePanel) await session.waitForVisible("#" + profilePanel, 15000);
        await session.click("#btnChangePassword");
        await session.waitForVisible("#changePasswordModal", 25000);
        assertTrue("the header's password control opens the dialog", await session.visible("#changePasswordModal"), "#changePasswordModal did not open");
        assertIncludes("and states the rules a new password has to meet", await session.text("#changePasswordHint"), "Use 12+ characters");
        assertTrue("and does not claim the password must be changed", (await session.text("#changePasswordHint")).includes("must be changed") === false, "the dialog shows the forced-change wording");
        assertTrue("with the fields the change needs", (await session.has("#changePasswordCurrent")) && (await session.has("#changePasswordNew")) && (await session.has("#changePasswordConfirm")), "a field of the password form is missing");
        // A temporary password is issued by someone else, so the person replacing it has to be
        // able to check what they typed: every field of the dialog can be revealed and hidden
        // again, and the value survives the round trip.
        const revealCurrent = "#changePasswordModal [data-action='togglePasswordVisibility'][data-arg='changePasswordCurrent']";
        await session.fill("#changePasswordCurrent", "TempPass1!x");
        await session.click(revealCurrent);
        assertEq("the current-password control reveals the field in plain text", await session.json("return document.getElementById('changePasswordCurrent').type"), "text");
        assertEq("and the temporary password it holds is there to read", await session.json("return document.getElementById('changePasswordCurrent').value"), "TempPass1!x");
        assertEq("and the control now offers to hide it", await session.json("return document.querySelector(\"" + revealCurrent + "\").getAttribute('aria-label')"), "Hide password");
        await session.click(revealCurrent);
        assertEq("clicking it again hides the field", await session.json("return document.getElementById('changePasswordCurrent').type"), "password");
        assertTrue("and the new-password fields are revealed on their own controls", (await session.has("#changePasswordModal [data-action='togglePasswordVisibility'][data-arg='changePasswordNew']")) && (await session.has("#changePasswordModal [data-action='togglePasswordVisibility'][data-arg='changePasswordConfirm']")), "a password toggle is missing");
        // The new password is held to the server's policy as it is typed, so a rule the server
        // would refuse is visible before the form is submitted rather than only in the reply.
        const policyState = () => session.json("return Object.fromEntries([...document.querySelectorAll('#changePasswordPolicy li')].map(li => [li.dataset.rule, li.dataset.met]))");
        await session.fill("#changePasswordNew", "short");
        const weakPassword = await policyState();
        assertEq("a short new password leaves the length rule unmet", weakPassword.length, "false");
        assertEq("and the missing number unmet", weakPassword.number, "false");
        assertEq("and the missing symbol unmet", weakPassword.symbol, "false");
        assertEq("while a rule it does meet is shown met", weakPassword.lower, "true");
        await session.fill("#changePasswordNew", "BrowserTest1!x");
        const strongPassword = await policyState();
        assertEq("a password that satisfies the policy turns every rule met", Object.values(strongPassword).every(value => value === "true"), true);
        assertEq("and the checklist is the server's six rules", Object.keys(strongPassword).length, 6);
        await session.fill("#changePasswordNew", "");
        await session.click("#changePasswordModal [data-action='closeChangePasswordModal']");
        await session.waitForHidden("#changePasswordModal", 15000);
        assertEq("and it closes again", await session.visible("#changePasswordModal"), false);
    } else {
        skip("#btnChangePassword is not offered to this account");
    }

    const themeBefore = await session.json("return document.documentElement.dataset.theme || null");
    await session.click("#themeToggle");
    const themeAfter = await session.json("return document.documentElement.dataset.theme || null");
    assertTrue("the theme toggle changes the document theme", themeAfter !== themeBefore && themeAfter !== null, "the theme stayed " + JSON.stringify(themeBefore));
    await session.click("#themeToggle");
    assertEq("and clicking it again puts it back", await session.json("return document.documentElement.dataset.theme || null"), themeBefore);
    assertEq("no control in the walk was wired to a handler the dispatcher does not know", session.unhandledActions.length, warned);
    for (const modal of ["#approvalsModal", "#usersModal", "#importModal", "#auditModal"]) {
        if (!(await session.visible(modal))) continue;
        await session.json("const el = document.querySelector(" + JSON.stringify(modal) + "); const button = el.querySelector(\"[data-action^='close']\"); if (button) button.click(); return true;");
        await session.waitForHidden(modal, 15000).catch(() => {});
        assertEq(modal + " closes again", await session.visible(modal), false);
    }
    // ---- 8c. the narrow layout ---------------------------------------------------------------
    // Below the large breakpoint the sections collapse into the drawer the hamburger opens. The
    // controls are the same nodes either way -- one per item, never a copy -- so the ids, the
    // wiring and the counts stay the same and only the placement changes.
    step("the narrow layout");
    await session.send("browsingContext.setViewport", { context: session.context, viewport: { width: 480, height: 900 } });
    await session.waitFor("window.innerWidth <= 500", "the narrow viewport to apply", 15000);
    await session.waitFor("[...document.querySelectorAll('#mobileNav [data-nav-item]')].length > 0", "the sections to move into the drawer", 15000);
    pass("the sections move into the drawer on a narrow window");
    assertEq("and the header's own row no longer carries them", await session.json("return document.querySelectorAll('#primaryNav [data-nav-item]').length"), 0);
    assertTrue("the hamburger is offered", await session.visible("#btnMobileNav"), "#btnMobileNav is hidden");
    const drawerPanel = await openHeaderMenuFor("#btnAipLedger");
    assertEq("and it opens the drawer", drawerPanel, "mobileNav");
    await session.waitForVisible("#mobileNav", 15000);
    assertIncludes("the drawer names every section", await session.text("#mobileNav"), "Finance & Reports");
    await session.click("#btnAipLedger");
    await session.waitForVisible("#ledgerDashboardView", 25000);
    assertEq("a control in the drawer switches the view", await session.json("return [...document.querySelectorAll('[id$=View]')].filter(el => !el.classList.contains('hidden')).length"), 1);
    assertEq("and the drawer closes behind it", await session.visible("#mobileNav"), false);
    await session.send("browsingContext.setViewport", { context: session.context, viewport: null });
    await session.waitFor("window.innerWidth > 1024", "the wide viewport to come back", 15000);
    await session.waitFor("document.querySelectorAll('#primaryNav [data-menu-trigger]').length === 3", "the header's menus to return", 15000);
    pass("and the header's menus return when the window widens again");

    const openViews = await session.json("return [...document.querySelectorAll('[id$=View]')].filter(el => !el.classList.contains('hidden')).map(el => '#' + el.id)");
    assertEq("exactly one dashboard view is on screen after the walk", openViews.length, 1);

    // ---- 9. the comparison report in the hub -----------------------------------------------
    // The report the movement columns belong to, read the way a planner reads it: the pair comes
    // from the year on screen and the comparison year offered beside it, and the row carries what
    // each year released, obligated and used.
    step("the fiscal-year comparison in the reports hub");
    await session.click("#btnReports");
    await session.waitForVisible("#reportsView", 25000);
    await session.click("[data-action='selectReport'][data-arg='fiscal_comparison']");
    await session.waitFor("document.getElementById('reportTitle').textContent.includes('FY " + BASE_YEAR + " → FY " + OPENED_YEAR + "')", "the comparison to build for the year on screen", 25000);
    pass("the hub builds the pair the year picker is on");
    await session.waitFor("document.querySelectorAll('#reportRows tr').length > 0", "the comparison table to fill", 25000);
    const reportHeader = await session.text("#reportHead");
    assertIncludes("the table carries a released column for each year", reportHeader, "Released");
    assertIncludes("and the utilization movement, in points", reportHeader, "Utilization Change (pp)");
    const reportBody = await session.text("#reportRows");
    if (canRecordPerformance) {
        assertIncludes("the office row shows the released amount that was recorded", reportBody, "1,000.00");
        assertIncludes("and the obligation beside it", reportBody, "500.00");
        assertIncludes("with the utilization the two make up", reportBody, "50.00%");
    } else {
        skip("the released and obligated columns need annual figures from the monitoring role, which this run account cannot record");
    }
    assertIncludes("and a dash where the later year released nothing to measure against", reportBody, "—");

    // ---- 9b. a read that fails is a failure, not a lost session -----------------------------
    // The shell used to send every failed load to login.php, and login.php -- with a session that
    // is perfectly valid -- answers by redirecting straight back to app.php, which fails the same
    // way: an endless loop with nothing on screen to explain it. That is what a single unreadable
    // table in the database looked like from the browser. A server fault is now reported in the
    // shell and the shell stays where it is.
    step("a read that fails is reported, not signed out");
    await session.json(`
        window.__aipFetch = window.fetch;
        window.fetch = (target, options) => String(target).includes("action=budgets")
            ? Promise.resolve(new Response(JSON.stringify({ error: "the budget service is down" }), { status: 500, headers: { "Content-Type": "application/json" } }))
            : window.__aipFetch(target, options);
        return true;
    `);
    await session.fill("#fiscalYearSelect", OPENED_YEAR);
    await session.waitFor("!document.getElementById('appLoadError').classList.contains('hidden')", "the shell to report the failed read", 25000);
    assertEq("the shell stays on the dashboard instead of bouncing to the sign-in page", await session.json("return location.pathname.endsWith('app.php')"), true);
    assertIncludes("and says which part could not be loaded", await session.text("#appLoadError"), "could not be read");
    assertIncludes("repeating the server's reason", await session.text("#appLoadError"), "the budget service is down");
    assertEq("while the session it is signed in with is untouched", await session.json("return document.getElementById('signedInUser').textContent.trim()"), "Browser Check");
    assertTrue("and the register it did load is still on screen", await session.has("#ledgerTableBody"), "#ledgerTableBody is missing");
    await session.json("window.fetch = window.__aipFetch; window.__aipFetch = null; return true;");
    await session.fill("#fiscalYearSelect", BASE_YEAR);
    await session.waitFor("document.getElementById('appLoadError').classList.contains('hidden')", "the notice to clear once a read works again", 25000);
    pass("and the next load that works clears the notice");

    // ---- 10. the page's own error surface --------------------------------------------------
    step("the page's own error surface");
    assertEq("no uncaught error reached the page during the whole run", session.pageErrors.length, 0);
    if (session.pageErrors.length) console.log("      " + session.pageErrors.join("\n      "));
    assertEq("and no handler was wired to an action the dispatcher does not know", session.unhandledActions.length, 0);
    assertEq("and every dialog the run met was answered", session.dialogErrors.length, 0);
    if (session.dialogErrors.length) console.log("      " + session.dialogErrors.join("; "));
    if (session.consoleErrors.length) {
        // Reported rather than failed: a blocked CDN asset or a blocked chart is the environment's
        // business, not the application's wiring, and the run must not fail for it.
        console.log("  [note] " + session.consoleErrors.length + " console error(s) were logged, none of them an uncaught page error:");
        for (const message of session.consoleErrors.slice(0, 5)) console.log("         " + message.slice(0, 140));
    }

    // ---- 9. deleting what the run created, through the interface ---------------------------
    step("deleting the probe through the interface");
    await session.click("#btnAipLedger");
    await session.waitForRow(REF_CODE);
    await session.click(rowButton("deleteEntry"));
    await session.waitFor("![...document.querySelectorAll('#ledgerTableBody tr')].some(r => r.textContent.includes(" + JSON.stringify(REF_CODE) + "))", "the probe row to disappear", 20000);
    pass("the delete button asks for confirmation and removes the row");
    assertIncludes("the confirmation names the reference code it is about to delete", session.lastPrompt(), REF_CODE);
} catch (error) {
    fail("the run reached its end", error.message);
    // A run that dies part-way has to show what the page said on the way out: an uncaught error
    // or a console error is usually the only trace of what really went wrong.
    if (session?.pageErrors.length) {
        console.log("  the page threw, in order:");
        for (const message of session.pageErrors) console.log("    " + message.slice(0, 200));
    }
    if (session?.consoleErrors.length) {
        console.log("  console errors before the failure:");
        for (const message of session.consoleErrors.slice(-6)) console.log("    " + message.slice(0, 200));
    }
    if (session?.unhandledActions.length) {
        console.log("  unhandled actions before the failure:");
        for (const message of session.unhandledActions.slice(-6)) console.log("    " + message.slice(0, 200));
    }
} finally {
    // Everything the run created, removed in the shape tests/smoke.sh uses: the probe rows and
    // their events, the account with its audit and throttle rows, the fiscal year it opened when
    // that year was not already there, and the status and active year it displaced. The register
    // row is deleted through the interface above, so a row left for cleanup means the run failed
    // part-way, not that cleanup gave up.
    try {
        if (prepared) php(`
            require $argv[1] . "/config.php";
            $state = json_decode(file_get_contents($argv[2]), true);
            $refCode = $argv[3];
            $db = ledger_database_connection();
            // Only rows this suite owns are touched, identified by the namespace its reference
            // codes live in: an earlier run that crashed before its own cleanup is swept by the
            // next one, while an operator's rows -- even in a year this run opened -- are never
            // deleted on a wildcard alone.
            $find = $db->prepare('SELECT ledger_entry_identifier FROM ledger_entries WHERE ledger_entry_data LIKE ?');
            $find->execute(['%"aipRefCode":"BROWSER-UI-%']);
            $purgeEntry = $db->prepare('DELETE FROM review_events WHERE entry_identifier = ?');
            $purgeFeed = $db->prepare('DELETE FROM ledger_events WHERE entry_identifier = ?');
            $purgeRow = $db->prepare('DELETE FROM ledger_entries WHERE ledger_entry_identifier = ?');
            $owned = $find->fetchAll(PDO::FETCH_COLUMN);
            // The drafts the carry-forward walk created carry the reference codes of whatever was
            // in the finished year, so they are named by the id the run recorded rather than by a
            // wildcard: a row an operator owned is never removed by pattern.
            foreach ((array)($state["carryDraftIds"] ?? []) as $carriedId) {
                $owned[] = (string)$carriedId;
            }
            foreach ($owned as $id) {
                $purgeEntry->execute([$id]);
                $purgeFeed->execute([$id]);
                $purgeRow->execute([$id]);
            }
            $findUser = $db->prepare("SELECT user_identifier FROM users WHERE username = ?");
            $findUser->execute(["${ACCOUNT}"]);
            $userId = (int)($findUser->fetchColumn() ?: 0);
            if ($userId > 0) {
                $db->prepare("DELETE FROM approval_requests WHERE requested_by = ?")->execute([$userId]);
                $db->prepare("DELETE FROM ledger_events WHERE actor_user_identifier = ?")->execute([$userId]);
            }
            $db->prepare("DELETE FROM audit_logs WHERE username = ?")->execute(["${ACCOUNT}"]);
            $db->prepare("DELETE FROM login_attempts WHERE username = ?")->execute(["${ACCOUNT}"]);
            $db->prepare("DELETE FROM users WHERE username = ?")->execute(["${ACCOUNT}"]);
            if ((int)($state["openedYearExisted"] ?? 1) === 0) {
                $db->prepare("DELETE FROM fiscal_years WHERE fiscal_year = ?")->execute([${OPENED_YEAR}]);
            }
            $restore = (int)($state["activeYear"] ?? 0);
            if ($restore >= 1900) {
                $db->exec("UPDATE fiscal_years SET is_active = 0 WHERE is_active = 1");
                $db->prepare("UPDATE fiscal_years SET is_active = 1 WHERE fiscal_year = ?")->execute([$restore]);
                // A year the run closed goes back to the status it was found in: the freeze is a
                // deliberate decision an operator makes, never something a test run leaves behind.
                $db->prepare("UPDATE fiscal_years SET status = ? WHERE fiscal_year = ?")->execute([(string)($state["activeYearStatus"] ?? "OPEN"), $restore]);
            }
        `);
    } catch (error) {
        console.log("  [FAIL] the database could not be put back as it was -- " + error.message);
        failures.push("the database could not be put back as it was");
    }
    try { session?.close(); } catch { /* already closed */ }
    stopBrowser(browser);
    if (!KEEP) rmSync(WORK, { recursive: true, force: true });
    else console.log("  [note] AIP_KEEP=1: leaving " + WORK);

    console.log("");
    if (failures.length === 0) {
        console.log("All " + checks + " browser checks passed.");
        process.exit(0);
    }
    console.log(failures.length + " of " + checks + " browser checks failed:");
    for (const failure of failures) console.log("  - " + failure);
    process.exit(1);
}
