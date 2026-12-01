---
paths:
  - '{app/Http/Controllers/PortalUserController.php,app/Http/Requests/PortalUserRequest.php,resources/views/portal-users/**,app/Models/User.php}'
---

# Portal Users

## Soft-delete portal logins and release their identifiers
"Agency & Company Users" deletes a login by tombstoning its email, clearing agency_id/company_id and soft-deleting it, so tokens and history keep their author while the email and record can get a new login. The linked agency or company is fixed once the login exists. Relations that show who created or changed something use withTrashed().
