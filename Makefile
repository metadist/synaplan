.PHONY: help up lint format test build deps audit semgrep test-stack-build ci-local ci-local-full ci-local-backend ci-local-frontend ci-local-root test-e2e-scope test-e2e-minimal perf-runtime

up: ## Start the stack (status page first, then remaining images)
	./scripts/compose-up.sh

help: ## Show this help
	@echo "Common commands (runs in backend and/or frontend as appropriate):"
	@echo ""
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-20s\033[0m %s\n", $$1, $$2}'
	@echo ""
	@echo "For backend/frontend specific commands: make -C backend help | make -C frontend help"

## Quality Checks (runs in both backend and frontend)
lint: ## Check code quality (backend PSR-12 + frontend types)
	$(MAKE) -C backend lint
	$(MAKE) -C frontend lint

plugins-format: ## Format plugins/ (read-write one-off; service mounts stay read-only)
	docker compose run --rm --no-deps --entrypoint ./vendor/bin/php-cs-fixer \
		-v ./plugins:/plugins:rw -w /var/www/backend backend \
		fix --config=.php-cs-fixer.dist.php /plugins
	docker compose run --rm --no-deps --entrypoint /bin/bash \
		-v ./plugins:/plugins:rw -v ./frontend:/app -w /app frontend \
		-lc 'if [ ! -x node_modules/.bin/prettier ]; then npm ci; fi; npx prettier --write --config /app/.prettierrc "/plugins/**/*.js"'

format: ## Fix code formatting (backend + frontend)
	$(MAKE) -C backend format
	$(MAKE) -C frontend format

test: ## Run all tests (backend + frontend unit tests)
	$(MAKE) -C backend test
	$(MAKE) -C frontend test

# The local gate runs the side a change touches. scripts/local-gate-scope.mjs
# decides from the changed paths and fails closed: a path it does not know,
# or no git data to compare with, runs everything. All Checks Passed on the
# pull request always runs everything.
ci-local: ## Unit/static gate for this change: the backend side, the frontend side, or both side by side. Not E2E — run make test-e2e-scope before push.
	@MAKE="$(MAKE)" bash scripts/local-gate.sh ci

ci-local-full: ## The whole unit/static gate, whatever changed
	@MAKE="$(MAKE)" SCOPE=all bash scripts/local-gate.sh ci

ci-local-backend: ## Backend side of the gate: PSR-12, PHPStan, deptrac, PHPUnit
	$(MAKE) -C backend lint
	$(MAKE) -C backend phpstan
	$(MAKE) -C backend deptrac
	$(MAKE) -C backend test

ci-local-frontend: ## Frontend side of the gate: Prettier, ESLint, Vitest, vue-tsc
	$(MAKE) -C frontend lint
	$(MAKE) -C frontend test
	$(MAKE) -C frontend check-types

ci-local-root: ## Tests of the workflows, compose files and scripts (Node on the host)
	node --test "tests/*.test.mjs"

test-e2e-scope: ## Playwright for this change: nothing, the changed specs, the smoke tests plus specs (E2E_SPECS=a.spec.ts,b.spec.ts adds some), or the full suite
	@MAKE="$(MAKE)" bash scripts/local-gate.sh e2e

# Restart Vite first so a stale optimize-deps cache can't serve 504s (blank app
# -> openApp timeout), then wait until it actually re-serves a core module —
# without the wait the first run races the optimize-deps rebuild and hits the
# very blank-app it was meant to prevent. Until Vite starts, the container's
# boot-status page answers every path with 200 and an X-Synaplan-Boot header,
# so a bare 200 is not "ready". Costs a few seconds; skip both with
# SKIP_FRONTEND_RESTART=1 when targeting a non-dev BASE_URL (e.g. :8001 stack).
# A dev stack on custom ports: export SYNAPLAN_FRONTEND_PORT for the wait, and
# pass BASE_URL plus API_URL so the specs reach that frontend and backend.
test-e2e: ## Run e2e tests headless (fast loop, dev stack :5173 or BASE_URL). HEADED=1 to watch.
	@[ -n "$(SKIP_FRONTEND_RESTART)" ] || { \
		port=$${SYNAPLAN_FRONTEND_PORT:-5173}; \
		docker compose restart frontend; \
		echo "Waiting for the Vite dev server on :$$port ..."; \
		i=0; until headers=$$(curl -fsS -D - -o /dev/null http://localhost:$$port/src/main.ts 2>/dev/null) \
			&& ! printf '%s' "$$headers" | grep -qi '^x-synaplan-boot:'; do \
			i=$$((i+1)); [ $$i -ge 120 ] && { echo "frontend :$$port not ready after 120s" >&2; exit 1; }; \
			sleep 1; done; }
	$(MAKE) -C frontend test-e2e E2E_GREP='$(E2E_GREP)'

test-e2e-full: ## Build test stack + run all E2E tests (CI-like, port 8001)
	$(MAKE) test-stack-build
	cd frontend && BASE_URL=http://localhost:8001 npm run test:e2e

test-e2e-minimal: ## @minimal suite against the test stack + docker-compose.minimal.yml
	$(MAKE) -C frontend test-e2e-minimal

test-e2e-plugin-castingdata: ## Run Casting Data plugin e2e tests (CastApp + Synaplan must be running)
	$(MAKE) -C frontend test-e2e-plugin-castingdata

test-stack-build: ## Build frontend + widget + test Docker image + start test stack on port 8001
	docker compose -f docker-compose.test.yml down 2>/dev/null || true
	rm -rf frontend/dist frontend/dist-widget || ( \
		echo "$(MAKE): dist not removable as current user; cleaning via Docker (no sudo)..." && \
		docker run --rm -v "$(CURDIR)/frontend:/t" alpine:3.20 sh -c 'rm -rf /t/dist /t/dist-widget' )
	cd frontend && npm run build && npm run build:widget
	docker compose -f docker-compose.test.yml build
	docker compose -f docker-compose.test.yml up -d --wait --wait-timeout 600

semgrep: ## Semgrep security scan (PHP rules and secret patterns)
	bash scripts/semgrep-scan.sh

audit: ## Run security audit (backend)
	$(MAKE) -C backend audit

## Building
build: ## Build everything (frontend app + widget)
	$(MAKE) -C frontend build

## Dependencies
deps: ## Install all dependencies (backend + frontend)
	$(MAKE) -C backend deps
	$(MAKE) -C frontend deps

perf-runtime: ## Runtime benchmarks on the dev stack. ARGS=--with-providers opts into paid providers.
	./_devextras/perf/runtime/run.sh $(ARGS)
