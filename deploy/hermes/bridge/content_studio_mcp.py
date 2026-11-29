#!/usr/bin/env python3
"""Content Studio tools for Hermes Agent, as an MCP stdio server (ADR-0019 §1, phase 4).

Hermes takes custom tools only over MCP; Laravel speaks JSON over HTTP. This adapter mirrors the Laravel tools one to
one and forwards each call with the bearer token. It holds no rule and adds no authority: every check (abilities, run
limits, draft-only writes, the hand-off, brand isolation) stays in Laravel.

Standard library only (Python 3.9+), so it runs from a read-only mount without installing anything.

Environment (from the `env` block of Hermes' config.yaml; stdio servers get a filtered environment):
  CONTENT_STUDIO_URL    e.g. http://host.docker.internal:8000
  CONTENT_STUDIO_TOKEN_FILE  a file holding the token from `php artisan hermes:token` (a Compose secret,
                        /run/secrets/content_studio_token); preferred, so the token stays out of config.yaml
  CONTENT_STUDIO_TOKEN  the token itself, when no file is given; either way never logged or echoed
  CONTENT_STUDIO_ACCESS_FILE  optional; a file with the Cloudflare Access service token for the private route (ADR-0021):
                        line 1 the client id, line 2 the client secret. Set, it is required: a missing or malformed
                        file stops the call instead of sending it without the headers.
  HTTP_PROXY/HTTPS_PROXY  the egress proxy, when Hermes runs behind one

Transport: newline-delimited JSON-RPC 2.0 on stdin/stdout. Diagnostics go to stderr only, without the token.
"""

from __future__ import annotations

import hashlib
import json
import os
import sys
import urllib.error
import urllib.request
import uuid
from typing import Any, Dict, Optional

PROTOCOL_VERSION = "2025-06-18"
SERVER_INFO = {"name": "content-studio", "version": "1.0.0"}
TIMEOUT_SECONDS = 30
# One process serves one Hermes session, so a retried start in this session replays, while a new session starts anew.
SESSION_NONCE = uuid.uuid4().hex

_string = {"type": "string"}
_brand = {"brand_code": {"type": "string", "description": "Brand code, e.g. WEBWORKS."}}
_run = {"agent_run_id": {"type": "string", "description": "The agent_run_id returned by start_agent_run."}}
_fields = {
    "type": "object",
    "description": "Any of the seven content fields; same limits as a person's editor.",
    "properties": {name: _string for name in ("objective", "audience", "brief", "caption", "hashtags", "alt_text", "visual_direction")},
    "additionalProperties": False,
}


def _schema(properties: Dict[str, Any], required: list) -> Dict[str, Any]:
    return {"type": "object", "properties": properties, "required": required, "additionalProperties": False}


