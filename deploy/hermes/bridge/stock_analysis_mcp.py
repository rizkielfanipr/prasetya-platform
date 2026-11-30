#!/usr/bin/env python3
"""Prasetya Invest stock tools for Hermes Agent, as a read-only MCP stdio server (ADR-0023).

Four tools, each one HTTP GET to the invest API. The adapter trims responses to what a chat answer needs and adds no
logic: every price, score, signal, and plan comes from the invest engine. It cannot start a scan or write anything.

Standard library only (Python 3.9+), so it runs from a read-only mount without installing anything.

Environment (from the `env` block of Hermes' config.yaml; stdio servers get a filtered environment):
  INVEST_API_URL          e.g. http://host.docker.internal:8010
  HTTP_PROXY/HTTPS_PROXY  the egress proxy, which allows only GET and HEAD to the invest port

Transport: newline-delimited JSON-RPC 2.0 on stdin/stdout. Diagnostics go to stderr only.
"""

from __future__ import annotations

import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Dict, Optional

PROTOCOL_VERSION = "2025-06-18"
SERVER_INFO = {"name": "stock-analysis", "version": "1.0.0"}
TIMEOUT_SECONDS = 120  # analysis reads full idx history; a cold call can take a while
SYMBOL = re.compile(r"^[A-Za-z]{4}$")
NOTICE = "Mode shadow: backtest belum menunjukkan keunggulan strategi ini. Bukan rekomendasi beli atau jual."


def _schema(properties: Dict[str, Any], required: list) -> Dict[str, Any]:
    return {"type": "object", "properties": properties, "required": required, "additionalProperties": False}


TOOLS: Dict[str, tuple] = {
    "analyze_stock": (
        "Analisis satu saham IDX dari data penutupan terakhir: status, skor, komponen, rencana level, dan cek konflik sumber.",
        _schema(
            {
                "symbol": {"type": "string", "description": "Kode saham 4 huruf, misalnya BBCA."},
                "strategy_version": {"type": "string", "enum": ["swing-v1", "swing-v2"], "description": "Default swing-v2 (breakout)."},
            },
            ["symbol"],
        ),
    ),
    "get_top_candidates": (
        "Hasil scan tersimpan terakhir: kandidat berperingkat, perubahan sejak scan sebelumnya, dan event POTENTIAL_BUY baru.",
        _schema({"scope": {"type": "string", "enum": ["universe", "watchlist"], "description": "universe = seluruh bursa (swing-v2), watchlist = 5 saham starter (swing-v1). Default universe."}}, []),
    ),
    "get_signal_history": (
        "Riwayat event POTENTIAL_BUY beserta status order paper-nya.",
        _schema({"days": {"type": "integer", "minimum": 1, "maximum": 365, "description": "Default 30."}}, []),
    ),
    "plan_trade": (
        "Kalkulator rencana risiko untuk entry pilihan owner (risk-plan-v1): stop, target, lot, modal, rugi maksimal, fee. "
        "Tanpa entry memakai harga live Arjum. Ini kalkulator, bukan sinyal.",
        _schema(
            {
                "symbol": {"type": "string", "description": "Kode saham 4 huruf, misalnya DEWA."},
                "risk_idr": {"type": "number", "exclusiveMinimum": 0, "description": "Batas rugi per trade dalam rupiah, misalnya 500000."},
                "entry": {"type": "number", "exclusiveMinimum": 0, "description": "Harga entry yang dipilih owner; kosong = harga live."},
            },
            ["symbol"],
        ),
    ),
    "get_paper_portfolio": (
        "Portofolio paper trading: posisi HOLD/EXIT, hasil dalam R dan rupiah, dan apakah ledger rekonsiliasi.",
        _schema({}, []),
    ),
}


