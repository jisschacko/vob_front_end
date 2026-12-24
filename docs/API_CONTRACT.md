# Admin Panel REST API v1 - contract for the Vendor Onboarding Platform (VOB)

Source of truth for the VOB build. The Admin Panel repo owns this file; copy it into the VOB repo and re-copy when it changes.
Implementation: `routes/api.php`, `app/Http/Controllers/Api/V1/`, `app/Services/TotFormService.php`, `config/tot_form.php`.

## 1. Who may call, and what failure looks like

- Base URL: the Admin Panel (private network), prefix `/api/v1`. Only the VOB server's egress IP (`VOB_ALLOWED_IPS`) may reach `/api/*`; this is the only IP allow-list the app enforces (the web UI has none and is kept internal at network level).
- **Anything that fails the gate returns a plain `404`** (wrong IP, missing/invalid signature, replayed nonce, malformed credential envelope). VOB must treat a `404` on login as "request rejected", not as "no such resource".
- Every call is logged in Admin `api_logs` (sign-in codes, tokens, the encrypted header and bank/PAN/GST numbers are redacted or masked). VOB must log its own calls to its own `api_logs` the same way.
- All responses are JSON. VOB sends `Accept: application/json` and `Content-Type: application/json`.

## 2. Request signing (every call, including login)

Shared secret: `API_HMAC_SECRET` (Admin) = `ADMIN_API_HMAC_SECRET` (VOB), owner generated (`openssl rand -base64 48`).

Headers:

| Header | Value |
|---|---|
| `X-Timestamp` | unix seconds; must be within 300 s of Admin's clock |
| `X-Nonce` | 16-128 random characters, unique per request (a nonce is accepted once) |
| `X-Signature` | lowercase hex `HMAC_SHA256(secret, payload)` |

```
payload = METHOD . "\n" . PATH . "\n" . TIMESTAMP . "\n" . NONCE . "\n" . sha256_hex(RAW_BODY)
```
`METHOD` upper case, `PATH` is the path only (e.g. `/api/v1/tots/abc`, no host, no query string), `RAW_BODY` is the exact bytes sent (empty string for GET/DELETE).

```php
$sig = hash_hmac('sha256', implode("\n", [strtoupper($method), $path, $ts, $nonce, hash('sha256', $body)]), $secret);
```

## 3. Bearer token (every call except `links/resolve`, `vendor/otp/request` and `vendor/login`)

`Authorization: Bearer <access_token>` from login. The token identifies the vendor; every endpoint only ever returns that vendor's own TOTs (someone else's TOT id is a `404`).

- Opaque, 64 characters, stored hashed. One live token per vendor (a new login ends the old session).
- Idle lifetime 30 min (each use extends it), absolute lifetime 8 h. When it expires VOB must send the vendor back to login (VOB stores no credentials at all: vendors have no password).
- Missing/invalid/expired: `401 {"error":"unauthenticated"}`.
- Throttled to 240 requests/min per vendor (`429`).

## 4. Credentials: encrypted `X-Auth-Data` header

Vendors have **no password**. The e-mail address and the sign-in code never go in a body: `vendor/otp/request` and `vendor/login` send them in `X-Auth-Data`; the JSON **body is ignored**, so VOB sends random decoy data in it (e.g. `{"username":"<random>","password":"<random>"}`).

Keys (owner generated, see DEVELOPMENT_PLAN.md 5C): Admin holds the RSA **private** key, VOB holds the **public** key (`vob_public.pem`) and its key id (`ADMIN_API_RSA_KEY_ID`, e.g. `k1`).

```
header = base64url( JSON { "kid": "k1", "ek": b64(RSA-OAEP(pubkey, aesKey)), "iv": b64(12 bytes), "ct": b64(ciphertext), "tag": b64(16 bytes) } )
aesKey = 32 random bytes per request, iv = 12 random bytes per request
ciphertext/tag = AES-256-GCM(aesKey, iv, JSON payload)
payload = { ...fields, "ts": <unix seconds>, "nonce": "<16-128 random chars>" }
```
`ts` must be within 120 s; a `nonce` is accepted once. PHP reference (also in Admin `App\Support\CredentialEnvelope::encrypt`):

```php
$payload = json_encode($fields + ['ts' => time(), 'nonce' => bin2hex(random_bytes(16))]);
$aesKey = random_bytes(32); $iv = random_bytes(12);
$ct = openssl_encrypt($payload, 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, $iv, $tag);
openssl_public_encrypt($aesKey, $wrapped, $publicKeyPem, OPENSSL_PKCS1_OAEP_PADDING);
$header = rtrim(strtr(base64_encode(json_encode(['kid'=>$kid,'ek'=>base64_encode($wrapped),'iv'=>base64_encode($iv),'ct'=>base64_encode($ct),'tag'=>base64_encode($tag)])), '+/', '-_'), '=');
```
(PHP's RSA-OAEP uses SHA-1 internally; both sides are PHP so they agree. Fine for wrapping a one-time key.)

## 5. Endpoints

### Before login (signature only)

**`POST /links/resolve`**  body `{ "token": "<the value after /onboard/ in the invitation link>" }`
200 `{ "valid": true, "agreement_no": "2026113001", "financial_year": "2026-27", "region": null, "type": "new|renew", "vendor_name": "...", "email_hint": "s***@a***.com", "first_time_login": true }`
`first_time_login` = true until the vendor's first successful sign-in, false afterwards (use it for the wording: "Enter your e-mail, we will send you a code").
422 `{ "valid": false, "error": "link_invalid" }` - tampered, expired, or replaced by a newer invitation. Show "Ask your Lulu contact to resend the invitation".

Vendors sign in in two steps: **ask for a code**, then **sign in with the code**. There is no password, no forgot-password and no password change any more.

**1. `POST /vendor/otp/request`**  header `X-Auth-Data` with `{ "email": "...", "link_token": "<optional>" }` (body = decoy, ignored)
- **Always** 200 `{ "message": "If the address belongs to a vendor account, a sign-in code has been sent to it.", "expires_in": 600, "resend_after": 60 }`: identical for an unknown address, an inactive vendor, a staff account and a link that is not the vendor's, so nobody can find out which e-mails exist. Show the message as is, never "e-mail not found". `expires_in` and `resend_after` are in seconds (the Admin's `.env` can change them: use the values returned, do not hard-code 600 / 60).
- For an active vendor the Admin e-mails a one-time numeric code (6 digits by default) valid for 10 minutes. Asking again replaces the code: **only the newest code works**. The code is never returned by the API and is stored hashed.
- Limits (all counted per e-mail string whether it exists or not): 1 code per **60 seconds** per e-mail, **10 per hour** per e-mail (a successful sign-in starts both counts again; there is deliberately **no per-IP limit**, because every call comes from the VOB server). Over a limit: `429 { "error": "too_many_attempts", "retry_after": <seconds> }`. Show "Please wait, try again in N seconds" and disable the Resend button for `resend_after` after every request. (VOB is the only calling IP, so the per-IP cap is in effect platform-wide; it is a setting, see ENV_SETTINGS.md.)
- 404 for a bad / missing / stale / replayed envelope or a missing e-mail.

**2. `POST /vendor/login`**  header `X-Auth-Data` with `{ "email": "...", "otp": "123456", "link_token": "<optional>" }`
200
```json
{ "access_token": "...64 chars...", "token_type": "Bearer", "expires_in": 1800,
  "user": { "id": "<public id>", "name": "...", "email": "..." },
  "tot": { "id": "...", "tot_number": 12, "agreement_no": "2026113001", "financial_year": "2026-27", "region": null, "type": "new", "vendor_name": "...", "status": "pending_vendor", "status_label": "Pending with vendor", "editable": true, "submitted_at": null },
  "tots": [ { "id": "...", "tot_number": 12, "agreement_no": "2026113001", "financial_year": "2026-27", "region": null, "type": "new", "vendor_name": "...", "status": "pending_vendor", "status_label": "Pending with vendor", "editable": true, "submitted_at": null } ] }
```
`user.must_change_password` no longer exists. `tot` is the TOT behind `link_token` (null when no link). A valid link on a TOT in "TOT Initiated" moves it to **Pending with vendor**. `tots` is always returned: every TOT of the vendor, newest first, same rows as `GET /tots`. **`region`** is the region name the TOT was started for (null when none): a vendor can have several TOTs in one financial year, one per region, so show it next to the financial year. A TOT with a region arrives with `vendor_details.scope_type = "Regional"` and `scope_state` = that region's code prefilled (the vendor may change them). **`agreement_no` is the TOT NO** (`vendor_details.agreement_no`; null until generated): show it in the list, there is no need to open the TOT to read it (see "Returning vendors" below). A code can be used **once**.
401 `invalid_credentials` - one identical answer for a wrong, expired, already used or missing code and for unknown / inactive / staff accounts; never say which part was wrong. A single code is cancelled after **5 wrong tries** (ask for a new one). 429 `too_many_attempts` after 5 failures per e-mail in 15 minutes (one counter per vendor e-mail, the VOB IP is not part of the key; an Admin can clear it at once from User Administration > Vendors or the TOT page, which also cancels the active code). 422 `link_invalid` (code right, link wrong / for another vendor; no token issued and the code is **not** used up). 404 bad envelope.

