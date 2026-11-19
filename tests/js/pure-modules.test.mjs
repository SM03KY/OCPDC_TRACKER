// Node tests for the dependency-free modules the browser and the CSV exports share.
// Run with: node --test tests/js/
import test from "node:test";
import assert from "node:assert/strict";

import { escapeHTML, formatCurrency, formatTimestamp } from "../../assets/js/format.js";
import { buildCsv, csvEscape, parseCsv } from "../../assets/js/csv.js";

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
