# Ticketforge

**A Jira-style issue tracker built on WordPress and modern PHP, packaged and shipped like a production app.**

Ticketforge provides projects, tickets with keys like `WEB-42`, an enforced workflow, a drag-and-drop Kanban board, comments, watchers, email notifications, signed webhooks and a REST API. WordPress runs underneath, but the codebase is built the way a professional team builds an app. It has:

- strict types and static analysis;
- unit, integration and browser tests;
- reproducible Docker images;
- a CI/CD pipeline that deploys to a server and rolls back on its own when a release is unhealthy.

It is also a course. [GUIDE.md](GUIDE.md) rebuilds the project in 14 stages, and each stage is a git tag you can check out, diff and run.

![Kanban board](docs/images/board.png)

| Landing page | Ticket page |
|---|---|
| ![Landing page](docs/images/landing.png) | ![Ticket page](docs/images/ticket.png) |

---

## Features

**For the team**
- **Projects and tickets.** Each project has a key (`WEB`, `API`). Tickets are numbered per project, and the numbering stays correct when two people create tickets at the same moment.
- **Fields**: type (bug, task, story, epic), priority, assignee, reporter, story points, due date, parent epic and labels.
- **Workflow**: To Do → In Progress → In Review → Done. Illegal moves are refused everywhere: on the board, in the API and in WP-CLI.
- **Kanban board** with drag and drop. A "Move to" menu does the same job from the keyboard, and plain forms keep it working without JavaScript.
- **Ticket list** with filters, search, sorting and pagination. The filters live in the URL, so a filtered list can be bookmarked.
- **Activity timeline**: every change is recorded, with comments shown in line.
- **Watchers.** The reporter, assignee and commenters start watching a ticket automatically; anyone can watch or unwatch.
- **Email notifications** (sent as background jobs) and a daily digest of overdue and soon-due tickets.
- **Roles**: Project Manager, Developer and Reporter, with per-ticket permissions. For example, an assignee can always move their own ticket.

**For integrators**
- **REST API** at `/wp-json/ticketforge/v1`, with JSON schemas, validation, pagination headers and precise error codes (400, 404, 409, 422, 429).
- **Outgoing webhooks** signed with HMAC-SHA256, retried with exponential backoff, and respecting `Retry-After`.
- **WP-CLI**: `wp ticketforge migrate | seed | stats | project … | ticket …`.

**For operators**
- **Docker images** built once and promoted from staging to production. The PHP process runs as non-root and cannot write to the code.
- **Zero-click deploys.** Merging to `main` deploys to staging; tagging `v1.2.3` deploys to production after approval.
- **Automatic rollback** if the health check fails after a deploy. Database backups are taken before every release.
- **Health endpoint** (`/wp-json/ticketforge/v1/health`) checking the database, schema and object cache.
- **Redis** object cache, with invalidation done the right way.

## Architecture

```mermaid
flowchart LR
    browser([Browser]) -->|HTTPS| web
    api([Scripts / integrations]) -->|REST + Application Passwords| web

    subgraph server [Docker host]
        web[Caddy<br/>TLS, static files]
        app[PHP-FPM<br/>WordPress + Ticketforge]
        cron[cron container<br/>WP-Cron + Action Scheduler]
        db[(MariaDB)]
        redis[(Redis<br/>object cache)]
        web -->|FastCGI| app
        app --> db
        app --> redis
        cron --> db
        cron --> redis
    end

    cron -->|SMTP| mail([Email provider])
    cron -->|signed POST| hooks([Webhook receivers])
```

Inside the plugin, the code is split into layers, and each layer only talks to the one below it:

```
 Delivery         wp-admin screens · REST controllers · blocks & forms · WP-CLI
                                  │  (thin: parse input, check permissions, format output)
 Services         TicketService · CommentService · WatchService      ← business rules, events
                                  │
 Domain           Ticket · Status · Workflow · TicketKey · ...        ← pure PHP, unit-tested
                                  │
 Persistence      Repositories over custom tables + wp_posts           ← all SQL lives here
```

Side effects such as email, webhooks and cache invalidation hang off action hooks that the services fire (`ticketforge/ticket/transitioned` and others). They run as background jobs, so a slow email server never slows down a click.

