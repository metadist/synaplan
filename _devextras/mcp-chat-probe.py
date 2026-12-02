#!/usr/bin/env python3
"""Ask Synaplan's web chat one question several times and count the right answers.

The question goes the way the browser sends it: a person signed in through
Keycloak (the oidc_access_token cookie), a new chat per run, the turn streamed
from POST /api/v1/messages/stream. For every run it prints the plan, each
connected-system step with its state and the arguments it ran with, whether a
step was tried a second time, and the answer. A follow-up can be asked in the
same chat. Compare with _devextras/mcp-tool-loop-probe.mjs, which asks a model
directly with the server's tools.

Needs Python 3.10+, the dev stack with the oidc profile, and a person whose
connection answers the question (docs/DEVELOPMENT.md, "OpenCloud and its MCP
server").

  python3 _devextras/mcp-chat-probe.py --runs 5 --follow-up

Environment (defaults are the dev stack and its test realm):
  SYNAPLAN_API         http://localhost:8000
  KEYCLOAK_TOKEN_URL   http://host.docker.internal:8080/realms/synaplan/protocol/openid-connect/token
  KC_CLIENT_ID / KC_CLIENT_SECRET / KC_USER / KC_PASSWORD
  QUESTION, EXPECT             the question and the words a right answer names, in order
  FOLLOW_UP, FOLLOW_UP_EXPECT  the same for the follow-up
  PROBE_MEMORIES=1             let the turns read the person's memories (off by default)
"""

import argparse
import json
import os
import re
import time
import urllib.parse
import urllib.request

API = os.environ.get("SYNAPLAN_API", "http://localhost:8000")
# The dev Keycloak's plain port: its tokens still name the https issuer
# Synaplan checks, and no self-signed certificate is in the way.
TOKEN_URL = os.environ.get(
    "KEYCLOAK_TOKEN_URL", "http://host.docker.internal:8080/realms/synaplan/protocol/openid-connect/token"
)
QUESTION = os.environ.get(
    "QUESTION", "Which artist has the longest playing time in OpenCloud? Which has the most albums?"
)
EXPECT = os.environ.get("EXPECT", "rammstein,seeed")
FOLLOW_UP = os.environ.get("FOLLOW_UP", "And sorted by playing time?")
FOLLOW_UP_EXPECT = os.environ.get("FOLLOW_UP_EXPECT", "rammstein,creedence")


def sign_in() -> str:
    """A Keycloak access token for Synaplan's client: the dev realm allows the password grant."""
    form = urllib.parse.urlencode(
        {
            "grant_type": "password",
            "client_id": os.environ.get("KC_CLIENT_ID", "synaplan-app"),
            "client_secret": os.environ.get("KC_CLIENT_SECRET", "test-oidc-secret"),
            "scope": "openid profile email",
            "username": os.environ.get("KC_USER", "testuser"),
            "password": os.environ.get("KC_PASSWORD", "testpass123"),
        }
    ).encode()
    request = urllib.request.Request(TOKEN_URL, data=form, headers={"Content-Type": "application/x-www-form-urlencoded"})
    with urllib.request.urlopen(request, timeout=30) as response:
        return json.load(response)["access_token"]


