# MBSP AI Ecosystem — server layout for staging, go-live and GPU arrival

Date: 2026-12-06. Status: owner-approved direction (layout A, interim cloud). Provider not chosen.
Decision record: [ADR-449](../../adr/ADR-449-ai-services-server-and-interim-cloud.md).

## 1. Why

iNDECS is moving to staging and goes live in **January 2027**. The only AI running today, AMIRA's
conversation (ADR-369), reaches a model through LM Studio on the developer PC. The staging server cannot
reach that PC.

The [local GPU server paper](../../integration/MBSP-AI-Ecosystem-Local-LLM-Server-Specification-Report.pdf)
(30 Nov 2026) is the long-term home for models, but it has not been discussed with management. Even if
approved, delivery is not expected before **July 2027**. The ecosystem needs a layout that:

- works at go-live without any GPU hardware;
- switches to the GPU server later by configuration only;
- leaves room for MATRIX, MINDA and the ecosystem platform without crowding iNDECS.

## 2. Servers known today

| Host | Address | OS | CPU / RAM / disk | Role |
|---|---|---|---|---|
| `indecs.mbsp.gov.my` | 10.10.1.65 | Ubuntu 24.04 LTS | 8 / 16 GB / 500 GB | iNDECS production |
| `indecs-st.mbsp.gov.my` | 10.10.1.70 | Ubuntu 24.04 LTS | 4 / 8 GB / 200 GB | iNDECS staging |

Neither has a GPU. Neither can run a useful model. Until July 2027 the AI components only *forward*
requests, which needs little CPU or memory.

## 3. Goals, non-goals, anti-goals

**Goals**
- AMIRA conversation **switched on in production at the January 2027 go-live** (owner, 2026-12-06), on an
  interim cloud model, through a single controlled exit. Everything in §6 is therefore on the go-live
  critical path (§6a).
- One place to change models: moving from cloud to the GPU server touches gateway configuration only.
- A home for future ecosystem services (MATRIX, MINDA, platform) that does not compete with iNDECS.

**Non-goals (this step)**
- Building the VMs, writing application code, choosing the provider, MATRIX/MINDA runtime, the ecosystem
  platform application.

**Anti-goals — failure even if it works**
- Any application calling a cloud provider directly, or holding a provider key.
- Applicant records stored on the AI server.
- Public AMIRA traffic able to reach internal MINDA models.
- Go-live blocked because the AI server or provider is down (the scripted fallback must keep working).

## 4. Approaches considered

| | Approach | Trade-off | Outcome |
|---|---|---|---|
| **A** | Separate AI-services VM (+ staging twin). AMIRA and an AI gateway run there; iNDECS calls it over the LAN. | Needs IT to provision two small VMs. Clean ownership, one egress point, no resource fight with iNDECS, matches E-002 (ecosystem not tied to one application). | **Chosen** by owner, 2026-12-06. |
| B | Co-locate AMIRA and gateway on the iNDECS servers. | No VM wait. AI shares 16 GB (8 GB on staging) with Postgres, PostGIS, tiles and queue workers. Ties the ecosystem to iNDECS. | Rejected. |
| C | Absorb AMIRA/AI into the iNDECS Laravel app. | Fewest moving parts. Reverses ADR-353 and the principle that applications share AI services. | Rejected. |

## 5. The layout

```
Stage 1 — January 2027 until the GPU server is in service

  indecs.mbsp.gov.my (10.10.1.65)                ai.mbsp.gov.my  (new VM)
   iNDECS core, portal, NADI                       AMIRA service      :443 (TLS, per-client token)
   PostgreSQL 16 + PostGIS (system of record)      AI gateway         :4000 loopback only
   queue workers: amira, precheck, …                 aliases: amira-chat (enabled)
          │                                                   matrix-vision, minda-reason,
          │ HTTPS, AMIRA_SERVICE_TOKEN                         mbsp-embed (reserved, disabled)
          └──────────────────────────────────────►     │
                                                        └─► firewall egress (HTTPS, provider only)
                                                              ─► interim cloud LLM provider

  indecs-st (10.10.1.70) ─► ai-st.mbsp.gov.my (staging twin) ─► same provider, own key, lower cap

Stage 2 — GPU server in service
  Gateway aliases repoint to the on-prem vLLM server on the private network. Cloud keys revoked,
  egress rule removed. No change in iNDECS, NADI or AMIRA code.

Stage 3 — ecosystem grows
  MATRIX service, MINDA service and the ecosystem platform (agent registry, versioned configuration,
  tasks/cases, logs) are added to the AI VM, which is enlarged or split when load requires.
```

