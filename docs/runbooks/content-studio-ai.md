# Content Studio AI copy

Phase 3 of [ADR-0011](../decisions/0011-content-studio-authority-boundary.md). AI drafts caption, hashtags, alt text, and visual direction from an item's brief, its brand rules, and approved facts. Images stay manual. The result is always a new draft revision that a person edits, submits, and another person approves. With AI off, nothing else changes.

## Providers

`CONTENT_TEXT_PROVIDER` selects one:

| Value | Use |
|---|---|
| `none` (default) | AI off. The panel explains why; manual work is unaffected |
| `fake` | Deterministic drafts with no network and no cost, for local demos and browser tests. Refused in production |
| `openai_compatible` | Any Chat Completions API: DeepSeek, OpenAI, OpenRouter, or a compatible gateway |

Personal subscriptions (Claude Pro, ChatGPT Plus, Command Code Go) do not include API access, and routing them through a proxy is not allowed for this system. Use a provider's API key with pay-as-you-go billing.

### Candidate providers (owner notes)

| Provider | Base URL | Notes (checked 2026-11-08) |
|---|---|---|
| DeepSeek | `https://api.deepseek.com` | Official API, pay as you go. Planned first choice |
| KelontongAI | `https://api.kelontongai.id/v1` | Selected copy provider; OpenAI-compatible and prepaid Coin via QRIS. No usable Image API alias is active, so images remain manual. Confirm model sourcing, retention, and SLA before sensitive production use. Convert Rupiah token prices to USD for `CONTENT_TEXT_PRICE_*` |
| Vengetic (AI API Proxy Indonesia) | `https://api.vengetic.biz.id/v1` | OpenAI-compatible; free plan of 100 requests a day (gemini-flash, deepseek-chat). No terms, privacy policy, or legal entity published; model sourcing not stated, so upstream free tiers may keep or train on prompts. Local trials only. A free plan still needs a small nominal `CONTENT_TEXT_PRICE_*` (e.g. 0.01), because a real provider with zero prices stays off |

## Enable on a machine

1. Create an API key at the provider and set a **monthly spending limit there** as well.
2. In that machine's `.env` only (never in git, chat, screenshots, or this repository):

   ```dotenv
   CONTENT_TEXT_PROVIDER=openai_compatible
   CONTENT_TEXT_BASE_URL=https://api.deepseek.com   # example; must be https
   CONTENT_TEXT_MODEL=...                           # from the provider's model list
   CONTENT_TEXT_API_KEY=...
   ```

   There is no spending limit in the application (owner decision, 2026-11-08). **Set a monthly spending limit at the provider.** Prices are optional: `CONTENT_TEXT_PRICE_INPUT` and `CONTENT_TEXT_PRICE_OUTPUT` (USD per 1M tokens) only estimate cost in the run records; without them cost is recorded as 0.

   To let people choose the model in **Pengaturan → Model AI** (`/settings/ai`), list the allowed models (prices optional, as `model:input:output`); the screen can only pick from this list:

   ```dotenv
   CONTENT_TEXT_MODELS=deepseek-v4-flash:0.02:0.02,claude-haiku-5.5:0.04:0.04,claude-sonnet-5.5:0.06:0.06
   ```

   Compare a model before choosing it: `php artisan content:eval-copy --model=claude-haiku-5.5` (does not change the saved choice). A choice is audited as `content.ai_model_selected` and applies from the next run; a choice later removed from the list falls back to `CONTENT_TEXT_MODEL`.
3. `php artisan config:clear`, then evaluate before anyone uses it:

   ```sh
   php artisan content:eval-copy            # calls the provider for each scenario in resources/content-eval/copy-v1.json
   ```

   Every scenario must pass the hard rules. Read the saved outputs (path printed at the end) for voice and relevance before switching providers.
4. Run a worker for the AI queue, kept apart from anything else:

   ```sh
   php artisan queue:work --queue=content-ai --tries=1
   ```

   Runs left queued or running for 15 minutes (worker stopped) are closed as `stalled` on the next request.

Production runs this worker as `platform-queue.service` on the VPS ([`deployment.md`](deployment.md), **Scheduler and worker**). Keep `CONTENT_TEXT_PROVIDER=none` there until the steps above pass.

## Limits and what happens

There is no cost, weekly, per-revision, or per-day limit in the application (owner decision, 2026-11-08); control spending with the provider's own limits. These technical safeguards remain:

