# Changes needed in the Admin Panel repo (raised from VOB)

Running list. Each entry is a ready-to-paste prompt for Claude Code in the Admin Panel repo. Mark an entry **Done** once the Admin side
has been changed and `docs/API_CONTRACT.md` re-copied into this repo.

---

## 1. Admin "Unblock vendor sign-in" (immediate lockout reset) - Status: DONE (implemented in the Admin panel, confirmed by the owner)

Raised in VOB Phase 2. The Admin API locks a vendor out after 5 failed `POST /vendor/login` attempts for 15 minutes (`429 too_many_attempts`).
VOB no longer adds a lockout of its own, so this Admin lockout is the only one, and an Admin user must be able to clear it at once
(for example a vendor who mistyped the temporary password and is waiting on the phone).

**Prompt for the Admin Panel repo:**

```
In the Admin Panel, add a way for an Admin to immediately unblock a vendor who is locked out of the VOB sign-in.

Background: POST /api/v1/vendor/login returns 429 {"error":"too_many_attempts"} after 5 failed attempts within 15 minutes
(per email, and per IP if that is how it is keyed). Find where that throttle/lockout is stored (RateLimiter keys, cache, or a table)
and build the unblock on top of it.

Requirements
1. Admin-only action (policy / Admin role check, same as other User Administration actions). Reviewers and TOT owners cannot use it.
2. Where: User Administration, on a vendor user's row/detail ("Unblock sign-in"), and also on the TOT view page of the vendor's TOT
   for the TOT owner's convenience only if that is simple; otherwise User Administration only. Show the button (or a "Locked" badge)
   only while a lockout is active, and show the remaining minutes if known.
3. Clicking it (POST, CSRF protected, with a confirmation) clears every failed-attempt counter / lockout entry for that vendor email
   (all IP variants of the key) so the very next login attempt is allowed. It must not reset the vendor's password and must not log the vendor in.
4. Record it in activity_logs: who unblocked whom, when.
5. Fail-safe: if no lockout is active, say so and do nothing.
6. Tests (Pest): lock a vendor out with 5 bad logins through the API, assert the 6th returns 429, Admin unblocks, assert the next valid
   login returns 200; non-Admin gets 403/404; the action is written to activity_logs; unblocking one vendor does not affect another.
7. No change to the API contract is needed. If the lockout key format was changed, say so in docs/API_CONTRACT.md section 3/5.
```

---

## 2. Confirm API behaviour VOB Phase 3 relies on - Status: DONE (answered in API_CONTRACT.md 5B and 5C; VOB aligned)

VOB's TOT form (Phase 3) assumes the following. Ask the Admin repo to confirm each point, fix the Admin side if it differs, and state the final
behaviour in `docs/API_CONTRACT.md`.

**Prompt for the Admin Panel repo:**

```
Please check the vendor API against these assumptions made by the VOB front end and tell me which ones are wrong (fix the code or update
docs/API_CONTRACT.md as appropriate, with Pest tests):

1. GET /masters list shapes. VOB reads each list as [{code, name}] except purchase_orgs [{code, description}] and company_codes
   [{code, name, city}]; `categories` and `deliverable_assets` as [{code, name}]. Plain string lists are also tolerated. Confirm the exact keys.
2. PUT /tots/{id}/draft 422 error keys. For keyed sections (contacts, pocs, signatories, growth_slabs, rebate_lines, deliverables) VOB sends a
   list of rows and assumes errors come back as "<section>.<index>.<field>" where <index> is the position in the list VOB sent
   (e.g. "contacts.1.phone"). For list sections (outlets, margins) the same "<section>.<index>.<field>". Confirm, or tell me the real key format.
3. Nothing is saved when any field fails validation (the whole PUT is rejected), as VOB tells the vendor "Nothing was saved".
4. DELETE /tots/{id}/documents/{docId}: does it also delete the S3 object? And when a document of the same type is uploaded again (replace),
   is the previous S3 object deleted? VOB only creates objects and never deletes them from the bucket, so Admin must own cleanup.
   Is {docId} an opaque value (VOB only ever uses it server-side and never in a browser URL)?
5. GET /tots/{id} `required_documents` entries are strings like "pan_certificate" and "gst_certificate (when GST Registered)"; VOB parses the type
   from the first word and the condition from "(when X)". Please consider returning structured entries instead,
   e.g. [{"type":"gst_certificate","required":true}] already resolved against the vendor's current GST/MSME type.
6. Masked values on renewals: account_no (and PAN / GST / MSME numbers if you mask those too) come back with "*" characters. VOB shows them as a
   placeholder and does NOT send them back unless the vendor retypes the value. Confirm that omitting the field keeps the stored value, and that
   a masked value is never persisted if it is sent back by mistake (reject or ignore any value containing "*").
7. Dates (period_from, bank_guarantee_date ...) are returned as Y-m-d; VOB shows the first 10 characters if a timestamp is returned.
8. `locked_fields` entries may be a whole section ("company_codes") or "section.field"; VOB treats an entry as covering everything below it.
```

---

## 3. .env settings: mirror the VOB switches and list every setting - Status: DONE (implemented in the Admin panel, confirmed by the owner)

