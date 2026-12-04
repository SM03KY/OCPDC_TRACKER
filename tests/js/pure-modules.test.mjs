// Node tests for the dependency-free modules the browser and the CSV exports share.
// Run with: node --test tests/js/
import test from "node:test";
import assert from "node:assert/strict";

import { escapeHTML, formatCurrency, formatTimestamp } from "../../assets/js/format.js";
import { buildCsv, csvEscape, parseCsv } from "../../assets/js/csv.js";
import {
  getBudgetUtilization,
  getEditablePhysicalIndicators,
  getExecutiveBudgetAnnualAmount,
  getExecutiveBudgetRecapCategories,
  getPhysicalMonitoringRows,
  orderExecutiveBudgetRecapEntries,
  parsePerformanceIndicators
} from "../../assets/js/budget.js";

test("escapeHTML neutralises every HTML metacharacter", () => {
  assert.equal(escapeHTML(`<script>"x"&'y'</script>`), "&lt;script&gt;&quot;x&quot;&amp;&#39;y&#39;&lt;/script&gt;");
});

test("escapeHTML renders null and undefined as an empty string", () => {
  assert.equal(escapeHTML(null), "");
  assert.equal(escapeHTML(undefined), "");
});

test("escapeHTML leaves safe text and numbers untouched", () => {
  assert.equal(escapeHTML("Office of the City Health Officer"), "Office of the City Health Officer");
  assert.equal(escapeHTML(42), "42");
});

test("formatCurrency uses a peso sign and two decimals", () => {
  assert.equal(formatCurrency(1234.5), "₱1,234.50");
  assert.equal(formatCurrency("0"), "₱0.00");
});

test("formatCurrency treats a non-numeric value as zero", () => {
  assert.equal(formatCurrency(null), "₱0.00");
  assert.equal(formatCurrency("not a number"), "₱0.00");
});

test("formatTimestamp renders an em dash when there is no value", () => {
  assert.equal(formatTimestamp(""), "—");
  assert.equal(formatTimestamp(null), "—");
  assert.equal(formatTimestamp(undefined), "—");
});

test("formatTimestamp parses both the server and ISO forms", () => {
  const fromSql = formatTimestamp("2026-10-10 08:15:00");
  const fromIso = formatTimestamp("2026-10-10T08:15:00.000Z");
  assert.notEqual(fromSql, "—");
  assert.notEqual(fromSql, "2026-10-10 08:15:00");
  assert.notEqual(fromIso, "—");
});

test("formatTimestamp returns unparseable input verbatim", () => {
  assert.equal(formatTimestamp("not a date"), "not a date");
});

test("budget utilization totals posted allocations and registered obligations by category", () => {
  const result = getBudgetUtilization([
    {
      status: "POSTED",
      psAmount: 100,
      mooeAmount: 50,
      cpdoRegister: { indexes: [
        { category: "psAmount", obligations: [{ amount: 25 }, { amount: 5 }] },
        { category: "mooeAmount", obligations: [{ amount: 10 }] },
      ] },
    },
    {
      status: "DRAFT",
      psAmount: 900,
      cpdoRegister: { indexes: [{ category: "psAmount", obligations: [{ amount: 400 }] }] },
    },
  ]);
  assert.deepEqual(result.map(({ budget, obligated }) => ({ budget, obligated })), [
    { budget: 100, obligated: 30 },
    { budget: 50, obligated: 10 },
    { budget: 0, obligated: 0 },
    { budget: 0, obligated: 0 },
  ]);
});

test("executive budget annual amount combines the four budget categories", () => {
  assert.equal(getExecutiveBudgetAnnualAmount({
    psAmount: 125,
    mooeAmount: "250.50",
    feAmount: 10,
    coAmount: 614.5,
  }), 1000);
  assert.equal(getExecutiveBudgetAnnualAmount({ psAmount: 50 }), 50);
});

test("executive budget recap shows only categories with positive amounts", () => {
  assert.deepEqual(
    getExecutiveBudgetRecapCategories([
      { psAmount: "100", mooeAmount: "250.50", feAmount: "0", coAmount: 25 },
      { psAmount: 0, mooeAmount: 0, feAmount: 0, coAmount: 0 },
    ]),
    [
      { key: "psAmount", label: "Personal Services" },
      { key: "mooeAmount", label: "Maintenance and Other Operating Expenses" },
      { key: "coAmount", label: "Capital Outlay" },
    ]
  );
  assert.deepEqual(getExecutiveBudgetRecapCategories([]), []);
});

test("executive budget recap follows source sheet row order when available", () => {
  const entries = [
    { id: "last", remarks: "Office-level appropriation; source Annual Budget, row 28." },
    { id: "first", remarks: "Office-level appropriation; source Annual Budget, row 4." },
    { id: "middle", remarks: "Office-level appropriation; source Annual Budget, row 16." },
  ];
  assert.deepEqual(
    orderExecutiveBudgetRecapEntries(entries).map(entry => entry.id),
    ["first", "middle", "last"]
  );
  const mixedSources = [entries[0], { id: "other", remarks: "Office-level appropriation; source Other Sheet, row 2." }];
  assert.deepEqual(orderExecutiveBudgetRecapEntries(mixedSources), mixedSources);
});