def _request_path(tool: str, arguments: Dict[str, Any]) -> Optional[str]:
    """The invest API path for a call, or None when the arguments are invalid."""
    if tool == "analyze_stock":
        symbol = str(arguments.get("symbol", "")).strip()
        version = arguments.get("strategy_version", "swing-v2")
        if not SYMBOL.match(symbol) or version not in ("swing-v1", "swing-v2"):
            return None
        return f"/api/v1/stocks/{symbol.upper()}/analysis?strategy_version={version}"
    if tool == "get_top_candidates":
        scope = arguments.get("scope", "universe")
        if scope not in ("universe", "watchlist"):
            return None
        return "/api/v1/scans/latest" + ("?universe_version=idx-universe-v1" if scope == "universe" else "")
    if tool == "get_signal_history":
        days = arguments.get("days", 30)
        if not isinstance(days, int) or isinstance(days, bool) or not 1 <= days <= 365:
            return None
        return "/api/v1/signals/history?" + urllib.parse.urlencode({"days": days})
    if tool == "get_paper_portfolio":
        return "/api/v1/paper/portfolio"
    if tool == "plan_trade":
        symbol = str(arguments.get("symbol", "")).strip()
        query = {}
        for name in ("risk_idr", "entry"):
            value = arguments.get(name)
            if value is None:
                continue
            if isinstance(value, bool) or not isinstance(value, (int, float)) or value <= 0:
                return None
            query[name] = value
        if not SYMBOL.match(symbol):
            return None
        return f"/api/v1/stocks/{symbol.upper()}/plan" + ("?" + urllib.parse.urlencode(query) if query else "")
    return None


def _plan(plan: Optional[Dict[str, Any]]) -> Optional[Dict[str, Any]]:
    if not plan:
        return None
    return {key: plan.get(key) for key in ("plan_version", "entry_lower", "entry_upper", "invalidation", "target", "risk_reward_ratio")}


def _check(check: Optional[Dict[str, Any]]) -> Optional[Dict[str, Any]]:
    return {"passed": check.get("passed"), "reasons": check.get("reasons")} if check else None


def _assessment(a: Dict[str, Any]) -> Dict[str, Any]:
    e = a.get("eligibility") or {}
    return {
        "code": e.get("code"),
        "strategy_version": a.get("strategy_version"),
        "status": a.get("status"),
        "score": a.get("score"),
        "data_date": e.get("source_time"),
        "latest_close": e.get("latest_close"),
        "average_traded_value20_idr": e.get("average_traded_value20"),
        "eligible": e.get("eligible"),
        "exclusion_reasons": e.get("reasons"),
        "components": [{"code": c.get("code"), "met": c.get("met"), "points": c.get("points")} for c in a.get("components") or []],
        "trade_plan": _plan(a.get("trade_plan")),
        "source_check": _check(a.get("source_check")),
        "breakout_trigger": a.get("breakout_trigger"),  # swing-v2 WATCH/AVOID: levels still needed
    }


def trim(tool: str, payload: Dict[str, Any]) -> Dict[str, Any]:
    """Keep what a chat answer needs; the full universe scan alone lists 944 symbols."""
    if tool == "analyze_stock":
        return _assessment(payload)
    if tool == "get_top_candidates":
        current = payload.get("current") or {}
        return {
            "scanned_at": current.get("scanned_at"),
            "previous_scanned_at": payload.get("previous_scanned_at"),
            "strategy_version": current.get("strategy_version"),
            "universe_version": current.get("universe_version"),
            "counts": {
                "requested": len(current.get("requested_symbols") or []),
                "ranked": len(current.get("candidates") or []),
                "excluded": len(current.get("excluded") or []),
                "failures": len(current.get("failures") or []),
            },
            "candidates": [{"rank": c.get("rank"), **_assessment(c.get("assessment") or {})} for c in current.get("candidates") or []],
            "changes": [{"code": c.get("code"), "reasons": c.get("reasons"), "previous_status": c.get("previous_status"),
                         "current_status": c.get("current_status")} for c in payload.get("changes") or []],
            "new_events": [{"code": e.get("code"), "source_time": e.get("source_time"), "invalidation": e.get("invalidation"),
                            "delivery": (e.get("delivery") or {}).get("status")} for e in payload.get("alert_events") or []],
        }
    if tool == "plan_trade":
        price = payload.get("price") or {}
        keep = ("code", "entry", "entry_source", "stop", "target", "atr14", "support20", "resistance20",
                "risk_per_share", "reward_per_share", "risk_reward_after_fees", "risk_idr", "lots",
                "capital_idr", "max_loss_idr", "notes", "notice", "levels_date")
        return {**{k: payload.get(k) for k in keep},
                "price": {k: price.get(k) for k in ("last_price", "source_date", "data_time", "market_state", "quote_age_ms")}
                if price else None}
    return payload


