# ADR-416: Department record Excel download

Date: 2026-11-20
Status: Accepted

The fixed-column/batch-size/cell-length baseline below is extended by
[ADR-417](ADR-417-selectable-detailed-record-exports.md): officers can select detailed
columns, and oversized values continue onto a second sheet without truncation.

## Context

Officers need an Excel register of the records available in Planning and the other departmental workspaces.

## Decision

Each departmental application list offers **Muat turun Excel**, using the shared `partials/application-excel-download.blade.php` and existing card/button classes. The `*.export` GET routes retain their department access middleware and are throttled to ten requests per minute. The index action supplies exactly the same authorised, filtered query to `ApplicationExcelExport` before pagination. Export covers all matching records; the page number is ignored. Engineering retains its separate native PKT/PKP and LJUP permission scopes.

The download is a native `.xlsx` workbook containing the iNDECS reference, external/OSC reference, type, title, submission date/year, current stage/status, site districts/mukim/addresses and assigned officer. It is a record register, not a full relational database dump or document archive. Multiple site values share a cell. Workflow and audit history remain unchanged.

The shared writer uses the existing PHP ZIP/XML extensions without new dependencies. Rows are read in batches of 500 and worksheet XML is written to a temporary file. Explicit string cells preserve references and prevent formula execution; XML-invalid characters are removed and cell text is limited to Excel's 32,767 characters. The header is frozen, bold and filterable; the workbook uses Google Sans. More than 1,048,575 matching records requires narrower filters to fit one worksheet.

Responses use private/no-store caching and attachment disposition. Worksheet temporary files are removed after packaging; the workbook is removed after sending, including generation-error cleanup. No export is published to public storage.

## Validation

`ApplicationExcelExportTest` verifies all four departmental downloads, multi-page coverage, district and department boundaries, guest/public/inactive access rejection, Planning and Building filter parity, valid workbook XML, literal text cells and separation of native Engineering access from LJUP.
