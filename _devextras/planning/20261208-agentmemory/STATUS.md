# AgentMemory — STATUS

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk is an entry
here, not a chat message. Numbers come from commands, with the command next
to them.

| Step | State | PR | Notes |
| ---- | ----- | -- | ----- |
| AM0 | spike done 2026-12-08; §0 open | — | W1, W2 and W3 below |
| AM1 | not started | — | waits for §0 #1–#3, #8 |
| AM2 | not started | — | |
| AM3 | not started | — | |
| AM4 | not started | — | |
| AM5 | not started | — | |
| AM6 | not started | — | |
| AM7a | not started | — | |
| AM7b | not started | — | |
| AM8 | not started | — | synaplan-docs |
| AM9 | not started | — | synaplan-charts |
| AM10 | waits for §0 #2 | — | |
| AM11 | later | — | |
| AM12 | later | — | |

## W1 — local install, 2026-12-08

WSL2, Node 24.22.2, npm 11.19.1. AgentMemory 0.9.35 from npm, keyless (no
LLM, no embeddings). The secret stayed in `~/.agentmemory/secret` (mode 0600)
and was read into a shell variable, never printed.

| Check | Command | Result |
| ----- | ------- | ------ |
| Start | `CI=1 npx -y @agentmemory/agentmemory@latest --data-dir ~/.local/share/agentmemory` | iii 0.25.1 installed into `~/.agentmemory/bin`; REST 3111, viewer 3113, engine 49134, all on 127.0.0.1; ready after 29 s |
| Liveness | `curl http://127.0.0.1:3111/agentmemory/livez` | `{"service":"agentmemory","status":"ok",…}` |
| Status | `GET /agentmemory/status` with the bearer | health `healthy`; embeddings `none`, LLM `noop`; one warning, "No capture has been observed yet" |
| Viewer | `curl -o /dev/null -w '%{http_code}' http://127.0.0.1:3113/` | 200 |
| Two scopes | `POST /agentmemory/remember` with `agentId` `user-a` and `user-b`, then `POST /agentmemory/smart-search` | With `agentId: "user-a"`, only user-a's entry, also for a query that matched both texts. Without `agentId`, both |
| List | `GET /agentmemory/memories?agentId=user-a` | keys `limit`, `memories`, `nextCursor`, `offset`, `total`; one entry |
| MCP tools | `GET /agentmemory/mcp/tools` | 48 tools |
| Delete | `POST /agentmemory/forget` with `{"memoryId": …}` | `{"deleted":1,…}`. `{"ids": […]}` is refused ("sessionId or memoryId is required"); `DELETE /agentmemory/governance/memories` needs `memoryIds` |
| Context | `POST /agentmemory/context` | refused without `sessionId` and `project` |
| Cleanup | both probes forgotten | `GET /agentmemory/memories` → `total 0` |

## W2 — console spike, 2026-12-08

A throwaway compose project `amspike` in `/tmp`, published on
`127.0.0.1:18080` only, removed afterwards (`docker compose down -v`, image
removed, folder deleted). Image
`ghumarerohit/agentmemory:0.9.35@sha256:f544ccb019c8d6bd84b1a2d76032396ebb62bd29b87356cced27508ecc8d88d4`,
`caddy:2-alpine` as the stand-in for Synaplan's edge. The secret came from
`openssl rand -hex 32` into a local `.env` and was never printed.

```yaml
name: amspike
services:
  agentmemory:
    image: ghumarerohit/agentmemory:0.9.35@sha256:f544ccb019c8d6bd84b1a2d76032396ebb62bd29b87356cced27508ecc8d88d4
    environment:
      AGENTMEMORY_SECRET: ${AGENTMEMORY_SECRET}
      AGENTMEMORY_VIEWER_HOST: 0.0.0.0
      VIEWER_ALLOWED_HOSTS: agentmemory:3113
      III_TELEMETRY_ENABLED: "false"
    volumes:
      - amdata:/data
  edge:
    image: caddy:2-alpine
    depends_on: [agentmemory]
    environment:
      AGENTMEMORY_SECRET: ${AGENTMEMORY_SECRET}
    ports:
      - "127.0.0.1:18080:80"
    volumes:
      - ./Caddyfile:/etc/caddy/Caddyfile:ro
volumes:
  amdata: {}
```

The `:8081` site stands in for Synaplan's authorize endpoint; `/login-stub`
stands in for the sign-in.

