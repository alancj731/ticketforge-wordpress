# Changelog

All notable changes to Ticketforge are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/). Releases are git tags (`v0.1.0`); pushing one deploys it to production.

## [Unreleased]

## [0.1.0] - 2026-12-03

The first release. GUIDE.md explains each stage, and the matching git tag (`step-01-scaffold` … `step-14-cd`) shows how it was built.

### Added

- **Platform**
  - Composer-managed WordPress 7.1 in a Bedrock-style layout, with configuration from environment variables.
  - Docker development stack: PHP-FPM 8.4, Caddy, MariaDB 11.8, Redis, Mailpit and a cron container, wrapped in a `Makefile`.
- **Tickets and projects**
  - `tf_ticket` post type, plus a custom `wp_tf_tickets` table for indexed fields.
  - Projects and labels as taxonomies.
  - Per-project ticket keys (`WEB-42`), numbered atomically.
  - Versioned database migrations (`wp ticketforge migrate`).
  - An activity log of every change.
- **Workflow**: To Do → In Progress → In Review → Done, enforced in every interface. Concurrent moves are detected and answered with 409 Conflict.
- **Security**
  - Project Manager, Developer and Reporter roles, with capabilities per ticket (`map_meta_cap`).
  - Nonces on every form.
  - Rate limiting on creating tickets and comments.
  - Login-only workspace that does not reveal whether a ticket exists.
- **wp-admin**: ticket fields meta box, list table columns, filters and sorting, project key/lead fields, settings page, dashboard widget.
- **REST API** `ticketforge/v1`:
  - endpoints for tickets, transitions, comments, activity, watching, projects, boards and health;
  - JSON schemas, validation and pagination headers;
  - Application Password support.
- **Front end**
  - Block theme.
  - Dynamic blocks: Kanban board (drag-and-drop and a "Move to" menu, built on the Interactivity API), ticket list with filters, ticket details, activity timeline with comments, create-ticket form.
  - Everything also works without JavaScript.
- **Background jobs** (Action Scheduler)
  - Email notifications to assignees and watchers.
  - Daily digest of overdue and soon-due tickets.
  - Daily pruning of old activity.
- **Watchers**: reporters, assignees and commenters start watching automatically, and anyone can watch or unwatch.
- **Webhooks**: signed with HMAC-SHA256 over the timestamp and body, retried with exponential backoff, honouring `Retry-After`.
- **Redis object cache**: ticket lists and counts are cached and invalidated with the "last changed" pattern.
- **WP-CLI**: `migrate`, `seed`, `stats`, `project list|create`, `ticket list|get|create|transition`.
- **Tests and quality checks**
  - PHPCS (WordPress Coding Standards) and PHPStan at level 8.
  - PHPUnit unit and integration suites.
  - ESLint and Stylelint.
  - Playwright end-to-end tests in a container.
- **Delivery**
  - Multi-stage production images: a non-root app image whose code PHP cannot modify, and a Caddy web image with automatic TLS.
  - `deploy/compose.prod.yml`.
- **CI/CD** (GitHub Actions)
  - CI on pull requests.
  - Images pushed to GHCR.
  - Staging deploys from `main`; production deploys from `v*` tags after approval.
  - Manual redeploys and rollbacks.
  - `deploy.sh` backs up, migrates, runs a health check and rolls back automatically.
  - Backup and restore scripts; Dependabot.