**Data model.** Titles, descriptions, comments and revisions use WordPress's own tables (`wp_posts`, `wp_comments`). The structured fields live in a custom `wp_tf_tickets` table, because boards and filters need indexed columns, not `meta_query` joins. GUIDE.md, step 4, explains the trade-off.

## Tech stack

| Area | Choice |
|---|---|
| Runtime | PHP 8.4 (8.3 supported), WordPress 7.1, MariaDB 11.8, Redis 8, Caddy 2 |
| Project layout | Composer-managed WordPress in a Bedrock-style structure, with config from environment variables |
| Front end | Block theme (`theme.json`), dynamic blocks, Interactivity API, `@wordpress/scripts` |
| Background jobs | Action Scheduler, run by a dedicated cron container |
| Quality | PHPCS + WordPress Coding Standards, PHPStan level 8, PHPUnit (unit and integration), ESLint and Stylelint, Playwright |
| Delivery | Docker multi-stage builds, GitHub Actions, GHCR, SSH deploys with health checks and rollback, Dependabot |

## Quick start

You need **Docker** (with Compose v2) and **make**. PHP, Composer and Node all run in containers.

```bash
git clone <this repo> ticketforge && cd ticketforge
make install        # .env with fresh salts, images, dependencies, blocks, WordPress, demo data
```

| What | Where |
|---|---|
| The app | http://localhost:8080 |
| wp-admin | http://localhost:8080/wp/wp-admin (`admin` / `admin`) |
| Mailpit (every email the app sends) | http://localhost:8025 |
| Health | http://localhost:8080/wp-json/ticketforge/v1/health |

**Demo accounts** (password `password`):

| User | Role | Can… |
|---|---|---|
| `alex` | Project Manager | everything, including projects and settings |
| `sam`, `priya` | Developer | work on any ticket and move it through the workflow |
| `jordan` | Reporter | create tickets, edit their own, comment; move only tickets assigned to them |

Run `make help` to see every command. The everyday ones:

```bash
make up / make down     # start / stop the stack
make wp ARGS="ticketforge stats"
make assets-watch       # rebuild blocks as you edit them
make check              # everything CI checks: lint, PHPStan, unit + integration tests, JS lint
make e2e                # browser tests (Playwright, in a container)
make jobs               # run queued background jobs now
make up-tools           # also start a webhook echo server (http://webhook-echo:8080/)
```

## REST API in two minutes

Create an Application Password in wp-admin (Users → Profile → Application Passwords). Then:

```bash
AUTH="alex:xxxx xxxx xxxx xxxx xxxx xxxx"
API=http://localhost:8080/wp-json/ticketforge/v1

# My open tickets, highest priority first
curl -s -u "$AUTH" "$API/tickets?assignee=me&open=true&orderby=priority" | jq '.[] | {key, title, status}'

# Create one
curl -s -u "$AUTH" -X POST "$API/tickets" -H 'Content-Type: application/json' \
  -d '{"project":"WEB","title":"Checkout fails on Safari","type":"bug","priority":"high"}'

# Move it (a move the workflow forbids answers 422 tf_invalid_transition)
curl -s -u "$AUTH" -X POST "$API/tickets/WEB-13/transition" -H 'Content-Type: application/json' \
  -d '{"status":"in_progress"}'

# Comment, watch, read the history, see a whole board
curl -s -u "$AUTH" -X POST "$API/tickets/WEB-13/comments" -H 'Content-Type: application/json' -d '{"content":"On it"}'
curl -s -u "$AUTH" -X POST "$API/tickets/WEB-13/watch"
curl -s -u "$AUTH" "$API/tickets/WEB-13/activity"
curl -s -u "$AUTH" "$API/projects/WEB/board"
```

| Endpoint | Methods |
|---|---|
| `/tickets` | `GET` (filters: `project`, `status`, `type`, `priority`, `assignee`, `label`, `search`, `open`, `orderby`, `order`, `page`, `per_page`), `POST` |
| `/tickets/{key}` | `GET`, `PATCH`, `DELETE` |
| `/tickets/{key}/transition` | `POST` |
| `/tickets/{key}/comments` | `GET`, `POST` |
| `/tickets/{key}/activity` | `GET` |
| `/tickets/{key}/watch` | `POST`, `DELETE` |
| `/projects`, `/projects/{key}`, `/projects/{key}/board` | `GET` |
| `/health` | `GET` (public) |

