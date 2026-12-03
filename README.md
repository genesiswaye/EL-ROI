# StudentLancer

An AI-assisted freelancing platform for Covenant University. Students offer services and take on paid jobs. Lecturers and companies post opportunities and hire. Payments go through an escrow wallet.

Final-year Computer Engineering project, Covenant University.

## Features

* **Accounts:** Google sign-in for students (`stu.cu.edu.ng`, `cu.edu.ng`) and lecturers (`covenantuniversity.edu.ng`). Email/password sign-up for companies, which an admin approves.
* **Jobs:** posting with required skills, browsing and search, proposals with a cover letter.
* **Hiring workflow:** pending → hired (in progress) → work submitted → revision requested / accepted → completed. Each application has its own message thread.
* **Wallet:** Paystack top-up and escrow held on hire. Funds are released on acceptance, or automatically after 7 days without review. 5% platform commission. Withdrawals are approved by admins.
* **Reviews and ratings** after completed jobs. Disputes are resolved by admins.
* **AI job recommendations and applicant ranking:** a Logistic Regression model trained on the platform's own hire/reject decisions (skill overlap, rating, completed jobs). See `AI/train_model.py`.
* **AI assistant (chatbot):** answers questions about how StudentLancer works. Wallet and application questions are answered from the user's real data.
* **Admin panel:** company verification, withdrawals, disputes, fraud flags and audit logs.

## Architecture

```
PHP 8.2 + Apache  ──>  MySQL / MariaDB
       │
       └── HTTP (localhost, token) ──>  AI service: FastAPI (AI/ai_server.py)
                                          ├─ /score  recommender (scikit-learn)
                                          └─ /chat   chatbot ──> Groq LLM API
```

Frontend: server-rendered PHP with Tailwind CSS 4 and TomSelect. No JS framework.

| Folder | Contents |
|---|---|
| `auth/` | Google OAuth, company login and registration |
| `jobs/`, `applications/`, `messages/`, `ratings/`, `disputes/` | Core workflow |
| `wallet/` | Wallet, Paystack, escrow ledger (`transaction.php`) |
| `admin/` | Admin panel |
| `AI/` | AI service, model training, chatbot (`AI/chatbot/`), chat UI (`AI/frontend/`) |
| `includes/` | Shared PHP (`ai_client.php` = PHP↔AI bridge, `uploads.php`, nav) |
| `config/` | Environment-driven configuration (`env.php`, `app.php`, `database.php`) |
| `cron/` | Escrow auto-release, AI score refresh |
| `database/` | `schema.sql`, migrations, admin and repair scripts |
| `deploy/` | systemd, Apache and cron files |
| `docs/` | `DEPLOYMENT.md`, `AUDIT.md` |

## Local development (Windows + XAMPP)

1. Clone into `C:\xampp\htdocs\EL-ROI` and point Apache's DocumentRoot (or a vhost) at it, with `AllowOverride All`.
2. Run `composer install`.
3. Create the database `finalyearproject_db` and import `database/schema.sql`, or your own dump plus `database/migrations/*.sql`.
4. Run `copy .env.example .env` and fill it in. For local use, set `APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=http://localhost`, `DB_USER=root` and an empty `DB_PASS`.
5. Set up the AI service:
   ```powershell
   cd AI
   python -m venv winvenv
   winvenv\Scripts\pip install -r requirements.txt
   winvenv\Scripts\python train_model.py
   winvenv\Scripts\python -m uvicorn ai_server:app --host 127.0.0.1 --port 8000
   ```
   If port 8000 is taken, use another one and set `AI_SERVICE_URL` to match.
6. Create the first admin: `php database/create_admin.php you@example.com "Your Name"`.
7. CSS: `npm install`, then `npm run dev` (watch) or `npm run build`.

Without `LLM_API_KEY`, the chatbot still answers wallet and application questions from the database and politely reports that general answers are unavailable. Without the AI service, job pages show "AI match unavailable". Nothing else breaks.

## Recommender in brief

* **Features** (`AI/features.py`): fraction of the job's required skills the student has, number of matched skills, average rating (3.0 when unrated), log(1 + completed jobs).
* **Training data** (`AI/train_model.py`): every real hire/reject decision in `applications`, with the rating and completed-job count as they were *at the time of applying*. A small documented rule-based prior (`AI/seed_data.py`) keeps the model sensible while real data is scarce; its weight shrinks as real decisions grow. Training refuses to save a model that scores better-qualified students lower.
* **Serving:** PHP computes features from the live database and asks the AI service for scores. These are cached in `job_recommendations` and `applications.ai_score`, and refreshed when skills, reviews, jobs or the model change.

## Deployment

See **[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)**: one small Ubuntu VPS running Apache, PHP, MySQL and the AI service under systemd, with Groq for the chatbot.

## Security notes

* All secrets live in `.env` (git-ignored). `.env.example` lists every setting.
* Forms are CSRF-protected. Uploads are type-checked, renamed, and stored where scripts cannot run.
* Credentials committed in early history must be rotated. See the *Secrets* section in DEPLOYMENT.md.
