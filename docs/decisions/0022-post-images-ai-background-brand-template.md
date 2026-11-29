# ADR-0022: Post images are an AI background inside a brand template, rendered on the server

- Status: Accepted (2026-11-29). The owner took every recommendation in the image plan.
- Date: 2026-11-29
- Decision owners: Prasetya Group
- Related: [ADR-0011](0011-content-studio-authority-boundary.md), [ADR-0019](0019-hermes-internal-tool-api.md), [ADR-0020](0020-platform-on-vps.md), [`../content-studio-image-plan.md`](../content-studio-image-plan.md)

## Context

Content Studio drafts the text of a post with AI (the copy generator and Hermes). The image is still made outside the system and uploaded by hand. The planning documents left one question open: should images be fully generative, built from brand assets, or a mix?

For a business account the risks of a fully generated image are well known:

- text inside the image is often misspelt, especially in Indonesian;
- the logo and colours drift;
- the result can look generic.

A template alone is consistent but repetitive. The owner chose the mix (option C, 2026-11-29). Prasetya Webworks already has a documented visual language, so its templates can come from that project:

- colours and type (Raleway, Plus Jakarta Sans) in `prasetya-webworks/docs/design.md`;
- logo files outlined to paths.

## Decision

1. **An image is two layers.**
   - An **AI background** carries no text, letters, or logo: an illustration or photo-like scene from the revision's *visual direction*.
   - A **brand template**, rendered by us, carries every word and the logo, so text and brand are always exact.
   - A template may also be used without an AI background (template only).
2. **Templates are versioned files in this repository**, one folder per brand:
   - SVG layouts with named text slots, plus the brand's fonts (OFL) and logo files;
   - WEBWORKS's first set is drawn from `prasetya-webworks/docs/design.md`;
   - a template change is a code change, reviewed like any other.
3. **Laravel renders, on the VPS, from the `content-ai` queue.**
   - It wraps text with the real font metrics (GD), fills the SVG (escaped), and converts it with `rsvg-convert` (librsvg) to a 1080×1350 PNG.
   - It never runs a headless browser, which would not fit in 2 GB.
   - No network call happens inside a database transaction.
4. **The background comes from KelontongAI's Image API** (`POST /v1/images/generations`, model `gpt-image-2.5`, one image per call, `Idempotency-Key` for free retries, `billed_coins` in the response). It uses its own key, which is Laravel configuration separate from the copy key and from Hermes' keys. The account-wide *Gambar Chat* setting stays off. The prompt is built from:
   - the visual direction;
   - the brand's visual guidance;
   - a fixed style suffix that forbids text, letters, logos, and real people's faces.
5. **Results are candidates, never the post's image.**
   - A request makes a small number of candidate PNGs (content-addressed like uploads).
   - A **person** chooses one, which becomes the image of a new revision, exactly as an upload would. Nothing is chosen, marked Ready, or published automatically.
   - Every request records its template, text, prompt, provider, model, cost, and outcome, and a monthly budget refuses requests over the cap.
6. **Hermes may later *request* candidates on items it may write** (a new draft tool), never choose one. That step follows only after the person-driven flow is proven.

## Consequences

- New server packages: `librsvg2-bin` and the brand fonts installed for fontconfig.
- New cost per request: about one image call per candidate. It is recorded per request and capped per month.
- Templates must be kept in step with the brand. WEBWORKS's source of truth stays in the webworks repository, and the copy here records the date it was taken.
- Satamu needs its own template set before it can use this.
- The authority boundary is unchanged: images, like copy, are drafts until a person decides.

## Alternatives considered

- **Fully generated images (option A).** Rejected for now: text and brand cannot be trusted.
- **Templates only (option B).** Kept as a mode of C (template without a background), but alone too repetitive.
- **Rendering with a headless browser or an external design API.** Rejected: memory on the VPS, or another paid dependency holding brand assets.
- **Hermes generating images with its own image tool.** Rejected: the image would bypass the template, the budget, and the record. Hermes only asks Laravel.
