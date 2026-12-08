# ADR-437: "Lulus dengan pindaan" follow-up through the next OSC meetings

Date: 2026-11-30. Status: accepted for Bengkel URS item PRC-008 (Jabatan Perancang Bandar).
Design: `docs/superpowers/specs/2026-11-30-workshop-prc008-approval-with-amendments-design.md`.

**Status note: Superseded by Borang J (2026-12-08 design, `docs/superpowers/specs/2026-12-08-borang-j-condition-followup-design.md`).**

`PkmAmendmentFollowupService` owns the follow-up. An officer with `perancang.km.amendment` records the
decision (date, meeting number, amendments); the PKM becomes "Pindaan Diperlukan" and iNDECS proposes
it, purpose Pindaan, to the next open OSC meeting in the meeting module (recording officer as
proposer, PIC as presenter), through the normal `AgendaService` proposal so OSC still endorses and
accepts it. `pkm:amendment-followups` (hourly; viewing a page never proposes) moves it on: round 1
meeting held with its paper accepted and no compliance → proposed to the next meeting as the final
round; a paper OSC returned, never accepted before its meeting, or that disappeared is proposed again
for the same round; an existing non-returned paper for the PKM is linked instead of duplicated; final
round paper cutoff passed with its paper accepted and no compliance → "Disyorkan tolak" and the
agenda title is prefixed for the committee (only while the agenda can still change). The proposer is
the recording officer, else the presenter, else the PIC, whoever may still propose. Every status change
writes a stage history row; recording is allowed only on undecided PKMs; on compliance, papers still
waiting on an upcoming agenda are retitled "Makluman: pindaan dipatuhi". iNDECS never rejects by itself: the officer records the committee's decision (tolak,
one more meeting, or lulus). Compliance recorded at any time closes the follow-up and approves the
PKM. When no meeting is open the follow-up waits; when a proposal fails it is flagged for manual
proposal. One open follow-up per PKM; every step is audited.
