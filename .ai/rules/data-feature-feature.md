---
paths:
  - '{database/seeders/UserSeeder.php,database/seeders/TokenCategorySeeder.php,database/seeders/TokenSeeder.php,database/seeders/data/token_categories.json,tests/Feature/UserSeederTest.php,tests/Feature/TokenCategorySeederTest.php}'
---

# Data Feature Feature

## Use BHC dump categories and password hashes
Seed all 12 BHC dump categories by code, updating their source details and display order. Map legacy Change Pre Worker seed records to the dump's Worker Replacement (WR) category while preserving imported worker-change quantities. UserSeeder password hashes match the BHC dump by email; assign the existing hashes raw to prevent double hashing and replace them on reruns. Do not import source session or remember tokens.
