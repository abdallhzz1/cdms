# Staff directory Gmail action — 2026-12-02

Requested by the owner: email everyone from the clinical supervisor directory and department head directory using Gmail, like the student directory.

`StaffBulkEmailAction` opens a single Gmail compose link with unique, valid addresses in Bcc. It uses the existing `gmailComposeUrl` helper and its conservative URL length guard. The user writes and sends the message inside Gmail. The system sends no mail and needs no mailbox connection.

Supervisor addresses come from the complete workforce catalog already used by that screen; multi-hospital entries are deduplicated, with the authorized profile email available as a fallback. Head addresses come from all current department-head entries already returned by `/dept-heads`. Repeated assignments and addresses differing only in case do not duplicate recipients. Search and site/department display filters do not narrow the “everyone” action. Existing server permissions and catalog scope are preserved; no new endpoint or permission grant is added.

Empty/invalid addresses are excluded and the button is disabled if none remain. Addresses containing whitespace, multiple mailboxes or header injection delimiters are rejected. If a full Gmail URL exceeds the existing guard, a small dialog exposes the complete list and copies it while opening a short Gmail draft. Clipboard failure leaves the full list available for manual copying into Bcc; no recipient list is silently truncated.

Tests cover normalization, duplicates, URL encoding, empty addresses, large lists, both screen integrations and independence from display filters. Existing student-email regression tests remain unchanged. Deploy the committed frontend production assets; no database migration or backend change is needed.
