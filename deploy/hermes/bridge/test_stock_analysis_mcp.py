"""Tests for the read-only stock analysis MCP adapter (ADR-0023). python3 -m unittest discover -s deploy/hermes/bridge"""

from __future__ import annotations

import json
import os
import subprocess
import sys
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from typing import Any, Dict, List

sys.path.insert(0, str(Path(__file__).parent))
import stock_analysis_mcp as bridge  # noqa: E402

ASSESSMENT = {
    "strategy_version": "swing-v2",
    "status": "POTENTIAL_BUY",
    "score": 100,
    "eligibility": {"code": "ASII", "source_time": "2026-11-27T09:00:00+07:00", "latest_close": 5750.0,
                    "average_traded_value20": 2.5e11, "eligible": True, "reasons": [], "provider": "yahoo"},
    "components": [{"code": "PRICE_ABOVE_EMA200", "met": True, "points": 34, "maximum_points": 34}],
    "trade_plan": {"plan_version": "breakout-plan-v1", "entry_lower": 5750.0, "entry_upper": 5750.0, "invalidation": 5450.0,
                   "target": 6350.0, "risk_per_share": 300.0, "reward_per_share": 600.0, "risk_reward_ratio": 2.0},
    "source_check": {"policy_version": "source-conflict-v1", "passed": True, "reasons": [], "checked_at": "2026-11-29T10:00:00Z"},
}


class FakeInvest(BaseHTTPRequestHandler):
    requests: List[Dict[str, Any]] = []
    reply: Dict[str, Any] = {"status": 200, "body": {}}

    def _record(self) -> None:
        FakeInvest.requests.append({"method": self.command, "path": self.path})
        payload = json.dumps(FakeInvest.reply["body"]).encode()
        self.send_response(FakeInvest.reply["status"])
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    do_GET = _record  # noqa: N815
    do_POST = _record  # noqa: N815

    def log_message(self, *args: Any) -> None:
        pass


def _text(result: Dict[str, Any]) -> Dict[str, Any]:
    return json.loads(result["content"][0]["text"])


class StockAdapterTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.server = HTTPServer(("127.0.0.1", 0), FakeInvest)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.url = f"http://127.0.0.1:{cls.server.server_port}"

    @classmethod
    def tearDownClass(cls) -> None:
        cls.server.shutdown()

    def setUp(self) -> None:
        FakeInvest.requests = []
        FakeInvest.reply = {"status": 200, "body": ASSESSMENT}
        os.environ["INVEST_API_URL"] = self.url
        for name in ("HTTP_PROXY", "HTTPS_PROXY", "http_proxy", "https_proxy"):
            os.environ.pop(name, None)

    def test_lists_exactly_the_four_read_tools(self) -> None:
        listed = bridge.handle({"jsonrpc": "2.0", "id": 1, "method": "tools/list"})["result"]["tools"]
        self.assertEqual({tool["name"] for tool in listed},
                         {"analyze_stock", "get_top_candidates", "get_signal_history", "get_paper_portfolio", "plan_trade"})

    def test_analysis_is_a_get_with_v2_default_trimmed_and_labelled_shadow(self) -> None:
        result = bridge.call_invest("analyze_stock", {"symbol": "asii"})

        self.assertFalse(result["isError"])
        self.assertEqual(FakeInvest.requests, [{"method": "GET", "path": "/api/v1/stocks/ASII/analysis?strategy_version=swing-v2"}])
        body = _text(result)
        self.assertIn("Bukan rekomendasi", body["notice"])
        self.assertEqual(body["data"]["trade_plan"]["invalidation"], 5450.0)
        self.assertEqual(body["data"]["source_check"], {"passed": True, "reasons": []})
        self.assertNotIn("provider", json.dumps(body["data"]["components"]))

    def test_watch_levels_pass_through_unchanged(self) -> None:
        trigger = {"close_above": 5875.0, "volume_at_least": 72000000.0, "ema200": 5400.0, "atr14": 110.0,
                   "stop_if_triggered_at_level": 5655.0}
        FakeInvest.reply = {"status": 200, "body": {**ASSESSMENT, "status": "WATCH", "score": 67, "trade_plan": None,
                                                    "source_check": None, "breakout_trigger": trigger}}

        data = _text(bridge.call_invest("analyze_stock", {"symbol": "ASII"}))["data"]

        self.assertEqual(data["breakout_trigger"], trigger)
        self.assertIsNone(data["trade_plan"])

    def test_invalid_arguments_never_reach_the_api(self) -> None:
        for tool, arguments in (
            ("analyze_stock", {"symbol": "../ready"}),
            ("analyze_stock", {"symbol": "BBCA1"}),
            ("analyze_stock", {"symbol": "BBCA", "strategy_version": "swing-v9"}),
            ("get_top_candidates", {"scope": "everything"}),
            ("get_signal_history", {"days": 0}),
            ("get_signal_history", {"days": True}),
            ("plan_trade", {"symbol": "DEWA", "risk_idr": -1}),
            ("plan_trade", {"symbol": "DEWA", "entry": "266"}),
            ("plan_trade", {"symbol": "../x"}),
        ):
            with self.subTest(tool=tool, arguments=arguments):
                self.assertTrue(bridge.call_invest(tool, arguments)["isError"])
        self.assertEqual(FakeInvest.requests, [])

    def test_candidates_are_summarized_instead_of_listing_the_whole_universe(self) -> None:
        FakeInvest.reply = {"status": 200, "body": {
            "previous_scanned_at": "2026-11-28T09:30:00Z",
            "current": {"scanned_at": "2026-11-29T09:30:00Z", "strategy_version": "swing-v2", "universe_version": "idx-universe-v1",
                        "requested_symbols": [f"S{i:03d}" for i in range(944)], "excluded": [{}] * 900, "failures": [{}] * 25,
                        "candidates": [{"rank": 1, "assessment": ASSESSMENT}]},
            "changes": [{"code": "ASII", "reasons": ["STATUS_CHANGED"], "previous_status": "WATCH", "current_status": "POTENTIAL_BUY"}],
            "alert_events": [{"code": "ASII", "source_time": "2026-11-27T09:00:00+07:00", "invalidation": 5450.0, "delivery": {"status": "READY"}}],
        }}

        data = _text(bridge.call_invest("get_top_candidates", {}))["data"]

        self.assertEqual(FakeInvest.requests[0]["path"], "/api/v1/scans/latest?universe_version=idx-universe-v1")
        self.assertEqual(data["counts"], {"requested": 944, "ranked": 1, "excluded": 900, "failures": 25})
        self.assertEqual(data["candidates"][0]["code"], "ASII")
        self.assertEqual(data["new_events"][0]["delivery"], "READY")
        self.assertNotIn("S001", json.dumps(data))

    def test_watchlist_scope_and_history_and_portfolio_paths(self) -> None:
        FakeInvest.reply = {"status": 200, "body": {"current": {}}}
        bridge.call_invest("get_top_candidates", {"scope": "watchlist"})
        bridge.call_invest("get_signal_history", {"days": 7})
        bridge.call_invest("get_paper_portfolio", {})
        self.assertEqual([r["path"] for r in FakeInvest.requests],
                         ["/api/v1/scans/latest", "/api/v1/signals/history?days=7", "/api/v1/paper/portfolio"])
        self.assertEqual({r["method"] for r in FakeInvest.requests}, {"GET"})

    def test_plan_trade_is_a_get_with_only_the_given_numbers(self) -> None:
        FakeInvest.reply = {"status": 200, "body": {"code": "DEWA", "entry": 266.0, "entry_source": "live", "stop": 224.0,
                                                    "target": 350.0, "lots": 116, "notes": [], "notice": "Kalkulator",
                                                    "price": {"last_price": 266, "data_time": "16:14:56", "provider": "arjum"}}}

        data = _text(bridge.call_invest("plan_trade", {"symbol": "dewa", "risk_idr": 500000}))["data"]
        bridge.call_invest("plan_trade", {"symbol": "DEWA", "entry": 140, "risk_idr": 500000})

        self.assertEqual([r["path"] for r in FakeInvest.requests],
                         ["/api/v1/stocks/DEWA/plan?risk_idr=500000", "/api/v1/stocks/DEWA/plan?risk_idr=500000&entry=140"])
        self.assertEqual({r["method"] for r in FakeInvest.requests}, {"GET"})
        self.assertEqual((data["stop"], data["lots"], data["price"]["data_time"]), (224.0, 116, "16:14:56"))
        self.assertNotIn("provider", data["price"])

    def test_maps_an_api_refusal_to_a_readable_tool_error(self) -> None:
        FakeInvest.reply = {"status": 503, "body": {"detail": {"code": "DATABASE_REQUIRED", "message": "Paper trading needs the database"}}}
        result = bridge.call_invest("get_paper_portfolio", {})
        self.assertTrue(result["isError"])
        self.assertEqual(_text(result)["code"], "DATABASE_REQUIRED")

    def test_reports_missing_configuration_and_an_unreachable_api(self) -> None:
        os.environ.pop("INVEST_API_URL")
        self.assertIn("INVEST_API_URL", _text(bridge.call_invest("get_paper_portfolio", {}))["error"])
        os.environ["INVEST_API_URL"] = "http://127.0.0.1:9"
        self.assertEqual(_text(bridge.call_invest("get_paper_portfolio", {}))["error"], "Prasetya Invest tidak dapat dihubungi.")

    def test_rejects_unknown_tools_and_methods_and_ignores_notifications(self) -> None:
        self.assertEqual(bridge.handle({"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": "scan_market"}})["error"]["code"], -32602)
        self.assertEqual(bridge.handle({"jsonrpc": "2.0", "id": 3, "method": "resources/list"})["error"]["code"], -32601)
        self.assertIsNone(bridge.handle({"jsonrpc": "2.0", "method": "notifications/initialized"}))

    def test_speaks_newline_delimited_json_rpc_over_stdio(self) -> None:
        messages = [
            {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18"}},
            {"jsonrpc": "2.0", "method": "notifications/initialized"},
            {"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": "analyze_stock", "arguments": {"symbol": "ASII"}}},
        ]
        completed = subprocess.run(
            [sys.executable, "-I", str(Path(__file__).parent / "stock_analysis_mcp.py")],
            input="\n".join(json.dumps(m) for m in messages) + "\n",
            capture_output=True, text=True, timeout=30, env={"INVEST_API_URL": self.url, "PATH": os.environ.get("PATH", "")},
        )
        responses = [json.loads(line) for line in completed.stdout.splitlines()]
        self.assertEqual([r["id"] for r in responses], [1, 2])
        self.assertEqual(responses[0]["result"]["serverInfo"]["name"], "stock-analysis")
        self.assertFalse(responses[1]["result"]["isError"])


if __name__ == "__main__":
    unittest.main()
