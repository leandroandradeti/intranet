# Intranet

![Demonstration intranet dashboard preview](docs/portfolio-preview.png)

A server-rendered PHP intranet for employee access, departmental administration,
dashboard systems, human resources requests, approvals, reports, and internal
operations.

The repository is primarily a portfolio and local demonstration environment.
It uses fictional or locally configured employee data by default. External
systems are not required for the base application, and cards may expose
demonstration behavior instead of navigating to a real destination.

## Overview

Intranet provides:

- Session-based authentication for active users.
- A central dashboard for internal systems, announcements, attachments, and
  user favorites.
- Role and permission-based administration of users and departments.
- Demonstration workflows for overtime, absence justification, shift changes,
  external services, approvals, and historical reports.
- Local administration tools for validating and synchronizing employee data.
- Light, dark, and colored themes stored with a safe fallback for the
  demonstration environment.

The application uses PHP server-rendered pages, Apache rewrite rules for
backward-compatible URLs, MySQL/MariaDB through `mysqli`, HTML/CSS/JavaScript,
and PHPUnit and Playwright for automated checks.

## Features

### Authentication and sessions

- Login by configured login, registration/matricula, or alias, based on user
  level.
- PHP sessions with strict and cookie-only mode.
- Session inactivity timeout of 15 minutes.
- Passwords stored as PHP password hashes.
- CSRF protection on state-changing operations.
- Authentication status and renewal endpoints.

### Dashboard

- Searchable system catalog and per-user favorites.
- HTTP health monitoring limited to explicitly allowed hosts and ports.
- Manual status indicators where automatic health checks are not applicable.
- Announcements and attachments served through authenticated routes.
- Theme preferences for individual users.

### Administration

- Users, departments, approval stages, roles, permissions, and system access.
- Employee source validation and imports for fictional or explicitly configured
  local data.
- Administrative review before detected employee changes become active.
- Operational logs and request-history views.

### Human resources demonstrations

- Overtime requests and approvals.
- Absence justification requests.
- Shift change requests.
- External service requests.
- Department-based approval configuration.
- Request lookup and historical reports.

## Technology Stack

| Category | Technology |
|---|---|
| Backend | PHP 8.2+ server-rendered pages |
| Web server | Apache HTTP Server or PHP built-in development server |
| Database | MySQL or MariaDB |
| Data access | PHP `mysqli` |
| Frontend | HTML, CSS, JavaScript |
| PHP testing | PHPUnit 10/11 |
| Browser testing | Playwright Test |
| Load testing | k6 |
| Dynamic security testing | OWASP ZAP |
| CI | GitHub Actions |
| Containerization | None required by the core application |

## Architecture

The application is organized around HTTP compatibility adapters and domain
implementations. Apache rewrites existing public PHP URLs to small adapters in
`public/`. Each adapter loads `app/bootstrap.php` and includes an implementation
from `app/Http/`.

Shared helpers remain in `includes/`, while database schemas and migrations are
stored in `sql/`. Operational scripts are kept in `scripts/`, and private local
imports, uploads, logs, and backups are outside the public source areas.

```mermaid
flowchart TD
    Browser[Browser] --> Apache[Apache rewrite or PHP server]
    Apache --> Public[public PHP adapters]
    Public --> Bootstrap[app/bootstrap.php]
    Bootstrap --> Handlers[app/Http implementations]
    Handlers --> Shared[includes helpers]
    Shared --> DB[(MySQL or MariaDB)]
    Handlers --> Private[protected uploads and logs]
    Shared --> Env[.env configuration]
```

### Component responsibilities

| Path | Responsibility |
|---|---|
| `public/` | Backward-compatible HTTP entry adapters |
| `app/Http/Shared/` | Authentication, sessions, authorization, and shared routes |
| `app/Http/Intranet/` | Dashboard and intranet administration |
| `app/Http/RecursosHumanos/` | Demonstration human resources workflows |
| `app/Http/Legado/` | Legacy implementations retained for compatibility |
| `includes/` | Environment loading, database access, authorization, and helpers |
| `shared/theme/` | Shared theme CSS |
| `scripts/` | Setup, migrations, imports, synchronization, and maintenance |
| `sql/` | Schemas, seeds, and migrations |
| `tests/Unit/` | PHPUnit unit and characterization tests |
| `tests/e2e/` | Playwright browser tests |
| `qa/` | k6 and OWASP ZAP configuration |
| `docs/` | Project documentation |

Apache restrictions deny direct HTTP access to `app/`, `backups/`, `data/`,
`logs/`, `scripts/`, `sql/`, `tests/`, `uploads/`, and `vendor/`. The public
entry-point layer should remain the only HTTP-facing application area.

