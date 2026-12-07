# ADR-445 — NADI decision write-back for linked PKM papers

Date 2026-12-01. Implements the receipt step of the [first live item plan](../eosc/plans/2026-12-01-first-live-item.md) in the same-origin rehearsal from [ADR-444](ADR-444-nadi-peraku-and-chair-confirmation.md).

Record a pending delivery in the transaction that confirms the decision. After commit, attempt the in-process iNDECS receipt. A scheduled recovery command retries pending deliveries using the same decision ID. The receiving transaction checks the immutable decision, its Peraku and publication, and the publication's application link against the current item. It stores one read-only application decision receipt and acknowledges it in the same transaction. The receipt holds the exact approved wording and conditions. A replay returns the same receipt.

For this increment the supported application is a linked PKM. Setiausaha OSC sees delivery status in the private hall controls, including past items in the adopted agenda. If the paper is standalone, the decision remains available in the meeting record. Other application types and inconsistent links have an explicit status. The PKM Keputusan section is available under the existing application access checks. The LJUP recommendation decision and PKM amendment follow-up continue to use their existing workflows.

The rehearsal receipt does not change application stage or issue letters, signatures or applicant notices. The approved workflow mapping, official-use gates and cross-deployment identity and delivery remain separate decisions. Prior rehearsal decisions can be explicitly queued by decision ID for reconciliation.
