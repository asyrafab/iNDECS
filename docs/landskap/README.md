# iNDECS Landskap programme

Planning baseline: 2026-11-18. Status: draft for departmental validation.

Delivery sequence: [phased implementation plan](../department-management/phased-implementation-plan.md). Landskap adopts the shared queue in Phase 1, assessment/field services in Phase 2, PL official outcomes in Phase 3 and maintenance/final acceptance in Phase 4.

## Complete departmental record

Use the shared [blueprint](../department-management/complete-record-blueprint.md), [legacy Building comparison](../department-management/legacy-building-comparison.md) and [gap register](../department-management/capability-gap-register.csv). Filter the register to `LAND-*`, `CORE-*` and `OPS-*`.

Current evidenced slice: PL officer registration, landscape particulars, scoped list/detail workspace, document catalogue and verification, correction/resubmission and transition to fee assessment. Aggregate tree/area fields and species text do not establish a per-tree inventory or full technical assessment. Public availability and deployed configuration need separate verification.

Proposed work:

1. **LAND-01:** validate existing PL registration and document workflow with departmental forms and examples.
2. **LAND-02:** complete technical assessment, confirmed planting/tree inventories, locations, standards and quantity reconciliation.
3. **LAND-03:** complete recommendations, authorised decisions, conditions and letters; confirm whether fees apply.
4. **LAND-04:** complete maintenance periods, inspections, replacement/defect obligations and final acceptance.
5. Validate correspondence, tasks, visits, meeting actions and reporting against the shared operations scope.

The nominated JLAND owner should confirm application/service variants, units, document requirements, planting/maintenance obligations, inspection evidence, approval powers, fees and closure rules. Building CCC and SKP processes are not Landscape defaults.

Acceptance includes a valid PL case, an amendment, approved plan/quantity reconciliation, maintenance completion, unresolved defects/replacement obligations and denied role/district access. Department delivery proceeds concurrently under ADR-212.

Source evidence: [workspace test](../../tests/Feature/LandskapWorkspaceTest.php), [registration service](../../app/Services/LandskapRegistrationService.php) and [workflow configuration](../../database/seeders/LandskapWorkflowSeeder.php). These references do not claim a fresh test pass or production readiness.
