# ADR-444 — Peraku and chair confirmation for the NADI rehearsal

Date 2026-12-01. Extends [ADR-443](ADR-443-paparan-dewan-rehearsal.md) and implements decision capture for the [first live item plan](../eosc/plans/2026-12-01-first-live-item.md).

The current assigned presenter can save a revision of the active agenda item's proposal and endorse it with **Peraku**. The current assigned chair can confirm the same outcome and conditions only after the latest revision is endorsed for this presentation. Changing the proposal or conditions creates a new revision. Moving to another item invalidates the active Peraku when an item returns to the hall. Moving the map or turning a PDF page preserves the presentation instance.

Serialize hall and decision writes under the meeting lock. Persist proposal revisions and Peraku as history, and record one original decision per agenda item. Bind confirmation to the presentation instance, proposal and Peraku. An identical retry by the same chair can recover the original decision ID. Other stale commands are refused. Keep the proposal and Peraku available on the presenter and chair devices. The hall and other authorised attendees see the status and confirmed outcome.

Enable decision capture for rehearsal through `NADI_DECISION_REHEARSAL_ENABLED`. The record belongs to NADI's meeting workspace. Official quorum and conflict rules, chair re-authentication, application write-back, and signed plan or release remain outside this increment.
