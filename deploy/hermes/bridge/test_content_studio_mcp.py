"""Tests for the Content Studio MCP adapter (ADR-0019 §1). Standard library only: python3 -m unittest discover -s deploy/hermes/bridge"""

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
import content_studio_mcp as bridge  # noqa: E402

TOKEN = "01JTESTTOKEN.secret-value-never-shown"
LARAVEL_TOOLS = {
    "start_agent_run", "complete_agent_run", "get_brand_profile", "get_content_rules", "get_active_campaigns", "get_approved_product_facts",
    "get_recent_content", "get_content_performance", "find_similar_topics", "get_weekly_planning_constraints", "get_item_draft", "get_hermes_activity",
    "submit_research", "submit_weekly_plan_draft", "submit_revision_draft",
}


class FakeLaravel(BaseHTTPRequestHandler):
    requests: List[Dict[str, Any]] = []
    reply: Dict[str, Any] = {"status": 200, "body": {"success": True, "data": {"ok": True}, "meta": {}}}

    def do_POST(self) -> None:  # noqa: N802
        length = int(self.headers.get("Content-Length", "0"))
        FakeLaravel.requests.append({"path": self.path, "headers": dict(self.headers), "body": json.loads(self.rfile.read(length) or b"{}")})
        payload = json.dumps(FakeLaravel.reply["body"]).encode()
        self.send_response(FakeLaravel.reply["status"])
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def log_message(self, *args: Any) -> None:
        pass


class AdapterTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.server = HTTPServer(("127.0.0.1", 0), FakeLaravel)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.url = f"http://127.0.0.1:{cls.server.server_port}"

    @classmethod
    def tearDownClass(cls) -> None:
        cls.server.shutdown()

    def setUp(self) -> None:
        FakeLaravel.requests = []
        FakeLaravel.reply = {"status": 200, "body": {"success": True, "data": {"ok": True}, "meta": {}}}
        os.environ.update({"CONTENT_STUDIO_URL": self.url, "CONTENT_STUDIO_TOKEN": TOKEN})
        for name in ("HTTP_PROXY", "HTTPS_PROXY", "http_proxy", "https_proxy", "CONTENT_STUDIO_ACCESS_FILE"):
            os.environ.pop(name, None)

    def call(self, name: str, arguments: Dict[str, Any]) -> Dict[str, Any]:
        response = bridge.handle({"jsonrpc": "2.0", "id": 7, "method": "tools/call", "params": {"name": name, "arguments": arguments}})
        assert response is not None
        return response

    def test_lists_exactly_the_laravel_tools_with_schemas(self) -> None:
        tools = bridge.handle({"jsonrpc": "2.0", "id": 1, "method": "tools/list"})["result"]["tools"]  # type: ignore[index]

        self.assertEqual({tool["name"] for tool in tools}, LARAVEL_TOOLS)
        for tool in tools:
            self.assertEqual(tool["inputSchema"]["type"], "object")
            self.assertFalse(tool["inputSchema"]["additionalProperties"])

    def test_forwards_a_read_with_the_bearer_and_no_idempotency_key(self) -> None:
        result = self.call("get_content_rules", {"brand_code": "WEBWORKS"})["result"]

        sent = FakeLaravel.requests[0]
        self.assertEqual(sent["path"], "/api/internal/content/tools/get_content_rules")
        self.assertEqual(sent["headers"]["Authorization"], f"Bearer {TOKEN}")
        self.assertEqual(sent["headers"]["User-Agent"], "content-studio-mcp/1.0.0")
        self.assertNotIn("Idempotency-Key", sent["headers"])
        self.assertEqual(sent["body"], {"brand_code": "WEBWORKS"})
        self.assertFalse(result["isError"])
        self.assertEqual(json.loads(result["content"][0]["text"])["data"], {"ok": True})

    def test_a_retried_write_sends_the_same_key_and_a_different_write_another(self) -> None:
        arguments = {"brand_code": "WEBWORKS", "agent_run_id": "01RUN", "query": "q", "summary": "s", "sources": [{"url": "https://a.example", "title": "A"}]}
        self.call("submit_research", arguments)
        self.call("submit_research", dict(arguments))
        self.call("submit_research", {**arguments, "query": "lain"})

        keys = [request["headers"]["Idempotency-Key"] for request in FakeLaravel.requests]
        self.assertEqual(keys[0], keys[1])
        self.assertNotEqual(keys[0], keys[2])
        self.assertTrue(keys[0].startswith("hermes-"))

    def test_start_is_keyed_per_session_so_a_new_session_starts_a_new_run(self) -> None:
        arguments = {"brand_code": "WEBWORKS", "objective": "Minggu depan"}
        first = bridge.idempotency_key("start_agent_run", arguments)
        original = bridge.SESSION_NONCE
        try:
            bridge.SESSION_NONCE = "another-session"
            self.assertNotEqual(first, bridge.idempotency_key("start_agent_run", arguments))
        finally:
            bridge.SESSION_NONCE = original
        self.assertEqual(first, bridge.idempotency_key("start_agent_run", arguments))

    def test_maps_a_refusal_to_a_tool_error_the_model_can_read(self) -> None:
        FakeLaravel.reply = {"status": 409, "body": {"success": False, "error": {"code": "ITEM_TAKEN_OVER", "message": "Seseorang sudah menulis.", "fields": {}}}}

        result = self.call("submit_revision_draft", {"brand_code": "WEBWORKS", "agent_run_id": "01RUN", "item_id": "01ITEM", "revision_version": "v", "fields": {"caption": "x"}})["result"]

        self.assertTrue(result["isError"])
        self.assertEqual(json.loads(result["content"][0]["text"])["code"], "ITEM_TAKEN_OVER")

    def test_never_echoes_the_token_and_refuses_without_configuration(self) -> None:
        FakeLaravel.reply = {"status": 401, "body": {"success": False, "error": {"code": "UNAUTHENTICATED", "message": "Token tidak valid.", "fields": {}}}}
        self.assertNotIn(TOKEN, json.dumps(self.call("get_brand_profile", {"brand_code": "WEBWORKS"})))

        os.environ.pop("CONTENT_STUDIO_TOKEN")
        result = self.call("get_brand_profile", {"brand_code": "WEBWORKS"})["result"]
        self.assertTrue(result["isError"])
        self.assertEqual(len(FakeLaravel.requests), 1)

    def test_reads_the_token_from_a_file_before_the_variable(self) -> None:
        import tempfile

        with tempfile.NamedTemporaryFile("w", suffix=".token", delete=False) as handle:
            handle.write("from-file-token\n")
        try:
            os.environ["CONTENT_STUDIO_TOKEN_FILE"] = handle.name
            self.call("get_brand_profile", {"brand_code": "WEBWORKS"})
            self.assertEqual(FakeLaravel.requests[-1]["headers"]["Authorization"], "Bearer from-file-token")

            os.environ["CONTENT_STUDIO_TOKEN_FILE"] = handle.name + ".missing"
            result = self.call("get_brand_profile", {"brand_code": "WEBWORKS"})["result"]
            self.assertTrue(result["isError"])
            self.assertEqual(len(FakeLaravel.requests), 1)
            self.assertNotIn("from-file-token", json.dumps(result))
        finally:
            os.environ.pop("CONTENT_STUDIO_TOKEN_FILE", None)
            os.unlink(handle.name)

    def test_sends_the_access_headers_only_when_configured_and_never_without_them(self) -> None:
        import tempfile

        self.call("get_brand_profile", {"brand_code": "WEBWORKS"})
        self.assertNotIn("cf-access-client-id", {k.lower() for k in FakeLaravel.requests[-1]["headers"]})

        with tempfile.NamedTemporaryFile("w", suffix=".access", delete=False) as handle:
            handle.write("client-id.access\nclient-secret-value\n")
        try:
            os.environ["CONTENT_STUDIO_ACCESS_FILE"] = handle.name
            self.call("get_hermes_activity", {"brand_code": "WEBWORKS", "hours": 24})
            sent = FakeLaravel.requests[-1]
            headers = {k.lower(): v for k, v in sent["headers"].items()}  # HTTP header names are case-insensitive
            self.assertEqual(sent["path"], "/api/internal/content/tools/get_hermes_activity")
            self.assertEqual(headers["cf-access-client-id"], "client-id.access")
            self.assertEqual(headers["cf-access-client-secret"], "client-secret-value")

            with open(handle.name, "w", encoding="utf-8") as broken:
                broken.write("only-one-line\n")
            before = len(FakeLaravel.requests)
            result = self.call("get_brand_profile", {"brand_code": "WEBWORKS"})["result"]
            self.assertTrue(result["isError"])
            self.assertEqual(len(FakeLaravel.requests), before)
            self.assertNotIn("only-one-line", json.dumps(result))

            os.environ["CONTENT_STUDIO_ACCESS_FILE"] = handle.name + ".missing"
            self.assertTrue(self.call("get_brand_profile", {"brand_code": "WEBWORKS"})["result"]["isError"])
            self.assertEqual(len(FakeLaravel.requests), before)
        finally:
            os.environ.pop("CONTENT_STUDIO_ACCESS_FILE", None)
            os.unlink(handle.name)

    def test_reports_an_unreachable_server_as_a_tool_error(self) -> None:
        os.environ["CONTENT_STUDIO_URL"] = "http://127.0.0.1:9"

        result = self.call("get_brand_profile", {"brand_code": "WEBWORKS"})["result"]

        self.assertTrue(result["isError"])
        self.assertIn("tidak dapat dihubungi", result["content"][0]["text"])

    def test_rejects_unknown_tools_and_methods_and_ignores_notifications(self) -> None:
        self.assertEqual(self.call("approve_content", {})["error"]["code"], -32602)
        self.assertEqual(bridge.handle({"jsonrpc": "2.0", "id": 2, "method": "resources/list"})["error"]["code"], -32601)  # type: ignore[index]
        self.assertIsNone(bridge.handle({"jsonrpc": "2.0", "method": "notifications/initialized"}))
        self.assertEqual(FakeLaravel.requests, [])

    def test_speaks_newline_delimited_json_rpc_over_stdio(self) -> None:
        lines = [
            {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "t", "version": "1"}}},
            {"jsonrpc": "2.0", "method": "notifications/initialized"},
            {"jsonrpc": "2.0", "id": 2, "method": "tools/list"},
        ]
        script = str(Path(__file__).parent / "content_studio_mcp.py")
        completed = subprocess.run([sys.executable, "-I", script], input="\n".join(json.dumps(line) for line in lines) + "\nnot json\n",
                                   capture_output=True, text=True, timeout=20, env={"PATH": os.environ.get("PATH", "")})

        replies = [json.loads(line) for line in completed.stdout.splitlines()]
        self.assertEqual([reply.get("id") for reply in replies], [1, 2, None])
        self.assertEqual(replies[0]["result"]["serverInfo"]["name"], "content-studio")
        self.assertIn("tools", replies[0]["result"]["capabilities"])
        self.assertEqual(len(replies[1]["result"]["tools"]), len(LARAVEL_TOOLS))
        self.assertEqual(replies[2]["error"]["code"], -32700)


if __name__ == "__main__":
    unittest.main()