```
{
	admin off
}
:80 {
	handle /login-stub {
		header Set-Cookie "access_token=admin-session; Path=/; HttpOnly; SameSite=Lax"
		redir * /agentmemory/viewer 302
	}
	handle /agentmemory/* {
		forward_auth 127.0.0.1:8081 {
			uri /authorize
		}
		reverse_proxy agentmemory:3113 {
			header_up Host agentmemory:3113
			header_up Authorization "Bearer {env.AGENTMEMORY_SECRET}"
			header_up -Origin
			header_up -Cookie
			flush_interval -1
		}
	}
	respond "Synaplan stand-in" 200
}
:8081 {
	bind 127.0.0.1
	@nosession not header Cookie *access_token=admin-session*
	respond @nosession 401
	@unsafe expression `{header.X-Forwarded-Method} in ["POST","PUT","PATCH","DELETE"] && {header.Sec-Fetch-Site} != "same-origin"`
	respond @unsafe 403
	respond 204
}
```

First start (`docker compose logs agentmemory`): the engine was ready after
2.0 s, then `http 0.22.8 installing api.workers.iii.dev/http@0.22.8` and
`state 0.22.22 installing api.workers.iii.dev/state@0.22.22`. Health
`healthy`. `docker stats`: 175.9 MiB. `du -sh /data`: 28M.

| # | Request (`curl` to `127.0.0.1:18080` unless noted) | Result |
| - | -------------------------------------------------- | ------ |
| 1 | `GET /agentmemory/viewer`, no cookie | 401 |
| 2 | `GET /agentmemory/viewer`, session cookie | 200 |
| 3 | `GET /agentmemory/livez`, session cookie | 200 |
| 4 | `GET /agentmemory/memories?agentId=user:1`, session cookie | 200 |
| 5 | `POST /agentmemory/remember`, session cookie, `Sec-Fetch-Site: same-origin`, `Origin: http://127.0.0.1:18080` | 201 |
| 6 | The same with `Sec-Fetch-Site: cross-site`, `Origin: https://evil.example` | 403 |
| 7 | `POST /agentmemory/smart-search` for `user:1` | the entry from #5 |
| 8 | `GET /agentmemory/viewer/events` for 4 s | `: connected`, then `counts.changed` events |
| 9 | From the edge container: `wget http://agentmemory:3113/agentmemory/memories` without the bearer | 401 |
| 10 | From the edge container: the viewer with `Host: evil:3113` | 403 |
| 11 | From the edge container: `GET agentmemory:3111/agentmemory/health` with the bearer | 200 |
| 12 | From the edge container: `GET agentmemory:3111/agentmemory/memories` without the bearer | 401 |
| 13 | Caddy's proxy log line for #8 (written when `curl` hung up) | `"Authorization":["REDACTED"]` |

Browser walk: `http://localhost:18080/login-stub` redirected to
`/agentmemory/viewer#dashboard`. The Overview loaded and showed *LIVE*. No
secret form (`#viewer-auth` not open), no token in session or local storage.
The Memories tab listed the entry from #5 with project `synaplan` and agent
`@user:1`.

Search shapes for the same query: `POST /agentmemory/smart-search` returned
`mode: compact` with the keys `layer`, `memoryType`, `obsId`, `score`,
`sessionId`, `timestamp`, `title`, `type`. `POST /agentmemory/search` returned
`format: full`; each result holds an `observation` with `agentId`, `concepts`,
`facts`, `files`, `id`, `importance`, `memoryType`, `narrative`, `sessionId`,
`timestamp`, `title` and `type`, plus the fields `excluded_by_budget`,
`excluded_results` and `matched_count`.

## W3 — a server that already runs, 2026-12-08

The W1 server, still running on the host and bound to `127.0.0.1` (3111 and
3113), was called from a throwaway container with the backend's mapping
`--add-host host.docker.internal:host-gateway` (`docker-compose.yml`, backend
`extra_hosts`). Docker Desktop resolved `host.docker.internal` to
`fdc4:f303:9324::254`. The secret came from `~/.agentmemory/secret` through a
temporary env file (mode 0600, deleted afterwards) and was never printed.

| Request from the container | Result |
| -------------------------- | ------ |
| `GET http://host.docker.internal:3111/agentmemory/livez` | 200, `{"service":"agentmemory","status":"ok",…}` |
| `GET …:3111/agentmemory/health` with the bearer | 200 |
| `GET …:3111/agentmemory/health` without the bearer | 401 |
| `GET http://host.docker.internal:3113/agentmemory/viewer` (Host as dialed) | 403 |
| `GET …:3113/agentmemory/memories` with `Host: localhost:3113`, no bearer | 200 (a loopback viewer adds the secret itself) |

Not tried here: a Linux Docker host, where a server bound to `127.0.0.1` is
expected not to be reachable from containers (plan §9 U9).