### Returning vendors: a login page without the invitation link

The invitation link is only needed for the **first** sign-in ("TOT Initiated" -> "Pending with vendor"). Add a normal **login page** (for example `/login`) that vendors can use at any time:

1. Step 1: an e-mail field. Call **`POST /vendor/otp/request`** with `X-Auth-Data` = `{ "email" }` (no `link_token`) and always show the neutral message, then the code field with a Resend button (disabled for `resend_after` seconds).
2. Step 2: the code field. Call **`POST /vendor/login`** with `X-Auth-Data` = `{ "email", "otp" }` and **leave `link_token` out**. On 200 you get the `access_token`, `user` and **`tots`** (`tot` is `null` without a link).
3. Then choose the TOT: no entry in `tots` -> "No Terms of Trade yet, contact your Lulu buyer"; one entry -> open it; several -> a list of `financial_year`, `type`, `status_label` and `editable`, newest first (the same rows `GET /tots` returns later). Open the chosen one with `GET /tots/{id}` (which moves a TOT in "TOT Initiated" to "Pending with vendor"). `editable = false` TOTs (with a reviewer or approved) open read-only with the tracker and the reviewer comments.
4. Errors are deliberately identical for every kind of failure: 401 `invalid_credentials` ("The code is not correct or has expired"), 429 `too_many_attempts`, 404 for a bad / replayed / stale `X-Auth-Data`. Do not tell the vendor which part was wrong. `link_invalid` (422) only exists for the link sign-in.
5. The session is the same bearer token (30 minutes idle, 8 hours absolute); when it ends, send the vendor back to this login page.

