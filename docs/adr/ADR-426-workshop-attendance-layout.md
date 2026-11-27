# ADR-426: Keep workshop attendance within the viewport

Date: 2026-11-25
Status: Accepted at the owner's request.

The attendance screen must not reuse the entry screen's 3:1 grid. Stack the
registration form and participant card so the five-column attendance table has
the available content width. Reuse panel-stack and table-wrap class names in
the standalone workshop stylesheet. Give the table wrapper keyboard focus and
an accessible label; constrain horizontal scrolling to this region on narrow
screens. Allow form grid items and controls to shrink within the viewport.
Keep the entry page's proportions, attendance data and registration unchanged.
