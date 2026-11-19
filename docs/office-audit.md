# Office identity audit

Phase B of `IMPLEMENTATION_PLAN_2.md`. The canonical office code decides three things at once:
which department encoder may edit a row, what a new reference code embeds, and how every report
groups. It is derived from the free-text office name on the row, so a wrong derivation is silent.

## What changed

`offices.php` used to declare 29 offices and two aliases that pointed two separate departments at a
third:

| typed | used to resolve to | now resolves to |
| --- | --- | --- |
| `cpd` | CPDO | CPD |
| `ocpdc` | CPDO | OCPDC |
| `cpdo` | CPDO | CPDO |

CPD, OCPDC and OCPDO are three distinct departments in the owner's structure, so the two alias
entries were deleted and each department was added to the list with its own code. A typed code now
resolves to its own office, and the resolver refuses to answer at all when a spelling could belong
to more than one office (a title shared by two offices no longer matches either of them).

**The titles of the three added offices are provisional.** No FY 2026 workbook sheet, CSV export or
fixture in this repository names them, so guessing an official title would just move the error. The
code is appended to each title to keep it unambiguous; replace the title — never the code — once the
official name is confirmed. This is the one part of Phase B that needs the owner's confirmation.

| code | title used now | sector |
| --- | --- | --- |
| CPD | City Planning and Development (CPD) | General Public |
| OCPDC | Office of the City Planning and Development Coordinator (OCPDC) | General Public |
| OCPDO | Office of the City Planning and Development Officer (OCPDO) | General Public |

## The 32-office list

| code | title | sector |
| --- | --- | --- |
| CMO | Office of the City Mayor | General Public |
| OCVM.SP | Office of the City Vice-Mayor & Sangguniang Panlungsod | General Public |
| OSS | Office of the Secretary to the Sanggunian | General Public |
| CAdmin | Office of the City Administrator | General Public |
| OCHRMO | Office of the City Human Resources Management Officer | General Public |
| CPDO | Office of the City Planning and Development Coordinator | General Public |
| CPD | City Planning and Development (CPD) — provisional | General Public |
| OCPDC | Office of the City Planning and Development Coordinator (OCPDC) — provisional | General Public |
| OCPDO | Office of the City Planning and Development Officer (OCPDO) — provisional | General Public |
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
| OCENRO | Office of the City Environment and Natural Resources Officer | Economic |
| OCE | Office of the City Engineer | Economic |
| LCGH | Laoag City General Hospital | Social Services |
| LCPMCC | Laoag City Public Market and Commercial Complex | Economic |
| LCSH | Laoag City Slaughterhouse | Economic |

## Workbook abbreviations (19)

Every key is stored normalised (lower case, letters and digits only). An alias is a single hop to a
canonical code: it may repeat a code's own spelling (`oacct` for `OAcct`) but never redirect one
office's spelling to another office.

| alias | office | alias | office | alias | office |
| --- | --- | --- | --- | --- | --- |
| ocm | CMO | ocmcsu | CMO | ocmcdo | CMO |
| ocmdps | CMO | ocmabeu | CMO | ocvmosp | OCVM.SP |
| obo | OCBO | oacct | OAcct | ocacct | OAcct |
| ocv | OCVET | oicto | OCICTO | ocpdao | PDAO |
| cenro | OCENRO | ceo | OCE | gso | OCGSO |
| cgso | OCGSO | ogso | OCGSO | cto | OCTO |
| oca | CAdmin | | | | |

## How a spelling resolves

`aip_find_office()` tries, in order, and stops at the first step that answers:

1. A blank input resolves to nothing.
2. The whole input equals an office **code**, ignoring case (`ocbo`, `CPDO`, `OCPDC`).
3. The normalised input is a workbook **alias** key (`ocm`, `gso`).
4. The normalised input equals a normalised **code** (`ocm-csu` → `ocmcsu`).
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
/opt/lampp/bin/php tools/office_audit.php
```

Read-only: it opens the database, prints the list, the alias table, every account, and every row
whose stored code contradicts what its own free text derives, then exits 1 if it found any
contradiction. Run it after any import and before publishing. Result at the time of writing:

```
32 canonical offices, 32 seeded rows, 19 aliases resolving correctly
ledger rows: 0, obligation requests: 0, executive budget rows: 0
Office identity is consistent: no stored code contradicts the canonical list.   (exit 0)
```

## What this phase does not fix

- `executive_budget_entries` keeps free text and no office code, so the budget report can still
  treat two spellings of one office as two offices. Phase D adds the code column.
- The `offices` table now holds 32 rows; a database migrated before this change still holds 29
  until `php migrate.php` runs (`32 offices synchronised`).
- The smoke suite is still red for the role-mapping reasons recorded in `docs/gate-triage.md`; it
  is not evidence about office identity either way.
