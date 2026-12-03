# StudentLancer – Phase 1 Audit (2026-12-03)

Everything below was checked against the code and the live local database
(`finalyearproject_db`, MariaDB 10.4 via XAMPP, PHP 8.2.12, Python 3.14 in `AI/winvenv`).
A full database backup was taken before anything else:
`database/backups/finalyearproject_db_2026-12-03_pre-audit.sql` (git-ignored).

Legend: **WORKS** = verified working · **PARTIAL** = works with defects · **BROKEN** = does not work as intended · **UNSAFE** = works but is a security/data-integrity risk.

---

## 1. Repository & project hygiene

| Finding | Status |
|---|---|
| `vendor/`, `node_modules/`, `AI/winvenv/`, `AI/venv/` are **committed** (~33,000 of 35,266 tracked files) even though `.gitignore` lists them — they were added before the ignore rules. | BROKEN |
| User uploads (`uploads/cover_letters`, `uploads/submissions`, `uploads/samples`) are committed, including personal documents. | UNSAFE |
| **Google OAuth client secret is hard-coded** in `auth/google_login.php`, `auth/google_callback.php`, `config/oauth.php` and is present in the history already pushed to `origin/main` (GitHub). `auth/secret.json` (untracked) also holds it. | UNSAFE – must be rotated |
| **Paystack secret key** hard-coded in `wallet/verify_payment.php`; public key in `wallet/dashboard.php`, `wallet/dashboard1.php`. | UNSAFE – rotate |
| No SQL schema / migration files exist in the repo; the schema only lives in the local MySQL data directory. | BROKEN for deployment |
| `AI/training_data.csv` is empty (0 bytes). | — |
| Duplicate/dead pages: `admin/` has kebab- and snake-case twins (`audit-logs.php`/`audit_logs.php`, `fraud-flags.php`/`fraud_flags.php`, `create-admin.php`/`create_admin.php`, `admins.php`/`admins2.php`), `wallet/dashboard1.php`, `jobs/newwww.php`, `helper_pages/`, `session_test.php`, `admin/generate.php` (prints a hash of a hard-coded admin password), `applications/accept_submission.php` and `applications/request_revision.php` (not linked anywhere). | Cleanup |
| "CampusLink" branding still in 15 files (page titles, OAuth project name, upload filenames). | PARTIAL |
| `config/oauth.php` is syntactically valid but nonsensical (calls `$client->…` on an undefined variable if ever included). | BROKEN |
| All 186 project PHP files pass `php -l` (no syntax errors). | WORKS |

## 2. Database (27 tables)

Schema dumped and reviewed. Key observations:

- Relationships are mostly sound (FKs on applications→jobs/users, escrows, messages, reviews, work_submissions).
- `wallets.user_id` has **no UNIQUE key** → duplicate wallets are possible (none exist today).
- `skills.name` and `job_recommendations(student_id,job_id)` each have a **duplicate unique index**.
- `escrows` has duplicated FKs (`escrows_ibfk_1`/`fk_job`, `escrows_ibfk_2`/`fk_employer`); `disputes` likewise.
- `applications.status` enum has `in_progress`/`submitted`, but **no code ever sets them** – the real flow is `pending → accepted → completed` (+ `rejected`). Revision state only lives on `work_submissions.status`.
- `users.google_id` is `NOT NULL` – companies get an empty string.
- **Data inconsistencies found:**
  - `users.rating` / `completed_jobs` are out of sync with real data: user 1 shows `completed_jobs=3` but has 10 completed applications; users 2 and 5 have ratings 3.5 / 4.2 with **zero reviews**.
  - Sum of `wallets.held_balance` = ₦241,999 but sum of `escrows` still `held` = ₦206,999 → **₦35,000 discrepancy** (matches the one refunded escrow; the refund did not release the held balance correctly, or was double-counted).
  - 5 `transactions` rows have an empty `type` (an invalid enum value was inserted).

## 3. Authentication & access control