| Limit | Config | When reached |
|---|---|---|
| One run at a time | Per item | A second request waits until the first finishes (or is closed as stalled after 15 minutes) |
| Output tokens, timeout, attempts | `CONTENT_TEXT_MAX_OUTPUT_TOKENS` (1500), `CONTENT_TEXT_TIMEOUT` (60 s), `CONTENT_TEXT_MAX_ATTEMPTS` (2) | Retries only after a timeout, rate limit, server error, or invalid output, with backoff |
| Provider failing | 3 failures in a row within 10 minutes | New requests wait 10 minutes |

Content edited while the provider works is never overwritten: the answer is discarded (`DISCARDED`).

## Brand rules

The proposed Prasetya Webworks rules, pillars, and facts (from the live site and the package catalogue) are in `resources/content-brands/prasetya-webworks.json`. After the owner reviews them, apply on any machine through the audited actions:

```sh
php artisan content:import-brand WEBWORKS resources/content-brands/prasetya-webworks.json --actor=<username>
```

Re-running skips unchanged rules, existing pillars, and facts already in force. Since ADR-0017 the rules live in the Brand document's `## Aturan Posting` section (use **Sisipkan aturan yang berlaku** once to move imported rules there), and imported facts no longer back a claim: prices and percentages must be written in the Brand document.

## Records

`content_generation_runs` keeps who asked, which fields, provider, model, prompt version, tokens, estimated cost, latency, attempts, and a safe error message. Prompts and raw responses are not stored. **Pengaturan → Model AI** shows status, results per model, and the last 30 runs; it never shows or accepts a key. Audit: `content.generation_requested`, `content.generation_applied`, `content.generation_failed` on the item. On an item, the Draft shows only the latest outcome in words; **Lainnya → Riwayat** lists its revisions, its runs with model and tokens, and its audit (ADR-0013, ADR-0017).

## Referensi

Web research is no longer offered (ADR-0017); earlier runs and sources stay stored. A Draft's **Referensi** are links added by hand. `UrlPolicy` checks each one (http/https on standard ports, no credentials, no private, loopback, link-local, metadata, or internal hosts), canonicalises it without tracking parameters, and deduplicates it per brand. With no title the server reads the page through `SafePageReader` (resolved addresses must be public, the connection is pinned to them, each redirect is re-checked, HTML only, 8 s and 512 KB). References go to AI copy as untrusted background, never as business facts.

```dotenv
CONTENT_RESEARCH_BLOCKED_DOMAINS=       # comma-separated, refused as references
CONTENT_RESEARCH_ALLOWED_DOMAINS=       # when set, the only domains a reference may use
```

## Brand Knowledge retrieval

The Brand Knowledge screen stores one free-text document as an immutable version. Saving calls no model: Laravel splits paragraphs into ordered chunks of about 1,200 characters (maximum 100). Copy generation ranks the active chunks against the item's title, topic, objective, audience, and brief; short documents send every chunk, while longer documents send at most six. These chunks enter the untrusted DATA section as `brand_knowledge`.

**Bantuan AI** uses the same configured text provider and price list. It asks a fixed brand interview and `brand-knowledge-v2` turns the answers into an operational guide, including concrete editorial do/don't guidance without inventing business facts. Ambiguous numbers are omitted rather than guessed. Missing details are listed in a final **Informasi yang Perlu Dikonfirmasi** section: people can see it in the editor, but the chunker excludes it from AI retrieval. The operator must review and save the proposal separately. One synchronous provider call is made per request; its status, token counts, latency, estimated cost, provider, model, and prompt version are recorded in `content_brand_knowledge_assists`. Answers and raw responses are deliberately not stored. A failed or unavailable provider leaves the editor and the manual save flow untouched.

The provider returns one JSON response rather than streaming tokens. During that request the interview dialog stays open, reports the live elapsed time and request state, and disables cancellation. A valid result is handed directly to the textarea before the dialog closes. Provider, budget, or validation errors remain in the dialog and preserve every answer for correction or retry.

Some compatible models ignore JSON mode even when the gateway accepts `response_format`. The result parser accepts a strict `source_text` object, a fenced or prose-wrapped JSON object, or a direct Markdown document with at least two headings. Arbitrary prose, empty output, and documents over 50,000 characters remain invalid. Token usage from an invalid provider answer is still recorded for budget accuracy.

This is retrieval/RAG, not model training. To update knowledge, edit the one source document and save a new version. Never paste customer data, credentials, API keys, SSH keys, or other secrets. If embeddings are introduced later, backfill them onto the chunk index and keep `source_text` as the authority.

