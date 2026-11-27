# Guided start for a new application (Kaunter Maya) — design

Date: 2026-11-19. Status: draft for owner approval.

Builds on:
- the 2026-11-05 Kaunter Maya design;
- ADR-363 (free pre-check);
- the 2026-11-16 upload-first draft design (drop zone, `DocumentSorter`, `DraftDocumentPlacer`, unsorted tray, details pre-fill);
- ADR-369 (AMIRA conversation, user agreement).

## Intent

Starting an application should be easy whether or not the PSP knows exactly what they need. The first thing a PSP
sees after "Permohonan baharu" is one question with two answers (owner, 2026-11-19):

1. **"Ya, saya ada semua dokumen"**: the PSP drags and drops all their files. The system reads and sorts them, and
   shows what is still missing.
2. **"Saya tidak pasti"**: AMIRA takes over and helps define the application:
   - with questions that have clickable answers;
   - by understanding a typed answer when the right one is not among the choices;
   - by reading any files the PSP drops and working the application out from them.

   It ends with the PSP's own checklist, which they can download, and a draft pre-filled with what was worked out.

Why: a PSP who is unsure today must pick an application type and fill a form before seeing what is needed. That
is where people stall or pick the wrong type.

## Goals

1. The new-application dialog opens with the two answers above. Choosing an application type from a list stays
   available as a third, quieter link, "Saya tahu jenis permohonan".
2. **Option 1 needs no type first.** Dropped files create a draft. If the PSP did not pick a type, the system
   suggests one from the documents ("Dokumen anda paling sepadan dengan PB · Pelan Bangunan Penuh"). The PSP
   confirms it with one click (or picks another), and sorting then completes as today.
3. **Option 2: AMIRA's scripted questions.** Each question shows clickable answers. The first, "Apa yang anda
   rancang?", branches by kind of application:
   - **Building work** (PB, PBK, PBS, PMT, TEL): kind of work → building category → storeys (chips 1–5 plus a typed
     number) → floor area (typed number, optional) → site conditions (multiple) → application type.
   - **Street lighting** (LJUP): lamp types (multiple, from the existing LJUP lighting-type list).
   - **Other portal types** (planning permission, landscape): straight to the type.

   Each step can be skipped ("Langkau").
4. **Typed answers.** If the PSP types instead of clicking, AMIRA's AI maps the text onto the same answers. She
   shows what she understood as chips and the PSP confirms. A wrong guess never becomes an answer unconfirmed.
5. **Files at any point.** Dropping files in AMIRA's panel during the questions creates the draft from them, as in
   option 1, and AMIRA carries on from what the files say.
6. **The tailored checklist.** At the end AMIRA shows the documents required for the answers given. Conditional
   items are resolved: e.g. Pelan struktur appears only for 3+ storeys. The PSP can:
   - **"Muat turun senarai semak"**: a printable page, saved as PDF from the browser;
   - **"Mulakan draf"**: the draft form pre-filled with every answer;
   - **"Saya ada dokumen ini — hantar sekarang"**: the drop zone for that type.
7. **The general checklist download.** The disabled "Senarai semak (Checklist)" in the per-type download dialog
   works, and shows every document for the type with "Wajib jika: …" on conditional items.

## Non-goals

- No AI reading of document contents. Type suggestion and sorting use the existing local reader and keyword
  scoring (contract §3; ADR-369 agreement: AMIRA never uses document contents).
- No automatic choice of application type. The system suggests; the PSP confirms.
- No change to the paid check, payment, submission or AIRS.
- Clicked intake answers are not stored as a conversation. They live in the browser until the draft is created;
  the draft and its revision history are the record. Typed answers are ordinary AMIRA chat messages, stored and
  retained like any other (12 months, covered by the agreement).

## Anti-goals (a failure even if it works)

- **A PSP is forced through questions to reach the drop zone.** Every step has "Langkau" and a drop target.
- **A wrong type is applied silently.** That gives the wrong checklist and wrong sorting.
- **AMIRA being down blocks the PSP.** The clickable path, the drop zone and the downloads all work without the AI.
  Only typed answers need it, and when it is unavailable AMIRA says "Pilih daripada jawapan di atas".
