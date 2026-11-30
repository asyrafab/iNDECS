# Workshop PRC-008: Lulus dengan pindaan follow-up — design

Status: draft for owner approval, 2026-11-30.

## Intent

Perancang asked (PRC-008) that a PKM approved with amendments ("lulus dengan pindaan") be raised
again at the next OSC meetings for its status, and that if the applicant has not complied after two
meetings, the application be rejected. Today iNDECS has no such decision, and nothing brings the PKM
back to the committee.

## Owner decisions (2026-11-30)

- The Perancang officer records "Lulus dengan pindaan" on the PKM.
- iNDECS puts the PKM on the next OSC meeting automatically. If the applicant has not complied by
  then, it goes on the following meeting. The second meeting is the final due date; if there is
  still no compliance, iNDECS recommends "Tolak" for the committee to decide.
- iNDECS never rejects by itself: the committee decides in the OSC meeting and the officer records
  that decision.
- The Perancang officer records that the amendments were complied with.

## Approaches

1. **A follow-up record on the PKM that proposes agenda items in the iNDECS OSC meeting module
   (chosen).** It reuses the existing proposal, endorsement and acceptance flow, so OSC keeps
   control of its agenda, and the meeting pages already show the papers.
2. A reminder list only. Rejected: the owner wants the PKM brought to the meeting automatically.
3. Adding the PKM straight onto the accepted agenda. Rejected: it would skip OSC's own endorsement.

## Design

**Recording the decision.** On the PKM page, an officer with `perancang.km.validity` (planning and
senior planning officers) records "Lulus dengan pindaan": the meeting it was decided at (date and
number), the amendments required, and the PIC who will present (default the PKM's PIC). This
creates `perancang.pkm_amendment_followups`: round (1 or 2), state, the agenda item of each round,
compliance details and the committee's final decision. The application status becomes
"Pindaan Diperlukan" (`returned_for_amendment`), stage committee meeting. Audited.

**Bringing it back to the committee.** iNDECS proposes the PKM, purpose Pindaan, to the next OSC
meeting in the meeting module that is scheduled after the decision and still open for proposals,
with the recording officer as proposer and the PIC as presenter. OSC endorses and accepts it as
usual. If no meeting is open yet, the follow-up waits and the proposal is made as soon as one is.
A scheduled job (`pkm:amendment-followups`, daily, plus whenever the PKM page is opened) moves the
follow-up on:
- Round 1 meeting held, not complied: propose to the next meeting as round 2, marked "Mesyuarat
  akhir".
- Round 2 paper cutoff reached, not complied: the follow-up becomes "Disyorkan tolak" and the round
  2 agenda item title carries "Syor: Tolak — pindaan tidak dipatuhi" for the committee.
If iNDECS cannot propose (no permission any more, meeting closed), the PKM page and the Perancang
dashboard say "Perlu dicadangkan secara manual".

**Compliance.** Before or between meetings, the officer records "Pindaan dipatuhi" with the date and
the amended plan reference. The follow-up closes, the application becomes approved (stage approval
issued), and the officer can then record the KM issue date (PRC-003). An agenda item already
proposed stays, so the committee is told the status.

**Committee decision on a recommended rejection.** The officer records what the committee decided:
Tolak (application rejected), or more time (one further round, recorded with the meeting date),
or approved after late compliance. Audited.

**Where it shows.** A "Lulus dengan pindaan" section on the PKM page (amendments, rounds, meetings,
state); the Perancang dashboard and in-process list show the follow-ups that need action
(waiting for a meeting, final meeting, recommended for rejection, manual proposal needed).

## Not covered

Applicant upload of amended plans through the portal, emails to the applicant, and decisions
recorded by OSC in the meeting module itself.
