.PHONY: help lint format phpstan phpstan-baseline deptrac deptrac-baseline audit deps migrate migrate-status migrate-diff migrate-generate seed seed-models seed-prompts seed-defaults seed-ratelimits fixtures setup-reset schema-update schema-diff console cache-clear shell test plan-eval sort-eval sort-eval-cascade summary-eval digest-run digest-eval digest-reindex routing-anchors-sync

help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-20s\033[0m %s\n", $$1, $$2}'

## Code Quality
lint: ## Check code formatting (PSR-12)
	docker compose -f ../docker-compose.yml exec -T backend composer lint

format: ## Fix code formatting
	docker compose -f ../docker-compose.yml exec -T backend composer lint:fix

# The container's 512M memory_limit is sized for web requests and also applies
# to CLI. A PHPStan run without a result cache (new checkout, or after merging
# main) peaks at about 510M in its largest worker, so it crashes as soon as a
# branch adds code. CI does not hit this because shivammathur/setup-php ships
# memory_limit=-1. PHPStan passes the limit on to its workers.
PHPSTAN_MEMORY_LIMIT ?= 1G

phpstan: ## Run static analysis
	docker compose -f ../docker-compose.yml exec -T backend composer phpstan -- --memory-limit=$(PHPSTAN_MEMORY_LIMIT)

phpstan-baseline: ## Regenerate PHPStan baseline
	docker compose -f ../docker-compose.yml exec -T backend vendor/bin/phpstan analyse --memory-limit=$(PHPSTAN_MEMORY_LIMIT) --generate-baseline

deptrac: ## Check layer dependencies (deptrac.yaml); fails on violations not in deptrac.baseline.yaml
	docker compose -f ../docker-compose.yml exec -T backend composer deptrac

metrics: ## Size of src/ against the ratchet limits: files > 800 lines, constructors > 10 params, methods > 100 lines
	docker compose -f ../docker-compose.yml exec -T backend php tests/Architecture/size-metrics.php

deptrac-baseline: ## Regenerate deptrac baseline (review the diff — it may only shrink)
	docker compose -f ../docker-compose.yml exec -T backend vendor/bin/deptrac analyse --formatter=baseline --output=deptrac.baseline.yaml --no-progress

audit: ## Run security audit
	docker compose -f ../docker-compose.yml exec -T backend composer audit

## Dependencies
deps: ## Install composer dependencies
	docker compose -f ../docker-compose.yml exec -T backend composer install

## Database — Migrations (preferred)
migrate: ## Apply pending Doctrine migrations
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

migrate-status: ## Show migration status
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:migrations:status

migrate-diff: ## Generate a new migration from ORM ↔ DB diff
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:migrations:diff --no-interaction

migrate-generate: ## Create an empty migration skeleton
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:migrations:generate

## Database — Seeding (idempotent, prod-safe)
seed: ## Run all idempotent seeders (models, prompts, defaults, rate-limits, demo)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:seed --no-interaction

seed-models: ## Seed AI model catalog (BMODELS)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:model:seed --no-interaction

seed-prompts: ## Seed system prompts (BPROMPTS)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:prompt:seed --no-interaction

seed-defaults: ## Seed DEFAULTMODEL config (BCONFIG)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:config:seed-defaults --no-interaction

seed-ratelimits: ## Seed rate-limit config (BCONFIG)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:ratelimit:seed-defaults --no-interaction

## Database — Demo data
fixtures: ## Load demo user fixtures (PURGES entity tables — dev/test only)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:fixtures:load --purge-with-truncate --no-interaction

setup-reset: ## Reopen the first-run setup wizard (DELETES all accounts — dev/test only)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:setup:reset --force

## Database — Emergency only (do NOT use in production)
schema-update: ## ⚠️  Emergency dev-only: force schema sync. Prefer 'make migrate-diff && make migrate'.
	@echo "⚠️  schema-update bypasses migrations and can corrupt prod state."
	@echo "   Generate a migration instead: make migrate-diff && make migrate"
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:schema:update --force

schema-diff: ## Show schema differences (debugging only — for migrations use migrate-diff)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console doctrine:schema:update --dump-sql

## Symfony Console
console: ## Open Symfony console (pass args: make console -- list)
	docker compose -f ../docker-compose.yml exec backend php bin/console $(filter-out $@,$(MAKECMDGOALS))

## Utilities
shell: ## Open bash shell in backend container
	docker compose -f ../docker-compose.yml exec backend bash

cache-clear: ## Clear Symfony cache
	docker compose -f ../docker-compose.yml exec -T backend php bin/console cache:clear

# One PHP process per core would be the fastest, but four is what the CI
# runner has, and the same number here means the same split of the suite.
TEST_PROCESSES ?= 4

test: ## Run all PHPUnit tests in parallel (TEST_PROCESSES workers, default 4)
	# ParaTest runs the suite in TEST_PROCESSES worker processes. Each worker
	# gets TEST_TOKEN=1..N and doctrine.yaml appends it to the database name,
	# so the first step gives every worker its own copy of the test database.
	# A single file or a filter still runs with bin/phpunit on the original.
	docker compose -f ../docker-compose.yml exec -T db sh -s -- $(TEST_PROCESSES) < ../scripts/clone-test-databases.sh
	# The backend's HTTP timeout also applies to CLI in the container. The full
	# suite legitimately exceeds it, so disable only the CLI execution limit.
	#
	# memory_limit likewise: a worker runs a few thousand tests, several of
	# which boot the kernel, and the peak is past the container's 512M. CI does
	# not hit this because shivammathur/setup-php ships memory_limit=-1, so
	# without this the local gate would fail on a suite that is green in CI.
	docker compose -f ../docker-compose.yml exec -T backend php -d max_execution_time=0 -d memory_limit=-1 vendor/bin/paratest \
		--processes=$(TEST_PROCESSES) --passthru-php="-d max_execution_time=0 -d memory_limit=-1"

plan-eval: ## Evaluate the multitask planner against the golden corpus (LIVE model — not part of the CI gate)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:multitask:plan-eval

sort-eval: ## Evaluate the message sorter (tools:sort) against the golden corpus (LIVE model — not part of the CI gate)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:sort-eval

sort-eval-cascade: ## Evaluate the embedding-router cascade layer against the golden corpus, accuracy/latency per layer (LIVE model + embedding calls)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:sort-eval --cascade

routing-anchors-sync: ## Rebuild the Qdrant routing-anchor collection from SystemCapabilityRegistry (embedding-router; LIVE embedding calls)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:routing:sync-anchors

summary-eval: ## Evaluate the rolling conversation summary against the golden corpus (LIVE models — not part of the CI gate)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:summary:eval

digest-run: ## Run the message-digest job once (LIVE model calls — normally scheduler-driven)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:digest:run

digest-eval: ## Evaluate digest retrieval against the golden corpus (LIVE embedding model — not part of the CI gate)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:digest:eval

digest-reindex: ## Rebuild the Qdrant digest index from MariaDB for all users (LIVE embedding calls)
	docker compose -f ../docker-compose.yml exec -T backend php bin/console app:digest:reindex --all-users

# Allow passing arguments to console target
%:
	@:

