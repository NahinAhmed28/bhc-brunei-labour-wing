---
paths:
  - '{app/Http/Controllers/Portal*,app/Http/Requests/Portal*,app/Policies/TokenPolicy.php,app/Services/Token*Service.php,resources/views/portal/**}'
---

# Portal

## Keep portal ownership and acceptance locks permanent
Portal ownership is based on the linked agency/company, including staff-created tokens. Set the portal user's entity on the server at creation and keep both entity IDs fixed on portal edits so a user cannot reassign document/feedback visibility. BHC acceptance is file_status=approved; accepted_at latches the portal-only lock even if staff later change status. Only admins and the token's linked portal users may see feedback text; redact linked legacy status notes and keep feedback text out of viewer-accessible audit metadata.
