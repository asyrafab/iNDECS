# SOP review — what the official MBSP SOPs mean for iNDECS

Prepared 2026-12-09 from SOPs in SPHub e-QUALITY (classification **Dalaman**). Codebase compared: `main` at e4b111a.
Detail per SOP is in the notes alongside this file:

- [Perancang SOP 1: Kebenaran Merancang](perancang-bandar-sop-1-pkm.md)
- [Perancang SOP 2 & 3: Pecah Sempadan, Penamaan Taman/Jalan](perancang-bandar-sop-2-3-ps-ptj.md)
- [OSC SOP 1: Pertimbangan Pelan Pemajuan](osc-sop-1-pertimbangan-pelan.md)
- [OSC checklists: PKM 1A, PKM 1B, PL 1A, PS 1A](osc-checklists-pkm1a-pkm1b-pl1a-ps1a.md)
- [Landskap SOP 1, 2, 4 + attachments](landskap-sop-1-2-4.md)

**Not covered:**
- Bangunan: SPHub holds only 4 attachments and no main SOP document.
- Kejuruteraan: all 54 folders are empty in SPHub.
- Landskap's 29 operational SOPs and Pesuruhjaya Bangunan's 25 files: not pulled.

## 1. The picture in one paragraph

iNDECS has built the **edges** of development control well. That covers OSC intake and activation, completeness checks,
the eOSC agenda, the NADI meeting and decision, and Borang J condition follow-up. The **middle** of every SOP is not workflow yet.
The SOPs require these steps, but in iNDECS they exist only as imported historical data or not at all:
- neighbour notices;
- technical review and comments;
- tunai syarat letters;
- briefs with review and sign-off;
- decisions by the Datuk Bandar outside committee;
- approval letters;
- GIS plotting.

The SOPs also give the **official time limits, checklists, condition wording, fees and letter templates** that iNDECS currently
has as placeholders or doesn't have.

## 2. Official time limits (replace placeholders)

iNDECS's PKM timer uses unconfirmed placeholders: 60 days per category and +30 per add-on (`is_confirmed=false`). Referral reply timers
were left undecided in ADR-434. The SOPs give:

| Application / step | SOP limit | Source | iNDECS today |
|---|---|---|---|
| **PKM** (induk) | **73 days** from receipt | Perancang SOP 1; OSC SOP 1 | 60-day placeholder |
| PKM **technical referral** reply | **30 days**; Landskap must reply **3 days early** or an NCR is issued | OSC SOP 1; Landskap SOP 4 | No referral timer |
| Pecah Sempadan / Cantuman / Penyerahan & Pemberimilikan Semula | **50 days** (own application) | Perancang SOP 2; OSC SOP 1; PS 1(A) | +30 add-on |
| Penamaan Taman / Jalan / Bangunan | **60 days** (own application; 30 days is consultant time) | Perancang SOP 3 | +30 add-on |
| Pelan Landskap | **14 working days** (Landskap) **vs 42 days** (OSC) | Landskap SOP 1; OSC SOP 1 | No timer |
| Incomplete PL → cancellation | 4 days | Landskap SOP 2 | — |
| Pelan Bangunan | 50 days induk / 14 technical | OSC SOP 1 | — |
| Bangunan EVCB | 14 / 7 days, 7 technical | OSC SOP 1 | — |
| Kerja Tanah, Jalan & Parit | 50 days / 14 technical | OSC SOP 1 | — |
| Lampu Jalan (LJUP) | 33 days | OSC SOP 1 | — |
| OSC: refer to departments | **2 days** from printed copy | OSC SOP 1 KPI | 5-weekday PIC step |
| OSC: keputusan dasar | **3 days** after meeting | OSC SOP 1 KPI | — |
| Neighbour objection window | **21 days** after Notis Lot Berjiran | Perancang SOP 1 | — |
| Tree inventory plan (Tidak Sokong) | 14 days from letter | Landskap SOP 4 Lamp. 2 | — |
| Validity of approval | PL **24 months** | Landskap SOP 1 Lamp. 2 | KM: 1 year + extensions (ADR-436) |

