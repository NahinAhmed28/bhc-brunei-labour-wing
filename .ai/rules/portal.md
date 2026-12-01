---
paths:
  - '{app/Http/Controllers/Portal*,app/Http/Requests/Portal*,app/Policies/TokenPolicy.php,app/Services/Token*Service.php,resources/views/portal/**}'
---

# Portal

## Keep portal ownership and acceptance locks permanent
Portal ownership is based on the linked agency, including staff-created tokens. Set the portal user's entity on the server at creation and keep agency_id and company_id fixed on portal edits so a user cannot reassign document/feedback visibility. BHC acceptance is file_status=approved; accepted_at latches the portal-only lock even if staff later change status. Only admins and the token's linked portal users may see feedback text; redact linked legacy status notes and keep feedback text out of viewer-accessible audit metadata.

## Reopen portal changes only while sent back
After submission a portal user cannot edit fields or upload documents until an admin sends feedback. Token::isSentBackForUpdate() (open feedback not yet resubmitted) gates update and uploadDocuments; resubmitting or resolving that feedback locks the token again, and accepted/cancelled locks still win. The resubmit ability keeps only the ownership and acceptance checks so a repeated resubmission gets the service's validation error instead of a 403. tokens.portal_notes is the portal Note / Description: portal re-uploads may update it and store it as the DocumentUploaded activity note, while staff uploads exclude it.

## The portal is agency-only
Company portal logins were retired by the user: only agency-role users linked to an active agency can sign in (User::canAccessPortal()), the portal group uses role:agency, and provisioning, Agency Users and the master-record portal panel handle agencies only. Keep the company role and users.company_id, and keep isCompany() inside isPortalUser(), so a leftover company login stays blocked and never counts as staff. Provisioning only treats an email shared by several agencies as ambiguous; a company with the same email does not block the agency.
