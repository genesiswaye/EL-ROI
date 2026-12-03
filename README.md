# StudentLancer

An AI-assisted freelancing platform for universities. Students offer services and take on paid jobs. Lecturers and companies post opportunities and hire. Payments go through an escrow wallet.

Originally built as a final-year Computer Engineering project at Covenant University. Any university can run it: see [Use it for your own university](#use-it-for-your-own-university).

## Features

* **Accounts:** students and lecturers sign in with their university Google account (allowed email domains are set in `.env`). Companies sign up with email and password, and an admin approves them.
* **Jobs:** posting with required skills, browsing and search, proposals with a cover letter.
* **Hiring workflow:** pending → hired (in progress) → work submitted → revision requested / accepted → completed. Each application has its own message thread.
* **Wallet:** Paystack top-up and escrow held on hire. Funds are released on acceptance, or automatically after 7 days without review. 5% platform commission. Withdrawals are approved by admins.
* **Reviews and ratings** after completed jobs. Disputes are resolved by admins.
* **AI job recommendations and applicant ranking:** a Logistic Regression model trained on the platform's own hire/reject decisions (skill overlap, rating, completed jobs).
* **AI assistant (chatbot):** explains how the platform works. Wallet and application questions are answered from the user's real data.
* **Admin panel:** company verification, withdrawals, disputes, fraud flags and audit logs.

---

## Getting started (Windows)

### 1. What to download

| Software | Why | Download |
|---|---|---|
| **XAMPP** (PHP 8.2 or newer) | Apache web server, PHP and MySQL/MariaDB | https://www.apachefriends.org |
| **Composer** | Installs the PHP libraries (Google sign-in, PHPMailer) | https://getcomposer.org/download/ |
| **Python 3.12 or 3.13** | Runs the AI service (recommendations and chatbot). Tick *"Add python.exe to PATH"* when installing | https://www.python.org/downloads/ |
| **Git** | To clone the repository | https://git-scm.com/downloads |
| Node.js *(optional)* | Only if you change the Tailwind styles | https://nodejs.org |

You will also need these free accounts:

| Account | Used for | Where |
|---|---|---|
| Google Cloud | "Sign in with Google" for students and lecturers | https://console.cloud.google.com |
| Groq | The chatbot's language model (free tier) | https://console.groq.com/keys |
| Paystack (test mode) | Wallet top-ups | https://dashboard.paystack.com |
| Gmail App Password or other SMTP *(optional)* | Company approval emails | https://myaccount.google.com/apppasswords |

### 2. Get the code

```powershell
cd C:\xampp\htdocs
git clone https://github.com/genesiswaye/EL-ROI.git StudentLancer
cd StudentLancer
composer install
```

The site expects to be served from the web root, at `http://localhost/` and not `http://localhost/StudentLancer/`. Open `C:\xampp\apache\conf\httpd.conf` and set both lines to your folder:

```apache
DocumentRoot "C:/xampp/htdocs/StudentLancer"
<Directory "C:/xampp/htdocs/StudentLancer">
```

In the same `<Directory>` block, make sure `AllowOverride All` is set. Then start **Apache** and **MySQL** from the XAMPP Control Panel.

### 3. Create the database

1. Open http://localhost/phpmyadmin.
2. Create a database named `finalyearproject_db` with collation `utf8mb4_general_ci`.
3. Select it, go to **Import**, choose `database/schema.sql` and click **Import**. This creates every table and the list of skills.

### 4. Configure `.env`

```powershell
copy .env.example .env
notepad .env
```

For local use, set:

```ini
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost
DB_USER=root
DB_PASS=
```

Then fill in:

* **Your university:** `UNIVERSITY_NAME`, `STUDENT_EMAIL_DOMAINS`, `LECTURER_EMAIL_DOMAINS`. See [below](#use-it-for-your-own-university).
* **Google sign-in:** in Google Cloud Console, go to *APIs & Services → Credentials → Create credentials → OAuth client ID → Web application*. Add `http://localhost/auth/google_callback.php` under *Authorised redirect URIs*, then copy the client ID and secret into `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET`.
* **Chatbot:** put your Groq key in `LLM_API_KEY`.
* **AI service token:** set `AI_SERVICE_TOKEN` to any long random string. Generate one with `php -r "echo bin2hex(random_bytes(32));"`, using `C:\xampp\php\php.exe` if `php` isn't on your PATH.
* **Paystack:** test keys go in `PAYSTACK_PUBLIC_KEY` and `PAYSTACK_SECRET_KEY`.
* **Email** *(optional)*: `MAIL_USER` and `MAIL_PASS`.

Never commit `.env`. It is already listed in `.gitignore`.

### 5. Start the AI service

Open a second terminal in the project folder:

```powershell
cd AI
python -m venv winvenv
winvenv\Scripts\pip install -r requirements.txt
winvenv\Scripts\python train_model.py
winvenv\Scripts\python -m uvicorn ai_server:app --host 127.0.0.1 --port 8000
```

Leave this window open while you use the site. If port 8000 is already used by something else, pick another port (for example `--port 8100`) and set `AI_SERVICE_URL=http://127.0.0.1:8100` in `.env`.

`train_model.py` creates the recommendation model from your database. On a new, empty database it starts from a documented rule-of-thumb prior (`AI/seed_data.py`). As real hire/reject decisions accumulate, retrain to learn from them.

### 6. Create an admin and open the site

```powershell
C:\xampp\php\php.exe database\create_admin.php you@example.com "Your Name" super_admin
```

Then open:

* **http://localhost/**: the site. Students and lecturers use *Login → Sign in with Google*, and companies *Register as a company*.
* **http://localhost/admin/login.php**: the admin panel, where new companies are approved.

### 7. Check that everything works

| Check | Expected |
|---|---|
| http://localhost/ | StudentLancer home page |
| http://localhost/.env | **403 Forbidden** (if you can see it, `AllowOverride All` is not set) |
| `http://127.0.0.1:<port>/health`, using the port in `AI_SERVICE_URL` (8000 by default) | `"status":"ok"` and `"loaded":true`. If you see a page from a different program (for example a Django "Page not found"), something else is using that port: start the AI service on another port and update `AI_SERVICE_URL` |
| Browse Jobs as a student | "AI Match: X%" on each job |
| Chatbot: "What is my wallet balance?" | Your real balance |

If you see "AI match unavailable", or the chatbot says it is unavailable, the AI service isn't running, or `AI_SERVICE_URL` / `AI_SERVICE_TOKEN` / `LLM_API_KEY` in `.env` are wrong. The rest of the site keeps working without the AI service.

---

## Use it for your own university

Nothing about the university is hard-coded. In `.env`:

```ini
UNIVERSITY_NAME=University of Lagos
STUDENT_EMAIL_DOMAINS=student.unilag.edu.ng
LECTURER_EMAIL_DOMAINS=unilag.edu.ng
```

* Domains are the part of the email address after `@`. Separate several with commas.
* Only Google accounts on these domains can sign in. Student domains become student accounts, and lecturer domains become lecturer accounts.
* The university name appears on the login page and profiles, and in the chatbot's answers.
* Companies always use email and password, never Google sign-in.

Restart the AI service after changing `UNIVERSITY_NAME` so the chatbot picks it up.

If your university's Google Workspace restricts third-party apps, its IT administrator may need to allow your OAuth client.

---

## Putting it online

GitHub only stores the code. It cannot run PHP, MySQL or the Python AI service. To host the site, see **[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)**: one small Ubuntu VPS (about US$5–8/month) running Apache, PHP, MySQL and the AI service, with Groq for the chatbot.

## Project layout

| Folder | Contents |
|---|---|
| `auth/` | Google sign-in, company login and registration |
| `jobs/`, `applications/`, `messages/`, `ratings/` | Core workflow |
| `wallet/` | Wallet, Paystack, escrow ledger (`transaction.php`) |
| `admin/` | Admin panel |
| `AI/` | AI service (`ai_server.py`), model training, chatbot (`AI/chatbot/`), chat UI (`AI/frontend/`) |
| `includes/` | Shared PHP (`ai_client.php` connects PHP to the AI service; `uploads.php`; navigation) |
| `config/` | Settings read from `.env` |
| `cron/` | Escrow auto-release and AI score refresh (scheduled jobs) |
| `database/` | `schema.sql`, migrations, admin and repair scripts |
| `deploy/` | Server configuration (systemd, Apache, cron) |
| `docs/` | `DEPLOYMENT.md`, `AUDIT.md` (audit and repair log) |

## How the recommender works

* **Features** (`AI/features.py`): the fraction of the job's required skills the student has, the number of matched skills, average rating (3.0 when unrated), and log(1 + completed jobs).
* **Training** (`AI/train_model.py`): every real hire/reject decision in the database, using the student's rating and experience *at the time they applied*, plus a small documented prior that fades as real data grows. Training refuses to save a model that would rank better-qualified students lower.
* **Serving:** PHP reads the features from the live database and asks the AI service for scores. Scores are cached and refreshed when skills, reviews, jobs or the model change.

## Changing the styles (optional)

The compiled CSS (`dist/output.css`) is included, so you only need Node if you change Tailwind classes:

```powershell
npm install
npm run build
```

## Security notes

* All secrets live in `.env`. `.env.example` lists every setting with no real values.
* Forms are protected against cross-site request forgery. Uploads are type-checked, renamed, and stored where scripts cannot run.
