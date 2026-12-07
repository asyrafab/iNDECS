# ADR-446 — STENO item drafts for NADI minutes

Date 2026-12-01. Implements the manual portion of the [STENO workspace](../eosc/nadi-eosc-workflow.md#7-prepare-verify-and-confirm-the-minutes).

The assigned STENO opens a private workspace for the adopted agenda. Item navigation is independent of Paparan Dewan. Store the discussion summary and draft action rows against the stable agenda item. A saved row records its editor, revision and publication context. Recheck the current assignment, publication and revision while saving. Drafts remain editable after the meeting closes and become read-only after minutes confirmation.

Read the outcome, wording and conditions from the original NADI chair-confirmation record. Proposal and Peraku records alone do not populate the decision section. Draft saves carry only editable minutes fields, so the decision remains independent of the notes and of application write-back. The private decision preview may refresh while STENO edits an item.

Draft actions carry the agreed instruction, a responsibility label and an optional due date. Submission for verification, formal confirmation, department action assignment and tracking, and transcription have their own increments.
