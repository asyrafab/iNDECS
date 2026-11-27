# ADR-417: Selectable detailed record exports

Date: 2026-11-20
Status: Accepted; extends ADR-416 at the owner's request.

Department application lists expose a native disclosure with a grouped checkbox column picker. Officers can download selected columns in the submitted order, or all columns, using the same authorised list query and filters. No new component styling or JavaScript is required. `ApplicationExportColumns` is the explicit field allowlist; request values never become database column names or relation paths. Empty, duplicate, nested, unknown and other-department selections are rejected.

Available data includes record particulars, applicant/developer/owner/consultant contacts, all submitted party snapshots, lot numbers and particulars, sites and WGS84 coordinates, departmental fields, development components, document/revision metadata, stage history and merged Building provenance. Coordinates and party roles are exported only as recorded. An applicant is not automatically a developer; a name does not establish a shared identity. Original MJKP X/Y coordinates retain their original labels rather than being represented as WGS84.

Repeated values share a cell. Full-detail columns serialize explicitly selected record fields as Unicode JSON; they exclude document bytes, storage paths, user credentials and audit IP addresses. Party exports use submitted snapshots, not the current mutable party registry. Only required relations are added to the authorised query.

Excel column addresses work beyond Z. Values remain explicit strings, preserving leading zeros and preventing formula evaluation. When text exceeds Excel's 32,767 UTF-16 code-unit cell limit, the primary cell refers to `Butiran lanjutan`, which preserves the entire value in ordered fragments with the application reference and column label. No detail is silently truncated. Both sheets use Google Sans and frozen, filterable headers. Temporary files are removed on failure or after download.

Validation covers exact selected column order, multi-consultant snapshots, developer/owner separation, lots, decimal coordinates, empty and invalid selections, XML safety, continuation reconstruction, department/district scoping and all existing filter parity tests.
