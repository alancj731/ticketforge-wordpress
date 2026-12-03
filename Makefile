# =============================================================================
# Ticketforge developer commands. Run `make` (or `make help`) to list them.
# Everything PHP runs inside Docker, so you only need Docker, make and Node.
# =============================================================================
SHELL := /bin/bash
.DEFAULT_GOAL := help

export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

COMPOSE := docker compose
# -T disables the pseudo-TTY when not attached to a terminal (e.g. in CI).
TTY     := $(shell [ -t 0 ] || echo -T)
EXEC    := $(COMPOSE) exec $(TTY) app
WP      := $(EXEC) wp

.PHONY: help env up up-tools jobs down restart build logs ps shell composer-install install wp seed reset lint lint-fix analyse test test-db test-integration check assets assets-watch lint-js e2e build-prod

help: ## List available commands
	@awk 'BEGIN {FS = ":.*?## "} /^[a-zA-Z0-9_-]+:.*?## / {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

env: .env ## Create .env from .env.example with fresh salts
.env:
	@bin/make-env.sh

up: .env ## Build images and start the stack (waits until healthy)
	$(COMPOSE) up -d --build --wait

up-tools: ## Also start the dev tools (webhook-echo)
	$(COMPOSE) --profile tools up -d --wait webhook-echo

down: ## Stop the stack (keeps the database)
	$(COMPOSE) down

restart: down up ## Restart the stack

build: ## Rebuild the dev image without cache
	$(COMPOSE) build --no-cache app

logs: ## Follow logs from every container
	$(COMPOSE) logs -f --tail=100

ps: ## Show container status
	$(COMPOSE) ps

shell: ## Open a shell inside the PHP container
	$(EXEC) sh

composer-install: ## Install PHP dependencies (inside the container)
	$(EXEC) composer install --no-interaction

install: up composer-install assets ## First-time setup: dependencies, blocks, WordPress install
	$(EXEC) bin/install.sh

wp: ## Run WP-CLI, e.g. make wp ARGS="plugin list"
	$(WP) $(ARGS)

jobs: ## Run due background jobs now (instead of waiting for the cron container)
	$(WP) action-scheduler run --group=ticketforge

seed: ## Add demo users, projects and tickets
	$(WP) ticketforge seed

reset: ## DANGER: stop the stack and delete the database volume
	$(COMPOSE) down -v

# -----------------------------------------------------------------------------
# Quality checks (the same commands CI runs)
# -----------------------------------------------------------------------------
lint: ## Check coding standards (PHPCS + WordPress Coding Standards)
	$(EXEC) composer lint

lint-fix: ## Auto-fix coding standard violations
	$(EXEC) composer lint:fix

analyse: ## Static analysis (PHPStan)
	$(EXEC) composer analyse

test: ## Unit tests (no WordPress, no database)
	$(EXEC) composer test

test-db: ## Create the (separate) integration-test database
	$(COMPOSE) exec $(TTY) db sh -c 'mariadb -uroot -p"$$MARIADB_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS wordpress_test; GRANT ALL ON wordpress_test.* TO \"$$MARIADB_USER\"@\"%\";"'

test-integration: test-db ## Integration tests (WordPress + MariaDB)
	$(EXEC) composer test:integration

check: lint analyse test test-integration lint-js ## Everything CI checks (PHP + JS)

# --- Front-end (runs in a throwaway node container) ----------------------------
NODE = $(COMPOSE) run --rm $(TTY) node

node_modules: package-lock.json
	$(NODE) npm ci
	@touch node_modules

assets: node_modules ## Build the blocks' JS/CSS into the plugin's build/ folder
	$(NODE) npm run build

assets-watch: node_modules ## Rebuild blocks on every change
	$(NODE) npm run start

e2e: node_modules ## End-to-end browser tests against the running stack (make e2e ARGS="--headed" etc.)
	$(EXEC) bin/e2e-setup.sh
	$(COMPOSE) run --rm $(TTY) e2e npx playwright test $(ARGS)

# --- Production images ---------------------------------------------------------
VERSION ?= local

build-prod: ## Build the production app and web images (tag: VERSION=local)
	docker build --target app --build-arg VERSION=$(VERSION) -t ticketforge-app:$(VERSION) .
	docker build --target web --build-arg VERSION=$(VERSION) -t ticketforge-web:$(VERSION) .

lint-js: node_modules ## Lint block JavaScript and styles
	$(NODE) npm run lint:js
	$(NODE) npm run lint:css
