# InfoCancer GSC

InfoCancer GSC is a French-language Symfony application for monitoring organic search performance. It imports daily Google Search Console (GSC) data into a relational database, compares periods, and helps an editorial team decide which pages to review. The core reports run locally against imported metrics. Gemini analysis is optional.

## Business objectives and features

- Identify pages gaining or losing clicks, pages with high visibility but low click-through rates (CTR), and well-ranked pages worth protecting.
- Narrow a comparison by device, URL prefix, site section, template, or saved page set. Export report data as CSV.
- Record optimization actions and compare performance around each change. The default windows cover 28 days before the action and 28 days starting three days afterward. These comparisons show association and cannot establish causality.
- Inspect on-page SEO signals and generate editorial recommendations for selected pages.

## Technology stack and architecture

PHP and Symfony 7.4 serve both web requests and console commands. Controllers delegate to services wired through Symfony's dependency injection container. Doctrine ORM handles entity persistence and DBAL handles bulk inserts and reporting SQL. Twig renders the interface, with AssetMapper, import maps, Stimulus, and Turbo providing browser behavior.

| Path | Responsibility |
| --- | --- |
| `src/Controller/` and `src/Command/` | HTTP and CLI entry points |
| `src/Service/Google/` | OAuth, property discovery, and metric imports |
| `src/Service/Seo/` | Comparisons, scoring, site taxonomy, page inspection, and action tracking |
| `src/Service/Ai/` | Prompt templates, batch orchestration, Gemini client, and report rendering |
| `src/Entity/` and `src/Repository/` | Doctrine mappings, queries, and aggregation |
| `src/Message/` and `src/MessageHandler/` | Messenger messages and handlers |
| `templates/` and `assets/` | Twig views, browser scripts, and styles |
| `config/` and `tests/` | Framework configuration and regression tests |

## API integrations and data flow

### Google Search Console

Google's PHP client requests read-only Search Console access and the account email. The application checks OAuth state against the session, stores the connection, refreshes expired credentials, and lets the operator select an active property.

`GscSyncService` requests finalized Search Analytics rows by date, page, and device in pages of 5,000. It writes parameterized batches of up to 250 rows. The default import covers 56 days ending three days ago to accommodate reporting lag.

**Import recovery.** A sync deletes the property's existing rows for the requested dates before loading replacements. A failed import can leave a partial range. Check the sync status and rerun the same dates after resolving the failure. Avoid overlapping imports.

### Database design and reporting

- `User` stores local login identities. `GscConnection` stores Google authorization data. `GscProperty` identifies a site and `GscSyncRun` records import dates, status, row count, and errors.
- `GscPageMetric` has a unique key on property, date, page hash, and device. Reports compute CTR from total clicks divided by total impressions and weight average position by impressions.
- `PageSet` and `PageSetItem` group URLs. `PageSeoSignal` stores page observations and `OptimizationAction` records dated interventions.
- `AiReport` persists report progress and results. `AiSystemPrompt` holds configurable instructions.

`GscComparisonService` caches comparisons for 120 seconds. `ImpactScorer` ranks pages using impressions, the gap to a 5% CTR target, absolute click changes, and position bands. These rules work without an AI key.

### AI-powered features

`AiAdvisorInterface` is bound to `GeminiAdvisor`. The web workflow extracts page content, analyzes up to three pages per batch, saves progress, and produces a synthesis. Interrupted steps can resume. The client supports fallback models for selected API failures. Review the configured model and fallback list against your account's availability.

Generating a report can send URLs, extracted page text, search performance data, and prompts to Google Gemini. Use authorized data and review generated recommendations before acting on them. The taxonomy and prompts contain InfoCancer-specific assumptions.

## Installation and configuration

Use PHP 8.3 or newer for development with PHPUnit 12 (the application declares PHP 8.2+), Composer 2, and a dedicated MariaDB database. Enable PDO MySQL, ctype, iconv, DOM/XML, and mbstring. The included Compose database service uses PostgreSQL. The instructions below use MariaDB independently of Compose.

### Environment variables

Both `.env` and `.env.local` are ignored. Before running Composer, create a root `.env` **in a fresh clone only** with these development defaults.