| Area | Finding | Status |
|---|---|---|
| Google OAuth | Domain → role mapping (`stu.cu.edu.ng`, `cu.edu.ng` → student, `covenantuniversity.edu.ng` → lecturer) is correct. Companies cannot use it. | WORKS (logic) |
| Google OAuth | `google_callback.php` prints `$_SESSION` with `print_r` **before** redirect headers – only works locally because XAMPP has `output_buffering=4096`; on most hosts the redirect fails and session data is shown to the user. | BROKEN in production |
| Google OAuth | Redirect URI hard-coded to `http://localhost/...`; no OAuth `state` parameter (CSRF on login). | BROKEN in production |
| Company login | Uses `password_hash` / `password_verify`; blocks `pending` / `rejected` accounts. | WORKS |
| `includes/authorize.php` | File ends by calling `requireRole(['student'])` **and then** `requireRole(['lecturer','company'])` – any page that includes it would lock out everyone. (Currently unused.) | BROKEN |
| Admin area | Admin login (`admins` table, `$_SESSION['admin_id']`) and a second notion of admin (`users.is_admin`, `$_SESSION['is_admin']`) are mixed. `process_withdrawal.php` and `resolve_flag.php` check `is_admin`, the rest check `admin_id`. | BROKEN |
| Admin area | **No login check** on `admin/companies.php`, `withdrawal.php`, `audit-logs.php`, `fraud-flags.php`, `dashboard.php`, `analytics.php` – company data, bank details and audit logs are publicly readable. | UNSAFE |
| CSRF | Only `process_withdrawal.php` uses a CSRF token; every other state-changing POST (hire, release escrow, rate, withdraw, message) has none. | UNSAFE |

## 4. Jobs, applications, messaging, submissions, reviews

| Area | Finding | Status |
|---|---|---|
| Apply (`jobs/submit_proposal.php`) | **No role check** – lecturers and companies can apply for jobs (spec: only students). Duplicate-apply and own-job checks exist. | BROKEN |
| File uploads (proposal cover letters, samples, work submissions) | **No extension/MIME allow-list** and files keep their original extension inside the web root. Uploading `x.php` gives remote code execution. No `.htaccess` in `uploads/`. | UNSAFE – critical |
| Hire (`jobs/accept_application.php`) | **Job-ownership check is commented out** – any logged-in user can hire on someone else's job (and reject all its other applicants). Also reads `$application['title']` before checking the row exists. | UNSAFE |
| Messages (`messages/fetch_messages.php`) | No login or ownership check – anyone can read any conversation by `application_id`. | UNSAFE |
| Messages (`messages/messages.php`) | Sending and listing per application work; empty state text is "No messages in this conversation yet." (spec wants "No messages yet."). | PARTIAL |
| Submit work | Works for `accepted` applications; versioning works. Application status stays `accepted` (never `submitted`). | PARTIAL |
| Review submission (`applications/review_submission.php`) | Accept → releases escrow, completes application/job, increments `completed_jobs`, redirects to rating. Ownership is checked. Revision request updates the submission but **does not notify the student**. Open redirect via `return`. | PARTIAL |
| Ratings (`ratings/ratings.php`) | **No check that the rater is the job's employer or that the work was completed** – any logged-in user can rate any student via `?application_id=`. Average recalculation itself is correct. | UNSAFE |
| Auto-release cron | Releases escrow 7 days after submission; not scheduled anywhere. | PARTIAL |

## 5. Wallet, Paystack, escrow

| Area | Finding | Status |
|---|---|---|
| Funding (`wallet/verify_payment.php`) | Verifies the reference server-side with Paystack; double credit prevented by the UNIQUE `transactions.reference`. | WORKS (with test key) |
| Funding | A failed verification logs a row **with the same reference**, so a later successful retry of that reference is refused as "already processed". | PARTIAL |
| Webhook | Secret key is the placeholder `sk_test_YOUR_SECRET_KEY` → **every webhook is rejected**. | BROKEN |
| Escrow hold / release | `holdFunds` / `releaseFunds` use row locks and transactions; 5% fee is calculated correctly (₦10,000 → ₦500 fee, ₦9,500 net). | WORKS |
| Withdrawals | Funds move to `withdrawal_hold`; admin approve/reject is transactional. Minimum is ₦1,000 in code but the chatbot says ₦5,000. | PARTIAL |
| Ledger consistency | See §2: ₦35,000 held-balance mismatch and 5 untyped transactions. | BROKEN data |

## 6. AI recommendation & applicant ranking

**Verdict: BROKEN at the root – the scores shown are not meaningful.**

1. **The saved model is inverted.** Logistic-regression coefficients: `skill_match −0.40`, `matched_skills −0.40`, `rating +0.23`, `completed_jobs 0`.
   Tested: a student with **no matching skills scores 98.75%**; a student with **all required skills scores 50.93%**.