### 5.1 Suggested VM sizing

| VM | CPU / RAM / disk | Reason |
|---|---|---|
| `ai` | 4 / 8 GB / 100 GB | AMIRA (PHP-FPM), LiteLLM, its small log database, room for one more service. |
| `ai-st` | 2 / 4 GB / 60 GB | Staging forwarder only. |

These are starting sizes for forwarding work, not for running models.

### 5.2 Request path and settings

| From → to | Transport | Setting |
|---|---|---|
| iNDECS → AMIRA | HTTPS on the LAN, internal certificate, bearer token | iNDECS: `AMIRA_SERVICE_URL=https://ai.mbsp.gov.my`, `AMIRA_SERVICE_TOKEN` |
| AMIRA → gateway | HTTP on loopback (AMIRA allows plain HTTP only on loopback) | AMIRA: `AMIRA_LLM_BASE_URL=http://127.0.0.1:4000/v1`, `AMIRA_LLM_MODEL=amira-chat`, `AMIRA_LLM_API_KEY` = AMIRA's gateway key |
| Gateway → provider | HTTPS egress | Provider key in the gateway's environment only |

Each client gets its own gateway key, restricted to its aliases. The AMIRA key can call only
`amira-chat`. Keys for MATRIX or MINDA aliases are not issued until those services exist and have their
own decisions.

AMIRA asks for JSON-schema output (ADR-369). The provider and model behind `amira-chat` must support it
through the gateway; this is part of provider selection.

### 5.3 Ownership of state

- iNDECS stays the system of record: conversations (`core.amira_conversations`, `core.amira_messages`),
  limits, consent, library chunks.
- AMIRA stays stateless.
- The gateway keeps request metadata (time, key, alias, tokens, latency, status, cost) for budgets and
  audit. **Production does not store prompt or response bodies.** Proposed retention: 90 days.
