# Building Ticketforge: a step-by-step guide

This guide teaches WordPress and modern PHP by building a production-grade app, a Jira-style issue tracker, from an empty folder to a server with continuous deployment.

It is written for developers who know some programming (any language) and want to learn **how WordPress actually works** and **how to run it like a professional application**. It doesn't use a page builder or ask you to install a plugin and call it done.

The project is built in **14 stages**. Each stage is a git tag in this repository, so you always have a working reference:

| # | Tag | You build | You learn |
|---|---|---|---|
| 1 | `step-01-scaffold` | Composer-managed WordPress, Docker dev stack | How WordPress boots, config from the environment, containers |
| 2 | `step-02-quality` | Coding standards, static analysis, tests, first CI | PHPCS/WPCS, PHPStan, PHPUnit, GitHub Actions |
| 3 | `step-03-plugin-core` | Plugin skeleton and pure-PHP domain | Hooks, plugin lifecycle, enums, readonly classes, value objects |
| 4 | `step-04-data-model` | Post type, custom tables, repositories, services | Posts vs meta vs custom tables, `$wpdb`, migrations, transactions |
| 5 | `step-05-cli` | `wp ticketforge …` commands | WP-CLI, seeding, scripting a site |
| 6 | `step-06-security` | Roles, capabilities, rate limiting | `map_meta_cap`, nonces, sanitize/escape |
| 7 | `step-07-admin` | wp-admin back office | Meta boxes, list tables, Settings API, term meta |
| 8 | `step-08-rest` | REST API | Controllers, schemas, validation, auth, error design |
| 9 | `step-09-theme` | Block theme, `WEB-42` URLs, login gate | `theme.json`, templates, patterns, rewrite rules |
| 10 | `step-10-blocks` | Dynamic blocks, Kanban board | `block.json`, `render.php`, Interactivity API, forms |
| 11 | `step-11-async` | Jobs, emails, webhooks, cache | Action Scheduler, cron, HMAC signing, object cache |
| 12 | `step-12-e2e` | Browser tests | Playwright, test isolation, flakiness |
| 13 | `step-13-production` | Production images | Multi-stage Docker builds, OPcache, hardening |
| 14 | `step-14-cd` | Deploy pipeline | GHCR, environments, SSH deploys, rollback, backups |

---

## Contents