VOB now has these development / demo settings. The Admin Panel needs the matching ones so both applications behave the same in a demo, and both
repos should keep one readable list of every `.env` setting (VOB's list is `docs/ENV_SETTINGS.md`).

| VOB setting (this repo) | What it does in VOB | Admin Panel counterpart |
|---|---|---|
| `VOB_ENFORCE_REQUIRED` | VOB does not block Submit on missing mandatory fields (forced on in production) | `TOT_ENFORCE_REQUIRED` (exists) |
| `VOB_ENFORCE_DOCUMENTS` | VOB does not block Submit on missing documents / unverified bank (forced on in production) | `TOT_ENFORCE_DOCUMENTS` (exists) |
| `VOB_SKIP_THIRD_PARTY` | Skips Cashfree (bank reported as verified with a `DEMO-...` reference) and S3 (documents on VOB's local disk); banner on every page; forced off in production | **`TOT_SKIP_THIRD_PARTY` - new, see below** |
| `VOB_SESSION_IDLE_MINUTES` / `VOB_SESSION_ABSOLUTE_MINUTES` | Vendor session expiry in VOB | Admin token limits (30 min idle / 8 h): keep VOB's values <= these, or make them configurable |
| `ADMIN_API_HMAC_SECRET`, `ADMIN_API_RSA_KEY_ID`, `ADMIN_API_RSA_PUBLIC_KEY_PATH` | Signing and login-header encryption | `API_HMAC_SECRET`, `API_RSA_KEY_ID`, `API_RSA_PRIVATE_KEY_PATH` (must match) |
| `VOB_DOCS_DISK` / `AWS_*` | Where VOB writes vendor PDFs | `TOT_DOCS_DISK` (+ the same bucket in `AWS_*`) |

**Prompt for the Admin Panel repo:**

```
Part A - demo switch. Add `TOT_SKIP_THIRD_PARTY` (default false; ignored and forced false when APP_ENV=production), the Admin counterpart of the
VOB front end's VOB_SKIP_THIRD_PARTY. When true:
  - email goes to the log mailer instead of a real mail server (invitation and reviewer emails are still generated and visible in storage/logs);
  - vendor documents are read from the local disk configured by TOT_DOCS_LOCAL_ROOT (see entry 4) instead of S3;
  - any other third-party call that exists now or later (eMudhra e-sign, SAP, etc.) is skipped and logged as "skipped (demo)".
Show the existing yellow "Development mode" banner with an extra line "Third-party services are skipped". Return it from GET /api/v1/tots/{id} inside
`validation`: { required_fields: bool, documents: bool, skip_third_party: bool } so VOB can warn when the two sides disagree.
Add Pest tests, including that production ignores the flag.

Part B - one list of every setting. Create docs/ENV_SETTINGS.md in the Admin repo with a table of EVERY key in .env.example, grouped by topic, with the
columns: Variable | Application ("Admin Panel", or "Both" when the same value must also be set in the VOB front end) | Purpose | Default / production note.
Include API_HMAC_SECRET, API_RSA_*, VOB_ALLOWED_IPS, VOB_URL, TOT_ENFORCE_REQUIRED, TOT_ENFORCE_DOCUMENTS, TOT_DOCS_DISK, TOT_SKIP_THIRD_PARTY,
mail, queue, database and every other key. Add a Pest test that fails when a key exists in .env.example without a row in that file (VOB has the same test:
tests/Feature/EnvSettingsDocTest.php), and make sure .env.example parses with Dotenv (no inline "//" or "#" comments after values).
Link the file from the README.
```

---

## 4. Admin changes needed for the vendor submit + owner review demo - Status: DONE (implemented in the Admin panel, confirmed by the owner)

Demo on one machine: (1) initiate a TOT in the Admin, (2) the vendor signs in to VOB, (3) the vendor fills in and submits, (4) the TOT owner reviews it.
Step 1 is done. Everything below is what VOB expects from the Admin API (endpoints are described in `docs/API_CONTRACT.md`).

**Prompt for the Admin Panel repo:**

```
I am demoing the whole vendor flow on my machine against the VOB front end (http://127.0.0.1:8001, Admin on http://127.0.0.1:8000). Please make these
changes, with Pest tests, and tell me what you could not do.

1. Demo vendor password (non-production only). Add TOT_DEMO_VENDOR_PASSWORD (default empty). When it is set and APP_ENV is not production, every NEW
   vendor created by "Initiate TOT" gets this as the temporary password instead of a random one (still hashed; must_change_password stays true unless
   TOT_DEMO_FORCE_PASSWORD_CHANGE=false). Ignored in production. I will put the value in my own .env; do not choose one for me.

2. Demo invitation link. Add TOT_DEMO_SHOW_LINK (default false, ignored in production). When true the TOT owner and Admin see the vendor invitation URL
   ({VOB_URL}/onboard/{token}) with a copy button on the TOT page and in the TOT list actions, so I do not depend on email delivery.
   Make sure VOB_URL=http://127.0.0.1:8001 works and that "Resend invitation" / "Reset" links still invalidate older ones.

3. Local network allow-lists. Confirm that API requests from 127.0.0.1 are accepted when VOB_ALLOWED_IPS=127.0.0.1 (and ::1 if needed), that web requests are
   not IP-restricted (ADMIN_ALLOWED_CIDRS was removed), and write the exact local .env values to the README ("Running both apps on one machine").

4. Documents in the demo. With VOB_SKIP_THIRD_PARTY=true VOB saves PDFs on its own local disk (storage/app/private/tots/{tot id}/{random}.pdf) and registers
   path "tots/{tot id}/{random}.pdf". Add a disk "vob_local" whose root is TOT_DOCS_LOCAL_ROOT (e.g. D:/projects/vob_front_end/storage/app/private) and let
   TOT_DOCS_DISK=vob_local select it, so reviewers can open the uploaded PDFs in the Admin. Also confirm what DELETE /tots/{id}/documents/{docId} and a
   re-upload of the same type do to the stored file (see entry 2, point 4).

5. Bank verification. POST /tots/{id}/bank-verification must accept {"status":"verified","reference":"DEMO-XXXXXXXXXX"} (any non-empty reference string) and
   {"status":"failed"}. Verified must make submit pass the bank check; show the reference on the TOT view for reviewers.

6. Submit. POST /tots/{id}/submit must return 200 {message, tot:{status:"pending_buyer", ...}} and set tot.editable=false and tot.submitted_at, move
   progress to the Buyer review step (vendor step done), and email/notify the Buyer reviewers (log mailer in demo). On a TOT that is incomplete return
   422 {error:"incomplete", errors:{"<path>":"message"}} exactly as in the contract, including "documents.<type>" and "bank.verification".
   When TOT_ENFORCE_REQUIRED / TOT_ENFORCE_DOCUMENTS are false the submit must pass and return `warnings` for what was missing.

7. Owner review. After the vendor submits, the TOT owner (the user who initiated it) must be able to review it. Check that:
   - the initiator can choose THEMSELVES as a Buyer Reviewer when initiating (or, if the rules forbid it, add TOT_DEMO_OWNER_IS_BUYER=true so the owner is also a
     buyer reviewer in non-production);
   - the TOT shows in the owner's listing with status "Pending with buyer" and "Pending with" = the buyer reviewer;
   - the TOT view page shows all vendor data read-only (vendor details, contacts, bank incl. verification status/reference, payment terms, trade terms,
     categories, business terms, rebate lines, growth slabs, margins, deliverables, POCs, signatories), the uploaded documents (openable), and history/comments;
   - the reviewer has only Approve and Reject, each with a comment (mandatory on Reject);
   - Approve moves the TOT to the next stage (KAM) and updates `progress`; Reject sends it back to the VENDOR (pending_vendor), sets editable=true and returns the
     comment in GET /tots/{id} `reviewer_comments` [{status, comments, by, at}] so the VOB front end shows it and offers "Resubmit";
   - after a reject, the vendor's resubmit through POST /tots/{id}/submit works again and the stage pointer goes back to Buyer review.
   If any of this is not built yet, build the minimum for the Buyer stage now (the later stages can stay as they are).

8. End-to-end test. Add one Pest feature test that plays the VOB client against the API: initiate -> resolve link -> login (X-Auth-Data) -> change password ->
   GET masters -> GET tot -> PUT draft -> POST document -> POST bank-verification (DEMO- reference) -> POST submit -> reviewer rejects with a comment ->
   GET tot shows reviewer_comments and editable=true -> POST submit again -> reviewer approves. Also document in the README the keys and values the demo needs
   (API_HMAC_SECRET, API_RSA_PRIVATE_KEY_PATH, API_RSA_KEY_ID, VOB_ALLOWED_IPS, VOB_URL, TOT_DEMO_*).
```

---

## 6. Found while running the two apps together - Status: DONE (migration run, reviewer_comments and 500 body fixed, see API_CONTRACT.md 5C)

Seen in VOB's `api_logs` during the first local run (Admin on http://127.0.0.1:8000).

**6a. Save Draft fails with a 500 from the Admin (blocks the whole demo).** `PUT /api/v1/tots/{id}/draft` returns 500:
`SQLSTATE[42S22]: Column not found: 1054 Unknown column 'second_email' in 'field list' ... insert into tot_pocs (tot_id, dept, first_poc, first_mobile, email, second_poc, second_mobile, second_email)`
in database `vendor_onboarding`. The migration that adds it (`2026_10_23_000001_update_tot_form_for_main_form`, which also widens the payment-mode columns and adds the
Hindu Undivided Family entity type) has not been run on that database. Fix on the Admin side: run `php artisan migrate`, then check `php artisan migrate:status` shows
nothing pending. Until then every draft save and autosave from VOB shows "We could not save right now".

**6b. `reviewer_comments` contains system history.** `GET /tots/{id}` for a TOT that was never submitted returns
`"reviewer_comments":[{"status":"TOT Initiated","comments":"TOT initiated","by":"VOB Admin","at":"..."}]`. The contract says this list holds what reviewers wrote when
the TOT was sent back to the vendor. VOB now treats a TOT as "returned" only when `tot.submitted_at` is set and hides the system "TOT Initiated" row, but the Admin
should return only real return comments.

**Prompt for the Admin Panel repo:**

```
1. Run all pending migrations on the vendor_onboarding database (the tot_pocs.second_email column from 2026_10_23_000001_update_tot_form_for_main_form is missing)
   and confirm PUT /api/v1/tots/{id}/draft saves a full form without a 500. Add a Pest test that sends a draft containing every section, including pocs with
   second_email, so a missing column is caught.
2. In GET /api/v1/tots/{id}, make `reviewer_comments` contain ONLY the comments written by reviewers when they returned the TOT to the vendor
   (status "pending_vendor" after a reject), newest first, each {status, comments, by, at}. Do not include system history rows such as "TOT initiated" or
   "Pending with vendor" (first login). Keep `tot.submitted_at` set after a return so the vendor front end can show "Resubmit". Update docs/API_CONTRACT.md
   and add a test: a TOT that was never submitted returns an empty list.
3. A 500 from the API must not leak the SQL, file paths or stack trace in its body when APP_DEBUG is false. Check that the API returns {"error":"server_error"}
   style JSON with no trace in non-local environments.
```

---

## 7. Demo: do not format-validate PAN, GST number and bank details - Status: DONE (API_CONTRACT.md 5A; VOB workaround removed)

In demo mode (`VOB_SKIP_THIRD_PARTY=true`) the VOB form shows PAN No, GST Regn. No, Account Name, Account No and IFS Code as **verified (green) whatever the vendor types**.
VOB itself checks nothing, but the Admin validates their formats on every draft save and rejects the whole draft (all-or-nothing) over a bad PAN or IFSC.
Until the Admin changes, VOB works around it **in demo mode only**: it remembers what the vendor typed for these five fields in the server-side session, and when the Admin
refuses only these fields it saves the rest of the form without them. The consequence is that those values are **not stored at the Admin**, so a reviewer would see them empty.

**Prompt for the Admin Panel repo:**

```
When TOT_SKIP_THIRD_PARTY=true (never in production), skip the FORMAT validation of these five fields everywhere they are validated (PUT /api/v1/tots/{id}/draft,
POST /tots/{id}/submit, and the owner edit pages in the Admin Panel) and store whatever value is sent, trimmed, without upper-casing or rejecting it:
  vendor_details.pan_no, vendor_details.gst_regn_no, bank.account_name, bank.account_no, bank.ifsc.
Keep the maximum length. Presence (required) follows TOT_ENFORCE_REQUIRED as before. Do not change anything when the flag is off.
Add Pest tests: with the flag on, a draft with pan_no "x", ifsc "nope" and gst_regn_no "123" is saved and returned unchanged by GET /tots/{id}; with the flag off the same draft is
rejected with 422; production ignores the flag. Mention it in docs/API_CONTRACT.md next to skip_third_party.
Afterwards VOB can drop its demo workaround (App\Support\DemoLenientFields) and the reviewer sees the real typed values.
```

---

## 8. Forgot password for vendors - Status: DONE (Admin built it, see API_CONTRACT.md "Forgot password"; VOB pages /forgot-password and /reset-password built)

The VOB login page (`/login`) needs a "Forgot password?" link. `docs/API_CONTRACT.md` has no endpoint for it, and VOB has no user store, so the Admin must
own the reset (token, email, password rule check). VOB will build its two pages (request, then set a new password) once the contract below is confirmed.

**Prompt for the Admin Panel repo:**

```
Add a password reset for vendors to the vendor API, with Pest tests, and document it in docs/API_CONTRACT.md. Proposed contract (change it if
something here clashes with the existing design, and tell me what you changed):

1. POST /api/v1/vendor/password/forgot
   Same envelope as login: HMAC signature headers, credentials ONLY in the encrypted X-Auth-Data header ({ "email": "..." }), random decoy JSON body.
   ALWAYS answers 200 {"message":"If the address belongs to a vendor account, an email with a reset link has been sent."} whether the email is unknown,
   inactive or an internal account, so nobody can discover which emails exist. Same timing for known and unknown as far as practical.
   Rate limit: 3 requests per email per hour and 20 per IP per hour (429 too_many_attempts).
   For a real active vendor: create a single-use random token (store only its hash), valid 60 minutes, replacing any earlier unused token, and email the
   vendor a link {VOB_URL}/reset-password/{token}. The email must say the link expires in 60 minutes and can be ignored if the vendor did not ask.
   Honour TOT_SKIP_THIRD_PARTY (log mailer) and TOT_DEMO_SHOW_LINK (show the link in the log / Admin for demos).

2. POST /api/v1/vendor/password/reset
   X-Auth-Data { "token": "...", "new_password": "..." } (decoy body again). On success: 200 {"message":"..."}, the token is consumed, the new password
   follows the same rules as POST /vendor/password (>= 10 chars, upper and lower case, number, symbol), must_change_password becomes false, every existing
   access token of that vendor is revoked, and any sign-in lockout for the vendor is cleared. Errors: 422 {"error":"token_invalid"} for a wrong, used or
   expired token (one error for all three), 422 with errors.new_password for a weak password (token NOT consumed in that case), 404 for a bad envelope.
   Rate limit: 10 attempts per IP per hour.

3. Record both steps in activity_logs (requested / completed / failed), never the token or the password. Redact X-Auth-Data in api_logs as for login.
4. The reset email is the only place the token appears; it must never be returned by the API (except through the demo switch above).
5. Update docs/API_CONTRACT.md (new section "Forgot password") and README. Tell me when it is done so the VOB front end can be built against it.
```

---

## 9. Vendor Type mandatory, GST number / certificate only for GST Registered - Status: DONE in the Admin repo (see API_CONTRACT.md after the `required_fields` bullet and `locked_fields`; no migration; VOB can drop its own `entity_type` addition to `required_fields`)

Raised from VOB. VOB now treats `vendor_details.entity_type` (Vendor Type) as mandatory, and `vendor_details.gst_regn_no` and the GST certificate as
mandatory **only when `gst_type` is `GST Registered`** (not for `GST Unregistered` or `GST Compounding`). VOB adds `vendor_details.entity_type` to the
API's `required_fields` itself until the Admin lists it. VOB also validates the IFS Code (`^[A-Z]{4}0[A-Z0-9]{6}$`) and asks for the account number twice
(the confirmation is never sent to the Admin).

**Prompt for the Admin Panel repo:**

```
In the TOT API (GET /tots/{id}) and in the submit checks:
1. Add "vendor_details.entity_type" to `required_fields` (Vendor Type is mandatory) and reject a submit when it is empty.
2. Require "vendor_details.gst_regn_no" and the gst_certificate document only when vendor_details.gst_type == "GST Registered".
   For "GST Unregistered" and "GST Compounding" neither is required (remove them from `required_fields` / `required_documents` in that case).
3. Keep validating bank.ifsc with regex:/^[A-Z]{4}0[A-Z0-9]{6}$/ (11 characters, 5th character 0).
4. Lock "signatories.bda_lulu" (every field of the Lulu signatory) for the vendor: add it to `locked_fields`; ignore values sent for it.
Then update docs/API_CONTRACT.md and tell the VOB owner to re-copy it.
```

---

## 10. Unverified bank accounts: buyer acknowledgement, three new TOT fields, Cashfree retry in the Admin - Status: DONE in the Admin repo (run php artisan migrate; fill CASHFREE_CLIENT_ID / CASHFREE_CLIENT_SECRET in .env and whitelist the server IP in Cashfree; the three fields stay Admin-only, see API_CONTRACT.md after the bank.verification_status bullet)

**Why VOB needs it.** VOB now verifies the bank account in the background with Cashfree. The vendor's "For failed validations" box
(`form.bank.validation_failed_override`) only appears after the bank could not confirm the account; ticking it lets the vendor submit with an
unverified account on manual approval. The Admin must make that visible to the buyer reviewer, force an explicit, recorded acknowledgement when
the buyer approves anyway, keep three audit fields, and let the buyer retry the same Cashfree check. VOB sends nothing new: it already sends
`bank.validation_failed_override` in the draft and `POST tots/{id}/bank-verification` (`verified` / `failed`, reference `CF-<reference_id>`).

```
Implement the following in the Admin Panel (Laravel). Keep every existing rule (HMAC, logging, masking, POST-only state changes).

1. THREE NEW COLUMNS on the TOT table (new migration, nullable, no default surprises for existing rows):
   - bank_validation_failed_on_submission  boolean  - "For failed bank validations on vendor submission". Set by the Admin (never taken from VOB's payload)
     inside the vendor Submit / Resubmit handling: true when, at that moment, bank verification_status is not "verified" (i.e. the vendor went ahead
     with the validation_failed_override box ticked), otherwise false. Recomputed on every Submit / Resubmit.
   - bank_validation_failed_on_approval    boolean  - "For failed bank validations on buyer approval". Set when the BUYER REVIEWER approves: true when the
     bank is still not verified at that moment and the buyer approved anyway, otherwise false. Reset to false if the bank is verified later.
   - bank_approval_reason                  text     - the "reason for approving without bank verification" typed by the buyer (max 1000 chars).
   Show the three values read-only on the TOT detail page (Bank Account Details section or an "Audit" block) for owner, reviewers and in exports/PDF if any.

2. BUYER REVIEW SCREEN, section "Bank Account Details": when bank verification_status is "failed", or the vendor ticked
   validation_failed_override and the status is not "verified", show a red message "Bank account verification failed" at the top of the section
   (plus the stored verification reference / time when verified). Verified accounts show the existing green state.

3. BUYER APPROVE: when the buyer reviewer presses Approve and the bank is not verified (status != verified), do NOT approve at once. Open a confirmation
   popup with the text "Bank Account of the vendor not verified, sign off and approve" and a MANDATORY textarea "Reason for approving without bank
   verification" (min 10, max 1000 characters; the confirm button stays disabled until it is filled). Only then submit the approval.
   Server side (do not trust the popup): the approve action must return 422 when the bank is unverified and the reason is empty / too short. On success:
   set bank_validation_failed_on_approval = true and bank_approval_reason = the reason. If the bank is verified, no popup and no reason are needed
   (bank_validation_failed_on_approval = false, bank_approval_reason = null). The popup is for the buyer reviewer stage; apply the same rule to any stage
   that can approve a TOT with an unverified bank.

4. TOT HISTORY: add a history entry for every such approval, type "bank_unverified_approval", showing: the buyer's name (and role), the date and time,
   the text "Explicit acknowledgement by <name>: proceeded without bank verification", and the reason. It appears in the TOT history list next to
   the normal "Approved" entry, cannot be edited or deleted, and is included in any history export. Also write it to the Admin audit log.

5. RETRY BANK VERIFICATION IN THE ADMIN (buyer reviewer, and the owner): in the Bank Account Details section add a "Retry bank verification" button
   (POST route, CSRF, permission = can review this TOT, throttle 10/min, hidden once verified or when the TOT is not under review). It does the same
   Cashfree Bank Account Verification as VOB:
   - Cashfree Verification Suite v2, sync API: POST {base}/verification/bank-account/sync with JSON {bank_account, ifsc, name}; headers x-client-id and
     x-client-secret. base = https://sandbox.cashfree.com when CASHFREE_ENV=sandbox, https://api.cashfree.com when production.
   - Use the SAVED, unmasked account number, IFSC and account name of the TOT, read server-side only (never from the browser request; reject any payload).
   - Name match: CASHFREE_NAME_MATCH=reject_no_match (only a NO_MATCH name_match_result fails; partial matches pass), same as VOB.
   - account_status VALID and no rejected name -> verification_status = "verified", verification_reference = "CF-<reference_id>", verified_at = now.
     INVALID / bank-rejected / NO_MATCH -> "failed". A Cashfree outage, 403 ip_validation_failed, 422 insufficient_balance, 429 or a timeout -> show
     "Could not verify right now" and change nothing.
   - On success also set bank_validation_failed_on_approval = false and clear bank_approval_reason if they were set earlier; record a TOT history entry
     "Bank account verified by <buyer> (retry)" or "... verification failed (retry)".
   - New .env settings, documented in the Admin's settings list/.env.example: CASHFREE_ENV, CASHFREE_CLIENT_ID, CASHFREE_CLIENT_SECRET (owner fills the
     values; never generate or log them), CASHFREE_NAME_MATCH. The Admin's server egress IP must be whitelisted in the Cashfree dashboard.
     When TOT_SKIP_THIRD_PARTY=true the button is simulated (verified with a DEMO-... reference), like the VOB demo mode.
   - Log every Cashfree call in the Admin api_logs with the account number masked and the x-client-id / x-client-secret redacted.
   - Keep accepting POST tots/{id}/bank-verification from VOB exactly as today. Changing the account name, number or IFSC still resets the status to pending.

6. Tests (Pest/PHPUnit, Http::fake for Cashfree): approve with unverified bank needs the reason (422 without, saved with), approve with verified bank needs
   none, history entry is written with actor and time, the three columns are set as described, the retry button verifies / fails / reports "could not verify"
   without changing the status, a request with a payload to the retry route is refused, and no secret or full account number reaches the logs.

Then update docs/API_CONTRACT.md (the three fields are Admin-only; say so, or expose them read-only in GET tots/{id} under `tot.bank_audit` if useful) and tell the
VOB owner to re-copy it.
```

VOB side (done): the checkbox is hidden until a bank check fails or could not run ("could not verify right now", e.g. Cashfree down) (it also stays visible when it is already ticked or the Admin status is `failed`; in
demo mode it is always visible because nothing is verified), is cleared again when the account verifies, and Submit / Resubmit warn when a verified
account was edited. If the Admin should show the three fields to VOB, add them to the API first.

---

## 11. E-sign with eMudhra after the Director's approval - Status: DONE in the Admin repo (run php artisan migrate; fill EMSIGNER_APP_NAME, EMSIGNER_SECRET_KEY, EMSIGNER_REQUEST_FROM, EMSIGNER_EMAIL_ID, EMSIGNER_REDIRECT_URL in .env; VOB shows `esign.signing_url`, see API_CONTRACT.md after the bank-accounts bullet)

Admin: the approved agreement PDF goes to eMudhra InitiateEmbeddedSigning (serial: Vendor, Central Buyer, Manager Central Buying, GM Buying), `workflowId` / `documentIdList` are kept, the TOT becomes E-Sign Initiated (and **E-Sign Completed**, `esign_completed`, once all four have signed), and the signed PDF is fetched from eMudhra (base64 or bytes) into our storage once the workflow is completed and shown through the view-only **View signed PDF** button (same label on the TOT page header and the E-sign card); there is no download. The e-sign anchors (L01, L02, L03, V01, white text) are in the E-Sign section after Single Point of Contact; L03 and V01 are repeated in Signatories - Terms of Trade so those two signatures appear in both places. `vendor_esign` is now a required email. VOB: add a "Sign the agreement" button from `esign.signing_url` while `esign.status` is `initiated`.

## 12. Input sanitising, XSS and SQL injection hardening in the Admin Panel - Status: DONE in the Admin repo (TextSanitizer + SanitizeInput middleware, CSP headers, reviewed-safe static check; see API_CONTRACT.md 5B-1. Inline script/style are still allowed in the CSP)

**Why VOB needs it.** VOB now removes HTML / script markup and control characters from everything a vendor types (`App\Support\TextSanitizer`, middleware
`SanitizeInput`) and escapes every value it prints, but the Admin Panel is the system that stores the data in its database and shows it to buyers,
reviewers, the owner and in the agreement PDF / e-mails. The Admin must not rely on VOB having cleaned the data (VOB is only the first layer; any
client of the API, or a tampered request, can send anything). Business text legitimately contains `& ' " / \ - ( ) , . : ; # @ + % = ? ! _ [ ] { }` and a `<` or `>`
that is not part of a tag ("rebate < 5%"); these must be stored and shown exactly as typed.

```
Review and harden the Admin Panel (Laravel) as follows. Do not change the API contract or the HMAC / X-Auth-Data handling.

1. SQL INJECTION - parameterised queries only.
   - Use Eloquent or the Query Builder with bindings for every database access. Never concatenate or interpolate request / API / vendor-supplied text into SQL.
   - Search the code base for `DB::raw`, `DB::select`, `DB::statement`, `whereRaw`, `selectRaw`, `orderByRaw`, `groupByRaw`, `havingRaw`, `fromRaw`, `->raw(`, `unprepared` and
     for string-built `where(`/`orderBy(` arguments. Each hit must either go away or use `?` / named bindings (`whereRaw('col = ?', [$v])`).
   - Column names and sort directions that come from the request (sorting, filters, exports) must be checked against a fixed allow-list, never passed on. `orderBy($request->sort)` is not allowed.
   - LIKE searches: bind the value and escape `%`, `_` and `\` in it (`addcslashes($term, '%_\\')`) so a search term cannot widen the match.
   - Mass assignment: every model has an explicit `$fillable` (no `$guarded = []`); never `->update($request->all())` or `->fill($request->all())`; take `validated()` data only.
   - Do NOT "protect" by removing quotes, semicolons, dashes or words like SELECT / DROP from the text: that corrupts real data ("O'Neil", "A-1/B") and does not stop injection.
     Parameter binding is the protection.

2. INPUT VALIDATION AND SANITISING (the Admin is authoritative; VOB's cleaning is only a first layer).
   - Validate every field server-side with the existing rules (type, max length, format) on the API draft / submit endpoints AND on every Admin Panel form
     (buyer edits, reviewer comments, vendor initiation, masters, users, e-sign settings). Reject unknown keys instead of storing them.
   - Apply the same text policy as VOB to free-text values before they are stored: remove HTML / script / style / iframe markup, HTML comments, PHP and XML processing
     instructions, NUL and other control characters except tab / newline / carriage return, and invalid UTF-8; keep every other character as typed. Reference implementation
     (port it as a helper, e.g. App\Support\TextSanitizer): see VOB `app/Support/TextSanitizer.php` and its tests `tests/Feature/InputSanitizingTest.php`.
   - Passwords, tokens, hashes and the encrypted X-Auth-Data header are never sanitised.
   - Store text raw (not HTML-encoded: no "AT&amp;T" in the database); encoding happens only on output.

3. OUTPUT ENCODING (stored XSS).
   - Every Blade echo uses `{{ }}`. List every `{!! !!}`, `@php echo`, `Html::raw`, `new HtmlString`, `Str::of(...)->toHtmlString()` and `v-html` / `innerHTML` and either remove it or
     make sure its content is escaped first (or generated by the Admin itself, never from vendor / reviewer text). The clause comparison (original struck through, new wording on yellow) must
     be built from escaped pieces: escape each piece with `e()`, then wrap it in <del> / <ins>.
   - Same rule for the agreement PDF (HTML to PDF), e-mail templates (vendor name, comments), exports (CSV: prefix cells that start with `=`, `+`, `-` or `@` with a single quote to stop
     formula injection) and JSON embedded in pages (`@json` only, never manual string building).
   - Keep a strict Content-Security-Policy (`default-src 'self'`, no inline script / style, no `unsafe-eval`), `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`,
     `X-Frame-Options: DENY`, and cookies `HttpOnly`, `Secure`, `SameSite=Lax` or stricter.

4. Tests (Pest/PHPUnit):
   - Store and read back business text unchanged: "AT&T (India) Pvt. Ltd. - Unit 5/6", "O'Neil & Sons", "Rebate < 5% on invoices > Rs 10,000".
   - Markup is removed on save: "<script>alert(1)</script>Acme", "<img src=x onerror=alert(1)>Acme", "<svg/onload=alert(1)>Acme", "<scr<script>ipt>alert(1)</scr</script>ipt>Acme" -> "Acme".
   - Injection strings are stored as plain text and change no query result: "' OR '1'='1", "1; DROP TABLE tots; --", "\" OR 1=1 --"; a sort / filter parameter outside the allow-list is rejected.
   - A vendor / reviewer name or comment containing `<script>` is shown escaped on the TOT page, the history list, the PDF and in e-mails.
   - A static check (test or CI step) that fails when `whereRaw`, `selectRaw`, `orderByRaw`, `DB::raw`, `DB::statement` or `{!!` appears without a reviewed exception comment.

Then add a short "Input handling" paragraph to docs/API_CONTRACT.md (VOB sends cleaned text; the Admin validates and cleans again, and stores text unencoded) and tell the VOB owner to re-copy it.
```

VOB side (done): `SanitizeInput` middleware on every browser request, `TextSanitizer`, escaped output (the only `{!! !!}` echoes are static markup or `e()`-escaped), no raw SQL in VOB (its small local database is only sessions, cache, jobs and `api_logs`, all through the framework / Eloquent).

---

## 13. Documents move from S3 to the shared network folder - Status: DONE in the Admin repo (disk `documents`, TOT_DOCS_DISK default; owner runs `php artisan documents:move-to-shared`, see README)

Both servers now share one network-mounted folder: `/data/documents`, linked at `storage/app/documents` in each app (`ln -s /data/documents storage/app/documents`
on 10.4.153.77 for VOB and 10.4.153.78 for the Admin). VOB now writes vendor PDFs to **disk `documents`** at `tots/{tot id}/{random}.pdf`, i.e. on the
shared folder as `/data/documents/tots/{tot id}/{random}.pdf`. The `path` sent to `POST /tots/{id}/documents` is unchanged (`tots/{tot id}/{random}.pdf`)
but it is now relative to the `documents` disk, not to the S3 bucket. The production error that triggered this was `PutObject ... requires non-empty parameter: Bucket`.

Owner action (data): copy the existing Admin files, including the final PDFs generated on director approval, from `storage/app/private/tots` to
`storage/app/documents/tots` (for example `cp -a storage/app/private/tots/. storage/app/documents/tots/`), keep the same sub-paths, then check that
stored `path` values in the Admin database still resolve.

**Prompt for the Admin Panel repo:**

```
The Admin and the VOB front end now share one network folder. Please:

1. Add a filesystem disk `documents` in config/filesystems.php: driver local, root storage_path('app/documents') (a symlink to /data/documents on this
   server), 'serve' => false, 'throw' => true, permissions file 0664 public / 0660 private and directory 0775 public / 0770 private (the VOB server
   and this server run as different users in one group, so both must be able to read and write).
2. Make TOT_DOCS_DISK default to `documents` (and `.env.example` / docs/ENV_SETTINGS.md say so). Everything that reads, replaces or deletes vendor
   documents (GET document link, DELETE /tots/{id}/documents/{docId}, re-upload of the same type, uploads made by the TOT owner in the Admin) must use
   that disk, with the key `tots/{tot id}/{file}.pdf` exactly as VOB registers it. VOB never sends a leading slash or `..`; keep rejecting those.
3. The final PDF generated on director approval must also be written to the `documents` disk under tots/ (use the same tots/{tot id}/ folder, a name
   that cannot collide with VOB's random 8-120 character names, e.g. final_{timestamp}.pdf), and its stored path must be relative to that disk. If
   the generator currently writes to the `local` disk (storage/app/private), switch it to `documents`.
4. Add an artisan command (or a documented one-off) that moves existing files from storage/app/private/tots to storage/app/documents/tots, keeps the
   sub-paths, skips files that already exist at the target, and reports what it moved / skipped / could not find (database paths without a file).
   Run it once on the Admin server; do not delete the originals until the owner confirms.
5. TOT_SKIP_THIRD_PARTY (demo) keeps using the local disk. Update docs/API_CONTRACT.md "Documents": VOB writes to the shared documents folder, not S3,
   and document deletion applies to that folder.
6. Pest tests with Storage::fake('documents'): download, delete, replace, final PDF location, and path-traversal rejection.
```

VOB side (done): disk `documents` in `config/filesystems.php`, `VOB_DOCS_DISK=documents` by default, controller log row service renamed `s3` -> `storage`,
tests use the fake `documents` disk. Demo mode (`VOB_SKIP_THIRD_PARTY=true`) still writes to `storage/app/private`, which is what local development uses.

---

## 14. More upload formats, additional files, safe download - Status: DONE in the Admin repo (see API_CONTRACT.md "Documents"; web server and mount settings are the owner's)

VOB now accepts **pdf, jpg, jpeg, png, webp** in every document slot, and a new slot **`additional_document`** in Vendor Details: up to **5 per TOT**,
several allowed (not "one per type"), which also accepts **docx**; the **`rtgs_form`** slot accepts **docx** too. VOB inspects every file (type proven from content, images re-encoded without
metadata, pdf / docx scanned, macros and embedded objects refused) and stores it as `tots/{tot id}/{random 40 chars}.{pdf|jpg|png|webp|docx}`; the
extension is the DETECTED type, never the vendor's. Until the Admin accepts the new values below, registering anything but a PDF returns 422.

**Prompt for the Admin Panel repo:**

```
VOB now registers more than PDFs. Please change POST /tots/{id}/documents and everything that reads documents:

1. Accept `path` ending .pdf, .jpg, .png, .webp or .docx (still tots/{tot id}/{8-120 chars of [A-Za-z0-9._-]}, no leading slash, no ".."), and `mime` one of
   application/pdf, image/jpeg, image/png, image/webp, application/vnd.openxmlformats-officedocument.wordprocessingml.document. The extension and the
   mime must agree. Reject anything else with 422 errors.path / errors.mime. `size` stays <= 5 MB.
2. New document type `additional_document`: NOT required for submit, NOT "one per type" (a new upload does not replace the old one), at most 5 per
   TOT (6th -> 422 errors.type "You can attach at most 5 additional files."), listed in GET /tots/{id} documents[] with id, type, name, size,
   uploaded_at like the others. DELETE /tots/{id}/documents/{docId} removes just that one (and its file). Only `additional_document` and `rtgs_form` may be .docx (the vendor fills in the Word RTGS template and uploads it back); every other type is pdf or an image.
   The TOT owner and reviewers in the Admin must see these files too (with their names).
3. Downloading a vendor document in the Admin must go through an authenticated, authorised controller action (owner / reviewer of that TOT, or admin), never
   a public URL or the storage symlink. Stream it with: Content-Disposition: attachment (filename from the stored original_name, sanitised),
   Content-Type from the stored extension (not guessed from content), X-Content-Type-Options: nosniff, Content-Security-Policy: sandbox; default-src 'none'.
   Never serve or include these files as HTML and never execute them: keep storage/app/documents outside public/, and make sure the web server does
   not run PHP or any script from it (nginx: no location for it; Apache: php_flag engine off / RemoveHandler for that folder, and /data/documents
   mounted noexec,nosuid,nodev).
4. Defence in depth: re-check on the Admin side that the stored file really is what the extension says (same signature test: %PDF-, FFD8FF, PNG signature,
   RIFF....WEBP, PK for docx) before the first download, and refuse to preview docx inline (download only).
5. Pest tests: each type registers, .docx only for additional_document, 6th additional file is refused, delete removes one, download headers, and a
   user who is not on the TOT gets 403.
```

VOB side (done): `UploadInspector` (extension / MIME spoofing, polyglots, image re-encode that strips metadata, pixel limit against decompression bombs,
pdf script / embedded-file markers and trailing data, docx macro / OLE / ActiveX / executable / zip-bomb / external-link checks), Laravel validation
(`extensions`, `mimetypes`, `max`) first, then the content checks; the "Additional files" block in Vendor Details (one chooser first, "Upload another file",
Delete per file). VOB has no download route: it never serves an uploaded file back.

---


## 15. Security controls inventory for the Admin Panel (kept OUT of git) - Status: DONE in the Admin repo (docs/SECURITY_CONTROLS.md Part B, git-ignored)

VOB now has `docs/SECURITY_CONTROLS.md`: one page that lists every security control in the application (transport and headers, sign-in encryption,
signed Admin calls and log redaction, input sanitising, file-upload inspection, deployment checklist, known limits). It is **git-ignored on purpose**
(`/docs/SECURITY_CONTROLS.md` in `.gitignore`) because a list of what protects an application and where it is weak is a route map for an attacker.
This entry is the only trace of it in git, and deliberately says nothing about the contents.

Owner action: copy `docs/SECURITY_CONTROLS.md` from the VOB repo to the Admin repo by hand (not through git, not by e-mail or chat), and keep the two in step.
Do not commit it in either repo. After a change in either application, update that application's copy in the same piece of work.

**Prompt for the Admin Panel repo:**

```
Create docs/SECURITY_CONTROLS.md for the Admin Panel, with the same layout as the VOB copy the owner has put next to this task
(sections: 1 Transport, browser hardening and session; 2 Sign-in and credentials; 3 Calls between the applications and logging; 4 Input handling;
5 File uploads and downloads; 6 Deployment checklist; 7 Known limits; 8 Where it lives). Each control gets: what it is, how it is done, status
(ON = implemented and covered by a Pest test, CONFIG = needs deployment settings, GAP = known limit).

Describe what the Admin really does today, by reading the code, not what the VOB copy says. Cover at least:
- the API side of the signed calls (HMAC check, timestamp window, nonce replay store, VOB_ALLOWED_IPS, the RSA-wrapped X-Auth-Data envelope and its
  private key handling, token lifetime and idle / absolute limits, lockout of repeated bad vendor passwords, unblock, rate limits);
- sanitising (TextSanitizer / SanitizeInput), output escaping, CSP and the other response headers (and note honestly that the CSP still allows
  inline script and style, if it does), SQL injection posture (Eloquent / bound queries only, any raw SQL and why it is safe), mass assignment;
- admin user security: password rules, session settings and fixation, CSRF, role / policy checks (a user not on the TOT gets 403), buyer / legal /
  director approval actions, the "bank account not verified, sign off and approve" reason and its history entry, audit trail in TOT history;
- documents: the `documents` disk, extension and MIME re-check before download, authorised download action with attachment / nosniff / sandbox CSP, no
  public URL, upload by the TOT owner (same inspection rules as VOB: content type, image re-encode, macro / OLE / executable checks for docx), the
  5-file limit of additional documents, the moved-files command;
- eMudhra e-sign: webhook / redirect handling, secrets, what is logged, what is verified before a signed PDF is accepted;
- Cashfree retry from the Admin (if built): secrets, redaction, masking;
- deployment: .env protection, document root, storage permissions, scheduler, queue worker, backups, firewall (only the VOB server may reach the API).
Add the "known limits" honestly (what is not covered). Add `/docs/SECURITY_CONTROLS.md` to .gitignore in the Admin repo and confirm with
`git check-ignore -v docs/SECURITY_CONTROLS.md`. Do not commit the file. Do not copy secrets, key paths with real values, IP addresses or
host names into it.
While writing it, list any control that is listed as a GAP or that you find missing, as numbered findings at the end of your reply (not in git).
```

---

## 16. Free-text values in payment days, rebate columns and number of promoters - Status: DONE in the Admin repo (run php artisan migrate; payment days became six payment-term dropdowns with one-only rule, see API_CONTRACT.md "Vendor Payment Terms"; VOB still to build its side, API_CONTRACT.md section 10)

Vendors need to write words, not only numbers, in these TOT fields (examples: "45 days after month end", "as per agreement", "one promoter in each
store", "2% / on delivery"). VOB now shows them as plain text boxes and sends whatever the vendor typed as a **string**. Until the Admin accepts
strings, saving any non-numeric value returns 422 on these fields.

| Section (VOB form) | Field (API key) | Table.column | Was | Now |
|---|---|---|---|---|
| Vendor Payment Terms (**changed later: no longer free text, see below**) | `payment_terms.days_from_statement` ("Days from Statement / Month End"), `days_from_grn` ("Days from GRN / IML"), `y_days`, `z_days`, `b_days`, `sor_days` | `tot_payment_terms.*` | integer 0-999 | string, max 200 |
| Business Development Terms | `rebate_lines[*].on_invoice`, `off_invoice`, `monthly`, `quarterly`, `yearly` | `tot_rebate_lines.*` | decimal | string, max 200 |
| Merchandising Manpower Support | `business_terms.promoters_count` ("No of Promoters") | `tot_business_terms.promoters_count` | integer 0-100000 | string, max 200 |

**Outcome in the Admin repo (read this before the table above):**
- The six payment-day fields are **not free text** after all: they are dropdowns of SAP payment term codes (`config/tot_payment_terms.php`: B001-B007 -> B days, D000-D180 -> Days from Statement / Month End and Days from GRN / IML, L000-L180 -> SOR days, Y000-Y180 -> Y days, Z000-Z180 -> Z days), stored as the code (`varchar(10)`), served by `GET /masters` -> `payment_term_options`, and **only one of the six may be filled** (server rule + disabled fields and a Reset button in the VOB form and in the Admin edit/review screens). Migration `2026_12_07_000001_payment_term_codes_and_free_text` converts old numbers to codes where a code exists and clears the rest.
- The five rebate columns and `promoters_count` are strings (max 200) as asked below; `pct_of_purchase` and `half_yearly` stay decimal.
- Tests: `tests/Feature/PaymentTermsTest.php`; PDF prints the code only.

Not changed (stay numeric): `rebate_lines[*].pct_of_purchase`, `half_yearly`, `growth_slabs.*`, `business_terms.refund_within_days`, `min_shelf_life_percent`.
Note: `on_invoice`, `off_invoice` and `yearly` are shared by every `rebate_lines` row (Fixed Rebate, Visibility, Logistics, Stock Correction,
Central Payment, Early Payment, Data Sharing, Ullage), so all of those rows take text in those columns.

**Prompt for the Admin Panel repo:**

```
VOB now lets vendors type free text (not only numbers) in some TOT fields. Please change the API, database, validation and every screen/export that reads them.

1. Migration (new migration file, do not edit old ones; keep existing data): change these columns to string/varchar(200), nullable, converting existing
   numbers to their text form ("30" stays "30", 12.50 becomes "12.5" or "12.50" - pick one and keep it):
   - tot_payment_terms: days_from_statement, days_from_grn, y_days, z_days, b_days, sor_days   (were integer)
   - tot_rebate_lines: on_invoice, off_invoice, monthly, quarterly, yearly                      (were decimal)
   - tot_business_terms: promoters_count                                                         (was integer)
   Leave tot_rebate_lines.pct_of_purchase and half_yearly as decimal. Write a reversible down() only if it cannot lose data; otherwise document that it cannot be reversed.
   Remove any (int) / (float) / decimal / integer casts for these attributes in the Eloquent models, resources and form requests.
2. Validation (the schema that is served as `validation` in GET /tots/{id} and used on save): replace the integer / numeric rules for the 12 fields above with
   ['nullable', 'string', 'max:200']. Keep the TextSanitizer / SanitizeInput middleware in front of them (no HTML, no control characters). Do not accept
   arrays. Trim, and store "" as NULL.
3. "Payment terms: at least one of the six day fields" (the `payment_terms.terms` entry in `required_fields`): keep the rule, but "filled" now means a non-empty
   string after trim (a value of "0" counts as filled). Update the submit check and the error text if it says "number of days".
4. Everywhere these values are shown or used:
   - Admin TOT page, buyer / legal / director review screens and the TOT history diff: show the text as typed (escaped), no number_format / %-sign
     appended; make the input boxes text inputs, not type=number.
   - PDF / e-sign (eMudhra) document, Word / Excel / CSV exports, listing filters and any report: print the string as is. Remove any arithmetic on these values
     (totals, "days" calculations, rebate sums); if a report needs a number, show it only when the value is numeric (is_numeric) and otherwise print the text.
   - SAP / other integrations or webhooks that send these fields: send them as strings, and tell the owner which receiver needs to accept text.
5. API contract: update docs/API_CONTRACT.md (field list, types and the `validation` example) and the seeded / demo data if it relies on numbers.
6. Pest tests: each of the 12 fields saves a number ("30"), a phrase ("one promoter in each store", "As per agreement"), 200 characters; refuses 201 characters,
   an array and markup (<script>); "0" and a phrase both satisfy "at least one payment term"; GET /tots/{id} returns them as strings; the migration
   keeps the old numeric data as text; the PDF / export renders the phrase.
```

VOB side (done): the six payment-day boxes, the five rebate columns in Business Development Terms (and the same columns in the other rebate rows), and
"No of Promoters" are text inputs (max 200 characters, no `min` / `step`); the form no longer rejects words in the browser, and the format check still
comes from the API `validation` rules, so nothing in VOB changes when the Admin switches the rules. `docs/tot_form_schema.php` (reference copy) is updated.

---

## 17. Vendor sign-in with an e-mail OTP instead of a password - Status: DONE in the Admin repo (run php artisan migrate; set the VOB_OTP_* values if you want other than the defaults; VOB front end (BUILT: two-step e-mail then code on /login and /sign-in; change-password, forgot and reset pages removed), see API_CONTRACT.md section 10)

**Decision (owner):** vendors no longer have a password. The invitation e-mail ("Initiate TOT") shows only the **username (the vendor's e-mail address)** and the
link, no temporary password. To sign in (first time from the link, or later from `/login`) the vendor types the e-mail, VOB asks the Admin to e-mail a
**one-time code (OTP)** to that address, and the vendor types the code. **E-mail OTP only, no SMS.** Therefore the change-password page on first login,
"must change password" and "Forgot password" all disappear for vendors. Everything else stays: signed calls (HMAC), the RSA / AES encrypted `X-Auth-Data`
header, the decoy body, the 404 for a bad envelope, the identical 401 for every kind of failure, the 5-failures-per-email lockout (15 minutes) with the Admin
"Unblock vendor sign-in", token lifetime (30 min idle / 8 h absolute), `api_logs` redaction, rate limits. Admin Panel users (staff) keep their passwords: this
only concerns vendor accounts.

**Admin repo notes (done):** run `php artisan migrate` (creates `vendor_login_otps`, makes `users.password` nullable and empties it for vendors, drops `vendor_password_resets`). Existing vendor access tokens may be revoked once with `DELETE FROM api_tokens` if you want everyone to sign in again with a code. New `.env` keys `VOB_OTP_TTL_MINUTES`, `VOB_OTP_LENGTH`, `VOB_OTP_MAX_ATTEMPTS`, `VOB_OTP_RESEND_SECONDS`, `VOB_OTP_MAX_PER_HOUR`, `VOB_OTP_MAX_PER_IP_HOUR` (all optional, see ENV_SETTINGS.md); `TOT_DEMO_VENDOR_PASSWORD` and `TOT_DEMO_FORCE_PASSWORD_CHANGE` are gone. The code mail is sent straight after the answer, so no queue worker is needed for it. (Per-IP limit removed again, see item 18.) A daily `vendor-otp:purge` job deletes code records older than 2 days (the scheduler is already required). Postman, `api:auth-header` (`otp-request`, `login`), API_CONTRACT.md and SECURITY_CONTROLS.md are updated.

This changes the API and the database, so it needs the Admin repo first. VOB builds its pages afterwards (see "VOB side" at the end).

**Prompt for the Admin Panel repo:**

```
Change vendor authentication from "e-mail + password" to "e-mail + one-time code (OTP) sent by e-mail". Vendor accounts only; Admin Panel staff logins are
not touched. No SMS. Keep every existing security control (HMAC signature, RSA/AES X-Auth-Data envelope with decoy body, 404 on a bad / replayed /
stale envelope, identical 401 for wrong / unknown / inactive / internal accounts, lockout after 5 failures per vendor e-mail for 15 minutes with the Admin
"Unblock vendor sign-in" action, IP allow-list, bearer token 30 min idle / 8 h absolute, api_logs redaction, activity_logs). Update the API, database,
e-mails, Admin screens, tests and docs.

1. New endpoint (before login: signature only, no bearer; credentials ONLY in the encrypted X-Auth-Data header, the JSON body is a decoy and ignored,
   exactly like POST /vendor/login):
   POST /vendor/otp/request   X-Auth-Data = { "email": "...", "link_token": "<optional, the token after /onboard/>" }
   - ALWAYS answer 200 { "message": "If the address belongs to a vendor account, a sign-in code has been sent to it.", "expires_in": 600, "resend_after": 60 }
     for an unknown address, an inactive vendor, an internal (staff) account and a valid vendor alike, so nobody can find out which e-mails exist. The
     response time must not reveal it either (do the same work, or queue the mail in every case).
   - For an active vendor: generate a 6-digit code with a cryptographically secure generator (random_int, zero padded, never Math/mt_rand), store ONLY a
     hash of it (HMAC-SHA256 with a server secret, or bcrypt), valid 10 minutes (.env VOB_OTP_TTL_MINUTES=10), single use, and invalidate every earlier unused
     code of that vendor (only the newest code works). Send it by e-mail (template below). Never return the code in the API response, never write it to
     api_logs / activity_logs / the normal log. If link_token is sent and does not belong to this vendor, still answer the same neutral 200 and send nothing.
   - Rate limits: resend cooldown 60 seconds per e-mail (VOB_OTP_RESEND_SECONDS=60), at most 5 codes per e-mail per hour and 20 requests per VOB IP per hour:
     429 { "error": "too_many_attempts", "retry_after": <seconds> } (the neutral message must not tell whether the e-mail exists: apply the limit per e-mail
     string, also for unknown addresses).
   - 404 for a bad / missing / stale / replayed envelope (same as login).

2. POST /vendor/login changes: X-Auth-Data = { "email": "...", "otp": "123456", "link_token": "<optional>" }  (no "password" any more).
   - Verify with a constant-time comparison (hash_equals) against the newest unexpired, unused code of that vendor. On success consume the code at once (single
     use, also under concurrent requests: use a DB transaction / atomic update), issue the bearer token exactly as today and return the same JSON as today,
     EXCEPT: remove user.must_change_password (or always send false for one release, then remove). tot / tots / link_token behaviour is unchanged (a valid link
     on a TOT in "TOT Initiated" still moves it to "Pending with vendor"; a link of another vendor is still 422 link_invalid with no token issued).
   - Wrong, expired, already used or missing code: 401 { "error": "invalid_credentials" }, identical to every other failure. Each wrong code counts toward the
     existing lockout (5 failures per vendor e-mail in 15 minutes => 429 too_many_attempts; the Admin unblock clears it and lets the next login through). In
     addition a single code is dead after 5 wrong tries (the vendor must ask for a new one), and a successful login clears the failure counter as today.
   - The lockout and the failures are counted per e-mail, never by the VOB IP (same as today).

3. Remove (vendors only):
   - POST /vendor/password (change password), POST /vendor/password/forgot, POST /vendor/password/reset, the password-reset e-mail, the reset token store, their
     routes, rate limiters, tests, Postman requests and the "api:auth-header forgot|reset|password" modes. A removed route answers a plain 404.
   - The temporary password: no generation when a vendor is created / invited / re-invited, no hashing, no "must_change_password" gate (the 403
     password_change_required answer disappears), no TOT_DEMO_VENDOR_PASSWORD setting.
   - POST /links/resolve: KEEP first_time_login (true until the vendor has signed in successfully for the first time) together with valid, financial_year,
     type, vendor_name, email_hint. Only its meaning for VOB changes: it no longer means "temporary password"; VOB may use it for wording such as
     "Welcome, we will send you a code". Nothing else changes.
   - KEEP the notification to the TOT initiator (buyer) when a vendor signs in for the first time (the e-mail the Admin sends today, and the history entry /
     TOT status move "TOT Initiated" -> "Pending with vendor"). It must now fire on the first SUCCESSFUL OTP login (POST /vendor/login with a correct code)
     for that vendor / TOT, exactly once, never on a code request or a wrong code. Same recipients, same wording, same trigger conditions as today
     (including a renewal and a vendor who has several TOTs: whatever the current rule is stays). Whatever flag or timestamp the Admin uses today to know
     it is the first login (for example first_login_at / first_time_login / the status move) must keep working without a password: do not derive it from
     must_change_password, because that column goes away. Add a Pest test: first OTP login sends the buyer e-mail once, a second login does not.

4. Database (new migration; do not edit old ones; keep existing vendors and TOTs):
   - Create table vendor_login_otps: id, user_id (FK to the vendor user), code_hash, link_id (nullable, the invitation link it was requested with), attempts
     (unsigned tiny int, default 0), expires_at, consumed_at (nullable), requested_ip (nullable, for the audit only), created_at. Index (user_id, created_at) and
     expires_at. A scheduled command purges rows older than 2 days (daily).
   - Vendor users: make the password column nullable and set it to NULL for every vendor (staff keep theirs), drop must_change_password for vendors (or drop
     the column if staff do not use it), drop the password-reset token table / rows of vendors. Existing vendor bearer tokens may stay until they expire or
     are revoked once at deploy time (say which in the migration notes). down(): document that it cannot restore passwords.
   - A vendor account must still be unique by e-mail (the e-mail is the username). Keep the existing "active" flag; an inactive vendor never gets a code.

5. E-mails (queue them; log driver when TOT_SKIP_THIRD_PARTY=true):
   - Vendor invitation ("Initiate TOT" and "Resend invitation"): REMOVE the temporary password. Show only: "Your username is <vendor e-mail>", the button /
     link {VOB_URL}/onboard/{token}, and a sentence "Open the link, enter your e-mail address and we will send you a one-time code to sign in. There is no
     password." Do not put any secret in this mail.
   - New "Your Lulu sign-in code" mail: the 6-digit code in large type, "valid for 10 minutes, use it once", "If you did not try to sign in, ignore this
     e-mail; nobody can sign in without the code. Lulu staff never ask for this code." No link in the code mail, no vendor data besides the first name.
   - Demo: with TOT_DEMO_SHOW_LINK=true also write the code on its own line to storage/logs/laravel.log (never in production; ignored when APP_ENV=production).

6. Admin screens: wherever the Admin can "Reset vendor password" / "Send temporary password" / "Resend invitation": remove the password wording, keep
   "Resend invitation" (new link, old link dies, e-mail without a password) and "Unblock vendor sign-in" (also clears the OTP failure counter and the active
   code). Show in the vendor / TOT page the last sign-in time and, if locked, the lock reason "too many wrong codes". Add a new setting group in .env /
   config: VOB_OTP_TTL_MINUTES=10, VOB_OTP_LENGTH=6, VOB_OTP_MAX_ATTEMPTS=5, VOB_OTP_RESEND_SECONDS=60, VOB_OTP_MAX_PER_HOUR=5, VOB_OTP_MAX_PER_IP_HOUR=20 and
   list them in .env.example and the README (docs/ENV settings table).

7. Audit / logs: activity_logs entries vendor.otp_requested, vendor.otp_failed, vendor.login (never the code, never the e-mail body); api_logs must redact
   X-Auth-Data and the "otp" value wherever it could appear (request, response, error text). Mask nothing else differently from today.

8. Security checks to keep or add (list them in docs/SECURITY_CONTROLS.md in the same piece of work): code from a CSPRNG, stored hashed, short life, single use,
   one active code, per-code attempt cap, constant-time compare, e-mail enumeration impossible (neutral 200 and identical 401, similar timing), resend
   cooldown and hourly caps, lockout + Admin unblock, no code in any log, HTTPS-only links, the OTP mail has no clickable sign-in link (prevents phishing
   by forwarding), an old code stops working the moment a new one is requested.

9. Contract and tests: update docs/API_CONTRACT.md (sections 4, 5 "Before login", "Returning vendors", "Forgot password" (delete it), 7 "Login flow",
   the Postman collection, "api:auth-header otp-request <email>" and "api:auth-header login <email> <otp> [--link]"). Pest tests: neutral answer for known
   / unknown / inactive / staff e-mails; code sent once and only the newest works; expired, reused, wrong code => identical 401; 5 wrong codes => the code is
   dead and the lockout applies; the Admin unblock works; resend cooldown and hourly caps (429); link_token of another vendor => 422 link_invalid and no
   token; must_change_password is gone but first_time_login stays (true before the first successful login, false after), and the buyer's first-login e-mail still goes out once; removed routes answer 404; the invitation mail contains the e-mail but no password; the OTP
   never appears in api_logs / activity_logs; concurrent use of one code logs in only once.
```

**New sign-in flow (for the Admin side to implement and VOB to follow):**

1. The vendor opens `{VOB_URL}/onboard/{token}` (first time) or `/login` (later). The page asks for the **e-mail** only.
2. VOB calls `POST /vendor/otp/request` (`link_token` when the vendor came from the link) and always shows "If the address belongs to a vendor account, a code has been sent" with a 60-second "Send again" timer.
3. The vendor types the 6-digit code; VOB calls `POST /vendor/login` `{ email, otp, link_token? }`. 200 -> session as today, straight to `/home` (no password step).
4. 401 `invalid_credentials` -> "The code is not correct or has expired. Request a new code."; 429 -> "Too many attempts. Please wait 15 minutes."

**VOB side (to do once the Admin is done; nothing is changed in VOB yet):** replace the password field on `/sign-in` and `/login` by the two-step e-mail -> code form
(both values go through the existing encrypted-payload middleware, `DecryptClientPayload`, so the code never travels in clear text in the form either);
remove `/password`, `/forgot-password`, `/reset-password*` pages, routes, controllers, tests and the "Forgot password?" link; drop the `must_change_password`
redirect in `AuthController` / `AdminSession`; add a throttled `POST /otp/request` route (same per-IP limiter as sign-in) and keep the 15-minute lockout message; keep
`api_logs` redaction for `X-Auth-Data` and add the `otp` field to the redaction list; update `docs/SECURITY_CONTROLS.md` (git-ignored) and the README.

---

## 18. Sign-in code limits: genuine vendors get blocked; "Unblock" must clear every OTP limit - Status: DONE in the Admin repo (no migration; change VOB_OTP_MAX_PER_HOUR=10 in .env and delete VOB_OTP_MAX_PER_IP_HOUR; decisions below)

**What happened:** a genuine vendor who typed correct codes several times saw "Please wait, try again in 1427 seconds." That is the **5 codes per e-mail per hour**
limit (`VOB_OTP_MAX_PER_HOUR`): every "Send code" counts, even when the vendor signs in successfully with it, so a few normal sign-ins (or one sign-in
after a resend) lock the vendor out for up to an hour. The Admin's **Unblock vendor sign-in** (User Administration > Vendors,
`/users?role=vendor`) only clears the wrong-code lockout (5 failures in 15 minutes). It must clear **all** the sign-in limits, and the limits themselves
should not punish genuine vendors.

Also note: VOB is the only caller, so every request comes from one IP. `VOB_OTP_MAX_PER_IP_HOUR` (default 20) is therefore a **platform-wide** cap: 20 code
requests an hour for ALL vendors together. At a busy time (many vendors invited the same morning) it blocks everyone. It needs a much higher default and an
Admin reset.

**Prompt for the Admin Panel repo:**

```
Vendor sign-in with an e-mailed code (entry 17) blocks genuine vendors. Please change the limits and the Admin "Unblock vendor sign-in" action.

1. Unblock clears EVERY sign-in limit of that vendor, in one click (same button, same permission, same places: User Administration > Vendors
   /users?role=vendor and the TOT page of the vendor's TOT). It must reset, for that vendor's e-mail:
   - the wrong-code lockout counter (5 failures in 15 minutes) and any lock flag / timestamp,
   - the per-e-mail "codes requested per hour" counter (VOB_OTP_MAX_PER_HOUR) and the 60-second resend cooldown (VOB_OTP_RESEND_SECONDS),
   - the attempt counter of the active code (VOB_OTP_MAX_ATTEMPTS) and the active code itself (cancel it: the vendor asks for a new one),
   - any other counter keyed by this vendor (rate limiter keys, cache keys, DB rows). Find them all (grep the limiter / cache keys used by
     POST /vendor/otp/request and POST /vendor/login) and clear them in one service method, e.g. VendorSignInLimits::reset($vendor), used by the button,
     so a new limit added later is added in one place.
   After the unblock the vendor's very next "Send code" and sign-in work. The success message names what was cleared ("Sign-in unblocked: wrong-code
   lock, code request limit and the active code were reset."). Keep the activity_logs entry (who unblocked whom, when, which limits were active).

2. Show WHY a vendor is blocked, so the Admin knows when to unblock: on the vendor row / detail show a badge "Blocked: too many wrong codes (until HH:MM)"
   or "Blocked: too many code requests (until HH:MM)", and enable the Unblock button whenever ANY of the limits is active (not only the wrong-code lock).
   Today the button must also appear for the code-request limit; add a small "Limits" panel with the current counts (requests this hour: n of 5,
   wrong tries on the active code: n of 5, resend wait: n s). Never show the code.

3. Do not count successful sign-ins against the vendor. On a successful POST /vendor/login:
   - reset the per-e-mail "codes requested this hour" counter and the wrong-code failure counter for that e-mail (a vendor who signed in properly is
     genuine; they must be able to sign in again later the same hour, for example after the 30-minute idle session ends),
   - keep the resend cooldown (60 s) only as long as no code was used.
   Raise the defaults: VOB_OTP_MAX_PER_HOUR from 5 to 10, keep the 60-second resend wait, keep VOB_OTP_MAX_ATTEMPTS = 5 per code.

4. The per-IP cap (VOB_OTP_MAX_PER_IP_HOUR): VOB is the only calling IP, so this is a platform-wide limit. Raise the default to 600 per hour (it is a
   safety net against a flood, not a per-vendor control; the per-e-mail limits protect individual vendors) and make it count only requests for e-mail
   strings that do NOT belong to an active vendor plus requests above the per-e-mail limit, OR drop it and rely on the per-e-mail limits plus the
   VOB-side throttle (decide, document the choice). Add an Admin action "Reset sign-in limits for all vendors" (Admin only, confirm dialog, written to
   activity_logs) that clears every OTP / sign-in counter for everybody, for the day the platform-wide cap is hit. Do the same for any limit keyed by IP.

5. The 429 answer keeps its shape { "error": "too_many_attempts", "retry_after": <seconds> } and its neutral behaviour (same for unknown e-mails). Add a
   "limit" field ONLY if it does not reveal whether the e-mail exists (it must not): do not add it. VOB keeps showing "Please wait, try again in N seconds."

6. Docs and tests: update docs/ENV settings (new defaults) and docs/API_CONTRACT.md (the limits bullet of POST /vendor/otp/request and the 429 text of POST
   /vendor/login: "an Admin can clear every sign-in limit at once from User Administration > Vendors or the TOT page"). Pest tests: request 5 (now 10) codes
   to hit the limit, assert 429, Admin unblock, assert the next request returns 200; wrong-code lock plus request limit are both cleared by one unblock;
   a successful login resets the hourly request counter; unblocking one vendor does not affect another; "reset for all vendors" clears every vendor and
   needs the Admin role; non-Admin gets 403/404; activity_logs entries exist; the Admin screen shows the badge and the counts.
```

**VOB side:** nothing to change; VOB already shows "Please wait, try again in N seconds." for a 429 and shows the 15-minute message for the wrong-code lock.
After the Admin is done VOB can also show the vendor a hint ("Contact your Lulu buyer if this continues"); say if you want it.

---

## 22. TOT NO missing in the vendor's TOT list (`agreement_no` not in the summary rows) - Status: DONE in the Admin repo (no migration)

**Problem:** when a vendor has several TOTs (for example 2025-26 and 2026-27), VOB lists them on `/tots`, but the summary rows (`tots[]` in `POST /vendor/login` and `data[]` in `GET /tots`) hold only `id, tot_number, financial_year, type, vendor_name, status, status_label, editable, submitted_at`. The TOT NO (`vendor_details.agreement_no`, e.g. `2026113001`) is only in the full `GET /tots/{id}`, so the TOT NO column is empty. VOB must not open every TOT to read it (opening a "TOT Initiated" TOT moves it to "Pending with vendor").

**Prompt for the Admin Panel repo:**

> Add `agreement_no` (the TOT NO, `tot_vendor_details.agreement_no`; null if not generated yet) to the TOT summary object returned in `POST /vendor/login` (`tot` and `tots[]`), `POST /vendor/links/resolve` and `GET /tots` (`data[]`). Also keep returning it in `status = renewed_by_parent` rows. Update API_CONTRACT.md where the summary is shown (the `tot` / `tots` examples) and add one test per endpoint.

**Admin side (done):** `TotApiController::summary()` (used by `POST /vendor/login` `tot` and `tots[]`, `GET /tots` `data[]` and the submit answer) and `POST /links/resolve` return `agreement_no` (null while not generated), also for `renewed_by_parent` rows. API_CONTRACT.md updated; tests in `ApiTotTest`, `ApiVendorAuthTest`.

**VOB side (done):** the list shows `agreement_no` from the row (or "-" while it is missing), a status without `status_label` is shown readable (`renewed_by_parent` -> "Renewed by parent"), and the Parent Code error is shown under the field.

## 23. Signed agreement for the vendor: view only (`GET /tots/{id}/signed-agreement`) and the data for the "synced to SAP" status bar - Status: DONE in the Admin repo (no migration)

**Why:** after all four signers have signed (`esign_completed`) and later when the TOT is synced to SAP, the vendor must be able to read the signed agreement in VOB ("View Signed TOT" button in the header), without a way to download it. API_CONTRACT.md 5D says the PDF is "never part of the vendor API"; this item adds one read-only stream for the owner of the TOT. VOB also needs two values it may not get today.

**Prompt for the Admin Panel repo:**

> 1. **New endpoint `GET /tots/{id}/signed-agreement`** (vendor bearer token + HMAC signature like the other TOT calls; the TOT must belong to the signed-in vendor, else 404). When the TOT's e-sign is completed (`status` is `esign_completed`, `synced_to_sap` or `synced_to_vistex`) it streams the **signed** agreement PDF (the final PDF eMudhra returns, not the unsigned one) with `Content-Type: application/pdf`, `Content-Disposition: inline` (no `filename`), `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`. Before that, or when no signed file is stored: **404** `{ "error": "not_found" }`. No download route, no signed URL, nothing in `documents[]`. Log the view on the TOT timeline ("Vendor viewed the signed agreement"). Add a rate limit (30 per minute per vendor).
> 2. **`GET /tots/{id}` for `synced_to_sap` and `synced_to_vistex`:** return `form.vendor_details.vendor_code` (= `tot_vendor_details.vendor_code`, the SAP vendor code, read only) and keep returning the top-level `esign` object (`status: "completed"`, `completed_at`) for these statuses too (today it is `null` unless the TOT is `approved` or `esign_initiated`). `progress` may stay as it is: VOB replaces the stages itself once the status is `synced_to_sap` and the vendor code is present.
> 3. Update API_CONTRACT.md (new endpoint, `esign` / `vendor_code` notes, and the sentence in 5D that says the PDF is never part of the vendor API) and add tests: owner gets the PDF with those headers; another vendor 404; not signed yet 404; no `Content-Disposition` filename.

**Admin side (done):** (1) `GET /tots/{id}/signed-agreement` (`TotApiController::signedAgreement`, route `api.tots.signed`, limiter `signed-agreement` 30/min per vendor): own TOT only, status `esign_completed` / `synced_to_sap` / `synced_to_vistex`, streams the stored signed PDF (fetched from eMudhra first when missing) with `Content-Type: application/pdf`, `Content-Disposition: inline` (no filename), `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`; otherwise 404 `{error: not_found}` (another vendor's TOT: the usual 404). Each view adds "Vendor viewed the signed agreement" to the TOT timeline. Not in `documents[]`, no download route, the PDF is not written to `api_logs` (streamed body). (2) `GET /tots/{id}`: `form.vendor_details.vendor_code` is the SAP code (saved at Sync to SAP) and `esign` (`status: completed`, `completed_at`) is returned for every final status, including `synced_to_sap` / `synced_to_vistex` (it already was; now covered by a test). (3) API_CONTRACT.md 5D + new endpoint section, Postman request added; tests in `ApiTotTest`.

**VOB side (done):** header button "View Signed TOT" (when the status is `esign_completed`, `synced_to_sap` or `synced_to_vistex`, or `esign.status` is `completed`); viewer page `/tot/signed` with the PDF in a frame (toolbar hidden), a watermark with the vendor's name and the time, no print, and shortcut / context-menu blocking; the PDF is passed through with the headers above and is never written to `api_logs`. Once the status is `synced_to_sap` (or `synced_to_vistex`) **and** the vendor code is present, the status bar shows only "TOT Agreement Completed" and "Your Partner Code : <code>"; before that the approval stages show as before.

**Be aware (limits of a browser):** a vendor can always photograph the screen or use an operating-system screenshot tool; no web page can stop that. The viewer removes the easy routes (download, print, copy, save shortcuts, context menu) and hides the pages on PrintScreen / printing / a background tab, and the watermark marks every capture. If a stronger control is required, the Admin could return the pages as watermarked images instead of a PDF (one image per page, `GET /tots/{id}/signed-agreement/pages/{n}`); tell VOB if you want that.


## 24. Margin & Rebate: Material Category, Brand or Article per row (three columns instead of `material_category_brand`) - Status: DONE in the Admin repo (run php artisan migrate; API_CONTRACT.md "Margin & Rebate rows" updated; VOB front end can build its side)

**Why:** a Margin & Rebate row today has one free-text field `material_category_brand` (the "SKU Data" popup writes "article - description" into it). Lulu needs to tell the three apart. A row now holds **exactly one** of `material_category`, `brand` or `article`; the Front End Margin and Back End Margin are common to the row. A vendor with many articles fills them in the "SKU Data" popup (8 empty rows at first, "Add more", no auto-complete: the vendor types the article number and its description), then confirms "Add these to Margin & Rebate?"; each confirmed article becomes one margin row.

**Data change (`tot_margins`):**
- Add `material_category` (string 255, nullable), `brand` (string 255, nullable), `article` (string 40, nullable) and `article_description` (string 255, nullable; the description typed with the article, only used together with `article`).
- **Move the old data:** copy every existing `material_category_brand` value into `material_category` (a migration, also for the renewal copies), then drop `material_category_brand`. (If you prefer to keep it for a release, stop reading it.)
- Keep `front_end_margin` and `back_end_margin` as they are (free text, common to the row).

**API change (`form.margins`, `PUT /tots/{id}/draft` and `GET /tots/{id}`):** each row is `{ "material_category": null|"...", "brand": null|"...", "article": null|"...", "article_description": null|"...", "front_end_margin": "...", "back_end_margin": "..." }`. `material_category_brand` disappears from the API (VOB stops sending it once this is live). The list is still replaced as a whole on every save.

**Rules (Save draft = formats only, Submit = same rule, no extra mandatory fields):**
- A row that has **any** value must have **one and only one** of `material_category`, `brand`, `article`. Otherwise 422 with `errors["margins.<index>.material_category"] = ["Enter only one of Material Category, Brand or Article for each row."]` (index = the row's position in the list VOB sent, as for the other lists). A completely empty row is ignored.
- `article_description` is accepted only with `article` (ignored otherwise); a description without an article number is 422 `margins.<index>.article` "Enter the article number."
- The same article number twice in one TOT is 422 `margins.<index>.article` "This article is already listed."
- Text is cleaned like every other field (TextSanitizer); the same length limits as above.

**Everything else that reads margins must follow:** the TOT page and the reviewers' views (three columns: Material Category, Brand, Article with its description, Front End Margin, Back End Margin), the agreement PDF and the e-sign copy, the renewal clone and the child-TOT clone (copy all four new columns), the Excel / CSV exports, the SAP / Vistex payloads, the timeline "what changed" text, and the test factories.

**Admin side (done):** migration `2026_12_22_000002_split_margin_material_category_brand` (old values moved into `material_category`, then the old column dropped); rules in `TotFormService::checkMargins`, empty rows skipped on save; reviewer/owner form (Material Category, Brand, Article + description), agreement PDF and renewal / child-TOT clones (they copy the whole table) follow. No export or SAP payload reads margins. Tests in `ApiTotTest.php`.

**Prompt for the Admin Panel repo (used):**

> Implement item 24 of ADMIN_PANEL_CHANGES.md as described above: migration adding `material_category`, `brand`, `article`, `article_description` to `tot_margins` (copy `material_category_brand` into `material_category`, then drop it); one-of-three validation with the messages given, duplicate-article check, `article_description` only with `article`; return and accept the new row shape in `GET /tots/{id}` and `PUT /tots/{id}/draft`; update the reviewer screens, PDF, renewal and child clones, exports and SAP payloads; update API_CONTRACT.md (the `margins` row shape, the 422 keys and the two sentences about `material_category_brand`) and add tests (valid row of each kind, two of three set, none set with margins filled, duplicate article, description without article, renewal clone keeps the three columns).

**VOB side (after the contract is updated):** the table gets Material Category, Brand and Article columns (typing in one clears the other two), the Article column also shows its description; the SKU Data popup opens with 8 rows (article, description, margins), no suggestions, "Add more" for more rows, and "Add these to Margin & Rebate?" writes one `article` row per article into the form.

## 26. Business Development Terms: one `invoice_frequency` field instead of `monthly` and `quarterly` - Status: DONE in the Admin repo (run php artisan migrate; API_CONTRACT.md "Invoice Frequency (item 26)"; VOB front end is built and sends/reads `invoice_frequency`)

**Why:** the Business Development Terms table ("Value / %") had three frequency columns (Monthly, Quarterly, Yearly) per row. It now has one column **Invoice Frequency**, a dropdown. The Stock Correction table still needs Half Yearly and Yearly, so `half_yearly` and `yearly` stay.

**Data change (`tot_rebate_lines`):**
- Add `invoice_frequency` (string 10, nullable).
- **Move the old data:** for each existing row copy the first filled of `monthly`, `quarterly`, `yearly` into `invoice_frequency` as a code (monthly -> `MNTHLY`, quarterly -> `QTLY`, yearly -> `YEARLY`; if the text is not a recognisable frequency leave `invoice_frequency` null). Only do this for the four rebate rows (`group = rebate`); the Stock Correction row keeps its `yearly`.
- Drop `monthly` and `quarterly`. **Keep** `yearly` and `half_yearly` (Stock Correction uses them) and `pct_of_purchase`, `on_invoice`, `off_invoice`.

**API change (`form.rebate_lines`, `PUT /tots/{id}/draft` and `GET /tots/{id}`):** each row may carry `invoice_frequency`; `monthly` and `quarterly` disappear. Allowed values (code => label shown to the vendor): `HALFYR` Half yearly, `MNTHLY` Monthly, `QTLY` Quarterly, `YEARLY` Yearly. Validation `['nullable', 'string', 'in:HALFYR,MNTHLY,QTLY,YEARLY']`; anything else is 422 `errors["rebate_lines.<index>.invoice_frequency"]` = "Choose a valid invoice frequency." Empty / `null` clears it. VOB shows the field only on the four rebate rows; `yearly` stays accepted on every row (Stock Correction).

**Everything else that reads rebate lines must follow:** reviewer/owner form (one Invoice Frequency column), agreement PDF, renewal and child-TOT clones, exports, SAP / Vistex payloads, the timeline "what changed" text and the test factories.

**Admin side (done):** migration `2026_12_24_000001_rebate_lines_invoice_frequency` (the first filled of monthly / quarterly / yearly of each `rebate` row becomes the code when its text is a frequency word such as "Monthly", "Quarterly", "Yearly", "Half yearly"; other text such as "30 days" leaves it empty; Stock Correction untouched; then `monthly` and `quarterly` dropped; `down()` restores them from the code). Codes and labels in `config/tot_form.php` (`invoice_frequencies`); the owner/reviewer form shows one Invoice Frequency dropdown, the PDF its label; renewal and child clones copy the whole table. No export or SAP payload reads rebate lines. Tests: `ApiTotTest.php`, `InvoiceFrequencyMigrationTest.php`.

**Prompt for the Admin Panel repo (used):**

> Implement item 26 of ADMIN_PANEL_CHANGES.md: migration adding `tot_rebate_lines.invoice_frequency` (string 10, nullable), converting existing `monthly` / `quarterly` / `yearly` values of the four `group = rebate` rows into the codes HALFYR / MNTHLY / QTLY / YEARLY, then dropping `monthly` and `quarterly` (keep `yearly`, `half_yearly`). Accept and return `invoice_frequency` in `GET /tots/{id}` and `PUT /tots/{id}/draft` with rule `in:HALFYR,MNTHLY,QTLY,YEARLY` and the 422 message given; remove `monthly` / `quarterly` from the schema, `validation`, models, resources, reviewer screens, PDF, clones, exports and SAP payloads; update API_CONTRACT.md (the free-text sentence of item 16 and the `rebate_lines` row) and add tests (each code accepted, invalid code 422, migration conversion, renewal clone keeps the field).

## 5. Demo run-book (both apps on one machine)

**Admin Panel `.env`** (names as above; values are yours): `APP_URL=http://127.0.0.1:8000`, `VOB_URL=http://127.0.0.1:8001`, `VOB_ALLOWED_IPS=127.0.0.1`,
`API_HMAC_SECRET`, `API_RSA_PRIVATE_KEY_PATH`, `API_RSA_KEY_ID=k1`, `TOT_ENFORCE_REQUIRED=false`, `TOT_ENFORCE_DOCUMENTS=false` (optional, makes the demo forgiving),
`TOT_SKIP_THIRD_PARTY=true`, `TOT_DEMO_SHOW_LINK=true` (the sign-in code is then also in `storage/logs/laravel.log`), `TOT_DOCS_DISK=vob_local`,
`TOT_DOCS_LOCAL_ROOT=<path to VOB>/storage/app/private`. Keep the queue worker running if mails are queued.

**VOB `.env`**: `ADMIN_API_BASE_URL=http://127.0.0.1:8000/api/v1`, the same `ADMIN_API_HMAC_SECRET` and `ADMIN_API_RSA_KEY_ID`, `ADMIN_API_RSA_PUBLIC_KEY_PATH` pointing at
`vob_public.pem` (the public half of the Admin's key pair), `VOB_SKIP_THIRD_PARTY=true`, `VOB_ENFORCE_REQUIRED` / `VOB_ENFORCE_DOCUMENTS` as on the Admin side
(a note appears on the form if they disagree), `APP_URL=http://127.0.0.1:8001`. Run `php artisan migrate`, then `php artisan serve --port=8001`.

1. **Admin (8000):** sign in as the owner / initiator, Initiate TOT for a vendor, choose yourself as a Buyer Reviewer. Copy the vendor link from the TOT page.
2. **VOB (8001):** open the link in a private window. Sign in with the vendor email and the code from `storage/logs/laravel.log`, then fill in the form
   (Save Draft / autosave), upload a few PDFs, press "Verify bank account" (instant, the banner says demo), press Submit. The tracker moves to Buyer review and the form turns read-only.
3. **Admin:** the owner opens the TOT (status "Pending with buyer"), reviews the data and documents, then **Reject** with a comment.
4. **VOB:** reload: the comment shows, the form is editable and the button says **Resubmit**. Fix something, Resubmit.
5. **Admin:** the owner **Approves**; the tracker in VOB shows the next stage.

The VOB `api_logs` table shows every call (signed, secrets redacted, account numbers masked), which is a good way to show the management what travels between the two applications.

## Adding new entries

Append a new numbered section above this one with: why VOB needs it, the Admin-side prompt in a code block, and a status line.

**Admin repo notes for item 18 (done):** (1) One class `App\Support\VendorSignInLimits` (`status`, `reset`, `resetAll`, `succeeded`) holds every per-vendor limit; Unblock calls `reset`, which clears the wrong-code counter, the hourly request counter, the 60-second wait and cancels the active code (its attempt counter goes with it). The success message names what was reset and `activity_logs` records which limits were active. (2) Vendors list and the TOT page show "Blocked: too many wrong codes / too many code requests (until HH:MM)", the Unblock button appears for either limit, and each vendor row shows codes this hour n/10, wrong tries n/5 and the resend wait; the code is never shown. (3) A successful sign-in clears the wrong-code and hourly counters and the resend wait. `VOB_OTP_MAX_PER_HOUR` default is now 10. (4) **Decision: the per-IP cap is dropped** (config, env and docs): VOB is the only caller, so any per-IP number is platform-wide; the per-e-mail limits protect individual vendors (they are counted for unknown addresses too). The "reset for all vendors" action asked for in the prompt was not built (owner: not required). (5) The 429 answer is unchanged.

---

## 19. DPDP consent for vendors, consent ledger and withdrawal with erasure - Status: DONE in the Admin repo (run php artisan migrate; fill the DPDP_GRIEVANCE_* values; VOB front end still to do, see API_CONTRACT.md section 10)

**What was built (Admin Panel):**
- **Notice:** one plain-language notice, built in `App\Support\DpdpNotice` from `config/dpdp.php` and served at `GET /api/v1/dpdp/notice`: every personal data item with its purpose, who sees it, retention, rights, how to withdraw (link + outcome), complaints (Grievance Officer, Data Protection Board). It contains the clause that **signed TOTs keep their personal data until the end of the current financial year (31 March) after a withdrawal**. **English and Hindi** (`?lang=en|hi`; English is the default shown on page load, VOB offers a language switch; each language has its own hash and button labels). Bump `config('dpdp.version')` whenever the wording changes: every vendor is asked again, and the consent log stores the version, the **language** and the SHA-256 of the exact text each vendor accepted.
- **Consent gate:** a vendor without a consent for the current version gets `403 consent_required` on every API call except `vendor/me`, `vendor/logout`, `vendor/consent`, `vendor/consent/withdraw`. So a skipped screen, or a session older than a new notice, is caught on the server. Login and `vendor/me` return `consent.required`.
- **Two separate logs** (Admin Panel > **DPDP Logs**, Admin only, each with filters and **Download Excel**; every consent, withdrawal and download also goes to `activity_logs`):
  - **Consent log**, table `vendor_consents` (separate from `users`, append-only: the model refuses update and delete): granted / declined, with vendor, **vendor brand name**, **Vendor Agreement No(s)**, vendor reference, masked e-mail + e-mail HMAC hash, notice version, **language agreed to** + hash of that text, channel, the vendor's IP and browser (sent by VOB as `client_ip` / `user_agent`), time.
  - **Withdrawal log**, table `vendor_withdrawals`: one line per withdrawal with its **request ID** (`DPDP-YYYYMMDD-XXXXXX`, unique, searchable in the log and quoted in the vendor's e-mail), vendor, brand name, Vendor Agreement No(s), masked e-mail + hash, language, channel, IP, what was erased and what is kept, `retained_until`, `retention_erased_at`, and the confirmation-mail status. Never deleted; only the three completion columns can be filled in afterwards.
- **Withdrawal (`POST /vendor/consent/withdraw`, bearer, `confirm: true`):** erases at once the vendor's `users` row (e-mail replaced by `erased-<ref>@erased.invalid`, name, phone, password, account inactive), `vendors.email`, API tokens, sign-in codes, and for every TOT that is not yet signed: `tots.vendor_email`, `tots.vendor_esign`, the e-sign signing link and the vendor signer e-mail in `esign_signers`, `tot_contacts` (name, phone, e-mail of Sales / Finance / Logistics) and the vendor `tot_signatories` (name, designation, contact no). TOTs the vendor **has signed** (e-sign completed, or the vendor's own e-sign done) keep those fields until `retained_until` (31 March, end of day, of the financial year of the withdrawal); the daily `dpdp:erase-due` job then erases them and sets `retention_erased_at` on the withdrawal line.
- **Final e-mail:** the vendor's address is read before the erasure and a confirmation (English or Hindi) is sent to it right after: request ID, date, vendor / brand / agreement no, what was erased, which signed TOTs are kept until when, open TOTs stopped. The address is held in memory for this one mail and is not stored anywhere (the log keeps only a masked copy and a hash). A failed send is shown as "Not sent" in the withdrawal log and never undoes the erasure. There is no second e-mail at the end of the financial year (the address is gone by then). The vendor can never sign in again (the e-mail is gone, so no code can be delivered), and the response says so (`outcome`).
- **Staff are out of scope:** only `user_type = vendor` is covered; the Admin Panel never asks staff for consent and `Dpdp::withdraw` refuses them.
- **Future API:** `Dpdp::withdraw($user, $channel, ...)` is the one place that erases; a server-to-server withdrawal route for another application can call it later (channel `api`). Not built.

**Decisions to confirm with Legal:** (1) "kept for one financial year" is implemented as until 31 March of the **current** financial year (1 April - 31 March): a vendor who withdraws on 28 March has the signed-TOT data erased on 1 April, three days later; the Hindi text is a working translation that Legal should review (`DPDP_RETENTION_MONTHS` no longer exists); (2) a TOT counts as signed when e-sign is completed or the vendor's own signature is in; (3) contact names and the vendor signatory's designation are erased together with the phone and e-mail you listed; (4) the Grievance Officer details (`DPDP_GRIEVANCE_*`) must be filled in before go-live.

**Not covered yet (needs your decision, see the answer to the request):** erasing/redacting the e-mail and phones that sit in `api_logs`, `activity_logs`, `emsigner_api_logs`, `sap_api_logs`, in uploaded documents (PAN, GST, cancelled cheque, signed agreement PDF) and in the SAP / Vistex copies; the notice in Indian languages other than English and Hindi; a rights-request (access / correction / nominee) workflow; breach notification; what happens to open TOTs of a withdrawn vendor; children's data (not applicable); processor contracts (eMudhra, Cashfree).

---

## 20. TOT renewal: pick the vendor, copy of last year's approved TOT, SAP update - Status: DONE in the Admin repo (no migration; add SAP_RENEWAL_ENDPOINT_PATH to .env if the path differs; VOB: see API_CONTRACT.md "Renewal TOTs" and section 10)

**What was built (Admin Panel):**
- **Initiate TOT - Renew** (`/tots/create?type=renew`): the Vendor Name text box is a **searchable single-select dropdown** showing `vendors.name - vendors.sap_vendor_code`; the "Existing ToT document" upload is gone. Only vendors with an **approved TOT and a SAP vendor code** are listed (SAP updates an existing record, so a vendor that is not in SAP yet cannot be renewed; vendors who withdrew their DPDP consent are left out). Picking a vendor fills **Vendor Email** from `vendors.email` and the Vendor Type from the vendor's latest TOT; the e-mail stays editable. The vendor name sent by the browser is ignored: it is always `vendors.name`.
- **Timeline / log:** first line `TOT renewal initiated for <name> vendor with Vendor code <code>`; when the e-mail was changed, a second line `Vendor email changed by <buyer> from <old> to <new>` (also in `activity_logs`, event `tot.vendor_email_changed`). **Decision:** the vendor signs in with the e-mail, so a changed address is applied to the vendor's login as well (`users.email` and `vendors.email`); an address that already belongs to another user is refused. Older TOTs keep the address they were sent to.
- **Validation:** the vendor must have an approved TOT of an **earlier** financial year (that is the one copied: the latest); only **one renewal per vendor and financial year**, whatever its state: `A renewal of this vendor is already initiated | in progress | completed (approved) for financial year 2026-27 (TOT No. ...)`; no other TOT of the vendor may exist in that year. The year checked is the one chosen on the form (the current year for everybody but the Admin, who may also pick the previous or next year).
- **Copy (one transaction, `TotService::initiateRenewal` / `cloneApprovedTot`):** a new `tots` row (type `renew`, `previous_tot_id` = the approved TOT, status "TOT Initiated", own invitation) and a **new row under the new `tot_id` in every form table**: `tot_vendor_details` (own TOT NO in `agreement_no`, `registration_type` = Renewal), `tot_company_codes`, `tot_purchase_orgs`, `tot_contacts`, `tot_outlets`, `tot_payment_terms`, `tot_trade_terms`, `tot_categories`, `tot_business_terms`, `tot_rebate_lines`, `tot_growth_slabs`, `tot_margins`, `vendor_deliverables`, `tot_pocs`, `tot_signatories` (signing dates cleared), `tot_clauses`. **`tot_bank_details` gets only the new `tot_id`** (fresh entry and fresh verification by the vendor). Reviewers and categories come from the form. The approved TOT is never changed. **Documents:** the PAN, GST, MSME certificates and the board resolution are copied (a new file each); the cancelled cheque and RTGS form belong to the bank account and are not. The generated / signed agreement PDFs, SAP details and approval data are not copied.
- **Renewal e-mail** to the vendor: the existing invitation, which already says "renewal of the Terms of Trade" for `type = renew`. Then the normal flow: vendor submits, reviewers, e-sign, Sync to SAP.
- **Sync to SAP for a renewal:** same screen, same payload, different service: `SAP_RENEWAL_ENDPOINT_PATH` (default `/zvp_bprt_chginb/zvp_bprt_chginb`), called like the creation one (GET with `X-CSRF-Token: Fetch` and the session cookie, then POST with the token). In `erpDetails`, **`vendorReferenceId` = `tot_vendor_details.agreement_no` of the previous approved TOT** and **`bpNumber` = `vendors.sap_vendor_code`**. A success message (type S, e.g. "Business partner 0011025318 successfully changed for the reference number ...") sets the TOT to "Synced to SAP"; `vendors.sap_vendor_code` is **not** changed (SAP only updated its record). A renewal without a SAP code or without a previous TOT NO is not sent. **`compCodetanExeption` is sent empty for a renewal** (one block per company code, all 11 keys present with "" values, as agreed with the SAP team); the exemption fields and the per-row section code are therefore not required on the Sync screen for a renewal. The screen pre-fills the vendor code from the vendor. Calls appear in `sap_api_logs` with the change-service endpoint.
- Tests: `tests/Feature/TotRenewalTest.php` and two new tests in `SapSyncTest.php`.

**Decisions to confirm:** (1) a vendor without a SAP vendor code (approved but never synced) cannot be renewed from the dropdown; (2) the e-mail change moves the vendor's login; (3) the four vendor documents are copied, say so if the vendor must always re-upload; (4) the "current financial year" check uses the financial year selected on the form; (5) the SAP change service answer is read like the creation one (type S, `messageV1` = the business partner number): confirm with the SAP team that it is the same shape on their side.

---

## 21. Parent / child TOTs: Parent Code check, automatic renewal of child TOTs, vendor code on the TOT - Status: DONE in the Admin repo (no migration)

**What was built:**
- **Vendor code on the TOT:** after a successful SAP sync the code is also saved to `tot_vendor_details.vendor_code` (a renewal: the vendor's existing code).
- **Parent Code check** (`TotFormService::parentCodeIsValid`): `vendor_details.parent_code` must be the `vendors.sap_vendor_code` of another vendor. Checked on every save/draft and on Submit; message `Parent code is invalid. Enter the vendor code of the parent business.` (422 on `vendor_details.parent_code`).
- **Automatic renewal of children** (`TotParentRenewal`, called at the end of a successful Sync to SAP, first-time or renewal): every vendor with a TOT whose `parent_code` is this vendor's code gets a clone of its latest approved TOT of an earlier year, for the **same financial year as the parent's TOT**, unless it already has a TOT in that year. New status **Renewed by Parent** (`renewed_by_parent`): counts as approved (final), no e-sign, no SAP sync, no "Start e-sign". Every TOT table is copied under the new `tot_id` (own TOT NO), **the bank details and all documents too**, the reviewers and categories, and a new PDF is generated with the diagonal watermark `Renewed – In Continuation of Parent TOT` on every page. A child that is itself a parent is renewed in turn. The timeline of both TOTs says what happened.
- **Dates:** every date of the copy (agreement period, bank guarantee and security cheque dates ...) is moved by the number of years between the two financial years (a 29 Feb becomes 28 Feb when needed); last year's TOT is untouched.
- **E-mail:** the child vendor gets "Terms of Trade <FY>: renewed in continuation of your parent TOT" (TOT NO, financial year, no action needed), copy to the TOT owner (`TotRenewedByParent`). A mail that fails is logged and never undoes the renewal.
- **Initiate TOT - Renew:** a vendor whose TOT of that financial year is "Renewed by Parent" is refused ("... already renewed in continuation of its parent TOT (TOT No. ...). It cannot be renewed again.").
- **Top down only:** the renewal of a child (its own, or by its parent) never creates or changes anything on its parent; only the vendor's own children follow it.
- A failure while renewing a child never undoes the parent's sync: it is logged and noted on the parent's timeline.
- Tests: `tests/Feature/TotParentRenewalTest.php`, one test in `SapSyncTest.php`; the API tests now create the parent vendor their sample Parent Code points to (`makeParentVendor`).

**Decisions to confirm:** (1) a TOT synced to SAP before this change keeps an empty `tot_vendor_details.vendor_code` (not backfilled: the application is not live yet); (2) VOB: show the Parent Code error and the new status (API_CONTRACT.md, "Parent Code and child TOTs").

---

## 24. "TOT Agreement Completed" e-mail with the Partner Code at Sync to SAP - Status: DONE in the Admin repo (no migration)

When the MDM user's Sync to SAP succeeds and the TOT becomes `synced_to_sap` (first-time TOT or renewal), the vendor gets the e-mail **"Terms of Trade <FY>: TOT Agreement Completed"** (`TotAgreementCompleted`, copy to the TOT owner): TOT NO, financial year, and **Your Partner Code: `tot_vendor_details.vendor_code`** (the code saved at that sync). No mail when SAP refuses the request. A mail that cannot be sent is logged and never undoes the sync. Not sent for TOTs "Renewed by Parent" (no SAP sync). Tests: two in `SapSyncTest.php`.

---

## 25. One TOT per vendor, financial year AND region; partner code per region; renewal per region - Status: DONE in the Admin repo (no migration)

- **Initiate / edit TOT:** the "TOT already exists" check is now vendor + financial year + region. "No region" is a region of its own: no region next to region X is allowed; two TOTs with the same region (or both without) are refused. Message: `A TOT already exists for this vendor in this financial year and region.` (without a region: `... without a region. Choose a region to start another one.`).
- **Scope prefill:** a TOT started with a region gets `tot_vendor_details.scope_type = Regional` and `scope_state = <region code>`, so the vendor's form (VOB) opens with Scope Type Regional and that region selected (still editable by the vendor). When the owner changes the region on Edit TOT the prefill follows, unless the vendor already chose something else.
- **SAP:** every TOT of a first-time kind creates its own business partner (create service). `tot_vendor_details.vendor_code` holds the code of that TOT; `vendors.sap_vendor_code` keeps only the **first** code (it is no longer overwritten). The "TOT Agreement Completed" e-mail shows the TOT's own Partner Code.
- **Renewal per region:** the renew dropdown has one line per vendor and region: `Vendor name - partner code - Region` (`No region` when none). The region comes with the line and is fixed (the Region field is read-only on a renewal). The copy, the "one renewal per year" and the "TOT already exists" checks are per vendor and region. SAP renewal sends the partner code **of the TOT being renewed** (`bpNumber`) and its TOT NO (`vendorReferenceId`).
- **Parent / child:** a child is renewed per region (each of its regional TOTs is cloned); the parent's code is the code of the synced parent TOT. The Parent Code check accepts the code on another vendor's record or the code of one of its synced TOTs.
- **API:** the TOT summary rows (`tot`, `tots[]`, `GET /tots`) have `region` (name, null when none): VOB shows it so two TOTs of one financial year can be told apart. API_CONTRACT.md updated.
- Tests: `TotTest`, `TotRenewalTest`, `SapSyncTest`, `TotParentRenewalTest`, `ApiTotTest`.

**Note:** TOTs synced before this change have no code of their own on the TOT; they fall back to the vendor's code (so two old regional TOTs of one vendor would share it). The application is not live, so no backfill.

**Addition to item 25:** `vendors.sap_vendor_code` now holds **every** partner code of the vendor, comma separated (`0011000001,0011000077`), a code is added after each successful first-time Sync to SAP (never duplicated, never removed). Vendors page (`/users?role=vendor`): the "SAP vendor code" column shows one badge per code; the Excel export lists them separated by ", ". The Parent Code check and the TOT search match any one of them (exact code, not part of one). `Vendor::sapCodes()` returns them as a list; a TOT's own code stays in `tot_vendor_details.vendor_code`.
