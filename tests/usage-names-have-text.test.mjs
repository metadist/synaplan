/**
 * The usage pages (`/statistics`, the admin overview, the limit notice) turn
 * the names the backend writes into `BUSELOG` into words:
 * `config.usage.actions.*` for the action, `config.usage.sources.*` for the
 * channel. A name without a text reaches people as `AI_FACADE` or
 * `CHAT_PIPELINE_SHARED`.
 *
 * The names are plain strings in many writers, so this reads them from the
 * backend source. Every rule below has to find something: a writer that
 * moves takes its rule along instead of leaving a hole.
 *
 * A name that reaches a writer through a variable is not seen here. Give its
 * source a rule of its own, as the tools and live voice have.
 *
 * Run it with: node --test tests/usage-names-have-text.test.mjs
 */
import assert from "node:assert/strict";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const read = (path) => readFileSync(join(root, path), "utf8");

const LOCALES = ["en", "de", "es", "fr", "tr"];
const ACTION_ENUM = "backend/src/AI/Pipeline/AiAction.php";
const ACTION_KINDS = "backend/src/Service/Usage/UsageKind.php";
const STREAM_CALLER = "backend/src/Service/Chat/Stream/StreamCaller.php";
const CAPABILITIES = "backend/src/AI/Pipeline/AiCapability.php";
const LIVE_VOICE = "backend/src/Service/Voice/VoiceLiveUsageService.php";
const TOOL_INVOKER = "backend/src/Service/Tool/Execution/ToolInvoker.php";
const TOOL_SOURCES = "backend/src/Service/Tool/ToolSource.php";
const GUARD_CHANNELS = "backend/src/Service/Guard/GuardChannel.php";

/** Files that write a usage row or hand one its names. */
const WRITER =
  /LegacyUsageWriter|recordUsage\(|recordFileAnalysisOnce|BUSELOG|usage_?source|FacadeMeteredChat|class (?:NativeToolRegistry|MessagesUsageRow)/i;

const ACTIONS_IN_WRITERS = [
  /LegacyUsageWriter::record\(\s*[^,]+,\s*[^,]+,\s*'(\w+)'/g,
  // Upper case only: the media service has a method of the same name that takes a type.
  /->recordUsage\(\s*\$[\w>()-]+,\s*'([A-Z_]+)'/g,
  /'usage_action' => '(\w+)'/g,
  /const (?:\w+_)?ACTION = '([A-Z_]+)'/g,
];

const SOURCES_IN_WRITERS = [
  /'source' => '([A-Z]\w+)'/g,
  /'usage_?[sS]ource' => '(\w+)'/g,
  /USAGE_SOURCE => '(\w+)'/g,
  /private const USAGE_SOURCE = '(\w+)'/g,
  /FacadeMeteredChat::messages\(\s*(?:[^,()[\]]+|\[[^\]]*\]),\s*'(\w+)'/g,
  /(?:->record|recordToolUsage)\(\s*\$user,\s*'([A-Z_]+)'/g,
  /\$metadata\['source'\] = [^;]*: '(\w+)'/g,
  /'(CHAT_PIPELINE_\w+)'/g,
];

/** The guard names its calls, but writes their row itself, under the channel. */
const NEVER_WRITTEN = new Set(["SORTER"]);

const php = readdirSync(join(root, "backend/src"), { recursive: true })
  .filter((file) => file.endsWith(".php"))
  .map((file) => read(join("backend/src", file)));
const writers = php.filter((code) => WRITER.test(code));

function collect(patterns, files = writers) {
  return patterns.flatMap((pattern) => {
    const names = files
      .flatMap((code) => [...code.matchAll(pattern)].map((match) => match[1]))
      .filter((name) => !NEVER_WRITTEN.has(name));
    assert.ok(
      names.length > 0,
      `${pattern} finds no name in backend/src any more`,
    );
    return names.map((name) => name.toLowerCase());
  });
}

function namesIn(path, block, name) {
  const body = read(path).match(block);
  assert.ok(body, `${block} not found in ${path}`);
  const names = [...body[1].matchAll(name)].map((match) =>
    match[1].toLowerCase(),
  );
  assert.ok(names.length > 0, `${name} matches nothing in ${path}`);
  return names;
}

function actions() {
  return new Set([
    ...collect(ACTIONS_IN_WRITERS),
    ...namesIn(
      ACTION_ENUM,
      /enum AiAction[^{]*\{(.*)\}/s,
      /case \w+ = '(\w+)'/g,
    ),
    ...namesIn(ACTION_KINDS, /BY_ACTION = \[(.*?)\];/s, /'(\w+)' =>/g),
    // A failed call is logged under the name of its capability.
    ...namesIn(
      CAPABILITIES,
      /function healthCapability\(\)[^{]*\{(.*?)\n    \}/s,
      /=> '(\w+)'/g,
    ),
  ]);
}

/** Names the invoker gives a tool: its own word, or the source's value. */
function toolSources() {
  const invoker = read(TOOL_INVOKER).match(
    /details\['usageSource'\][^;]*match \(\$tool->source\) \{(.*?)\}/s,
  );
  assert.ok(
    invoker,
    `the usage source of a tool is not found in ${TOOL_INVOKER}`,
  );
  const own = new Map(
    [...invoker[1].matchAll(/ToolSource::(\w+) => '(\w+)'/g)].map((match) => [
      match[1],
      match[2],
    ]),
  );
  assert.ok(
    own.size > 0,
    `no tool source has a name of its own in ${TOOL_INVOKER}`,
  );
  const cases = [...read(TOOL_SOURCES).matchAll(/case (\w+) = '(\w+)'/g)];
  assert.ok(cases.length > 0, `no case found in ${TOOL_SOURCES}`);
  return cases.map(([, name, value]) => (own.get(name) ?? value).toLowerCase());
}

function sources() {
  return new Set([
    ...collect(SOURCES_IN_WRITERS),
    ...collect([/setMeta\('channel', '(\w+)'\)/g], php),
    ...namesIn(
      STREAM_CALLER,
      /function source\(\): string\s*\{(.*?)\n    \}/s,
      /=> '(\w+)'/g,
    ),
    ...toolSources(),
    ...namesIn(
      LIVE_VOICE,
      /function client\(string \$client\)[^{]*\{(.*?)\n    \}/s,
      /'(\w+)'/g,
    ),
    ...namesIn(
      GUARD_CHANNELS,
      /enum GuardChannel[^{]*\{(.*)\}/s,
      /case \w+ = '(\w+)'/g,
    ),
  ]);
}

function missing(names, block) {
  return LOCALES.flatMap((locale) => {
    const usage = JSON.parse(
      read(`frontend/src/i18n/locales/${locale}/config.json`),
    ).config.usage;
    return [...names]
      .filter((name) => !usage[block][name])
      .sort()
      .map((name) => `${locale}/config.json: config.usage.${block}.${name}`);
  });
}

test("every usage action has a text in every locale", () => {
  assert.deepEqual(missing(actions(), "actions"), []);
});

test("every usage source has a text in every locale", () => {
  assert.deepEqual(missing(sources(), "sources"), []);
});