- [How to use this guide](#how-to-use-this-guide)
- [WordPress in ten minutes](#wordpress-in-ten-minutes)
- [Step 1: Scaffold](#step-1-scaffold)
- [Step 2: Quality tooling and the first CI](#step-2-quality-tooling-and-the-first-ci)
- [Step 3: Plugin core and the domain model](#step-3-plugin-core-and-the-domain-model)
- [Step 4: Data model](#step-4-data-model)
- [Step 5: WP-CLI commands](#step-5-wp-cli-commands)
- [Step 6: Security](#step-6-security)
- [Step 7: The wp-admin back office](#step-7-the-wp-admin-back-office)
- [Step 8: REST API](#step-8-rest-api)
- [Step 9: Block theme, URLs and the login gate](#step-9-block-theme-urls-and-the-login-gate)
- [Step 10: Dynamic blocks and the Kanban board](#step-10-dynamic-blocks-and-the-kanban-board)
- [Step 11: Background jobs, notifications, webhooks, caching](#step-11-background-jobs-notifications-webhooks-caching)
- [Step 12: End-to-end tests](#step-12-end-to-end-tests)
- [Step 13: Production images](#step-13-production-images)
- [Step 14: Continuous deployment](#step-14-continuous-deployment)
- [Operating Ticketforge](#operating-ticketforge)
- [Appendix A: Hosting on WordPress.com instead](#appendix-a-hosting-on-wordpresscom-instead)
- [Appendix B: Troubleshooting](#appendix-b-troubleshooting)
- [Appendix C: Where to go next](#appendix-c-where-to-go-next)

---

## How to use this guide

**You need:** Docker with Compose v2, `make`, `git`, and an editor. You do **not** need PHP, Composer or Node on your machine: everything runs in containers, the same way it runs in CI and in production.

There are two ways to follow along.

**1. Build it yourself and compare** (recommended). Create an empty folder and build each stage from the instructions. When you get stuck or finish a stage, compare with the reference:

```bash
# In a clone of this repository:
git worktree add ../tf-reference step-04-data-model   # the reference at that stage, in another folder
git diff step-03-plugin-core step-04-data-model --stat  # which files the stage touched
git diff step-03-plugin-core step-04-data-model -- web/app/plugins/ticketforge/src/Database
```

**2. Read and run.** Check out a tag and run it:

```bash
git switch --detach step-08-rest
make install          # or `make up` if you already installed once
```

The tags build on each other. If you switch to an earlier tag after running a later one, run `make reset && make install` for a clean database.

Every stage ends with **Verify** (commands that prove the stage works) and **Go deeper** (optional exercises). The **Gotchas** boxes describe real problems hit while building this project. They are the most valuable part of the guide, because they are what documentation leaves out.

> **Reading the code.** The source is heavily commented on purpose. Comments explain *why* a choice was made. When this guide shows an excerpt, open the full file next to it.

---

## WordPress in ten minutes

If you have never looked inside WordPress, read this first. Everything else builds on it.

**A request, start to finish.** Every page view, admin screen and API call runs the same bootstrap:

```
index.php → wp-blog-header.php → wp-load.php → wp-config.php   (your configuration)
   → wp-settings.php
        loads core, then must-use plugins (mu-plugins/), then active plugins,
        then the active theme's functions.php
        fires: muplugins_loaded → plugins_loaded → setup_theme → after_setup_theme → init → wp_loaded
   → wp()            parses the URL into query variables, runs the main WP_Query
   → template loader  picks a template (block theme: templates/*.html) and renders it
```

There is no long-running application process. PHP starts fresh for every request, loads everything, answers, and forgets. That is why caching (OPcache for code, the object cache for data) matters so much.

**Hooks are the whole extension model.** WordPress calls `do_action( 'init' )` and `apply_filters( 'the_title', $title )` at thousands of points. Plugins register callbacks:

```php
add_action( 'init', 'register_my_stuff' );            // "when X happens, also do this"
add_filter( 'the_title', fn ( $t ) => strtoupper( $t ) );  // "change this value on its way through"
```

Actions *do* something; filters *return* a modified value. You will write hundreds of these. Ticketforge also *fires* its own hooks (`ticketforge/ticket/transitioned`) so other code can react without touching it.

**Content lives in a few generic tables.** `wp_posts` holds every kind of content (posts, pages, menu items, and our tickets), told apart by `post_type`. `wp_postmeta` is a key/value side table. `wp_terms` plus `wp_term_taxonomy` plus `wp_term_relationships` hold categories, tags and custom taxonomies (our projects and labels). `wp_users`, `wp_comments` and `wp_options` round it out. Step 4 explains when to use these and when to add your own tables.

**Plugins vs themes.** A *plugin* adds behaviour (Ticketforge's data, rules, API and blocks). A *theme* decides how things look. Keep business logic out of themes: switching the theme must not lose features. This project has one of each, plus a small *must-use plugin* for site-wide configuration that should never be deactivated.

**Users and capabilities.** Permissions are capabilities (`edit_posts`, `manage_options`), grouped into roles. Code asks `current_user_can( 'edit_post', 42 )`, never "is this user an admin?". Step 6 goes deep on this.

---

## Step 1: Scaffold

> Tag `step-01-scaffold` · **Goal:** WordPress installed by Composer, configured from environment variables, running in Docker with one command.

### Concepts

**Why not download WordPress and unzip it?** Because then WordPress core, plugins and your code live mixed together, updates happen by clicking buttons in production, and nothing is reproducible. Professional WordPress projects treat WordPress as a **dependency**:

- **Composer** installs WordPress core (`roots/wordpress`) and plugins (from [wpackagist.org](https://wpackagist.org), a Composer mirror of the plugin directory), pinned in `composer.lock`.
- The layout follows [Bedrock](https://roots.io/bedrock/): core goes in `web/wp/` (never edited, not committed), your content in `web/app/` (WordPress's `wp-content`, renamed), and configuration in `config/`, **outside the web root**.
- **Configuration comes from the environment** (a `.env` file locally, real environment variables in production), following the [twelve-factor app](https://12factor.net/config). The same code runs everywhere; only the environment differs.

**Why Docker?** PHP version, extensions, database version: all pinned and identical for every developer, CI and production. "Works on my machine" stops being a thing.

### Build it

1. **`composer.json`.** Require `roots/wordpress`, `roots/wp-config` (a tiny `Config::define()` helper), `vlucas/phpdotenv` and `oscarotero/env` (to read `.env`), and `composer/installers` (to put plugins and themes in the right folders). Add the wpackagist repository and the `installer-paths`:

   ```json
   "extra": {
     "installer-paths": {
       "web/app/mu-plugins/{$name}/": ["type:wordpress-muplugin"],
       "web/app/plugins/{$name}/":    ["type:wordpress-plugin"],
       "web/app/themes/{$name}/":     ["type:wordpress-theme"]
     },
     "wordpress-install-dir": "web/wp"
   }
   ```

2. **`web/index.php`** loads `web/wp/wp-blog-header.php`. **`web/wp-config.php`** just requires `vendor/autoload.php` and `config/application.php`, then `wp-settings.php`. WordPress finds `wp-config.php` one level above its core folder: that's why it sits in `web/` and core in `web/wp/`.

3. **`config/application.php`** is the real configuration. It loads `.env` if present, then defines everything from environment variables with production-safe defaults:

   ```php
   Config::define( 'WP_ENV', env( 'WP_ENV' ) ?? 'production' );
   Config::define( 'WP_HOME', env( 'WP_HOME' ) );
   Config::define( 'DB_NAME', env( 'DB_NAME' ) );
   // ...
   Config::define( 'DISALLOW_FILE_EDIT', true );  // no code editor in wp-admin
   Config::define( 'DISALLOW_FILE_MODS', true );  // no installing plugins from wp-admin
   ```

   Then it includes `config/environments/{WP_ENV}.php` for overrides. `development.php` turns on debugging; `production.php` is empty because the defaults *are* production. **Secure by default, relaxed on purpose** is a pattern you'll see again.

4. **`.env.example`** documents every variable. `bin/make-env.sh` copies it to `.env` and replaces the `'generateme'` salts with random values. `.env` is git-ignored.

5. **`Dockerfile`** (target `dev`): `php:8.4-fpm-alpine`, extensions via `install-php-extensions` (mysqli, intl, gd, opcache, redis, zip…), WP-CLI pinned and checksum-verified, Composer and Xdebug. The `www-data` user gets **your** UID/GID, so files created in the container belong to you.

6. **`compose.yaml`** defines five services:
   - `app`: PHP-FPM, with your folder bind-mounted;
   - `web`: Caddy, on http://localhost:8080;
   - `db`: MariaDB, data kept in a named volume;
   - `redis`;
   - `mailpit`: catches every email, viewable at http://localhost:8025.

   Health checks plus `depends_on: condition: service_healthy` start things in the right order.

7. **`docker/caddy/Caddyfile`**: serve static files, send PHP to `app:9000` over FastCGI, set security headers, and block things that must never be served (`xmlrpc.php`, PHP inside uploads, dotfiles).

8. **`wp-cli.yml`** contains `path: web/wp`, so `wp` commands find core.

9. **`Makefile`** gives everything a short name, and **`bin/install.sh`** installs WordPress with WP-CLI, sets permalinks and activates things. `make install` = `make up` + `composer install` + `bin/install.sh`.

### Verify

```bash
make install
curl -I http://localhost:8080            # 200, with X-Content-Type-Options etc.
make wp ARGS="core version"              # 7.1.x
make wp ARGS="config get WP_ENV"         # development
```

Open http://localhost:8080/wp/wp-admin and log in with `admin` / `admin`.

> **Gotcha: SELinux.** On Fedora or RHEL with SELinux enforcing *in Docker*, bind mounts need a `:z` suffix (`./:/var/www/html:z`) or the container can't read them. This project's host doesn't need it; yours might.

### Go deeper
- Read `web/wp/wp-settings.php` top to bottom. It's the real "main()" of WordPress.
- Change `HTTP_PORT` in `.env`, run `make restart`, and update `WP_HOME`. What breaks if you forget `WP_HOME`?

---

## Step 2: Quality tooling and the first CI

> Tag `step-02-quality` · **Goal:** every change is checked automatically, before you write real code.

### Concepts

Setting up the tooling *before* the code is deliberate: adding static analysis to 10,000 existing lines is painful, while adding it to zero lines is free.

- **PHPCS + WordPress Coding Standards (WPCS)** check style *and* security patterns. For example, they flag unescaped output, missing nonce checks and unprepared SQL.
- **PHPStan** reads code without running it and finds type errors, impossible conditions and calls to methods that don't exist. `szepeviktor/phpstan-wordpress` teaches it WordPress's functions. We run **level 8**: strict about `null`.
- **PHPUnit** runs two suites:
  - **unit** tests: pure PHP, no WordPress, milliseconds;
  - **integration** tests: real WordPress and a real database (step 4).
- **GitHub Actions** runs all of it on every pull request.

### Build it

- `phpcs.xml.dist`: ruleset `WordPress`, our prefixes (`ticketforge`, `Ticketforge`), text domains, PHP version, and exclusions (core, vendor, build output).
- `phpstan.neon.dist`: `level: 8`, the paths to analyse, `phpVersion` min/max (8.3–8.4).
- `phpunit.xml.dist` plus `tests/bootstrap-unit.php`, with a trivial `ToolchainTest` proving the pipeline runs.
- `web/app/mu-plugins/ticketforge-site.php`: a must-use plugin for site-wide behaviour, such as SMTP to Mailpit, disabling XML-RPC, hiding the WordPress version and an environment badge in the admin bar.
- `.github/workflows/ci.yml`: a `php` job with a **matrix** over PHP 8.3 and 8.4. It runs `composer validate`, `composer install` (cached on `composer.lock`), `composer audit`, then lint, analyse and test.

The `Makefile` gets `lint`, `lint-fix`, `analyse`, `test` and `check`.

### Verify

```bash
make lint analyse test
```

Break something on purpose, for example `echo $_GET['x'];` in the mu-plugin, and watch PHPCS refuse it.

### Go deeper
- Run PHPStan at level 9 or 10 and look at what it finds.
- Add [`roave/security-advisories`](https://github.com/Roave/SecurityAdvisories) so Composer refuses to install known-vulnerable versions.

---

## Step 3: Plugin core and the domain model

> Tag `step-03-plugin-core` · **Goal:** a plugin that boots cleanly, and the core business rules written as plain, unit-tested PHP.

### Concepts

**The plugin entry file stays tiny.** WordPress reads the header comment of `ticketforge.php` to list the plugin, then `include`s the file on every request. Keep that file small and put the real code in autoloaded classes:

```php
namespace Ticketforge;

defined( 'ABSPATH' ) || exit;      // never run directly via its URL

const VERSION     = '0.1.0';
const PLUGIN_FILE = __FILE__;

register_activation_hook( __FILE__, [ Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Plugin::class, 'deactivate' ] );

// Boot once every plugin is loaded, so we can safely integrate with other plugins.
add_action( 'plugins_loaded', [ Plugin::instance(), 'boot' ] );
```

The classes are autoloaded by **Composer's PSR-4 autoloader** (`"Ticketforge\\": "web/app/plugins/ticketforge/src/"` in the root `composer.json`).

**One composition root.** `Plugin` builds every object the plugin needs (lazily, once) and asks each *module* to register its hooks:

```php
public function boot(): void {
    foreach ( $this->modules() as $module ) {   // each implements Contracts\Hookable
        $module->register_hooks();
    }
    do_action( 'ticketforge/booted', $this );
}
```

Classes receive their dependencies through the constructor (`new TicketService( $repo, $workflow, … )`), and nothing reaches for globals. That makes them testable and their dependencies visible. We don't use a dependency-injection framework: a small hand-written container (`Plugin::service()`) is enough, and you can read all of it.

**The domain is pure PHP.** The rules of the business (what statuses exist, which moves are allowed, what a ticket key looks like) don't need WordPress. Written as plain PHP 8 they are fast to test and impossible to break by accident from a template:

- **Backed enums**: `Status`, `Priority` and `TicketType`. They are type-safe in PHP and stored as strings in the database.
- **Value objects**: `TicketKey::parse( 'WEB-42' )` either returns a valid key or throws, so an invalid key can never travel through the system.
- **`Workflow`**: the allowed transitions.

```php
public const DEFAULT_TRANSITIONS = [
    'todo'        => [ 'in_progress' ],
    'in_progress' => [ 'todo', 'in_review' ],
    'in_review'   => [ 'in_progress', 'done' ],
    'done'        => [ 'todo' ],
];

public function assert_transition( Status $from, Status $to ): void {
    if ( ! $this->can_transition( $from, $to ) ) {
        throw new InvalidTransition( $from, $to );
    }
}
```

The domain also defines its own exceptions (`ValidationFailed`, `InvalidTransition`, later `NotFound` and `ConcurrentModification`). Each delivery layer (REST, forms, CLI) translates them in exactly one place.

### Build it

`ticketforge.php`, `src/Plugin.php`, `src/Contracts/Hookable.php`, `src/Domain/*`, `tests/Unit/Domain/*Test.php`. Add the plugin to `bin/install.sh` (`wp plugin activate ticketforge`).

### Verify

```bash
make test                                   # StatusTest, TicketKeyTest, WorkflowTest
make wp ARGS="plugin list --status=active"
```

### Go deeper
- Make the workflow configurable per project. `Workflow::from_array()` already accepts any map: where would you store it, and who may change it?

---

## Step 4: Data model

> Tag `step-04-data-model` · **Goal:** tickets stored efficiently and safely, behind repositories and a service layer, with integration tests against a real database.

### Concepts: posts, meta or custom tables?

This is the most important design decision in any WordPress app.

| Option | Good for | Bad for |
|---|---|---|
| `wp_posts` (a custom post type) | Title and body, revisions, comments, authorship, trash, search, the editor, wp-admin screens for free | Structured fields |
| `wp_postmeta` | A few extra values you rarely filter on | Filtering and sorting. Every value is a string in a key/value table, so "open bugs assigned to Sam, by priority" becomes 4 self-joins with no usable index |
| **Custom table** | Structured, indexed, typed columns: exactly what boards, filters and counts need | You write the SQL, the migrations and the cleanup yourself |

Ticketforge combines them:
- **`tf_ticket` post type**: title, description, reporter (post author), comments, revisions. It is registered with **its own capability type** (`edit_tf_tickets`…), so a Reporter can file tickets without being able to write blog posts.
- **`tf_project` and `tf_label` taxonomies**: projects with term meta (`key`, `lead`) and free-form labels.
- **`wp_tf_tickets`**: one row per ticket (`post_id` primary key), with `project_id`, `number`, `status`, `priority`, `type`, `assignee_id`, `points`, `due_date`, `parent_id`, `created_at` and `updated_at`. It has `UNIQUE (project_id, number)` and indexes shaped like the queries (`project_status`, `assignee_status`, `due_date`).
- **`wp_tf_sequences`**: per-project ticket numbers.
- **`wp_tf_activity`**: the audit log.

**Atomic numbering.** `SELECT MAX(number) + 1` breaks when two people create a ticket at the same moment: both read 41, both write 42. One atomic statement fixes it:

```sql
INSERT INTO wp_tf_sequences (project_id, last_number) VALUES (%d, LAST_INSERT_ID(1))
ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)
```

The row lock serialises concurrent callers, and `LAST_INSERT_ID(expr)` hands each connection its own new value.

**Migrations.** `register_activation_hook` is not a migration system. It doesn't run when code is deployed, only when someone clicks "Activate". Instead, a `Migrator` holds an ordered list of `Migration` classes and records the schema version in an option:
- it runs on `plugins_loaded` when the stored version is behind;
- it runs on every deploy (`wp ticketforge migrate`);
- it is protected by a MySQL `GET_LOCK()`, so two simultaneous requests can't both migrate.

`dbDelta()` (WordPress's schema differ) creates and alters the tables.

> **Rule:** never edit a migration that has run anywhere. Its version is recorded, so your edit would silently never apply. Add a new migration instead (step 11 adds `M002CreateWatchersTable`).

**SQL safety rules** (look for them in `TicketRepository`):
- every value goes through `$wpdb->prepare()` placeholders (`%d`, `%s`);
- table names use the `%i` identifier placeholder;
- things that can't be placeholders (an `ORDER BY` column, `ASC`/`DESC`) come from a **whitelist**.

**Layers.**
- `TicketRepository` is the only class that knows the SQL.
- `TicketService` holds the use cases: `create`, `update`, `transition`, `delete`. It validates input (`TicketDraft`, `TicketChanges`), wraps multi-table writes in a **transaction**, logs activity, and fires hooks *after* success.

**Optimistic concurrency.** Two people drag the same card at once. `compare_and_set_status()` runs `UPDATE … SET status = 'done' WHERE post_id = 42 AND status = 'in_review'`. If another request got there first, zero rows change and the service throws `ConcurrentModification`. The API turns that into a 409.

```php
$this->transaction->run( function () use ( $before, $to, $actor_id ): void {
    if ( ! $this->tickets->compare_and_set_status( $before->id, $before->status, $to ) ) {
        throw new ConcurrentModification();
    }
    $this->activity->log( $before->id, $actor_id, ActivityEntry::TRANSITIONED, 'status', $before->status->value, $to->value );
} );
do_action( 'ticketforge/ticket/transitioned', $after, $before->status, $to, $actor_id );
```

**Lifecycle.** `TicketLifecycle` listens to `deleted_post`, so deleting a ticket in wp-admin also removes its row and activity. Nothing is left orphaned.

### Integration tests

- `tests/bootstrap-integration.php` loads the official WordPress test library (`wp-phpunit/wp-phpunit`), with `tests/wp-tests-config.php` pointing at a **separate** database, `wordpress_test`.
- Each test runs inside a transaction that is rolled back, so tests can't see each other's data.
- `tests/Integration/TestCase.php` adds helpers (`make_project()`, `make_user()`, `make_ticket()`).
- CI gets an `integration` job with a MariaDB service container.

### Verify

```bash
make test-integration
make wp ARGS="db query 'SHOW TABLES LIKE \"wp_tf_%\"'"
```

### Go deeper
- Write a test that creates 50 tickets in parallel processes and asserts the numbers are 1–50 without gaps or duplicates.
- Read `wp_tf_tickets`' indexes and run `EXPLAIN` on the board query.

---

## Step 5: WP-CLI commands

> Tag `step-05-cli` · **Goal:** operate the app from the terminal: migrations on deploy, demo data, quick inspection.

### Concepts

WP-CLI loads WordPress without a web server and runs commands. Registering one is a class whose public methods are subcommands. Their **docblocks are the help text and the argument spec**:

```php
/**
 * Move a ticket to another status (the workflow is enforced).
 *
 * <key>
 * : Ticket key, e.g. WEB-42.
 *
 * <status>
 * : todo, in_progress, in_review or done.
 */
public function transition( array $args, array $assoc_args ): void { … }
```

Commands reuse the **same services** as the web UI, so `wp ticketforge ticket transition` obeys the workflow exactly as the board does. A CLI that writes SQL directly would be a second, inconsistent implementation.

### Build it

`src/Cli/` contains:
- `TicketforgeCommand`: `migrate`, `seed`, `stats`;
- `ProjectCommand`: `list`, `create`;
- `TicketCommand`: `list`, `get`, `create`, `transition`;
- `Seeder`: deterministic demo data from a seed number;
- `Users`: resolves an ID, login or email.

`CliModule` registers them only when `WP_CLI` is defined. `bin/install.sh` runs `migrate` and, on an empty site, `seed`.

### Verify

```bash
make wp ARGS="ticketforge stats"
make wp ARGS="ticketforge ticket list --project=WEB --status=in_progress"
make wp ARGS="ticketforge ticket transition WEB-1 done --user=alex"   # refused if not allowed
```

### Go deeper
- Add `--format=json|csv|table` to `stats` with `WP_CLI\Utils\format_items()`.
- Add `wp ticketforge ticket close-stale --older-than=90d --dry-run`.

---

## Step 6: Security

> Tag `step-06-security` · **Goal:** the right people can do the right things, and nobody else can do anything.

### Concepts

**Roles and capabilities.** We add three roles, with capabilities stacked on each other:

| Role | Adds |
|---|---|
| `tf_reporter` | `tf_view_tickets`; create, edit and publish **own** tickets |
| `tf_developer` | edit others' tickets, `tf_transition_tickets`, `tf_assign_tickets` |
| `tf_manager` | delete tickets, `manage_tf_projects`, `tf_manage_settings` |

Roles are stored in the database, so they are written by a **versioned installer** (`Roles::VERSION`). Bump the version and every site updates its roles on the next request.

**Meta capabilities.** "Can Jordan move WEB-42?" depends on the ticket: Jordan may move tickets *assigned to them*. WordPress models this with **meta capabilities**, which you map to primitive ones per object in the `map_meta_cap` filter:

```php
return match ( $cap ) {
    // Anyone with the primitive cap may move any ticket; assignees may always move their own.
    self::TRANSITION => ! user_can( $user_id, self::TRANSITION_ANY ) && $this->is_assignee( $user_id, $ticket_id )
        ? [ self::VIEW ]
        : [ self::TRANSITION_ANY ],
    self::ASSIGN     => [ self::ASSIGN_ANY ],
    self::COMMENT    => [ self::VIEW ],
};
```

Callers then ask the natural question, `current_user_can( 'tf_transition_ticket', $ticket_id )`, everywhere: REST, forms, CLI and templates.

**The three rules of input and output**, which you will apply in every later step:
1. **Verify intent.** Every state-changing form carries a **nonce** (`wp_nonce_field()` / `check_admin_referer()`). This stops another site from making your browser submit a form (CSRF). REST requests from the browser send `X-WP-Nonce`.
2. **Sanitize input** on the way in (`sanitize_text_field`, `absint`, a `wp_kses_*` function for HTML) and **validate** it against your rules.
3. **Escape output** at the last moment, for the context it lands in: `esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`. PHPCS enforces this.

**Rate limiting.** `RateLimiter::attempt( $action, $subject, $limit, $window )` uses a fixed window counter. It uses atomic `wp_cache_incr` when an object cache is present, and falls back to transients otherwise. Creating tickets and posting comments are limited per user.

**Uninstall.** `uninstall.php` deletes the tickets, projects, labels, roles and custom tables, but only when the site owner *deletes* the plugin. Deactivation keeps everything.

### Verify

```bash
make test-integration          # CapabilitiesTest: who can do what, per role and per ticket
```

### Go deeper
- Add a "Viewer" role that can only read. Which existing checks cover it without changes?
- Read `wp-includes/capabilities.php`'s `map_meta_cap()` for `edit_post`. It is the model we copied.

---

## Step 7: The wp-admin back office

> Tag `step-07-admin` · **Goal:** managers can do everything in wp-admin with native-feeling screens.

### Concepts and build

- **Meta box** (`TicketFieldsMetaBox`): the ticket's structured fields on the edit screen. It saves on `save_post_tf_ticket` *through `TicketService`*, after nonce, capability and autosave checks, and shows validation errors as an admin notice after the redirect (`AdminNotices`).
- **List table columns** (`TicketListTable`): adds Key, Status, Priority and Assignee columns via `manage_tf_ticket_posts_columns`, filters (`restrict_manage_posts`), and sorting by our custom-table columns. The sorting joins `wp_tf_tickets` in the `posts_clauses` filter, because `meta_query` can't sort by a column that isn't meta.
- **Term fields** (`ProjectFields`): key and lead inputs on the project add/edit forms. The key is validated in `pre_insert_term` (unique, 2–10 letters or digits, and immutable: ticket keys and URLs depend on it).
- **Settings API** (`SettingsPage`): `register_setting()` with a **`sanitize_callback`**, sections and fields, and the `option_page_capability_ticketforge` filter, so managers (not only admins) can save. Settings are read through a typed `Settings` value object, never with raw `get_option()` calls scattered around.
- **Dashboard widget** with "My open tickets" and per-status counts.
- **Screen-scoped assets**: `admin.css` loads only on our screens (check `get_current_screen()`), versioned by file modification time.

Admin classes are only created when `is_admin()` returns true. Front-end requests never build them.

### Verify

Log in as `alex` and:
- edit a ticket and try an invalid transition in the meta box;
- sort the list by priority;
- create a project with key `ops` and watch it become `OPS`.

### Go deeper
- Add a bulk action "Move to In Review" to the tickets list (`bulk_actions-edit-tf_ticket`).
- Add a Quick Edit field for priority.

---

## Step 8: REST API

> Tag `step-08-rest` · **Goal:** a documented, validated, permission-checked JSON API that the front end and integrations share.

### Concepts

**Controllers.** Each resource gets a `WP_REST_Controller` subclass:
- `register_routes()`: routes, HTTP methods and argument specs;
- `*_permissions_check()`: who may call it;
- the callbacks;
- `get_item_schema()`.

The argument specs (`type`, `enum`, `pattern`, `minimum`, `required`) are validated **by WordPress before your code runs**, and the schema is published at `OPTIONS /route`.

**Permissions.** A permission callback returns `true` or a `WP_Error`. Use `rest_authorization_required_code()` to answer **401** to anonymous users and **403** to logged-in users who lack the right. They are different situations, and clients need to tell them apart.

**One place for errors.** Controllers wrap service calls in `respond()`, which maps domain exceptions to HTTP:

```php
} catch ( ValidationFailed $e ) {        // 400, with per-field messages
} catch ( NotFound $e ) {                // 404
} catch ( ConcurrentModification $e ) {  // 409
} catch ( InvalidTransition $e ) {       // 422, with from/to
```

The rate limiter answers 429. Lists return `X-WP-Total` and `X-WP-TotalPages`. Responses carry `Cache-Control: private, no-store`, because ticket data must never sit in a shared cache.

**Representations.** `TicketSerializer` decides the JSON shape. It includes `allowed_transitions` and a `can` map (`{"transition": true, "edit": false}`), so a client never re-implements permission logic.

**Authentication.**
- From the browser: the login cookie plus an `X-WP-Nonce` header. Cookies alone are refused, which protects against CSRF.
- From scripts: **Application Passwords** (HTTP Basic). WordPress only enables these over HTTPS. The site mu-plugin enables them on the plain-HTTP dev stack with the `wp_is_application_passwords_available` filter.

**Comments** are real WordPress comments with a custom type `tf_comment`. `CommentService` hides them from generic comment queries, feeds and the core comment form, so the only way in is through our permission checks.

**Health.** `GET /health` is public and checks the database, schema version and object cache. It answers 200 or 503 with `no-store`. Load balancers, the deploy script and uptime monitors all use it.

### Verify

```bash
API=http://localhost:8080/wp-json/ticketforge/v1
curl -s $API/health
curl -s -o /dev/null -w '%{http_code}\n' $API/tickets            # 401
# Create an application password for alex in wp-admin, then:
curl -s -u "alex:xxxx xxxx xxxx xxxx xxxx xxxx" "$API/tickets?project=WEB&open=true" | jq length
curl -s -u "alex:…" -X POST $API/tickets/WEB-1/transition -H 'Content-Type: application/json' -d '{"status":"in_review"}'
```

> **Gotcha: PHPStan and `register_rest_route()`.** The stubs type the namespace as `non-falsy-string`. A plain `string` property fails analysis; a class constant (`self::NAMESPACE`) passes. Small, but typical of what level 8 catches.

### Go deeper
- Add `If-Match`/ETag support to `PATCH /tickets/{key}` so clients detect lost updates.
- Generate an OpenAPI document from the schemas.

---

## Step 9: Block theme, URLs and the login gate

> Tag `step-09-theme` · **Goal:** a real front end at `/tickets/WEB-42/`, styled by a block theme, closed to visitors who aren't logged in.

### Concepts

**Block themes** describe a site in HTML templates made of blocks, plus one `theme.json`:
- `theme.json`: design tokens such as the palette (including status colours), font sizes, a spacing scale and layout widths. WordPress turns them into CSS custom properties (`--wp--preset--color--primary`) and editor controls.
- `templates/*.html`: one per template in the **template hierarchy** (`front-page`, `archive-tf_ticket`, `single-tf_ticket`, `taxonomy-tf_project`, `404`, `index`).
- `parts/`: the header and footer.
- `patterns/*.php`: reusable chunks. Patterns are PHP files, so they can translate strings and build URLs; templates can't.

**Rewrite rules.** WordPress maps pretty URLs to query variables with regex rules. We add one at the top:

```php
add_rewrite_rule(
    '^tickets/([A-Za-z][A-Za-z0-9]{1,9}-[1-9][0-9]{0,8})/?$',
    'index.php?' . self::QUERY_VAR . '=$matches[1]',
    'top'
);
```

The `request` filter resolves the key to a post ID, and `post_type_link` makes `get_permalink()` return `/tickets/WEB-42/`.

- Keys are immutable, so key lookups are cached in the object cache without ever needing invalidation.
- Any other URL for the same ticket (`?p=…`, the slug, `web-42` in lowercase) **301s** to the canonical one.
- Rewrite rules are stored in the database, so changing them needs a flush. A versioned flush (`RULES_VERSION`) does it once per change, never on every request, because flushing is expensive.

**Access gate.** `AccessGate::decide()` is a small pure function (easy to test). `enforce()` runs on `template_redirect`:
- the landing page stays public;
- the workspace sends anonymous users to the login form;
- it answers 403 to logged-in users without `tf_view_tickets`.

Ticket URLs that exist and ones that don't get the **same** response for anonymous users, so the site leaks nothing. The gate also removes tickets from sitemaps and oEmbed, and adds `noindex`.

### Verify

```bash
curl -sI http://localhost:8080/tickets/WEB-1/ | grep -i location   # → wp-login.php
make test-integration                                              # FrontendTest
```

> **Gotcha: invisible text from a palette slug.** A palette colour with slug `border` generates the class `.has-border-color`, which **collides with a core class** applied to anything with a border colour. Our cards' headings rendered in the border colour, nearly invisible. The colour was renamed to `line`. Avoid generic slugs in `theme.json`.

> **Gotcha: rewrite rules in tests.** Post types and taxonomies only add their rewrite rules if permalinks were enabled **when they were registered**. In the test suite they register at bootstrap, before any test turns permalinks on. `FrontendTest::set_up()` therefore sets the permalink structure, **registers the post type and taxonomy again**, then flushes.

### Go deeper
- Add a style variation (`styles/dark.json`).
- Make `/tickets/web-42/` (lowercase) work without the 301. Then decide whether you should.

---

## Step 10: Dynamic blocks and the Kanban board

> Tag `step-10-blocks` · **Goal:** the interactive UI: a drag-and-drop board, a filterable list, ticket details, an activity timeline and a create form.

### Concepts

**Dynamic blocks.** A block is described by a `block.json` file. A *dynamic* block renders on the server with `render.php` on every request, so it always shows live data, and saves nothing but its attributes:

```json
{
  "apiVersion": 3,
  "name": "ticketforge/board",
  "attributes": { "project": { "type": "string", "default": "" } },
  "supports": { "interactivity": true },
  "editorScript": "file:./index.js",
  "viewScriptModule": "file:./view.js",
  "style": [ "file:./style-index.css", "ticketforge-ui" ],
  "render": "file:./render.php"
}
```

- `@wordpress/scripts` builds `blocks/*` into `build/blocks/`.
- Its `--blocks-manifest` option writes one PHP file describing every block, so one call registers them all: `wp_register_block_types_from_metadata_collection()`.
- The build runs in a `node` container (`make assets`, `make assets-watch`).

**Progressive enhancement.** Every block works **without JavaScript first**:
- the board's "Move to" menu is a real `<form>` posting to `admin-post.php`;
- the list filters are a `GET` form whose state lives in the URL.

JavaScript then *enhances* the page. If a script fails to load, the app still works.

**Forms the WordPress way.** `admin-post.php?action=ticketforge_comment` fires `admin_post_ticketforge_comment`. `FormHandler` follows a fixed checklist:
1. nonce;
2. capability;
3. rate limit;
4. validate and act through the service layer;
5. redirect with **303** (Post/Redirect/Get).

Errors and old input survive the redirect in a short-lived transient (`FormState`).

**The Interactivity API.**
- `render.php` prints HTML with `data-wp-*` directives.
- `wp_interactivity_state()` passes server state (REST root, nonce, transitions, translated messages).
- `view.js` defines a store: getters that derive state, and actions that change it.

```js
drop: withSyncEvent( function* ( event ) {
    event.preventDefault();
    const { status } = getContext();
    const drag = state.dragging;
    state.dragging = null;
    if ( drag && drag.from !== status ) {
        yield actions.transition( drag.key, status );   // POST /tickets/KEY/transition
    }
} ),
```

After a successful move, the **Interactivity Router** re-fetches the page and swaps the board region (`data-wp-router-region`), so **the server stays the single source of truth**. There is no client-side copy of the board to keep in sync.

`withSyncEvent` marks handlers that use the event synchronously (`preventDefault`, `dataTransfer`); others may be deferred to keep the page responsive.

### Verify

```bash
make assets && make check
```

Open http://localhost:8080/projects/web/. Drag a card, use a card's "Move to" menu, turn off JavaScript and try again, then create a ticket and comment on it.

> **Gotcha: the wrong card moved.** After a router re-render, Preact matches list items **by position**. Move one card, and the next card's menu could act on its neighbour. Give repeated elements a stable identity: `data-wp-key="WEB-42"` on each card.

> **Gotcha: `absint()` is not "positive integer".** `absint( '-3' )` returns `3`, so `?pg=-3` showed page 3. Use `max( 1, (int) $value )` when you mean "at least 1".

> **Gotcha: analyse your templates too.** `render.php` files weren't in PHPStan's paths at first. A call to `$ticket->is_overdue()` without its required argument went unnoticed until the page crashed. Adding the block folders to `phpstan.neon.dist` (with `@var` docblocks for `$attributes`/`$block`) found **four more** latent bugs, including `get_term_link()` returning a `WP_Error` and `strtok()` returning `false`.

> **Gotcha: stale theme caches.** A deleted pattern kept appearing because WordPress caches pattern file lists and `theme.json`. Set `WP_DEVELOPMENT_MODE` to `'theme'` in development to turn those caches off. Likewise, assets versioned by the plugin version don't change when you edit CSS. Version them by `filemtime()` (`Plugin::asset_version()`).

### Go deeper
- Add WIP limits per column (warn when In Progress has more than 5 cards).
- Make the board keyboard-draggable (focus a card, press Space, move with the arrow keys).

---

## Step 11: Background jobs, notifications, webhooks, caching

> Tag `step-11-async` · **Goal:** slow and unreliable work (email, HTTP calls) leaves the request; repeated reads come from Redis.

### Concepts

**Why queue work?** Sending an email or calling a webhook takes from 100 ms to several seconds and can fail. Done inline, every ticket update becomes slow, and a mail-server outage breaks your app. Queued, the user gets an instant response, and the work can be retried and inspected.

**Action Scheduler** is the job queue WooCommerce uses.
- Jobs are rows in `wp_actionscheduler_actions`.
- Failures are logged.
- You can inspect them in Tools → Scheduled Actions or with `wp action-scheduler`.

Ticketforge declares `Requires Plugins: action-scheduler` in its header, and WordPress refuses to activate it without that plugin.

Our code depends on an interface, `Jobs\Queue`, not on Action Scheduler. Tests use a `FakeQueue` that just records jobs.

**From event to job.** `EventRelay` listens to our own hooks (at priority 20) and enqueues **small, JSON-safe payloads** (IDs, not objects): the queue stores them, and the data may change before the job runs. Handlers reload fresh data.

On the way back out, `EventPayload::from_array()` turns the stored, untyped array into a typed object **once, at the boundary**.

**Watchers.** These need a new table, so they come with a **new migration**, `M002CreateWatchersTable`. Its primary key is `(ticket_id, user_id)`, which makes "watch" idempotent with `INSERT IGNORE`.

`WatchService` auto-watches the reporter, assignees and commenters at priority 5, *before* notifications are queued. A brand-new assignee therefore already counts as a watcher.

**Notifications.** `SendNotifications` decides who gets which email:
- *created* and *assigned* go to the assignee;
- *moved* and *commented* go to watchers plus the assignee.

The person who made the change is never notified, and neither is anyone who lost access. Emails use one HTML layout (`templates/emails/layout.php`, inline styles because email clients ignore most CSS), rendered with `load_template()`, and go out through `wp_mail()`, which is pluggable.

**Webhooks.** `DeliverWebhook` POSTs JSON with these headers:

```
X-Ticketforge-Event:     ticket.transitioned
X-Ticketforge-Delivery:  01bc172d-…   (receivers dedupe on it; retries resend the same id)
X-Ticketforge-Timestamp: 1796327832
X-Ticketforge-Signature: sha256=HMAC_SHA256(secret, timestamp + "." + body)
```

- Including the timestamp in the signed text lets receivers reject **replays** of old requests.
- Failures retry with exponential backoff (1, 2, 4, 8 minutes, honouring `Retry-After`). After 5 attempts the job fails, and Action Scheduler logs the reason.
- Requests use `wp_safe_remote_post()`, which refuses internal addresses. This protects against **SSRF**: a webhook URL pointing at your database or a cloud metadata endpoint.

**Recurring jobs.** A daily digest of overdue and soon-due tickets per assignee, and a daily activity prune (in batches, so one huge `DELETE` doesn't lock the table). Both are scheduled once with `as_has_scheduled_action()`, and only checked from cron, admin and CLI requests.

**A real cron.** WP-Cron normally runs "when someone visits", which is unreliable on quiet sites and slow on busy ones. We set `DISABLE_WP_CRON=true` and add a **`cron` container**: the same image, running `wp cron event run --due-now` every minute (`docker/cron/run.sh`). Action Scheduler's queue runner is itself a WP-Cron event, so this processes our jobs too.

**Object cache and invalidation.** With the Redis drop-in (`web/app/object-cache.php`), `wp_cache_*` persists across requests. List queries and status counts are cached under keys that include a **"last changed" stamp**:

```php
$full = $key . ':' . wp_cache_get_last_changed( 'ticketforge_tickets' );
```

Every write calls `wp_cache_set_last_changed()`, so old entries are simply never read again. You never hunt down keys to delete, and Redis evicts the unused ones. This is the same pattern core uses for posts.

Writes that bypass our repository need the same treatment. Edits in wp-admin change `wp_posts` and the term tables, so `CacheInvalidation` also listens to `clean_post_cache` and `set_object_terms`.

### Verify

```bash
make up-tools                       # starts the webhook-echo container
# Settings → Ticketforge: webhook URL http://webhook-echo:8080/hooks, save
make wp ARGS="ticketforge ticket transition WEB-5 in_progress --user=sam"
make wp ARGS="action-scheduler action list --group=ticketforge --status=pending"
# within a minute the cron container runs them; or: make jobs
docker compose logs webhook-echo    # the signed request
```

Open Mailpit (http://localhost:8025) to see the email.

> **Gotcha: tests and the Redis drop-in.** The tests use `web/app` as their content folder, which contains the dev site's `object-cache.php`. Without `define( 'WP_REDIS_DISABLED', true )` in `tests/wp-tests-config.php`, the test suite would read and flush your dev site's cache.

> **Gotcha: `wp redis enable` refuses to run.** It copies a file into `wp-content`, which `DISALLOW_FILE_MODS` forbids, on purpose. `bin/install.sh` (and later the Dockerfile) copies the drop-in from the Composer-installed plugin instead.

> **Gotcha: Action Scheduler spreads arguments.** `as_enqueue_async_action( $hook, $args )` calls your hook with `...$args`. To receive one array, wrap it: `[ $payload ]`.

> **Gotcha: local webhook targets.** `wp_safe_remote_post()` rejects `webhook-echo` because it resolves to a private IP. The mu-plugin allows exactly that host, and only in development, with the `http_request_host_is_external` filter.

### Go deeper
- Add per-user notification preferences (user meta, plus a section on the profile screen).
- Write a 20-line webhook receiver in any language that verifies signatures and rejects old timestamps.
- Add a "Deliveries" admin screen listing recent webhook jobs and their status.

---

## Step 12: End-to-end tests

> Tag `step-12-e2e` · **Goal:** a real browser proves the main user journeys work, on every pull request.

### Concepts

Unit and integration tests can't tell you that the drag-and-drop works, that a form's nonce is printed, or that the JavaScript loaded. **Playwright** drives a real Chromium against the running stack.

- **It runs in a container**: `mcr.microsoft.com/playwright:v1.65.2-noble`. The image ships the browsers, and its version matches `@playwright/test` in `package.json`, so update both together.
- **Host networking** (`network_mode: host`) lets the browser use `http://localhost:8080`. That matters because WordPress redirects any other host name to `WP_HOME`.
- **Log in once per user.** A `setup` project fills the real login form and saves cookies (`storageState`); the specs start already logged in.
- **Isolation.** The tests share one database, so they run serially in a dedicated **`E2E` project** that `bin/e2e-setup.sh` empties before each run. Each test creates the data it changes, with unique titles. Demo data is never touched, so runs are repeatable.
- **Failures are debuggable.** CI uploads traces (a step-by-step replay), screenshots and videos.

Specs cover:
- the access gate;
- create, comment, search and move;
- drag-and-drop and the "Move to" menu;
- an illegal drop being refused;
- what a Reporter can't do.

### Verify

```bash
make e2e                        # three runs in a row should all pass
make e2e ARGS="board.spec.ts"   # one file
docker compose run --rm e2e npx playwright show-report   # then open http://localhost:9323 (traces of failures)
```

> **Gotcha: typing into the login form too early.** About 200 ms after load, `wp-login.php` focuses *and selects* the username field. A fast test typed the password at that moment and it landed in the username box. Wait for that focus first: `await expect( username ).toBeFocused()`.

> **Gotcha: dragging before hydration.** The HTML arrives before the script module runs. Dragging too early hits cards with no handlers. The board exposes `data-wp-class--is-hydrated="state.isHydrated"`, a getter that exists only in the browser store, so the class appears exactly when JavaScript is live, and tests wait for `.tf-board.is-hydrated`.

> **Gotcha: drops that miss.** `dragTo()` aims at the target's centre. A long column's centre can be off-screen, and a page can't scroll during a native drag. Drop onto the always-visible column header.

### Go deeper
- Add an accessibility check with `@axe-core/playwright` on the board and ticket pages.
- Add a visual regression test (`toHaveScreenshot()`) for the board.

---

## Step 13: Production images

> Tag `step-13-production` · **Goal:** immutable images that contain everything needed to run, built once and run anywhere.

### Concepts

**Multi-stage builds.** One `Dockerfile` with throwaway build stages:

```
vendor  (composer:2)    composer install --no-dev, then dump-autoload --classmap-authoritative
assets  (node:24)       npm ci && npm run build
php-base                PHP-FPM + extensions + WP-CLI (shared with dev)
  └─ app                code from vendor + build from assets, prod.ini, Redis drop-in, non-root
web     (caddy:2)       Caddyfile + the web root copied from app
```

The final images contain no Composer, no Node, no dev dependencies and no tests. `COPY composer.json composer.lock` comes *before* the source, so the dependency layer is reused until the lock file changes.

**Hardening.**
- **The code is owned by root and read-only for `www-data`.** Even if an attacker makes PHP run their code, it can't modify the application. Only `web/app/uploads` (a volume) is writable.
- `opcache.validate_timestamps=0`. Code never changes inside a running container, because a deploy starts new containers. PHP therefore never re-checks files.
- `display_errors=Off`. Errors go to stderr and end up in `docker compose logs`.
- Health checks: FPM `ping` for `app`, Caddy's admin endpoint for `web`.

**`deploy/compose.prod.yml`** runs `web` (ports 80/443/443-udp, automatic Let's Encrypt for `SITE_ADDRESS`), `app`, `cron` (the same image with another command), `db` and `redis`. It also sets:
- named volumes for uploads, the database and Caddy's certificates;
- `restart: unless-stopped`;
- health-check-ordered startup;
- log rotation.

It uses no `build:` and no bind mounts: **the images are the release**.

CI gains a `docker` job. It builds both targets with the BuildKit cache in GitHub Actions, smoke-tests the app image (PHP runs, `redis` is loaded, the user is not root), and runs a **non-blocking** Trivy vulnerability scan. A red build that you can't fix (it needs an upstream release) only teaches people to ignore red builds.

### Verify locally

```bash
make build-prod
mkdir -p /tmp/tf-prod && cp deploy/compose.prod.yml deploy/scripts/*.sh /tmp/tf-prod/
bin/make-env.sh deploy/.env.production.example /tmp/tf-prod/.env
# edit /tmp/tf-prod/.env: SITE_ADDRESS=:80, WP_HOME=http://localhost:8081,
# APP_IMAGE=ticketforge-app, WEB_IMAGE=ticketforge-web, IMAGE_TAG=local, ADMIN_EMAIL=…
# and add HTTP_PORT=8081 and HTTPS_PORT=8444
cd /tmp/tf-prod && COMPOSE_PROJECT_NAME=tfprod DEPLOY_PULL=0 ./deploy.sh local
# deploy.sh (step 14) starts the stack, installs WordPress, migrates and health-checks.
# Clean up afterwards: COMPOSE_PROJECT_NAME=tfprod docker compose -f compose.prod.yml down -v
```

Then check:
- `/xmlrpc.php` and `/.env` answer 404;
- a theme CSS file has `Cache-Control: public, max-age=2592000`;
- `docker compose exec app touch web/app/plugins/x` is refused.

> **Gotcha: Compose project names.** The production file originally said `name: ticketforge`, the same as the dev stack. Running it on a laptop told Compose to **replace the dev containers** (it removed Mailpit as an "orphan"). The dev data survived only because MariaDB doesn't re-initialise a volume that already has data. It is now `name: ticketforge-prod`. When you run several stacks on one machine, give each one its own name.

### Go deeper
- Build multi-architecture images (`platforms: linux/amd64,linux/arm64`) for cheaper ARM servers.
- Add `HEALTHCHECK` alerts by sending `docker events` to a chat webhook.

---

## Step 14: Continuous deployment

> Tag `step-14-cd` · **Goal:** merging deploys to staging, tagging deploys to production after approval, and a bad release rolls itself back.

### The pipeline

```
pull request        ci.yml: PHP matrix · integration · JS · e2e · docker
push to main        deploy.yml → ci.yml (workflow_call) → images → staging
push tag v1.2.3     deploy.yml → ci.yml → images → [approval] → production
manual run          deploy.yml (environment + existing image tag) → that environment
```

- **Images** are pushed to GHCR as `ghcr.io/<owner>/ticketforge-{app,web}`, tagged `sha-1a2b3c4` (immutable, and the tag that gets deployed), `main`, and for releases `1.2.3` and `1.2`. The push uses the workflow's own `GITHUB_TOKEN` (`packages: write`), so no extra secret is needed. Build provenance is attached.
- **`deploy-to-server.yml`** is a reusable workflow shared by staging, production and manual deploys:
  - its job runs in a GitHub **Environment**, so protection rules and environment secrets apply;
  - **per-environment concurrency** stops two deploys from overlapping on one server;
  - it validates inputs, because a tag is pasted into a shell command;
  - it connects with a **pinned host key**;
  - it uploads `compose.prod.yml` and the scripts;
  - it logs the server into GHCR with the short-lived job token;
  - it runs `deploy.sh` and logs out again.
- **Deploy jobs are skipped** until `STAGING_HOST` / `PRODUCTION_HOST` are set, so the pipeline is green from day one.

### `deploy.sh`, step by step

1. **Back up the database** (`backup.sh`: `mariadb-dump --single-transaction`, gzipped, rotated, password read inside the container).
2. **Pull** the release images (`IMAGE_TAG` from the shell overrides `.env`, so `.env` never needs editing).
3. **Start** with `docker compose up -d --wait`, which waits for health checks.
4. **First deploy only:** `wp core install`, using `ADMIN_EMAIL` from `.env`.
5. Activate the plugins and theme, then run **`wp ticketforge migrate`** and flush the cache.
6. **Health check through Caddy**, the way a visitor reaches the site, with `curl --resolve` so DNS or a CDN can't hide a broken release.
7. **On failure, roll back**: start the previous tag again and exit non-zero, so the GitHub job fails. Rollbacks don't undo migrations. That is why migrations must be **backwards compatible**: add columns and tables now, and drop old ones a release later (the "expand/contract" pattern).

`restore.sh <backup>` takes a safety backup first, asks you to type `restore`, loads the dump and flushes the cache.

Locally, the three scenarios were exercised against the production stack: first deploy, a normal deploy (with a backup), and a deliberately broken image. The broken image failed its health check, the script rolled back to the previous release, and it exited with code 1.

### Set up a server

The steps below assume Ubuntu 24.04 or 26.04 on a small VPS (2 GB RAM is enough).

```bash
# As root on the new server
adduser --disabled-password --gecos "" deploy
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
# Put the PUBLIC half of a new key pair (ssh-keygen -t ed25519 -f tf_deploy) in:
nano /home/deploy/.ssh/authorized_keys && chown deploy: /home/deploy/.ssh/authorized_keys && chmod 600 $_

curl -fsSL https://get.docker.com | sh          # Docker Engine + Compose plugin
usermod -aG docker deploy                        # note: docker group = root-equivalent

ufw allow OpenSSH && ufw allow 80/tcp && ufw allow 443/tcp && ufw allow 443/udp && ufw enable
# Disable SSH password logins: PasswordAuthentication no in /etc/ssh/sshd_config, then
systemctl reload ssh

install -d -o deploy -g deploy /opt/ticketforge
```

Then, as `deploy`, create `/opt/ticketforge/.env` from `deploy/.env.production.example` (`chmod 600`):
- `SITE_ADDRESS` and `WP_HOME` set to your domain;
- `ADMIN_EMAIL`;
- the image names, `ghcr.io/<owner>/ticketforge-app` and `ghcr.io/<owner>/ticketforge-web`;
- your SMTP details;
- strong passwords and salts. Run `bin/make-env.sh` locally and copy the result over.

Finally, point your domain's DNS A/AAAA records at the server.

**On GitHub** (Settings of the repository):

| Where | What |
|---|---|
| Settings → Secrets and variables → Actions → **Variables** | `STAGING_HOST` (e.g. `staging.example.com`), `PRODUCTION_HOST` |
| Settings → Environments → `staging` and `production` → **Secrets** | `SSH_PRIVATE_KEY` (the private half of `tf_deploy`), `SSH_KNOWN_HOSTS` (output of `ssh-keyscan -t ed25519 your-server`; verify the fingerprint) |
| …→ Environments → each → **Variables** (optional) | `SITE_URL` (shown on the deploy), `SSH_USER` (default `deploy`), `DEPLOY_PATH` (default `/opt/ticketforge`) |
| …→ Environments → `production` | **Required reviewers**: you. Optionally restrict deployment to tags `v*` |

Push to `main`: CI runs, images are pushed, and staging deploys. To release, run `git tag v0.2.0 && git push --tags`, approve the production deploy in the Actions tab, and you're live.

**To roll back**, go to Actions → Deploy → Run workflow and pick the environment and an earlier `sha-…` tag. Alternatively, on the server: `cd /opt/ticketforge && ./deploy.sh sha-…`.

**Dependabot** opens grouped weekly PRs for Composer, npm, Actions, the Dockerfile's base images and the Compose images. CI tests each one, so you merge with confidence. This is how WordPress core and plugins get updated: never by clicking "Update" in production (which `DISALLOW_FILE_MODS` blocks anyway).

### Go deeper
- Add a smoke test after deploy: a tiny Playwright run against staging.
- Ship logs to a hosted service, and add uptime monitoring on `/health`.
- Copy backups off the server nightly (`restic` or `rclone` to object storage). Test a restore once a quarter.

---

## Operating Ticketforge

| Task | How |
|---|---|
| Logs | `docker compose -f compose.prod.yml logs -f app web cron` (PHP errors go to stderr; FPM slow-log traces requests over 5 s) |
| Shell / WP-CLI | `docker compose -f compose.prod.yml exec app wp ticketforge stats` |
| Background jobs | `… exec app wp action-scheduler action list --status=failed` (also Tools → Scheduled Actions) |
| Update WordPress or a plugin | `composer update roots/wordpress` (or merge the Dependabot PR), then let CI and staging prove it, then tag |
| Back up now | `./backup.sh --uploads` (database and uploads) |
| Restore | `./restore.sh backups/db-YYYYMMDD-HHMMSS.sql.gz` |
| Rotate salts (log everyone out) | New values in `.env`, then `docker compose -f compose.prod.yml up -d` |
| Reset the admin password | `… exec app wp user reset-password admin` |
| Cache misbehaving? | `… exec app wp cache flush`, then look for a write path that doesn't bump the "last changed" stamp |

---

## Appendix A: Hosting on WordPress.com instead

You can run a custom plugin and theme on WordPress.com, but only on its **Business plan or higher** (plugin and theme uploads, SFTP, SSH, WP-CLI, staging sites and GitHub Deployments). The free and Personal or Premium plans can't run custom PHP. Here's what changes:

| This project | On WordPress.com |
|---|---|
| Composer installs core and plugins; Bedrock layout | WordPress.com manages core and updates. You deploy **only your plugin and theme** as normal `wp-content` folders |
| Plugin autoloaded by the root `composer.json` | The plugin must be **self-contained**: give it its own `composer.json`, run `composer install --no-dev -o` in CI, and ship its `vendor/` folder inside the plugin |
| Action Scheduler via Composer | Install Action Scheduler from the plugin directory in wp-admin |
| Docker images, Caddy, MariaDB, Redis | Gone: WordPress.com provides the web server, database, persistent object cache and CDN |
| cron container | WordPress.com runs WP-Cron reliably server-side. Keep `DISABLE_WP_CRON` off |
| `deploy.yml` over SSH | **GitHub Deployments** (in the site's settings): connect the repository, choose the branch and the folder to deploy (e.g. the plugin), and choose "simple" (copy files) or "advanced" (it runs a workflow you provide, so build your blocks and `vendor/` there) |
| Staging/production via GitHub Environments | WordPress.com's built-in staging site, synced and deployed from its dashboard |
| `.env` configuration | Constants are limited. Keep settings in the Settings API (already the case for webhooks and notifications) |
| `config/application.php` hardening | Mostly handled by the platform (WAF, backups, updates). `DISALLOW_FILE_MODS` isn't yours to set |

What stays exactly the same: everything in `web/app/plugins/ticketforge` and `web/app/themes/ticketforge-theme`, the tests (run them in GitHub Actions as you do now), and the REST API. That is a good argument for the architecture in this guide: the business logic never depended on the hosting.

---

## Appendix B: Troubleshooting

| Symptom | Likely cause and fix |
|---|---|
| `make up` hangs at "waiting" | A container failed its health check: `docker compose ps`, then `docker compose logs app` |
| "Error establishing a database connection" | `.env` doesn't match the `db` service, or the database volume was created with other credentials: `make reset && make install` (destroys local data) |
| Blocks show "not built" notice | `make assets` (blocks are compiled; `build/` isn't committed) |
| Changes to a pattern or `theme.json` don't show | Check that `WP_DEVELOPMENT_MODE` is `theme` in development; hard-refresh the browser |
| `/tickets/WEB-1/` is 404 right after installing | Permalinks are off: `make wp ARGS="rewrite structure '/%postname%/'"` |
| Emails never arrive | Is the `cron` container running? `make jobs` runs the queue now; look in Mailpit (dev) or SMTP settings (prod) |
| Webhook job fails with "A valid URL was not provided" | The URL resolves to a private IP; `wp_safe_remote_post()` refuses it (SSRF protection). Use a public URL, or the dev-only `webhook-echo` |
| Integration tests fail with "Table 'wordpress_test…' doesn't exist" | `make test-db` (creates the separate test database) |
| Playwright: "Executable doesn't exist" | The `@playwright/test` version and the image tag in `compose.yaml` differ: keep them the same |
| Deploy: `Permission denied (publickey)` | `SSH_PRIVATE_KEY` must be the private key whose public half is in `/home/deploy/.ssh/authorized_keys` |
| Deploy: `Host key verification failed` | `SSH_KNOWN_HOSTS` is missing or outdated: run `ssh-keyscan` again (and verify the fingerprint) |

---

## Appendix C: Where to go next

Ideas that extend the design rather than bolt onto it:

1. **Sprints and a backlog**: a `wp_tf_sprints` table, a sprint field on tickets, a backlog view and a burndown chart.
2. **Per-project workflows**: store the transition map in project term meta and let managers edit it.
3. **Attachments**: uploads through the media library, attached to the ticket post, with a size limit and a MIME whitelist.
4. **SLAs**: a due-by computed from priority; an hourly job that escalates breaches.
5. **A public service desk**: a form for anonymous visitors (honeypot plus rate limit plus a reCAPTCHA alternative) that creates Reporter tickets.
6. **Two-factor authentication** for everyone with a Ticketforge role.
7. **Error tracking**: send PHP and JS errors to Sentry (or a self-hosted alternative) with the release tag as the version.
8. **Full-text search** that scales: MariaDB `FULLTEXT` on title and description, or an external search engine.
9. **Real-time board updates** using Server-Sent Events or polling with `If-None-Match`.
10. **Translations**: `wp i18n make-pot`, then ship `languages/ticketforge-xx.po`.

Each of these needs a migration, a service method, a REST route, a block or form, tests at three levels, and a deploy. That is the full loop you now know.