**Counting differs.** Perancang and OSC count 1 day = 1,440 min (calendar). Landskap counts 1 day = 480 min (working).
The SOPs never say which applies to the totals.

## 3. Cross-cutting gaps (ranked by how many SOPs need them)

| # | Capability | Needed by | iNDECS today |
|---|---|---|---|
| 1 | **Brief → review → sign → decide chain** (officer drafts, PPPB reviews, PPB/TPPB signs) | Perancang 1, 2, 3; Landskap 1; OSC 2 | Brief fields only imported from old files |
| 2 | **Delegated decision by the Datuk Bandar** (outside committee) | Perancang 2 (PS); Landskap 1 (PL) | Decisions only through NADI / JK OSC |
| 3 | **Generated letters**: tunai syarat, cancellation (PL1), approval (PL3, PS), keputusan dasar, meeting invitation, Borang OSC 2 | Every SOP | Only LJUP letters exist (`LetterRenderer`) |
| 4 | **Condition banks** | Perancang (Tunai Syarat: exists), Landskap PKM comments (Lamp. 1–2), PL approval conditions a–v (PL2) | Perancang only |
| 5 | **Per-step and per-type timers** with an "akan sampai tempoh" list | OSC SOP 1 (Lampiran G report), all KPIs | One PKM due date |
| 6 | **Referral routing rules**: Landskap, Kejuruteraan, Penilaian, Kesihatan, Perbandaran, Pesuruhjaya Bangunan get **every** PKM; others by rule | OSC PKM 1A sections E–F | Officer sends; keyword alert for Landskap only |
| 7 | **Structured referral replies** with prepared / reviewed / confirmed sign-off and site-visit record | Landskap SOP 4 | Free-text reply + outcome |
| 8 | **Notis Lot Berjiran** (s.21(6)): generate, post, track delivery, site photo, 21-day window → JK Bantahan | Perancang SOP 1 | Imported data only |
| 9 | **PS and PTJ as their own application types**, linked to the parent KM | Perancang SOP 2, 3; PS 1(A) | PKM add-ons |
| 10 | **GIS charting (before) and plotting (after) approval** into the Master Plan | Perancang SOP 1, 2 | Boundary capture only |
| 11 | **Document checklists matching official forms** (PKM 1A: 19 items; iNDECS has 6 matching, 3 partial, 10 missing), with freshness ("within 6 months") and threshold conditions | OSC Lamp. 3–6; Landskap Lamp. 4 | 11 seeded PKM requirements; no CAD formats |
| 12 | **Fees and payment** (PBTPAY, bills by PT(B)) | Perancang 2, 3; Landskap 1; PKM 1A | PKM fee calc only; no Landskap fees; no payment link |
| 13 | **Tree data** (species, girth ≥ 0.8 m, keep / transplant / fell, tag serial) | OSC PKM 1A (s.35H Akta 172); Landskap Lamp. 2, 4 | Aggregate fields only (LAND-02) |
| 14 | **Name register** (approved taman / road / building names) | Perancang SOP 3 | — |
| 15 | **OSC 3.0 Plus integration**: SOPs still key comments and upload letters there | All | None (`docs/eosc/README.md`) |

## 4. Department-specific findings

**Perancang Bandar**
- The PKM flow stops at `FeeAssessment`. Nothing moves it to `PlanningAssessment`, and the NADI decision write-back doesn't set the final stage.
- SOP roles (PPB, TPPB, PPPB(K), Pen. Peg. PB(K), PT(F/N/P/B), PN, PA, STENO, GIS) don't exist. iNDECS has generic `planning_officer` / `senior_planning_officer`.
- A PS resubmission is a **new application on the same file**. An s.204D PS waits for the PKM approval plan to be signed.

**OSC**
- Processing-period table for all application types (section 2 above).
- JK OSC outcomes in the SOP: *lulus / tolak / lulus dengan pindaan*. NADI also has *tangguh*.
- Lampiran 7 (Borang OSC 3, handover of approved plans) was cancelled. Approved plans are handed over by each induk department.