Every route publishes its JSON schema: send an `OPTIONS` request to it to read it.

**Webhooks.** Set the URL and secret under Settings → Ticketforge. Each delivery carries these headers:
- `X-Ticketforge-Event`: for example `ticket.transitioned`;
- `X-Ticketforge-Delivery`: a unique ID, so receivers can drop duplicates;
- `X-Ticketforge-Timestamp`;
- `X-Ticketforge-Signature`: `sha256=` + HMAC-SHA256(secret, `timestamp + "." + body`).

To verify a delivery, recompute the signature with a constant-time comparison, and reject timestamps older than a few minutes.

## Testing and quality

| Check | Tool | Command | Runs in CI |
|---|---|---|---|
| Coding standards | PHPCS + WPCS | `make lint` | PHP 8.3 and 8.4 |
| Static analysis | PHPStan level 8 (with WordPress stubs) | `make analyse` | ✓ |
| Unit tests (no WordPress) | PHPUnit | `make test` | ✓ |
| Integration tests (real WordPress + MariaDB) | PHPUnit + wp-phpunit | `make test-integration` | ✓ |
| JS and CSS lint, block build | `@wordpress/scripts` | `make lint-js`, `make assets` | ✓ |
| Browser tests | Playwright | `make e2e` | ✓ (full Docker stack) |
| Dependency audit | `composer audit` | | ✓ |
| Image build, smoke test, CVE scan | Buildx, Trivy | `make build-prod` | ✓ |

Run `make check` before pushing; it runs the same checks as CI.

## CI/CD

```mermaid
flowchart LR
    pr[Pull request] --> ci[CI: lint · PHPStan · tests · e2e · image build]
    main[Push to main] --> ci2[CI] --> build[Build & push images<br/>ghcr.io/…:sha-1a2b3c4] --> staging[Deploy to staging]
    tag[Tag v1.2.3] --> ci3[CI] --> build2[Build & push images] --> approve{{Approval}} --> prod[Deploy to production]
    manual[Run workflow manually<br/>with an old tag] --> rollback[Redeploy that tag]
```

A deploy runs `deploy/scripts/deploy.sh` on the server over SSH. The script:

1. backs up the database;
2. pulls the release images;
3. starts them and waits for the container health checks;
4. activates plugins and runs migrations;
5. checks `/health` through the real web server.

If the health check fails, the script starts the previous release again and the deploy job fails.

The deploy jobs stay **skipped until you configure a server**. GUIDE.md, step 14, walks through it: a VPS with Docker, a `deploy` user, an SSH key, the `STAGING_HOST` / `PRODUCTION_HOST` repository variables, and the GitHub Environments with secrets and required reviewers.

## Project layout

```
.github/            CI and deploy workflows, Dependabot, PR template
bin/                install, .env generation, e2e setup scripts
config/             WordPress configuration (application.php + per-environment overrides)
deploy/             production compose file, env template, deploy/backup/restore scripts
docker/             PHP, Caddy and cron container configuration
docs/images/        screenshots
tests/              Unit/, Integration/, e2e/ (Playwright), Support/
web/                the web root
  wp/               WordPress core (installed by Composer, not committed)
  app/              wp-content: mu-plugins/, plugins/, themes/, uploads/
    plugins/ticketforge/       the plugin: src/ (PSR-4), blocks/, templates/, assets/
    themes/ticketforge-theme/  the block theme
Dockerfile          dev, app (production PHP-FPM) and web (Caddy) images
compose.yaml        local development stack
Makefile            every command you need (`make help`)
```

## Learn it: GUIDE.md

[GUIDE.md](GUIDE.md) builds Ticketforge from an empty folder in 14 stages. Each stage has a matching git tag:

`step-01-scaffold` → `step-02-quality` → `step-03-plugin-core` → `step-04-data-model` → `step-05-cli` → `step-06-security` → `step-07-admin` → `step-08-rest` → `step-09-theme` → `step-10-blocks` → `step-11-async` → `step-12-e2e` → `step-13-production` → `step-14-cd`

```bash
git diff step-03-plugin-core step-04-data-model --stat   # what a stage added
git switch --detach step-04-data-model                    # run the project as it was then
```

## License

MIT