def call_invest(tool: str, arguments: Dict[str, Any]) -> Dict[str, Any]:
    base = os.environ.get("INVEST_API_URL", "").rstrip("/")
    if not base:
        return _result({"error": "INVEST_API_URL belum diisi."}, True)
    path = _request_path(tool, arguments)
    if path is None:
        return _result({"error": "Argumen tidak valid.", "arguments": arguments}, True)

    request = urllib.request.Request(f"{base}{path}", headers={"Accept": "application/json",
                                     "User-Agent": f"{SERVER_INFO['name']}-mcp/{SERVER_INFO['version']}"}, method="GET")
    try:
        with urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS) as response:
            status, body = response.status, response.read()
    except urllib.error.HTTPError as error:
        status, body = error.code, error.read()
    except (urllib.error.URLError, TimeoutError, OSError) as error:
        _log(f"{tool}: network error {type(error).__name__}")
        return _result({"error": "Prasetya Invest tidak dapat dihubungi.", "detail": type(error).__name__}, True)

    _log(f"{tool}: HTTP {status}")
    try:
        payload = json.loads(body or b"{}")
    except ValueError:
        return _result({"error": f"Jawaban Prasetya Invest bukan JSON (HTTP {status})."}, True)
    if status >= 400:
        detail = payload.get("detail")
        detail = detail if isinstance(detail, dict) else {"message": detail}
        return _result({"status": status, "code": detail.get("code"), "message": detail.get("message")}, True)

    return _result({"notice": NOTICE, "data": trim(tool, payload)}, False)


def _result(value: Dict[str, Any], is_error: bool) -> Dict[str, Any]:
    return {"content": [{"type": "text", "text": json.dumps(value, ensure_ascii=False)}], "isError": is_error}


def handle(message: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    """One JSON-RPC message in, one response out (None for notifications)."""
    method, message_id = message.get("method"), message.get("id")
    if message_id is None:
        return None

    if method == "initialize":
        requested = (message.get("params") or {}).get("protocolVersion")
        result: Any = {"protocolVersion": requested or PROTOCOL_VERSION, "capabilities": {"tools": {"listChanged": False}}, "serverInfo": SERVER_INFO}
    elif method == "ping":
        result = {}
    elif method == "tools/list":
        result = {"tools": [{"name": name, "description": spec[0], "inputSchema": spec[1]} for name, spec in TOOLS.items()]}
    elif method == "tools/call":
        params = message.get("params") or {}
        name, arguments = params.get("name"), params.get("arguments") or {}
        if name not in TOOLS:
            return _error(message_id, -32602, f"Unknown tool: {name}")
        if not isinstance(arguments, dict):
            return _error(message_id, -32602, "arguments must be an object")
        result = call_invest(name, arguments)
    else:
        return _error(message_id, -32601, f"Method not found: {method}")

    return {"jsonrpc": "2.0", "id": message_id, "result": result}


def _error(message_id: Any, code: int, text: str) -> Dict[str, Any]:
    return {"jsonrpc": "2.0", "id": message_id, "error": {"code": code, "message": text}}


def _log(text: str) -> None:
    print(f"[stock-analysis-mcp] {text}", file=sys.stderr, flush=True)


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