2. **Why:** `train_model.py` (a) overwrites the real `skill_match` with `matched_skills / 3`, (b) labels only `accepted`/`completed` as hired, (c) trains on 24 labelled rows of which 21 are "hired" – most jobs had a single applicant, so almost everyone was hired regardless of skills. There is not enough real signal for the model to learn from yet.
3. **Displayed percentage is mostly a hand-written formula**, not the model: `70×skill_match + 20×rating/5 + min(completed,10) + 0.15×model`. The model contributes at most 15 points.
4. **Inconsistent scores:** `browse_jobs.php` *sorts* by `job_recommendations.ai_score` but *displays* the freshly computed formula value.
5. **Applicants are not ranked** – `view_applications.php` orders by `created_at DESC`.
6. **Performance:** every score spawns a new Python process via `shell_exec` (measured 4–18 s each). Browse Jobs does this once per job card, so a page of 10 jobs can take 40 s – 3 min. `post_job.php` re-scores all unscored applications on **every page load**.
7. **Not deployable:** Python path hard-coded to `C:\xampp\htdocs\EL-ROI\AI\winvenv\Scripts\python.exe`; most PHP hosts disable `shell_exec`.
8. `users.rating` / `completed_jobs` inputs are themselves stale (see §2).

## 7. Chatbot

**Verdict: PARTIAL locally, BROKEN when hosted.**

| Finding | Status |
|---|---|
| The browser calls `http://127.0.0.1:8000/chat` directly from JavaScript – on a hosted site that address points at the *visitor's own computer*. | BROKEN in production |
| FastAPI trusts `user_id` from the request body, and `GET /chat-memory/{user_id}` is unauthenticated; with `allow_origins=["*"]` anyone can read another user's chat history or ask for their wallet balance. | UNSAFE |
| Code now uses Ollama model `qwen2.5:1.5b` (not `phi3`); needs Ollama running on the same machine. | Not deployable |
| `get_history()` returns `{role, message, created_at}` but the LLM expects `{role, content}` → history is malformed when sent to the model. | BROKEN |
| "How many jobs have I completed" intent queries `jobs.freelancer_id`, which does not exist → exception. | BROKEN |
| `@app.post("/chat")` decorator duplicated; no request validation, timeouts or rate limiting. | PARTIAL |
| System prompt (`AI/chatbot/prompt.py`) is detailed and largely accurate – a good base to keep. A few claims don't match the code (₦5,000 minimum withdrawal, receipts download, refund requests). | PARTIAL |
| Only the employer navigation links to the chatbot; the student nav does not. | PARTIAL |

## 8. Deployment readiness

Nothing is environment-driven: DB credentials, OAuth secrets, Paystack keys, Python paths and the AI server URL are all hard-coded. There is no `.env`, no `.env.example`, no schema/migrations, no deployment docs, and no production error-logging configuration. Debug output exists in `auth/google_callback.php` and `applications/accept_submission.php`.

---

# Repair log (Phases 2–4)

Status as of 2026-12-03. **Verified** means it was exercised against the local database or service, not just linted. Every changed PHP file passes `php -l`.

## Security & access control

| Fix | Verified |
|---|---|
| All secrets moved to `.env` (`config/env.php` loader); `.env.example` documents every key. `.gitignore` now covers `.env`, `auth/secret.json`, uploads, venvs, `vendor/`, `node_modules/`, model files and DB dumps. 35,076 dependency/upload files untracked (kept on disk, history not rewritten). | `git check-ignore` on each path |
| `.htaccess` blocks dotfiles, `config/`, `storage/`, `database/`, `docs/`, `vendor/`, `cron/`, AI sources/models/venvs, credential JSON files (`auth/secret.json` was downloadable), and runs no scripts in `uploads/`. | rules reviewed; Apache not running locally |
| Uploads: extension allow-list + MIME sniffing, random file names, 5–25 MB limits, PDFs/images only shown inline. | lint + code review |
| CSRF tokens on **every** state-changing form and handler (sweep shows 0 missing). Fetch/JSON callers receive a JSON 419. | sweep script, 419 tested on the chat proxy |
| Ownership checks: hire/reject (job owner, job open), messages (participants only), ratings (job owner, completed only), submissions/review/files. | intruder requests return 403 / "Unauthorized" / redirect |
| Every admin page requires an admin session; finance/support/super roles enforced on withdrawals, flags and disputes; only super admins create admins. | page sweep |
| Removed (now 404 stubs, safe to delete): `config/oauth.php`, `includes/test_mail.php`, `admin/generate.php`, `session_test.php`, old AI `shell_exec` scripts, `applications/accept_submission.php` (debug endpoint that released escrow with no ownership check), `applications/request_revision.php` (no ownership check), `applications/view_application.php` (withdraw via GET). | — |
| Google OAuth: `state` parameter, verified email, domain→role mapping, companies refused, no debug output, redirect URI from `.env`. Company login regenerates the session id. | code review (needs a real Google client to test end-to-end) |

