# TG Signup

Purpose: TG Signup lets convention attendees sign up for the newsletter through a public form and gives TG officers an admin interface to review signups and interact with Mailchimp.

A neutral Laravel 13 application with Blade and Vite, a database-backed local verification step, and no sign-in flow. This checkout can be set up independently of a documentation workspace.

## Local setup

1. Use PHP 8.5 with Laravel's required extensions and `pdo_mysql` for MariaDB or `pdo_sqlite` for approved SQLite. Use Composer 2 and Node 24 with npm. Check that Git ignores `.env`, real SQLite files and sidecars under `database/`, `vendor/`, `node_modules/`, `public/build/`, and `public/hot`. Keep `.env.example` and the lockfiles trackable.
2. Run `composer install --no-interaction`. If needed, copy `.env.example` to `.env`. Set `APP_NAME`, `APP_ENV=local`, `APP_DEBUG=true` and `APP_URL` to the confirmed Herd HTTPS URL. For a fresh app with no key, run `php artisan key:generate` once. Preserve existing keys.
3. Default to a new empty Herd MariaDB database and a user scoped to it. Set `DB_CONNECTION=mariadb` and the verified service host, port, database, user and password. For approved disposable SQLite, create the empty file under `database/`, set `DB_CONNECTION=sqlite` and an absolute `DB_DATABASE`, and confirm the file is ignored. Leave `DB_URL` unset unless it is the approved connection configuration. Verify the target independently before migrating. Sample commands below use illustrative values. Run `php artisan migrate` only after the matching target check succeeds. Existing retained data requires separate migration and recovery approval.
4. Run `php artisan migrate:status`, then `npm ci` and `npm run build`. Link the application checkout in Herd, with `public/` as the Laravel web root, and enable HTTPS. Open the confirmed HTTPS homepage and `/up` to check the page, assets and health. See [Herd site setup](https://herd.laravel.com/docs/windows/sites/managing-sites) and [Herd HTTPS](https://herd.laravel.com/docs/windows/sites/securing-sites).
5. Open `/_setup/database` on the local site. Expect `{"database":"ok"}` and a query against the migrations table in [Herd Insights](https://herd.laravel.com/docs/windows/debugging/insights) when capture is enabled. The route is local only and returns no row contents. Without capture, record the successful Laravel read and leave capture deferred.

```powershell
php artisan setup:verify-database --driver=mariadb --database=local_example --host=127.0.0.1 --port=3306
# Alternative, using the already confirmed absolute SQLite file
php artisan setup:verify-database --driver=sqlite --database="$PWD/database/local.sqlite"
```

## Ribbon registration

Set `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` for the target environment. For local browser checks, use Cloudflare's [documented visible test key pair](https://developers.cloudflare.com/turnstile/troubleshooting/testing/#test-sitekeys). Dev needs the approved hostname-restricted Dev widget and an `APP_URL` matching that hostname. Use separate production keys at cutover. Keep the secret in the environment's approved credential storage. Apply the registration migration to the verified target within its approval.

Registration uses Laravel's session lock to serialize submissions and their replays. Keep a server-side session driver and a cache store that supports atomic locks and is shared by all PHP processes serving the app. The starter's file stores work for a single host with shared storage.

## TG UI

Signup installs TG UI 0.1.0 from the tracked package in [packages/tg-ui](packages/tg-ui/README.md). During a normal Composer install, the app discovers the package and publishes its bundled CSS and JavaScript to the ignored public vendor directory. Forge's existing Composer install runs the same hook before activation. The app's Vite build remains separate.

For the local Style Guide, set `TG_UI_GUIDE_ENABLED=true` in the local `.env` and open `/style-guide`. If local config or routes are cached, clear those caches after changing the setting. The Guide defaults to disabled and the package limits it to the local environment.

## Staff access

Open `/admin` to sign in with a Tabletop Gaymers Microsoft tenant member account. Configure the existing single-tenant app's client ID, secret value, tenant ID, and the exact HTTPS callback and signed-out URLs under `/auth/microsoft/callback` and `/signed-out` for the environment. Enable the `acct` optional claim on ID tokens. Set the fixed administrator's approved tenant and object IDs using the `MICROSOFT_BOOTSTRAP_*` variables in the example environment.

Apply the Microsoft identity and manager audit migration to the verified target before using staff access. Sign-in requires a signature-validated Microsoft ID token with the exact client audience, expected tenant and member account status. The application stores the verified tenant and object IDs, mutable profile details and local role state.

## Focused checks

Run `php vendor/bin/pint --test` and `php artisan test` from an uncached disposable checkout with the SQLite extension. The tests use isolated configuration and a disposable file for the database target check. For a fresh asset check use `npm run build`. The release indicator defaults to LOCAL for `APP_ENV=local` and REMOTE DEV for `APP_ENV=development`. Set `APP_RELEASE_INDICATOR=false` to hide it. When known, provide `APP_RELEASE_BRANCH` and the full `APP_RELEASE_REVISION` before caching config. Production has no indicator by default.

## Troubleshooting

| Symptom | First check |
| --- | --- |
| Wrong hostname or untrusted certificate | Check the linked checkout, web root and HTTPS in Herd, then confirm `APP_URL`. |
| Wrong database or connection refused | Check the selected driver, service and account, then rerun the target verifier. Apply migrations only once it passes. |
| Assets missing or linked to the wrong host | Check for an active Vite server or stale `public/hot`. Check the built manifest and run `npm run build`. |
| Wrong GitHub checkout or deployed revision | Compare the approved repository, branch, and full SHA with the actual local checkout or active hosted release. |

See the [Laravel install guide](https://laravel.com/docs/13.x/installation) and the [license](LICENSE.md).

## Winner notifications

Build the Vite assets for the Quill editor and apply the additive winner-notification migration to the approved database. The draw uses the application’s Laravel database queue even when the default connection is sync. Start the shared database worker with the configured `WINNER_MAIL_QUEUE` in its queue list (default `winner-notifications`). Run Laravel’s scheduler each minute so it can release interrupted draws and recover unsettled dispatch even when the worker is down.

With `MAIL_MAILER=smtp`, local Herd can use loopback capture, and local and Dev (`APP_ENV=development`) can use authenticated implicit TLS to `smtp-testmail.tabletopgaymers.org:1025`. Other SMTP destinations leave winner notifications disabled. For an approved Graph cutover, set `WINNER_MAIL_TRANSPORT=graph` and the dedicated `WINNER_GRAPH_*` mailbox and app credentials. Graph outside production requires an approved `WINNER_GRAPH_TEST_RECIPIENT`. Review the queue and test data before changing destinations. Graph acceptance is recorded as Submitted for delivery. Replies and bounces go to the configured mailbox.
