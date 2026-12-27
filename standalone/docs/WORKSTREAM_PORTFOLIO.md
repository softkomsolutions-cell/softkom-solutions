# Private portfolio release

The Project management screen is available to active organization administrators. Each portfolio is scoped to both the signed-in user and organization, including import, list, and detail views. It uses existing Django authentication and CSRF protection.

## Release
1. Confirm installed app revision, active virtual environment, existing database connection, and pending migration plan. Back up the dedicated operations database using the established private backup method. Confirm recovery access.
2. Release the reviewed source into the existing standalone app without replacing environment settings, private media, WordPress, or the separate PM Hub receiver. Run Django checks and inspect the migration plan. The only new schema change is additive core.0004_workstream. If other pending migrations exist, stop for review.
3. Apply core.0004_workstream, collect static if needed, restart the existing runtime, verify health and authenticated workspace. If release fails, restore prior code/runtime and leave the additive table intact. Do not reverse a migration that would remove imported data.
4. Sign in as intended portfolio owner. Workspace > Project management > Import master register. Select the private JSON file in softkom-workstreams-v1 format, preview and verify count and related record matches. Select same file, tick Import new workstreams and submit. Verify count, owner access, finance/diary data and underlying record links. Re-import preserves existing rows.
5. Existing tenders and leads are linked and never modified. Import creates no quote, order, financial transaction, email, invitation, scheduled task or account. Calendar/financial values are snapshots, not live synchronization.

Never commit or serve the private import payload in a public source tree or public document root. Do not deploy the development SQLite database.

## Checks
Run python manage.py test core and python manage.py makemigrations --check --dry-run in a safe local/test environment. Production database access must use existing configuration and verified backup.