## Revision requests and evaluation

When an item is in *Perlu revisi*, the AI panel preselects the copy parts the reviewer named and sends the reviewer's note and the writer's optional instruction with the prompt (`copy-v2`). The note never overrides the brand rules. Rating drafts *Berguna* or *Kurang berguna* has left the UI (ADR-0017); earlier ratings stay stored. **Pengaturan → Model AI → Hasil per model** shows drafts, later marked Ready, and cost per model and prompt version. Use it, together with `content:eval-copy`, before switching model or prompt.

## Workflow simplification (ADR-0012)

The workflow is Draft, Siap posting, Sudah diposting, and Diarsipkan with no approval step. AI writes only to Draft: no run marks content Ready, Published, or Archived, and a run that finishes after the item left Draft is discarded.

Migrating a database (staging or production, only when the owner asks):

1. Back up the database. Run the read-only audit there (or on a copy) and resolve every reported breach first; do not fix data silently.
2. `php artisan migrate --force` runs `2026_11_09_000001_simplify_content_lifecycle`: adds `content_items.ready_revision_id`, then maps statuses. Running it again changes nothing.
3. Run the audit again; it must pass. Restart the queue worker so it loads the new code.

```sh
php artisan content:status-audit          # table; exits non-zero on an unknown status or an invariant breach
php artisan content:status-audit --json   # counts only, never content text
```

Rollback: `php artisan migrate:rollback --step=1 --force` together with the previous release. Statuses return as `READY`→`APPROVED` and `ARCHIVED`→`REJECTED`; review states are not reconstructed, and no approval is created. A post marked Ready after the migration therefore shows in the audit as `APPROVED` without an approval, and the previous release will not let it be posted until someone approves it. Migrating forward again restores it as Ready.

## Post images (ADR-0022)

**Buat gambar dari template** on a Draft makes candidate images:
- a brand template (`app/Domain/Content/Images/Templates`, with assets in `resources/content-brands/<CODE>/`) draws every word and the logo;
- an optional AI background from KelontongAI's Image API fills the picture.

A person chooses a candidate with **Pakai gambar ini**, which saves it exactly like an upload: a new revision when needed, audited as `content.revised` and `content.image_chosen`, and Hermes stays off the item afterwards.

- **Without a provider** (`CONTENT_IMAGE_PROVIDER=none`), template-only layouts (`langkah`, and `ajakan` without a picture) still work, at no cost.
- **To enable AI backgrounds,** set the following and run `config:cache`:
  - `CONTENT_IMAGE_PROVIDER=kelontong`;
  - `CONTENT_IMAGE_API_KEY`: the owner's own `platform-gambar` key, never Hermes' or the copy key; KelontongAI's account-wide *Gambar Chat* stays off;
  - `CONTENT_IMAGE_RATIO=portrait`. Probed 2026-11-29: `portrait` gives 1024×1536 and `auto` gives 1536×1024, while `4:5` and `2:3` are refused with 400. A refused call is not billed, and a good one took about 20 s for 1 Coin.
- **Requests and cost:**
  - one Image API call per candidate (2 per request), each with `Idempotency-Key` = generation id + position, so a retried job is never billed twice;
  - HTTP 202 is followed by request id for up to `CONTENT_IMAGE_POLL_SECONDS`;
  - the cost is `billed_coins` × `CONTENT_IMAGE_RUPIAH_PER_COIN` (300), and `CONTENT_IMAGE_MONTHLY_BUDGET` (Rp 50.000) refuses a request the month cannot cover.
- **Rendering:**
  - `rsvg-convert` (librsvg) uses only the brand's fonts, through a private fontconfig file;
  - the server and CI need `librsvg2-bin`; a Mac needs `brew install librsvg`, or `CONTENT_IMAGE_RENDERER=fake` for a plain placeholder.
- **The job** runs on the `content-ai` worker and can take `(timeout + poll) × candidates + 60` seconds (480 by default). Production therefore sets `DB_QUEUE_RETRY_AFTER=600`, above the job's timeout.
- **A request still queued or running after 15 minutes** is closed as `stalled` on the next request, like copy runs.

## Switch or roll back

- Switch provider or model: change the `.env` values, `php artisan config:clear`, run `content:eval-copy`.
- Turn off: `CONTENT_TEXT_PROVIDER=none`. Revisions already drafted stay; nothing else changes.
- A changed prompt is a new `CopyPromptBuilder::VERSION`; old runs keep the version they used.