## Public routes

| Route | Purpose |
|---|---|
| `intranet_login.php`, `logout.php` | Login and logout |
| `index.php` | Dashboard and system catalog |
| `admin_users.php` | User administration |
| `permissoes.php` | Permissions and role configuration |
| `modulo_rh.php` | Human resources request menu |
| `consultar_solicitacoes_rh.php` | Request lookup |
| `aprovar_solicitacoes_rh.php` | Request approvals |
| `aprovar_horas_extras.php` | Overtime approvals |
| `aprovar_troca_turno.php` | Shift-change approvals |
| `relatorios_historico.php` | Historical reports |
| `dashboard_attachment.php` | Authenticated attachment delivery |
| `theme_preferences.php` | Theme preference updates |
| `*_api.php` | Dashboard and indicator data endpoints |

Route names are preserved for compatibility. Before changing a route, inspect
its adapter in `public/` and implementation in `app/Http/`.

## Database

MySQL/MariaDB is the source of truth for users, authentication, departments,
roles, permissions, dashboard settings, themes, human resources requests,
approval stages, and demonstrations.

Database configuration is loaded from environment variables and a local `.env`
file. The setup script recreates demonstration tables and may delete data
configured in the selected database. Use only a disposable local database until
the operation has been reviewed and explicitly approved.

The SQL directory includes:

- Base tables and seeds.
- Permission and role schemas.
- Department and approval migrations.
- Human resources request tables.
- Theme preference storage.
- Data cleanup and migration utilities.

See [sql/](sql/) for the authoritative schema and migration inventory.

## Configuration

Copy `.env.example` to `.env` for local development. `.env` is ignored by Git
and must not be committed.

| Variable | Purpose | Sensitive |
|---|---|---|
| `APP_ENV` | Environment label such as `local` or `testing` | No |
| `APP_BASE_URL` | Optional application base URL | No |
| `DB_HOST` | Database host | No |
| `DB_USER` | Database login | Yes in production |
| `DB_PASS` | Database password | Yes |
| `DB_NAME` | Database name | No |
| `DB_PORT` | Database port | No |
| `PORTFOLIO_ADMIN_LOGIN` | Initial local administrator login | Yes in production |
| `PORTFOLIO_ADMIN_PASSWORD` | Initial local administrator password | Yes |
| `EMPLOYEE_SOURCE_MODE` | `demo` or `files` employee source mode | No |
| `PRIMARY_STAFF_CSV_PATH` | Primary local employee CSV | No |
| `PRIMARY_TERMINATED_STAFF_CSV_PATH` | Terminated employee CSV | No |
| `SECONDARY_STAFF_DIRECTORY` | Secondary employee file directory | No |
| `SECONDARY_STAFF_CSV_PATH` | Secondary employee CSV | No |
| `QA_BASE_URL` | Playwright QA environment URL | No |
| `QA_USER` | QA account login | Yes |
| `QA_PASSWORD` | QA account password | Yes |
| `QA_ADMIN` | Whether the QA account is an administrator | No |
| `K6_BASE_URL` | k6 target URL | No |
| `ZAP_TARGET_URL` | OWASP ZAP target URL | No |

GitHub Actions also reads QA secrets from the `qa` environment:

- `QA_BASE_URL`
- `QA_USER`
- `QA_PASSWORD`
- `QA_ADMIN`
- `K6_BASE_URL`
- `ZAP_TARGET_URL`

No secret values belong in `.env.example`, source code, issues, logs, reports,
or commits.

## Installation

### Prerequisites

- PHP 8.2 or newer
- PHP `mysqli` and `mbstring` extensions
- Apache or the PHP built-in development server
- MySQL or MariaDB
- Composer
- Node.js 20 for browser tests
- k6 and ZAP only for optional QA workflows

### Local setup

```powershell
composer install
npm ci
Copy-Item .env.example .env
```

Configure only the disposable local database and explicit local QA credentials
in `.env`. In a portfolio environment, keep the server bound to localhost and
create a strong local administrator password.

Initialize the demonstration database:

```powershell
C:\xampp\php\php.exe scripts\setup_local.php
```

Back up any database that contains data that must be preserved before running
setup or migration scripts.

Start the local server:

```powershell
scripts\start_local.bat
```

Open the application at `http://127.0.0.1:8080/`.

## Tests

### PHPUnit

```powershell
composer install
vendor\bin\phpunit --configuration phpunit.xml.dist
```

