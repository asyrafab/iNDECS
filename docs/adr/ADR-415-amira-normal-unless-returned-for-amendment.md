# ADR-415: AMIRA stays normal unless an application is returned for amendment

Date: 2026-11-20. Status: Accepted by the programme owner.

## Decision

AMIRA stays in the normal teal `calm` state during preparation, saving, document
precheck, chat and result availability. Only the authoritative application
status `ReturnedForAmendment` selects the orange `alert` appearance.

On a draft page, check only the owned draft's linked official application. On
the portal home, check the applicant's owned drafts for a linked returned
application, independently of the board's display limit. Do not infer a return
from unreadable files, email verification, pending checks, an AIRS score or the
optional pre-submission amendment window. Keep all existing notices and tasks.

The chat preserves the server-derived mood while waiting and replying. The
avatar's existing alert palette becomes orange through dedicated colour tokens;
other status badges keep their colours. Restoring the official application to
another status restores teal on the next page render. No workflow state changes.
