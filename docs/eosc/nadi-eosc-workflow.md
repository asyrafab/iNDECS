# NADI → eOSC operating design

Status as of 1 December 2026. This specification records the Jawatankuasa OSC workflow discussed with the product owner. It describes the target experience. The existing agenda and map increments are the reuse baseline. The [NADI direction](nadi-direction.md) defines the product boundary.

The product owner confirmed that iNDECS publishes the agenda, NADI runs the meeting, attendee devices can follow the exact hall view, and the presenter presses **Peraku** before the chair decides. Department representation supports several scopes within one department, with one **Wakil Utama** and several **Pemerhati** per scope per meeting. Voice-to-text and discussion summaries belong in a later phase. The detailed screens, review permissions, numbering convention and escalation thresholds below are design proposals for validation with OSC.

## 1. System responsibilities

| System | Where the work happens |
|---|---|
| **iNDECS → eOSC / Daftar Mesyuarat** | Register papers and associate them with the assigned meeting and application where applicable. Setiausaha OSC prepares, orders and publishes the agenda and its revisions. iNDECS owns official application records, document versions, departmental workflow, letters and applicant-facing release. |
| **NADI → eOSC** | Prepare for and run the meeting from an explicitly selected published agenda. Control Paparan Dewan, provide role-based participant views, capture ulasan, Peraku and chair decisions, prepare and confirm minutes, and track meeting follow-up actions. |
| **Between the systems** | iNDECS supplies versioned, permissioned agenda and paper references. NADI returns authorised outcomes. Perkara Berbangkit can be proposed from a NADI action and prepared and published in iNDECS. |

Use the existing application, meeting, person and document references. A standalone paper can be tabled where permitted, with its decision linked to an application later if one becomes available. Keep OSC-specific outcomes, roles and approval controls in the eOSC module.

## 2. Access profiles and representation

**Paparan Dewan** is a display surface. The other nine rows are participant profiles or assignments that can be combined on a single person's account. Roles apply to the assigned meeting, scope or item. Check access before serving paper, plan, map, ulasan, minutes or action content. Joining a meeting or following the hall does not grant additional access.

| Profile | What they can view | Ulasan or comments | Peraku | Decision |
|---|---|---|---|---|
| **Paparan Dewan** | Active item, selected evidence and recorded outcome when shown. | — | — | — |
| **Setiausaha OSC** | Full meeting workspace, publication status, private hall controls, attendance, authorised meeting records and action queue. | — | — | — |
| **Jabatan Dalaman · Wakil Utama** | Permitted items, referrals and action queue for their representation scope. | Official **Ulasan Jabatan** for referrals assigned to that scope. | — | — |
| **Jabatan Dalaman · Pemerhati** | Permitted papers, plans, maps, published ulasan and follow-up progress for their scope. | — | — | — |
| **Jabatan Luar · Wakil Utama** | Permitted items, referrals and action queue for their agency scope. | Official **Ulasan Jabatan** for referrals assigned to that scope. | — | — |
| **Jabatan Luar · Pemerhati** | Permitted papers, plans, maps, published ulasan and follow-up progress for their agency scope. | — | — | — |
| **Ahli Majlis** | Published agenda and permitted evidence, ulasan and outcomes. | Individual **Pandangan Ahli**. | — | — |
| **Pembentang** | Assigned items, evidence, ulasan, proposal and conditions. | — | On the assigned item while it is active for decision in the hall. | — |
| **Pengerusi** | Published agenda, authorised meeting evidence and the endorsed proposal on the active item. | Individual meeting comment. | — | On the active item after Peraku. |
| **STENO** | Meeting agenda, evidence, ulasan, decisions, notes, minutes and follow-up workspace. | Meeting notes in the STENO workspace. | — | — |

A Pemerhati assigned as Pembentang gets Peraku on that item. An officer serving as both Setiausaha OSC and STENO can use both sets of private tools. The chair is assigned per meeting. The presenting or designated officer must have the explicit item assignment before accessing Peraku.

### Routing departmental ulasan