class Chat:
    def __init__(self) -> None:
        self.cookie = f"oidc_access_token={sign_in()}; oidc_provider=keycloak"
        me = self.json("GET", "/api/v1/auth/me")
        self.user_id = int((me.get("user") or me)["id"])

    def json(self, method: str, path: str, body: dict | None = None) -> dict:
        request = urllib.request.Request(
            API + path,
            data=None if body is None else json.dumps(body).encode(),
            method=method,
            headers={"Cookie": self.cookie, "Content-Type": "application/json", "Accept": "application/json"},
        )
        with urllib.request.urlopen(request, timeout=60) as response:
            return json.load(response)

    def new(self, title: str) -> int:
        return int(self.json("POST", "/api/v1/chats", {"title": title})["chat"]["id"])

    def ask(self, chat_id: int, text: str) -> list[dict]:
        body = {"message": text, "userId": str(self.user_id), "chatId": str(chat_id), "language": "en"}
        # Earlier runs leave their answers in the person's memories and digests;
        # a run that recalls them measures the memory, not the connection.
        if os.environ.get("PROBE_MEMORIES") != "1":
            body["disableMemories"] = "1"
        request = urllib.request.Request(
            API + "/api/v1/messages/stream",
            data=json.dumps(body).encode(),
            method="POST",
            headers={"Cookie": self.cookie, "Content-Type": "application/json", "Accept": "text/event-stream"},
        )
        events: list[dict] = []
        with urllib.request.urlopen(request, timeout=600) as response:
            buffer = ""
            for raw in response:
                buffer += raw.decode("utf-8", "replace")
                while "\n\n" in buffer:
                    frame, buffer = buffer.split("\n\n", 1)
                    data = "".join(line[5:].strip() for line in frame.splitlines() if line.startswith("data:"))
                    if data:
                        try:
                            events.append(json.loads(data))
                        except json.JSONDecodeError:
                            pass
        return events


def read(events: list[dict]) -> tuple[str, list[str]]:
    """The answer (the text of the last step that streamed, else the plain reply) and one line per step."""
    chunks: dict[str, list[str]] = {}
    last = ""
    plain: list[str] = []
    steps: list[str] = []
    for event in events:
        status = event.get("status")
        meta = event.get("metadata") or {}
        if status == "plan":
            steps.append("plan " + ", ".join(f"{n.get('node_id')}:{n.get('capability')}" for n in meta.get("plan") or []))
        elif status == "task_chunk":
            chunks.setdefault(str(meta.get("node_id")), []).append(str(meta.get("chunk") or ""))
            last = str(meta.get("node_id"))
        elif status == "data":
            plain.append(str(event.get("chunk") or event.get("message") or ""))
        elif status == "task_update" and meta.get("state") == "running" and meta.get("retrying") is True:
            steps.append(f"{meta.get('node_id')} {meta.get('capability')} asked again")
        elif status == "task_update" and meta.get("state") in ("done", "failed", "skipped", "waiting_approval"):
            line = f"{meta.get('node_id')} {meta.get('capability')} {meta.get('state')}"
            if meta.get("capability") in ("mcp_fetch", "mcp_action"):
                line += f" [{meta.get('query', '')}] {str(meta.get('step_input', ''))[:300]}"
            if meta.get("error"):
                line += f" error: {str(meta['error'])[:200]}"
            steps.append(line)
    answer = "".join(chunks.get(last, [])) if last else "".join(plain)
    return answer, steps


def right(answer: str, expect: str) -> bool:
    """Every expected word is named, in the expected order."""
    text = answer.lower()
    position = 0
    for word in [w.strip().lower() for w in expect.split(",") if w.strip()]:
        found = text.find(word, position)
        if found < 0:
            return False
        position = found + len(word)
    return True


def turn(chat: Chat, chat_id: int, text: str, expect: str, indent: str) -> bool:
    started = time.time()
    answer, steps = read(chat.ask(chat_id, text))
    ok = right(answer, expect)
    print(f"{indent}{'RIGHT' if ok else 'WRONG'} in {time.time() - started:.0f}s: {text}")
    for step in steps:
        print(f"{indent}  {step}")
    flat = re.sub(r"\s+", " ", answer)
    print(f"{indent}  answer: {flat[:500]}")
    return ok


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--runs", type=int, default=1)
    parser.add_argument("--follow-up", action="store_true", help=f"ask {FOLLOW_UP!r} in the same chat")
    options = parser.parse_args()

    chat = Chat()
    first = second = 0
    for run in range(1, options.runs + 1):
        chat_id = chat.new(f"MCP probe {run}")
        print(f"\n===== run {run}, chat {chat_id}")
        first += turn(chat, chat_id, QUESTION, EXPECT, "")
        if options.follow_up:
            second += turn(chat, chat_id, FOLLOW_UP, FOLLOW_UP_EXPECT, "  ")
    print(f"\nright: {first}/{options.runs}" + (f", follow-up {second}/{options.runs}" if options.follow_up else ""))


if __name__ == "__main__":
    main()
