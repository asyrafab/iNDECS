# Borang J cutover from PRC-008

Borang J (design: `docs/superpowers/specs/2026-12-08-borang-j-condition-followup-design.md`) replaces the
PRC-008 "Lulus dengan pindaan" follow-up ([ADR-437](../adr/ADR-437-approval-with-amendments.md), superseded).
The PRC-008 hourly job and its form are gone; follow-ups that were still open at deployment are moved to
Borang J by a one-off command.

## Deployment

After backing up the target database, run from the iNDECS root with the correct environment configuration:

```sh
php artisan migrate --force
php artisan pkm:borang-j-cutover
```

Run the cutover straight after the migration. Until it has run, an officer cannot start a Borang J
follow-up by hand on a PKM that still has an open PRC-008 follow-up: the page shows "PKM ini masih
mempunyai tindakan susulan PRC-008 yang belum dipindahkan ke Borang J. Jalankan pemindahan dahulu."
(A NADI decision is not blocked; see "skipped" below.)

The command prints `converted`, `returned_items` and `skipped`. It is safe to run again: a PRC-008 row
that was already moved is no longer open (its state is `dipindahkan`), so a second run reports
`converted: 0` and changes nothing.

## What the cutover does

For each open PRC-008 follow-up (`menunggu_mesyuarat`, `dalam_agenda`, `perlu_manual`, `disyorkan_tolak`):

- A Borang J follow-up is created with one condition item holding the old amendment text and the old
  decision date and meeting number. No actor is recorded; the application status is left as it is.
- Deadline: the later of decision + 115 days and the date of the second OSC meeting after today (four
  weeks from today when fewer than two meetings are scheduled), so nothing turns overdue on day one.
  A `disyorkan_tolak` row keeps no grace: its deadline is the original decision + 115 days (yesterday
  if those days have not run out), so it becomes and stays "Disyorkan tarik balik".
- Its PRC-008 agenda papers on meetings whose agenda is not yet published (`draft`) are returned with
  the reason "Digantikan oleh Borang J" (counted in `returned_items`). Papers on published agendas stay
  and are decided under the old flow.
- The PRC-008 row is closed as `dipindahkan` ("Dipindahkan ke Borang J"). It and its rounds remain
  readable on the PKM page under "Sejarah PRC-008".

## Skipped rows

`skipped` counts PRC-008 rows that were **not** converted because the PKM already has an open Borang J
follow-up (for example one started by a NADI decision before the cutover ran). Such a row stays open in
its PRC-008 state; nothing is lost. Check each skipped PKM: when the Borang J follow-up already covers the
same conditions, nothing more is needed. A later run converts the row once that Borang J follow-up has
closed. List the open PRC-008 rows with:

```sql
SELECT f.id, f.application_id, f.state, f.decided_on
FROM perancang.pkm_amendment_followups f
WHERE f.state IN ('menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak');
```