## Workflow & data

| Fix | Verified |
|---|---|
| Apply: students only, job open, not own job, cover letter required. | role redirect tested |
| Withdraw application: the button linked to a missing page. Now `withdraw_application.php` (POST, CSRF, own pending application only; refuses politely if the employer already messaged). | lint |
| "Continue Work" (student) and "Message" (employer, jobs in progress) links pointed at broken URLs; both now open the application's conversation. | pages render |
| Empty conversation shows "No messages yet." | — |
| Submit work: version numbering under a row lock, employer notified. | page renders for owner, refused for others |
| Dispute resolver rewritten on the escrow ledger: release (5% fee), full refund, 10/90 partial, reject. | lint + ledger review |
| Paystack: secret key from env, failed attempts no longer block a retry, webhook works with the real key, NGN only. | needs Paystack test keys to exercise |
| Escrow auto-release cron: latest submission only, never during an open dispute, CLI only. | ran once locally |
| Data repairs (`database/repair_data.php`, dry-run by default): ratings / completed-job counters recomputed, ₦35,000 held-balance drift corrected, 5 untyped transactions fixed, application #16 (refunded dispute) set to rejected. | re-run shows 0 changes |
| Migration 001: `ai_state`, unique wallet per user, duplicate indexes removed, `jobs.status` NOT NULL. Fresh installs: `database/schema.sql` (loads in strict mode; identical tables/columns/36 FKs/71 index entries). | loaded into a scratch DB |
| Admin "Create Administrator" page only *simulated* success (nothing was saved). It now really creates the admin (password generated with `crypto.getRandomValues`, only the hash stored). CLI alternative for the first admin: `database/create_admin.php`. | CLI script tested |

## AI

| Fix | Verified |
|---|---|
| Recommender retrained with correct features and labels on real point-in-time decisions plus a documented, down-weighted seed prior; refuses to save a model that ranks better-qualified students lower. Coefficients are now all positive. | probes 24% → 57% → 84% → 93% as skills/rating/experience rise |
| Honest evaluation: leave-one-out on the 24 real decisions gives accuracy 0.46 / AUC 0.33. **There is not yet enough real hiring history for the model to learn beyond the prior.** It improves automatically as decisions accumulate (weekly retrain). | `train_model.py` output |
| Python runs as a FastAPI service (token-protected); PHP calls it over HTTP. Scoring 3 jobs takes 39 ms (was 4–18 s per job via `shell_exec`). Scores cached and invalidated on skill/review/job/model changes; nothing fabricated when the service is down ("AI match unavailable"). | service + staleness tests |
| Applicants ranked by AI score with a "Top match" badge; Browse Jobs sorted and displayed from the same score. | pages render |
| Chatbot: browser → `AI/frontend/chat_api.php` (session + CSRF) → AI service → Groq (any OpenAI-compatible API). Wallet/withdrawal/completed-jobs/application questions answered from the DB; 15 msg/min limit; markdown escaped; prompt facts corrected; Enter-to-send fixed. | browser test: account answers correct; graceful message without an API key |

## Still open

* **Needs your keys to test:** chatbot LLM answers (Groq key), Google sign-in on the real domain, Paystack top-up and webhook (test keys), SMTP mail.
* **Rotate** the Google OAuth secret, Paystack secret and Gmail app password. They are in the git history.
* Duplicate admin pages (`create-admin.php` / `create_admin.php`, `audit-logs.php` / `audit_logs.php`, `fraud-flags.php` / `fraud_flags.php`, `admins.php` / `admins2.php`), `jobs/newwww.php`, `wallet/dashboard1.php` and `includes/freelancer_nav.php` (unused) can be consolidated.
* Application status stays `accepted` while work is in progress or submitted; "Submitted" and "Revision requested" are tracked on `work_submissions`. This was kept rather than changing the enum used across many pages.
