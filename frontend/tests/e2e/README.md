# Playwright E2E Tests

## Quick Start (dev stack)

```bash
docker compose up -d   # Backend :8000, Frontend :5173, MailHog :8025/:1025
make build             # Build frontend + widget (needed for widget tests)
cd frontend
npm install
npx playwright install --with-deps
npm run test:e2e                        # E2E tests
npm run test:e2e -- -g "standard model"  # Single test (grep by name)
npm run test:e2e:ui                     # Playwright UI
```

## Switching between dev stack and test stack

The test stack gives you a **CI-like environment**: TestProvider, port 8001, tmpfs DB.

Both stacks share **MailHog ports** (8025/1025) — always stop one before starting the other.

### Dev → Test stack

```bash
docker compose down                                     # Stop dev stack
make test-stack-build                                   # Cleans dist/ via rm or Docker if root-owned, then build + up (~30–60s)
```

Then run tests from the **frontend** directory with `BASE_URL=http://localhost:8001` (see [Test commands](#test-commands) below).

### Test → Dev stack

```bash
docker compose -f docker-compose.test.yml down          # Stop test stack (DB is tmpfs, always fresh)
docker compose up -d                                    # Start dev stack
```

### When do I need `make test-stack-build`?

| What changed               | Rebuild needed?                                              |
| -------------------------- | ------------------------------------------------------------ |
| Backend PHP code           | **No** — volume-mounted, live changes                        |
| Frontend / Widget code     | **Yes** — image COPYs `dist/` and `dist-widget/`             |
| Docker / Compose config    | **Yes** — image needs rebuild                                |
| Database schema / fixtures | **No** — just `down` + `up` (test DB is tmpfs, always fresh) |

If `frontend/dist/` is root-owned, `make test-stack-build` removes `dist`/`dist-widget` as your user or falls back to a short `docker run … alpine` cleanup (no `sudo`). Last resort: `sudo chown -R "$(id -u):$(id -g)" frontend/dist frontend/dist-widget`.

## Test stack details

|               | Dev stack                                 | Test stack                                                             |
| ------------- | ----------------------------------------- | ---------------------------------------------------------------------- |
| **Start**     | `docker compose up -d`                    | `make test-stack-build`                                                |
| **Backend**   | http://localhost:8000                     | http://localhost:8001                                                  |
| **Frontend**  | http://localhost:5173 (Vite)              | Served by backend (:8001)                                              |
| **APP_ENV**   | `dev`                                     | `test`                                                                 |
| **AI models** | Real providers + TestProvider (IDs -1…-7) | Real providers + TestProvider (IDs -1…-7) + Ollama stub (IDs -10, -11) |
| **DB**        | Persistent volume                         | **tmpfs** (fresh on every `up`)                                        |
| **MailHog**   | :8025 / :1025                             | :8025 / :1025 (shared ports!)                                          |
| **Login**     | admin@synaplan.com / admin123             | admin@synaplan.com / admin123                                          |

Widget E2E tests use the page at `/widget-test.html`. Tests use `page.route()` to serve the fixture from disk.

### TestProvider availability

The TestProvider is available in **dev and test** environments (not in prod). Fixtures seed test models (negative IDs -1…-7, one per capability tag) in both stacks. Negative IDs never collide with auto-increment. `selectable=0` keeps them out of user-facing dropdowns. ANALYZE uses the chat model (ID -1) since `CAPABILITY_TAGS` maps ANALYZE to the `chat` tag.

**Global defaults are set automatically** by `global-setup.ts` (Playwright `globalSetup`). Before any test runs, the setup logs in as admin and sets the system-wide default models (ownerId=0) to TestProvider via `POST /api/v1/config/models/defaults` with `global: true`. This covers all channels — chat, widget, email, and WhatsApp — without per-test setup. Outside CI the previous instance defaults are first saved to `tests/e2e/.model-defaults-snapshot.json`, and `global-teardown.ts` writes them back after the run, so the dev stack does not keep answering with stubs. A run that dies before its teardown leaves the file behind; the next run keeps it and restores those values.

Individual tests do **not** need to call any TestProvider helper. The global defaults apply to every user and every channel fallback automatically.

### TestProvider: CI-like environment (test stack)

- **Same as CI:** Start the test stack (`make test-stack-build`), then run tests with `BASE_URL=http://localhost:8001 npm run test:e2e`. Matches the CI environment (port 8001, TestProvider, tmpfs DB).
- **Switching stacks:** See [Switching between dev stack and test stack](#switching-between-dev-stack-and-test-stack) above.

## Multi-worker (parallel tests)

Tests run with 4 parallel workers by default. Each worker dynamically creates a unique test user via the register API + MailHog email verification at startup, and deletes it on teardown. No fixed E2E users in the database — only the admin fixture user remains (used for setup/teardown API calls). Worker count: `WORKER_COUNT` in `playwright.config.ts`; override with `E2E_WORKERS` (e.g. CI).

## Test commands

From the **frontend** directory:

| What                               | Command                                                                        |
| ---------------------------------- | ------------------------------------------------------------------------------ |
| **Dev stack**: E2E tests           | `npm run test:e2e`                                                             |
| **Dev stack**: single test         | `npm run test:e2e -- -g "standard model"`                                      |
| **Test stack**: E2E tests          | `BASE_URL=http://localhost:8001 npm run test:e2e`                              |
| **Test stack**: full CI-like       | `make test-e2e-full` (builds test stack + runs all E2E)                        |
| **Test stack**: CI-like (no @noci) | `BASE_URL=http://localhost:8001 npm run test:e2e -- --grep-invert "@noci"`     |
| **Test stack**: single test        | `BASE_URL=http://localhost:8001 npm run test:e2e -- -g "embedded chat"`        |
| **WhatsApp only**                  | `BASE_URL=http://localhost:8001 npm run test:e2e:whatsapp`                     |
| **Minimal stack (`@minimal`)**     | Overlay `docker-compose.minimal.yml`, then `make -C frontend test-e2e-minimal` |
| **Playwright UI**                  | `npm run test:e2e:ui`                                                          |

Everything after `--` is passed through to Playwright.

### Stub servers

External services (WhatsApp, Ollama) are replaced by deterministic Node.js stub servers in the test stack. They start automatically via `docker-compose.test.yml`. Each stub exposes `/__requests`, `/__reset`, and `/__configure` control endpoints — see the header comment in each `*-stub-server.ts` for details.

| Stub            | Port  | Replaces                |
| --------------- | ----- | ----------------------- |
| `whatsapp-stub` | 3999  | Meta WhatsApp Graph API |
| `ollama-stub`   | 11434 | Ollama AI server        |

**Note:** The `ollama-stub` binds host port 11434 — the same default port as a real Ollama installation. Stop any local Ollama before starting the test stack, or adjust the port mapping in `docker-compose.test.yml`.

### Minimal stack (`@minimal`)

Intermezzo S4: the same test stack with every optional feature module emptied
(`docker-compose.minimal.yml` on top of `docker-compose.test.yml`). Chat and
plain-text upload stay up (TestProvider); WhatsApp, Tika, Stripe, Ollama, …
report `configured: false` and gated routes answer `404 feature_not_configured`.

```bash
docker compose -f docker-compose.test.yml -f docker-compose.minimal.yml up -d --wait
cd frontend
BASE_URL=http://localhost:8001 make test-e2e-minimal
```

The `@minimal` tag is excluded from the default chromium project. Do not add
`@minimal` to a spec that must also run on the full stack.

### WhatsApp tests (`@whatsapp`)

WhatsApp API smoke tests use the `@whatsapp` tag and are **included in the default `test:e2e` run**. They require the WhatsApp stub server on `:3999` and the backend configured with `WHATSAPP_ENABLED=true` and `WHATSAPP_GRAPH_API_BASE_URL=http://whatsapp-stub:3999`. The stub starts automatically in `docker-compose.test.yml`.

To run only WhatsApp tests:

```bash
BASE_URL=http://localhost:8001 npm run test:e2e:whatsapp
```

### Email tests

Email smoke tests (`email.spec.ts`) run in the default `test:e2e` suite. They only need MailHog, which is included in both dev and test stacks.

## Reload fixtures (test stack)

Test DB is tmpfs — `down` + `up` gives a fresh DB with fixtures.  
If the stack is still running:

```bash
docker compose -f docker-compose.test.yml exec app_test rm -f /var/www/backend/var/.fixtures_loaded
docker compose -f docker-compose.test.yml restart app_test
```

## Overriding URLs

Pass environment variables directly, e.g. `BASE_URL=http://localhost:8001 npm run test:e2e`.

---

## OIDC prerequisites

The backend container reaches Keycloak via `host.docker.internal`. On Linux, add this to `/etc/hosts` (macOS/Windows have it by default):

```bash
echo "127.0.0.1 host.docker.internal" | sudo tee -a /etc/hosts
```

### OIDC button login (Keycloak)

```bash
# Start test stack with Keycloak
docker compose -f docker-compose.test.yml --profile oidc up -d
docker compose -f docker-compose.test.yml --profile oidc up --wait

# Run OIDC button tests
cd frontend
BASE_URL=http://localhost:8001 npm run test:e2e:oidc-button

# Or run the full suite with OIDC button login (skips @password tests)
BASE_URL=http://localhost:8001 npm run test:e2e:oidc
```

### OIDC auto-redirect

Redirect tests live in a separate Playwright project (`chromium-oidc-redirect`) and are automatically excluded from the default `chromium`/`firefox` projects.

```bash
# Enable auto-redirect (recreates app_test only, Keycloak stays running)
OIDC_AUTO_REDIRECT=true docker compose -f docker-compose.test.yml up -d app_test

# Run OIDC redirect tests
cd frontend
BASE_URL=http://localhost:8001 npm run test:e2e:oidc-redirect

# Switch back to button mode
docker compose -f docker-compose.test.yml up -d app_test
```

## npm Scripts

| Script                           | Description                                           |
| -------------------------------- | ----------------------------------------------------- |
| `npm run test:e2e`               | E2E tests (Chromium, excludes OIDC and plugin)        |
| `npm run test:e2e:whatsapp`      | WhatsApp API smoke tests (requires stub server)       |
| `npm run test:e2e:firefox`       | E2E tests (Firefox, excludes OIDC and plugin)         |
| `npm run test:e2e:oidc`          | Full suite with OIDC button login (skips `@password`) |
| `npm run test:e2e:oidc-button`   | OIDC button login/logout tests only                   |
| `npm run test:e2e:oidc-redirect` | OIDC auto-redirect tests (separate project)           |
| `npm run test:e2e:live`          | Live suite against a running installation (not in CI) |
| `npm run test:e2e:ui`            | Interactive Playwright UI mode                        |
| `npm run test:e2e:report`        | View HTML test report                                 |

All scripts accept additional Playwright args via `--`, e.g. `npm run test:e2e -- --grep "@smoke"`.

## Live suite

`live/` holds user journeys that run against a running installation with real
models and real target systems: a working day in the chat, a connected test
cloud, a Word document filed in a connected Dropbox, an appointment and a mail
in a connected Outlook mailbox, and the ways in without a browser. It has its
own configuration, `live/playwright.live.config.ts`, without the global setup
that rewrites the installation's default models, and it is not part of CI or of
`playwright.config.ts`.

Everything it needs comes from environment values (address, stored sessions,
allowed hosts and accounts, test clouds, API key, daily budget). They are
listed in the header of that configuration. It refuses to start until the
accounts it may act as are listed, and against any address but `localhost`
until that address is listed too. The result of a run is one JSON file; its
format is the header of `live/support/results-reporter.ts`.

```bash
npm run test:e2e:live                       # all journeys
npm run test:e2e:live -- --grep "CORE-05"   # one check again
```

## Test Tags

Tests use tags in their names for filtering:

| Tag              | Description                                             |
| ---------------- | ------------------------------------------------------- |
| `@ci`            | Runs in CI                                              |
| `@whatsapp`      | WhatsApp stub tests; included in default runs           |
| `@oidc`          | Requires Keycloak (`--profile oidc`)                    |
| `@oidc-button`   | OIDC login via button click                             |
| `@oidc-redirect` | OIDC auto-redirect (requires `OIDC_AUTO_REDIRECT=true`) |
| `@password`      | Password-only tests (e.g. registration)                 |
| `@auth`          | Authentication-related                                  |
| `@smoke`         | Quick smoke tests                                       |

## Environment Variables

| Variable      | Default                 | Description                                                              |
| ------------- | ----------------------- | ------------------------------------------------------------------------ |
| `BASE_URL`    | `http://localhost:5173` | App URL to test against                                                  |
| `API_URL`     | derived from `BASE_URL` | Backend URL, for a dev stack on custom ports (`SYNAPLAN_BACKEND_PORT`)   |
| `E2E_WORKERS` | —                       | Override worker count (e.g. `2` in CI); default from config (4)          |
| `AUTH_METHOD` | `password`              | `password` or `oidc` — switches the generic `login()` helper to use OIDC |
| `AUTH_USER`   | `admin@synaplan.com`    | Password-auth email                                                      |
| `AUTH_PASS`   | `admin123`              | Password-auth password                                                   |
| `OIDC_USER`   | `testuser@synaplan.com` | Keycloak test user email                                                 |
| `OIDC_PASS`   | `testpass123`           | Keycloak test user password                                              |
| `MAILHOG_URL` | `http://localhost:8025` | MailHog API (registration + email smoke tests)                           |

## CI Matrix

CI runs 4 parallel e2e jobs:

| Job                 | npm Script               | Grep  | Keycloak                   |
| ------------------- | ------------------------ | ----- | -------------------------- |
| Password (Chromium) | `test:e2e`               | `@ci` | No                         |
| Password (Firefox)  | `test:e2e:firefox`       | `@ci` | No                         |
| OIDC                | `test:e2e:oidc`          | `@ci` | Yes                        |
| OIDC Redirect       | `test:e2e:oidc-redirect` | —     | Yes (`AUTO_REDIRECT=true`) |

## Configuration

Override defaults via environment variables:

```bash
BASE_URL=http://localhost:8001 npm run test:e2e
AUTH_USER=custom@example.com AUTH_PASS=secret npm run test:e2e
```

## Troubleshooting

**"The email address or the password is wrong."** after `docker compose down -v` → Fixtures marker file survives on host. Fix:

```bash
rm backend/var/.fixtures_loaded
docker compose -f docker-compose.test.yml restart app_test
```

**Keycloak "Client not found"** → Stale realm from previous run. Full teardown:

```bash
docker compose -f docker-compose.test.yml --profile oidc down -v
docker compose -f docker-compose.test.yml --profile oidc up -d
```

**"Connection refused"** → Ensure test stack is running and healthy:

```bash
docker compose -f docker-compose.test.yml up --wait
```

**EACCES errors** → Fix permissions:

```bash
cd frontend && rm -rf node_modules package-lock.json && npm install
```
