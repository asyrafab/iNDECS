# ADR-431: PKM list sorting and adjustable columns

Date: 2026-11-27. Status: accepted for the owner's list-control request.

The PKM application list offers a sort field and ascending/descending order. Whitelist
supported fields before querying; sort the authorised filtered query before pagination
and export, with stable reference/ID tie-breakers. Default order remains latest receipt.
Rujukan Fail Induk remains the primary reference. Site sorting and display prefer the
same primary site; stage/status sorting uses Bahasa Melayu labels.

The seven columns have independent widths. A fixed-layout table gives proposal text
more space by default, wraps long content and scrolls within its card on narrow screens.
Progressively enhanced header separators support pointer/touch drag and keyboard arrows,
Home/double-click to restore a column, and a reset-all button. Width bounds/defaults,
spacing and colour come from tokens. Browser storage saves numeric widths only under
`indecs.table-widths.pkm-applications.v1`; no record data is stored. Blocked/corrupt
storage must not disable resizing or sorting. No application data or access rules change.
