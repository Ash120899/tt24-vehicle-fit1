# TT24 Vehicle Fit – Agent Guidelines

## Scope & Focus
- Work within the tt24-vehicle-fit plugin, prioritising the import module and related sync routines.
- Keep existing OEM/IAM synchronisation logic intact unless requirements explicitly expand it.
- Reuse shared helpers (e.g., `Importer_MatchResolver`, safe-fill utilities) instead of duplicating logic.

## Matching Rules
- Primary resolution must compare normalised TecAlliance numbers using `tt24_article_number`; fall back to `_sku` only when no meta match exists.
- Apply deterministic tie-breaks: favour `publish` over `pending`/`draft`, then select the most recent `post_date`. Remaining ties count as conflicts.
- Ref candidates are all products where `tt24_article_number` matches the TecAlliance value (normalised, excluding the chosen primary) and have `post_status` in `publish|pending|draft`.

## Safe-Fill Policy
- Safe-fill only writes empty technical metas:
  - IDs: `tt24_ean_gtin`, `tt24_uid`, `tt24_tecdoc_supplier_id` (and allied legacy IDs when allowed).
  - OEM/IAM: `tt24_oem_list/_norm`, `tt24_iam_list/_norm`.
  - Fitment: `tt24_car_json`, `tt24_engine_codes`, `tt24_baujahr_von/_bis`, `tt24_kraftstoff`, `tt24_kw`, `tt24_ps`.
  - PDFs: `tt24_pdf_urls` (only when previously empty and PDFs are not globally omitted).
  - Condition: `tt24_condition`.
- Never alter commercial data (titles, descriptions, images, slug, price, stock, taxonomies) or overwrite an existing `tt24_article_number`.
- Honour safe-fill limits from settings (0 = unlimited) and report updated vs. unchanged vs. skipped refs.

## UI & Messaging
- Global preview checkbox label (German): `Auch verknüpfte Ref-Produkte (nur leere Felder) aktualisieren` (default OFF).
- Preview badges: `PRIMÄR #ID · ARTICLE_NUMBER`, `PRIMÄR #ID · SKU`, `REFS: n`, `KONFLIKT`.
- When refs exist and the checkbox is off, show `Ref-Produkte gefunden: {n}. (Safe-Fill deaktiviert)`.
- Completion summaries must be in German, e.g. `Import abgeschlossen: {created} erstellt, {primary} aktualisiert, {refs_updated} Ref aktualisiert, {refs_nochange} Ref ohne Änderungen, {refs_skipped} Ref übersprungen, {conflicts} Konflikte, {errors} Fehler.`
- Monthly OEM/IAM sync uses the same resolver, badges, and summary structure; include per-ref logging (updated / no_fields / over_limit / checkbox_off).

## Settings
- Safe-fill limit (`safe_fill_limit`) is configurable; treat zero as “kein Limit”.
- Admins can toggle monthly sync safe-fill via `Ref-Produkte (Safe-Fill) ebenfalls synchronisieren`.
- Respect importer defaults (omit PDFs/images, separator choice, exact match) when building contexts.

## Documentation & Versioning
- Keep `README.md` and `readme.txt` aligned with new behaviour (release notes under “What’s new in 1.4.0”).
- Maintain Stable Tag / plugin header version parity (current release: 1.4.0).
- Note the dual role of TecAlliance metas: `tt24_article_number` (ArticleNumber) vs. `tt24_tecdoc_article_id` (legacy ID).

## Testing & Logging
- Minimum linting: `php -l` on any changed PHP files.
- Validate the core scenarios:
  - Single primary by article number or SKU (full update).
  - Primary with refs (checkbox off vs. on, respecting limits and “Ref ohne Änderungen”).
  - Refs-only runs (safe-fill only when checkbox/toggle active).
  - Multiple primaries triggering conflict skips.
  - New product creation when no primary exists (if feature engaged).
- Ensure logs capture resolver decisions, ref candidate lists (including over-limit IDs), checkbox/limit reasons, and per-ref outcomes.