- Use **Jabatan/Agensi → Skop Perwakilan → Wakil Utama and Pemerhati**. A scope can cover the whole organisation, a daerah, a parlimen or an internal division. Several officers may attend concurrently on their own accounts and devices.
- Each participating scope has one Wakil Utama at a time. Setiausaha OSC can transfer the assignment during the meeting. Preserve the submitting officer's identity on earlier ulasan and action updates, and check the current assignment on every new submission.
- A referral identifies the item and the responding scope. An item needing two responses gets two referrals, each with its own status. Where the department wants one consolidated response, designate one lead scope or the department-wide scope for that referral.
- Where an approved location mapping exists, suggest scopes for Setiausaha OSC to confirm. Overlapping boundaries, several sites or missing location data call for an explicit selection. A location match alone grants no access and sends no referral.
- Show an official response under the department and scope and attribute the submission to its officer. Preserve earlier versions if the authorised representative updates the response. Keep individual member comments distinct from official ulasan. Allow authorised attendees to see submitted responses on their permitted items, subject to meeting access rules.

## 3. Prepare and start the meeting

1. **In iNDECS**, Setiausaha OSC orders the registered papers, checks presenters and paper/plan versions, then publishes the agenda. Each publication has its own version, stable item references and the authorised evidence versions.
2. **In NADI**, Setiausaha OSC opens the assigned meeting, checks the published agenda version, confirms participant roles and department scopes, and reviews referrals and missing responses. Show which items have incomplete evidence or no assigned presenter so they can be resolved before calling those items. Outstanding ulasan stays visible during the meeting and does not by itself block proceedings.
3. Preview the first paper, plan and map. Confirm attendance and show quorum against the configured meeting rule. Preserve per-item conflict-of-interest controls from the [NADI direction](nadi-direction.md) and the existing OSC baseline. The quorum rule and its decision-time enforcement require confirmation before live use.
4. Select **Mulakan mesyuarat**. When the chair calls the first item, Setiausaha OSC selects **Bentang di dewan**.

## 4. Live hall and participant devices

The room display leads. Setiausaha OSC operates its private control panel and chooses the active item, evidence, document version and PDF page, or map position and zoom. The projector shows meeting evidence and authorised outcomes. It does not expose private controls or STENO drafts. Use Bahasa Melayu for the interface, with large text on the hall display and a simpler phone or tablet workspace. Provide **Ringkasan**, **Kertas**, **Pelan**, **Peta** and **Ulasan** as applicable to the selected item.

| Device mode | Behaviour |
|---|---|
| **Ikut paparan dewan** | Follow the hall's active item, selected evidence, exact PDF page, map position and zoom. Apply the current hall state on join and reconnect. |
| **Semak sendiri** | A participant can open another permitted paper, turn a page, or pan and zoom independently. Show the active hall item where permitted. A local change leaves follow mode for that device only. |
| **Kembali ke paparan dewan** | Jump to the current hall item and its exact view and resume following. If access to that item is unavailable, show a neutral waiting state and offer access to the participant's permitted agenda. |

Keep the active item and its presentation state together so a delayed page or map update cannot apply to a different paper. The Peraku and decision panels always name the active hall item, even when the user is browsing another paper. Capture notes and comments against the item the user opened. Serve meeting map reference layers from the replicated data available to the meeting, with the last usable layers available when ArcGIS Enterprise is down.

### Example from ulasan to decision

| Stage | Hall and secretariat | Participant devices |
|---|---|---|
| **Bentang Item 07** | Show the planning application summary. Setiausaha OSC opens the layout plan at page 4 and then zooms the map to the site entrance. | Followers see those same evidence changes. STENO attaches notes to Item 07. |
| **Ulasan** | The private panel shows **JPS · SPT — Belum diterima**, then **Diterima**. Setiausaha OSC may open the submitted response on the hall display. | The Wakil Utama for JPS · SPT can submit the drainage ulasan. A Pemerhati can read it once visible. Ahli Majlis can add Pandangan Ahli. The presenter and chair see the authorised feedback. |
| **Peraku** | The hall may continue showing the evidence and indicate **Diperakukan**. | The presenter reviews the exact proposal and conditions and presses **Peraku**. Before that, the chair sees **Menunggu perakuan pembentang**. |
| **Keputusan** | Show the recorded outcome. Item 07 stays active until the secretariat advances. | The chair selects **Diluluskan**, **Diluluskan dengan Syarat**, **Tolak** or **Tangguh** and confirms on their own device. STENO sees the exact recorded outcome and conditions for the minutes. |

### Decision rules

