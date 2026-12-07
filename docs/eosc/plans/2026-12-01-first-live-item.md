# Implementation plan — Publish an OSC agenda and decide one item in NADI

**1 December 2026 · Proposed for implementation review.** [NADI eOSC operating design](../nadi-eosc-workflow.md) defines the target workflow. This plan covers the first end-to-end staff rehearsal using a linked Kebenaran Merancang (PKM) item and one other agenda item to test following and independent browsing. The first milestone ends when the chair's recorded decision is acknowledged on the iNDECS application record.

## 1. Starting point and scope

The inspected iNDECS checkout was `feature/workshop-wave2` at `2ca34c4`. The historical foundation and map branches are both ancestors of that checkout. This verifies code history in the inspected branch. Deployment was outside this check.

| Existing iNDECS code | Implementation consequence |
|---|---|
| `app/Services/Osc/AgendaService.php`, `MeetingController::publish` and `core.osc_agenda_versions` already publish ordered item snapshots with locking, version checks, audit and notifications. | Extend the existing publication transaction with evidence references and a manifest. Keep Daftar Mesyuarat and `osc.*` routes as the authoring entry point. |
| `AgendaPaperService` stores scanned, privately served PDF versions and checks their hashes. `OscAccess::canViewItem` and the meeting view use the latest publication and live item status. | Add a read path that uses the requested publication plus current authorisation. Preserve the existing authoring and ordinary iNDECS views. |
| `LayoutImageService` updates the current placement row in place. `MeetingMapService` reads live application and layout data and uses replicated GIS layers. | Preserve a version of the placement and geometry needed to reproduce the approved view. Reuse geometry and tile services through a publication-aware projection for NADI. |
| `MeetingRole` covers chair, secretary, STENO and member. The agenda item already identifies the presenter. | Reuse staff identity and meeting assignments. Add the scoped grants needed for the rehearsal and keep iNDECS pre-publication **Sokong** separate from NADI **Peraku**. |
| `core.osc_minute_decisions` is populated by historical import services. PKM also has a separate amendment follow-up process. | Maintain the archive and existing processes. Add a supported write-back path for the selected PKM tabling and test that it leaves unrelated workflows intact. |

**In this milestone** — publish and adopt a version, run one item from Paparan Dewan, follow its exact PDF page and map view, optionally submit one scoped staff ulasan, save a proposal, Peraku, confirm the decision, and acknowledge it in iNDECS. Provide a private acknowledgement status for Setiausaha OSC. Exercise all four outcomes with fixtures.

**Later increments** — live agenda revision editing and adoption after the meeting starts, full referral and external attendee onboarding, minutes and follow-up, formal correction UI, signing and release, additional departmental adapters, and audio transcription. The first contract still carries publication versions and stable item references so those increments can reuse them. The first rehearsal uses synthetic data and no applicant-facing actions.

## 2. Resolve before implementation and before live use

| Decision | Proposed approach for this slice | When needed |
|---|---|---|
| **NADI runtime and session** | Use a separate NADI meeting workspace with a dedicated deployment decision. Confirm repository, test environment, identity hand-off and actual staff SSO support. Adopt a versioned HTTP contract for cross-system access. Keep iNDECS data behind its service boundary. | Before implementing the cross-system slice. Capture the accepted topology and trust boundary in an ADR. |
| **Decision authority** | Map chair, presenter and secretary to stable staff identities and meeting assignments. Confirm applicable eligibility, quorum, conflicts, chair re-authentication requirements and how role revocation reaches an active session. | Role checks before the rehearsal. Confirm the full procedure before any official decision. |
| **PKM workflow mapping** | Approve the eligible tabling purpose and application stage, the outcome codes and required conditions or reasons, and the iNDECS action for each of the four outcomes. | Before connecting to official PKM records. Use an isolated fixture adapter during rehearsal. |
| **Evidence and connectivity** | Use a scanned PDF and a positioned plan with an agreed coordinate system. Select the replicated GIS layers and decide how authorised meeting copies are staged if iNDECS connectivity drops. | Before the room rehearsal. |

Integration proposals below should be translated into an OpenAPI contract once the runtime and identity decision is recorded. Define protocol errors and fixture data before implementing both sides. A rehearsal can run with a synthetic meeting and seeded eligibility while procedure is confirmed.

## 3. Build sequence

### A. iNDECS publishes an immutable meeting manifest

1. Extend the existing Setiausaha OSC publication flow to preview the accepted order, presenter and exact evidence for each item. Carry a stable item ID, a display label and a separate queue position. Warn about missing papers or map geometry and show which evidence is unavailable. The rehearsal's selected item needs a readable multipage PDF and a map location.
2. In `AgendaService::publish`, use the existing meeting lock and expected version. Resolve and record selected paper and plan references in the same publication transaction. Define a consistent lock order against uploads and layout replacement so publication captures the exact source selected by the secretary. If the selected references changed since preview, ask the secretary to review and publish again.
3. Preserve an immutable paper revision ID and SHA-256. For a positioned plan capture retained image bytes by immutable reference or hash, placement revision and corners. For the item map snapshot record the site geometry and its source, with the reference-layer snapshot identifiers where used. Avoid live ArcGIS queries from the meeting client.
4. Return the version only once committed. Keep existing publication audit and notifications. If notices or discovery delivery fail after commit, the version remains discoverable by lookup. Do not roll back or create a second publication just to retry delivery.
5. Introduce an explicit manifest schema version and publish new rehearsal agendas in that format. Earlier agenda rows can remain readable through the existing views. For an old publication without evidence pins, require a fresh publication for NADI rather than attributing current files to the old version.

