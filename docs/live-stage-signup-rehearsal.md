# Live Stage Signup rehearsal

Use the in-place activation and reservation approved by Owl and Odin. Record the live full SHA from `/release-info`, the connected writer schema `deploy_signup_stage`, and the reservation before any fixture load. Retain the prior Stage rows. Keep Microsoft and Turnstile bypasses off, Mailchimp disabled, retention grants empty, and global schedulers stopped. Use the exact reserved Preview and the approved AI Signup Chrome profile for browser cases.

## Additive fixtures

Set the run and reservation in Laravel config before the command. The run is 1–32 lowercase letters, digits or hyphens and starts with a letter. The reservation is the active reservation identifier. Both are strings. The capture switch is a Boolean. Capture event IDs are a string of comma-separated positive integers with no spaces. Verify these values on the active release.

```dotenv
SIGNUP_STAGE_REHEARSAL_RUN=<run>
SIGNUP_STAGE_REHEARSAL_RESERVATION=<reservation>
SIGNUP_STAGE_CAPTURE_ENABLED=false
SIGNUP_STAGE_CAPTURE_EVENT_IDS=
SIGNUP_STAGE_CAPTURE_BROWSER_ATTEMPTS=
WINNER_MAIL_TRANSPORT=disabled
WINNER_MAIL_QUEUE=signup-stage-<run>
MAILCHIMP_ENABLED=false
TEST_MODE_MICROSOFT=false
TEST_MODE_TURNSTILE=false
```

Use the frozen `sample-250.csv` SHA-256 `8236a0da81750f37a6abbf627c6449f7241bfbb8d812a7c19166183d2fc1d885`. Choose a UTC anchor at or before now with Main open in Chicago and the expected setup timestamp clear of other events. Run the first command without `--apply`. Then run it once with `--apply` and retain the JSON manifest. The reservation and run supplied on the command line must match the independent effective config. The dry run validates the requested schema and fixture inputs offline. The write requires the CLI target, configured database and connected writer to agree on `deploy_signup_stage`, inserts all fixtures in one transaction, and rejects a reused event tag or fixture cohort.

```bash
php artisan readiness:fixtures stage --database=deploy_signup_stage --run-tag="$run" --reservation="$reservation" --anchor="$anchor" --csv="$csv"
php artisan readiness:fixtures stage --database=deploy_signup_stage --run-tag="$run" --reservation="$reservation" --anchor="$anchor" --csv="$csv" --apply
```

Expect 5 new events, 275 registrations, 268 entries and no new jobs. Main starts with 266 entries and 264 eligible addresses. In the ordinary manager UI, disable and re-enable Main. Expect exactly `legacy-setup` and `selected-main` to gain Main associations, for 268 Main entries and 266 eligible addresses. Enable Overlap and expect `selected-other` to join its one existing entry. Check zero associations to pre-existing registrations. Create a current-day event named `rehearsal-<run>-browser` through manager CRUD, initially disabled. Enable it and verify zero preloaded entries before the browser cases.

Use approved real Entra accounts. An ordinary officer can draw and export, while direct manager edits and retention are denied. With the run configured, only its six exact event slugs can be created, edited, or drawn. Their suffixes are `main`, `overlap`, `past`, `upcoming`, `recovery`, and `browser`. Existing event slugs stay fixed when names change. Check the fixed administrator boundary and leave retention grants empty.

## Capture and draws

Populate the allowlist with the exact event IDs approved for capture after event setup. Save the settings only through the approved Stage lane. Use `WINNER_MAIL_TRANSPORT=smtp`, `WINNER_MAIL_QUEUE=signup-stage-<run>`, and `SIGNUP_STAGE_CAPTURE_ENABLED=true`. Use authenticated implicit TLS to `smtp-testmail.tabletopgaymers.org:1025` with no URL or TLS verification override. The default queue setting stays as configured. Web and worker verify that the configured and connected writer both use `deploy_signup_stage` and share the database queue's `jobs` table. Every candidate address and final SMTP recipient must match the exact saved fixture or browser attempt.

Before starting any worker, verify its queue name, writer and table. For each runnable row on that queue, inspect the Laravel handler and command class, notification ID and expected attempt against the saved run-owned event, winner and exact synthetic address. Check for unexpected rows, reservations or duplicate attempts and stop if the inventory does not match. Keep the global scheduler and all other queue consumers stopped. Drain only the reviewed queue with an explicitly scoped worker under the operator's approved controls.

- Main over-request 267 records zero awards with 266 eligible. Regular 75 leaves 191. Final 25 leaves 166. Supplemental 10 leaves 156. Compare the saved final pool and verify replay adds no awards.
- Verify regular pickup HTML and CSV agree on 75 rows. Inspect Chrome print preview and cancel it. The three draws create 110 initial notification rows. Reconcile SMTP capture with the exact draw, recipient, attempt and run-tagged subject. Keep flags, mailbox and queues stable until all work is accounted for. Stop on ambiguous acceptance.
- Stop the scoped worker before turning capture off and clearing the event allowlist and browser attempt ledger. Record zero runnable or recoverable work for the run. Leave the reservation and existing data under Owl's disposition.

## 36 distinct native browser submissions

After Main closes, use thirty-six new forms in AI Signup for `browser-01` through `browser-36` at the exact domain `<run>.signup-rehearsal.test`. Submit through the ordinary form. Use these planned groups with six newsletter boxes checked and six unchecked per group. Mailchimp remains off.

| Address numbers | Giveaway choice | Expected additions |
| --- | --- | --- |
| 01–12 | Overlap | 12 entries, taking Overlap from 2 to 14 distinct addresses |
| 13–24 | Browser event | 12 entries, taking the Browser event from 0 to 12 distinct addresses |
| 25–36 | No entry | 12 registrations with no new entry |

Use Main as a referral on a subset to prove referral and giveaway choice remain independent. Count an address only after both the thank-you page and exact stored row are verified. If a visible CAPTCHA or ordinary rate limit blocks a batch, stop it and record the affected case and observed constraint. Keep the same distinct-address ledger for any separately authorized continuation.

For the separately approved `signup-dec08-live` continuation, `SIGNUP_STAGE_BROWSER_TURNSTILE_BYPASS` defaults to false. With Owl's activation approval, the fixed administrator may use the exception while signed in for cases 03–36. Keep global Turnstile test mode, Mailchimp, and winner delivery off. Enter the exact case marker `signup-dec08-live-browser-NN` in Comments and select the assigned giveaway option. The native widget and submission limits stay in place. Turn the exception off through the approved lane before capture activation. Until the rehearsal run and reservation are cleared, only the fixed administrator may register cases 01–36, and each normalized address can be saved once across both verification paths.

Leave the capture browser ledger empty during the Main draws. Before including any browser winner in a capture-enabled draw, use the read-only admin list and Stage writer to reconcile all 36 accepted registration IDs, exact emails and saved `submission_attempt_id` UUIDs against the browser evidence. Each address must have exactly one matching verified registration. With the worker stopped and its existing work reconciled, load `SIGNUP_STAGE_CAPTURE_BROWSER_ATTEMPTS` (Laravel string `stage-rehearsal.capture_browser_attempts`) via the approved lane as `01=<lowercase UUID>,02=<lowercase UUID>,…,36=<lowercase UUID>`. Use literal commas and no spaces or ellipsis in the setting. Every address number and UUID must occur once. An empty value permits only deterministic fixtures. A malformed ledger blocks capture, and a saved email/UUID mismatch blocks the affected draw, enqueue, or send.
