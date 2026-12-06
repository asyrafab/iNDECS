# ADR-449 — AI services server and interim cloud model

Date 2026-12-06. Status: Accepted by the programme owner (layout and interim cloud). Provider not chosen.
Refines ADR-353 and ADR-369. Consistent with ADR-377.

## Context

iNDECS moves to `indecs-st` (10.10.1.70, 4 CPU / 8 GB) and goes live on `indecs.mbsp.gov.my`
(10.10.1.65, 8 CPU / 16 GB) in January 2027. Neither server has a GPU. AMIRA's model currently runs in
LM Studio on the developer PC, which staging cannot reach. The on-prem GPU server proposed on
30 November 2026 is not yet discussed and would not arrive before about July 2027.

## Decision

- **A separate AI-services VM**, `ai.mbsp.gov.my`, with a staging twin `ai-st.mbsp.gov.my`, hosts the
  AMIRA service and an AI gateway (LiteLLM). MATRIX, MINDA and the ecosystem platform will be added there
  later. AI services are not co-located on the iNDECS servers and not built into iNDECS.
- **Only the gateway talks to model providers.** Applications and AMIRA never hold a provider key. Models
  are addressed by gateway aliases (`amira-chat`, with `matrix-vision`, `minda-reason` and `mbsp-embed`
  reserved). Each client gets its own gateway key restricted to its aliases, so public AMIRA traffic
  cannot reach MINDA aliases.
- **Interim cloud model** behind `amira-chat` from go-live until the GPU server is in service. Moving to
  the GPU server changes gateway configuration only.
- iNDECS stays the system of record. AMIRA stays stateless. The gateway keeps request metadata only, not
  prompt or response bodies, in production.

## Conditions before AMIRA chat is enabled in production

- Management chooses the provider from the [comparison](../integration/ai-cloud-provider-comparison.md).
  The provider must not train on MBSP data, must sign a data processing agreement, must disclose its
  region, and must support JSON-schema output through LiteLLM.
- AMIRA's context is reduced for the cloud period: no name, email, address or other drafts.
- The AMIRA consent text names the external provider; existing consents are re-accepted.
- Monthly spend caps are set per gateway key.

AI chat must be on at the January 2027 go-live, so these conditions are go-live work. If the VMs are late,
AMIRA and the gateway run temporarily on `indecs` (loopback only). If the provider terms are not in place,
chat stays off rather than sending data without terms. Staging holds real data, so the same conditions
apply there; until then staging tests use synthetic accounts only.

## Consequences

- IT provisions two small VMs, internal DNS and TLS, and one HTTPS egress route from `ai` to the provider
  ([request](../integration/ai-services-vm-request.md)).
- `AMIRA_ENABLED=false`, or disabling the gateway key, keeps the scripted "Panduan asas" fallback as the
  outage path and kill switch.
- The free applicant precheck still uses no paid or cloud generative AI. AIRS document review does not use
  the cloud model unless the owner decides otherwise.
- Design: [server layout](../superpowers/specs/2026-12-06-ai-ecosystem-server-layout-design.md).
  Operations: [runbook](../runbooks/ai-services-server.md).
