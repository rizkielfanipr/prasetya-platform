# Content Studio — post images: AI background + brand template

- Status: Accepted 2026-11-29. The owner took every recommendation: KelontongAI Image API, 2 candidates, Rp 50.000 per month, the four templates (after mock-up review), and Hermes later.
- Date: 2026-11-29
- Decision: [ADR-0022](decisions/0022-post-images-ai-background-brand-template.md)
- Depends on: [ADR-0011](decisions/0011-content-studio-authority-boundary.md), [`runbooks/content-studio-ai.md`](runbooks/content-studio-ai.md) (the `content-ai` queue), [`../../prasetya-webworks/docs/design.md`](../../prasetya-webworks/docs/design.md) (WEBWORKS visual language)

> **As built (2026-11-29):**
> - **Templates** are PHP classes that write the SVG, one per layout in `app/Domain/Content/Images/Templates`. Fonts, logos, and colours live in `resources/content-brands/WEBWORKS/`, and the fonts are the official static TTFs from Google Fonts.
> - **Choosing a candidate** saves it through `SaveContentRevision`, exactly like an upload. A Draft revision is updated in place, and a frozen one is copied, instead of always making N+1.
> - **A template-only request** makes one candidate at no cost.
> - **Template previews** are `public/images/content-templates/webworks/*.png`.
> - **Provider probe:**
>   - `ratio: portrait` → 1024×1536 PNG, about 20 s, 1 Coin;
>   - `4:5` and `2:3` → 400 (not billed);
>   - `auto` → 1536×1024.
>   - Both sample backgrounds had no text, letters, or logos, and kept the cream, navy, and orange palette.

> From a post's page, a person picks a brand template, checks the words that go on the image, and gets a few candidate images in about a minute. Each candidate is an AI background with no text, inside the brand's template, which carries the exact words and the logo. The person picks one, and it becomes the post's image in a new revision, like an upload. Nothing is chosen, marked Ready, or posted automatically.

## Goal and exit

Done when, for a WEBWORKS Draft item:

1. **Buat gambar** opens a sheet with:
   - the WEBWORKS templates as thumbnails;
   - the text slots, prefilled from the item and editable;
   - the visual direction from the active revision, editable;
   - a "tanpa gambar AI" switch.
2. A request queues one generation. Within about 60 s it shows **2 candidates**, 1080×1350 PNG:
   - exact brand colours, fonts, and logo;
   - every word on the image rendered by us, never by the model.
3. **Pakai gambar ini** creates revision N+1 carrying that image. The old revision is untouched, and the rule check and Ready flow work as for an upload.
4. Every request is recorded (template, text, prompt, provider, model, cost, outcome). A request over the monthly budget is refused with a clear message.
5. Template-only requests work with no image provider configured at all.

## The WEBWORKS template set (from `prasetya-webworks/docs/design.md`)

**Brand inputs, copied with their source and date:**

| Input | Value |
|---|---|
| Colours | background `#FFFAF4` (cream), text `#0F172A` (navy), primary `#FF5100` (orange), accent `#FFE2CF`, secondary `#FFF1E8`, border `#EADED5`, muted text `#646464` |
| Type | headings **Raleway** (700; 500 italic for emphasis), body **Plus Jakarta Sans** (500/600). Both OFL, so the TTF files may be bundled |
| Logo | `prasetya-webworks-logo.svg` (light backgrounds) and `-white.svg` (dark), outlined to paths. Never recoloured |
| Style | warm, optimistic, professional; flat surfaces, thin borders, 16 px-equivalent radius, generous whitespace; orange only for emphasis |

**Four layouts to start** (1080×1350, safe margin 72 px):

| Code | Use | Composition |
|---|---|---|
| `sorotan` | Key message, education | Cream background, AI image in a rounded card on the top ~55%, orange uppercase eyebrow, Raleway headline in navy, short subline, logo bottom-left |
| `gelap` | Problem and solution, statements | Full-bleed AI image under a navy overlay (~70%), white headline, orange eyebrow, white logo |
| `langkah` | Steps, lists, FAQ | Template only: cream background, headline, 3–5 numbered points with orange numbers, logo. No AI image |
| `ajakan` | Promotion or CTA | Orange block, white headline, CTA pill (white with navy text), logo-white. Optional small AI image |