Peraku is attributed to the assigned presenter and binds the exact proposal and conditions reviewed. If the chair wants a different outcome or an amended condition, the presenter updates the proposal and presses Peraku again. The chair's confirmation screen shows the item, outcome and exact conditions. Accept confirmation only for the current endorsed proposal and eligible active item. A stale screen or suspended presentation must prompt the user to refresh the item state before acting.

The decision is final when the chair confirms. Record the chair, time, endorsed proposal, outcome, conditions, and paper and plan versions considered. A formal correction creates a separate linked record. **Tangguh** is a committee decision through this sequence. It can support later tabling under the applicable agenda process.

## 5. Revise the agenda during a meeting

Work on a draft revision in iNDECS, preview the changes, and publish a new version. NADI alerts Setiausaha OSC in the private control panel, for example **Agenda v2 tersedia**. **Semak perubahan** identifies additions, withdrawals, ordering changes and affected evidence versions. **Guna Agenda v2** explicitly adopts that publication. Until the switch succeeds, the old version remains in use. A failed load shows **Cuba lagi**, and the meeting can continue on the active version. Record both publication and adoption with version, actor and time.

| Revision | iNDECS workflow | NADI behaviour |
|---|---|---|
| **Add a late paper** | Register or select the paper, check its presenter, evidence and referrals, and select its place in the revised agenda. The proposed display convention preserves earlier item numbers, for example **07A** inserted after **07**. | Adopting the version updates the queue for authorised participants. Item 07 and its hall page or map zoom stay in place. Setiausaha OSC presents 07A when the chair calls it. |
| **Withdraw a queued paper** | Select **Tarik balik**, record the reason and publish. | Remove the paper from the active presentation queue. An attendee viewing the withdrawn paper sees its withdrawal status and can return to the hall. Authorised meeting staff retain the withdrawal and its reason for the minutes. |
| **Reorder upcoming papers** | Move the item and publish the revision. Keep its stable identifier and published item label. For example, the queue can become **07 → 11 → 08**. | Show the revised **Seterusnya** item in the private controls. Following devices stay with the current presentation until the secretariat advances. |
| **Withdraw the active paper** | Publish an explicit withdrawal with its reason. | First use **Henti pembentangan** to return the hall to the agenda overview and pause Peraku and decision controls. Apply the published revision. Preserve earlier ulasan and Peraku in the meeting history and show STENO **Ditarik balik semasa pembentangan**. Recheck for a recorded decision before applying the withdrawal. |
| **Paper already decided** | Keep the paper and its outcome in the meeting record. | Preserve the confirmed decision and its evidence. Any later correction follows the linked decision correction process. |

## 6. Record the decision and return it to iNDECS

1. **Record in NADI.** Once the chair's confirmation is saved, show **Keputusan direkodkan**. STENO's minutes workspace can use the outcome immediately. The hall stays on the item until the secretariat advances.
2. **Transmit with stable references.** For a linked paper, send the unique decision identifier, meeting and item references, application reference, outcome, exact conditions, actor and time, and references to the endorsed proposal and evidence versions. A standalone paper keeps its meeting decision and can be associated with an application through an authorised later link.
3. **Acknowledge and reconcile.** iNDECS validates the association and records the outcome once on **Keputusan**. It applies the relevant departmental workflow under its own rules. NADI shows **Menunggu pengesahan iNDECS**, then **Disahkan oleh iNDECS** when acknowledged. Retry using the same identifier. An integration failure stays visible for reconciliation while the meeting continues. Reuse the acknowledgement when the same decision is received again, and surface a conflict if the same identifier arrives with different content.
4. **Sign and release where applicable.** Signing the approved digital plan and authorising applicant release are separate from recording and write-back. Apply the existing signature, verification and release gates. An approval can be recorded in both applications while signature or release is still pending. Officer entry in a department workflow must not create a competing decision for the same tabling.

## 7. Prepare, verify and confirm the minutes

### STENO's item workspace

| Section | Source and editing |
|---|---|
| **Maklumat item** | Item number, title, application reference where available and presenter from the meeting record. |
| **Ringkasan perbincangan** | Editable STENO summary, with notes and authorised ulasan available for reference. Later, STENO can include wording reviewed against the transcript. |
| **Keputusan mesyuarat** | Read-only confirmed outcome and exact conditions from the decision record. Refer to a linked formal correction where applicable. |
| **Tindakan susulan** | Agreed action, owning department or scope, responsible person where assigned, and deadline where agreed. |

