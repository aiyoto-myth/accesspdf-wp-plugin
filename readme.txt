=== AccessPDF — Media Library PDF Accessibility Auditor ===
Contributors: samsbench
Tags: accessibility, pdf, ada, wcag, pdf-ua
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free, local PHP Media Library PDF accessibility pre-checker with batched AJAX scanning, CSV exports, and printable HTML reports.

== Description ==

Most WordPress accessibility checkers scan HTML pages and posts, but miss untagged PDFs, scanned intake forms, encrypted files, and missing-language brochures sitting in your Media Library.

Under the DOJ **ADA Title II** rule (deadlines: **April 24, 2026** for populations >=50,000 and **April 26, 2027** for populations <50,000 and special districts) and the **European Accessibility Act (EAA)**, hosted PDF documents must meet **WCAG 2.1 Level AA** and **PDF/UA** standards.

**AccessPDF Media Library Auditor** is 100% free, open-source (GPLv2+), and inspects every `.pdf` attachment in your WordPress Media Library directly on your server in pure PHP — with **zero external API calls**, zero file uploads, zero license locks, and zero login walls.

### What AccessPDF Checks (100% Free, Local & Unlimited)

* **Resilient Batched AJAX Media Library Scanner** — Scans PDFs in safe batches of 10 (automatically downgrading to 1-by-1 isolation on server errors) with per-file `mtime` + `filesize` postmeta caching and a dynamic PHP memory-safe guard (2–12 MB) so large Media Libraries (1,000+ PDFs) never trigger PHP OOM or gateway timeouts.
* **Tagged Structure (`/StructTreeRoot`, `/MarkInfo /Marked true`, & `pdfuaid:part`)** — Flags untagged PDFs invisible to screen readers, including PDF 1.5+ files using compressed `/ObjStm` object streams. Flags missing `/Marked true` or missing PDF/UA XMP identifiers as warnings instead of false 100% passes.
* **Explicit Encryption Detection (`/Encrypt`)** — Clearly flags encrypted PDFs as `ENCRYPTED` instead of fabricating fake "Untagged / No Lang" scores.
* **Document Language (`/Lang` & XMP `dc:language`)** — Verifies primary reading language is set (WCAG 3.1.1).
* **Document Title (`/Title`, UTF-16BE & XMP `dc:title`, `/DisplayDocTitle`)** — Catches missing or placeholder titles like "Untitled" (WCAG 2.4.2).
* **Scanned Image-Only Risk** — Analyzes PDF text operators (`BT`/`Tj`/`TJ`) strictly on non-image text streams vs embedded image objects (`/Subtype /Image`) to catch scanned PDFs with no OCR text layer (WCAG 1.4.5).
* **Non-Fillable "Dead Form" Detection** — Flags intake, registration, consent, and application PDFs lacking interactive `/AcroForm` `/Widget` fields (WCAG 4.1.2).
* **Unlimited Free Exports** — View paginated site-wide PDF compliance under **Media -> PDF Accessibility**, filter by Failing/Warnings/Passing/Blocked/Unscanned, export a **full unlimited CSV** (with Excel formula neutralization), and export a **clean streaming printable HTML report** with customizable site/organization header and accent color.

### Technical Pre-Check Disclaimer

AccessPDF performs fast automated structural pre-checks only — it is not a substitute for full veraPDF validation, manual screen-reader testing, or legal counsel.

== Installation ==

1. Upload the `accesspdf-auditor` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins -> Add New -> Upload Plugin**.
2. Activate **AccessPDF — Media Library PDF Accessibility Auditor**.
3. Open **Media -> PDF Accessibility** in your WordPress dashboard and click **Scan Media Library**.

== Frequently Asked Questions ==

= Does this plugin make any external HTTP requests or upload my PDFs? =
No. AccessPDF makes **zero external HTTP requests** and never uploads PDFs or site data to any third-party server. All binary inspection runs 100% locally inside PHP on your own server.

= Is any feature locked behind a license key or paywall? =
No. Every feature in this plugin — batched scanning across unlimited PDFs, full CSV export, and printable HTML report export — is 100% free and open source under GPLv2+.

= Will this time out on a site with 1,000+ PDFs? =
No. Scanning runs via resilient batched AJAX (10 PDFs per request with automatic 1-by-1 fallback on server errors), caches results per attachment using file modification time and file size, paginates the dashboard table (25 rows per page with chunked meta caching), streams exports from cached results, and enforces a dynamic PHP memory-safe file size guard before reading files into memory.

= Does it work on modern PDF 1.5+ files with compressed object streams? =
Yes. AccessPDF safely inflates `/FlateDecode` streams (including `/ObjStm` catalog objects and page content streams) using standard PHP zlib functions.

== Screenshots ==

1. Media -> PDF Accessibility dashboard with batched AJAX scanner, compliance KPIs, and status filters.
2. Detailed binary structure pre-check table flagging untagged PDFs, missing language, encrypted files, scanned images, and dead forms.
3. Printable HTML report and CSV export controls.

== Changelog ==

= 1.0.2 =
* Hardened CSV and HTML exports to stream strictly from cached postmeta (never synchronously parsing unscanned PDFs) and added Excel formula-injection neutralization.
* Added dynamic PHP memory-safe PDF file-size cap (scaled to `memory_limit`), eliminated raw+inflated corpus duplication, and added automatic 1-by-1 batch downgrade & skip recovery in `admin.js`.
* Hardened PDF parser: strictly excludes raw image binary streams from `BT`/`Tj`/`TJ` counting, isolates object stream headers past `endobj`, supports single-pass octal `\ddd` escapes, widens `/Pages` dictionary window to 16,000 chars, and scopes `dc:language` matching.
* Eliminated N+1 SQL queries in the admin dashboard via chunked `update_meta_cache()`, added `uninstall.php`, and updated compatibility to WordPress 6.8.

= 1.0.1 =
* Made the entire plugin 100% free, open-source GPLv2+ with zero license locks and zero external HTTP requests.
* Replaced synchronous Media Library scan with a batched AJAX scanner (10 PDFs/batch), paginated admin table, and memory-safe filesize guard for 1,000+ PDF libraries.
* Added explicit `/Encrypt` detection (`ENCRYPTED` status) and stricter `WARN` grading when `/Marked true` or `pdfuaid:part` XMP identifier is missing.
* Updated ADA Title II deadline dates and added clear technical pre-check disclaimer.

= 1.0.0 =
* Initial release.
