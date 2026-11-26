---
paths:
  - '{database/seeders/TeamFourWorkerSeeder.php,database/seeders/data/team_4_workers.json,tests/Feature/TeamFourWorkerSeederTest.php}'
  - '{database/seeders/WorkerSeeder.php,database/seeders/data/workers.json,tests/Feature/WorkerSeederTest.php}'
  - '{database/seeders/TokenSeeder.php,database/seeders/data/tokens.json,tests/Feature/LegacyDataSeederTest.php}'
---

# Data Feature

## Import Team 4 workers only against supplied references
Use the supplied BOESL Confirmation Ref. No. as the BHC/reference; never infer a token from company names. Normalize optional BHC prefixes, numeric padding, and two-/four-digit years without discarding the year. For shared BHC references, the user chose the latest non-deleted token by received_on then id descending. Skip missing/unmatched or conflicting references; preserve existing and soft-deleted passports. Keep source arrival and BOESL confirmation dates in remarks rather than flight dates.

## Match BOESL workers only to supplied references
WorkerSeeder replaces the Team 4 workbook source with applicant data from the BOESL SQL dump. Strip source BHC slash prefixes and surrounding quotes before using BhcReferenceService normalization; preserve years. Match only explicit BHC/token references, choose the latest received_on then id for shared BHC references, and skip missing, unmatched or conflicting references. Preserve existing and soft-deleted passports on reruns. Source user IDs belong to a different database; use the matched token creator.

## Append SQL token additions without replacing legacy records
The November BHC SQL dump supplements the original token dataset. Keep existing seed records; import missing tokens with their referenced companies, agencies and category codes. Resolve source user identities by email before names because accounts have been renamed. Source file status is separate from legacy file_status holder names. Store received_on consistently as a timestamp in seed data so the broader updateOrCreate key remains idempotent under date casts.