# name: (path, sends an Idempotency-Key, description, input schema)
TOOLS: Dict[str, tuple] = {
    "start_agent_run": ("agent-runs", True, "Open an agent run for one brand. Call this first; every write needs its agent_run_id.",
                        _schema({**_brand, "objective": {"type": "string", "maxLength": 500}}, ["brand_code", "objective"])),
    "complete_agent_run": ("tools/complete_agent_run", False, "Close the run with COMPLETED or FAILED and a short outcome.",
                           _schema({**_run, "result": {"type": "string", "enum": ["COMPLETED", "FAILED"]}, "outcome": {"type": "string", "maxLength": 1000},
                                    "spent_usd": {"type": "number", "minimum": 0}, "trace_summary": {"type": "object", "additionalProperties": {"type": "integer"}}},
                                   ["agent_run_id", "result"])),
    "get_brand_profile": ("tools/get_brand_profile", False, "Who the brand is and how it speaks: audience, voice, knowledge, active themes.",
                          _schema({**_brand, **_run}, ["brand_code"])),
    "get_content_rules": ("tools/get_content_rules", False, "The brand rules a draft is checked against: terms, claims, CTAs, hashtags, lengths.",
                          _schema({**_brand, **_run}, ["brand_code"])),
    "get_active_campaigns": ("tools/get_active_campaigns", False, "Campaigns running now or starting within ahead_days.",
                             _schema({**_brand, **_run, "ahead_days": {"type": "integer", "minimum": 0, "maximum": 90}}, ["brand_code"])),
    "get_approved_product_facts": ("tools/get_approved_product_facts", False, "Facts content may state on a day. Never state a price or claim that is not here.",
                                   _schema({**_brand, **_run, "category": _string, "on": {"type": "string", "description": "YYYY-MM-DD"}}, ["brand_code"])),
    "get_recent_content": ("tools/get_recent_content", False, "Recent and planned posts, with from_hermes and writable_by_hermes flags.",
                           _schema({**_brand, **_run, "days": {"type": "integer", "minimum": 1, "maximum": 90}, "include_archived": {"type": "boolean"}}, ["brand_code"])),
    "get_content_performance": ("tools/get_content_performance", False, "Insight summary of published posts over 30 or 90 days.",
                                _schema({**_brand, **_run, "days": {"type": "integer", "enum": [30, 90]}}, ["brand_code"])),
    "find_similar_topics": ("tools/find_similar_topics", False, "Posts whose topic or title matches a topic, to avoid repeats.",
                            _schema({**_brand, **_run, "topic": {"type": "string", "minLength": 2, "maxLength": 200}, "days": {"type": "integer", "minimum": 1, "maximum": 365}},
                                    ["brand_code", "topic"])),
    "get_weekly_planning_constraints": ("tools/get_weekly_planning_constraints", False, "What a plan for one week must respect; there is no post quota.",
                                        _schema({**_brand, **_run, "week_start": {"type": "string", "description": "A Monday, YYYY-MM-DD"}}, ["brand_code", "week_start"])),
    "get_item_draft": ("tools/get_item_draft", False, "One accepted Hermes item: active revision, revision_version, rule findings, and whether you may write.",
                       _schema({**_brand, **_run, "item_id": _string}, ["brand_code", "item_id"])),
    "get_hermes_activity": ("tools/get_hermes_activity", False, "Facts for a report: proposals, entry decisions, and drafts you wrote in the last hours, with links.",
                            _schema({**_brand, **_run, "hours": {"type": "integer", "minimum": 1, "maximum": 168}}, ["brand_code"])),
    "submit_research": ("tools/submit_research", True, "Store one research step: query, summary, and 1-10 sources you already read.",
                        _schema({**_brand, **_run, "query": {"type": "string", "maxLength": 300}, "summary": {"type": "string", "maxLength": 2000},
                                 "sources": {"type": "array", "minItems": 1, "maxItems": 10, "items": _schema(
                                     {"url": _string, "title": {"type": "string", "maxLength": 300}, "summary": {"type": "string", "maxLength": 600},
                                      "published_on": {"type": "string", "description": "YYYY-MM-DD"}}, ["url", "title"])}},
                                ["brand_code", "agent_run_id", "query", "summary", "sources"])),
    "submit_weekly_plan_draft": ("tools/submit_weekly_plan_draft", True, "Propose one week of posts. A person accepts or rejects each entry.",
                                 _schema({**_brand, **_run, "week_start": {"type": "string", "description": "A Monday, YYYY-MM-DD"},
                                          "objective": {"type": "string", "maxLength": 300}, "strategy": {"type": "string", "maxLength": 2000},
                                          "research_run_ids": {"type": "array", "items": _string},
                                          "entries": {"type": "array", "minItems": 1, "maxItems": 14, "items": _schema(
                                              {"planned_at": {"type": "string", "description": "ISO 8601 with offset, inside the week"},
                                               "idea": {"type": "string", "maxLength": 1000}, "theme": _string, "campaign": _string,
                                               "topic": {"type": "string", "maxLength": 80, "description": "Short label, at most 80 characters"},
                                               "rationale": {"type": "string", "maxLength": 500}, "source_urls": {"type": "array", "maxItems": 8, "items": _string}},
                                              ["planned_at", "idea"])}},
                                         ["brand_code", "agent_run_id", "week_start", "objective", "strategy", "entries"])),
    "submit_revision_draft": ("tools/submit_revision_draft", True, "Write copy as a new revision on an item where writable_by_hermes is true.",
                              _schema({**_brand, **_run, "item_id": _string, "revision_version": _string, "fields": _fields, "note": {"type": "string", "maxLength": 500}},
                                      ["brand_code", "agent_run_id", "item_id", "revision_version", "fields"])),
}


def idempotency_key(tool: str, arguments: Dict[str, Any]) -> str:
    """Same call, same key: a model retrying an identical write replays instead of writing twice."""
    scope = arguments.get("agent_run_id") or SESSION_NONCE
    digest = hashlib.sha256(json.dumps([scope, tool, arguments], sort_keys=True, ensure_ascii=False).encode()).hexdigest()

    return f"hermes-{digest[:48]}"


def _token() -> str:
    """The token file wins over the variable; an unreadable file counts as no token, never as an error that echoes it."""
    path = os.environ.get("CONTENT_STUDIO_TOKEN_FILE", "")
    if path:
        try:
            with open(path, encoding="utf-8") as handle:
                return handle.read().strip()
        except OSError as error:
            _log(f"token file unreadable: {type(error).__name__}")
            return ""

    return os.environ.get("CONTENT_STUDIO_TOKEN", "").strip()


