# AI services server (ADR-449)

The `ai` VM (staging: `ai-st`) runs the AMIRA service and the AI gateway. iNDECS calls AMIRA; AMIRA calls
the gateway; only the gateway calls the model provider. Design:
[server layout](../superpowers/specs/2026-12-06-ai-ecosystem-server-layout-design.md).

Status: the VMs are requested, not built. This runbook is the target procedure. Commands are checked when
the first VM is built.

## 1. AI gateway (LiteLLM)

- Install LiteLLM proxy in a dedicated system user and Python virtual environment, run under systemd,
  listening on `127.0.0.1:4000` only.
- Use a small PostgreSQL database on the VM for keys, budgets and spend logs.
- Keep the provider key in the service's environment file (`/etc/litellm/env`, mode 600). Never in
  configuration that is copied around, and never in the iNDECS or AMIRA `.env`.
- Model aliases in `config.yaml`:
  - `amira-chat` → the chosen interim provider model (the only enabled alias);
  - `matrix-vision`, `minda-reason`, `mbsp-embed` → not defined until their own decisions.
- Production: turn off storage of prompt and response bodies; keep spend logs 90 days.
- Create one virtual key per client:
  - `amira` key: allowed models `amira-chat` only, monthly budget set by the programme owner;
  - staging gets its own, lower budget.

## 2. AMIRA service

- Deploy `Documents/AMIRA` with PHP-FPM behind nginx on port 443, using the internal TLS certificate.
  Only `/health` and `/api/v1/*` are served.
- AMIRA `.env`:
  - `AMIRA_CLIENT_TOKENS='{"indecs":"<64-hex token>"}'` (production and staging tokens differ)
  - `AMIRA_LLM_BASE_URL=http://127.0.0.1:4000/v1` (plain HTTP is allowed only on loopback)
  - `AMIRA_LLM_MODEL=amira-chat`
  - `AMIRA_LLM_API_KEY=<the amira gateway key>`
  - `AMIRA_LLM_TIMEOUT=120`
- Check: `curl https://ai.mbsp.gov.my/health`.

## 3. iNDECS

`.env` on `indecs` (or `indecs-st` with `ai-st`):

- `AMIRA_ENABLED=true` only after the ADR-449 production conditions are met
- `AMIRA_SERVICE_URL=https://ai.mbsp.gov.my`
- `AMIRA_SERVICE_TOKEN=<the same token as in AMIRA_CLIENT_TOKENS>`

Trust the MBSP internal CA on the iNDECS server so PHP accepts the certificate. Then run
`php artisan config:cache` and `php artisan amira:check`, which must print the model name and a reply.
The `amira` queue worker stays on the iNDECS server ([AMIRA chat runbook](amira-chat.md)).

## 4. Stopping AI quickly

| Need | Action | Effect |
|---|---|---|
| Stop all AI chat | iNDECS `AMIRA_ENABLED=false`, `php artisan config:cache` | Panel uses saved local guidance |
| Stop model calls only | Block the `amira` key in the gateway | Replies become "Panduan asas" |
| Provider outage | Nothing | Replies become "Panduan asas" automatically |

## 5. Moving to the GPU server

1. Add the on-prem vLLM endpoint as a second deployment under `amira-chat` in the gateway, then run AMIRA's
   evaluation questions against it.
2. Make the local model the only deployment for `amira-chat`; watch for one week.
3. Revoke the cloud provider key, remove it from `/etc/litellm/env` and ask IT to close the egress rule.
4. Restore the full AMIRA context only after the owner confirms.
