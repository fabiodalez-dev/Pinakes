# API Documentation - Pinakes

> **Technical Documentation for Developers**
> Complete reference for all REST API endpoints available in Pinakes.

---

## Sommario

- [Overview](#overview)
- [Authentication & Security](#authentication--security)
- [Public API (API-key gated)](#public-api-api-key-gated)
- [Response Format](#response-format)
- [Libri API](#libri-api)
- [Prestiti API](#prestiti-api)
- [Utenti API](#utenti-api)
- [Autori API](#autori-api)
- [Generi API](#generi-api)
- [Editori API](#editori-api)
- [Dewey API](#dewey-api)
- [Availability & Calendar API](#availability--calendar-api)
- [Mobile API (/api/v1)](#mobile-api-apiv1)
- [Error Handling](#error-handling)
- [Rate Limiting](#rate-limiting)

---

## Overview

### Base URL
```
http://localhost:8000/api
```

### Technology Stack
- **Framework**: Slim 4 (PSR-7/PSR-15)
- **Database**: MySQL 8.0+ with InnoDB
- **Content-Type**: `application/json`
- **Charset**: UTF-8
- **Response Format**: JSON with DataTables compatibility

### Authentication

Pinakes exposes **two distinct API surfaces** with different authentication models:

| Surface | Routes | Auth |
|---------|--------|------|
| **Internal / admin API** | `/api/libri`, `/api/prestiti`, `/api/utenti`, `/api/autori`, `/api/editori`, `/api/generi/*`, `/api/dewey/*`, `/api/search/*`, `/api/collane/*`, `/api/collocazione/*`, `/api/books/{id}/availability*`, ... | **Session-based** (browser cookies + role middleware). Used by the admin UI / DataTables. |
| **Public API** | `/api/public/*` | **API key** via `ApiKeyMiddleware`. Requires `api.enabled = '1'` in settings and a valid key in the `X-API-Key` (or `Authorization: Bearer`) header. |

The internal endpoints below are **not** intended for third-party integration — they are session-gated through `AuthMiddleware`/`AdminAuthMiddleware` and return HTML-laced DataTables payloads. For programmatic third-party access use the **Public API** described below.

### Protocol
- **HTTP Methods**: GET, POST (with DataTables integration)
- **Content Encoding**: gzip, deflate supported
- **Timeouts**: 30 seconds per request (configurable)

---

## Authentication & Security

### Session Management
```
Session-based authentication via browser cookies
CSRF protection on all POST requests
User role verification per endpoint
```

### Headers Required
```
Content-Type: application/json
Accept: application/json
```

### CSRF Protection
```
POST requests require CSRF token in:
- Request body: csrf_token parameter
- OR HTTP header: X-CSRF-Token
```

### Input Validation
- All parameters type-cast and validated
- Prepared statements prevent SQL injection
- XSS prevention via HTML escaping
- Rate limiting per IP address

---

## Public API (API-key gated)

The public API is the supported entry point for third-party integrations. It is
protected by `App\Middleware\ApiKeyMiddleware` and is independent from the
session-based admin endpoints.

### Enabling the API

1. The setting `api.enabled` must equal `'1'` (Admin → Settings → API tab).
   If disabled, **every** `/api/public/*` request returns `403` (or `429`
   once the per-IP limit below is reached: the limit is checked first).
2. Create an API key (Admin → Settings → Advanced → API Keys). The full key is
   shown **once**, right after creation: copy it then. Only a SHA-256 of the key
   and its first 8 characters are stored (`api_keys.key_hash` /
   `api_keys.key_prefix`, managed by `ApiKeyRepository`), so the settings page
   afterwards shows just the prefix and a lost key cannot be recovered: delete it
   and create a new one. Inactive/unknown keys return `401`. Keys created before
   0.9.6 keep working. After installation, the first API request supplying a
   key or the first visit to the API settings converts the existing keys to
   hashes and clears the plaintext.

Take a database backup before upgrading. The updater can restore the previous
files if installation fails before conversion. To downgrade to a version
before 0.9.6 after conversion, put the site in maintenance mode and restore the
previous application files and the matching pre-upgrade database backup before
reopening it. This restores the keys and their active/inactive state as of that
backup. Keys created after it need to be reissued.

### Passing the key

Provide the key in an HTTP header (either form):
- `X-API-Key: <key>`
- `Authorization: Bearer <key>`

The key is **never** accepted as a `?api_key=` query parameter: query strings
are written to web-server access logs, so a key passed that way leaks to anyone
with log access. Header-only avoids that exposure.

Each authenticated request updates the key's `last_used` timestamp
(non-blocking; failures are logged, not fatal).

### Endpoint: `GET /api/public/books/search`

**Description**: Search the catalogue by code or author and return complete book
records (publisher, genre, authors, current loan status, approved reviews and
active reservation count).

**Handler**: `App\Controllers\PublicApiController::searchBooks`

**Query Parameters** (at least one is required):

| Parameter | Type | Description |
|-----------|------|-------------|
| `ean` | string | Exact match on `libri.ean` |
| `isbn13` | string | Exact match on `libri.isbn13`, or on `libri.isbn_set` (the ISBN shared by the volumes of a set: every volume is returned, and a book that has one carries it as `isbn_set`) |
| `isbn10` | string | Exact match on `libri.isbn10` |
| `author` | string | Partial match (`LIKE %...%`) on author name |

Multiple parameters are combined with **OR**. Soft-deleted books
(`deleted_at IS NULL`) are always excluded. Results are capped at **50** rows.

**Example Request**:

```bash
curl "https://example.com/api/public/books/search?isbn13=9788842935780" \
  -H "X-API-Key: YOUR_KEY"
```

**Example Response** (`200`, pretty-printed JSON):

```json
{
  "results": [
    {
      "id": 156,
      "titolo": "La Divina Commedia",
      "sottotitolo": null,
      "isbn10": "8842935786",
      "isbn13": "9788842935780",
      "ean": null,
      "issn": null,
      "copie_totali": 3,
      "copie_disponibili": 2,
      "classificazione_dewey": "851",
      "collocazione": "A.2.15",
      "stato": "disponibile",
      "editore": { "id": 1, "nome": "Mondadori", "indirizzo": "...", "sito_web": "..." },
      "genere": { "id": 15, "nome": "Poesia", "parent_id": null, "parent_nome": null },
      "autori": [
        { "id": 7, "nome": "Dante Alighieri", "biografia": "...", "data_nascita": "1265-05-29", "data_morte": "1321-09-14", "nazionalita": "Italiana" }
      ],
      "prestito": null,
      "recensioni": [],
      "prenotazioni_attive": 0
    }
  ],
  "count": 1,
  "api_key_name": "Integration X"
}
```

The full per-book object also includes: `data_acquisizione`, `data_pubblicazione`,
`tipo_acquisizione`, `copertina_url`, `descrizione`, `parole_chiave`, `formato`,
`tipo_media`, `peso`, `dimensioni`, `prezzo`, `numero_pagine`, `traduttore`,
`collana`, `numero_serie`, `numero_inventario`, `file_url`,
`audio_url`, `created_at`, `updated_at`. The `prestito` object (when a loan is
active) carries `id`, `data_prestito`, `data_scadenza`, `data_restituzione`,
`stato` and `attivo` only: the borrower is never identified. `recensioni` only
contains reviews with `stato = 'approvata'`; each review's `utente` carries the
reviewer's `nome` and `cognome` only.

Not exposed to API-key holders: the internal notes (`note_varie`, shown only on
the admin book page) and any user account id (neither the reviewer's nor the
borrower's).

**Compatibility note (after 0.9.5):** review objects no longer carry `utente.id`.
Up to 0.9.5 each entry of `recensioni` looked like
`"utente": { "id": 42, "nome": "...", "cognome": "..." }`; it is now
`"utente": { "nome": "...", "cognome": "..." }`. Integrations that keyed reviews
by reviewer must use the review's own `id` instead. Book objects no longer carry
`note_varie` either (up to 0.9.5 it held the internal notes of the record);
there is no replacement field, the notes stay on the admin book page.

**Status Codes**:
- `200 OK`: success
- `400 Bad Request`: no search parameter supplied
- `401 Unauthorized`: missing or invalid API key
- `403 Forbidden`: API disabled (`api.enabled != '1'`)
- `429 Too Many Requests`: more than 60 requests in the current minute from the same client address (see below)
- `500 Internal Server Error`: unhandled error (logged via `SecureLogger`)
- `503 Service Unavailable`: the API key could not be checked (database error during the lookup; logged)

**Error shape** (public API): `{ "error": "<message>", "status": <code> }`.
The `429` is the one exception, see below.

### Rate limit (since 0.9.7)

`GET /api/public/books/search` accepts at most **60 requests per minute per
client address** (`App\Middleware\RateLimitMiddleware(60, 60, 'public_api_search')`
in `app/Routes/web.php`).

- **Who is counted.** The client address is the direct peer (`REMOTE_ADDR`),
  or the address forwarded by a proxy listed as trusted (`ClientIpResolver`);
  a forwarding header from any other host is ignored. IPv4 addresses are
  counted one by one; IPv6 clients share one counter per `/64` network. The
  counter is per address, not per key: several integrations calling from the
  same server share the 60 requests, and one integration spread over several
  addresses gets 60 for each.
- **The window.** It opens with the first request and lasts 60 seconds from
  that moment; then the counter starts again from zero. Every request inside
  the window is counted, the refused ones included, so retrying in a loop does
  not get through sooner.
- **Checked before the key.** The limit is the outermost check: a client over
  the limit gets `429` whatever it sends, including with a valid key, a wrong
  key or with the API disabled (where it would otherwise get `401`/`403`).
  This is deliberate: someone trying keys is slowed down before any key lookup.
- **The response.** Status `429`, headers `Content-Type: application/json` and
  `Retry-After: 60` (always the full window length in seconds, not the time
  left in it), and the generic body of the rate-limit middleware, which does
  **not** follow the public API error shape (no `status` field). The two
  strings go through the translation layer, so on a German, French or Danish
  installation they arrive translated; match on the status code, never on the
  text:

```http
HTTP/1.1 429 Too Many Requests
Content-Type: application/json
Retry-After: 60

{"error":"Too many requests","message":"Rate limit exceeded. Please try again later."}
```

An integration that needs more (for example looking up a long list of ISBNs
one by one) should pace its calls to one per second, or wait `Retry-After`
seconds whenever it receives a `429` and then resume.

---

## Response Format

### Success Response (DataTables Format)
```json
{
  "draw": 1,
  "recordsTotal": 150,
  "recordsFiltered": 25,
  "data": [
    {
      "id": 123,
      "campo1": "valore1",
      "campo2": "valore2",
      "actions": "<a href=\"...\">Dettagli</a> | <a href=\"...\">Modifica</a>"
    }
  ]
}
```

### Fields
| Field | Type | Description |
|-------|------|-------------|
| `draw` | int | Echo back from request (for DataTables sync) |
| `recordsTotal` | int | Total records in database |
| `recordsFiltered` | int | Records after filtering |
| `data` | array | Array of result objects |

### Error Response
```json
{
  "error": "Detailed error message",
  "code": "ERROR_CODE",
  "timestamp": "2025-10-19T12:34:56Z"
}
```

---

## Libri API

### Endpoint: `GET /api/libri`

**Description**: List all books with advanced filtering and pagination

**Authentication**: Required (session)

**Query Parameters**:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `draw` | int | 1 | DataTables draw counter |
| `start` | int | 0 | Pagination offset |
| `length` | int | 10 | Records per page |
| `search_text` | string | "" | Search by title, subtitle, or author |
| `search_isbn` | string | "" | Search by ISBN-10 or ISBN-13 |
| `categoria_filter` | int | 0 | Filter by category ID |
| `genere_filter` | int | 0 | Filter by genre ID |
| `sottogenere_filter` | int | 0 | Filter by subgenre ID |
| `editore_filter` | int | 0 | Filter by publisher ID |
| `autore_id` | int | 0 | Filter by author ID |
| `stato_filter` | string | "" | Filter by status (disponibile, prestato, etc) |
| `collocazione_id` | int | 0 | Filter by shelf position ID |
| `acq_from` | date | "" | Acquisition date range start (YYYY-MM-DD) |
| `acq_to` | date | "" | Acquisition date range end |
| `pub_from` | date | "" | Publication date start |
| `pub_to` | date | "" | Publication date end |
| `anno_from` | int | "" | Publication year start |
| `anno_to` | int | "" | Publication year end |

**Example Request**:

```bash
curl "http://localhost:8000/api/libri?draw=1&start=0&length=20&search_text=Dante&genere_filter=5"
```

**Example Response**:

```json
{
  "draw": 1,
  "recordsTotal": 1542,
  "recordsFiltered": 12,
  "data": [
    {
      "id": 156,
      "titolo": "La Divina Commedia",
      "autore": "Dante Alighieri",
      "editore": "Mondadori",
      "isbn13": "9788842935780",
      "stato": "disponibile",
      "collocazione": "A.2.15",
      "data_acquisizione": "2024-10-15",
      "anno_pubblicazione": 2023,
      "prezzo": 25.99,
      "copie_totali": 3,
      "copie_disponibili": 2,
      "actions": "<a href=\"/admin/libri/156\">Dettagli</a> | <a href=\"/admin/libri/156/modifica\">Modifica</a>"
    }
  ]
}
```

**Status Codes**:
- `200 OK`: Success
- `400 Bad Request`: Invalid parameters
- `401 Unauthorized`: Not authenticated
- `500 Internal Server Error`: Database error

---

## Prestiti API

### Endpoint: `GET /api/prestiti`

**Description**: List all loans with advanced filtering (DataTables). Handler:
`App\Controllers\PrestitiApiController::list`.

**Authentication**: Required (session, **admin** role via `AdminAuthMiddleware`).
Rate limited to **30 requests/minute** (`RateLimitMiddleware`).

**Query Parameters**:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `draw` | int | 1 | DataTables draw counter |
| `start` | int | 0 | Pagination offset |
| `length` | int | 10 | Records per page |
| `utente_id` | int | 0 | Filter by user ID |
| `libro_id` | int | 0 | Filter by book ID |
| `attivo` | int | -1 | Filter by active status (0=returned, 1=active, -1=all) |
| `from` | date | "" | Loan date range start (YYYY-MM-DD) |
| `to` | date | "" | Loan date range end |
| `stato_specifico` | string | "" | Filter by a specific `prestiti.stato` value (see Loan States below) |
| `search_value` | string | "" | Search by book title, user name, or staff name |

**Example Request**:

```bash
curl "http://localhost:8000/api/prestiti?draw=1&start=0&length=10&attivo=1&stato_specifico=in_corso"
```

**Example Response**:

```json
{
  "draw": 1,
  "recordsTotal": 142,
  "recordsFiltered": 8,
  "data": [
    {
      "id": 45,
      "libro": "La Divina Commedia",
      "utente": "Mario Rossi",
      "data_prestito": "2025-10-10",
      "data_restituzione": null,
      "data_scadenza": "2025-10-24",
      "stato": "in_corso",
      "attivo": 1,
      "processed_by": "Admin System",
      "giorni_rimanenti": 5,
      "in_ritardo": false,
      "actions": "<a href=\"/admin/prestiti/45/dettagli\">Dettagli</a> | <a href=\"/admin/prestiti/45/restituito\">Restituito</a>"
    }
  ]
}
```

**Loan States** (`prestiti.stato`, as validated in `PrestitiController`):

```text
pendente       → Request pending admin approval
prenotato      → Reservation/request approved (queued)
da_ritirare    → Approved, awaiting pickup
in_corso       → Active loan, in user's possession
in_ritardo     → Past due date
restituito     → Returned and closed
perso          → Lost
danneggiato    → Damaged
annullato      → Cancelled
scaduto        → Expired (e.g. pickup window elapsed)
```

The boolean `attivo` flag is `1` while the loan occupies a copy
(`prenotato`, `da_ritirare`, `in_corso`, `in_ritardo`) and `0` once closed.

---

## Utenti API

### Endpoint: `GET /api/utenti`

**Description**: List all users with filtering (DataTables). Handler:
`App\Controllers\UtentiApiController::list`.

**Authentication**: Required (session, **admin** role via `AdminAuthMiddleware`).
Rate limited to **30 requests/minute**.

**Query Parameters**:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `draw` | int | 1 | DataTables draw counter |
| `start` | int | 0 | Pagination offset |
| `length` | int | 10 | Records per page |
| `search_text` | string | "" | Search by name, email, phone, or card code |
| `role_filter` | string | "" | Filter by user type (standard, admin, bibliotecario) |
| `status_filter` | string | "" | Filter by status (attivo, sospeso, bloccato) |
| `created_from` | date | "" | Account creation date start (YYYY-MM-DD) |

**Example Request**:

```bash
curl "http://localhost:8000/api/utenti?draw=1&start=0&length=20&role_filter=admin"
```

**Example Response**:

```json
{
  "draw": 1,
  "recordsTotal": 245,
  "recordsFiltered": 5,
  "data": [
    {
      "id": 12,
      "nome": "Mario",
      "cognome": "Rossi",
      "email": "mario.rossi@example.com",
      "telefono": "02-1234567",
      "tipo_utente": "standard",
      "stato": "attivo",
      "codice_tessera": "LIB-2024-00012",
      "data_scadenza_tessera": "2026-10-19",
      "created_at": "2024-10-19T10:30:00Z",
      "prestiti_attivi": 2,
      "prestiti_in_ritardo": 0,
      "actions": "<a href=\"/admin/utenti/12\">Dettagli</a> | <a href=\"/admin/utenti/12/modifica\">Modifica</a>"
    }
  ]
}
```

---

## Autori API

### Endpoint: `GET /api/autori`

**Description**: List all authors with filtering

**Authentication**: Required (session)

**Query Parameters**:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `draw` | int | 1 | DataTables draw counter |
| `start` | int | 0 | Pagination offset |
| `length` | int | 10 | Records per page |
| `search_text` | string | "" | Search by name |
| `search_nazionalita` | string | "" | Filter by nationality |
| `nascita_from` | year | "" | Birth year start |
| `nascita_to` | year | "" | Birth year end |

**Example Response**:

```json
{
  "draw": 1,
  "recordsTotal": 1203,
  "recordsFiltered": 5,
  "data": [
    {
      "id": 156,
      "nome": "Dante",
      "cognome": "Alighieri",
      "nome_completo": "Dante Alighieri",
      "data_nascita": "1265-05-29",
      "data_morte": "1321-09-14",
      "nazionalita": "Italiana",
      "biografia": "Poeta fiorentino del Medioevo...",
      "libri_count": 45,
      "actions": "<a href=\"/admin/autori/156\">Dettagli</a>"
    }
  ]
}
```

---

## Generi API

### Endpoint: `GET /api/generi/search`

**Description**: Search genres/subgenres (autocomplete)

**Authentication**: Required (session)

**Query Parameters**:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `q` | string | "" | Search query (min 1 char) |
| `limit` | int | 20 | Max results (max 50) |

**Example Request**:

```bash
curl "http://localhost:8000/api/generi/search?q=fan&limit=10"
```

**Example Response**:

```json
[
  {
    "id": 15,
    "label": "Fantasy",
    "nome": "Fantasy",
    "parent_id": null,
    "tipo": "genere"
  },
  {
    "id": 42,
    "label": "Urban Fantasy (Fantasy)",
    "nome": "Urban Fantasy",
    "parent_id": 15,
    "parent_nome": "Fantasy",
    "tipo": "sottogenere"
  }
]
```

---

## Editori API

### Endpoint: `GET /api/editori`

**Description**: List all publishers

**Authentication**: Required (session)

**Query Parameters**:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `draw` | int | 1 | DataTables draw counter |
| `start` | int | 0 | Pagination offset |
| `length` | int | 10 | Records per page |
| `search_text` | string | "" | Search by publisher name |
| `search_sito` | string | "" | Search by website |
| `created_from` | date | "" | Creation date start |

**Example Response**:

```json
{
  "draw": 1,
  "recordsTotal": 342,
  "recordsFiltered": 3,
  "data": [
    {
      "id": 1,
      "nome": "Mondadori",
      "sito_web": "https://www.mondadori.it",
      "email": "info@mondadori.it",
      "telefono": "02-74417101",
      "indirizzo": "Via Mondadori 1, Milano",
      "libri_count": 156,
      "created_at": "2024-10-15T09:00:00Z",
      "actions": "<a href=\"/admin/editori/1\">Dettagli</a>"
    }
  ]
}
```

---

## Dewey API

### Endpoint: `GET /api/dewey/categories`

**Description**: Get Dewey Decimal Classification main categories

**Authentication**: Required (session)

**Example Response**:

```json
[
  {
    "codice": "000",
    "nome": "Generalità - Informatica",
    "descrizione": "Informatica, generalità"
  },
  {
    "codice": "100",
    "nome": "Filosofia",
    "descrizione": "Filosofia e discipline correlate"
  },
  {
    "codice": "200",
    "nome": "Religione",
    "descrizione": "Religione, bibbia, teologia"
  }
]
```

### Endpoint: `GET /api/dewey/divisions/{category}`

**Description**: Get divisions within a Dewey category

**Example**:
```bash
curl "http://localhost:8000/api/dewey/divisions/000"
```

---

## Availability & Calendar API

These session-protected endpoints back the loan/reservation UI and the
per-book availability calendar. They require a logged-in user with one of the
roles `admin`, `staff`, `standard`, `premium` (`AuthMiddleware`).

### Endpoint: `GET /api/books/{id}/availability`

Returns the live availability snapshot for a single book.

```json
{
  "available": true,
  "copies_available": 2,
  "copies_total": 3,
  "next_due_date": null,
  "queue": 0
}
```

- `available` is `true` when `copie_disponibili > 0`.
- `next_due_date` is the earliest `data_scadenza` among **active** loans
  (`prestiti.attivo = 1`), only populated when no copies are available.
- `queue` counts active reservations (`prenotazioni.stato = 'attiva'`).
- Soft-deleted books return `404` with `{ "success": false, "message": "..." }`.

### Endpoint: `GET /api/books/{id}/availability-calendar`

Per-day availability for the next *N* days, used by the calendar widget.

| Parameter | Type | Default | Notes |
|-----------|------|---------|-------|
| `days` | int | 60 | Clamped to `1..180` (values `< 1` reset to 30) |

```json
{
  "total_copies": 3,
  "days": [ { "date": "2026-06-04", "available": 2 } ]
}
```

Backed by `ReservationsController::getBookAvailabilityData()`.

### Endpoint: `GET /api/libri/{id}/disponibilita`

Frontend-facing availability summary (used by the public book page calendar),
computed over a 180-day horizon.

```json
{
  "copie_disponibili": 2,
  "copie_totali": 3,
  "first_available": "2026-06-04"
}
```

### Endpoint: `GET {api_book}/{id}/availability`

Locale-aware variant registered per active locale via
`RouteTranslator::getRouteForLocale('api_book', $locale)` (e.g.
`/api/libro/{id}/availability` in Italian, `/api/book/{id}/availability` in
English). Returns `unavailable_dates`, `earliest_available` and the per-day
`days` array over a 180-day window. A day with state `waitlist` still has no
physical copy available and remains in `unavailable_dates`, but a reader can
request a place in the queue for that day. `earliest_queue` gives the first
such start date, or `null`.

### Calendar export: `GET /calendar/events.ics`

Dynamically generated iCalendar feed of library events (also served at the
legacy path `/storage/calendar/library-calendar.ics`). `Content-Type:
text/calendar`.

---

## Mobile API (/api/v1)

The companion app talks to a separate, versioned API provided by the bundled
**mobile-api** plugin (inactive by default; app access must also be enabled in
its settings). It has its own bearer-token authentication and the
`{data, meta, error}` envelope. The authoritative contract is the OpenAPI 3.1
document the instance serves itself:

- `GET /api/v1/openapi.json` — machine-readable contract (every route below is documented there)
- `GET /api/v1/docs` — Swagger UI

Mobile API 1.6.0 adds (all advertised in `GET /api/v1/health` → `features`):

| Area | Routes | Access |
|------|--------|--------|
| Staff content area (`staff_catalog`) | `/staff/lookups`, `/staff/isbn/{isbn}`, `/staff/books[/{id}[/copies\|/cover]]`, `/staff/authors[/{id}]`, `/staff/publishers[/{id}]`, `/staff/genres`, `/staff/shelves[/{id}/levels\|/next-position]` | bearer token of an `admin` or `staff` account; any other role gets `403 forbidden` |
| Offline catalogue (`catalog_sync`) | `GET /catalog/sync?since=&cursor=&limit=` | any authenticated account |
| Personal loans calendar (`calendar_feed`) | `GET/POST/DELETE /me/calendar[/token]`, `GET /calendar/feed/{token}.ics` | bearer token; the feed itself is public and protected by its 256-bit secret URL, revocable and rotatable, and contains no personal data |

Book creation and editing from the app go through the same pipeline as the
admin book form (`LibriController::store()/update()`), so hooks, duplicate
checks, copies, collocation and the activity log behave identically.

Mobile API 1.7.0 adds the staff desk and catalogue tools. Each area is
advertised by its own `features.staff_<area>` flag in `/health`, which is true
only when the server mounts its routes (and the plugin it needs is active):

| Area (flag) | Routes | Notes |
|-------------|--------|-------|
| Circulation (`staff_circulation`) | `/staff/circulation/summary`, `/staff/loans[/{id}[/approve\|/reject\|/pickup\|/cancel-pickup\|/return\|/renew\|/recall\|/receipt.pdf\|/receipt/email]]`, `/staff/loans/return-by-code`, `/staff/loans/bulk-extend`, `/staff/loans/bulk-recall`, `/staff/reservations[/{id}[/cancel]]`, `/staff/users[/{id}]`, `/staff/copies/by-code`, `/staff/books/{id}/queue`, `/staff/books/{id}/availability` | 404 `feature_disabled` in catalogue mode. `POST /staff/loans` and `POST /staff/reservations` accept an `Idempotency-Key` header: a retry with the same key returns the original record (200, `meta.replayed`) |
| Copies (`staff_copies`) | `/staff/copies/{id}` (GET/PUT/DELETE), `inventory_number` on `POST /staff/books/{id}/copies` | refusals with stable codes: `copy_on_loan`, `copy_held`, `copy_in_circulation`, `copy_has_history` |
| Series (`staff_series`) | `/staff/series[/suggest\|/{id}[/rename\|/merge\|/books[/{bookId}]\|/parent-work]]` | addressed by `collane.id` |
| Merges (`staff_merges`) | `/staff/authors/duplicates`, `/staff/authors/merge`, `/staff/publishers/merge`, `/staff/genres/{id}/merge` | |
| Labels (`staff_labels`) | `/staff/books/{id}/labels/book.pdf`, `/staff/books/{id}/labels/copies.pdf`, `/staff/settings/labels` | |
| Imports (`staff_imports`, `staff_librarything`) | `/staff/imports[/{id}[/chunk]]`, `/staff/imports/example.csv`, `/staff/imports/history/{importId}/errors.csv`, `/staff/exports/librarything.tsv` | the job lives in `mobile_import_jobs` (24 h); chunks in order, one at a time |
| Covers (`staff_covers`) | `/staff/covers/missing`, `/staff/books/{id}/cover/fetch`, `/staff/covers/sync`, `/staff/enrich[/batch\|/cron]` | sync and batch are synchronous (minutes), rate limited 1 per 2 minutes |
| Desiderata (`staff_desiderata`) | `/staff/desiderata/offers[/{id}[/accept\|/reject\|/receive]]`, `/staff/desiderata/wanted[/{bookId}/receive]` | desiderata plugin |
| Archives (`staff_archives`) | `/staff/archives[/lookups\|/{id}[/cover\|/documents[/{fileId}]\|/authorities[/{authorityId}]]]`, `/staff/archives/authorities[/{id}]` | archives plugin; unpublished units included |
| FRBR works (`staff_frbr`) | `/staff/works[/{id}[/expressions]]`, `/staff/works/expressions/{id}`, `/staff/books/{id}/work` | frbr-lrm plugin |
| Digital attachments (`staff_digital_library`) | `POST /staff/books/{id}/digital` | digital-library plugin; returns the URL to save with `PUT /staff/books/{id}` |
| Periodicals desk (`staff_periodicals`) | `/api/v1/periodicals/staff/{scan-lookup,issues/{id}/receive,issues/{id}/claim,years/{id}/issues,{id}/years,subscriptions[/{id}]}` | mounted by the emeroteca plugin |
| Book club management (`staff_bookclub`) | `/api/v1/bookclub/staff/clubs[/{id}[/workflow\|/members[/{memberId}]]]` | mounted by the book-club plugin |

Every write is delegated in-process to the same web controller the admin page
uses (loans, reservations, copies, series, merges, labels, imports, covers,
desiderata, archives), so locks, eligibility, emails, hooks and the activity
log are identical; the audit source is the web's (`manual`, `approval`,
`pickup`, `return`, …) with the token's operator as the actor.

---

## Error Handling

### HTTP Status Codes

| Code | Meaning | Example |
|------|---------|---------|
| `200` | OK - Request successful | Data returned |
| `400` | Bad Request - Invalid params | Missing required field |
| `401` | Unauthorized - Not authenticated | Session expired |
| `403` | Forbidden - No permission | Admin-only endpoint |
| `404` | Not Found - Resource doesn't exist | Invalid ID |
| `500` | Server Error | Database connection failed |
| `503` | Service Unavailable | Maintenance mode |

### Error Response Format
```json
{
  "error": "Database prepare failed",
  "code": "DB_PREPARE_ERROR",
  "timestamp": "2025-10-19T12:34:56Z",
  "details": {
    "query": "SELECT ...",
    "error_info": "Syntax error in query"
  }
}
```

### Common Errors

#### Database Connection Failure
```json
{
  "error": "Database prepare failed",
  "code": "DB_ERROR"
}
```
**Solution**: Check MySQL server is running and credentials are valid.

#### Invalid Parameter Type
```json
{
  "error": "Invalid parameter type",
  "code": "INVALID_PARAM",
  "parameter": "start",
  "expected": "integer"
}
```
**Solution**: Ensure parameters match expected types.

#### Missing CSRF Token
```json
{
  "error": "CSRF token missing or invalid",
  "code": "CSRF_ERROR"
}
```
**Solution**: Include valid CSRF token in request body or header.

---

## Rate Limiting

> **Implementation note**: Rate limiting is enforced by
> `App\Middleware\RateLimitMiddleware`, applied per-route. The DataTables
> endpoints `/api/prestiti` and `/api/utenti` are limited to **30
> requests/minute**; the Public API search to **60 requests/minute per client
> address**, checked before the API key (exact behaviour and 429 response in
> [Public API › Rate limit](#rate-limit-since-097)). The illustrative per-category limits and
> `X-RateLimit-*` headers below are indicative guidance, not a global
> guarantee for every endpoint.

### Limits per User Session
```
- List endpoints (libri, prestiti, utenti): 100 requests/minute
- Search endpoints (generi, autori): 200 requests/minute
- Special endpoints (dewey): 50 requests/minute
```

### Rate Limit Headers
```
X-RateLimit-Limit: 100
X-RateLimit-Remaining: 87
X-RateLimit-Reset: 1698156896
```

### 429 Too Many Requests
```json
{
  "error": "Rate limit exceeded",
  "code": "RATE_LIMIT",
  "retry_after": 60
}
```

---

## Query Optimization Tips

### DataTables Parameters
For optimal performance with DataTables:

```javascript
// Send correct parameters
{
  draw: 1,           // Should increment
  start: 0,          // Pagination offset
  length: 25,        // Records per page (recommended: 10-50)
  search_text: "...",// Search term
  // ... other filters
}
```

### Indexing
Ensure database indexes on:
- `libri.titolo`
- `libri.isbn10`, `libri.isbn13`
- `prestiti.utente_id`, `prestiti.libro_id`
- `utenti.email`
- `autori.nome`, `autori.cognome`

### Batch Operations
For bulk operations, make sequential requests:
```bash
# Instead of single large request
for i in {1..10}; do
  curl "http://localhost:8000/api/libri?start=$((i*100))&length=100"
done
```

---

## Security Best Practices

1. **Always use HTTPS** in production
2. **Validate all input** on client and server
3. **Use parameterized queries** (already done in API)
4. **Implement rate limiting** per IP
5. **Add request logging** for audit trail
6. **Use API keys** for third-party integrations
7. **Enable CORS** only for trusted domains
8. **Encrypt sensitive data** in transit and at rest

---

## Integration Examples

### JavaScript (Fetch API)
```javascript
const response = await fetch('/api/libri', {
  method: 'GET',
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json'
  },
  credentials: 'include' // Include session cookies
});

const data = await response.json();
console.log(data.data); // Array of books
```

### Python (Requests)
```python
import requests

session = requests.Session()
response = session.get('http://localhost:8000/api/libri', params={
    'draw': 1,
    'start': 0,
    'length': 20,
    'search_text': 'Dante'
})

data = response.json()
print(f"Total: {data['recordsTotal']}")
print(f"Filtered: {data['recordsFiltered']}")
for book in data['data']:
    print(f"- {book['titolo']}")
```

### cURL
```bash
curl -b cookies.txt \
  "http://localhost:8000/api/libri" \
  -H "Accept: application/json" \
  -d "draw=1&start=0&length=10"
```

---

## Version History

| Version | Date | Changes |
|---------|------|---------|
| 1.0.0 | 2025-10-19 | Initial API documentation |
| 1.1.0 | 2026-06-04 | Documented the API-key-gated Public API (`/api/public/books/search`), the availability & calendar endpoints, the correct loan states, and the admin/rate-limit auth on `/api/prestiti` and `/api/utenti`. |

---

## Support

For API issues or questions:
1. Check this documentation
2. Review application logs in `storage/logs/`
3. Verify database connectivity
4. Check CSRF token validity
5. Contact development team

---

*Last Updated: 4 Giugno 2026*
*API Version: 1.1.0*
*Documentation Version: 1.1.0*
