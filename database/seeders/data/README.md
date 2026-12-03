# Historical support-log seeding

`logs:seed` imports historical support logs from CSV. It only **inserts** new
`support_logs` rows. It never updates or deletes an existing log.

## Safe workflow

```bash
# 1. Validate (read-only, no database writes)
php artisan logs:seed --create-missing --dry-run

# 2. Import
php artisan logs:seed --create-missing

# 3. Run it again if you want; already-imported rows are skipped
php artisan logs:seed --create-missing
```

`--create-missing` creates missing departments, item types and issue types. It
never creates users and never resets passwords. If a worker is missing, the
command stops and lists the name/email that needs to exist first.

## Departments

The sample file uses `Exectives` and `prize`, which do not exist in the default
seeders. With `--create-missing` they become:

- `Exectives` -> department `Executives` (`executives`)
- `prize` -> department `Prize` (`prize`)

If either should map to an existing department instead, use an alias:

```bash
php artisan logs:seed --map-department=exectives=corp-gov --map-department=prize=pr --dry-run
php artisan logs:seed --map-department=exectives=corp-gov --map-department=prize=pr
```

## Other files

Headerless 7-column files (like `app/Private/Imports/daily_logs.csv`) need a
fallback department:

```bash
php artisan logs:seed app/Private/Imports/daily_logs.csv --department=training --dry-run
```

The command is all-or-nothing: if any row has a bad date, empty required field,
unknown user or unknown reference value, nothing is imported. Fix the listed
rows and run it again.

## Idempotency

Rows are matched on date, initiator, department, item, issue type, details,
status and worker. The same row in the file is therefore not inserted twice.
Identical rows inside the same file are preserved by default; pass
`--collapse-duplicates` to import each distinct row only once.

## Timestamps

`created_at` and `updated_at` are set to the issue date at 09:00, so imported
history sorts correctly. `resolved`/`closed` rows get `resolved_at`; `closed`
rows also get `closed_at`.
