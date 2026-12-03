# Compact student directory — 2026-12-03

The owner requested less space above the student list and substantially shorter phone cards, with small inline actions.

Below 1024 pixels, search and cohort selection share one compact toolbar. Main group, gender, survey participation and row count are collapsed behind a filter button, which shows the number of active advanced filters. Selection persists when the panel closes; Clear filters resets advanced filters while keeping the cohort and search. The desktop keeps the cohort tabs, table and visible advanced filters. All inputs remain controlled through the existing query/filter state; the search input is not remounted while typing or loading results.

The directory's administrative actions are grouped under an accessible overflow button on phones/tablets. Existing permission checks, cohort scope, Gmail draft handling, imports, creation, registration preview and confirmation are reused. Escape and outside clicks close the menu. Desktop actions stay available in the header.

Phone/tablet student rows show photo/initial, up to two lines of name, university number, clinical year, main group and registration status. Optional survey status appears only for a selected survey. The name links to the complete profile; mail, edit and delete are separate 32-pixel icon targets with accessible names. Delete still uses the existing confirmation and server checks. Images load lazily and reveal the initial if unavailable. Batch/gender detail remains in the profile and desktop table.

This is a presentation-only change; no API, database, permission or academic calculation changes. Regression tests cover scope, email recipients and registration, plus menu navigation, filter state, search focus and read-only actions. Browser checks cover Arabic/English at 320, 390, 768, 1024 and 1440 pixels, actual row height and first-student position, keyboard focus, menu/filters, Gmail and registration dialog access. Deploy the committed production frontend assets through the usual cPanel workflow.
