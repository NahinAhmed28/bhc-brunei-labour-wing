---
paths:
  - '{app/Http/Requests/TokenRequest.php,app/Http/Controllers/TokenController.php,resources/views/tokens/form.blade.php}'
---

# Tokens

## Limit worker demand fields to DLS tokens
Treat token category code DLS as Demand Letter Submission. Only DLS tokens may accept or retain demanded_workers and pre_selected; hide and discard those fields for every other category. Category code VA continues to use required_visa_attestation.

## Keep administrators on the page that matches receipt
Administrators use tokens.show (review) only while Token::isAwaitingReceipt(), and tokens.edit only once received; EnsureTokenStage (token.stage:review|edit) enforces it on pages and saves, and Token::staffUrl() is the one place that picks the page. Documents are reviewed only before receipt, so a resubmission always clears received_at and the token must be received again. Other staff keep tokens.show for every token.
