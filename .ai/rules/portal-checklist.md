---
paths:
  - '{app/Models/Token.php,app/Models/DocumentRequirement.php,app/Models/TokenChecklistItem.php,app/Services/TokenChecklistService.php,app/Services/TokenJourneyService.php,app/Http/Controllers/PortalTokenController.php,app/Http/Requests/PortalTokenRequest.php,app/Http/Controllers/TokenReviewController.php,app/Http/Controllers/DocumentController.php,resources/views/portal/**,resources/views/tokens/partials/review.blade.php,database/seeders/DocumentRequirementSeeder.php}'
---

# Portal Checklist

## Keep portal drafts behind the submitted scope
Portal drafts are Token rows with is_draft=true. Token's `submitted` global scope hides them from every query, so staff pages, counts, reports and the Applicant Entry sync never see them; portal code opts in with withDrafts() and portal.* route binding includes them. A draft gets its final category-coded number and received date when submitted, and has no PDF.

## Configure required documents per category, not in code
A category's checklist is its DocumentRequirement rows, edited from the category page. DocumentRequirementSeeder (also run by its migration) holds the 2026 BOESL Visa Attestation checklist and skips a category that already has one. Each upload is a documents row of type checklist on the token's TokenChecklistItem; a replaced or removed file gets superseded_at and is never deleted. The VA "Number of workers" is required_visa_attestation, and worker thresholds use TokenCategory::workerQuantityField().

## Submit, resubmit and approve through the checklist service
"Submit" first saves the draft with its files, then submits only when TokenChecklistService::missingForSubmission() is empty, so a missing document never discards uploads. Resubmission also waits until every document marked missing or invalid is replaced. Approval needs every applicable required document verified or not applicable. is_sensitive files (passport, wage records) open only for administrators and the owning agency or company, and checklist remarks stay out of audit values.