Allow STENO to finish Item 07 while the hall presents Item 08. Include attendance, agenda revisions and withdrawals, decisions and follow-up actions in the draft as applicable.

### Review and confirmation

| Stage | Role and action |
|---|---|
| **Hantar untuk semakan** | STENO submits a versioned draft. Setiausaha OSC reviews it and can use **Minta pindaan** on specific entries. STENO edits and resubmits, with prior versions and review notes retained. |
| **Edar untuk pengesahan** | Setiausaha OSC circulates the checked version to the chair and authorised committee members. They can request corrections against particular items. Setiausaha OSC can share a permitted extract with a departmental representative where their input is needed. |
| **Pengesahan Minit Mesyuarat** | Setiausaha OSC presents the exact version for committee consideration, typically at the next meeting. STENO prepares any agreed amendment and Setiausaha OSC presents the amended wording. A correction to an actual decision follows the decision correction process. |
| **Sahkan minit** | The authorised Pengerusi records the committee's confirmation on the exact version reviewed. NADI records the actor and time. That version becomes read-only and is available to authorised users. |

### Access after confirmation

| User | Confirmed minutes and follow-up access |
|---|---|
| **Pengerusi, Setiausaha OSC and STENO** | Full confirmed minutes and meeting-wide action progress. |
| **Authorised committee members** | Confirmed minutes and action progress to the extent authorised for that meeting and its items. |
| **Wakil Utama** | Permitted extracts and updates for actions assigned to their representation scope. Can post progress and submit evidence for those actions. |
| **Pemerhati** | Read-only permitted extracts and action progress in scope. |
| **Pembentang** | Permitted extract for their item. Can post progress when assigned as action owner. |

The projector shows only material selected for presentation. Participant access, extracts, downloads and retention follow the applicable meeting permission rules.

## 8. Track, escalate and close follow-up actions

**Minit Disahkan** preserves the confirmed wording. **Tindakan Susulan** displays that wording alongside the action's live status. Keep the action linked to the source minute and originating item. Use separate action records where several departments or scopes each own a distinct task.

1. The Wakil Utama or assigned action owner sees the task, owner, due date if set, originating minute and update history. They can record **Dalam tindakan** or a blocker such as **Menunggu pelan saliran** with the next step.
2. When work is ready for review, the owner provides evidence or an authorised link to the iNDECS source record and selects **Hantar untuk semakan penutupan**. Work already managed through iNDECS uses the source reference so the department can avoid duplicate entry.
3. Setiausaha OSC checks the evidence against the instruction, marks the action **Selesai**, or returns it with a specific request. A committee instruction can also be withdrawn or replaced by the committee. Setiausaha OSC records **Ditarik balik** or **Diganti** against the relevant minute and links any replacement. Verification that an applicant satisfied an approval condition stays in the applicable iNDECS workflow.

### Overdue actions and Perkara Berbangkit

- **Lewat tempoh** is a flag alongside the work status. Show due date, time overdue, owning scope, latest update, next responsible party, originating meeting and source minute. Allow Setiausaha OSC to filter by these fields and by actions waiting for closure review. Actions without dates can still be brought forward as unresolved.
- Setiausaha OSC selects **Cadang ke Perkara Berbangkit**, chooses the next meeting, and records what the committee needs to resolve. Create a linked entry for the draft iNDECS agenda. Setiausaha OSC reviews it before publishing. NADI presents the original minute extract and current action update to authorised attendees.
- If the matter is resolved after publication, flag **Selesai selepas agenda diterbitkan**. Setiausaha OSC can present it as an update or publish and apply an agenda revision to withdraw the entry. Repeated tabling always points to the original action. If the committee revises a deadline, record the reason and keep the previous due date in history. Give any newly assigned work its own linked action.

### Escalation and unresolved actions

| Trigger | Proposed response |
|---|---|
| **First overdue review with a credible next step** | Setiausaha OSC requests an update from the Wakil Utama or owner and records who will take the next step and when it will be reviewed. |
| **Still blocked after two Perkara Berbangkit reviews with no meaningful progress** | Flag **Perlu eskalasi**. Setiausaha OSC escalates to the relevant department or agency head with the original instruction, due date, updates, dependencies and commitments. Record the recipient and expected response date. Confirm this proposed trigger with OSC. |
| **Disputed ownership, no responsible party, or a critical deadline at risk** | Escalate when identified. Bring the question to the Pengerusi or committee where the instruction, ownership or continued need for the action requires a committee decision. |

