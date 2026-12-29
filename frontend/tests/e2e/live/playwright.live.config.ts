/**
 * Live suite: user journeys against a running Synaplan installation.
 *
 * It uses the installation like a customer does, with real models and real
 * target systems, and checks the outcome there (the file in the cloud, the
 * event in the calendar, a fact planted in a document), never the model's
 * wording. Every catalog check (CORE-02, UC-06, OC-03 …) is a test or part of
 * one and ends up in one JSON file (format: support/results-reporter.ts).
 *
 *   npm run test:e2e:live                       # from frontend/
 *   npm run test:e2e:live -- --grep "CORE-05"   # one check again
 *
 * This configuration has no globalSetup and no globalTeardown on purpose: the
 * CI setup rewrites the default models of the whole installation. The CI
 * configuration (../playwright.config.ts) does not see this folder.
 *
 * What the suite never does: sign out, call an admin route, change a default
 * of the account or the installation, give analytics consent, allow an action
 * the check did not ask for. Every chat starts with `qa-live <run>`, every
 * file and folder it makes is named `qa-live-…`, every check deletes what it
 * made, and the first step deletes leftovers of an earlier run that carry that
 * mark and are older than an hour.
 * Four things may stay: the one chat of the guest check, which belongs to no
 * account, memories the installation derives on its own from the suite's
 * sentences, a file the installation names itself that reaches the Dropbox
 * only after its check ended, and an appointment entered more than a day
 * before or three days after the time asked for. Give the suite accounts,
 * test clouds, a Dropbox and a Microsoft mailbox nobody else works in.
 *
 * ── The contract: environment values ────────────────────────────────────────
 * None of them belongs in a repository. Addresses below are placeholders.
 *
 * Where
 *   LIVE_BASE_URL            Address of the app. Default http://localhost:5173.
 *   LIVE_API_URL             Address of the API when it differs from the app's
 *                            (the dev stack: port 8000, found automatically).
 *   LIVE_NODES               Servers behind the address: how many (3) or
 *                            their names as X-Synaplan-Server shows them
 *                            (NODE-01). Default: 1.
 *
 * Start lock (the suite refuses to start otherwise)
 *   LIVE_ALLOWED_HOSTS       Hosts LIVE_BASE_URL and LIVE_API_URL may name,
 *                            comma separated, e.g. app.example.invalid.
 *                            Without it only localhost and 127.0.0.1.
 *   LIVE_ALLOWED_ACCOUNTS    E-mail addresses the stored sessions and the API
 *                            key may belong to, comma separated. Required. An
 *                            administrator or an impersonated session is
 *                            always refused.
 *
 * Accounts, by role (plain members; a journey without its account is `skipped`)
 *   LIVE_STORAGE_CORE        Path of the stored session (Playwright
 *                            storageState) of the `core` account: the working
 *                            day, no connected systems, time zone set in the
 *                            profile. The file holds cookies: keep it outside
 *                            every repository, readable only by the runner.
 *   LIVE_STORAGE_CONNECT     The same for the `connect` account: it owns the
 *                            connections to the test clouds.
 *   LIVE_LOGIN_CORE_EMAIL, LIVE_LOGIN_CORE_PASSWORD (and _CONNECT_)
 *                            Only for an installation without a captcha (dev,
 *                            test): when the session file is missing or ran
 *                            out, the suite signs in and writes it.
 *   With a captcha a person stores the session once, for example with
 *     npx playwright codegen --save-storage=<file> <LIVE_BASE_URL>
 *   and the suite renews it on every run (POST /api/v1/auth/refresh) and
 *   writes the file again. Run at least once in 30 days.
 *
 * Optional targets (missing: their checks are `skipped`, not red)
 *   LIVE_API_KEY             API key of the `core` account, for the
 *                            OpenAI-compatible route (CORE-07).
 *   LIVE_OPENCLOUD_WEBDAV_URL   https://cloud.example.invalid/remote.php/webdav
 *   LIVE_OPENCLOUD_USER, LIVE_OPENCLOUD_APP_PASSWORD
 *   LIVE_NEXTCLOUD_WEBDAV_URL   https://nc.example.invalid/remote.php/dav/files/USER
 *   LIVE_NEXTCLOUD_CALDAV_URL   https://nc.example.invalid/remote.php/dav/calendars/USER/CALENDAR
 *   LIVE_NEXTCLOUD_USER, LIVE_NEXTCLOUD_APP_PASSWORD
 *                            A test cloud with nothing else in it. The suite
 *                            plants its document in `qa-fixtures/`, expects
 *                            what the installation saves in a folder of the
 *                            run under `qa-out/`, and deletes from both what
 *                            is named `qa-live-…` and older than an hour.
 *   LIVE_DROPBOX_APP_KEY, LIVE_DROPBOX_REFRESH_TOKEN
 *                            The suite's own access to the Dropbox the
 *                            `connect` account connected (DBX-01, DBX-02): a
 *                            second, small Dropbox app (scoped access, "Full
 *                            Dropbox", files.metadata.read,
 *                            files.content.read and files.content.write,
 *                            public clients allowed) and
 *                            a refresh token of that Dropbox, taken with PKCE,
 *                            so no app secret is needed. A person connects
 *                            Dropbox in the account once, in the browser; the
 *                            suite never changes that connection. It finds the
 *                            stored file by comparing the connection's folder
 *                            before and after the chat, reads it, and deletes
 *                            what is new there. A Dropbox nobody else works in.
 *   LIVE_M365_CLIENT_ID, LIVE_M365_TOKEN_FILE
 *                            The suite's own access to the Microsoft mailbox
 *                            the `connect` account connected (O365-01 to
 *                            O365-03): a small app registration of its own
 *                            (public client, no secret; delegated User.Read,
 *                            Mail.ReadWrite, Calendars.ReadWrite,
 *                            offline_access) and the path of a file that holds
 *                            a refresh token of the mailbox, taken once with a
 *                            device code. Microsoft renews the token on every
 *                            use and the suite writes the new one next to the
 *                            file and renames it over it, so the file's folder
 *                            must be writable by the suite, outside every
 *                            repository, readable by nobody else. A token
 *                            unused for 90 days runs out. A
 *                            person connects the mailbox in the account once,
 *                            in the browser; the suite never changes that
 *                            connection. It plants the mail the question is
 *                            about (marked with the category `qa-live`; the
 *                            next run deletes every mail so marked, whatever
 *                            its age) and deletes it and every appointment
 *                            that appeared around tomorrow during the check.
 *   LIVE_M365_TENANT         Where the mailbox signs in: `consumers` (default)
 *                            for a personal Microsoft account, otherwise the
 *                            directory's id or domain.
 *
 * Run
 *   LIVE_DAILY_BUDGET        Cost per account and day, in the unit the
 *                            installation reports. Once reached, checks with
 *                            a model call no longer start (`budget_exceeded`);
 *                            nor do they while the installation does not say
 *                            what the account spent (`budget_unknown`).
 *                            Default 2.
 *   LIVE_RUN_ID              Name of the run: letters, digits, dot, dash,
 *                            underscore. Default: the start time.
 *   LIVE_TRIGGER             deploy, daily, weekly, manual (default),
 *                            confirm or recheck. Copied into the result file.
 *   LIVE_RESULTS_FILE        Result file. Default
 *                            tests/e2e/reports/live/last-run.json.
 *   LIVE_OUTPUT_DIR          Traces, videos, screenshots of failed checks.
 *                            A trace holds cookies and what the suite sent,
 *                            a cloud's app password and a sign-in password
 *                            included: keep the folder private and outside
 *                            every repository. Default: a folder in the
 *                            system's temporary directory.
 */
