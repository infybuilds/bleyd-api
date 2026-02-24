# Legacy PH Locations Seed Data

Place the SQL dump file used by `LegacyPhLocationsSeeder` here as:

- `legacy_ph_locations.sql`

Seeder resolution order:

1. `BLEYD_LEGACY_SQL_PATH` (explicit env override)
2. `database/seeders/data/legacy_ph_locations.sql`
3. `database/u633068197_bleyd_db.sql` (legacy local fallback inside this repo)