**Landskap**
- The PL workflow stops at fee assessment (no brief, decision or letter, per LAND-03).
- An incomplete PL is **cancelled** (s.21C Akta 172), not returned for correction as iNDECS does.
- File series `MBSP/45/200-3/`. A PL depends on PKM (`MBSP/70`), Jalan & Parit (`MBSP/50`), Bangunan (`MBSP/40`) and the taman name approval.

## 5. Suggested order of work

1. **Confirm the time limits** (section 2) with Perancang, OSC and Landskap, then replace the placeholder timer values and set referral reply timers. Mostly configuration.
2. **Fix the PKM stage flow**: FeeAssessment → PlanningAssessment, and NADI decision → final stage. Small, and unblocks reporting.
3. **Seed document checklists from the official forms** (PKM 1A, PL 1A, PS 1A), with conditions and freshness. Allow `.dwg` / `.ppt`. Mostly data.
4. **Referral routing defaults + structured Landskap replies**, using the Lamp. 1–2 condition lists and the 3-level sign-off.
5. **Shared brief / sign-off / letter engine**: one build serving Perancang ulasan tunai syarat, PS, PTJ, Landskap PL2/PL3/PL1, and keputusan dasar. Builds on the LJUP letter renderer.
6. **Delegated DB decision path** (PS, PL).
7. **Notis Lot Berjiran + JK Mendengar Bantahan.**
8. **PS / PTJ as their own application types**, and a name register.
9. Tree inventory, GIS plotting, payments, OSC 3.0 Plus. Larger, and each depends on decisions outside the team.

## 6. Questions to take to each department

**Perancang Bandar**
1. Flat **73-day** PKM clock from receipt, replacing the per-category model? Track step allowances too?
2. Should iNDECS generate and track **Notis Lot Berjiran** (registered post, proof, 21-day window), or record outcomes only?
3. Who signs in iNDECS (PPB / TPPB)? Digital signature for ulasan letters and briefs?
4. Should **PS** and **PTJ** become separate applications linked to the KM? Route the PS decision to the **Datuk Bandar** in iNDECS?
5. Is there a master list of approved taman / road / building names?
6. Lampiran 6 of SOP 1: SPHub labels it "Brif JK OSC", but the SOP lists "PKM 5 Keputusan". Which is right? PTJ brief copies: 35 or 30?

**Unit OSC**
1. Processing periods: **working or calendar days**? What do EVCB's "14 / 7" mean?
2. Should iNDECS issue the **keputusan dasar** (Lamp. 9) and track the 3-day KPI?
3. Is "Lampiran G" (applications nearing their deadline) a fixed report format?
4. Is **tangguh** a real JK OSC outcome that the SOP should list?
5. Is PKM 1A Keluaran 4 (17.06.2025) current? PKM 1B cites "Borang PKM 2 / PKM 6". Is that an older numbering?
6. Tree parking-bay space: 1.5 × 2.5 m (PKM 1A) or 1.5 × 5.0 m (Landskap)?

**Landskap**
1. Pelan Landskap: **14 working days** or **42 days**?
2. Incomplete PL: **cancel** (new application) or **return** for correction?
3. Fee: **category table RM 200–500** or **flat RM 300**?
4. Map roles PAL/PPS (PIC), KUP, AL, PL to iNDECS `landscape_officer` / `senior_landscape_officer`. Who approves for the DB in the system?
5. Track the **NCR** for late PKM comments in iNDECS?
6. Are PL2 conditions a–v the full standard set? Is there a PL3 page 2 at Keluaran 8? SOP 2 / 4 KPI headers say "14 hari" by copy error. Will you correct them?

**Bangunan / Kejuruteraan**
- SPHub has no main SOPs for Bangunan and nothing for Kejuruteraan. Ask both departments for their current SOPs (or confirm they're pending) before modelling their workflows on OSC's processing table alone.

## 7. Document-control notes

- Every downloaded PDF is stamped **UNCONTROLLED** with the downloader's name, staff number and time. They are personal copies.
  The PDFs are excluded from git locally (`.git/info/exclude`). This summary and the notes are our own analysis.
- Several SOP issues have copy-paste errors: wrong process titles in Landskap SOP 1, KPI headers in Landskap SOP 2/4,
  and mixed Keluaran pages in PL3. Worth reporting to the document controller (Unit Kualiti) through SPHub.