def _access_headers() -> Optional[Dict[str, str]]:
    """Cloudflare Access service-token headers, {} when not configured, None when configured but unusable."""
    path = os.environ.get("CONTENT_STUDIO_ACCESS_FILE", "")
    if not path:
        return {}
    try:
        with open(path, encoding="utf-8") as handle:
            lines = [line.strip() for line in handle.read().splitlines() if line.strip()]
    except OSError as error:
        _log(f"access file unreadable: {type(error).__name__}")
        return None
    if len(lines) != 2:
        _log("access file must hold two lines: client id, client secret")
        return None

    return {"CF-Access-Client-Id": lines[0], "CF-Access-Client-Secret": lines[1]}


def call_laravel(tool: str, arguments: Dict[str, Any]) -> Dict[str, Any]:
    path, idempotent, _, _ = TOOLS[tool]
    base = os.environ.get("CONTENT_STUDIO_URL", "").rstrip("/")
    token = _token()
    if not base or not token:
        return _result({"error": "CONTENT_STUDIO_URL dan token Content Studio (CONTENT_STUDIO_TOKEN_FILE atau CONTENT_STUDIO_TOKEN) belum diisi."}, True)

    access = _access_headers()
    if access is None:
        return _result({"error": "Kredensial Cloudflare Access (CONTENT_STUDIO_ACCESS_FILE) tidak terbaca atau formatnya salah."}, True)

    # Cloudflare answers Python's default "Python-urllib" agent with error 1010 (a banned browser signature).
    headers = {"Authorization": f"Bearer {token}", "Accept": "application/json", "Content-Type": "application/json",
               "User-Agent": f"{SERVER_INFO['name']}-mcp/{SERVER_INFO['version']}", **access}
    if idempotent:
        headers["Idempotency-Key"] = idempotency_key(tool, arguments)
    request = urllib.request.Request(f"{base}/api/internal/content/{path}", data=json.dumps(arguments).encode(), headers=headers, method="POST")

    try:
        with urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS) as response:
            status, body = response.status, response.read()
    except urllib.error.HTTPError as error:
        status, body = error.code, error.read()
    except (urllib.error.URLError, TimeoutError, OSError) as error:
        _log(f"{tool}: network error {type(error).__name__}")
        return _result({"error": "Content Studio tidak dapat dihubungi.", "detail": type(error).__name__}, True)

    _log(f"{tool}: HTTP {status}")
    try:
        payload = json.loads(body or b"{}")
    except ValueError:
        return _result({"error": f"Jawaban Content Studio bukan JSON (HTTP {status})."}, True)
    if status >= 400:
        error = payload.get("error") or {}
        return _result({"status": status, "code": error.get("code"), "message": error.get("message"), "fields": error.get("fields") or {}}, True)

    return _result({"data": payload.get("data"), "meta": payload.get("meta") or {}}, False)


def _result(value: Dict[str, Any], is_error: bool) -> Dict[str, Any]:
    return {"content": [{"type": "text", "text": json.dumps(value, ensure_ascii=False)}], "isError": is_error}


def handle(message: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    """One JSON-RPC message in, one response out (None for notifications)."""
    method, message_id = message.get("method"), message.get("id")
    if message_id is None:
        return None  # notifications/initialized and friends need no answer

    if method == "initialize":
        requested = (message.get("params") or {}).get("protocolVersion")
        result: Any = {"protocolVersion": requested or PROTOCOL_VERSION, "capabilities": {"tools": {"listChanged": False}}, "serverInfo": SERVER_INFO}
    elif method == "ping":
        result = {}
    elif method == "tools/list":
        result = {"tools": [{"name": name, "description": spec[2], "inputSchema": spec[3]} for name, spec in TOOLS.items()]}
    elif method == "tools/call":
        params = message.get("params") or {}
        name, arguments = params.get("name"), params.get("arguments") or {}
        if name not in TOOLS:
            return _error(message_id, -32602, f"Unknown tool: {name}")
        if not isinstance(arguments, dict):
            return _error(message_id, -32602, "arguments must be an object")
        result = call_laravel(name, arguments)
    else:
        return _error(message_id, -32601, f"Method not found: {method}")

    return {"jsonrpc": "2.0", "id": message_id, "result": result}


def _error(message_id: Any, code: int, text: str) -> Dict[str, Any]:
    return {"jsonrpc": "2.0", "id": message_id, "error": {"code": code, "message": text}}


def _log(text: str) -> None:
    print(f"[content-studio-mcp] {text}", file=sys.stderr, flush=True)


def main() -> None:
    for line in sys.stdin:
        line = line.strip()
        if not line:
            continue
        try:
            message = json.loads(line)
        except ValueError:
            response: Optional[Dict[str, Any]] = _error(None, -32700, "Parse error")
        else:
            response = handle(message) if isinstance(message, dict) else _error(None, -32600, "Invalid Request")
        if response is not None:
            sys.stdout.write(json.dumps(response, ensure_ascii=False) + "\n")
            sys.stdout.flush()


if __name__ == "__main__":
    main()