```dotenv
APP_ENV=dev
APP_DEBUG=0
DEFAULT_URI=http://127.0.0.1:8000
DATABASE_TABLE_PREFIX=icgsc_
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0
MAILER_DSN=null://null
GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/gsc/oauth/callback
GOOGLE_CLIENT_ID=replace-me
GOOGLE_CLIENT_SECRET=replace-me
GEMINI_API_KEY=replace-me
GEMINI_MODEL=gemini-flash-latest
```

Set private values in `.env.local`. Generate a unique `APP_SECRET` with `php -r "echo bin2hex(random_bytes(32));"`. Replace the database credentials, URL-encode reserved characters, and match `serverVersion` to your server.

```dotenv
APP_SECRET=replace-with-generated-secret
DATABASE_URL="mysql://gsc_user:replace-password@127.0.0.1:3306/infocancer_gsc?serverVersion=11.5.2-MariaDB&charset=utf8mb4"
```

Override `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` in `.env.local` for live imports. Set `GEMINI_API_KEY` and optionally override `GEMINI_MODEL` for AI reports.

### Initialize an empty development database

The repository ignores `migrations/` and ships no migration versions. Create a fresh schema from the entity mappings. For an existing database, obtain the matching migration history before making schema changes.

```sh
composer install
composer check-platform-reqs
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:schema:create
php bin/console doctrine:schema:validate
php bin/console app:create-admin admin@example.test "replace-with-a-unique-password"
```

Skip database creation if an administrator already provisioned an empty database. The admin command also resets an existing account with the same email. Its password argument can appear in shell history and process listings. Use a private development environment.

## Running the application

```sh
php -S 127.0.0.1:8000 -t public
```

1. Sign in at [the local login page](http://127.0.0.1:8000/login).
2. Enable the Search Console API in your Google Cloud project. Configure a web OAuth client with the exact `GOOGLE_REDIRECT_URI` above. Allow the `webmasters.readonly` and `userinfo.email` scopes. For an OAuth app in testing, add the authorized Google account as a test user.
3. Open [/gsc](http://127.0.0.1:8000/gsc), connect an account with access to the property, refresh the list, activate a property, and run a sync.
4. Open [/gsc/report](http://127.0.0.1:8000/gsc/report) and compare two periods. Keep the browser tab open during stepwise AI generation.

### Automation

With an active property, run these commands individually as needed. The last command calls Gemini and may incur charges.

```sh
php bin/console app:gsc:sync
php bin/console app:gsc:report --days=28
php bin/console app:gsc:ai-report --days=28 --device=ALL
```

Use `--start=YYYY-MM-DD --end=YYYY-MM-DD` on the sync command for a specific range. No schedule is installed. For queued imports, initialize Messenger storage once, then run the consumer in a separate terminal.

```sh
php bin/console messenger:setup-transports
php bin/console messenger:consume async
```

Submit work with `php bin/console app:gsc:sync --async`. Messenger allows three retries and routes exhausted messages to `failed`. Manual web sync runs inline. AI messages use the synchronous transport.

## Security and reliability

Symfony handles password hashing, session login, and login CSRF protection. Application routes require `ROLE_USER` except for login and framework development paths. Treat the active property as shared across trusted operators.

Google tokens are stored as text in the database. Restrict access to the database, backups, and `var/`. Monolog writes development logs to `var/log/dev.log`. Debug logging can capture credentials and SQL parameters. Keep debug disabled with real accounts.

For deployment, serve only `public/` over HTTPS, set `APP_ENV=prod` and `APP_DEBUG=0`, inject private configuration, install dependencies without development packages, and run `php bin/console asset-map:compile`. Supervise a worker if using queued imports.

## Testing

Run the PHP and browser workflow regression tests from the repository root. The JavaScript suite uses Node.js with the built-in test runner and requires no npm installation.

```sh
php bin/phpunit
node --test tests/ai-retry.test.cjs
```

The tests cover report rendering, model retries, batch resumption, and browser recovery after interrupted requests. They do not verify live OAuth, database imports, or provider availability. For a manual check, sync an authorized test property, verify the imported date range and row count, and compare the report totals with the same filters in Search Console.