The unit suite checks authorization, dashboard behavior, system access,
employee source handling, request protocols, theme preferences, PHP syntax,
and route targets.

### Playwright

```powershell
npm ci
npx playwright install chromium

$env:QA_BASE_URL = "http://localhost/intranet"
$env:QA_USER = "<qa-user>"
$env:QA_PASSWORD = "<qa-password>"
$env:QA_ADMIN = "false"
npm run test:e2e
```

Use an isolated QA account and database. Playwright credentials must not be
checked into source control.

Open the interactive runner with:

```powershell
npm run test:e2e:ui
```

### k6

```powershell
$env:K6_BASE_URL = "http://localhost/intranet"
k6 run qa/k6/dashboard-smoke.js
```

### OWASP ZAP

Run baseline scanning only against an environment that the operator is
authorized to test:

```powershell
zap-baseline.py -t <authorized-target-url> -c qa/zap/baseline.conf
```

## CI/CD

GitHub Actions runs on pull requests and pushes to `main` or `master`:

- PHPUnit with PHP 8.2 and `mysqli`/`mbstring`.
- Playwright in the `qa` environment when QA secrets are configured.
- k6 when `K6_BASE_URL` is configured.
- OWASP ZAP baseline when `ZAP_TARGET_URL` is configured.

Playwright reports are uploaded as workflow artifacts when the browser job runs.
ZAP is currently informational and does not fail CI when findings are reported.

## Security

- Keep database credentials and QA credentials in environment variables.
- Use cookie-based sessions with `HttpOnly`, `SameSite=Lax`, and secure cookies
  when HTTPS is available.
- Use CSRF tokens for state-changing operations.
- Store passwords using PHP password hashing APIs.
- Do not use CPF or registration numbers as strong authentication credentials.
- Restrict the dashboard health checker to approved hosts and ports.
- Do not treat a hidden system card as backend authorization.
- Serve attachments and private files only through authenticated routes.
- Protect logs, backups, uploads, and local imports with filesystem and Apache
  restrictions.
- Never place personal data or credentials in test fixtures, commits, reports,
  or issues.
- Run mutating scripts only against explicitly identified disposable or
  authorized environments.

## Operations

### Employee data

By default, employee validation uses fictional demonstration records and does
not read external files or automatically alter accounts. To use local files,
set `EMPLOYEE_SOURCE_MODE=files` and configure the source paths in `.env`.

Detected records create pending work or updates; administrative approval remains
required before applying changes.

### Database migrations

Use `scripts/apply_migrations.php` only after reviewing the migration list and
backing up the target database. It does not create all schemas automatically
and is not a substitute for the base setup process.

Before deployment:

1. Confirm that all required SQL migrations are applied.
2. Verify backup and restore procedures.
3. Confirm environment variables and secrets.
4. Use disposable or isolated test accounts.
5. Validate public routes and protected directories.
6. Review logs and remove generated artifacts.

## Troubleshooting

| Symptom | Check |
|---|---|
| Database connection failure | `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`, and `DB_PORT` |
| Login failure | Active user record, configured login/matricula/alias, password hash |
| Playwright authentication failure | `QA_BASE_URL`, `QA_USER`, `QA_PASSWORD`, and the QA environment |
| Playwright cannot open the page | Apache/PHP server availability and `baseURL` configuration |
| PHP extension error | Install `mysqli` and `mbstring` |
| Direct internal folder URL works unexpectedly | Apache rewrite/module configuration and directory restrictions |
| Dashboard card is visible but target fails | Backend authorization and target service availability |

## Project status and limitations

- The PHP code includes both extracted implementations and legacy
  monolithic pages.
- Human resources behavior is part of a demonstration or portfolio workflow
  and should not be treated as a production compliance system.
- The repository does not include a complete production deployment,
  certificate setup, or external identity provider.
- Dashboard destinations may be demonstration cards rather than live systems.
- CSP is currently report-only.
- Automated tests cover important helpers and browser paths, but do not
  constitute a complete production regression suite.

## Documentation

- [Architecture](docs/arquitetura.md)
- [Project map](docs/mapa-do-projeto.md)
- [Portfolio edition report](docs/PORTFOLIO_EDITION_REPORT.md)
- [SQL schemas and migrations](sql/)

## Contributing

1. Create a focused branch.
2. Keep route adapters backward-compatible.
3. Add or update PHPUnit tests for PHP behavior.
4. Add Playwright coverage for critical browser journeys.
5. Do not commit secrets or personal data.
6. Run relevant unit, syntax, browser, and security checks.
7. Submit a pull request describing behavior and validation.