test("csvEscape always quotes and doubles embedded quotes", () => {
  assert.equal(csvEscape("plain"), '"plain"');
  assert.equal(csvEscape('he said "hi"'), '"he said ""hi"""');
  assert.equal(csvEscape(null), '""');
});

test("buildCsv joins rows with CRLF and escapes every cell", () => {
  const csv = buildCsv([["AIP Ref Code", "Project"], ["1000-001", 'Station, "North"']]);
  assert.equal(csv, '"AIP Ref Code","Project"\r\n"1000-001","Station, ""North"""');
});

test("buildCsv output survives a plain split on the header line", () => {
  const csv = buildCsv([["a", "b"], ["1", "2"]]);
  assert.deepEqual(csv.split("\r\n"), ['"a","b"', '"1","2"']);
});

test("parseCsv reads quoted commas, escaped quotes, and multiline fields", () => {
  assert.deepEqual(parseCsv('\uFEFFAIP,Description\r\n1,"Clinic, ""North""\nwing"\r\n'), [
    ["AIP", "Description"],
    ["1", 'Clinic, "North"\nwing'],
  ]);
});

test("parsePerformanceIndicators splits semicolon-separated indicators cleanly", () => {
  assert.deepEqual(parsePerformanceIndicators(""), []);
  assert.deepEqual(
    parsePerformanceIndicators("No. of capacity building conducted"),
    ["No. of capacity building conducted"]
  );
  assert.deepEqual(
    parsePerformanceIndicators("No. of non-conforming projects; No. of meetings convened ; "),
    ["No. of non-conforming projects", "No. of meetings convened"]
  );
});

test("getPhysicalMonitoringRows emits one row per performance indicator instead of project title", () => {
  const withSavedIndicators = {
    id: "aip-5",
    aipRefCode: "1000-2-01-OCPDC-5",
    ppaDescription: "Conduct of capacity building for the City Planning Team",
    status: "POSTED",
    physicalPerformance: {
      Q1: { target: 3, actual: 2 },
      Q2: { target: 1, actual: 0 },
      Q3: { target: 1, actual: 1 },
      Q4: { target: "", actual: "" },
      remarks: "",
      indicators: [
        {
          label: "No. of capacity building conducted",
          Q1: { target: "1", actual: "1" },
          Q2: { target: "1", actual: "" },
          Q3: { target: "1", actual: "1" },
          Q4: { target: "", actual: "" }
        },
        {
          label: "No. of training briefs submitted",
          Q1: { target: "2", actual: "1" },
          Q2: { target: "", actual: "" },
          Q3: { target: "", actual: "" },
          Q4: { target: "", actual: "" }
        }
      ]
    }
  };
  const savedRows = getPhysicalMonitoringRows(withSavedIndicators, { includeEmptyEditable: true });
  assert.equal(savedRows.length, 2);
  assert.equal(savedRows[0].label, "No. of capacity building conducted");
  assert.equal(savedRows[0].hasIndicator, true);
  assert.equal(savedRows[0].quarters.Q1.target, "1");
  assert.equal(savedRows[0].quarters.Q3.target, "1");
  assert.equal(savedRows[0].entry.id, "aip-5");
  assert.equal(savedRows[1].label, "No. of training briefs submitted");
  assert.equal(savedRows[1].quarters.Q1.target, "2");

  const withDeclaredPiOnly = {
    id: "aip-13",
    aipRefCode: "1000-2-01-OCPDC-13",
    ppaDescription: "Honorarium for LZBA members",
    performanceIndicators: "No. of non-conforming projects; No. of meetings convened",
    status: "POSTED"
  };
  const declaredRows = getPhysicalMonitoringRows(withDeclaredPiOnly, { includeEmptyEditable: false });
  assert.deepEqual(declaredRows.map(row => row.label), [
    "No. of non-conforming projects",
    "No. of meetings convened"
  ]);
  assert.ok(declaredRows.every(row => row.hasIndicator && row.entry.id === "aip-13"));

  const withoutPi = {
    id: "aip-1",
    aipRefCode: "1000-2-01-OCPDC-1",
    ppaDescription: "General supervision and management of the Office of the City Planning and Development Coordinator",
    performanceIndicators: "",
    status: "POSTED"
  };
  assert.deepEqual(getPhysicalMonitoringRows(withoutPi, { includeEmptyEditable: false }), []);
  const editablePlaceholder = getPhysicalMonitoringRows(withoutPi, { includeEmptyEditable: true });
  assert.equal(editablePlaceholder.length, 1);
  assert.equal(editablePlaceholder[0].hasIndicator, false);
  assert.equal(editablePlaceholder[0].label, "");
  assert.equal(editablePlaceholder[0].entry.id, "aip-1");
});

test("getEditablePhysicalIndicators pre-populates declared performance indicators in the modal", () => {
  const prefilled = getEditablePhysicalIndicators({
    performanceIndicators: "No. of capacity building conducted"
  });
  assert.equal(prefilled.length, 1);
  assert.equal(prefilled[0].label, "No. of capacity building conducted");
  assert.equal(prefilled[0].Q1.target, "");

  const blank = getEditablePhysicalIndicators({});
  assert.equal(blank.length, 1);
  assert.equal(blank[0].label, "");
});