**Text slots and their limits** (the renderer wraps by font metrics, and refuses text that would not fit):
- `eyebrow`: up to 24 characters;
- `headline`: up to 60 characters, at most 3 lines;
- `subline`: up to 120 characters;
- `points`: 3–5 items of up to 48 characters each (only `langkah`);
- `cta`: one of the brand's allowed CTAs (only `ajakan`).

## Decisions needed

1. **Image provider.** *Recommended:* **KelontongAI's Image API** (its developer guide, read 2026-11-29). There is one bill, and no chat charge on top. The owner leaves the account-wide **Gambar Chat** setting off, because it would let every key, Hermes' included, make images inside chat. Laravel uses its own key (`platform-gambar`), separate from the copy key and Hermes' key, typed by the owner on the server.
   - **Endpoint:** `POST https://api.kelontongai.id/v1/images/generations`, with the same base URL as chat. Model `gpt-image-2.5`.
   - **Request:** `n: 1`, `response_format: b64_json`, `stream: false`; options `ratio`, `quality`, `background`, `image_detail`, `format`, each `auto` by default.
   - **Result:** `data[0].b64_json`, plus `request_id`, `billed_coins`, and `actual`.
   - **Retries:** the `Idempotency-Key` header (1–200 ASCII characters) makes a retry free. A changed body under the same key is 409.
   - **Slow jobs:** HTTP 202 means the job is still running; fetch it with `GET …/images/generations/<request_id>` after `Retry-After`.
   - **Price:** per successful image, in Coins (1 Coin = Rp 300; `gpt-image-2.5` is 1 Coin).
   - **To verify** with one probe call: the accepted `ratio` values (we want portrait), and whether the model must also be enabled in the Gambar Chat menu.
2. **Candidates per request.** *Recommended:* **2**, which is two Image API calls, each with its own idempotency key. Enough to choose from, at half the cost of 4.
3. **Monthly image budget.** *Recommended:* **Rp 50.000** to start, about 160 images at 1 Coin. It is checked against the recorded `billed_coins` × Rp 300, and raised later if useful.
4. **Templates.** *Recommended:* the four above. The owner reviews **mock renders** (step 2 below) before any code depends on them.
5. **Hermes.** *Recommended:* Hermes may *request* candidates only in a later step, after the person-driven flow has been used for a few weeks (ADR-0022 §6).

## What we add

### Repository

- **`resources/content-brands/WEBWORKS/`:**
  - `templates/*.svg`: one per layout, with named slots;
  - `fonts/`: Raleway, Plus Jakarta Sans, and their OFL licence;
  - `logo*.svg`;
  - `brand.json`: colours, slot limits, and the source commit and date of the webworks design doc.
- **Domain:**
  - `ImageTemplate`: loads a template and validates its slots;
  - `TextFitter`: wraps lines with GD `imagettfbbox` on the same TTF, and refuses overflow;
  - `TemplateFiller`: escapes and fills the slots, and embeds the background as a data URI;
  - `ImageRenderer` contract: `RsvgImageRenderer` (`rsvg-convert`, with a timeout) and a `FakeImageRenderer` for tests;
  - the result passes `ContentImageInspector`, and each candidate is stored with `ContentAssetStore`.
- **Background:**
  - `BackgroundGenerator` contract;
  - `KelontongImageGenerator`, in `app/Integrations/ContentAi`:
    - one `images/generations` call per candidate, with `Idempotency-Key` = generation public id + candidate index, so a retried job is never billed twice;
    - a portrait `ratio`;
    - the prompt built from the visual direction, the brand's visual guidance, and the fixed "no text, no letters, no logos, no real faces" suffix;
    - it follows 202 → `GET …/<request_id>` within the job's time limit;
    - it records `request_id`, `billed_coins`, and `actual`;
  - Fake and Unconfigured implementations, like `CopyGenerator`.