**Exit check** — Publish v1, upload a new paper and change the layout placement, then show that NADI's authorised v1 fetch still returns the original bytes and placement. Publish v2 to see the new evidence there. Reject a stale, conflicting publish attempt.

### B. NADI adopts an agenda and runs Paparan Dewan

1. Implement the selected version lookup and a preflight view. Show **Agenda v1 tersedia**, evidence availability and participant assignments. Setiausaha OSC selects **Guna Agenda v1**. Record the adoption with user, time and version. Changes to the published-agenda pointer in iNDECS never implicitly change the adopted version in NADI. Admit an item only through the adopted publication.
2. Build two surfaces. Setiausaha OSC uses private controls to open **Bentang di dewan**, switch evidence, change PDF page and control the map. Paparan Dewan uses a meeting-scoped, read-only display session and sees only presentation content. Attendee accounts use their own permission-filtered views.
3. Save the hall as one ordered state containing meeting, adopted publication, active item, presentation instance, evidence viewer, immutable evidence reference, PDF page or map camera, and hall revision. Use a monotonic revision per meeting. Changing the item or viewer resets or replaces its evidence-specific state in the same update. The hall cannot refer to an evidence version outside the adopted item.
4. Send authorised state updates to connected clients. A small staff rehearsal can start with revision-based polling and conditional responses if it meets the room latency target. Keep transport independent of the state model so push can be added if required. On join and reconnect fetch the current state. Ignore older revisions. Signal when the live state is stale or unavailable.
5. Follow mode applies the same evidence and exact PDF page or map centre and zoom, with layout responsive to the device. Turning a page, changing items or moving the map locally switches that device to independent mode. **Kembali ke paparan dewan** fetches the latest authorised state and resumes following. For a restricted active item return a neutral waiting state without its identity, evidence links or camera. A meeting grant alone does not authorise an evidence fetch.
6. Reuse secured PDF and map rendering where practical through the publication-aware read path. Test actual page number control, mobile map behaviour and degraded basemap handling. Scope evidence and tiles to the meeting and user or projector session, including direct requests. Server-side staged copies stay private and subject to current access checks.

**Exit check** — In separate browser sessions, follow the secretary to page 4 and the same map zoom. Browse another item on one device, reconnect, and rejoin the live hall. An unauthorised session receives no restricted item metadata or evidence, even with known references.

### C. Capture ulasan, Peraku and the chair's confirmation

1. Seed a staff referral for one department scope to exercise the basic ulasan flow. Its assigned **Wakil Utama** submits feedback on the referred item. A **Pemerhati** can read it within scope. Treat this as a separate attributed record. Missing feedback remains visible and alone does not block Peraku. Full scope routing and external access have their own increment.
2. The assigned presenter saves a proposal with an outcome and exact conditions. Each meaningful edit yields a new proposal revision. **Peraku** endorses the current revision and captures the actor, time, active item, presentation instance and adopted evidence references. The proposal and endorsement remain available to the chair in the item workspace.
3. The chair sees **Menunggu perakuan pembentang** before endorsement. After Peraku, show **Diluluskan**, **Diluluskan dengan Syarat**, **Tolak** and **Tangguh**. If the requested outcome or conditions differ from the endorsed proposal, send the item back for the presenter to amend and Peraku again. The final review shows item identity, outcome and exact conditions.
4. Revalidate on the server at confirmation. Check current chair authority, eligible meeting and item, the active presentation instance, evidence pins, current Peraku and proposal revision, and applicable confirmed quorum and conflict rules. A PDF page change or map pan within the same item can update the hall without invalidating a valid Peraku. An item switch or suspension rejects a delayed action from the prior presentation. On re-presentation, require a fresh Peraku for this slice so endorsement always matches the current presentation instance.
5. Serialize transitions on the live item or meeting record with a consistent lock order. Commit the decision, append-only audit and pending outbound delivery together. Use uniqueness for one original decision per tabling and an idempotency key for confirmation retries. A repeat of a committed request returns the original result. Competing or stale requests refresh the panel and cannot create another decision. Preserve the final outcome, conditions, actor, server timestamp and evidence pins. Allow subsequent corrections only through a separate linked process.

| Item state | Participant experience |
|---|---|
| **Menunggu perakuan** | Presenter can edit or Peraku. Chair can read and request an amendment. |
| **Diperakukan** | Chair can review and confirm the matching decision. A proposal amendment returns the item to **Menunggu perakuan**. |
| **Keputusan direkodkan** | Hall shows the result while Setiausaha OSC controls when to advance. Decision controls become read-only. Delivery status remains private to authorised staff. |

