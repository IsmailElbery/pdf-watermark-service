# 💧 PDF Watermark Service

[![Docker Pulls](https://img.shields.io/docker/pulls/ismailelbery/pdf-watermark-service?style=flat-square)](https://hub.docker.com/r/ismailelbery/pdf-watermark-service)
[![Tests](https://img.shields.io/github/actions/workflow/status/IsmailElbery/pdf-watermark-service/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/IsmailElbery/pdf-watermark-service/actions)
[![License](https://img.shields.io/github/license/IsmailElbery/pdf-watermark-service?style=flat-square)](LICENSE.md)

A self-hosted, Docker-ready **watermarking microservice** with a simple HTTP API. Send it a PDF (or a Word/Excel/PowerPoint file) and get back a watermarked PDF — with full **Arabic / RTL text support**.

Built with PHP (FPDI + tFPDF) and LibreOffice headless for Office-to-PDF conversion. No third-party APIs, no documents leaving your infrastructure — ideal for government, legal, and enterprise environments with strict data-residency requirements.

---

## ✨ Features

- 📄 **PDF watermarking** — diagonal, header, footer, center, or tiled text watermarks
- 📝 **Office file support** — `.doc`, `.docx`, `.xls`, `.xlsx`, `.ppt`, `.pptx` are converted to PDF via LibreOffice, then watermarked
- 🌐 **Arabic & RTL text** — proper glyph shaping for Arabic watermarks (e.g. «سري», «مسودة»)
- 🖼️ **Image watermarks** — stamp PNG/JPEG logos or seals with configurable opacity
- 🎛️ **Full control** — font size, color, opacity, rotation, position, page range
- 🔢 **Dynamic variables** — inject `{user}`, `{date}`, `{ip}`, `{page}` into watermark text for traceability
- 🐳 **Single Docker container** — one `docker run` and you're live
- 🔐 **API key auth** + optional rate limiting
- 🚫 **Stateless** — files are processed in a per-request temp dir and deleted immediately

---

## 🚀 Quick Start

### Docker (recommended)

```bash
docker run -d \
  -p 8080:80 \
  -e API_KEY=your-secret-key \
  ismailelbery/pdf-watermark-service:latest
```

### Docker Compose

```yaml
services:
  watermark:
    image: ismailelbery/pdf-watermark-service:latest
    ports:
      - "8080:80"
    environment:
      API_KEY: your-secret-key
      MAX_FILE_SIZE: 50M
      DEFAULT_OPACITY: 0.15
```

---

## 📡 API Reference

### `POST /v1/watermark`

Watermark a document. Accepts `multipart/form-data`.

| Field        | Type   | Required | Description                                            |
|--------------|--------|----------|--------------------------------------------------------|
| `file`       | file   | ✅       | PDF, DOC, DOCX, XLS, XLSX, PPT, or PPTX                |
| `text`       | string | ✅*      | Watermark text (supports Arabic). *Or use `image`.     |
| `image`      | file   | —        | PNG/JPEG watermark instead of text                     |
| `user`       | string | —        | Value substituted into `{user}` in the watermark text  |
| `position`   | string | —        | `diagonal` (default), `header`, `footer`, `tiled`, `center` |
| `opacity`    | float  | —        | `0.05`–`1.0` (default `0.15`)                          |
| `font_size`  | int    | —        | `6`–`200` (default `48`)                               |
| `color`      | string | —        | Hex color, default `#FF0000`                           |
| `rotation`   | int    | —        | `-180`–`180` degrees, default `45` for diagonal, else `0` |
| `pages`      | string | —        | e.g. `all` (default), `1`, `1-3`, `2,5,7`, `1-3,7`     |

**Example — Arabic confidential stamp:**

```bash
curl -X POST http://localhost:8080/v1/watermark \
  -H "Authorization: Bearer your-secret-key" \
  -F "file=@contract.docx" \
  -F "text=سري للغاية - {user} - {date}" \
  -F "user=ahmed" \
  -F "position=diagonal" \
  -F "opacity=0.2" \
  -o contract-watermarked.pdf
```

**Example — tiled traceability watermark:**

```bash
curl -X POST http://localhost:8080/v1/watermark \
  -H "Authorization: Bearer your-secret-key" \
  -F "file=@report.pdf" \
  -F "text=CONFIDENTIAL - {user} - {ip}" \
  -F "user=sara" \
  -F "position=tiled" \
  -F "font_size=14" \
  -o report-watermarked.pdf
```

**Errors** come back as JSON with a request id you can correlate with the container logs:

```json
{ "error": "Provide exactly one of: text or image.", "request_id": "0c9c…" }
```

`422` = invalid input (including encrypted/unsupported PDFs), `401` = bad API key, `429` = rate limited, `500` = server error. Every response carries an `X-Request-Id` header.

### `GET /v1/health`

Returns service status, LibreOffice availability, and container sanity checks:

```json
{
  "status": "ok",
  "libreoffice": "available",
  "version": "1.0.0",
  "checks": { "tmp_writable": true, "font_loaded": true }
}
```

`status` flips to `degraded` when a check fails.

---

## 🧩 Laravel Integration Example

```php
use Illuminate\Support\Facades\Http;

$response = Http::withToken(config('services.watermark.key'))
    ->attach('file', file_get_contents($path), 'document.pdf')
    ->post(config('services.watermark.url') . '/v1/watermark', [
        'text'     => 'سري - {user} - {date}',
        'user'     => auth()->user()->name,
        'position' => 'diagonal',
        'opacity'  => 0.2,
    ]);

Storage::put('watermarked/document.pdf', $response->body());
```

---

## 🏗️ Architecture

```
                       ┌──────────────────────────────┐
  PDF ────────────────▶│                              │
                       │   FPDI + tFPDF               │
  DOCX ──┐             │   • import pages             │──▶ Watermarked
  XLSX ──┼─▶ LibreOffice (headless) ─▶ PDF ─▶         │       PDF
  PPTX ──┘             │   • Arabic shaping (ar-php)  │
                       │   • overlay watermark layer  │
                       └──────────────────────────────┘
```

1. Office files are converted to PDF using `soffice --headless --convert-to pdf`, each conversion in its own LibreOffice profile.
2. Each page is imported as an FPDI template (non-watermarked pages are copied through unchanged).
3. Arabic watermark text is shaped (joined glyphs, RTL order) before rendering.
4. The watermark layer is drawn with the requested transparency, rotation, and position.
5. The result is streamed back; the per-request temp dir is always deleted.

---

## ⚙️ Environment Variables

| Variable           | Default  | Description                          |
|--------------------|----------|--------------------------------------|
| `API_KEY`          | —        | Required bearer token                |
| `APP_DEBUG`        | `false`  | Return real error messages in JSON   |
| `MAX_FILE_SIZE`    | `50M`    | Upload limit                         |
| `MAX_PAGES`        | `500`    | Reject PDFs with more pages          |
| `DEFAULT_OPACITY`  | `0.15`   | Used when not provided per-request   |
| `DEFAULT_FONT`     | `Amiri`  | Bundled Arabic-capable font          |
| `SOFFICE_BIN`      | `soffice`| LibreOffice binary path              |
| `SOFFICE_TIMEOUT`  | `120`    | Office→PDF conversion timeout (sec)  |
| `RATE_LIMIT`       | `60`     | Requests per minute per key (APCu)   |
| `TRUSTED_PROXY`    | `false`  | Honor `X-Forwarded-For` for `{ip}`   |
| `TMP_TTL_SECONDS`  | `3600`   | Safety cleanup for leftover temp dirs |

---

## 🛠️ Local Development

```bash
git clone https://github.com/IsmailElbery/pdf-watermark-service.git
cd pdf-watermark-service
composer install
cp .env.example .env   # set API_KEY
php -S localhost:8080 -t public
```

Requirements: PHP 8.2+ (`fileinfo`, `mbstring`, `gd`); LibreOffice on `PATH` for Office-file support (PDF watermarking works without it).

Run the test suite:

```bash
composer test
```

Tests that need LibreOffice are skipped automatically when `soffice` is not installed.

---

## 🗺️ Roadmap

- [ ] QR code watermarks (verification links)
- [ ] Async mode with webhook callback for large batches
- [ ] S3-compatible input/output (process by URL)
- [ ] Per-page different watermark text

## 🤝 Contributing

Issues and PRs are welcome. Please include a failing test when reporting watermark-rendering bugs, along with a sample (non-sensitive) document.

## 📄 License

The MIT License (MIT). See [LICENSE.md](LICENSE.md) for details.

---

Built by [Ismail Elbery](https://github.com/IsmailElbery) — extracted from production document pipelines handling thousands of bilingual government documents.
