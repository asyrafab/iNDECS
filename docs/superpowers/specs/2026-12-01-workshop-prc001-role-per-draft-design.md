# PRC-001: PSP or Pemaju is chosen per draft, not per company — design

Status: approved by the owner, 2026-12-01.

## Intent

A company on the public portal is just a company (name and SSM number). Whether it acts as the PSP
(perunding) or the Pemaju is a fact about one application, not about the company: the same firm can be the
PSP on one application and the developer on another. Today the type is fixed at registration, so a firm
that works both ways cannot use the portal properly.

## Owner decisions (2026-12-01)

- Companies have no type. Registration asks only for the name and SSM number.
- The role ("Anda mewakili: PSP / Pemaju") is asked **when a company draft starts**.
- The other party, when assigned, takes the opposite role.

## Approaches considered

| Approach | Trade-off | Decision |
|---|---|---|
| Ask the role when the draft starts | One question up front; the invite panel and the holding rule always know who is who. | **Chosen** |
| Ask only when inviting the other party | Never asked of a company that works alone, but until then the draft has no role. | Not chosen |
| Keep the company type | No change, but a firm cannot be PSP on one file and Pemaju on another. | Rejected by the owner |

## Design

- **Data.** `core.applicant_drafts.company_role` (`psp` / `developer`, nullable; only on company drafts).
  `core.companies.type` is dropped (no real companies exist yet; the walkthrough demo data was removed).
- **Starting a draft from the form.** A member of an active company sees "Anda mewakili" (PSP / Pemaju),
  required. A personal draft (no company) is never asked.
- **Starting a draft by dropping files** (the home-page drop zone). The draft is created without a role; its
  page opens with the same question at the top. *(Builder's call: the drop zone is a quick JSON upload with
  no form, so the question moves to the first page the user sees.)*
- **Moving a personal draft into the company.** As for a dropped draft, its page then asks for the role.
- **Changing it.** The registering side may change the role until payment, while no other party is invited
  or active (a live party would silently swap sides). Audited (`draft_company_role_set`).
- **Gates.** Inviting the other party and starting payment need a role on a company draft
  ("Pilih sama ada syarikat anda mewakili PSP atau Pemaju dahulu.").
- **Other party.** Any active company other than the registering one may be invited; the panel asks for the
  SSM of the PSP or the Pemaju according to the draft's role.
- **Holding approved outputs.** The company in the PSP role on the draft holds them: the registering company
  when its role is PSP, otherwise the assigned party. Without an active other party, or without a role, the
  registering company holds them. A suspended company never holds (ADR-440).
- **Labels.** The parties panel shows each company with its role on this draft. The company page and the
  staff company register drop the type (column and filter).

## Not changing

Personal drafts, document sharing, handlers, releases, and everything after payment.
