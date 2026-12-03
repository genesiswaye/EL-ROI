# Deploying StudentLancer

StudentLancer is four pieces that must run together:

| Piece | What it is | Where it runs |
|---|---|---|
| Web app | PHP 8.2+ pages, Apache | VPS, `/var/www/studentlancer` |
| Database | MySQL 8 (or MariaDB 10.6+) | same VPS, localhost only |
| AI service | `AI/ai_server.py` (FastAPI): recommender scoring + chatbot | same VPS, `127.0.0.1:8000`, systemd |
| Chatbot LLM | Groq API (OpenAI-compatible) | Groq's servers, called by the AI service |

```
 Browser ──HTTPS──> Apache + PHP ──PDO──> MySQL
                        │                   ▲
                        │ HTTP + Bearer      │ PyMySQL
                        ▼ token (localhost)  │
                    AI service (uvicorn) ────┘
                        │ HTTPS
                        ▼
                    Groq LLM API (chatbot only)
```

**Why this layout**

* GitHub stores the code. It cannot run PHP, MySQL or a Python server (GitHub Pages is static only).
* Shared PHP hosting (cPanel) usually cannot keep a Python process running, so the AI service would have nowhere to live. One small VPS runs everything and costs about the same.
* The browser never talks to the AI service. PHP calls it over `127.0.0.1` with a shared token, so the port is never exposed and `localhost` addresses never reach a visitor's browser (that was the original hosting bug).
* Ollama + phi3 needs several GB of RAM and is slow on CPU. A hosted LLM API (Groq, free tier) answers in about a second and needs no GPU. The chatbot's StudentLancer knowledge lives in `AI/chatbot/prompt.py`, so it moves with the code. To switch provider, change the `LLM_*` variables. Any OpenAI-compatible API works, including a self-hosted Ollama (`LLM_API_BASE=http://127.0.0.1:11434/v1`) if you ever get a bigger server.

**Cost estimate:** a VPS with 2 vCPU / 2–4 GB RAM (Hetzner CX22, DigitalOcean, Contabo, etc.) is about US$5–8/month. A domain is about US$10–15/year. Groq free tier is US$0, and Let's Encrypt is free.

---

## 1. Server preparation (Ubuntu 24.04)

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y apache2 mysql-server \
  php php-mysql php-curl php-mbstring php-xml php-zip php-intl php-gd libapache2-mod-php \
  python3 python3-venv python3-pip composer git unzip certbot python3-certbot-apache