- **Data:**
  - `content_image_generations`: item, base revision, requested by, template, text slots, the prompt, provider, model, candidate count, provider request ids, `billed_coins`, status (`QUEUED`, `RUNNING`, `SUCCEEDED`, `FAILED`), error code, timestamps;
  - `content_image_candidates`: generation, path, checksum, size, chosen at, and chosen by.
- **Actions** (`App\Domain\Content\Actions`):
  - `RequestImageGeneration`: checks the budget and that the item is Draft, then queues;
  - `RunImageGeneration`, run by the job: network outside transactions, a stalled-run rule like copy's;
  - `UseImageCandidate`: a person only; creates revision N+1 through `RevisionCopier` with the candidate's file, and is audited as `content.image_chosen`.
  - The architecture test forbids `UseImageCandidate` for every Hermes and Internal class.
- **Job:** `GenerateContentImage` on `content-ai`, with a timeout above the provider's.
- **UI:**
  - an image section on the item page: **Buat gambar** (sheet), candidates as a grid with **Pakai gambar ini**, a run history, and the cost;
  - upload stays as it is.
  - Semantic tokens only (ADR-0003); text in `resources/js/lib`.
- **Config** (`config/content.php`, `ai.image`): `provider` (none, fake, kelontong), base URL, key, model, ratio, candidates, Rupiah per Coin, monthly budget in Rupiah, timeout.
- **Tests:**
  - **fitter:** wrapping, overflow refused, and Indonesian text with diacritics and long words;
  - **filler:** escaping (`<`, `&`, quotes) with no injection into the SVG;
  - **flow:** request to candidates to choice to revision; the budget; template-only with no provider; failed and stalled runs;
  - **architecture:** the boundary above;
  - **rendering:** CI installs `librsvg2-bin` and renders each template once, checking 1080×1350 and that it passes the inspector.
- **Docs:** this plan, a runbook section in `content-studio-ai.md`, the data dictionary, and `design.md` (the sheet).

### VPS (each step confirmed)

- `apt install librsvg2-bin fontconfig`.
- The brand fonts in `/usr/local/share/fonts/prasetya/`, then `fc-cache`. Deploys refresh them from `resources/content-brands/*/fonts`.
- `.env`: the image provider settings, with the key typed by the owner.

## Sequence of work

1. The owner answers the decisions, and ADR-0022 → Accepted.
2. **Template mock-ups first:**
   - build the four SVG templates from the webworks design;
   - render sample PNGs with a placeholder background and with one real AI background;
   - the owner reviews them, and they are adjusted until approved.
3. Check the provider: one probe call to KelontongAI's Image API with the `platform-gambar` key. Confirm the portrait `ratio`, `billed_coins`, the 202 path, and that "no text" is respected well enough. Read the provider's terms on commercial use.
4. PR: domain, renderer, generator, data, job, UI, tests, docs. CI green.
5. VPS: packages and fonts, then `.env`. Deploy. One request from the back office in production: 2 candidates, choose one, revision created.
6. Use it for two or three weeks of posts. Then decide on the Hermes tool (`request_image_draft`) and on Satamu's template set.

## Risks

- **Text or a logo appears in the AI background anyway.** The prompt forbids it, and a person chooses. If it is frequent, switch the layout to `langkah` (template only) or try another model.
- **Fonts differ between the Mac, CI, and the server.** The same TTF files from the repository are used everywhere, and CI renders every template.
- **Cost:** a cap per month, and the cost per request is shown before and after.
- **Memory on the VPS:** `rsvg-convert` is a small process per render, run one at a time on the queue, with a timeout. Watch `free -h` after the first week.
- **Licences:** the fonts are OFL. The provider's terms for commercial use of generated images are checked in step 3 before production.
- **Brand drift:** `brand.json` names the webworks design doc's commit. Updating the templates is a reviewed change.
