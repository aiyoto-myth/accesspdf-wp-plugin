# AccessPDF — WordPress Media Library PDF Accessibility Auditor

[![License: GPL v2+](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![WordPress](https://img.shields.io/badge/WordPress-6.0--6.8-21759b.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4.svg)](https://www.php.net/)

Free, open-source (GPLv2+), pure-PHP WordPress plugin that audits every `.pdf` attachment in your Media Library for **WCAG 2.1 AA / PDF/UA** structural accessibility risks — with **zero external HTTP calls**, zero file uploads, and zero paywalls.

## Why This Exists

Most WordPress accessibility checkers inspect HTML pages and posts, but miss untagged PDFs, scanned image-only forms, encrypted files, and missing-language documents sitting in your Media Library.

Under the DOJ **ADA Title II** web & document accessibility rule (deadlines: **April 24, 2026** for public entities with populations ≥ 50,000 and **April 26, 2027** for populations < 50,000 and special districts) and the **European Accessibility Act (EAA)**, hosted PDFs must meet **WCAG 2.1 Level AA** and **PDF/UA** standards.

## Key Features (100% Free & Local)

- **Pure-PHP Binary & `/ObjStm` PDF/UA Pre-Checker**: Safely inflates `/FlateDecode` streams (including PDF 1.5+ compressed `/ObjStm` object streams and page content streams) using standard PHP `zlib` — zero external APIs, zero SaaS dependencies, zero uploads.
- **Resilient Batched AJAX Media Library Scan**: Scans PDFs in safe batches of 10 (automatically downgrading to 1-by-1 isolation on server errors) with per-attachment `mtime` + `filesize` postmeta caching and a dynamic PHP memory-safe file-size guard (scaled to `memory_limit`, up to 12 MB) so sites with 1,000+ PDFs never trigger OOMs or gateway timeouts.
- **What It Inspects**:
  - **Tagged Structure** (`/StructTreeRoot`, `/MarkInfo /Marked true`, and XMP `pdfuaid:part`)
  - **Explicit Encryption Detection** (`/Encrypt` flagged cleanly as `ENCRYPTED` instead of fabricating scores)
  - **Document Language** (`/Lang` and XMP `dc:language` — WCAG 3.1.1)
  - **Document Title** (`/Title` including UTF-16BE / octal escapes, XMP `dc:title`, and `/DisplayDocTitle true` — WCAG 2.4.2)
  - **Scanned Image-Only Risk** (`BT`/`Tj`/`TJ` text operators counted strictly on non-image text streams vs embedded `/Subtype /Image` objects — WCAG 1.4.5)
  - **Non-Fillable "Dead Form" Risk** (intake, registration, consent, and application PDFs lacking interactive `/AcroForm` `/Widget` fields — WCAG 4.1.2)
  - **Bookmarks & Image Alt Signals** (`/Outlines` on long documents and `/Alt` presence signals)
- **Unlimited Free Exports**: Filterable, paginated dashboard under **Media → PDF Accessibility**, streaming CSV export (with Excel formula neutralization), and streaming printable HTML reports.

## 1-Click Install (WordPress Dashboard)

1. Download the latest release ZIP: **[`accesspdf-auditor-wp-1.0.2.zip`](https://github.com/aiyoto-myth/accesspdf-wp-plugin/releases/download/v1.0.2/accesspdf-auditor-wp-1.0.2.zip)** (from [Releases](https://github.com/aiyoto-myth/accesspdf-wp-plugin/releases/latest)).
2. In your WordPress admin dashboard, go to **Plugins → Add New → Upload Plugin**.
3. Choose `accesspdf-auditor-wp-1.0.2.zip` and click **Install Now → Activate Plugin**.
4. Open **Media → PDF Accessibility** and click **Scan Media Library**.

### Manual / WP-CLI Install

```bash
wp plugin install https://github.com/aiyoto-myth/accesspdf-wp-plugin/releases/download/v1.0.2/accesspdf-auditor-wp-1.0.2.zip --activate
```

## Technical Pre-Check Disclaimer

AccessPDF performs fast automated structural pre-checks only — it is **not** a substitute for full [veraPDF](https://verapdf.org/) validation, manual screen-reader testing (NVDA / JAWS / VoiceOver), or legal counsel.

## Companion Tools by Sam's Bench

- **Free Zero-Upload Web Checker**: Drag-and-drop PDF pre-checks directly in your browser at **[samsbench.com/pdf-accessibility-checker](https://samsbench.com/pdf-accessibility-checker/)** (100% browser-local, nothing uploaded).
- **Free PDF Accessibility Micro-Tools**:
  - **[ADA Title II PDF Triage Checklist & Budget Estimator](https://samsbench.com/pdf-accessibility-checker/ada-title-ii-pdf-triage-checklist/)** — plan 2026–2027 municipal/public-entity remediation priorities and costs.
  - **[PDF/UA `/StructTreeRoot` Binary Inspector](https://samsbench.com/pdf-accessibility-checker/pdf-ua-structtreeroot-inspector/)** — inspect raw catalog flags (`/StructTreeRoot`, `/MarkInfo`, `/Lang`, `/ViewerPreferences`) locally without Acrobat.
  - **[PAC 2024 Alternative for Mac, Linux & Chromebook](https://samsbench.com/pdf-accessibility-checker/vs-pac-2024-mac/)** — side-by-side comparison and browser-local pre-checker for non-Windows teams.
- **CI / CLI & GitHub Action (MIT)**: Check PDFs automatically in pull requests with [`aiyoto-myth/pdf-ua-precheck`](https://github.com/aiyoto-myth/pdf-ua-precheck).
- **AccessPDF Chrome Extension (Pro $29/mo or $249/yr) & Agency Suite ($45/mo)**: Audit any live website page + every linked PDF on the page in one click with agency white-label HTML/PDF reports and remediation cost estimates — or bundle AccessPDF Pro + ConsentProof Pro in the **$45/mo Agency Suite** (saves $13/mo) → **[samsbench.com/pdf-accessibility-checker](https://samsbench.com/pdf-accessibility-checker/)**.

## License

Licensed under the [GNU General Public License v2.0 or later](LICENSE).