sudo timedatectl set-timezone Africa/Lagos
sudo ufw allow OpenSSH && sudo ufw allow 'Apache Full' && sudo ufw enable   # port 8000 stays closed
```

## 2. Get the code

```bash
sudo git clone https://github.com/<you>/<repo>.git /var/www/studentlancer
cd /var/www/studentlancer
sudo composer install --no-dev --optimize-autoloader      # vendor/ is not in git
sudo mkdir -p storage/logs uploads/cover_letters uploads/samples uploads/submissions
sudo chown -R www-data:www-data /var/www/studentlancer
sudo chmod -R 750 storage uploads
```

The compiled CSS (`dist/output.css`) is committed, so the server does not need Node. If you change Tailwind classes, run `npm install && npm run build` locally and commit the result.

## 3. Database

```bash
sudo mysql <<'SQL'
CREATE DATABASE finalyearproject_db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'studentlancer'@'localhost' IDENTIFIED BY '<strong password>';
GRANT ALL PRIVILEGES ON finalyearproject_db.* TO 'studentlancer'@'localhost';
SQL
```

* **New, empty database:** `mysql -u studentlancer -p finalyearproject_db < database/schema.sql`. This creates every table and the skills list, and records migration 001 as applied.
* **Moving your existing local data:** dump it locally (`mysqldump -u root finalyearproject_db > dump.sql`), import it on the server, then apply any `database/migrations/*.sql` not yet listed in `schema_migrations`. Copy the `uploads/` folder across too: cover letters and submissions live there, not in the database.

Create the first admin (the web form needs an admin to be signed in already):

```bash
sudo -u www-data php database/create_admin.php you@studentlancer.net "Your Name" super_admin
```

## 4. Configuration (`.env`)

```bash
sudo cp .env.example .env && sudo nano .env
sudo chown www-data:www-data .env && sudo chmod 640 .env
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # paste as AI_SERVICE_TOKEN
```

Fill in every value. Use **new** keys, not the ones that were in the old repository (see *Secrets* below).

* `APP_URL=https://studentlancer.net`, `APP_ENV=production`, `APP_DEBUG=false`
* `DB_*`: the user created above
* `GOOGLE_*`: see §7
* `PAYSTACK_*`: test keys first, live keys when ready
* `MAIL_*`: Gmail App Password or any SMTP provider
* `AI_SERVICE_URL=http://127.0.0.1:8000`, `AI_SERVICE_TOKEN=<random>`
* `LLM_API_KEY`: create one at https://console.groq.com/keys

PHP and the AI service both read this one file.

## 5. AI service

```bash
cd /var/www/studentlancer/AI
sudo -u www-data python3 -m venv venv
sudo -u www-data venv/bin/pip install -r requirements.txt
sudo -u www-data venv/bin/python train_model.py       # trains on your DB + the documented seed prior
sudo cp ../deploy/studentlancer-ai.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now studentlancer-ai
curl -s http://127.0.0.1:8000/health      # {"status":"ok","model":{"loaded":true,...},"chatbot":{"llm_configured":true,...}}
sudo -u www-data php ../cron/refresh_ai_scores.php
```

The model file (`studentlancer_model.pkl`) is **not** in git. Each server trains its own from its own database, so it always matches the installed scikit-learn version and the real data. With no hiring history yet, the model uses only the documented seed prior (`AI/seed_data.py`). As real hire/reject decisions build up, they outweigh the prior automatically, and the weekly cron retrains.

## 6. Apache + HTTPS

```bash
sudo cp deploy/apache-studentlancer.conf /etc/apache2/sites-available/studentlancer.conf
sudo a2enmod rewrite headers && sudo a2ensite studentlancer && sudo a2dissite 000-default
sudo systemctl reload apache2
sudo certbot --apache -d studentlancer.net -d www.studentlancer.net
```

Point the domain's DNS `A` records (`@` and `www`) at the VPS IP before running certbot.

Production PHP settings (`/etc/php/8.3/apache2/conf.d/99-studentlancer.ini`):

```ini
display_errors = Off
log_errors = On
upload_max_filesize = 25M
post_max_size = 26M
session.cookie_secure = 1
expose_php = Off
```

## 7. External services

| Service | Setting |
|---|---|
| Google Cloud Console → OAuth client (Web) | Authorised redirect URI: `https://studentlancer.net/auth/google_callback.php`. Authorised JS origin: `https://studentlancer.net`. Rename the OAuth consent screen app to **StudentLancer**. |
| Paystack Dashboard → Settings → API Keys & Webhooks | Webhook URL: `https://studentlancer.net/wallet/paystack_webhook.php` |
| Groq console | API key → `LLM_API_KEY` |

Only email domains listed in `STUDENT_EMAIL_DOMAINS` and `LECTURER_EMAIL_DOMAINS` in `.env` can sign in with Google (defaults: `stu.cu.edu.ng`, `cu.edu.ng` for students and `covenantuniversity.edu.ng` for lecturers). Companies register with email and password at `/auth/company_register.php`.

## 8. Scheduled jobs

```bash
sudo crontab -u www-data deploy/crontab.txt
```

This sets up hourly escrow auto-release, nightly AI score refresh, weekly model retraining, and nightly database backups.

## 9. Updating

```bash
cd /var/www/studentlancer
sudo -u www-data git pull
sudo -u www-data composer install --no-dev --optimize-autoloader
# apply new database/migrations/*.sql, if any
sudo -u www-data AI/venv/bin/pip install -r AI/requirements.txt
sudo systemctl restart studentlancer-ai
```

## 10. Troubleshooting

| Symptom | Check |
|---|---|
| "AI match unavailable" on jobs | `systemctl status studentlancer-ai`, `curl 127.0.0.1:8000/health`, and that `AI_SERVICE_TOKEN` matches in `.env` |
| Chatbot says it "can't reach its language model" | `LLM_API_KEY` set? `journalctl -u studentlancer-ai`. A Groq 429 means the free-tier limit was hit |
| Blank page or 500 error | `storage/logs/php-error.log`, `/var/log/apache2/studentlancer-error.log` |
| Google sign-in "redirect_uri_mismatch" | the redirect URI in Google Console must equal `GOOGLE_REDIRECT_URI` exactly |
| Wallet top-up not credited | Paystack webhook URL, `PAYSTACK_SECRET_KEY`, `storage/logs/php-error.log` |

## Secrets

`.env`, `auth/secret.json`, uploads, venvs, `vendor/`, `node_modules/` and model files are git-ignored. The Google OAuth secret, a Paystack test secret key and a Gmail app password **were committed in earlier history** and are still in the GitHub history. Treat them as public: revoke and replace all three (Google Cloud Console, Paystack dashboard, Google Account → App passwords) and put the new values only in `.env`.

## Temporary demo without a server

A Cloudflare Tunnel (`cloudflared tunnel --url http://localhost`) still works for a quick demo from XAMPP. Start the AI service too (`AI\winvenv\Scripts\python -m uvicorn ai_server:app --port 8000`, or the port in your `.env`). The site goes offline when your laptop does, which is why the VPS setup above is the real deployment.
