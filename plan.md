# Form-First GovPlan Completion Plan

## Summary

Evolve the existing PHP/MySQL application rather than rebuild it. The AIP form remains the only encoding interface and source of truth; no Drive, document repository, spreadsheet editor, or XLSX workflow will be carried over from the old prototype.

Complete the system around that core with fiscal-year management, a structured review lifecycle, a reports hub, and a modular front end.

## Key Changes

- Add `fiscal_years` with one active year; migrate all existing ledger and budget records to FY 2026.
  - Scope AIP entries, Executive Budget entries, CPDO obligations, analytics, approvals, imports, exports, and reports to a fiscal year.
  - Default forms and views to the active year, with authorized users able to select historical years.
  - Enforce AIP reference-code uniqueness within a fiscal year and prevent budget/obligation links across years.

- Make the AIP form-led workflow the primary encoder experience.
  - Rework navigation around: My Work, AIP Register, Review Inbox, Budget & Monitoring, Reports, Analytics, Administration.
  - Turn the current large AIP modal into a guided, sectioned form with saved drafts, clear field-level validation, progress/status, and a pre-submission review summary.
  - Keep CSV bulk import as an administrative intake tool, but direct normal encoding through forms.

- Extend the current lifecycle to `DRAFT → PENDING → POSTED`, plus `CHANGES_REQUESTED` and `REJECTED`.
  - Reviewers can approve/post, request changes, or reject; request-changes and rejection require a reason.
  - Encoders revise `CHANGES_REQUESTED` or `REJECTED` entries and resubmit without losing prior review history.
  - Add immutable review events/comments linked to AIP entries, including author, timestamp, action, optional message, revision, and prior/new status.
  - Preserve optimistic concurrency and enforce server-side office and role permissions for every transition.

- Separate operational concerns currently concentrated in `assets/js/main.js`.
  - Introduce small ES modules for API access, session/capability state, ledger/form state, review UI, budget/monitoring UI, reporting, and shared modal/notification behavior.
  - Keep the no-build deployment model and capability-driven rendering.
  - Extract reporting and review persistence from `ledger_store.php` into dedicated PHP modules while retaining one JSON API router.

- Add a Reports hub, backed only by posted data in the selected fiscal year and permitted office scope.
  - Provide printable HTML reports for the AIP register, project monitoring, Executive Budget recap, CPDO obligation register, and analytics/exceptions.
  - Provide matching CSV exports for data extraction.
  - Use print-specific styles so users can save browser-generated PDFs; do not generate XLSX or introduce spreadsheet editing.
  - Include report title, fiscal year, office scope, generation timestamp, totals, and no-data states.

- Extend the public API contract with fiscal-year selection, review history/comments, review decisions, and report data/print endpoints. Existing endpoints remain compatible where practical, defaulting omitted fiscal-year parameters to the active year.

## Test Plan

- Migration tests: FY 2026 backfill, active-year selection, cross-year link refusal, and year-scoped reference uniqueness.
- Domain/API tests: all lifecycle transitions, required reviewer reasons, comments, revision conflicts, office scoping, and unchanged authorization boundaries.
- Reporting tests: posted-only data, correct year/office totals, prohibited scope widening, printable report content, and CSV column/output checks.
- Front-end tests: form validation/progress helpers, API payload construction, status labels, and report/export helpers.
- Fix the existing PHP test warnings at `tests/run.php:256` while preserving the current passing assertions; rerun PHP, browser-module, and HTTP smoke suites.

## Assumptions

- FY 2026 is the migration baseline and becomes the initial active fiscal year.
- Existing roles and the Budget Office’s separate approval queue remain; the richer review thread applies to AIP form submissions.
- “Printable PDF” means browser print/save-to-PDF from server-rendered report pages, avoiding a new PDF dependency.
- Drive, file storage, workspaces, editable grids, and spreadsheet imports/exports from the old build remain out of scope.