- **The checklist download claims to be official MBSP rules.** It is generated from the published catalogue and
  says so, with the catalogue version and date.

## Constraints

- Existing stack: Blade, `indecs.js` / `portal.js` / `amira-chat.js`, tokens only, Bahasa Melayu, Lucide icons,
  reduced motion.
- **Upload safety unchanged:** type and size rules, sniffed MIME, background ClamAV scan, SHA-256 de-duplication,
  quota, ZIP rules.
- **No new PDF dependency.** The checklist is a print-styled page; the browser's "Save as PDF" makes the file.
- `application_type_id` is NOT NULL today and many parts assume a typed draft (checklist, rules, payment, AIRS
  mapping).

## Approaches

Chosen by the owner, 2026-11-19: **A**.
- **A. Scripted questions in iNDECS, with AMIRA's AI as a fallback for typed answers.** Predictable, quick, testable.
  The chips work without the AI.
- B. AMIRA's AI runs the whole conversation, generating questions and chips. Rejected: every step waits on the
  model, questions vary between PSPs, and it needs the AI and the agreement.
- C. A separate step-by-step form page. Rejected: it does not have AMIRA take over.

## Design

### Start dialog

"Permohonan baharu" opens the dialog with:
- two large choices: "Ya, saya ada semua dokumen" and "Saya tidak pasti";
- the link "Saya tahu jenis permohonan", which shows today's type list.

The choices lead to:
- **Option 1:** `portal.drafts.create` in upload-first mode. The type field there becomes optional, labelled "Jenis
  permohonan (jika tahu)".
- **Option 2:** the dialog closes and AMIRA's panel starts the guided questions. On phones her sheet opens.

### Untyped drafts (option 1 without a type, or files dropped during option 2)

- `core.applicant_drafts.application_type_id` becomes nullable.
- An untyped draft has:
  - no checklist;
  - no payment;
  - no particulars form until typed;
  - a banner on the draft page: "Jenis permohonan belum ditentukan".
- The drop route accepts a missing type, but only through the upload-first path; the existing typed draft form
  still requires one.
- Every existing reader of a draft's type is checked: checklist, rule evaluator, payment, AIRS mapping, Fail saya
  board, AMIRA context. Each treats a null type as "not ready", never as an error.
