# ADR-448 — NADI by iNDECS entry and sign-in

Date 2026-12-01. Give NADI its own front page and staff sign-in in the same-origin rehearsal. Use **NADI by iNDECS** on the guest front page and **NADI** on sign-in, the signed-in meeting list and meeting screens. The entry lists published meetings the signed-in staff member can access. Guest links into a meeting return to their intended NADI page after sign-in.

Reuse the existing staff credentials, authentication driver, throttling and staff session. Authorise NADI access with the existing OSC grants and assignments. iNDECS continues to handle agenda authoring. An independent NADI deployment still requires its own delegated identity design.

The guest front page uses the approved full-viewport video, near-black gradient with a navy tint, and pearl-white sign-in controls. The NADI meeting list, hall and STENO use a navy gradient with translucent glass panels and pearl-white primary actions. The sign-in dialog uses a clearer glass surface over the video. These visual exceptions are scoped to NADI. Solid navy panels are available when blur is unavailable or reduced transparency is requested. The modal posts to the existing staff sign-in endpoint. The dedicated sign-in URL renders the same form for deep links and when JavaScript is unavailable. Reduced motion prevents automatic video playback.

The NADI brand uses the approved silver Roundtable mark with three figures around a central rectangle. Use it with the NADI wordmark and as the NADI tab icon. The iNDECS mark remains the parent identity.

The initial video is a silent illustrative loop made from AI-generated stills. To switch to real footage, place the new video and poster under `public/media/nadi/` and set the public-relative paths in `NADI_FRONT_VIDEO` and `NADI_FRONT_POSTER`. The bundled defaults are `media/nadi/front-page.webm` and `media/nadi/front-page.webp`. Rebuild the Laravel configuration cache on deployments that cache configuration.
