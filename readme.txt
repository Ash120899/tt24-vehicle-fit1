=== TT24 TecDoc Tools (TecAlliance) ===
Contributors: timetec24
Tags: tecalliance, tecdoc, woocommerce, vehicle fit
Requires at least: 6.0
Tested up to: 6.6
Stable tag: 1.4.0
License: Proprietary

== Description ==
Unified TecAlliance importer for WooCommerce (Vehicle Fit). Supports OEM/IAM normalization, PDFs, images and fitment sync.

== What's new in 1.4.0 ==
* Minimal matching path: only `tt24_article_number` (TecAlliance ArticleNumber) and `_sku` are queried.
* Linked Ref safe-fill limit sourced from importer settings (default 50 per article).
* Preview UI copy in German (PRIMÄR / REFS / KONFLIKT badges + safe-fill checkbox text).
* Deterministic tie-break for multiple primaries plus clearer German summary totals (incl. `Ref ohne Änderungen`).
* Safe-fill only fills empty technical metas (supplier ID, UID, GTIN, OEM/IAM, compat, PDFs, condition) and never touches commercial content nor an existing `tt24_article_number`.
* Monthly OEM/IAM refresh (day 21) can safe-fill linked Ref products via the same resolver/limit when enabled in settings.

== Changelog ==
= 1.4.0 =
* Streamlined primary matching to only `tt24_article_number` (ArticleNumber) then `_sku`, with tie-break priority.
* Added German preview badges/messages and safe-fill checkbox wired to importer execution.
* Safe-fill limit now read from settings and enforced via a single query per article (plus `Ref ohne Änderungen` totals).
* OEM/IAM monthly sync can optionally safe-fill linked Ref products (settings toggle + shared safe-fill limit and logging).
* Documented the canonical ArticleNumber meta (`tt24_article_number`) and retained `tt24_tecdoc_article_id` for legacy IDs.