- **Reading files without a type.** The pre-check job reads each file as today, then:
  - ranks it against every portal type that has a published catalogue (`DocumentSorter::rank` per type);
  - stores, per type, the best item, its score, the runner-up score, the name score and the keywords matched for
    that item (`type_candidates`, jsonb, on the document). Matched keywords are terms already stored today, never
    the text. So once the type is confirmed, a placed file gets its proper label ("Dilampirkan" or "Perlu
    pengesahan") without being re-read. The extracted text is still never stored.
- **Suggesting a type.** A type is suggested when, summed over the draft's files, its best-item scores lead the
  next type by a configured margin. Until then the banner asks the PSP to choose.
- **Confirming the type.** The PSP clicks "Ya, PB" or picks another type. That sets the type (revision recorded) and
  auto-places each unsorted file from its stored candidate for that type, using the existing placer rules (threshold,
  margin, file-name support). No file is re-read.

### AMIRA's guided questions

- **The script.** The questions are data, not code: `config/kaunter.php` → `intake`. Each step has a key, a question
  text, the answer source (an existing option list, or a numeric range with band chips such as "1–2", "3–4", "5 ke
  atas"), single or multiple choice, and whether it can be skipped.
  - **The application-type step** shows chips for portal types that have a published catalogue, with one-line
    descriptions.
  - **Pre-selection.** If the owner supplies a rule mapping answers to a type (`intake.type_rules`), the matching
    type is pre-selected as a suggestion. Until then no type is pre-selected (see Open).
- **Rendering.** `amira-intake.js` renders the script in AMIRA's panel as her messages with chip buttons, reusing
  the reply pop/typing presentation. Answers show as the PSP's own bubbles.
  - State lives in `sessionStorage` per sign-in, so a reload resumes the questions.
  - "Mula semula" clears it.
- **Typed answers.** Free text goes to AMIRA through the existing chat (it appears in her thread). The
  ask carries the current step (`intake_step`), passed into her context as "PSP sedang menjawab: <soalan>; pilihan:
  …", so her proposal targets that step. This is a small extension of the ADR-369 request and persona, and the
  AMIRA backend validates the new key.
  - The intake script recognises her particulars proposal (ADR-369 proposal card) and shows it as "Saya faham:
    Tambahan · Kediaman teres · 3 tingkat — betul?". Confirm applies those answers and moves to the next unanswered
    step.
  - If chat is off, the agreement is not given, or the reply is a fallback or has no proposal, AMIRA says "Pilih
    daripada jawapan di atas" and the chips stay.
- **Files dropped in the panel.** They post to the upload-first drop (type if already answered, otherwise untyped),
  together with the answers given so far.
  - Those answers are saved on the new draft as confirmed details, with a revision recorded, since the PSP clicked
    them.
  - Values read later from the documents (`DraftPrefiller`) only fill fields that are still empty, as today, and
    never overwrite an answer.
  - The PSP lands on the new draft. Its AMIRA conversation is a fresh thread; the home thread stays where it was.
  - AMIRA's panel shows the type suggestion, then asks only the questions whose draft fields are still empty.
- **The end of the questions.**
  - AMIRA renders the tailored checklist from `ChecklistRuleEvaluator::documentsFor(type, answers)`, fetched from a
    read-only endpoint: `GET /portal/intake/checklist?type=…&work_type=…`, validated with `ProposalSanitiser`.
  - **Skipped answers.** An item whose condition depends on a skipped answer is listed as "Mungkin diperlukan —
    Wajib jika …" (`describe()`). It is never dropped from the list.
  - "Mulakan draf" opens `portal.drafts.create?prefill[...]`. That prefill already exists; it is extended to
    storeys and floor area, which it already supports.
  - "Saya ada dokumen ini" opens the drop zone with the type set.

### Checklist download

- **Route.** `GET /portal/checklist/{type}` renders a print-styled page (`resources/views/public/checklist.blade.php`)
  with an optional particulars query.
  - **With particulars:** only the items that apply. Items that depend on an unanswered value are shown as "Mungkin
    diperlukan".
  - **Without:** every item, with `ChecklistRuleEvaluator::describe()` on conditional ones.
- **Content.**
  - The type name.
  - The catalogue version, source reference and publish date.
  - For each item: number, name, required or optional, guidance.
  - Tick boxes for the PSP's own use.
  - "Dijana oleh Kaunter Maya MBSP pada <tarikh>".
- **Printing.** A "Cetak / Simpan PDF" button calls `window.print()`. A print stylesheet hides the portal chrome.
- **Who can open it.** Signed-in PSPs. The page carries no personal data.
- **Where it is linked from.**
  - The per-type download dialog: the general list.
  - AMIRA's end-of-questions card: tailored.
  - The draft page's checklist section: "Muat turun senarai semak", tailored to the draft's saved particulars.

## Builder-check answers (my calls, 2026-11-19)

1. **No answer bands.** Storeys are exact (chips 1–5, then a number); floor area is a typed number. A skipped value
   shows dependent items as "Mungkin diperlukan".
2. **All portal types are covered** through a branching first question; LJUP asks lamp types, so "Mulakan draf"
   passes LJUP validation.
3. **Typed answers.**
   - They carry `intake_step` to AMIRA (small contract and persona extension).
   - They are stored as normal chat messages.
   - A new draft starts its own thread.
4. **Candidates keep their matched keywords**, so labels are right at type confirmation without re-reading files.
5. **Answers before a drop** become confirmed draft details. Document-read values only fill empty fields.

## Left to the builder

- **Type suggestion.** The exact scoring margin, as a config key with a sensible default; and how to break ties when
  two types share a catalogue item name.
- **Untyped-draft UI.** Wording of chip labels and AMIRA's lines, within §4.4 tone. How the pending-type banner and
  AMIRA's suggestion look on the draft page.
- **Phones.** The questions run in AMIRA's sheet; dropping files still points to a computer, as today.

## Open (owner)

- **The rule for choosing PB, PBK, PBS, PMT, TEL (or LJUP/PKM) from the answers** must come from Jabatan Bangunan.
  Without it the type step shows all types with descriptions and pre-selects nothing.
