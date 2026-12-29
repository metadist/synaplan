# Prompt Caching

Every message runs several model calls: the sorter, often the planner, and
the answer itself. Most of each request repeats the call before it: the
same system prompt, the same thread, one new message at the end. Providers
can serve that repeated part from a prompt cache at a fraction of the input
price. This page describes how Synaplan builds its requests so the cache
hits, which calls carry a cache key, and how to check it on an install.

A broken cache raises no error. The request succeeds and the answer is
right; only the usage counters show the miss. Keep that in mind when you
change prompt assembly, and check the counters (see
[Checking it on an install](#checking-it-on-an-install)).

## How a request is laid out

Providers cache a **prefix**: identical bytes from the start of the
request. The first byte that differs from the previous call ends the cached
part, and everything after it is billed at the full rate. So every request
is ordered from what never changes to what changes on every message:

| Part | Holds | Changes |
| ---- | ----- | ------- |
| Tools | Tool definitions | When the account's tools change |
| System prompt | Base prompt, project instructions, conversation summary, language and rules | When the topic, the settings or the summary change |
| Thread | Earlier messages, replayed from what is stored | Grows by one exchange per message |
| Current message | A `<turn_context>` block, then the person's words, then in the first call of a turn an order to search if the person asked for one | Every message |
| Behind the last message | In the later calls of a chat run: the cost so far while a limit applies, and in a project chat what the project holds now. Not stored | Every call |

The `<turn_context>` block (`App\Service\Prompt\TurnContextBlock`) carries
everything that is looked up for one message: the current date and time,
knowledge-base excerpts, memories, feedback, digests of other chats, web
results, fetched pages, the file list, a quoted excerpt. It goes in front of
the current message only and is never stored, so the next call replays the
plain message and the thread still matches the call before.

The system prompt explains the block once (`TurnContextBlock::systemRule()`):
only the system adds it, the person did not write it, and quoted material
is data, not instructions. The tag is escaped everywhere else
(`TurnContextBlock::escape()`), so a fetched page cannot close the block and
a person cannot type one that passes for the system's.

The same layout applies to:

- **Chat answers** on every channel (web, widget, Telegram, WhatsApp, email,
  the OpenAI-compatible API) and every step of a tool run.
- **The planner** (`TaskPlanner`). Its system prompt holds the capability
  list, the topics, the channels, the date rules (`PlannerTimeRules`) and the
  rule that the last message is the request (`PlannerRequestRule`): the
  thread is replayed as plain turns, and without it a follow-up could be
  planned as the question before it. A message that continues an earlier
  request, such as the time the planner asked for, still plans that request. The clock and the list of files in the
  conversation ride in the turn context of the current message.
- **The sorter** (`MessageSorter`). Its system prompt holds the topic list
  and the connected systems of the account; it has no per-message parts.

## Cache keys

A call that should be cached carries a key in its options
(`App\AI\Provider\PromptCacheKey`). Claude caches nothing without one; on
OpenAI and xAI the key routes the call to the machine that still holds the
prefix.

| Call | Key | No key when |
| ---- | --- | ----------- |
| Chat answer and each step of its run | `PromptCacheKey::forChat($chatId)` | The message has no stored chat (incognito) |
| Sorter | `PromptCacheKey::forChatStep($chatId, PromptCacheKey::STEP_SORT)` | No stored chat, eval commands |
| Planner and its retry | `PromptCacheKey::forChatStep($chatId, PromptCacheKey::STEP_PLAN)` | No stored chat |
| Lead of a research run, each turn | `PromptCacheKey::forResearchLead($runId)` | never |
| Other research steps (sorting, planning, reading, writing, checking) | none | always: each call has a prompt of its own |
| Memory extraction, message digest, one-off summaries | none | always (see [Known limits](#known-limits)) |

The sorter and the planner get keys of their own. Their prefixes differ from
the answer's, and OpenAI recommends about 15 requests per minute per key.

**No chat id leaves the installation.** Callers set a readable key such as
`chat-42-plan`. `App\AI\Pipeline\Hook\PromptCacheKeyHook` runs on every call
in the AI pipeline and replaces it with `PromptCacheKey::opaque()`: `pc_`
followed by 32 hex characters of an HMAC-SHA256 of the readable key under
`APP_SECRET`. The same chat always gets the same value, and the value cannot
be turned back into the chat id. Rotating `APP_SECRET` changes every value;
each chat then misses the cache once and caches again.

## Per provider

| Provider | How it caches | What Synaplan sends |
| -------- | ------------- | ------------------- |
| Anthropic | Only at explicit `cache_control` breakpoints, at most four per request | `AnthropicPromptCache` marks up to four: the last tool, the system prompt, the end of the thread, and the end of the request when the call may continue as a tool loop. 5-minute TTL. |
| OpenAI | Automatically, on prefixes of 1,024 tokens and more | `prompt_cache_key` (opaque) |
| xAI | Automatically | `prompt_cache_key` (opaque) |
| Groq and other chat-completions providers | Automatically, where the provider supports it | Nothing extra; the stable layout is what makes it hit |
| Google | Automatically (implicit caching), on prefixes above the model's minimum | Nothing extra; the stable layout is what makes it hit. The explicit cache is not used, see below |
| HuggingFace | Depends on the endpoint | Nothing extra; the cached count is read from `prompt_tokens_details` |

### Google: implicit caching only

Decided on 29 December 2026 (decision 5 of #3558): Synaplan relies on Google's
implicit cache and does not use the explicit one.

- **Implicit caching** is on by default for Gemini 2.5 and newer models.
  Google caches the start of a request by itself and reports the tokens it
  read from the cache as `usageMetadata.cachedContentTokenCount`.
  `GoogleUsage` reads that count into `BCACHED_TOKENS`, and the catalog cache
  price discounts them. A request has to reach the model's minimum size
  before anything is cached, and the minimum depends on the generation:
  4,096 input tokens on Gemini 4 and Gemini 3 models, 2,048 on Gemini 2.5
  models (the limits on Google's caching page, read on 29 December 2026).
  The first token that differs between two requests ends the cached part,
  so the layout above (tools, system prompt, thread, the turn context in
  the last user message) is what Google needs as well.
- **The explicit cache** (`cachedContents`) is a stored object that the caller
  creates through its own endpoint, names in each request, and keeps alive
  or deletes. Synaplan would have to create one per chat prefix, track its
  lifetime, and replace it whenever the tools or the system prompt change.
  The implicit cache needs none of that and is fed by the same layout, so
  the explicit cache is out of scope.
- **What is not known:** the share of a Gemini request that comes from the
  cache has not been measured since the layout changed. The one measurement
  (`gemini-3.8-flash`, 0 of 11,915 tokens on a second call) is from before.
  If a measurement on the current layout still shows no cached tokens on
  requests above the minimum, the decision is worth a second look.

Anthropic details that matter when you read the counters:

- A prefix shorter than the model's minimum is simply not cached, with no
  error. The minimum is 512 tokens on the Claude 5.5 family, and 1,024 to
  4,096 tokens on older models.
- A 5-minute cache write costs 1.25 times the input price; a read costs
  0.1 times or less. A hit refreshes the TTL at no cost. A chat that waits
  longer than five minutes between messages pays one write again.
- Search results with citations on change the system prompt on Claude's side.
  The first call that holds them reads the tools and nothing after them.

The cached and written token counts are read for every provider listed above
and billed through `CachePriceResolver`; see
[PRICING_MAINTENANCE.md](PRICING_MAINTENANCE.md) for the cache prices.

## Measured

Dev stack, 15 December 2026. One chat, four follow-up messages five seconds
apart, sorter and planner on `claude-haiku-5-5`, before and after the sorter
and planner were given cache keys:

| Run | Call | Calls | Input tokens | Read from cache | Written to cache | Cost (USD) |
| --- | ---- | ----: | -----------: | --------------: | ---------------: | ---------: |
| Before | Sorting | 4 | 48,137 | 0 | 0 | 0.005321 |
| Before | Planning | 3 | 63,410 | 0 | 0 | 0.006683 |
| After | Sorting | 4 | 48,141 | 35,408 | 12,050 | 0.002436 |
| After | Planning | 3 | 64,298 | 42,240 | 21,244 | 0.003501 |

From the second call on, 97 to 99 percent of each sorting and planning
request came from the cache, and the four messages cost about half as much
including the first write. The same run with the sorter on `gpt-6-luna`
(OpenAI) read 96 to 98 percent from the cache from the second call on; the
planner on `grok-4.7` (xAI) read 57 percent from the third call on.

The lead of a research run, 28 December 2026: three turns (what a standard run
allows) on `claude-sonnet-5-5` with the same scripted search results, before and
after the budget and the plan moved behind the last message:

| Run | Turn | Input tokens | Read from cache | Written to cache | Cost (USD) |
| --- | ---- | -----------: | --------------: | ---------------: | ---------: |
| Before | 1 | 1,898 | 0 | 0 | 0.005176 |
| Before | 2 | 3,319 | 0 | 0 | 0.008128 |
| Before | 3 | 4,740 | 0 | 0 | 0.010990 |
| After | 1 | 1,945 | 0 | 1,941 | 0.007421 |
| After | 2 | 3,369 | 1,795 | 1,513 | 0.007034 |
| After | 3 | 4,790 | 3,308 | 1,421 | 0.005575 |

The three turns cost 18 percent less, the first write and the answers included.

A chat answer that uses a tool, 28 December 2026: web chat outside a project,
before and after the first call of the turn got the citation note of the later
ones:

| Run | Model | Question | Call | Input tokens | Read from cache | Written to cache | Cost (USD) |
| --- | ----- | -------- | ---- | -----------: | --------------: | ---------------: | ---------: |
| Before | `claude-sonnet-5-6` | Picture | 1 | 16,392 | 0 | 16,388 | 0.042318 |
| Before | `claude-sonnet-5-6` | Picture | 2 | 16,894 | 0 | 16,844 | 0.042900 |
| After | `claude-sonnet-5-6` | Picture | 1 | 14,665 | 0 | 14,661 | 0.037170 |
| After | `claude-sonnet-5-6` | Picture | 2 | 15,360 | 14,661 | 697 | 0.005433 |
| After | `gpt-6.1-terra` | Picture | 1 | 9,257 | 0 | 0 | 0.009502 |
| After | `gpt-6.1-terra` | Picture | 2 | 9,837 | 9,254 | 0 | 0.001346 |
| After | `gpt-6.1-terra` | Web search | 1 | 8,769 | 0 | 0 | 0.008924 |
| After | `gpt-6.1-terra` | Web search | 2 | 18,735 | 8,113 | 0 | 0.011333 |
| After | `gpt-6.1-terra` | Web search | 3 | 19,474 | 18,732 | 0 | 0.002124 |

Before, a second call with the prompts of real runs also read nothing on
`gpt-6.1-terra` (0 of 9,159), `gemini-3.8-flash` (0 of 11,915) and
`mistral-5-flash` (0 of 11,723). The rows before and after come from different
accounts and pictures, so compare the shares, not the sizes.

A chat answer that uses a tool in a project chat, 29 December 2026: a project
with instructions, two messages that each made the model list the project's
files, after the instructions kept their place in the system prompt and the
overview moved behind the last message of each later call:

| Model | Message | Call | Input tokens | Read from cache | Written to cache | Cost (USD) |
| ----- | ------: | ---: | -----------: | --------------: | ---------------: | ---------: |
| `claude-sonnet-5-6` | 1 | 1 | 15,675 | 0 | 15,671 | 0.039446 |
| `claude-sonnet-5-6` | 1 | 2 | 15,788 | 14,988 | 628 | 0.003693 |
| `claude-sonnet-5-6` | 2 | 1 | 15,764 | 14,988 | 772 | 0.004017 |
| `claude-sonnet-5-6` | 2 | 2 | 15,899 | 15,146 | 580 | 0.004201 |
| `claude-sonnet-5-6` | 2 | 3 | 16,110 | 15,726 | 211 | 0.004396 |
| `gpt-6.1-terra` | 1 | 1 | 9,564 | 0 | 0 | 0.009634 |
| `gpt-6.1-terra` | 1 | 2 | 9,661 | 0 | 0 | 0.009821 |
| `gpt-6.1-terra` | 2 | 1 | 9,627 | 9,092 | 0 | 0.001085 |
| `gpt-6.1-terra` | 2 | 2 | 9,744 | 9,092 | 0 | 0.001522 |

Before, the second call of such a run read 0 of 17,563 tokens on
`claude-sonnet-5-6` (#4215). The second call of the first message on
`gpt-6.1-terra` read nothing outside a project as well on that day (0 of
8,946; 8,354 of 8,950 from the second message on): see
[Known limits](#known-limits).

## Checking it on an install

Two messages in one chat, then:

```sql
SELECT BID, BACTION, BPROVIDER, BMODEL,
       BPROMPT_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BCOST
FROM BUSELOG
WHERE BUSERID = <user id>
ORDER BY BID DESC
LIMIT 12;
```

From the second message on, `BCACHED_TOKENS` should be most of
`BPROMPT_TOKENS` for `SORTING`, `PLANNING` and the answer. If it stays 0:

- On Anthropic with `BCACHE_CREATION_TOKENS` also 0, the call carried no key
  or the prefix is below the model's minimum.
- If `BCACHE_CREATION_TOKENS` is high on every call, something in the prefix
  changes from call to call. Compare the system prompts of two calls; the
  characterization tests below show how.

## Known limits

- **The planner's capability list on accounts with connected systems.** The
  `mcp_fetch` and `mcp_action` blocks of the capability list depend on the
  message, so for those accounts the planner prefix can end at that list.
- **Platform documentation and the fresh-information note** still go into
  the chat system prompt on the turns that use them.
- **The first step of a multitask run** builds its own prompt and misses the
  cache once.
- **Memory extraction and message digests** carry no key. Their system prompts
  are about 500 and 700 tokens, below the minimum on most Claude models, and
  every call sends new content after them. On the Claude 5.5 family (512-token
  minimum) the digest prompt could be cached; that is a measured follow-up,
  not a default.
- **The current message of a chat run in a project chat.** The first call has
  the project's overview and the sources found in its folder in the turn
  context of the message. The run stores the message without them, so every
  later call reads the tools, the system prompt and the thread from the cache
  and the current message once more.
- **A call that follows another within a few seconds on OpenAI.** In three
  measured chats on `gpt-6.1-terra` (29 December 2026, in a project and outside
  one) the second call of the first message read nothing, and the second call
  of a later message read only what the calls of the message before had
  cached. What a call writes is not readable at once there.
- **The second call of a chat run with a chosen thinking level, on Claude and
  Gemini.** The first call carries the level chosen or preselected in the chat,
  the calls of the run carry none, and both providers key their cache on the
  thinking settings. On Haiku 5.5 and Gemini 3.8 Flash the second call reads
  nothing. On Sonnet 5.6 and Opus 5.6 only the effort differs: in the first turn
  of a chat the second call reads everything, in later turns it reads the tools
  and the system prompt and writes the thread again. Level `low` is the one the
  calls of the run get there, so nothing is lost with it. The third call hits
  again on all of them.
- **The call after the first web search or read page on Claude.** Both reach
  Claude as search results with citations on, so that call reads the tools and
  writes the system prompt and the thread again. In a test with half of the
  prompt in the tools it read 9,617 of 19,747 tokens. The calls after it hit
  again.
- **The lead of a long research run.** Once its tool results pass 60 percent of
  its input budget, older results are cleared turn by turn, and only the part
  before them comes from the cache.
- **Continuations and spoken answers** add a rule to the chat system prompt, so
  a chat that switches between them and normal messages misses the cache once
  per switch.
- **Google's explicit cache** is not used, by decision (see "Google: implicit
  caching only"). Gemini calls on the current layout are not measured yet.

## Rules for prompt code

- Nothing that changes per message goes into a system prompt. Put it into the
  turn context with `TurnContextBlock::render()` and `prependTo()`.
- A run that calls the model several times keeps its system prompt the same from
  call to call. What holds for one call only (the budget left, the plan as it
  stands, the cost so far, an order to search, what the chat's project holds
  now) goes behind the last message and is not stored. See
  `LeadStage::messages()`, `ChatLoopPrompt::withSearchOrder()` and
  `ChatLoopPrompt::projectNow()`. Claude caches whole blocks: there it is a
  block of its own, and `PromptCacheKey::LAST_BLOCK_ONCE` puts the marker before
  it.
- A note behind the last message is named in the chat prompt, or the model
  takes it for the person's words or for foreign text. A run keeps the chat
  prompt of its first call, also through a wait and a deployment: when the
  stored prompt does not name the note, the run keeps the old place
  (`ChatLoopPrompt::projectNow()` returns null, and the system prompt carries
  the project).
- What a run needs in every call stands in its first call too, and one place
  decides on it. See `ChatRunCitationNote`.
- Replay stored text, escaped with `TurnContextBlock::escape()`, never the
  block that went out with an earlier message.
- A new model call that runs on every message gets
  `PromptCacheKey::optionForChatStep()` with a step name of its own.
- A provider adapter reads the key with `PromptCacheKey::from($options)`. It
  never builds a key itself and never logs it.
- A test asserts that the system prompt and the replayed thread are
  byte-identical across two calls of one chat. See
  `ChatPromptCharacterizationTest::testAFollowUpSendsTheSamePrefixAsTheTurnBefore`,
  `TaskPlannerTest::testTheSystemPromptStaysTheSameWhileTheClockRidesOnTheCurrentMessage`,
  `ChatLoopHandOverTest::testTheRunsNextCallStartsWithTheBytesOfTheFirstCall`
  and
  `MessageSorterTest::testTheSortingCallOfAChatCarriesItsOwnCacheKeyAndNoneWithoutAChat`.
