# PIC rotation by MBSP staff number — design (short)

Follow-up to ADR-433 (workshop PRC-007). Approved by the owner on 2026-11-30:
"can be register on the spot, and only from same department".

## Intent

Perancang adds officers to a district's PIC rotation by typing their MBSP staff number, instead of
picking from a list of existing iNDECS accounts. iNDECS looks the officer up in the MBSP staff
directory, shows who it is, and on confirmation adds them, creating their iNDECS account if needed.

## Approaches

1. **Staff number + MBSP staff directory lookup (chosen).** Uses the "join_staff/staff" endpoint
   documented by JTMK, which returns name, post, department, service status, dates and email.
2. Staff number matched only against linked local accounts. Works offline but cannot register new
   officers, which the owner asked for.
3. The GIS "aminfo" endpoint. Returns name and IC only: no email or department, so it cannot
   register accounts or enforce the department rule. Rejected.

## Design

- Rotation card: field *No. kakitangan* + **Semak**. iNDECS shows name, post, MBSP department and
  status. **Tambah ke giliran** confirms. The add step queries MBSP again server-side; nothing from
  the preview is trusted.
- Department rule: the officer's MBSP department code (`KODJABATANSTAFF`) must equal JPBD's code.
  JPBD's code is `MBSP_STAFF_DIRECTORY_JPBD_CODE` when set; otherwise it is learned from a reference
  officer named by the owner (`MBSP_STAFF_DIRECTORY_REF_JPBD`, one serving officer's staff number;
  also set for JBANG, JLAND and JKEJ for later use), cached 12 hours. With neither, or a reference
  officer who is no longer serving, adding is refused with a message. The department never comes
  from the person doing the adding.
- Status rule: MBSP status description must be AKTIF (the code `1` is used only when there is no
  description), and the end date (`TRKBERHENTISTAFF`), when given, must be readable and not passed.
- Existing account linked to that staff number: must be an active JPBD staff account, then added.
  An account in another iNDECS department is refused and referred to the admin.
- No linked account: a new JPBD staff account is created with role `planning_officer`, the MBSP
  name and email, the staff number linked, no local password (staff sign in through MBSP), audited
  as `staff_account_registered_from_mbsp`. When MBSP has no e-mail for the officer, the planner types the
  official address (must end with @mbsp.gov.my); it is saved unverified and the audit records
  `email_source: typed_by_planner`. An MBSP e-mail, when present, always wins. If the email already belongs to another account the
  add is refused and referred to the admin (`staff:link`).
- The usual PIC check (`PicRotationService::canServe`) still applies before the officer is added.
- Privacy: IC numbers (`NOKPSTAFF`, `NOIC`) are dropped as soon as the reply is parsed: never
  stored, flashed, logged or shown. Response bodies are never logged.
- Credentials live only in `.env` (`MBSP_STAFF_DIRECTORY_*`), blank in `.env.example`. The
  documented credentials belong to the Enforcement system; ICT should issue iNDECS its own before
  production.
- The old "pick an officer" dropdown and its `add_user_id` field are removed; existing rotation
  editing (order, active, remove) is unchanged.
- Adds are serialised with advisory locks on staff number, e-mail and district; MBSP is called
  before the transaction. A lost race is reported as a message, not an error page.

## Not covered

Live verification against MBSP (the intranet is unavailable on 2026-11-30); tests use simulated
replies. District is not set on new accounts.