- The gateway's database (keys, budgets, spend log) is a **local PostgreSQL on the AI VM**, not a schema
  in the iNDECS database, so the ecosystem stays independent. IT includes it in the VM's nightly backup.
  *(Builder's call.)*
- AIRS is no longer a separate client: it is a module inside iNDECS (ADR-383). Any AIRS use of AMIRA's
  catalogue goes through iNDECS's own token. AIRS gets no gateway key, which keeps document review off the
  cloud model.

## 6. Cloud-period safeguards

While the model is external, applicant data leaves MBSP. These need management sign-off before AMIRA
chat is enabled in production:

1. **Smaller context for cloud.** ADR-369 sends the PSP's name, email, district, join date, sign-in methods
   and up to 20 drafts. During the cloud period, send only: the pseudonymous subject, the current draft's
   checklist and progress, and library excerpts. No name, email, address or other drafts.
   This is a **contract change in both repositories**, not only an iNDECS setting. AMIRA's
   `Conversation.php` currently requires `context.profile` with fixed fields and `context.files`, rejects
   missing fields with 422, and writes "PSP: name <email>" into the prompt. The later plan makes `profile`
   and `files` optional in AMIRA (versioned schema, prompt omits absent fields), then adds an iNDECS
   setting in `App\Services\Amira\ContextBuilder` that stops sending them. Placeholder values are not used.
   *(Builder's call; confirm when planning that change.)*
2. **Consent text.** The "Persetujuan penggunaan maklumat oleh AMIRA" text must state that an external
   provider processes the question during the interim period. Existing consents need re-acceptance.
3. **Provider terms.** No training on MBSP data, a data processing agreement, disclosed processing region
   (Malaysia preferred), LiteLLM support, JSON-schema output, acceptable Bahasa Melayu.
4. **Spend caps.** A monthly budget per gateway key, staging lower than production.
5. **Kill switch.** `AMIRA_ENABLED=false` in iNDECS, or disabling the key in the gateway, returns users to
   the scripted "Panduan asas" guidance without a deployment.

**Staging holds real applicant data** (owner, 2026-12-06). The same safeguards therefore apply on
staging: AI chat on `indecs-st` stays off until items 1–4 are in place there, except for testing with
synthetic test accounts whose drafts contain no real data.

## 6a. Go-live critical path (January 2027)

Because chat must be on at go-live, these must all finish in roughly four weeks. Work in parallel:

| Track | Done when | Owner |
|---|---|---|
| Provider | Management picks a provider; account, no-training terms and DPA in place; key issued | Management, programme owner |
| VMs | `ai` and `ai-st` built, DNS, internal TLS, egress rule working | IT |
| Contract change | AMIRA accepts the reduced context; iNDECS sends it (§6 item 1); tests green in both repos | Programme team |
| Consent | New consent text approved; re-acceptance flow live | Programme owner |
| Gateway | LiteLLM installed, `amira` key with budget, `amira-chat` alias passes AMIRA's evaluation questions on the chosen model | Programme team |
| Rehearsal | `amira:check` from `indecs-st` through `ai-st`, synthetic accounts, kill switch tested | Programme team |

**Fallback if the VMs are late:** run AMIRA and the gateway temporarily on `indecs` itself (loopback
only, same settings except `AMIRA_SERVICE_URL=http://127.0.0.1:8770`), with the same egress rule from
10.10.1.65. Move to `ai` as soon as it exists; this is a documented temporary exception to approach A,
not a change of direction.

**If the provider or DPA is not ready:** chat cannot be switched on lawfully. iNDECS goes live with the
scripted guide and the owner is told the date slips, rather than sending data without terms.

The free applicant precheck stays as AGENTS.md describes: no paid or cloud generative AI before
submission. AMIRA chat is guidance, not precheck.

## 7. Moving to the GPU server (Stage 2)

1. GPU server online on the private network with vLLM serving the chosen models.
2. Add the local model behind each alias in the gateway; run AMIRA's evaluation set against it.
3. Switch the alias, watch for one week, then remove the cloud model, revoke keys and close egress.
4. Restore the full AMIRA context (step 1 of §6) only after the owner confirms.

## 8. Decisions left open

| Item | Proposal | Who decides |
|---|---|---|
| Interim provider | Comparison in [ai-cloud-provider-comparison](../../integration/ai-cloud-provider-comparison.md) | Management |
| Operator of the AI VMs | IT owns the OS and network; the programme team owns AMIRA, gateway configuration and keys | IT and programme owner |
| AIRS document review on cloud | Stays off until the GPU server: drawings and documents are more sensitive than chat | Owner |
| Gateway log retention | 90 days metadata, no bodies in production | Owner |
| Deployment access and tooling on the AI VMs | Programme team gets SSH (key only) and sudo for its services; LiteLLM runs as a native Python service under systemd unless IT allows Docker | IT (asked in the VM request) |
| Internet egress path | Direct HTTPS rule by hostname (FQDN); if traffic must pass a TLS-inspecting proxy, the gateway is given the proxy settings and the MBSP CA bundle | IT (asked in the VM request) |

## 9. Deliverables of this step

- [ADR-449](../../adr/ADR-449-ai-services-server-and-interim-cloud.md)
- Ecosystem decisions E-022 and E-023 in `MBSP AI Ecosystem/DECISIONS.md`
- [IT request for the AI VMs](../../integration/ai-services-vm-request.md)
- [Cloud provider comparison](../../integration/ai-cloud-provider-comparison.md)
- [Runbook: AI services server](../../runbooks/ai-services-server.md)

Next plans, January-critical (§6a): the reduced-context contract change in AMIRA and iNDECS, the consent
text and re-acceptance, the gateway build. Later: MATRIX/MINDA services, the ecosystem platform
application.
