---
paths:
  - 'app/Http/Controllers/TokenController.php,resources/views/pdf/token.blade.php,tests/Feature/TokenControllerTest.php'
---

# Views Pdf Feature

## Generate category-coded token references
Automatically generated token references use the selected service category code followed by a hyphen and eight random digits (for example, DL-01234567). Token PDFs show received/generated dates, creator, requirement, and notes; omit approved-worker, BHC-number, and file-holder fields.

## Omit internal remarks from portal PDFs
Portal users reach the shared pdf action through portal.tokens.pdf (view policy, 404 for other entities). The Notes block prints internal staff remarks, so the PDF view hides it whenever the signed-in user is a portal user; staff PDFs keep it.
