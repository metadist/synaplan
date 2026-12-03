#!/usr/bin/env node
// Asks a model a question with the tools of an MCP server, the way an agent
// would: the model reads every tool's full description and input schema, calls
// tools, reads what comes back (errors too) and tries again. No Synaplan in
// between. It shows what a model can do with a server's tools when nothing is
// cut from them, to compare with what the planner makes of the same question.
//
// Needs Node 20+, an MCP server over streamable HTTP and an Ollama.
//
//   MCP_URL=https://cloud.example.com/mcp \
//   MCP_AUTH='Basic <base64 of user:app token>' \
//   OLLAMA_URL=http://localhost:11434 \
//   MODELS=qwen3.8:27b,gpt-oss:120b \
//   node _devextras/mcp-tool-loop-probe.mjs "Which artist has the longest playing time?"
//
// MCP_AUTH is the whole Authorization header: "Basic ..." with an app token of
// OpenCloud, or "Bearer ..." with an access token issued for the server.
// A local cluster with a self-signed certificate: start Node with
// NODE_EXTRA_CA_CERTS=<the certificate in PEM>, so it is trusted and checked.
// ALL_TOOLS=1 offers the tools that change something as well (default: only
// the ones the server marks readOnlyHint, like the planner's mcp_fetch).

const question = process.argv.slice(2).join(' ').trim();
const { MCP_URL, MCP_AUTH, OLLAMA_URL = 'http://localhost:11434', MODELS = 'qwen3.8:27b' } = process.env;
const maxRounds = Number(process.env.MAX_ROUNDS ?? 8);
const contextSize = Number(process.env.NUM_CTX ?? 32768);

if (!question || !MCP_URL || !MCP_AUTH) {
  console.error('usage: MCP_URL=... MCP_AUTH="Basic ..." [OLLAMA_URL=...] [MODELS=a,b] node mcp-tool-loop-probe.mjs "<question>"');
  process.exit(2);
}

/** One MCP request; the answer comes as JSON or as the last event of a stream. */
async function mcp(method, params) {
  const response = await fetch(MCP_URL, {
    method: 'POST',
    headers: {
      Authorization: MCP_AUTH,
      Accept: 'application/json, text/event-stream',
      'Content-Type': 'application/json',
      'MCP-Protocol-Version': '2025-06-18',
    },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
  });
  const text = await response.text();
  if (!response.ok) {
    throw new Error(`MCP ${method}: HTTP ${response.status} ${text.slice(0, 300)}`);
  }
  const data = (response.headers.get('content-type') ?? '').includes('text/event-stream')
    ? text.split('\n').filter((line) => line.startsWith('data:')).map((line) => line.slice(5).trim()).pop()
    : text;
  const body = JSON.parse(data);
  if (body.error) {
    throw new Error(`MCP ${method}: ${JSON.stringify(body.error).slice(0, 300)}`);
  }
  return body.result;
}

const oneLine = (text, max) => text.replace(/\s+/g, ' ').slice(0, max);

const listed = (await mcp('tools/list', {})).tools;
const tools = process.env.ALL_TOOLS === '1' ? listed : listed.filter((tool) => tool.annotations?.readOnlyHint === true);
const offered = new Set(tools.map((tool) => tool.name));
const definitions = tools.map((tool) => ({
  type: 'function',
  function: { name: tool.name, description: tool.description ?? '', parameters: tool.inputSchema ?? { type: 'object' } },
}));
console.log(`${listed.length} tools, ${tools.length} offered; their full definitions are ${JSON.stringify(definitions).length} characters`);

for (const model of MODELS.split(',').map((name) => name.trim()).filter(Boolean)) {
  const messages = [
    { role: 'system', content: "You answer questions about the user's data. Use the tools to look things up; do not guess." },
    { role: 'user', content: question },
  ];
  const started = Date.now();
  let calls = 0;
  let failed = 0;
  let answered = false;
  console.log(`\n===== ${model}: ${question}`);

  for (let round = 1; round <= maxRounds && !answered; round++) {
    const response = await fetch(`${OLLAMA_URL.replace(/\/+$/, '')}/api/chat`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ model, messages, tools: definitions, stream: false, options: { num_ctx: contextSize } }),
    });
    const answer = await response.json();
    if (!answer.message) {
      console.log(`  the model gave no answer: HTTP ${response.status} ${JSON.stringify(answer).slice(0, 300)}`);
      break;
    }
    if (round === 1) {
      console.log(`  prompt with all tools: ${answer.prompt_eval_count} tokens`);
    }
    messages.push(answer.message);

    const toolCalls = answer.message.tool_calls ?? [];
    if (toolCalls.length === 0) {
      answered = true;
      console.log(`  ANSWER after ${calls} call(s), ${failed} of them refused, ${Math.round((Date.now() - started) / 1000)}s:\n${answer.message.content ?? ''}`);
      break;
    }
    for (const call of toolCalls) {
      calls++;
      // A model may name a tool it was not offered; that call never leaves.
      const result = offered.has(call.function.name)
        ? await mcp('tools/call', { name: call.function.name, arguments: call.function.arguments })
          .catch((error) => ({ isError: true, content: [{ text: String(error.message ?? error) }] }))
        : { isError: true, content: [{ text: `The tool ${call.function.name} is not offered here. Use one of the tools you were given.` }] };
      const text = (result.content ?? []).map((part) => part.text ?? '').join('\n');
      if (result.isError) {
        failed++;
      }
      console.log(`  round ${round} CALL ${call.function.name} ${JSON.stringify(call.function.arguments)}`);
      console.log(`  round ${round} ${result.isError ? 'ERROR' : 'RESULT'} ${oneLine(text, 240)}`);
      messages.push({ role: 'tool', tool_name: call.function.name, content: text.slice(0, 12000) });
    }
  }
  if (!answered) {
    console.log(`  NO ANSWER within ${maxRounds} rounds (${calls} calls, ${failed} refused)`);
  }
}