The link sign-in is the same two calls with `link_token` added to both (`vendor/otp/request` ignores a link that is not the vendor's, like an unknown address).

Audit and logs: the Admin records `vendor.otp_requested`, `vendor.otp_failed` and `vendor.login` in `activity_logs` (never the code) and redacts `X-Auth-Data` and any `otp` field in `api_logs`. Demo: with `TOT_SKIP_THIRD_PARTY=true` the e-mail goes to the log mailer, and with `TOT_DEMO_SHOW_LINK=true` the code is also written to `storage/logs/laravel.log` on its own line (never in production).

Postman: **1. Before login > Request sign-in code** and **Login with code** (and the returning-vendor variant). Headers: `php artisan api:auth-header otp-request <email> [--link=<token>]` and `php artisan api:auth-header login <email> <otp> [--link=<token>]`.
### DPDP consent (vendors only)

Vendors must accept the DPDP notice at the first sign-in, and again whenever the notice version changes. The Admin enforces it: until a valid consent is on record **every call except `vendor/me`, `vendor/logout`, `vendor/consent` and `vendor/consent/withdraw` answers `403 { "error": "consent_required", "notice_version": "1.0" }`**, so a page that skips the consent screen, or a session that started before a new notice, is stopped. Staff (internal users) are not covered.

**`GET /dpdp/notice?lang=en|hi`** (before login, signature only; `lang` is optional, English is the default and an unknown value also gives English) -> `{ version, language, languages[{code, name}], hash, title, organisation, intro[], data_items[{data, purpose}], sections[{heading, body[]}], grievance_officer{name,email,phone,address}|null, withdrawal{url, outcome[]}, labels{language, accept, decline, grievance_officer, withdraw_link, withdraw_title, withdraw_confirm, withdraw_button, request_number} }`. Render it as it is, on a **standalone page** `/dpdp-notice` (not inside another form), in plain language, with every data item and its purpose, the rights, how to withdraw and where to complain. **Show the English notice when the page loads and put a language switch (`languages`) on the page; when the vendor picks Hindi, call the same URL with `?lang=hi` and show that text** (button texts come from `labels`, so they switch too). The text, including the clause that signed TOTs keep their personal data until the end of the current financial year (31 March) after a withdrawal, comes from the Admin: do not copy, translate or reword it in VOB. Each language has its own `hash`, stored in the log with every consent.

**`POST /vendor/login`** and **`GET /vendor/me`** return `consent: { required, notice_version, accepted_version, accepted_language, accepted_at }`. `required = true` -> send the vendor to the consent screen before anything else.

**`POST /vendor/consent`** (bearer) `{ "notice_version": "1.0", "language": "en"|"hi", "accepted": true|false, "client_ip": "<the vendor's IP>", "user_agent": "<browser>" }`
- `accepted: true` -> 200 `{ consent, signed_out: false }`: the consent log gets a line (who, vendor brand name and Vendor Agreement No, when, notice version, **the language of the text the vendor saw and agreed to** and that text's hash, IP, browser, channel). `language` is required: send the language the vendor had on screen when pressing the button. Go on to the TOT.
- `accepted: false` -> 200 `{ signed_out: true }`: recorded as declined and the token is revoked; show "You need to accept to use the platform" and a way back to the notice.
- 409 `notice_changed` when `notice_version` is not the current one (fetch the notice again). 422 for missing fields, an unknown `language` or a bad IP. `client_ip` / `user_agent` are optional but should always be sent: VOB is the only caller, so the Admin cannot see the vendor's own address.

**`POST /vendor/consent/withdraw`** (bearer; works even when consent is missing) `{ "confirm": true, "language": "en"|"hi" (optional; default: the language the vendor agreed to), "client_ip": "...", "user_agent": "..." }`
- 200 `{ message, request_id, language, withdrawn_at, confirmation_email_sent, retained_until, signed_out: true, can_sign_in_again: false, outcome[], retained_signed_tots[{tot_number, financial_year, retained_until}], open_tots_stopped }`. The Admin **erases at once**: the vendor's sign-in e-mail and account (so the e-mail sign-in code can never be delivered again), the Sales / Finance / Logistics contacts (name, phone, e-mail), the vendor signatory (name, designation, contact number), the e-sign signer e-mail and the TOT's vendor e-mail. The **TOTs the vendor has already signed keep their contact and signatory data until the end of the current financial year (31 March) in which the vendor withdraws**, then the Admin erases it (`dpdp:erase-due`, daily). Every withdrawal gets a **request ID** (`DPDP-20261215-7K3QX9`), returned as `request_id`, shown to the vendor on the confirmation screen (label `labels.request_number`) and printed in the withdrawal log. **Before** the e-mail address is erased the Admin e-mails the vendor a final confirmation (in the vendor's language) with the request ID, what was erased and what is kept until when; the address is used for that mail only and is not stored (the log keeps a masked copy and a hash). The token is revoked; the vendor can not sign in again (a later invitation from a buyer creates a new account and asks for consent again).
- VOB must show the `outcome` list to the vendor on the confirmation screen **before** it calls this (get it from `GET /dpdp/notice`, `withdrawal.outcome`) and after. 422 when `confirm` is missing.

Logs (Admin Panel > DPDP Logs, both with Excel download for audits): the **consent log** (every accept / decline, with vendor, brand name, Vendor Agreement No and the language agreed to) and the **withdrawal log** (one line per request ID, searchable, with what was erased and kept, and whether the confirmation e-mail went out). Consent lines cannot be changed or deleted; withdrawal lines only get their completion fields filled in.

**Future (not built):** a separate server-to-server withdrawal API for another application can call the same service (`App\Services\Dpdp::withdraw`, channel `api`). It needs its own client authentication and a way to prove the vendor asked.

### After login (signature + bearer)

| Method & path | Purpose |
|---|---|
| `GET /vendor/me` | `{ "user": {...} }` |
| `POST /vendor/logout` | ends the session |
| `GET /masters` | dropdown data, **by code**, active only: `vendor_accounting_groups[{code,name}]`, `states`, `regions`, `company_codes[{code,name,city}]`, `purchase_orgs[{code,description}]`, `categories`, `deliverable_assets`, and **`payment_term_options`** (the Vendor Payment Terms dropdowns, see "Vendor Payment Terms" below): `{ "days_from_statement": [{code,description}], "days_from_grn": [...], "y_days": [...], "z_days": [...], "b_days": [...], "sor_days": [...] }` |
| `GET /tots` | `{ "data": [ summary, ... ] }` the vendor's TOTs |
| `GET /tots/{id}` | full TOT (below). First open of a TOT in "TOT Initiated" -> "Pending with vendor"; a renewal arrives prefilled (see "Renewal TOTs" below) |
| `PUT /tots/{id}/draft` | save part of the form (below) |
| `POST /tots/{id}/documents` | register an uploaded PDF (below) |
| `DELETE /tots/{id}/documents/{docId}` | remove a document |
| `POST /tots/{id}/bank-verification` | report the Cashfree result: `{ "status": "verified|failed", "reference": "<required when verified>" }` |
| `POST /tots/{id}/submit` | submit for review |

`{id}` is the TOT `id` (16-char public id), never a number.

**`GET /tots/{id}`** returns:
```json
{ "tot": { ...summary... },
  "form": { "vendor_details": {...}, "company_codes": [...], "contacts": [...], "bank": {...}, "outlets": [...], "payment_terms": {...}, "trade_terms": {...},
            "purchase_orgs": ["9000","9100"], "categories": [...], "business_terms": {...}, "rebate_lines": [...], "growth_slabs": [...], "margins": [...], "deliverables": [...], "pocs": [...], "signatories": [...],
            "clauses": { "termination": "<edited text>" } },
  "clause_templates": [{ "key": "supply_invoicing", "number": 1, "title": "Supply & Invoicing", "text": "a) ...", "placeholders": [] }, "... 14 ..."],
  "comment_sections": [{ "key": "vendor_details", "label": "Vendor Details" }, "..."],
  "flagged_sections": [{ "key": "vendor_details", "label": "Vendor Details" }],
  "locked_fields": ["company_codes","purchase_orgs","vendor_details.agreement_no","vendor_details.vendor_accounting_group","payment_terms.reconciliation_type","signatories.bda_lulu"],
  "required_fields": ["vendor_details.vendor_name", "..."],
  "documents": [{ "id","type","name","size","uploaded_at" }],
  "required_documents": ["pan_certificate","cancelled_cheque","rtgs_form", "gst_certificate (when GST Registered)", "msme_certificate (when MSME Registered)"],
  "reviewer_comments": [{ "status","comments","by","at","sections","section_note" }] }
```
- `locked_fields` are **greyed out** in VOB; the API also ignores them if sent.
- **`vendor_details.agreement_no` is the TOT NO** (Vendor Agreement No): year + month + the TOT id, e.g. `2026113001`, generated by the Admin when the TOT is initiated. Show it read-only (for example as "TOT NO" at the top of the form and in the vendor's TOT list) - it is the reference the vendor and the Lulu reviewers quote to each other. It is never editable (a value sent for it is ignored and listed in `ignored`). `company_codes` and `purchase_orgs` hold **numeric codes only** ("9100", "9000"), never the name next to them.
- `required_fields` are the vendor-mandatory fields (asterisks): 19 with **`vendor_details.entity_type` (Vendor Type) always mandatory**, 18 while `vendor_details.gst_regn_no` is not on the list. `payment_terms.terms` means "at least one of the six payment-day fields". **GST Regn. No and the GST certificate are mandatory only when `vendor_details.gst_type` is `GST Registered`**: for `GST Unregistered`, `GST Compounding` and while no GST type is chosen yet, `vendor_details.gst_regn_no` is left out of `required_fields` and `gst_certificate` out of `required_documents` / has `required: false` in `document_requirements`, and a submit does not ask for them (re-read the lists after every save: they follow `gst_type`). `bank.ifsc` stays validated as `^[A-Z]{4}0[A-Z0-9]{6}$` (lower case is upper-cased on save).
- `reviewer_comments` are the comments reviewers wrote when they rejected the TOT (also KAM / Finance / Audit / Director rejections back to the buyer), with the sections they pointed at (see "Reviewer comments per section" below).
- `bank.verification_status` is `pending|verified|failed`; any later change to account name, number or IFSC resets it to `pending`. **On renewals the bank section arrives empty** (see "Renewal TOTs"): the vendor enters the account again and it goes through the normal verification.
- **Unverified bank accounts are an Admin-side matter; nothing changes for VOB.** VOB keeps sending `bank.validation_failed_override` in the draft and reporting `POST /tots/{id}/bank-verification` exactly as before. The Admin Panel keeps three audit fields on the TOT, set by the Admin only (a value sent for them is ignored) and **not returned by the API**: whether the bank was unverified when the vendor submitted (recomputed on every Submit / Resubmit), whether a reviewer approved although it was still unverified, and the reviewer's written reason. A reviewer cannot approve a TOT with an unverified bank without that reason, and can re-run the Cashfree check from the Admin Panel ("Retry bank verification"); a result stored that way, or reported by VOB, shows in `form.bank.verification_status` / `verification_reference` as usual, and a verified account clears an earlier "approved without verification".
- **E-sign with eMudhra (the Admin built it; VOB shows the vendor's signing step).** When the Director approves, the Admin makes the agreement PDF and sends it to eMudhra emSigner (serial: Vendor, then Central Buyer, then Manager Central Buying, then GM Buying). On success the TOT moves from `approved` to **`esign_initiated`**; if eMudhra cannot be reached or refuses, the TOT stays `approved` and the owner or an Admin retries from the Admin Panel (nothing for VOB to do). **`vendor_esign` is now a required, validated email** (the vendor's signer), no longer free text. The TOT read (`GET /tots/{id}`) has a new top-level **`esign`** object, `null` unless the TOT is `approved` or `esign_initiated`: `{ "status": null | "initiated" | "completed" | "declined", "workflow_status": "<eMudhra's own text, last read>" | null, "signing_url": "<https url>" | null, "initiated_at": iso | null, "completed_at": iso | null }`. `status` null = e-sign not started yet (approved, waiting for the Admin or a retry). **`signing_url` is the link of the first signer, the vendor, and is only present while `status` is `initiated`**: show a "Sign the agreement" button that opens it (new tab or redirect; eMudhra sends the signer back to the redirect URL the Admin configured). Treat it as a secret: do not log it or put it in analytics. When `status` is `completed` all four have signed; the signed PDF is downloaded in the Admin Panel (VOB gets no file). The generated and the signed agreement PDFs are never listed in `documents`. Tokens, workflowId and status checks stay in the Admin; `esign_initiated` was already in the status list. **New status value `esign_completed`**: once every signer has signed (found by "Check e-sign status" in the Admin Panel) the TOT `status` becomes `esign_completed` (`esign.status` `completed`); VOB must show it as a finished state and accept the value wherever it lists or filters statuses.

### Parent Code and child TOTs

- `vendor_details.parent_code` (optional) is the **SAP vendor code of the parent business** (`vendors.sap_vendor_code`). Save draft and Submit now check it: an unknown code, or the vendor's own code, gives **422** with `errors["vendor_details.parent_code"] = ["Parent code is invalid. Enter the vendor code of the parent business."]`; on Submit the same text comes back in the usual submission errors under `vendor_details.parent_code`. An empty value is fine. Show it under the Parent Code field.
- When the parent's TOT is renewed (synced to SAP), the Admin Panel renews the **child** TOTs itself (a copy of the child's latest approved TOT for the same financial year, bank details and documents included). The vendor of a child does nothing: such a TOT arrives with `status = "renewed_by_parent"`, `type = "renew"`, `esign = null`; show it as a finished TOT (read only, like Approved, without any e-sign step).

### Renewal TOTs (`type: "renew"`)

A renewal is **not an extension**: it is a brand-new TOT for a new financial year, created by the buyer in the Admin Panel as a **complete copy of the vendor's approved TOT of an earlier year**, and then handled exactly like any other TOT (the vendor completes and submits it, the reviewers approve, e-sign, Sync to SAP). No new endpoint and no new field: VOB reads it with `GET /tots/{id}` like every other TOT. What differs in the data VOB receives:

- `type` is `renew` (also in `GET /tots` and in `links/resolve`). The vendor gets the usual invitation e-mail, worded "renewal of the Terms of Trade".
- **Everything the vendor entered last year is already filled in** on the first read: vendor details, contacts, payment terms, trade terms, business terms (rebates, growth slabs, margins), deliverables, outlets, POCs, signatories (their signing dates are cleared), clauses, company codes and purchase orgs. These come in the normal `form` sections; VOB shows and saves them like any draft. The vendor reviews, corrects and submits. Nothing is locked because of it.
- **`vendor_details.agreement_no` (the TOT NO) is new**, the renewal's own number (never the old one). `vendor_details.registration_type` is `Renewal`.
- **The `bank` section is empty** (`account_name`, `bank_name_address`, `account_no`, `ifsc` are null, `verification_status` is `pending`). It is **not prefilled on purpose**: the account may have changed, so the vendor enters it again and VOB runs the usual bank verification (`POST /tots/{id}/bank-verification`) before submitting. Do not try to fill it from last year's TOT.
- **`documents`**: the PAN certificate, GST certificate, MSME certificate and board resolution of last year are copied to the renewal and listed (the vendor can replace any of them, one per type as always). The **cancelled cheque and the RTGS form are not copied** (they belong to the bank account), so they show as missing in `required_documents` until the vendor uploads them again.
- **The vendor's e-mail can be different from last year's.** The buyer may correct it when starting the renewal; the Admin Panel then moves the vendor's sign-in to the new address, so VOB needs nothing special: the invitation goes to the new address and the code login (`vendor/otp/request`) works with it. The old address stops working for this vendor.
- Rules the Admin enforces when the buyer starts a renewal (VOB never sees a rejected one): the vendor must have an approved TOT of an earlier financial year and a SAP vendor code, and only **one renewal per vendor and financial year** may exist (initiated, in progress or completed).
- After the vendor submits, nothing is different for VOB: the same statuses, the same rejection and **Resubmit** flow, the same e-sign step. In SAP the renewal **updates the vendor's existing record** (no new vendor code is created); that is internal to the Admin Panel.

**`PUT /tots/{id}/draft`**  body `{ "form": { "<section>": ... } }` - only the sections sent are touched. Returns `{ "saved": ["vendor_details", ...], "ignored": ["company_codes", ...] }` or 422 `{ "errors": { "vendor_details.pan_no": ["..."] } }`.
Section kinds (full field list, formats and allowed values: `config/tot_form.php`):

| Kind | Payload | Behaviour |
|---|---|---|
| single (`vendor_details`, `bank`, `payment_terms`, `trade_terms`, `business_terms`) | object | merges: only fields sent change; `null` clears |
| keyed (`contacts` by `type` sales/finance/logistics, `pocs` by `dept`, `signatories` by `kind`, `growth_slabs` by `slab_no` 1-5, `rebate_lines` by `group`+`kind`, `deliverables` by `asset` code) | list of objects each carrying its key | upsert per row; other rows kept |
| list (`outlets`, `margins`) | list of objects | **replaces** the whole list |

**Margin & Rebate rows (`form.margins`):** each row is `{ "material_category", "brand", "article", "article_description", "front_end_margin", "back_end_margin" }` (all strings or null; `material_category_brand` no longer exists). A row holds **exactly one** of `material_category`, `brand`, `article`; `article_description` goes only with an article. A completely empty row is ignored (not stored). 422 keys (index = the row's position in the list sent): `margins.<i>.material_category` "Enter only one of Material Category, Brand or Article for each row." (two or none of the three, but a value elsewhere in the row); `margins.<i>.article` "Enter the article number." (description without an article) and "This article is already listed." (same article number twice in one TOT). Same on Save draft and Submit; nothing new is mandatory.
| pivot (`categories` = category codes; `company_codes` and `purchase_orgs` buyer-only, several codes each) | list of codes | **replaces** the whole list |
| clauses (`clauses`) | object `{ clause_key: text }` | only the clauses sent change; `null` / original text removes an edit (see "Terms of Trade clauses") |

Masters are sent/returned as **codes** (`state: "KL"`, `deliverables[].asset: "end_cap"`), never ids. PAN, GSTIN, IFSC are upper-cased and phone numbers stripped of spaces by the server. PAN `ABCDE1234F`, GSTIN 15 chars, IFSC `HDFC0001234`, PIN 6 digits, phone `+?` 7-15 digits.
Saving is lenient (format only, nothing required); completeness is checked at submit.
**Scope Type and State / Region (`vendor_details.scope_type` + `vendor_details.scope_state`):** make State / Region a **dropdown that follows the Scope Type**, storing the **code**: Scope Type `Regional` -> the regions of `GET /masters` `regions[{code,name}]`; Scope Type `State` -> `GET /masters` `states[{code,name}]`; Scope Type `PAN India` -> the box is disabled and empty (the Admin saves `scope_state` as `null` whenever the stored or sent `scope_type` is `PAN India`). Reload the list and clear the choice when the Scope Type changes. The Admin validates the code: for `State` it must be an active `states.code`, for `Regional` a `regions.code`, otherwise 422 `errors["vendor_details.scope_state"]` ("Choose a state from the list." / "Choose a region from the list."). Earlier versions stored free text (e.g. "Kerala"); such an old value is returned as is until the vendor picks a code.

**Vendor Payment Terms (`form.payment_terms`): six dropdowns, only ONE may be chosen** (replaces the six number boxes; ADMIN_PANEL_CHANGES.md item 16).
- Each of `days_from_statement` ("Days from Statement / Month End"), `days_from_grn` ("Days from GRN / IML"), `y_days` ("Y (days)"), `z_days` ("Z (days)"), `b_days` ("B (days)"), `sor_days` ("SOR (days)") is now a **dropdown of payment term codes**, not a number. The lists come from `GET /masters` -> `payment_term_options.<field>` as `[{ "code": "D030", "description": "Pay within 30 days from the invoice date" }]`. Show `code - description`; send and store the **code** (string, e.g. `"D030"`).
- Mapping: `B001`-`B007` -> `b_days`; `D000`-`D180` -> **both** `days_from_statement` and `days_from_grn` (same list); `L000`-`L180` -> `sor_days`; `Y000`-`Y180` -> `y_days`; `Z000`-`Z180` -> `z_days`. A code that appears twice in the source list (`B001`, `L001`) is one entry whose `description` joins its lines with ` / `. Do not hard-code the lists; read them from `/masters`.
- **Only one of the six may hold a value.** When the vendor chooses one, **disable the other five**. Give the vendor a **"Reset" button** (next to the six fields) that sets the chosen one back to empty (send `null`, `""` also counts as empty) and enables the other five again. Reset and a new choice may be sent in one `PUT .../draft`: `{ "payment_terms": { "y_days": null, "z_days": "Z010" } }`.
- The server enforces it too: a save that leaves **more than one** of the six filled (counting what is already stored for fields not in the request) is **422** with `errors["payment_terms.<field>"]` = `"Select only one Vendor Payment Terms field. Reset the selected one before choosing another."` on each field sent with a value, and **nothing is saved**. A code that is not in the field's list (a `Y` code in `z_days`, a number such as `"30"`) is 422 on that field.
- "Payment terms" for submit (`payment_terms.terms`) is satisfied when **one** of the six holds a code (it still appears in `required_fields`); the submit error text is `Payment terms are required (select one of the six Vendor Payment Terms fields).`
- Existing data: numbers saved earlier were converted when the Admin migrated (`30` in Y days became `Y030`, `3` in B days `B003`); a number with no matching code was cleared. If a TOT held more than one, the first that could be converted was kept.
- The Admin Panel edit / review screens (buyer) work the same way: six dropdowns, the others disabled once one is chosen, and a **Reset payment term** button. The agreement PDF prints the code only.

**No past dates in any date field (`form`).** Every date of the TOT form must be **today or a later date**. This covers `business_terms.period_from` / `period_to` (Business Agreement Period From / To), `payment_terms.bank_guarantee_date` / `bank_guarantee_expiry` / `security_cheque_date` / `security_cheque_expiry` and `signatories[*].signed_date`. Vendors (every VOB user) cannot pick a past date; only an Admin Panel Admin can, and that happens in the Admin Panel, never through this API.
- **VOB front end:** in every calendar / `<input type="date">` of the form set **`min` to today** (the vendor's local date, `Y-m-d`), so past days are greyed out; if a past date is typed anyway, clear it and show "A past date cannot be selected. Choose today or a later date.". Do not rely on this: the Admin checks it too.
- **Server rule:** a past date is **422** with `errors["<section>.<field>"]` (or `errors["signatories.<index>.signed_date"]` for a keyed row) = `["The date cannot be in the past. Choose today or a later date."]`, and nothing is saved (all or nothing). "Today" is the Admin server's date (Asia/Kolkata).
- **A date that is already saved and is sent back unchanged is accepted**, even after it has passed (the vendor re-saves a form whose period start was last week without being blocked). Only a *new or changed* value is checked. So send back what you loaded, and do not put `min` on a field whose stored value is already earlier: keep its value, only block a change to another past date.
- Nothing about the date format changes (`Y-m-d`); empty / `null` stays allowed (completeness is checked at submit).
**Free text instead of numbers (item 16):** `rebate_lines[*].on_invoice`, `off_invoice`, `yearly` and `business_terms.promoters_count` are now **strings, max 200** ("2% on delivery", "one promoter in each store"); send strings (a JSON number is 422 `must be a string`), they come back as strings. Still numeric: `rebate_lines[*].pct_of_purchase`, `half_yearly`, `growth_slabs.*`, `business_terms.refund_within_days`, `min_shelf_life_percent`.

**Invoice Frequency (item 26):** `rebate_lines[*].monthly` and `quarterly` no longer exist; a row may carry `invoice_frequency`, one of `HALFYR` (Half yearly), `MNTHLY` (Monthly), `QTLY` (Quarterly), `YEARLY` (Yearly), or `null` / empty to clear it. Anything else is 422 `rebate_lines.<index>.invoice_frequency` "Choose a valid invoice frequency." VOB shows the field on the four `rebate` rows only; `yearly` stays accepted on every row (Stock Correction). The agreement PDF shows the label.

**Documents** - VOB inspects the file (max 5 MB) and writes it to the **shared network folder** `/data/documents` (linked at `storage/app/documents` on both servers; disk `documents`, **not S3**) at `tots/{tot id}/{random 8-120 chars of [A-Za-z0-9._-]}.{pdf|jpg|png|webp|docx}`, then registers it. The extension is the type VOB detected from the content. `path` is relative to the `documents` disk, never starts with `/` and never contains `..` (422 `errors.path` otherwise):
`POST /tots/{id}/documents` `{ "type", "path", "original_name", "mime", "size": <bytes> }` -> 201 `{ "document": { "id","type","name","size" } }`.
`mime` must be the one that goes with the extension, or 422 `errors.mime`: `.pdf` `application/pdf`, `.jpg` `image/jpeg`, `.png` `image/png`, `.webp` `image/webp`, `.docx` `application/vnd.openxmlformats-officedocument.wordprocessingml.document`.
Types: `pan_certificate`, `gst_certificate`, `msme_certificate`, `cancelled_cheque`, `rtgs_form` (also accepts `.docx`), `board_resolution` (pdf, jpg, png or webp; one document per type, a new one replaces the old) and **`additional_document`** (also accepts `.docx`; not required for submit; several allowed and never replaced; at most **5 per TOT**, the 6th is 422 `errors.type` "You can attach at most 5 additional files."; listed in `GET /tots/{id}` `documents[]` like the others; `DELETE .../documents/{docId}` removes just that one and its file). `.docx` is refused for every other type (422 `errors.path`). `TOT_DOCS_DISK=documents` on the Admin side (the default). The TOT owner can also upload / replace / remove the six slot documents in the Admin Panel on the vendor's behalf (`documents[].id` of such a file is returned like any other).
In the Admin Panel a document is opened only through an authorised action (owner / reviewer of that TOT, or admin), streamed as an attachment (`Content-Disposition: attachment`, `Content-Type` from the stored extension, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox; default-src 'none'`), and only after the Admin has re-checked that the file starts with the signature its extension promises. It is never served by the web server directly; `storage/app/documents` must stay outside `public/`, the web server must not run PHP or any script from it, and `/data/documents` should be mounted `noexec,nosuid,nodev`.

### Terms of Trade clauses (editable by the vendor)

The 14 "Terms of Trade (TOT)" sections of `docs/TOT_Main_Form.html` - 1. Supply & Invoicing, 2. Taxes/GST Obligations, 3. Compliance & Regulations, 4. Intellectual Property, 5. Damaged/Defective Products and Return Policy, 6. Other Obligations, 7. Termination, 8. Anti Bribery & Anti Corruption, 9. Confidentiality, 10. Data Privacy, 11. Audit, 12. Indemnity, 13. Amendments, 14. Governing Law & Jurisdiction - can be edited by the vendor in VOB and by the TOT owner in the Admin Panel. The wording in the form is the **original**; an edit is kept per TOT and the Admin Panel shows the owner and the reviewers the edited sentences compared with the original (original struck through in red, new wording on a yellow background). The originals are not editable anywhere in the Admin Panel.

- `GET /tots/{id}` returns **`clause_templates`**: the 14 originals, in order, `[{ "key": "termination", "number": 7, "title": "Termination", "text": "a) Either party ...\n\nb) The Company ...", "placeholders": [] }]`. Use these instead of hard-coding the wording, so the original stays in one place. In `text`, paragraphs are separated by a blank line and a single line break stays inside a paragraph (the list under Data Privacy b). Clause 5 contains `{refund_within_days}` and clause 6 `{min_shelf_life_percent}`: render them as the number inputs of `form.business_terms.refund_within_days` / `min_shelf_life_percent` exactly like the form does today (`placeholders` lists which clause has which).
- `form.clauses` is an **object** `{ "<key>": "<the complete edited text>" }` holding **only the clauses that were edited** (always `{}` when none, never `[]`). A clause that is not in it uses the original.
- **Pencil icon**: show it on the right of each of the 14 titles. On click show the clause as a `<textarea>` filled with `form.clauses[key]` or, when not edited, with `text` (keep the placeholders in the text; also show the number fields of that clause). Add a "Restore original wording" button.
- **Saving**: `PUT /tots/{id}/draft` with `{ "form": { "clauses": { "termination": "<full text>" } } }`. Only the clauses sent are touched. Sending `null`, an empty string, or text identical to the original (line endings and surrounding blanks ignored) **removes the edit**. Unknown keys are listed in `ignored` (`clauses.<key>`); text longer than 20,000 characters, a non-string value, or a list instead of an object is a 422 (`errors["clauses.termination"]`). Clauses are editable while the TOT is editable (`tot.editable`), and are part of the submission like any other field.
- Nothing about clauses is mandatory.
- The agreement PDF prints the edited wording of the clauses that were edited.

**Clauses the buyer changed (show the vendor what was deleted and added).** The buyer reviewer can edit the 14 clauses too. When a buyer changes a clause, the Admin keeps the wording as it was before (the vendor's own version, or the original) and `GET /tots/{id}` returns, next to `form.clauses`, an object **`clause_changes`** (always an object, `{}` when the buyer changed nothing):

```json
"clause_changes": { "termination": { "by": "buyer", "base": "<wording before the buyer's change>", "text": "<wording now = form.clauses.termination>",
    "diff": [ { "op": "same", "text": "a) Either party shall have the liberty to terminate this TOT by giving " },
              { "op": "del",  "text": "45(Forty five) " },
              { "op": "ins",  "text": "60(Sixty) " },
              { "op": "same", "text": "days written notice ..." } ] } }
```

- Render the clause from `diff` in order, concatenating the pieces: **`del` = the words the buyer deleted, shown struck through in green**; **`ins` = the words the buyer added, shown on a yellow background**; `same` = plain text. The comparison is word by word, so a changed number or word shows as one `del` followed by one `ins`. Pieces keep their trailing spaces and line breaks (`\n`); show them with `white-space: pre-wrap`. `{refund_within_days}` / `{min_shelf_life_percent}` placeholders inside the pieces are filled from `form.business_terms` as usual.
- A clause that is **not** in `clause_changes` is shown as before (no marking). Show a small note ("The buyer changed this clause") on clauses that are in it.
- The vendor can keep editing the clause: the textarea is filled with `form.clauses[key]` (the buyer's wording). Sending that text back unchanged keeps the marking; **as soon as the vendor changes the text, the entry leaves `clause_changes`** (their new wording is theirs) and the buyer sees it next time as the vendor's edit.
- If the buyer later puts the vendor's wording back, the entry disappears. The marking is for the vendor only; the Admin Panel shows reviewers the difference to the original wording (original struck through in red, new wording in yellow).

**How VOB shows it (do this on the vendor form, in the Terms of Trade section, for every clause key present in `clause_changes`):**

1. Where: inside the clause card of the 14 clauses (read-only view of the clause, above / instead of the plain text). It also applies after the TOT came back from the buyer with `tot.editable = true`, and when the vendor opens the TOT read-only later. Show the marked text **in addition to** the editable textarea if the vendor can edit the clause (the textarea keeps the plain `form.clauses[key]` text; the marked text is the read-only "what the buyer changed" view).
2. Markup - one element per piece, in the order of `diff`, never reorder or merge:

```html
<div class="clause-diff">                       <!-- white-space: pre-wrap keeps the line breaks of the clause -->
  <span>a) Either party shall have the liberty to terminate this TOT by giving </span>   <!-- op "same" -->
  <del class="diff-del">45(Forty five) </del>                                              <!-- op "del"  -->
  <ins class="diff-ins">60(Sixty) </ins>                                                   <!-- op "ins"  -->
  <span>days written notice ...</span>
</div>
```

3. Colours (the vendor sees the **buyer's** deletions in green and additions on yellow; this is different from the red / yellow the Admin Panel uses for its reviewers):

```css
.clause-diff { white-space: pre-wrap; line-height: 1.7; }
.clause-diff del.diff-del { color: #1d7a34; text-decoration: line-through; background: none; }   /* deleted words: green, struck through */
.clause-diff ins.diff-ins { background: #fff176; color: #1f1f1f; text-decoration: none; }        /* new words: yellow background */
```

4. Laravel (VOB) sketch - escape every piece (the text is the vendor's / buyer's input, never output it raw):

```blade
@foreach ($tot['clause_changes'] as $key => $change)
  <div class="clause-diff">
    @foreach ($change['diff'] as $piece)
      @if ($piece['op'] === 'del')<del class="diff-del">{{ $piece['text'] }}</del>
      @elseif ($piece['op'] === 'ins')<ins class="diff-ins">{{ $piece['text'] }}</ins>
      @else<span>{{ $piece['text'] }}</span>@endif
    @endforeach
  </div>
  <p class="help">The buyer changed this clause: deleted words are struck through in green, new words are on a yellow background.</p>
@endforeach
```

   (`@if/@elseif/@else` on one line keeps the spaces of the pieces; do not insert extra spaces or line breaks between the elements.)
5. Legend: show once above the 14 clauses, only when `clause_changes` is not empty: "Changes made by the buyer: ~~deleted~~ (green, struck through) / new (yellow)".
6. Placeholders: a piece may contain `{refund_within_days}` or `{min_shelf_life_percent}`; replace them with the number from `form.business_terms` (or `____` when empty) before escaping, exactly as for the plain clause text.
7. Nothing to compute in VOB: do **not** diff the texts yourself, use `diff` as sent (it is the same word comparison the Admin uses).

### Reviewer comments per section ("Commented")

When a reviewer rejects a TOT back to the vendor they can tick **Commented** in the title of each section the comment is about. The API returns:

```json
"reviewer_comments": [{ "status": "Pending with vendor", "comments": "PAN and bank details do not match.", "by": "Asha", "at": "2026-10-27T09:30:00+00:00",
    "sections": [{ "key": "vendor_details", "label": "Vendor Details" }, { "key": "bank_account_details", "label": "Bank Account Details" }],
    "section_note": "comment added for sections: 'Vendor Details', 'Bank Account Details'" }],
"flagged_sections": [{ "key": "vendor_details", "label": "Vendor Details" }, { "key": "bank_account_details", "label": "Bank Account Details" }],
"comment_sections": [{ "key": "registration", "label": "Registration" }, "... every section, in form order ..."]
```

- `reviewer_comments[].section_note` is the sentence to show under the comment (`comment added for section: 'Vendor Details'`; several sections: `comment added for sections: 'A', 'B'`; **`null`** when the reviewer marked none, `sections` is then `[]`). `sections[].label` is the title of the section as the reviewer saw it.
- `flagged_sections` are the sections of the **latest** rejection while the TOT is with the vendor (`[]` otherwise): show a small "Comment added" marker on those section titles and scroll to the first one.
- `comment_sections` lists every key that can be flagged, with its title: the form cards (`registration`, `tot_scope`, `vendor_details`, `contact_person`, `vendor_accounting_group`, `vendor_type`, `bank_account_details`, `regions_outlets`, `accounting_information`, `vendor_payment_terms`, `lulu_receipt_terms`, `category`, `expenses_liability`, `business_development_terms`, `growth_rebate_slab`, `margin_rebate`, `merchandising_manpower_support`, `payment_deduction`, `deliverables`, `single_point_of_contact`, `signatories_bda`), each Terms of Trade clause as `clause_<key>` (for example `clause_termination`, label `Terms of Trade: 7. Termination`), and `annexure_a`, `annexure_b`. Use the same keys as the `id` of your section blocks.
- The rejection email to the vendor carries the same sentence.

**`POST /tots/{id}/submit`** - 200 `{ "message", "tot": { "status": ..., ... }, "warnings" }`. The first submission goes to `pending_buyer`; a **resubmission after a rejection goes back to the stage that rejected it** (`pending_legal` if Legal rejected it, `pending_buyer` if the Buyer did), and only that stage's reviewers are emailed. `GET /tots/{id}` returns `resubmit_to` (that status) so VOB can tell the vendor where the TOT will go. 422 `{ "error": "incomplete", "errors": { "<path>": "message" } }` lists everything still missing, including `bank.verification` (bank must be `verified`, or `bank.validation_failed_override = true` for manual approval) and `documents.<type>`.

**Editing rules** - the vendor may change a TOT only while its status is `initiated` or `pending_vendor`. Otherwise `409 { "error": "not_editable", "status": "..." }`. Reviewers sending a TOT back puts it in `pending_vendor` again.

## 5A. Save Draft, status tracker and development switches

**Save Draft.** The VOB form has a **Save Draft** button next to **Submit**. It calls `PUT /tots/{id}/draft` with the sections currently on screen (or the whole form). Nothing is mandatory for a draft - only formats are checked - so a vendor can save half-filled data and come back later. The response carries `draft_saved_at` (also returned by `GET /tots/{id}`); show it as "Draft saved 20-Oct-2026, 10:42 AM". Offer an autosave (e.g. on section change) using the same call.

**Status tracker (left margin).** `GET /tots/{id}` returns `progress`:
```json
"progress": { "current": "vendor", "steps": [
  { "key": "initiated", "label": "TOT initiated", "state": "done", "entered_at": "2026-10-20T09:00:00+00:00" },
  { "key": "vendor", "label": "Vendor details & submission", "state": "current", "entered_at": "..." },
  { "key": "buyer", "label": "Buyer review", "state": "pending", "entered_at": null }, "..." ] }
```
Steps are in travel order: `initiated, vendor, buyer, kam, legal, finance, audit, director, approved, esign`. `state` is `done` (tick), `current` (highlighted) or `pending`. A TOT that is sent back to the vendor moves the pointer back, so the stages that must approve again show as pending again. Render it as the vertical stepper in `docs/vob_status_tracker_reference.html` (modelled on `docs/Onboarding_status.jpg`). Show it whenever the vendor fills the form and whenever they come back to read reviewer comments (`reviewer_comments`). It is read-only; after submission the form is locked (`tot.editable = false`) but the tracker stays visible.

**Development switches for mandatory-field validation.** For development and testing the mandatory checks can be switched off, on both sides:

| Where | Switch | Effect when `false` |
|---|---|---|
| Admin API `.env` | `TOT_ENFORCE_REQUIRED` | `POST /tots/{id}/submit` (and the later buyer approval) no longer demand the mandatory fields |
| Admin API `.env` | `TOT_ENFORCE_DOCUMENTS` | submit no longer demands bank verification and the required documents |
| VOB `.env` (suggested names) | `VOB_ENFORCE_REQUIRED`, `VOB_ENFORCE_DOCUMENTS` | VOB front end does not block the Submit button / show required-field errors |

- Admin switches are ignored (always on) when `APP_ENV=production`; VOB must do the same.
- Formats (PAN, GSTIN, IFSC, PIN, phone, email, allowed values) are **always** validated, switches or not.
- `GET /tots/{id}` returns `validation: { required_fields: bool, documents: bool, skip_third_party: bool }` with the Admin side state (`skip_third_party` = Admin demo mode `TOT_SKIP_THIRD_PARTY`: mail goes to the log and vendor documents are read from the VOB machine instead of S3; VOB should warn when its own `VOB_SKIP_THIRD_PARTY` differs), so VOB can show a "development mode" banner and see when the two sides disagree. **While `skip_third_party` is `true` (never in production) the Admin does not check the FORMAT of `vendor_details.pan_no`, `vendor_details.gst_regn_no`, `bank.account_name`, `bank.account_no` and `bank.ifsc`**: whatever is sent is stored trimmed (not upper-cased) and returned unchanged by `GET /tots/{id}`; only the maximum lengths (10, 15, 200, 34, 11) still apply. With the flag off they are validated and upper-cased as described above. VOB no longer needs a demo workaround for them. A submit that went through while a switch was off returns `warnings` (same shape as `errors`) listing what was missing.
- The Admin Panel shows a yellow "Development mode" banner on every page while a switch is off.

## 5B. Answers to VOB questions (entry 2 of ADMIN_PANEL_CHANGES.md, points confirmed while building the demo)

- **Bank verification**: `POST /tots/{id}/bank-verification` accepts `{"status":"verified","reference":"<any non-empty text, e.g. DEMO-4F9K2LQ7XA>"}` and `{"status":"failed"}`; `GET /tots/{id}` then returns `form.bank.verification_status`, `verification_reference` and `verified_at`, and reviewers see them on the TOT page.
- **Documents**: `DELETE /tots/{id}/documents/{docId}` and re-uploading a document of the same type both **delete the stored file** from the configured disk (the shared `documents` folder, or the VOB folder in demo mode; an `additional_document` is never replaced, only deleted one by one). `{docId}` is an opaque 16-character id.
- **Submit**: 200 `{message, tot:{status:"pending_buyer", editable:false, submitted_at}, warnings}`; 422 `{error:"incomplete", errors:{"<path>":"message"}}` with `documents.<type>` and `bank.verification` keys.
- **Reviewer outcome**: when a reviewer rejects, the TOT comes back to the vendor as `pending_vendor` with `tot.editable=true`, the reviewer's comment in `reviewer_comments` (newest first) and a new invitation link emailed; the vendor resubmits with the same `POST .../submit` and the TOT returns to the stage that rejected it. Rejections by Buyer or Legal go to the vendor, all other stages go back to the buyer. The tracker keeps the ticks of stages that already approved the TOT.

## 5B-1. Input handling

VOB sends cleaned text, but the Admin does not rely on it: every string in every request (query, form and JSON body) is cleaned again before it is used or stored (`App\Support\TextSanitizer`, middleware `SanitizeInput`). HTML / script / style / iframe markup, HTML comments, PHP / XML processing instructions and control characters (except tab, newline, carriage return) and invalid UTF-8 are removed; everything else is kept exactly as typed, including `& ' " / \ - ( ) , . : ; # @ + % = ? ! _ [ ] { }` and a `<` or `>` that is not part of a tag ("rebate < 5%"). Passwords, tokens and signatures (and the encrypted `X-Auth-Data` header) are never touched. Text is stored **unencoded** ("AT&T" stays "AT&T"); the Admin encodes on output (pages, PDF, e-mails). SQL injection is prevented by parameter binding, not by removing quotes or keywords. A cleaned value is saved without an error, so the vendor may see their text come back without the markup.

## 5C. Behaviour VOB depends on (confirmed by tests in `tests/Feature/ApiContractChecksTest.php`)

- **`GET /masters` keys**: `vendor_accounting_groups`, `states`, `regions`, `categories`, `deliverable_assets` = `[{code,name}]`; `company_codes` = `[{code,name,city}]`; `purchase_orgs` = `[{code,description}]`; `payment_term_options` = an object keyed by the six `form.payment_terms` day fields, each a list of `[{code,description}]`. Active entries only.
- **`PUT /tots/{id}/draft` 422 keys**: `{"message":"...","errors":{"<section>.<index>.<field>":[...]}}`, where `<index>` is the row's position in the list VOB sent (`contacts.1.phone`, `pocs.1.second_email`, `outlets.0.store_3`); single sections use `<section>.<field>` (`bank.ifsc`); pivot lists use `<section>.<index>` (`categories.1`).
- **All or nothing**: if any field fails validation the whole PUT is rejected, nothing is saved and `draft_saved_at` is not updated.
- **`required_documents`** is a list of type strings already resolved for the vendor's current GST / MSME type (no "(when ...)" text). **`document_requirements`** is the structured form: `[{"type":"gst_certificate","required":true,"uploaded":false}, ...]` for every document type.
- **Sensitive values** (PAN, GSTIN, MSME no, account no) are returned in clear to the signed-in vendor who owns the TOT. Omitting a field in a draft keeps the stored value; a value containing `*` is rejected with 422 and never saved.
- **Dates** are `Y-m-d`, and a new or changed date must be **today or later** (422 `The date cannot be in the past. Choose today or a later date.`; see "No past dates in any date field"). A stored date sent back unchanged is accepted.
- **`locked_fields`** entries are a whole section (`company_codes`), `section.field`, or `signatories.bda_lulu` (a row of a keyed section: every field of the Lulu signatory is filled in by the Admin Panel; show it read-only or leave it out). A `signatories` row with `kind: bda_lulu` sent by VOB is ignored (the other rows keep their index in error keys, e.g. `signatories.1.contact_no`) and `form.signatories` only lists it once the Admin has stored it. An entry covers everything below it.
- **`reviewer_comments`** holds what reviewers wrote when they **rejected** the TOT (Buyer, KAM, Legal, Finance, Audit, Director - to the vendor or back to the buyer), newest first (max 20), each `{status, action, stage, comments, by, at, sections, section_note}`: `action` is always `reject`, `stage` the stage the reviewer rejected at (e.g. "Pending with KAM"), `status` where the TOT went next. Approval comments are **not** listed, and neither is system history ("TOT initiated", first login, vendor submission, edits, resends, resets). It is empty for a TOT nobody rejected. `tot.submitted_at` stays set after a return, so the vendor front end can offer **Resubmit**.
- **Unexpected failures**: with `APP_DEBUG=false` a 500 answers `{"error":"server_error","message":"..."}` with no SQL, file path or stack trace (details go to the Admin log). 401, 404 and 422 answers are unchanged.

## 5D. The agreement PDF (Admin Panel; the signed copy is viewable by the vendor)

When the Director approves a TOT the Admin Panel generates the Business Development Agreement / Terms of Trade PDF (logo, title "Business Development Agreement Terms of Trade (TOT)", sub heading "Central Buying Division: Lulu India", page numbers on top, "Company" bottom left and "Vendor" bottom right on every page, the form data, the 14 clauses, the e-sign anchors L01, L02, L03, V01 and the annexures). It is stored privately (`tot_pdf` document) and shown only to Admin Panel users through the **View PDF** button on the TOT page; it is streamed inline, has no download route, and is **never** part of the vendor API's document list (`documents`, `document_requirements` and the delete endpoint ignore it). The one exception is the **signed** agreement, which the vendor may *read* (never download) through `GET /tots/{id}/signed-agreement` (below, after the e-sign is complete). Browsers keep their own PDF toolbar, so "not downloadable" means: no link, no download route, no public URL, toolbar hidden where the browser allows it.

**`GET /tots/{id}/signed-agreement`** (bearer + signature like the other TOT calls)
- Only for the vendor's own TOT whose status is `esign_completed`, `synced_to_sap` or `revision_created`: 200 streams the **signed** PDF (the final file from eMudhra) with `Content-Type: application/pdf`, `Content-Disposition: inline` (no filename), `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`.
- Before that, when no signed file exists, or for another vendor's TOT: **404** (`{ "error": "not_found" }` for the first two). No download route, no signed URL, nothing in `documents[]`. 30 requests per minute per vendor (429 after that). Each view is noted on the TOT timeline ("Vendor viewed the signed agreement").
- For `synced_to_sap` / `revision_created`, `GET /tots/{id}` returns `form.vendor_details.vendor_code` (the SAP vendor code, read only) and the `esign` object (`status: completed`, `completed_at`); VOB uses them for the "TOT Agreement Completed / Your Partner Code" status bar.

## 6. Statuses (`status` value -> label)

`initiated` TOT Initiated - `pending_vendor` Pending with vendor - `pending_buyer` - `pending_kam` - `pending_legal` - `pending_finance` - `pending_audit` - `pending_gm_buying` - `pending_director` - `approved` TOT Approved - `esign_initiated` E-Sign Initiated - `esign_completed` E-Sign Completed (all four signers have signed; a new value VOB must show, `esign.status` is `completed`) - `synced_to_sap` Synced to SAP (the MDM user created the vendor in SAP) - `revision_created` Revision Created (final) - `renewed_by_parent` Renewed by Parent (a child TOT renewed automatically when its parent's TOT was renewed; finished, no e-sign, no SAP). Show the two new values as finished states after E-Sign; the TOT can no longer be edited.

## 7. Login flow for VOB

1. Vendor opens `{VOB_URL}/onboard/{token}` from the e-mail.
2. VOB calls `POST /links/resolve`; shows the sign-in page ("Enter your e-mail, we will send you a code").
3. VOB calls `POST /vendor/otp/request` (e-mail + `link_token`), shows the neutral message and the code field.
4. VOB calls `POST /vendor/login` with the e-mail, the code and the link `token` as `link_token`. Keep the `access_token` **server-side only** (session), never in browser JavaScript.
5. Load `GET /masters` and `GET /tots/{tot.id}`; autosave with `PUT .../draft`; upload to S3 + register documents; run Cashfree and report `POST .../bank-verification`; `POST .../submit`.
## 8. TOT_Main_Form.html (current form) - what changed from the earlier Lulu_TOT_Form.html

- **Payment Mode**, **Lulu Receipt Terms > Mode** and **Deduction Mode** all use one list: `RTGS Payment`, `ePayment`, `Bank Transfer`, `Manual Check`, `RTGS/NEFT Payment H2H` (the old Cheque/RTGS/Cash/Debit/Others/Cash/UPI values are rejected).
- **Vendor Type** (entity) gains `Hindu Undivided Family`: Company, Partnership, Proprietorship, Hindu Undivided Family, Society, PSU/ Govt bodies, Others.
- **City** is a Vendor Details field (already mandatory for the vendor).
- **Single Point of Contact - Lulu** has a second email: `pocs[].second_email`.
- **E-Sign** is a new display-only section: signature anchors `L01` Central Buyer/Regional Buying Manager, `L02` Manager Central Buying, `L03` GM-Buying/Director, `V01` vendor Authorised Signatory. The **Terms of Trade signatories** are now the anchors `L03` / `V01`, not inputs, so `signatories[].kind` accepts only `bda_lulu` and `bda_vendor`. VOB renders the anchors as static text.
- The Terms of Trade clause text is unchanged.

## 9. Open points

- Lulu-side blocks (Single Point of Contact - Lulu, Lulu signatory) are editable by the vendor for now, as only four fields were specified as locked. Say if they should be locked too.
- Cashfree Reverse Penny Drop is run by VOB; Admin trusts the signed result.

## 10. Open tasks for the VOB front end

- **Renewal TOTs (ADMIN_PANEL_CHANGES.md item 20; contract above, "Renewal TOTs").** No new API. (1) Treat `type: "renew"` TOTs like any other, but expect the form to **arrive filled in**: do not show an empty-form state or a "first time" wizard, open every section with the values given. (2) The **Bank Account Details section is empty on a renewal**: leave it empty (no prefill, no "copy from last year"), make the vendor enter the account and run the normal bank verification before Submit. (3) The cancelled cheque and RTGS form are missing on a renewal (read `required_documents`), the PAN / GST / MSME / board resolution documents are already attached: show them as uploaded, with the usual Replace. (4) Show `vendor_details.agreement_no` (the TOT NO) of the renewal, it is a new number. (5) Optional wording: label renewals "Renewal" in the TOT list and header (`type`). (6) The vendor may sign in with a **different e-mail than last year** (the buyer can correct it when starting the renewal): nothing to do, but do not cache the e-mail across TOTs.

- **DPDP consent for vendors (ADMIN_PANEL_CHANGES.md item 19; contract above, "DPDP consent").** (1) After `POST /vendor/login`, if `consent.required` is true, show the **standalone notice page** (text from `GET /dpdp/notice`: data items and purposes, rights, withdrawal, complaints, the retention clause) with "I agree" and "I do not agree" buttons, and call `POST /vendor/consent` with `client_ip` and `user_agent`; only then open the TOT. Never skip it: any call before consent answers 403 `consent_required`, which must also send the vendor to this screen (also when the notice version changes in the middle of a session). (2) Show the notice **in English on page load with a language switch (English / हिन्दी)**; send the `language` the vendor was reading with the consent call (it is stored with the consent, so the Admin can prove which text was agreed to). (2b) Add a footer link **"Withdraw DPDP consent"** on every VOB page (also before login), pointing to `/dpdp/withdraw`, plus a link to the notice. (3) Build the withdrawal page `/dpdp/withdraw`: explain the outcome (list `withdrawal.outcome`: the vendor can **no longer sign in** because the e-mail is erased and the sign-in code could not be delivered; open TOTs stop; signed TOTs keep their data until the end of the current financial year), ask the vendor to sign in with e-mail + code (the normal two-step login works without consent), then a confirm checkbox + button calling `POST /vendor/consent/withdraw`; show the returned `request_id` ("Your request number is ..."), `outcome`, `retained_signed_tots` and `retained_until`, and say a confirmation e-mail has been sent (`confirmation_email_sent`); keep the language switch on this page too; end the VOB session and clear any cached vendor data. (4) Send `client_ip` (the vendor's real address) and `user_agent` with both calls. (5) Remove any stored copy of vendor e-mail or contacts in VOB's own tables/logs/sessions when the withdrawal succeeds.

- **Vendor sign-in with an e-mailed code (ADMIN_PANEL_CHANGES.md item 17; contract above, "Before login").** Vendors have no password any more. Replace the password field of the sign-in page by: e-mail -> `POST /vendor/otp/request` (neutral message, Resend disabled for `resend_after` s, 429 message with `retry_after`) -> code field -> `POST /vendor/login` `{ email, otp, link_token? }`. Remove the change-password page and the forgot / reset-password pages and routes, and every use of `must_change_password` / `password_change_required`. Use `first_time_login` only for wording. Never show which part of a sign-in was wrong.

- **No past dates (contract above, "No past dates in any date field").** Set `min` = today on every date input of the TOT form (Business Agreement Period From / To, Bank Guarantee date and expiry, Security Cheque date and expiry, signatory date), clear and explain a typed past date, and show the 422 message under the field. A date already saved may be left unchanged. Admin-only exemption lives in the Admin Panel, there is nothing to build for it in VOB.

- **Vendor Payment Terms dropdowns + free text (ADMIN_PANEL_CHANGES.md item 16; contract above, "Vendor Payment Terms").** Replace the six number boxes by dropdowns fed by `GET /masters` -> `payment_term_options`, disable the other five once one is chosen, add the Reset button, send the code; make the five rebate columns and "No of Promoters" plain text boxes (strings, max 200). The Admin side is done (API, validation, migration, edit screens, PDF).

- **E-sign success landing page (not built yet).** After a signer signs in eMudhra, eMudhra redirects the browser to the URL in the Admin's `EMSIGNER_REDIRECT_URL`. VOB must serve a public page there (no login: the signer arrives straight from eMudhra), for example `https://<vob-host>/esign/success`; the Admin owner then puts that full URL in `.env`.
  - Content: an animated tick mark (circle draws itself, then the tick strokes in) with the heading **"TOT signed successfully"**, then "Your signature has been recorded. The agreement continues to the remaining signers, if any." and "You can now close this window."
  - Every serial signer (Vendor, Central Buyer, Manager Central Buying, GM Buying) lands on this same URL, so keep the wording general and do not name the signer.
  - Ignore any query values eMudhra appends: do not read, show or log them. No API call is needed; the Admin learns the outcome from its own "Check e-sign status".
  - Respect `prefers-reduced-motion` (show the tick without animation); work in dark mode and at phone width.
  - Reference implementation (plain HTML + inline SVG/CSS, no libraries) to port to the VOB framework: `docs/vob/esign-success.html` in the Admin repo; copy it along with this entry.
