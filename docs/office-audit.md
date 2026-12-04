# Office identity audit

Phase B of `IMPLEMENTATION_PLAN_2.md`. The canonical office code decides three things at once:
which department encoder may edit a row, what a new reference code embeds, and how every report
groups. It is derived from the free-text office name on the row, so a wrong derivation is silent.

## Authoritative office directory

`offices.php` and the `offices` seed in `annual_investment_program_ledger.sql` follow the supplied
29-office workbook. Its "Sheet Acronym" is the canonical code; the separate AIP reference-code
acronyms are input aliases only.

| sheet code | official office title | sector |
| --- | --- | --- |
| CMO | Office of the City Mayor | General Public |
| OCVM.SP | Office of the City Vice-Mayor & Sangguniang Panlungsod | General Public |
| OSS | Office of the Secretary to the Sanggunian | General Public |
| CAdmin | Office of the City Administrator | General Public |
| OCHRMO | Office of the City Human Resources Management Officer | General Public |
| CPDO | Office of the City Planning and Development Coordinator | General Public |
| OCBO | Office of the City Budget Officer | General Public |
| OCT | Office of the City Treasurer | General Public |
| OAcct | Office of the City Accountant | General Public |
| OCCR | Office of the City Civil Registrar | General Public |
| OCGSO | Office of the City General Services Officer | General Public |
| OCAss | Office of the City Assessor | General Public |
| OCICTO | Office of the City Information and Communications Technology Officer | General Public |
| OCMAO | Office of the City Communications and Media Affairs Officer | General Public |
| OCLO | Office of the City Legal Officer | General Public |
| OCCAO | Office of the City Community Affairs Officer | General Public |
| OCHO | Office of the City Health Officer | Social Services |
| PopCom | Office of the City Population Officer | Social Services |
| OCSWDO | Office of the City Social Welfare and Development Officer | Social Services |
| OCDRRMO | Office of the City Disaster Risk Reduction and Management Officer | General Public |
| PDAO | Office of the City Persons with Disability Affairs Office | Social Services |
| OCAg | Office of the City Agriculturist | Economic |
| OCTO | Office of the City Tourism Officer | Economic |
| OCVET | Office of the City Veterinarian | Economic |
| OCENRO | Office of the City Environmental and Natural Resources Officer | Economic |
| OCE | Office of the City Engineer | Economic |
| LCGH | Laoag City General Hospital | Social Services |
| LCPMCC | Laoag City Public Market and Commercial Complex | Economic |
| LCSH | Laoag City Slaughterhouse | Economic |

### AIP reference-code acronyms

Aliases are normalized to lower case letters/digits and resolve directly to the sheet code.

| reference acronym | sheet office |
| --- | --- |
| OCM | CMO |
| OCVM/SPO, OCVM/OSP | OCVM.SP |
| OCA | CAdmin |
| OCAcct | OAcct |
| CCR, OCCR | OCCR |
| OCPDC | CPDO |
| CPD | PopCom |
| CPDAO | PDAO |
| OCV | OCVET |

`CPD` and `OCPDC` are not standalone sheet offices. `OCPDO` is not listed. Existing `OCPDC`
database assignments are migrated to CPDO. Existing CPD/OCPDO ledger and user assignments are
cleared rather than guessed; CPDO administrators can repair the resulting unassigned ledger rows.
An old office row is retained but excluded from selectors only when an obligation request still
references it.

## How a spelling resolves

`aip_find_office()` tries, in order, and stops at the first step that answers:

1. A blank input resolves to nothing.
2. The whole input equals an office **code**, ignoring case (`ocbo`, `CPDO`).
3. The normalised input is a listed AIP reference-code **alias** (`ocm`, `ocpdc`).
4. The normalised input equals a normalised **code**.
5. The normalised input equals a normalised **title**, but only if exactly one office owns that
   title — a title two offices share answers nothing.
6. The input is a collaboration row (`A / B`, `A, B`, `A & B`, `A and B`): the first part that
   resolves wins (`OCICTO, DPS` → OCICTO, `DILG / OCM` → CMO).
7. The normalised input (8+ characters) is contained in, or contains, exactly one office **title**
   that is not shared (`City Health Officer`, `Office of the City Health Officer (Main)`).
8. Anything else resolves to nothing. There is deliberately no fuzzy or prefix fallback: a
   differently spelled title is refused and the write is rejected with a message naming the
   official list.

## Where an office is code and where it is text

| stored place | shape | how it is reconciled |
| --- | --- | --- |
| `ledger_entries.office_code` | canonical code | derived from `ledger_entry_data.officeDepartment` on every write |
| `ledger_entry_data.officeDepartment` | free text | the display name; the source of the derivation |
| `users.office_code` | canonical code | chosen from the list when the account is created |
| `obligation_requests.office_code` | canonical code | copied from the AIP entry, never from the request |
| `executive_budget_entries.implementing_office` | free text | **no code column yet** — Phase D |
| ledger department filter | was a display name | now the entry's `officeCode`, name only as a fallback for uncoded rows |
| project-monitoring and CPDO dashboard office filters | were display names | now the entry's `officeCode` (`officeFilterOptions()` / `entryOfficeKey()` in `ledger.js`) |

## Running the audit

```
php tools/office_audit.php
```

Read-only: it opens the database, prints the list, the alias table, every account, and every row
whose stored code contradicts what its own free text derives, then exits 1 if it found any
contradiction. Run it after any import and before publishing.

## What this phase does not fix

- `executive_budget_entries` keeps free text and no office code, so the budget report can still
  treat two spellings of one office as two offices. Phase D adds the code column.
- The `offices` table may retain a retired CPD/OCPDO row when an existing obligation request
  references it. Such a row is deliberately hidden from the runtime office directory.
- The HTTP smoke suite has unrelated role-mapping failures documented in `docs/gate-triage.md`.
  The office-directory changes were verified by the PHP and JavaScript unit suites.
