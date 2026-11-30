# Workshop PRC-005: Perancang dashboard — design (short)

Status: draft for owner approval, 2026-11-30.

## Intent

Perancang asked (PRC-005) for the dashboard to show (1) applications split by type, (2) each OSC
meeting with the papers presented and each paper's status, and (3) the status of every application
still in process. Today the Perancang dashboard shows only totals by status, recent registrations
and tasks.

## Owner decisions (2026-11-30)

- "Jenis permohonan" means Kategori KM (Pembangunan Baharu, Pindaan, Penamaan Taman dan Jalan,
  Bantahan Awam...).
- A meeting shows the papers of all departments, not only Perancang.

## Approaches

1. **Dashboard panels plus two Perancang pages (chosen).** The dashboard keeps its current panels
   and gains three compact panels, each linking to a full page: a Kategori KM table, the latest OSC
   meetings, and in-process applications by stage. Full lists live on `/perancang/mesyuarat-osc`
   and `/perancang/dalam-proses`.
2. Everything on the dashboard. Rejected: about 1,200 historical meetings and 800+ in-process PKMs
   make one page slow and hard to read.
3. A separate reporting module. Rejected: more than asked; Perancang wants it where they work.

## Design

**1. By Kategori KM (dashboard panel).** One row per category with counts: in process,
approved, rejected, other (withdrawn, closed), total. Same scope as the dashboard today
(`visibleTo`, no technical duplicates). Counts link to the PKM list where it can filter by
category; otherwise plain numbers.

**2. OSC meetings.** A meeting is identified by committee, meeting number and date. Sources:
- Historical: the PKM's recorded committee, meeting number and date (from MJKP and the briefs),
  about 4,600 PKMs in about 1,200 meetings. Only PKM carries this history.
- Current: meetings in the iNDECS OSC meeting module, with their agenda items from every
  department.

`/perancang/mesyuarat-osc` lists meetings newest first, filterable by year and committee, with the
number of papers and a status breakdown (approved, rejected, returned for amendment, in process).
Opening a meeting lists its papers: department, reference, title, Kategori KM or type, and status.
A paper links to its record only when the user can already open that record; other departments'
papers show their summary line only. The dashboard shows the five latest meetings.

**3. In process.** `/perancang/dalam-proses` lists PKMs not yet decided (not approved, rejected,
withdrawn or closed), within the user's scope: reference, title, Kategori KM, stage, PIC, target
date with working days used or overdue (ADR-433 timer), and open department referrals (ADR-434).
Filters: stage, Kategori KM, PIC, overdue only. The dashboard shows counts per stage, each linking to
the filtered list.

## Left to the builder

Layout within the design tokens, normalising committee names (MPSP/MBSP variants are kept as
recorded), and pagination size.

## Not covered

Bangunan, Kejuruteraan and Landskap dashboards; charts; decisions recorded by the OSC meeting
module beyond what agenda items and application status already hold.