For Item 07, JPS · SPT can report that its review is waiting for the revised plan. If the committee assigns Jabatan Perancang Bandar to obtain the plan, keep that task and the JPS review as linked actions with different owners. Escalation records the response sought. Closure records the evidence of completion or the committee instruction to withdraw or replace the action.

## 9. Later phase — audio, transcription and discussion summaries

The proposed pilot uses one meeting-room audio feed. Setiausaha OSC controls recording and STENO sees the recording indicator and timestamped transcript. When the hall changes items, NADI marks that boundary. STENO can adjust the item association for a remark that continues after a switch, with the audio timestamp preserved. Manual note-taking and all decision controls remain available if audio or transcription is unavailable.

| STENO step | Behaviour |
|---|---|
| **Rakaman & Transkrip** | Open the audio segment for the item, replay it from a timestamp, add a marker and correct transcription errors. Preserve the source audio during its authorised retention period. Mark unclear passages **Perlu semakan**. |
| **Ringkasan Perbincangan** | Generate an editable draft with links to transcript timestamps. STENO checks names, figures, technical terms and wording against the source and their notes. Regeneration proposes a new version alongside STENO's edits. |
| **Masukkan ke draf minit** | STENO explicitly includes the reviewed wording. A later change uses **Kemas kini draf minit** with a preview. The official outcome and conditions continue to come from the confirmed decision record. |

Before piloting, agree on attendee notice, recording and pause controls, access to raw audio and transcripts, permitted processing, retention and deletion. Keep working audio and transcripts in the restricted workspace. AI-generated material is a draft for human review. It cannot endorse a proposal, confirm a decision or confirm minutes.

## 10. Delivery and verification

The [first live item implementation plan](plans/2026-12-01-first-live-item.md) details the first delivery slice from agenda publication through decision acknowledgement.

1. Reconcile existing iNDECS agenda and map functionality with the NADI boundary. Define publication and adoption, authorisation, version references, reconnect behaviour and the decision acknowledgement contract before live implementation.
2. Rehearse one linked planning paper end to end with Setiausaha OSC, chair, presenter, STENO and a department representative. Expand to authorised external access when its identity, expiry and scope controls are ready.
3. Add verification and confirmation of minutes, action ownership and closure, and Perkara Berbangkit. Pilot transcription and summarisation after the manual minutes workflow works end to end.

| Scenario | Acceptance check |
|---|---|
| **Hall follow** | Changing the exact PDF page and map view updates followers. Independent browsing stays local. Rejoining uses the latest view. An unauthorised device receives no restricted evidence. |
| **Representation** | Two Wakil Utama from different scopes can attend concurrently. Their referral responses stay separate. A Pemerhati cannot submit official ulasan. A role transfer takes effect for subsequent submissions. |
| **Live agenda revision** | Adding, withdrawing and reordering queued items preserves the current presentation. Pausing an active presentation disables its decision actions. A failed adoption keeps the previous agenda available. |
| **Decisions and delivery** | A stale or unendorsed proposal cannot be confirmed. Repeated delivery of a recorded decision produces one iNDECS record and one applicable workflow effect. An acknowledgement delay or GIS outage does not prevent the meeting from continuing. |
| **Minutes** | Changes can be requested on a specific version. Only the authorised chair confirms the reviewed version. A confirmed decision remains distinct from edited discussion text. Access to full minutes and extracts respects scope. |
| **Follow-up** | Repeated Perkara Berbangkit entries link to one action. A deadline amendment preserves history. Evidence-based closure, withdrawal and replacement have distinct outcomes. |
| **Transcript pilot** | Moving between items assigns transcript segments to the correct item or allows STENO to adjust them. A generated draft never replaces STENO's edits or enters the minutes without their explicit action. |

Open decisions include the deployment and session boundary, precise integration contracts, quorum and conflict-of-interest enforcement, the review and confirmation permissions to adopt in OSC procedure, access duration for external attendees, escalation thresholds, and audio governance. Existing approval, audit and signature requirements continue to apply during the transition.
