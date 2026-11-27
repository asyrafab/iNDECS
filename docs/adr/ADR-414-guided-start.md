# ADR-414: Guided start for a new application

Date: 2026-11-19. Status: Accepted by the programme owner.
Design: `docs/superpowers/specs/2026-11-19-guided-start-design.md`.

## Context

PSPs who are unsure what they need stalled at "choose an application type, fill the form". The upload-first drop
zone (2026-11-16) already reads and sorts files locally, but required a type first.

## Decision

- **Start dialog.** "Permohonan baharu" asks "Adakah anda sudah ada semua dokumen?", with two answers:
  - "Ya, saya ada semua dokumen": the drop zone, type optional.
  - "Saya tidak pasti": AMIRA's guided questions.

  "Saya tahu jenis permohonan" keeps the type list.
- **Untyped drafts.**
  - `core.applicant_drafts.application_type_id` is nullable.
  - An untyped draft has no checklist, particulars form, payment or AIRS.
  - The local pre-check ranks each file against every published catalogue (`DocumentSorter`). It stores the best
    item, its score, the runner-up score, the name score and the matched keywords per type
    (`applicant_draft_documents.type_candidates`); never text.
  - `DraftTypeSuggester` suggests the clear leader (`kaunter.intake.suggest_min` / `suggest_margin`). The PSP confirms
    it, or picks another type, with `DraftTypeService::confirm`, which records a revision and places read files from
    their candidates. Files still being read place themselves when their check finishes.
  - Answers given before a type is known wait in `applicant_drafts.intake_answers`. Particulars live in the
    department table chosen by the type, so confirming the type moves the answers there.
- **Guided questions.**
  - The `kaunter.intake.steps` script (data, not code) branches building / lighting / other. `IntakeScript` resolves
    it and `amira-intake.js` renders it in AMIRA's panel: chips, "Langkau" on every step, "Mula semula", and state in
    `sessionStorage`.
  - The type step lists only types with a published checklist, per branch.
  - Dropping files in the panel creates the draft with the answers so far.
  - Typed answers go to AMIRA's chat with `intake_step`. She proposes, the PSP confirms ("Saya faham: … — betul?").
    Without a proposal the chips stay.
  - On a typed Bangunan draft with empty details, the panel offers "Lengkapkan butiran dengan AMIRA", which fills
    the form for the PSP to save.
- **Checklist.**
  - `ChecklistSheet` gives the general list (conditional items "Mungkin diperlukan — Wajib jika …") or a tailored
    one. In a tailored list, an item depending on a skipped answer stays "Mungkin diperlukan", never dropped.
  - `GET /portal/checklist/{type}` is a print page ("Cetak / Simpan PDF"; no PDF library).
    `GET /portal/intake/checklist/{type}` serves the same data as JSON for the panel.
  - Linked from the per-type download dialog, the end of AMIRA's questions and the draft checklist.

## Boundaries

- No AI reads documents.
- The PSP always confirms the type.
- Clicked answers are kept only in the browser until a draft exists.
- Typed answers are AMIRA chat messages under ADR-369's agreement and retention.

## Open

Jabatan Bangunan's rule for choosing PB/PBK/PBS/PMT/TEL from the answers. Until then the type step pre-selects nothing.

## Validation

- `tests/Feature/Intake/*`
- `tests/Js/amira-intake.test.cjs`
- AMIRA `tests/run.php`
