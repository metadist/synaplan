# Synaplan plugins

Plugins live one-per-directory here, each with a `manifest.json` and a
`backend/` (PSR-4 under the manifest `namespace`) and/or `frontend/`. The kernel
discovers `plugins/*/manifest.json`, autoloads the backend namespace, and
autoconfigures its services. The plugins directory can be overridden with the
`PLUGINS_DIR` environment variable (defaults to `/plugins`, then
`backend/plugins`).

## In this image

Seven directories ship in the image:

| Plugin          | What it is                                    | Locales            | Still open                                                    |
| --------------- | --------------------------------------------- | ------------------ | ------------------------------------------------------------- |
| `synascriber`   | Meeting notes for Jitsi and OpenTalk          | `locales/`, five   | manifest `homepage` points at an archived repository          |
| `synamail`      | Contact profiles for the Outlook add-in       | `locales/`, five   | —                                                             |
| `synaform`      | Forms, Word templates and document generation | `i18n/`, no French | controller and page over the size bar, outside PHPStan/ESLint |
| `synafastbill`  | FastBill from the chat with `/fastbill`       | `i18n/`, no French | French, and a walk against a live FastBill account            |
| `castingdata`   | Casting platform data in chat                 | none, English page | locale files                                                  |
| `serper_search` | Reference `web_search` plug adapter, no page  | —                  | —                                                             |
| `hello_world`   | Smallest page and route, for plugin authors   | `locales/`, five   | —                                                             |

`synaform` and `synamail` are installed when the first administrator is
created (setup wizard or `BOOTSTRAP_ADMIN_*`) and, for every other verified
account, by `app:seed` (every container start, after demo users exist). An
account whose `enabled` setting is already `0` is left off. Any other plugin is
installed per user with `app:plugin:install <userId> <id>`, or for new
signups by naming it in `DEFAULT_USER_PLUGINS`. The page, the Apps card
and the menu entry show the manifest's `displayName`, or the id in words
when there is none.