import { defineConfig, devices } from '@playwright/test'
import { TIMEOUTS } from '../config/config'
import { BROWSER_ZONE } from './support/documents'
import { defaultRunId, loadLiveEnv } from './support/env'
import type { LiveOptions } from './support/fixtures'

// Workers are separate processes; they must agree on the run's name.
process.env.LIVE_RUN_ID ??= defaultRunId()

const env = loadLiveEnv()
const chromium = {
  ...devices['Desktop Chrome'],
  launchOptions: { args: ['--disable-features=LocalNetworkAccessChecks'] },
}

export default defineConfig<LiveOptions>({
  testDir: 'journeys',
  testMatch: '**/*.live.ts',
  // One check after the other: the suite is one user, and its cost counter
  // and cleanup rely on nothing else running in the account.
  workers: 1,
  fullyParallel: false,
  // A failed check is not repeated: a repeat costs money and hides "sometimes".
  retries: 0,
  // Each check sets the time limit the catalog gives it.
  timeout: 120_000,

  use: {
    baseURL: env.baseUrl,
    actionTimeout: TIMEOUTS.LONG,
    navigationTimeout: TIMEOUTS.VERY_LONG,
    headless: true,
    // "Tomorrow at 10" is said and checked in one zone.
    locale: 'de-DE',
    timezoneId: BROWSER_ZONE,
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    trace: 'retain-on-failure',
  },

  reporter: [['list'], ['./support/results-reporter.ts']],
  outputDir: env.outputDir,

  projects: [
    { name: 'start', testMatch: '**/start.live.ts', use: chromium },
    {
      name: 'interfaces',
      testMatch: '**/interfaces.live.ts',
      use: chromium,
      dependencies: ['start'],
    },
    {
      name: 'workday',
      testMatch: '**/workday.live.ts',
      use: { ...chromium, account: 'core' },
      dependencies: ['start'],
    },
    {
      name: 'cloud',
      testMatch: '**/cloud.live.ts',
      use: { ...chromium, account: 'connect' },
      dependencies: ['start'],
    },
    {
      name: 'dropbox',
      testMatch: '**/dropbox.live.ts',
      use: { ...chromium, account: 'connect' },
      dependencies: ['start'],
    },
    {
      name: 'outlook-calendar',
      testMatch: '**/outlook-calendar.live.ts',
      use: { ...chromium, account: 'connect' },
      dependencies: ['start'],
    },
    {
      name: 'outlook-mail',
      testMatch: '**/outlook-mail.live.ts',
      use: { ...chromium, account: 'connect' },
      dependencies: ['start'],
    },
  ],
})
