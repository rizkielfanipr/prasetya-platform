# ADR-0023: Hermes reads Prasetya Invest stock analysis through a read-only adapter

- Status: Accepted (2026-11-29). The owner chose read-only access, the existing bot, and a weekday 17:00 WIB brief.
- Date: 2026-11-29
- Decision owners: Prasetya Group
- Related: [ADR-0019](0019-hermes-internal-tool-api.md), [ADR-0021](0021-hermes-on-telegram.md), Prasetya Invest PRD PHASE-4 (HERMES-001 to HERMES-005)

## Context

Prasetya Invest (a separate repository) is a personal IDX analysis service. Its FastAPI API runs in Docker on the owner's Mac, bound to `127.0.0.1:8010`, with no authentication because nothing outside the Mac can reach it. Its deterministic engine owns every price, indicator, score, and signal; the invest PRD forbids an LLM from inventing them or from making a buy or sell decision.

The owner wants to ask about stocks from the same Telegram chat that already talks to Hermes, and to receive a short brief after the market closes. Hermes Agent takes custom tools only over MCP, and ADR-0019 §7 limits its egress to an allowlist behind the squid proxy.

The invest strategies are in shadow mode. Backtests so far show no edge that survives an unbiased universe, so nothing Hermes says may read as a recommendation.

## Decision

1. **A second stdio MCP adapter, `deploy/hermes/bridge/stock_analysis_mcp.py`,** standard library only, next to the Content Studio adapter and mounted from the same read-only folder.
   - Five tools, all HTTP `GET`: `analyze_stock`, `get_top_candidates`, `get_signal_history`, `get_paper_portfolio`, and `plan_trade` (added 2026-11-30: the invest `risk-plan-v1` calculator for an entry the owner chooses; it computes stop, target, and lots and is not a signal).
   - It trims responses to what a chat answer needs (for example, ranked candidates and counts instead of all 944 symbols) and adds no logic of its own.
   - It never forwards a request that is not one of those five.
2. **Hermes cannot start a scan or change invest data.**
   - Scans and the paper sync run on a schedule outside Hermes (a launchd job in the invest repository, weekdays 16:30 WIB). `scan_market` from the invest PRD is not exposed.
   - Squid allows `host.docker.internal:8010` for `GET` and `HEAD` only, so even a future tool could not write.
3. **No invest credentials pass through Hermes.** The invest API holds the Arjum key itself; the adapter needs only its URL. Vendor keys cannot appear in MCP output because the invest API never returns them.
4. **The existing bot and chat are reused** (invest OPEN-004 default). A `stock-analyst` skill keeps stock answers separate from Content Studio work and sets the rules: quote only tool output, label everything shadow mode and not advice, never suggest buying or selling, and name the data date.
5. **One scheduled brief**: a Hermes cron job on weekdays at 17:00 WIB that calls the read tools and delivers to the home chat. On a day without changes it sends one line, like `laporan-harian`.

## Consequences

- Content Studio tools are untouched; the new adapter is a separate MCP server with its own include list.
- Each Telegram question and each brief spends model tokens. `analyze_stock` may spend one Arjum call when a symbol reaches `POTENTIAL_BUY` (source-conflict check); scans spend none through Hermes.
- If the invest API is down, the tools return a readable error and the brief reports that it could not read data.
- IDX holidays are not modeled; on a holiday the scan finds no new bar and the brief sends its one-line "no change" answer.

## Rejected

- **Letting Hermes run scans.** A model could trigger repeated 900-call scans and would write invest data, against "Hermes reads stored analysis without changing it".
- **A separate bot.** Hermes allows one gateway per data volume; a second bot needs a second instance for little gain.