`synamail` stores contact profiles for the Outlook add-in. The add-in
itself stays in [metadist/Synamail](https://github.com/metadist/Synamail).
To leave it out of a build you make yourself, delete `plugins/synamail`
before the image is built. A switch that hides a plugin inside an image
you pulled, without rebuilding, is a later step and is not available yet.
The rules for a plugin we ship are in
[`_devextras/planning/20261104-hosted-plugins/01_rules.md`](../_devextras/planning/20261104-hosted-plugins/01_rules.md).

## Frontend files

Files under `plugins/<id>/frontend/` are served publicly at
`/api/v1/plugins/<id>/assets/<path>` (and, for the plugin page inside
Synaplan, at `/api/v1/user/<userId>/plugins/<id>/assets/<path>` once the user
installed the plugin). Use the first address for pages outside Synaplan, such
as a script tag in another app: it does not depend on an account. Nothing
outside `frontend/` is reachable, so never put a secret there.

## Checks and tests

A plugin in this directory ships in the image, so the app's gate checks it.
`make ci-local` runs the first five rows for a change under `plugins/`, and
every pull request runs all of them.

| Check | Over | Local | CI job |
| ----- | ---- | ----- | ------ |
| php-cs-fixer | `plugins/*/backend` | `make -C backend lint` | [PHP Code Formatting](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147732566340) |
| PHPUnit | `backend/tests/Plugin/` | `make -C backend test` | [Backend (PHP/Symfony)](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147732721217) |
| PHPStan, level 5 | `plugins/*/backend`, except Synaform's controller and HTML preview until their split | `make -C backend phpstan` | [Backend Static Analysis (PHPStan/deptrac)](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147732721411) |
| ESLint and Prettier | `plugins/*/frontend/**/*.js`, except Synaform's page until its split | `make -C frontend lint` | [Frontend (Vue/TypeScript)](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147733264426) |
| Locale parity | `plugins/*/frontend/locales/` | `make -C frontend test` | [Frontend Unit Tests (Vitest)](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147733264469) |
| Transcriber image, which synascriber's meetings use | `sidecars/synaplan-transcriber` | `npm test` in that folder | [Transcriber Sidecar (Node)](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147732721247); published by [amd64](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147733338736), [arm64](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147733338903) and [the manifest](https://github.com/metadist/synaplan/actions/runs/48138236969/job/147734108733) |

The links are one green run of each job on `main` (`3f2e81f04`, run
[48138236969](https://github.com/metadist/synaplan/actions/runs/48138236969)).
`make plugins-format` writes the formatting fixes: the service containers
mount `plugins/` read-only. A host PHPStan run without `/plugins` fails,
which is the honest outcome; the gate runs in the container and in CI,
where `/plugins` exists.

A plugin's tests live in `backend/tests/Plugin/<Namespace>/`, named after
the last part of its PHP namespace (`SynaScriber`, `CastingData`).
`plugins/<id>/backend/tests/` keeps fixtures only. Two tests guard the set:

- `PluginManifestRoutesTest`: every `manifest.json` loads, its `name` is
  its folder name, and `routes[]` lists exactly the routes its controllers
  declare. A path is absolute (`/api/...`) or relative to
  `/api/v1/user/{userId}/plugins/<name>`.
- `BundledPluginsAreTestedTest`: every plugin with a `backend/` has at
  least one `*Test.php` in its folder under `backend/tests/Plugin/`.

## Contributing a plug adapter

A **plug** is a capability slot with interchangeable providers. A plugin can
contribute an adapter to one of these ports:

| Port         | Interface                                             | Registry               |
| ------------ | ---------------------------------------------------- | ---------------------- |
| `extraction` | `App\Plug\Extraction\ContentExtractorInterface`      | `ExtractionRegistry`   |
| `web_search` | `App\Plug\WebSearch\WebSearchProviderInterface`      | `WebSearchRegistry`    |
| `rerank`     | `App\Plug\Rerank\RerankProviderInterface`            | `RerankRegistry`       |

Steps:

1. **Pick the port** and implement its interface from `backend/src/Plug/<Port>/`
   in a class under your plugin's own namespace.
2. **Return a complete `PlugDescriptor`** from `descriptor()`: `key`, `label`,
   `docsUrl`, `requiredSettings`, sovereignty (`self-hosted` / `eu` / `us_cloud`)
   and your `pluginId` (so the admin UI can show "from plugin X").
3. **Secrets** go through `App\Plug\PlugKeyStore`: read with
   `getKey('<key>')`, declare `"plug_keys"` in the manifest `permissions`, and
   never read an env var directly or log the key. Your adapter's key is
   automatically allowed once it is declared in `provides.plugs`.
4. **`health()` must be cheap, config-only, and never throw** — a missing key
   or URL returns `PlugHealth::unavailable('<reason>')`. Do not do live I/O
   here: chat search calls `health()` on every request. For a live
   reachability / credential check (admin badges, key verification), also
   implement `App\Plug\WebSearch\WebSearchLiveProbeInterface` (`probe()`).
   Plugins that skip that interface still load; the admin UI then shows
   "Key stored — not verified" instead of a live badge. For the search
   operation itself, return an empty result when there is genuinely nothing
   to return; a transient upstream failure (timeout, HTTP 5xx/429) may throw
   — the registry catches it and falls back to another provider, so a down
   provider never breaks chat or an upload while a recoverable error still
   triggers a retry. A web search adapter's `capabilities()` returns
   `WebSearchCapabilities` with five flags: `freshness`, `country`,
   `language`, `siteFilter`, `fullContent`.

   **Written answers are gone after 6.4.2.** No search ever asked for one,
   so the whole path was removed. An adapter written for 6.4.2 or earlier
   has to drop what it used of it:

   | Removed | What an adapter that still uses it does |
   | ------- | --------------------------------------- |
   | `answer:` in `new WebSearchCapabilities(...)` | Passed by name, `capabilities()` throws. The adapter keeps searching; the admin page lists it without capabilities and the log names it. A sixth flag passed by position is ignored. |
   | `WebSearchQuery::$wantAnswer`, `SearchResultSet::$answer` | Reading one gives nothing and a PHP warning. Where warnings throw (`framework.php_errors.throw`: every debug stack and the test environment), the read throws an `ErrorException` and `search()` fails with it. |
   | `answer:` in `new SearchResultSet(...)` or `SearchResultSet::fromResults(...)` | Passed by name, `search()` throws. Passed by position (a fifth argument to the constructor, a fourth to `fromResults()`), it is ignored. |
   | `ProviderAnswer`, `SearchResult::KIND_ANSWER_CITATION` | `search()` throws: the class and the constant do not exist. |

   A `search()` that throws is caught like any other failure: the registry
   records it and falls back to the other provider, so the adapter answers
   no search until it is updated.
5. **Declare the adapter** in `manifest.json` under `provides.plugs` — the
   backend refuses to boot otherwise:

   ```json
   {
     "id": "serper_search",
     "namespace": "Plugin\\SerperSearch",
     "provides": {
       "plugs": [
         {
           "port": "web_search",
           "class": "Plugin\\SerperSearch\\Plug\\SerperSearchAdapter",
           "key": "serper"
         }
       ]
     },
     "permissions": ["network:google.serper.dev", "plug_keys"]
   }
   ```

   The `class` must live under the plugin `namespace`; the `key` must match your
   adapter's `key()`. Two adapters on the same port may not share a key (prefix
   with the plugin id when in doubt) — a collision is a boot error.
6. **Ship a contract test** under `backend/tests/Plugin/<Namespace>/`
   (see [Checks and tests](#checks-and-tests)).
   `plugins/<id>/backend/tests/` keeps fixtures only — PHPUnit, PHPStan and
   php-cs-fixer already reach the test tree next to the app.
7. **Locales:** a plugin page ships `frontend/locales/{de,en,es,fr,tr}.json`.
   Synaplan loads the active locale (English as fallback) and passes `t(key)`
   and `locale` into `mount`. Keys are the plugin's own. A script outside the
   app, such as the Jitsi loader, fetches
   `/api/v1/plugins/<id>/assets/locales/<lang>.json`.
8. **Checks.** Plugin PHP and JavaScript are inside the app's gate, with
   PHPStan findings fixed in the plugin. Which job runs what is in
   [Checks and tests](#checks-and-tests).

See `plugins/serper_search/` for a complete, minimal reference: one manifest,
one adapter, a pure result mapper, and a fixture. Its behavioural contract is
exercised by `backend/tests/Plugin/SerperSearch/SerperSearchAdapterTest.php`.
