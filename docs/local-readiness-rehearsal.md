# Local production-readiness rehearsal

Use the operator's disposable MariaDB instance on `127.0.0.1:13367`. Load the operator-provided process settings and a dedicated config cache path. Keep the ordinary Herd site's configuration and database separate. Use the detached rehearsal site at `http://tg-signup-rehearsal.test` for the browser volume pass. Verify the active checkout and application release before collecting evidence.

## Scenario and volume fixtures

The loader dry run reads fixture files and prints a manifest. The `--apply` option requires local Laravel and the exact configured and connected rehearsal schema. It refuses a populated schema and requires Mailchimp and winner delivery to be disabled. The operator verifies the connection and migrates only the named disposable schema before applying fixtures.

```powershell
php artisan setup:verify-database --driver=mariadb --database=signup_readiness_scenarios --host=127.0.0.1 --port=13367 --server-port=13367
php artisan readiness:fixtures scenarios --database=signup_readiness_scenarios --anchor=2026-12-08T17:00:00Z
php artisan readiness:fixtures scenarios --database=signup_readiness_scenarios --anchor=2026-12-08T17:00:00Z --apply
```

Run the operator-owned two-process concurrency probe on the scenario schema using its fixed clock. Record entry-first inclusion and latest-name deduplication, final-first rejection, distinct draws, and the order of calendar edits. Keep both processes on the verified scenario connection. The fixture anchor can be historical for this pass.

Use the volume schema for the normal HTTP flow. Choose a UTC anchor at or before the current time with the main event open in Chicago. Save the loader's resulting manifest with the asset and route evidence. Turnstile and Microsoft test sign-in may be enabled only in the isolated rehearsal settings. The loader creates `readiness-fixture-officer@tabletopgaymers.org` and `readiness-fixture-manager@tabletopgaymers.org` as local test sign-in stubs. Use the returned fixture IDs for any separately reviewed test grants.

```powershell
php artisan setup:verify-database --driver=mariadb --database=signup_readiness_volume --host=127.0.0.1 --port=13367 --server-port=13367
php artisan readiness:fixtures volume --database=signup_readiness_volume --anchor=$anchor --csv=$baselineCsv --apply
```

The volume CSV is the frozen 250-row `sample-250.csv` with SHA-256 `8236a0da81750f37a6abbf627c6449f7241bfbb8d812a7c19166183d2fc1d885`. Before HTTP activity or backfill:

| Count | Scenarios | Volume |
| --- | ---: | ---: |
| Events | 5 | 5 |
| Registrations | 25 | 275 |
| All giveaway entries | 18 | 268 |
| Main direct entries | 16 | 266 |
| Main distinct eligible addresses | 14 | 264 |
| Work rows, queue jobs and failed jobs | 0 | 0 |

When the main giveaway is disabled and re-enabled before any final draw, expect only `legacy-setup` and `selected-main` to gain a main entry. `legacy-overlap`, explicit declines and `selected-other` stay excluded. Verify the latest saved names of `repeat-latest` and `tie-latest` if sampled. Check against the eligible set after any additional HTTP submissions or earlier draws.

## Recovery and captured SMTP

On the verified volume schema set `DB_QUEUE=readiness-newsletter` and `WINNER_MAIL_QUEUE=readiness-winners`. Leave Mailchimp disabled. Use the approved capture-only `smtp-testmail.tabletopgaymers.org` SMTP configuration and set `WINNER_MAIL_TRANSPORT=smtp` only in the operating processes for this check. Stop the worker and any periodic scheduler before preparing the interrupted draw. Resolve all existing pending or sending winner notifications and unreleased draws, including work with no job row. Keep this schema exclusive through the single worker run. The command saves one draw and one pending notification for `recovery-winner@example.test` and prints the draw ID, notification ID, and deadline. It leaves dispatch for the scheduler.

```powershell
php artisan readiness:prepare-recovery --database=signup_readiness_volume --run-tag=$uniqueRunTag
# Once the printed deadline has passed, observe a real isolated scheduler invocation.
php artisan schedule:run
# Use the exact notification ID printed by preparation. Stop if verification fails.
php artisan readiness:verify-recovery-job --database=signup_readiness_volume --run-tag=$uniqueRunTag --notification=$notificationId
# Keep the scheduler stopped between verification and the single isolated worker.
if ($LASTEXITCODE -ne 0) { throw 'Recovery job verification failed' }
php artisan queue:work database --queue=readiness-winners --once --timeout=60
```

Check the draw status before the worker starts. Expect the winner list to be released with the first queue outcome unconfirmed. Require the verifier to match the sole queued payload to the winner notification job class, exact notification ID, first attempt, saved run-tagged subject, and synthetic recipient before starting the worker. After the worker exits, expect one accepted attempt, zero runnable jobs for the fixture, and one captured message titled `Signup readiness <run tag>`. Match the exact recipient, personalized body, and Reply-To. Record the capture Message-ID or exact run tag. If the outcome differs, pause and reconcile it before another send. Keep Graph and Mailchimp fakes in the process that handles their test jobs. Use the independently reviewed fixture scope for any cleanup.