**Exit check** — Press Peraku, change the draft condition, and verify the former confirmation is rejected. Peraku the new wording, decide from the chair's device, and verify that a double submit creates one immutable decision. Concurrent item switch and chair confirmation must produce one consistent outcome with the old or new hall state clearly recorded.

### D. Deliver and acknowledge the decision in iNDECS

1. Use a durable NADI queue/outbox. Send a stable decision ID with the chosen meeting, agenda version, item and application references, outcome, conditions, actor and confirmation time, proposal revision and evidence references. Delivery retries use the same ID and canonical payload.
2. iNDECS checks integration identity, validates the meeting/item/application association against its published manifest, and applies the approved PKM mapping. Persist the receipt and decision projection with the appropriate workflow effect through one transaction, or commit a durable follow-on job with an independent deduplication key. Never acknowledge a workflow effect before it occurs. Unsupported state or conflicting data stays visible for authorised reconciliation.
3. Render the record on the iNDECS application under **Keputusan**, through an authorised read-only view of the committee outcome. Check for any parallel decision-entry route for the same tabling and prevent competing entry there. Keep unrelated PKM extension and amendment handling intact. Leave letters, signature and applicant release to their existing gates.
4. In NADI show **Keputusan direkodkan** separately from **Menunggu pengesahan iNDECS** or **Disahkan oleh iNDECS**. If receipt and workflow application have separate lifecycles, expose the latter status when relevant. A retransmitted ID with identical content returns the previous receipt. Different content under the same ID goes to reconciliation. An interrupted acknowledgement or downstream outage never changes the chair's outcome or stops the meeting.

**Exit check** — Suspend iNDECS delivery, confirm in NADI, then restore delivery. Show the original decision in **Keputusan** with one receipt and one applicable workflow effect. Retry after simulating a lost acknowledgement and verify that it returns the same receipt.

## 4. Minimum integration contract to specify

These are operations for the implementation contract. Route names and transport details will be defined in the OpenAPI specification.

| Operation | Minimum data and semantics |
|---|---|
| **Discover publication** | Stable meeting ID, publication ID and number, schema version and published timestamp. Secretary may explicitly select a publication. Drafts stay within iNDECS. |
| **Read a published manifest** | Ordered items with stable item ID, label, purpose, type, presenter subject, and authorised application, paper, plan and geometry references. Documents and spatial data use published pins. iNDECS publication history and current access are both checked. |
| **Read evidence** | Meeting, publication, item and immutable evidence reference. Authorise the requesting context and return only that version. Use private access and include content type and integrity or revision information as applicable. |
| **Read hall state** | Meeting, hall revision, presentation instance, authorised active item, view type, evidence reference and exact PDF page or map camera. No restricted metadata in filtered responses. |
| **Confirm decision** | Meeting, presentation instance, item, proposal revision, expected Peraku and confirmation key. Server obtains chair identity from the session and validates the current item and authority. |
| **Receive decision and return receipt** | Unique decision ID, publication and item links, application, outcome and exact conditions, evidence and endorsement references, and attributed actor and time. Receipt includes stable ID and processing state. Specify already processed, retryable failure and conflicting-content responses. |

## 5. Rehearsal and release gates

**Fixture** — Use a test meeting with Item 07 as the linked PKM paper, a second permitted item for independent browsing, a staff secretary, assigned presenter, chair, scoped representative and observer, plus an account without item access. Use a six-page paper, a positioned plan and replicated GIS layers. Give the chair one conditional approval rehearsal with an amended condition and use automated fixtures for all four outcomes.

| Check | Expected result |
|---|---|
| **Existing iNDECS behaviour** | Run the existing agenda publishing, agenda paper, access and meeting map feature suites against the configured PostgreSQL test database. Registration, cut-offs, approval to table and ordinary iNDECS visibility still work. |
| **Version and authority** | A new upload or publication leaves the adopted view pinned. A direct evidence request with the wrong item, version or scope fails. Revoked grants stop subsequent views and state-changing actions. |
| **Room rehearsal** | Separate browsers or physical devices follow page and map exactly, leave and rejoin, and recover from stale or reordered updates. Confirm the room network's latency target and rehearse without live ArcGIS. |
| **Decision concurrency** | No decision before Peraku. Amended conditions require Peraku again. Duplicate or concurrent confirmation produces one outcome. Paused or superseded presentations reject stale commands. |
| **Write-back and recovery** | Simulate temporary unavailability, lost acknowledgement, invalid item/application pairing, conflicting content and an ineligible PKM state. Confirm retry, clear operational status and no duplicate workflow effect. |
| **Safe rehearsal** | Use test accounts, fixtures and test storage only. No production write-back, automatic signing, applicant notifications or letters. |

Before enabling official use, confirm topology and support ownership, actor and quorum rules, the PKM workflow mapping, access/revocation behaviour, signed-plan and release boundaries, and an operational runbook for pending or disputed write-back. If the rehearsal has to stop, disable its NADI launch and decision delivery for the test environment. Preserve any captured rehearsal history for review.
