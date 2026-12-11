# DiSSENT — Cross-Border Journalism Platform

**Final Year Project 2026–27 · University of Limerick**

DiSSENT is a shared workspace for journalists, including refugee and displaced reporters, to submit stories, communicate with media teams and follow editorial review across borders.

The platform combines a PHP website with a Java (Spring Boot) backend. Messages travel between systems through **Apache Kafka**, and records are verified on a **Hyperledger Fabric** blockchain.

---

## Table of Contents

1. [Features](#features)
2. [Tech Stack](#tech-stack)
3. [System Architecture](#system-architecture)
4. [Project Structure](#project-structure)
5. [Prerequisites](#prerequisites)
6. [How to Run the Project](#how-to-run-the-project)
7. [Addresses and Ports](#addresses-and-ports)
8. [Sharing a Demo Link](#sharing-a-demo-link)
9. [Custom Domain dissent.ie (planned)](#custom-domain-dissentie-planned)
10. [Troubleshooting](#troubleshooting)
11. [Page Progress](#page-progress)
12. [Progress Log](#progress-log)
13. [Future Work](#future-work)
14. [Third-party content and permissions](#third-party-content-and-permissions)
15. [Team](#team)

---

## Features

- User registration, login, logout and password reset (strong password rules checked in PHP and shown live; limits on wrong passwords; changing a password logs out other devices)
- Journalist dashboard ("Across DiSSENT", "Your activity", "Getting started") and profile (name, category, picture)
- Secure messaging between journalists and media teams, with one image or PDF per message, unread counts and a phone layout with separate list and chat screens
- Private contacts: nobody can browse the members. You add someone with "New message" and their exact email address; they accept, decline or block the request
- Messages with files or personal details are held until an administrator approves them
- Report submission and editorial review
- Media Centre for published content
- Admin panel
- FAQ page with search, User guide, Terms of use and Privacy notice, and a Settings page (password, language, notifications, delete account)
- Accessible: "Skip to main content" link on every page, diagrams with text versions, styled "Page not found" page
- Blockchain-backed verification of reports (Hyperledger Fabric)
- Event messaging between the two backend systems (Apache Kafka)
- Responsive design for phones, tablets (including iPad) and desktops, with a hamburger menu

---

## Tech Stack

| Layer | Technology |
|---|---|
| Frontend | PHP 8.2 (Apache, in Docker), HTML, CSS, plain JavaScript (no framework) |
| Backend | Java, Spring Boot (Maven) — two services: `securecomm` and `securecomm2` |
| Messaging | Apache Kafka |
| Blockchain | Hyperledger Fabric (smart contract written in Go) |
| Database | MySQL 8 (website), MongoDB 7 (Spring Boot services) |
| Email | PHPMailer (installed with Composer); Mailpit as the local test inbox |
| Containers | Docker, Docker Compose |
| Monitoring | OpenTelemetry (turned off by default; set `OTEL_SDK_DISABLED=false` to turn it on) |

---

## Abstract level of the System Structure

```
  Browser
     │
     ▼
  PHP Website (docs/, Docker)  ──►  MySQL (Docker)
     │
     ▼
  SecureComm 1 (Spring Boot)  ──► Kafka ──►  SecureComm 2 (Spring Boot)
     │                                            │
     └──────────────►  Hyperledger Fabric  ◄──────┘
                       (smartcontract.go)
```

---

## Project Structure

```
DiSSENT-clean/
├── docs/                          # PHP website
│   ├── Pages/                     # All website pages (home, login, register, ...)
│   ├── includes/                  # Shared header.php and footer.php
│   ├── backend/                   # PHP backend (db.php, bootstrap.php security headers, blockchain/messaging clients)
│   ├── assets/                    # CSS, JavaScript and images
│   └── index.php
├── Cross-Border-Systems-using-Kafka-Broker-Architecture-and-Hyper-ledger-Fabric-main/
│   ├── Chaincode/                 # Hyperledger Fabric smart contract (smartcontract.go)
│   ├── docker and Shell files/    # Docker and setup scripts
│   ├── securecomm/                # Spring Boot service 1 (+ docker-compose.yml)
│   └── securecomm2/               # Spring Boot service 2
├── ai/  ( Future work)                          # AI compliance check: RAG + ReAct service (FastAPI), knowledge base, evaluation (ai/README.md)
├── docs-research/                 # Research documents (requirements.md), not served by the website
├── database/migrations/           # SQL changes to run on the database (outside the website folder)
├── docker/                        # Web container (Dockerfile, Apache security settings, composer.json/.lock for PHPMailer) + MySQL init SQL
├── private/                       # Report documents and message files (outside the web root, not pushed to GitHub)
├── site/                          # Static site assets
├── docker-compose.yml             # Website, MySQL, phpMyAdmin, Mailpit and the AI service
├── start-demo.ps1                 # One-click start script
├── DEPLOY-NOTES.md                # Server steps for each change (migrations, settings such as real SMTP)
├── .env.example                   # Format of the local .env (DISSENT_API_KEY, API_CRYPTO_AES_KEY_BASE64, SMTP settings, ADMIN_EMAIL, APP_DEBUG)
└── README.md
```

---

## Prerequisites

Install these before running the project:

- **Docker Desktop**: runs the website (PHP + Apache), MySQL, phpMyAdmin, Kafka, MongoDB and the Fabric network
- **Java 17 or newer**: check with `java -version`
- **Hyperledger Fabric test-network** (in WSL2): needed for report verification. See the Fabric section of the [backend README](Cross-Border-Systems-using-Kafka-Broker-Architecture-and-Hyper-ledger-Fabric-main/README.md)
- **Git** and **VS Code** (recommended)

> Maven does not need to be installed. Both services use the Maven Wrapper (`mvnw`).
> XAMPP is no longer needed. PHP now runs inside the `dissent-web` Docker container.

### Shared API key (`.env`)

PHP and both Spring Boot services authenticate to each other with one shared key, `DISSENT_API_KEY`, stored in a `.env` file in the `DiSSENT-clean` folder:

```
DISSENT_API_KEY=<a long random value>
API_CRYPTO_AES_KEY_BASE64=<32 random bytes, base64>
```

`API_CRYPTO_AES_KEY_BASE64` is the AES-256 key that `securecomm` and `securecomm2` use to encrypt messages between them. Both must use the same value. There is no built-in default any more: both services **refuse to start** without it, or if it is not 32 bytes. `start-demo.ps1` creates it if it is missing; `.env.example` shows how to make one yourself.

- `.env` is in `.gitignore`. **Never commit it.** `.env.example` shows the format.
- `start-demo.ps1` creates `.env` with a random key if it is missing.
- Docker Compose reads `.env` automatically. The Java services read the key from the environment and **refuse to start without it**.
- If you change `DISSENT_API_KEY`, restart all three: the `web` container, `securecomm` and `securecomm2`. If you change the AES key, restart both Java services.

### Local test settings (`.env`)

- `APP_DEBUG` is `0` by default. Add `APP_DEBUG=1` to `.env` to show the password-reset link on the Forgot Password page, so you can test without opening Mailpit. Even then, the link is only shown to a browser on this computer, never through the tunnel. `start-demo.ps1 -Share` always uses `0`.
- `APP_URL` (default `http://localhost:8888`) is the address used inside emailed links. `start-demo.ps1 -Share` sets it to the public address. On a public server, set it in `.env` (for example `https://your-site.example`).
- After changing `.env`, run `docker compose up -d` so the `web` container picks it up.

### Email (`.env`)

The website sends these emails: welcome with the email confirmation link (link valid 24 hours; "Resend link" sends a new one), welcome after an invite, password reset (link valid 60 minutes), password changed, account deleted, "We received your message" (Contact form), a notification to the admin when someone uses the Contact form, invites, report status, and the outcome of a verification request. New members cannot submit reports or send message requests until they confirm their email, so **real SMTP settings are needed on a public server** (see `DEPLOY-NOTES.md`).

- By default every email goes to **Mailpit**, a local test inbox: open **http://127.0.0.1:8025** to read them. Nothing leaves your computer.
- To send real email, fill in `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_FROM` and `SMTP_SECURE` (`tls` for port 587, `ssl` for 465) in `.env`, then run `docker compose up -d`.
- **Example, Gmail:** turn on 2-Step Verification, create an app password at https://myaccount.google.com/apppasswords, then set `SMTP_HOST=smtp.gmail.com`, `SMTP_PORT=587`, `SMTP_SECURE=tls`, `SMTP_USER` and `SMTP_FROM` to your Gmail address and `SMTP_PASS` to the app password (never your normal password). A free SMTP service works the same way with the values it gives you.
- `ADMIN_EMAIL` is who gets the Contact form notification. If it is empty, it goes to `admin@dissent.local` while using Mailpit, and is not sent with real SMTP.
- If an email cannot be sent, the visitor still sees the normal message; the reason is written to `docker logs dissent-web`.

---

## How to Run the Project

### Option A: One-click start (recommended)

1. Open **Docker Desktop** and wait until it is running.
2. Start the Fabric test-network if it is not already running (check with `docker ps` for `peer0.org1.example.com`). DiSSENT's network lives in the **Ubuntu** WSL distro (`~/fabric/fabric-samples/test-network`), so start its existing containers **from inside Ubuntu** (Docker Desktop → Settings → Resources → WSL integration → **Ubuntu** must be on):
   ```powershell
   wsl -d Ubuntu -- /usr/bin/docker start orderer.example.com peer0.org1.example.com peer0.org2.example.com
   ```
   Do not use `./network.sh up` for this: it makes new certificates, which then no longer match `securecomm`. The Admin page's System status shows "Blockchain service: Working" when everything answers.
3. Open a terminal in the `DiSSENT-clean` folder and run:
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\start-demo.ps1
   ```
   The script starts the Docker containers and opens `securecomm` and `securecomm2` in their own windows with `DISSENT_API_KEY` and `API_CRYPTO_AES_KEY_BASE64` set. It then waits until everything answers and opens the homepage.
   Add `-Share` to also get a public demo link (see [Sharing a Demo Link](#sharing-a-demo-link)).

### Option B: Step by step

**Step 1: Start the website, MySQL, phpMyAdmin and Mailpit** (from `DiSSENT-clean`)
```powershell
docker compose up -d --build
docker compose ps
```

**Database updates (once per new file in `database/migrations/`)**
If your database was created before a migration was added, run it once. For the Settings page:
```powershell
Get-Content .\database\migrations\2026-11-10_user_settings.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```
For messages with attachments and review (**needed before Messaging works**), and one account per email:
```powershell
Get-Content .\database\migrations\2026-11-25_message_review.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-11-25_unique_email.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```
For the security update (login limits, safer reset links, logging out other devices; **needed before Login works**):
```powershell
Get-Content .\database\migrations\2026-11-25_security.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```
It logs everyone out once and makes old reset links stop working.

For unread message counts and the consent tick box on Register (**needed before Register works**):
```powershell
Get-Content .\database\migrations\2026-11-26_message_read.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-11-26_consent.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-11-26_contacts.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-11-26_ai_checks.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-01_partner_review.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-01_admin_tools.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_independent_journalists.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_publications.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_pdf_cleaning.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_help.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_name_search.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_report_withdrawal.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-11_author_names_shown.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```
Existing messages count as read, and people who already have a conversation become contacts. The partner review migration adds organisations (MiCT, ECHO), invites and report AI checks, and turns the `admin` account into `super_admin`. The admin tools migration lets the audit log record every admin action and gives contact messages a New/Handled status. The independent journalists migration adds email confirmation (existing accounts count as confirmed) and verification requests. The publications migration adds the author's choices "Show my name publicly" and "Publish my PDF" (both off for existing reports) and the approval date. The PDF cleaning migration records which report PDFs had their metadata removed (needs the rebuilt web container with `exiftool` and `qpdf`). The help migration adds daily counts for the help assistant (never the questions). The name search migration adds "Hide me from name search" to the settings. The report withdrawal migration adds the "Withdrawn" date and removal requests. The author names migration shows the author's name by default on new reports and records when an author chose "Hide my name"; existing reports keep their setting (names stay hidden), except reports by super_admin or partner_admin accounts, which show the name. All seventeen migrations are safe to run again. Server steps for each change are in `DEPLOY-NOTES.md`.

**Back up the database first** (do not use `>` in PowerShell, it damages the file). The `database/backups/` folder is not pushed to GitHub.
```powershell
New-Item -ItemType Directory -Force .\database\backups | Out-Null
docker exec dissent-mysql mysqldump -udissent -pdissent_dev --no-tablespaces --single-transaction --result-file=/tmp/dissent_backup.sql dissent_local
docker cp dissent-mysql:/tmp/dissent_backup.sql .\database\backups\
docker exec dissent-mysql rm /tmp/dissent_backup.sql
```
**Restore a backup** (replaces the whole database with the file; example with the backup taken before the partner review migration):
```powershell
Get-Content .\database\backups\dissent_local-2026-12-01-before-partner-review.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```
Tables created after the backup stay. To fully undo the partner review migration, also run: `docker exec dissent-mysql mysql -udissent -pdissent_dev dissent_local -e "DROP TABLE IF EXISTS organisation_invites, report_ai_checks, organisations;"`

**Roles:** `super_admin` (technical: the site, organisations and partner admins), `partner_admin` (reviews reports for their organisation, invites journalists), `journalist` (joined an organisation through an invite), `independent_journalist` (not with MiCT or ECHO, verified by the super admin after "Apply for verification"; reports go to the shared list) and `user` (everyone else). The old role `admin` still works as super admin. Verification requests are decided by the super admin on the Review page; set `PARTNER_ADMINS_VERIFY_JOURNALISTS=1` in `.env` to let partner admins decide them too (then recreate the website container). Reports from journalists go to their organisation's partner admins; reports from everyone else go to a shared list that every partner admin sees. The super admin adds organisations and partner admins on the Organisations page (Admin → Organisations and partner admins).

**Make a user the super admin:** the person registers first, then run this with their email. It works straight away.
```powershell
docker exec dissent-mysql mysql -udissent -pdissent_dev dissent_local -e "UPDATE users SET role='super_admin' WHERE email='person@example.com' AND role='user'; SELECT ROW_COUNT() AS changed;"
```
`changed` must be `1`. To undo it, swap `super_admin` and `user`.

**One-off AI check of reports already waiting for review** (Pending or Verified reports without a check). Back up the database first. It only saves the check result (flagged or not, reasons); it never approves, rejects, publishes, records on the blockchain or sends email, and prints only report numbers and a summary (checked, "Needs extra review", AI did not answer). It stops unless `AI_ENABLED=1` and `AI_SERVICE_URL` is the local `dissent-ai` container, so report text stays on this computer. Safe to run again (reports with a check are skipped):
```powershell
Get-Content .\database\seed\check_pending_reports.php | docker exec -i dissent-web php
```

**Test partner admins (local):** creates `mict-admin@example.com` (MiCT) and `echo-admin@example.com` (ECHO) with a random password nobody knows and emails a "set your password" link to Mailpit (http://127.0.0.1:8025, valid 60 minutes). No password is stored in the code. Run it again for a new link.
```powershell
Get-Content .\database\seed\partner_admins.php | docker exec -i dissent-web php
``` Admins can read messages that are held for review, so choose them carefully. An admin cannot decide about their own messages, so **two admins are needed**.

**Step 2: Start Kafka, Zookeeper and MongoDB**
```powershell
cd ".\Cross-Border-Systems-using-Kafka-Broker-Architecture-and-Hyper-ledger-Fabric-main\securecomm"
docker compose up -d
```
If it says a container name is already in use, see [Troubleshooting](#troubleshooting).

**Step 3: Start SecureComm 1 (port 8081)**
In VS Code, right-click the `securecomm` folder → **Open in Integrated Terminal**, then:
```powershell
$env:DISSENT_API_KEY = (Get-Content ..\..\.env | Where-Object { $_ -like 'DISSENT_API_KEY=*' }) -replace '^DISSENT_API_KEY=',''
$env:API_CRYPTO_AES_KEY_BASE64 = (Get-Content ..\..\.env | Where-Object { $_ -like 'API_CRYPTO_AES_KEY_BASE64=*' }) -replace '^API_CRYPTO_AES_KEY_BASE64=',''
.\mvnw spring-boot:run
```
Wait for: `Started ...Application in X seconds`

**Step 4: Start SecureComm 2 (port 8082)**
Right-click `securecomm2` → **Open in Integrated Terminal**, then run the same three lines.

The first two lines load the keys into that terminal only, without printing them. Run them in every new terminal before `mvnw`.

**Step 5: Open the website**
```
http://localhost:8888/Pages/home.php
```

After editing a PHP or CSS file: save (**Ctrl + S**) and refresh the browser (**F5**, or **Ctrl + F5** if the page still looks old). `docs/` is mounted into the container, so no restart is needed. After changing `docker/web/Dockerfile`, run `docker compose up -d --build`.

**Stopping**
```powershell
docker compose down        # website, MySQL, phpMyAdmin, Mailpit (database is kept; test emails are not)
```
Close the two Spring Boot windows (or press **Ctrl + C** in them). Do **not** add `-v` to `docker compose down` unless you want to wipe the database.
To also stop Kafka, MongoDB and the Fabric network (the containers are kept, so the next start reuses the same certificates):
```powershell
docker stop kafka zookeeper mongo
wsl -d Ubuntu -- /usr/bin/docker stop peer0.org1.example.com peer0.org2.example.com orderer.example.com
```

---

## Addresses and Ports

The website, MySQL, phpMyAdmin, Mailpit, the AI service, Kafka, ZooKeeper and DiSSENT's MongoDB are bound to `127.0.0.1`, so they can only be reached from this computer.

| Address | What it is |
|---|---|
| http://localhost:8888/Pages/home.php | **DiSSENT website** (Docker: `dissent-web`) |
| http://localhost:8888/Pages/login.php | Login page |
| http://127.0.0.1:8089 | phpMyAdmin |
| http://127.0.0.1:8025 | Mailpit test inbox (all emails the website sends locally) |
| 127.0.0.1:1025 | Mailpit SMTP (used by the website) |
| 127.0.0.1:3307 | MySQL (Docker: `dissent-mysql`, database `dissent_local`) |
| http://127.0.0.1:8090/health | AI compliance service (Docker: `dissent-ai`); the website calls it inside Docker at `http://ai:8000`. Used only when `AI_ENABLED=1` (see `ai/README.md`) |
| http://localhost:8081 | SecureComm 1 API (a 401 "Missing or invalid X-API-Key header" means it is running) |
| http://localhost:8082 | SecureComm 2 API (same 401 check) |
| 127.0.0.1:9092 | Kafka (no password, so it is kept to this computer) |
| 127.0.0.1:2181 | ZooKeeper (used by Kafka) |
| 127.0.0.1:27018 | MongoDB (Docker: `mongo`, DiSSENT's own; databases `securecomm` and `securecomm2`) |
| localhost:7050 / 7051 / 9051 | Fabric orderer / peer0.org1 / peer0.org2 |

Inside Docker the website lives at `/var/www/html` (= `docs/`). Report documents and message files live at `/var/www/private` (= `private/`), outside the web root. They are only sent by PHP pages that check who is asking.

---

## Sharing a Demo Link

A Cloudflare quick tunnel gives a temporary public `https://....trycloudflare.com` link to the website on your laptop.

1. Install it once: `winget install --id Cloudflare.cloudflared`
2. Start everything with the tunnel:
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\start-demo.ps1 -Share
   ```
   It starts the tunnel, restarts the website with `APP_DEBUG=0` and `APP_URL` set to the public address (so links in emails work), checks that `APP_DEBUG` really is `0`, and prints the link to share.
3. When you finish, stop the tunnel with the `Stop-Process -Id ...` line the script printed, then run `.\start-demo.ps1` again without `-Share` to go back to local settings.

- The link only works while the laptop is on, awake and online. Each new tunnel gets a new link.
- Reset links are never shown on screen through the tunnel, even if `APP_DEBUG=1` is in `.env`.
- Visitors reach the website only, not phpMyAdmin, MySQL or Mailpit. Emails still go to Mailpit unless real SMTP is set, so visitors do not receive them.
- Visitors only see the people they connect with in Messaging (by exact email address). Ask visitors to use test details only.

---

## Custom Domain dissent.ie (planned)

The domain **dissent.ie** has been bought. The Cloudflare setup is waiting for the nameserver change, so the domain does not open the website yet. Until then, use the demo link above.

Still to do: finish the nameserver change, connect the domain to a permanent tunnel or host, set `APP_URL=https://dissent.ie` in `.env` (keep `APP_DEBUG=0`), and add real SMTP settings.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `DISSENT_API_KEY is not set` when starting Java | Run the `$env:DISSENT_API_KEY = ...` line (Option B, Step 3) in that terminal first, or use `start-demo.ps1` |
| `Could not resolve placeholder 'API_CRYPTO_AES_KEY_BASE64'` or `must be 32 bytes` when starting Java | Load the key first (Option B, Step 3) or use `start-demo.ps1`. To make a new key, see `.env.example`. Both services need the same value |
| "Login is temporarily unavailable" after updating | Run `database/migrations/2026-11-25_security.sql` (Option B) |
| "Registration could not be completed" after updating | Run `database/migrations/2026-11-26_consent.sql` (Option B) |
| No unread numbers in Messaging | Run `database/migrations/2026-11-26_message_read.sql` (Option B) |
| Messaging shows an error or no contacts after updating | Run `database/migrations/2026-11-26_contacts.sql` (Option B). Contacts are only people you are connected with; use "New message" to add someone |
| "Too many login attempts. Please wait 15 minutes" | 5 wrong passwords for one email from one place in 15 minutes, or 100 failed logins from one IP address for any emails (so a class on one Wi-Fi is not blocked). Wait 15 minutes. Locally you can unlock at once with `docker exec dissent-mysql mysql -udissent -pdissent_dev dissent_local -e "DELETE FROM auth_attempts"` |
| Logged out with "your password was changed or your account was removed" | Expected after the password was changed or reset on another device. Log in again |
| `Set DISSENT_API_KEY in .env` from `docker compose` | `.env` is missing or empty. Copy `.env.example` to `.env` and set a long random value, or run `start-demo.ps1` |
| Messages show status "unknown" / reports stay "Unconfirmed" | The key differs between PHP and Java, or a Java service is not running. Restart all three after changing `.env` |
| `404 Not Found` on `/docs/...` | The website root is now `docs/` itself. Remove `/docs` from the URL: `http://localhost:8888/Pages/home.php` |
| Website not reachable from phone / another PC | Expected. Ports are bound to `127.0.0.1` for security. To show it to others, see [Sharing a Demo Link](#sharing-a-demo-link) |
| `Cannot start maven from wrapper` | `.mvn\wrapper\maven-wrapper.properties` is missing in that service folder |
| `container name "/kafka"` (or `"/zookeeper"`) `is already in use` | The container already exists but is stopped. Run `docker start zookeeper`, then `docker start kafka`. `start-demo.ps1` now does this by itself |
| `port is already allocated` for 27018 | Something else is using 27018. Find it with `docker ps`. DiSSENT uses only its own `mongo` container on 27018, never the `mongodb` container on 27017 |
| Report approval fails / Fabric errors in the Java window | The Fabric test-network is not running. Start it, then restart both Java services |
| `orderer.example.com` or `peer0...` stop at once; the log says `Config File "core" Not Found` | They were started from Windows while Docker Desktop's WSL integration for Ubuntu was off, so their folders in Ubuntu were empty. Turn on Settings → Resources → WSL integration → Ubuntu, quit Docker Desktop completely, run `wsl --shutdown`, start Docker Desktop, then start them from Ubuntu (Option A, step 2) |
| Settings page says language/notification settings are "not available yet" | The `user_settings` table is missing. Run the database update in Option B (`database/migrations/2026-11-10_user_settings.sql`) |
| Messages cannot be loaded or sent, or Admin says to run a migration | Run `database/migrations/2026-11-25_message_review.sql` (Option B) |
| Images cannot be attached to messages | The web container is old (it needs `gd` and `exif`). Run `docker compose up -d --build` |
| A message stays "Waiting for review" | An admin who is not part of the conversation must approve it on the Admin page |
| PHP errors not shown on the page | Expected (`display_errors = Off`). See them with `docker logs dissent-web` |
| `403 Forbidden` for a file in `backend/` or `includes/`, or a `.sql`, `.bak`, `.json` or `.env` file | Expected. These files are never served by the web server |
| Upload rejected | Report documents must be one PDF of up to 5 MB. PHP itself refuses any file over 6 MB (`upload_max_filesize`) |
| Welcome or password reset email never arrives (local) | Open the Mailpit inbox at http://127.0.0.1:8025. If it is empty, check `docker compose ps` shows `dissent-mailpit` running and look for "email could not be sent" in `docker logs dissent-web`. With `APP_DEBUG=1` in `.env`, the Forgot Password page also shows the link (only in a browser on this computer) |
| "PHPMailer is not installed" in the logs | The web container is old. Rebuild it with `docker compose up -d --build` |
| "Your password needs …" when registering or changing a password | Passwords need at least 8 characters, an uppercase letter, a lowercase letter, a number and a special character. The checklist under the box ticks off each rule |
| Page or menu looks old after an update | Hard refresh with **Ctrl + F5** so the browser loads the new CSS |
| `Failed to connect to localhost:4317` | Should no longer appear: OpenTelemetry is disabled at startup. If it does, you are running an old build. Restart with `.\mvnw spring-boot:run` |
| Path errors after unzipping | Windows path limit (260 characters). Keep the project in a short folder path |

---

## Page Progress

✅ Done · 🔄 In progress · ⏳ To do

Every page uses the shared header, so all pages are **responsive** and have the **hamburger menu** on screens up to 1024px wide. Checked on 25/11/2026 in Chrome at 360, 390, 768, 820, 1024, 1280, 1440 and 1600px as visitor, member and admin, and again on 26/11/2026 after the security update and the workshop changes, at 320, 390, 820 and 1440px (no scripts blocked by the Content-Security-Policy and no JavaScript errors). The notes below list what is special about each page.

| Page | Status | Notes |
|---|---|---|
| Header and menu (`includes/header.php`) | ✅ | Hamburger sidebar up to 1024px, two-row menu 1025–1599px, one row from 1600px (also for the super admin with a long name: from 1600px the name under the picture is cut at 84px, 11/12/2026). Visitors only see Home, About, Media Centre, Publications, Verification, Help and Contact; members also see Messaging (with a red unread number), Reports and Dashboard; admins also see Admin. "Create account" when logged out. Language list says "Translations coming soon"; English is current and the other languages are shown by name only, greyed out (only English works). It closes when tapping anywhere, also on iPhone. Logged in: a round 36px profile picture (or the first letter) with the name underneath (12px, one line, "…" if long) as one button to My Profile; the header keeps its height. In the phone sidebar the picture and name are side by side. "Skip to main content" link for keyboard users. Footer: About, Contact, Media Centre, FAQ, User guide, Terms of use, Privacy notice |
| Home (`home.php`) | ✅ | Title "Cross-border Exile Journalist Collaboration Platform". What DiSSENT is, who it is for, and "Get started in 3 steps" with "Open →" link cards. Two simple SVG illustrations drawn for DiSSENT (no photos). "Create an account" when logged out, "Go to Dashboard" when logged in, and "Read publications" for everyone (hero and bottom) |
| About (`about.php`) | ✅ | Purpose, "What You Can Do" cards (Messaging, Report Submission, Report Management, Media Centre Collaboration), "How DiSSENT works" (3 diagrams: message data flow, report review with blockchain recording as its own step after publication, message review; each an accessible SVG with the same steps as a list), the review criteria administrators use, and "Why blockchain?". The labels sit in their own boxes halfway down and beside the arrows, at least 12px from the boxes above and below: "Approve" green, "Reject" red, "Yes"/"No" navy |
| Contact (`contact_us.php`) | ✅ | Responsive. The form saves messages to the `contact_messages` table; admins read them on the Admin page ("Contact messages"). The sender gets an automatic reply (at most one per 10 minutes) and `ADMIN_EMAIL` gets a notification. A full sentence explains how to reach the team |
| Register (`register.php`) | ✅ | Password rules (checked in PHP + live checklist), "Passwords match" message, eye icon. Professional category list; "Other" shows a box to type your own (max 100 characters). Required tick box for the Terms of use and Privacy notice; the time is saved in `users.consent_at`. "Three ways to join" box (member, MiCT/ECHO invite, independent journalist). Anti-robot checks on DiSSENT's own server: a hidden honeypot field, a small sum ("Quick check: what is 4 + 7?") with at least 3 seconds between showing and sending the form, and at most 20 registrations an hour per IP address (raised from 5 on 10/12/2026, because workshops and NGO offices often share one connection; invite links are not limited). Sends a "Welcome: please confirm your email" email with a confirmation link (24 hours, single use, only a hash stored); invite registrations are confirmed straight away and get the "Welcome to DiSSENT" email. After sending the form it always goes to Login with the same message ("…your account is ready and we sent a confirmation link…"), so nobody can find out who is registered. If the email already has an account, nothing changes and the owner gets a "someone tried to register" email (at most one per hour) |
| Login (`login.php`) | ✅ | Same design as Register, eye icon, "You have been logged out" message. Opening a members' page while logged out shows "Please log in to view that page." and goes back to that page after logging in (only DiSSENT pages from a fixed list). After 5 wrong passwords for one email from one place in 15 minutes it is blocked for 15 minutes (same message for every email); 100 per IP for all emails. Logs you out if your password changed on another device or the account was deleted |
| Forgot Password (`forgot_password.php`) | ✅ | Emails a reset link straight away (locally to Mailpit); it works for 60 minutes. Shows the same message for every email, and asks people to check their spam folder. Only the newest link works. At most 5 requests per email and place in 15 minutes. The link is also shown on screen when `APP_DEBUG=1`, only in a browser on this computer. Real email needs SMTP settings in `.env` |
| Reset Password (`reset_password.php`) | ✅ | Same password rules, checklist and eye icon as Register. Links expire after 60 minutes. Sends a "password was changed" email. Links are stored only as SHA-256 hashes. A reset logs the account out on every device |
| Verification (`verification.php`) | ✅ | Withdrawn reports stay findable with "Withdrawn – withdrawn at the author's request" and their blockchain record (no report text); "(withdrawn)" in the recorded list. Responsive. Search by report ID or title (not the journalist's name). "Reports recorded on the blockchain" (number and list, with a plain-English intro) and "Waiting to be recorded on the blockchain" (shown only when published reports have no record yet). "Total reports" and "Pending review" moved to the Dashboard. The live service record and Chain Integrity need `securecomm` (8081) and Fabric, otherwise it shows "Unavailable". Author names follow "Show my name publicly" (otherwise "DiSSENT contributor") |
| Dashboard (`dashboard.php`) | ✅ | "Across DiSSENT" (reports submitted, published reports, pending review, members, members from media organisations) and "Your activity" (your reports with what each status means, messages and unread messages, your account in plain words). A "Getting started" box while you have no reports or messages. Quick Actions include My Profile, Settings and User guide "My reports" lists the latest 5 reports with the same status words and the rejection reason, and links to all reports. |
| Profile (`profile.php`) | ✅ | Edit name, professional category (same list and "Other" box as Register; older values show as Other with the text filled in) and picture. Pictures (JPG, PNG or GIF, max 3 MB, as before) are saved again without hidden data such as the GPS location, camera and date of a phone photo, and turned upright (`backend/image_clean.php`, shared with message images). The email address is read-only. Passwords are changed in Settings only (link) |
| Messaging (`messaging.php`) | ✅ | **Find people (10/12/2026):** "New message" has one box "Name or email". A name (at least 3 letters) shows up to 10 members with name and organisation only (never the email address); not shown: deleted accounts, unconfirmed accounts, members with "Hide me from name search", and anyone who blocked you. "Send request" next to a person (checked again on the server, same request limits); they must accept first. Existing contacts show "Open chat", waiting requests "Request sent". 20 searches a minute per account; searches are POST, so names never appear in an address or the server log. A full email address works as before (always the same answer). Heading is now "Messaging" with the note that messages are not end-to-end encrypted. Responsive. Only your contacts are listed (accepted message requests and earlier conversations); there is no list of all members. "New message" sends a request by exact email address with an optional first message (always the same reply; 20 a day, 5 a week to one address); anything that is not a full email address, such as a name, is refused with a message next to the box, in the browser and on the server. "Search your contacts" filters the list by name. "Message requests" shows name, category and first message with Accept, Decline and Block; the sender is never told about a decline or block. Contacts with the newest conversation first, their professional category, and a red number for unread messages and requests (also on "Messaging" in the menu, updated live). On phones the list and the chat are separate screens with an "All contacts" button and a smaller banner. The chat header shows the person's initial. One JPG, PNG, WebP or PDF per message (max 5 MB; location data removed from images, not from PDFs). Messages with files or personal details wait for an admin. Badges: "Secure transfer: pending", "Secure transfer: verified ✓", "Secure transfer: failed", "Secure transfer: not used (service offline)". Checked on 26/11/2026 that a message reaches "Secure transfer: verified ✓" with both Java services, Kafka, MongoDB and Fabric running and the new AES key. Message text is stored unencrypted in MySQL, and files unencrypted on disk |
| Publications (`publications.php`, `publications.php?id=…`) | ✅ | Public, in the menu after Media Centre and in the footer. **Two columns wider than 900px (11/12/2026):** left (about 35%) search, organisation filter and the list of approved reports like a news list, newest first, 10 per page (title, byline, organisation, approval date DD/MM/YYYY HH:MM UTC and a two-line summary; the selected one highlighted); right (about 65%) the selected report as a news article: category, big title, byline with the author's name (shown by default; "DiSSENT contributor" if they ticked "Hide my name"), date, organisation, location, the first paragraph larger as a lead, then the text in comfortable lines; below it a small "Supporting document" box (if the author published the PDF): "Report document (PDF)", its size, "Read the PDF" (opens the viewer on the page, closed by default; without JavaScript in a new tab) and "Download PDF" (served by `publication_file.php`: approved reports only, neutral file name, only PDFs whose metadata was removed); the source the author gave (plain text), and at the end one small grey line "✓ Fingerprint recorded on the blockchain · Check the record" when it is recorded. The newest report shows when the page opens. Clicking a report shows it on the right without leaving the page (`assets/JavaScript/publications.js`); the address becomes `publications.php?id=N` (keeps the search), so it works without JavaScript, can be shared and Back works. Phones and tablets: the list first; a report opens full width with "← Back to the list". Withdrawn: "This report was withdrawn" (410); pending, rejected or missing: "Publication not found" (404). Only "Check the record", "Read the PDF" (without JavaScript) and "Download PDF" leave the page. Checked logged out: every listed report and every published PDF opens |
| Publication (`publication.php?id=…`) | ✅ | Old address: redirects (301) to `publications.php?id=…`, so old links and emails keep working |
| Media Centre (`media_center.php`) | ✅ | Search (wide enough for its hint) → publications (preview of about 200 characters; the title, the card and "Read report" open it on Publications) → 3 recent updates → "How it works". The hero has two media partner buttons with the caption "Our media partners": MiCT (opens https://www.mict-international.org/ in a new tab) and ECHO (shown but not a link, "Website coming soon", until its URL is added to `partner_list()` in `docs/backend/content.php`). The old "Media organisations" cards at the bottom and the hero's "Browse publications" / "Submit a report" buttons were removed ("Submit a report" stays in the menu as Reports and on the Dashboard). The repeated "Platform features" cards were removed. Bylines follow "Show my name publicly" (otherwise "DiSSENT contributor"), and a hidden name is never matched by search |
| Reports (`reports.php`) | ✅ | **Delete and withdraw (11/12/2026):** "Delete…" with an "Are you sure?" step on your own Pending or Rejected reports (report, PDF file and automatic check deleted; logged; checked on the server). Published reports: "Request removal…" with a reason; status "Withdrawn" once a reviewer withdraws it. **Duplicate warning:** the same title, or at least 90% the same text, from you in the last 24 hours shows "This looks like a report you already sent" with "Send anyway" and "Cancel". Responsive. Category list (Human rights; Politics and government; Conflict and security; Migration and refugees; Press freedom; Corruption; Environment; Health; Economy and labour; Other with a box). Optional PDF (max 5 MB, stored outside the web root) with exact errors: not a PDF, empty, over 5 MB, name over 150 characters, upload interrupted, over the server limit. "My reports" shows each status with what it means. Editing or withdrawing a report is in Future Work Since 02/12/2026 every new report gets the automatic check (AI service when `AI_ENABLED=1`, otherwise the rules; not the PDF). "My reports" shows "Pending review", "Needs extra review" (no reasons), "Published" or "Rejected" with the reason. Since 11/12/2026 the form asks "Hide my name (show 'DiSSENT contributor' instead)" (default off, so the name is shown; one line says journalists at risk can tick it) and "Publish my PDF with the report" (default on; the PDF's metadata is removed automatically, see `backend/pdf_clean.php`); "My reports" lets the author change both for each report, and approved reports link to their published page. Dates as DD/MM/YYYY HH:MM UTC |
| Help (`help.php`, was `faq.php`) | ✅ | Public, "Help" in the menu and footer (`faq.php` redirects here). **Help assistant** "How can I help you?" at the top, and a "Need help?" button (bottom-left) on every page (since 11/12/2026 it steps aside on any screen while it would cover a link or button, so it never blocks a click) that opens the same box: ask in your own words, get the 1–3 best answers with links to `help.php#<answer>`, or "Sorry, I couldn't find an answer. Please use the contact form". Answers come from `dissent-ai` (`POST /help`, a separate Chroma collection "help" built only from these answers, exported to `docs/backend/help/help_answers.json`) when `AI_ENABLED=1`; if the AI is off, unreachable or out of date, a keyword search over the same answers is used. The question text is never stored or logged (only daily counts in `help_stats`, shown on the Admin page); 20 questions a minute per visitor; works without JavaScript (POST). Below: 48 questions in 8 groups (new: "Staying safe" with accurate wording on encryption, finding people, contacting the team), accordion, search box, "Back to top". Answers come from `faq_items()` in `backend/content.php` |
| Settings (`settings.php`) | ✅ | Logged-in only. New section "Finding you in Messaging": "Hide me from name search" (default off), "For people who want to be found only by their exact email address." Change password (logs out your other devices), language and notification preferences (saved in `user_settings`), delete my account (keeps the text of other people's conversations, deletes your message files). Sends "password was changed" and "account deleted" emails. The preferences are saved but not used yet (see Future Work) |
| Admin (`admin.php`) | 🔄 | **Super admin only** ("Site Administration", smaller hero; checked on the server with `require_role()`). Section buttons in page order. **System status**: website, database, AI service, email and blockchain service, checked live with short timeouts (remembered for 60 seconds, "Check again" for a new check, confirmed with "Checked just now"; no PHP log noise). **Summary**: reports waiting per organisation and in the shared queue, held messages, reports waiting for the blockchain, new contact messages, link to Organisations. Messages waiting for review. "Waiting to be recorded on the blockchain" with "Record on blockchain now" (`record_blockchain.php`), switched off with the reason while the blockchain service is not working. **Audit log**: report decisions, blockchain attempts and the super admin's actions (organisation added, partner admin added/removed, contact message handled/new/deleted) with who and when; repeated identical entries grouped ("5 times in a row, last at …"); filters by organisation, action and dates; **Export CSV** (`admin_audit_export.php`, safe against spreadsheet formulas). **Contact messages**: New/Handled, "Mark as handled"/"Mark as new", delete with a confirmation step (`admin_contact.php`), all logged. All times as `DD/MM/YYYY HH:MM UTC`. The super admin does **not** review reports. Others see a styled "You don't have permission" page |
| Review (`review.php`) | 🔄 | **Partner admins and the super admin.** **Removal requests** (11/12/2026): partner admins see those for their organisation's reports, the super admin those from the shared queue; "Withdraw report" (off Publications, the Media Centre and search; blockchain record stays) or "Keep published" (reason required); logged and emailed. "Reject: duplicate" fills in a standard reason. The super admin only sees **Verification requests** (independent journalists: pen name, outlets, links opened in a new tab, referee, note, account name and email; Approve or Decline with a reason the applicant sees; logged in admin_actions; applicant emailed; details deleted 30 days after the decision; "Recent verification decisions"). Partner admins see that section only when `PARTNER_ADMINS_VERIFY_JOURNALISTS=1`. Partner admins: their organisation's reports and the shared queue (members who are not in an organisation), waiting reports first. "Approve and publish" (publishes, then records the fingerprint on the blockchain) or "Reject report" (reason required, shown to the journalist). Every decision is logged in admin_actions with the reason and the reviewer's organisation. Partner admins cannot decide their own reports or reports of another organisation (checked on the server). Section buttons; **Journalists and invites**: invite a journalist by email (single-use link, 7 days, only a hash of the token stored, at most 30 a day), the list of invites (Waiting, Joined, Withdrawn, Expired) with Withdraw, and the organisation's journalists. **Automatic check**: flagged waiting reports come first with a "Needs extra review" badge and the check's suggestion, reasons, cited passages and steps (a suggestion only; never for the journalist). After a decision, whether the reviewer agreed with the check is saved, and the journalist gets a status email (if "Report updates" is on) |
| Organisations (`organisations.php`) | ✅ | **Super admin only.** List of organisations with their partner admins and number of journalists; add an organisation; add a partner admin (new account gets a "choose your password" email; an existing member keeps their password); remove a partner admin (back to an ordinary member) |
| Invite (`invite.php`) | ✅ | The link in an invite email. Logged out: "Create my account and join" (`register.php?invite=…`, the email address is fixed to the invited one, the account becomes a journalist of the organisation in the same step) or log in and open the link again. Logged in with the invited email: "Join <organisation>". Another account, an admin account, a used, withdrawn or expired link: a clear message. Every step checks the token again |
| Confirm email (`confirm_email.php`) | ✅ | The link in the confirmation email: "Email address confirmed" (works once, 24 hours). Old, replaced or expired links: a clear message; "already confirmed" for the logged-in owner. Also handles "Resend link" (logged in; at most 3 an hour; goes back to the page it was pressed on). Until confirmed, Reports, Messaging ("New message"), the Dashboard and "Apply for verification" show a "Please confirm your email address" box with "Resend link", and the server refuses reports and message requests |
| Apply for verification (`apply_verification.php`) | ✅ | Members (`user`) with a confirmed email. Display name or pen name, outlets, 1–3 links to published work, optional referee (name + contact), short note, and the line "A pen name is fine. Nothing you write here is shown publicly, and these details are deleted 30 days after the decision." One waiting request at a time, at most 3 in 30 days. Shows "waiting", the decline reason (with the form to apply again) or "You are a verified independent journalist". Approved members get the badge "Verified independent journalist" on Profile, Dashboard and in Messaging (contacts, requests, chat header) and "Independent" on their published reports in the Media Centre. Linked from the Dashboard |
| User guide (`user_guide.php`) | ✅ | Public. Numbered steps for 10 topics (new: "Become a verified independent journalist"). Linked from the footer, the FAQ and the Dashboard (not the top menu) |
| Terms of use (`terms.php`) and Privacy notice (`privacy.php`) | ✅ | Public. Only statements that are true today, taken from the code; questions go to the DiSSENT team through the Contact page. Facts still missing are left out and listed in Future Work ("Facts to add to the Privacy notice and Terms before launch") |
| Page not found (`not_found.php`) | ✅ | Styled 404 for every missing address (Apache `ErrorDocument`), with Home and Dashboard buttons |

> Update this table as pages are completed.

---

## Progress Log

Newest first.

| Date | Update |
|---|---|
| 11/12/2026 | Publications reads like a news site, and author names are shown by default. Database backed up (`database/backups/dissent_local-2026-12-11-before-author-names.sql`, checked before the migration), then migration `2026-12-11_author_names_shown.sql`: `show_author_name` defaults to 1 for new reports, new `author_name_choice_at` (when the author chose). Existing reports were sent under the old rule (name hidden), so their names are not made public without the author's agreement: only reports by super_admin or partner_admin accounts show the name. Locally the 15 existing reports were first set to show the name and then put back to hidden (backup `dissent_local-2026-12-11-before-author-names-fix.sql`); none was by an admin account. The report form and "My reports" ask "Hide my name (show 'DiSSENT contributor' instead)" (default off). Publications: news-style article (big title, byline, lead paragraph), a small "Supporting document" box with "Read the PDF" (viewer closed by default) and "Download PDF" instead of the large embedded PDF, and a two-line summary in the list. "Need help?" now steps aside on every screen size while it would cover a link or button (at the bottom of the list it could catch a click meant for a report). Help, User guide and Privacy notice updated. Fixed: at exactly 1600px a super admin with a long name had the menu on two rows. All test suites rerun one at a time; test reports and files removed |
| 11/12/2026 | Report links and a new Publications layout (no database change). One rule for report links: every report title or "Read report" (Publications, Media Centre, latest updates, Verification, My reports, Dashboard, Review, the "published" email) opens the report on Publications; only "Check the blockchain record" / "Check the record" goes to Verification; My reports and the Dashboard open pending or rejected reports in the author's own details (`reports.php?review=N`), and so does the "not published" email. Publications now has two columns on screens wider than 900px (list left, the selected report right, opened without leaving the page, address `publications.php?id=N`); on phones and tablets the list first and the report full width with "Back to the list". The big green "Verified on the blockchain" box became one small grey line at the end of the report. `publication.php?id=N` redirects to `publications.php?id=N`. Tested in a real browser at 390, 820 and 1440px, logged out and in; test reports removed by the tests |
| 11/12/2026 | Addition A, deleting and withdrawing reports: database backed up (`database/backups/dissent_local-2026-12-10-before-report-withdrawal.sql`, checked before the migration), then migration `2026-12-10_report_withdrawal.sql` (`reports.withdrawn_at`, `report_removal_requests`, new status "Withdrawn"). Authors delete their own Pending/Rejected reports (with PDF and automatic check; logged). Published reports: "Request removal" with a reason; a partner admin (or the super admin for the shared queue) withdraws them or keeps them published with a reason; withdrawn reports disappear from Publications, the Media Centre and search, their page says "This report was withdrawn", Verification shows "withdrawn" and the blockchain record stays; logged and emailed. Duplicate warning (same title or 90% the same text within 24 hours: "Send anyway" / "Cancel") and "Reject: duplicate" on the Review page. Also: on phones "Need help?" is a small round "?" (44px) that stays out of the way like "Back to top"; both buttons check a 5×5 grid under themselves. Help, User guide, Privacy notice updated |
| 10/12/2026 | Plan phase 3, find people by name or email: migration `2026-12-10_name_search.sql` (`user_settings.hide_from_name_search`, default off). The backup was taken just after this migration by mistake (`dissent_local-2026-12-10-name-search-column-added.sql`); the migration only adds an empty setting column. Messaging "New message": one box "Name or email"; a name (3+ letters) lists up to 10 members (name and organisation, never the email; not hidden, deleted, unconfirmed or blocking members); "Send request" (checked again on the server); 20 searches a minute. Settings: "Hide me from name search". Help, User guide and Privacy notice updated; Messaging heading no longer says "Secure" |
| 10/12/2026 | Plan phase 5, "Back to top": the big white pill with text is now a small round button (44px) with only an up arrow (`aria-label="Back to top"`), on every page, bottom-right (bottom-left in right-to-left languages, like "Need help?" on the other side). It appears after about one screen of scrolling, scrolls smoothly to the top and focuses the page heading, as before. It never covers text, links, the footer links or "Need help?": where it would cover something it stays hidden and only shows for a moment when you scroll up; at the end of a page it sits in the extra space under the footer. Tested in Chrome at 390 and 1440px on six pages, logged out and in (98 checks). No database change |
| 10/12/2026 | Plan phase 2, Help page and help assistant: database backed up (`database/backups/dissent_local-2026-12-10-before-help.sql`), then migration `2026-12-10_help.sql` (`help_stats`: daily counts only). The FAQ became `help.php` ("Help" in the menu and footer, `faq.php` redirects) with the help assistant at the top and a "Need help?" button on every page. `dissent-ai` got `POST /help` with a separate in-memory Chroma collection "help" built only from the Help answers (rebuilt and recreated; `docs/backend/help` mounted read-only); keyword search when the AI is off or unreachable; no question text stored or logged; 20 questions a minute per visitor; counts on the Admin page. Help answers corrected and extended: "Staying safe" (messages are not end-to-end encrypted; AES encrypts and ECDSA signs only the copy sent between DiSSENT's two services), finding people, contacting the team; no name search on Verification. Before that, Phase 1 was finished: PDF metadata removal (exiftool + qpdf) and the Publications click fix |
| 10/12/2026 | Plan phase 1, Publications: database backed up (`database/backups/dissent_local-2026-12-10-before-publications.sql`), then migration `2026-12-10_publications.sql` (`show_author_name`, `pdf_public`, `approved_at`). New public pages `publications.php` (approved reports, 10 per page, search, organisation filter) and `publication.php` (article with embedded PDF and "Download PDF" through `publication_file.php`, "Verified on the blockchain"; anything not approved is "not found"). "Publications" in the menu and footer, header search goes there, "Read publications" on Home. Report form and "My reports": "Show my name publicly" (default off; byline "DiSSENT contributor") and "Publish my PDF" (default on for new reports, off for older ones, which were sent under the promise that PDFs stay private). Media Centre and Verification follow the byline choice, and hidden names are not searchable. Registration limit raised to 20 an hour per IP. Menu spacing tightened so the super admin's 12 menu items fit on one line at 1025px and 1600px. FAQ, User guide and Privacy notice updated. **PDF metadata removal**: `exiftool` and `qpdf` added to the web container (rebuilt); every uploaded PDF is cleaned with `exiftool -all:all=` and rewritten with `qpdf` so the old metadata cannot be recovered, then checked; older PDFs are cleaned when the author chooses to publish them or the report is approved; a PDF that cannot be cleaned is kept for the reviewers but never published, and the author sees a message (migration `2026-12-10_pdf_cleaning.sql`, backup `dissent_local-2026-12-10-before-pdf-cleaning.sql`). Fixed: on the Publications page the whole card now opens the report, and on the article only the words "Verified on the blockchain" are a link (the whole green bar was a link, so clicks near the title opened Verification) |
| 10/12/2026 | Phase 7, independent journalists: database backed up (`database/backups/dissent_local-2026-12-10-before-independent-journalists.sql`), then migration `2026-12-10_independent_journalists.sql` (email confirmation, verification requests; all 43 existing accounts count as confirmed). **Email confirmation**: new members get a link (24 hours, single use, only a hash stored); until they confirm they can log in but not submit reports or send message requests ("Resend link", 3 an hour). **Register**: "Three ways to join", hidden honeypot field, a small sum with a 3-second minimum, 5 registrations an hour per IP (no Google reCAPTCHA or other outside service). **Apply for verification** page for members, decided by the super admin on the Review page (partner admins too if `PARTNER_ADMINS_VERIFY_JOURNALISTS=1`); approved members become `independent_journalist` with a "Verified independent journalist" badge (Profile, Dashboard, Messaging) and "Independent" on their published reports; decisions in the audit log, outcome emailed, details deleted 30 days after the decision. Independent journalists can still accept a MiCT or ECHO invite. FAQ (new "Independent journalists" group), User guide, Privacy notice and new `DEPLOY-NOTES.md` updated. Tested: new phase 7 test 93/93 and the regression suites (older tests updated for the quick check and the super admin's new Review link) |
| 03/12/2026 | One-off AI check of the reports waiting for review (`database/seed/check_pending_reports.php`): now stops unless `AI_ENABLED=1` and the AI service is the local `dissent-ai` container, and prints a summary (checked, flagged, AI did not answer). Run on 03/12/2026 after a backup (`database/backups/dissent_local-2026-12-03-before-report-ai-check.sql`): 0 checked, 12 skipped, because all 12 waiting reports were already checked on 02/12/2026 (0 flagged by the mock model). 75 leftover AI results of deleted test messages were removed. |
| 02/12/2026 | Partner review workflow, step 5: every new report gets the automatic check (`backend/report_check.php`, same check as messages: AI service when `AI_ENABLED=1`, otherwise the rules; title, description, location and evidence link, not the PDF), saved in `report_ai_checks`. It never decides; if it does not work, the report is flagged (fail-safe). Review page: flagged reports first with a "Needs extra review" badge and the check's reasons, citations and steps; agreement with the reviewer's decision is saved. The journalist sees "Pending review", "Needs extra review" (no reasons), "Published" or "Rejected" with the reason on My reports and the Dashboard, and gets an email when a report is published or rejected (Settings, "Report updates"). One-off `database/seed/check_pending_reports.php` checked the 12 reports already waiting (0 flagged by the mock model). FAQ, User guide and Privacy notice updated. |
| 01/12/2026 | Partner review workflow, step 4 (invites): partner admins invite journalists by email on the Review page ("Journalists and invites": single-use link valid 7 days, only a hash of the token stored, at most 30 invites a day, Withdraw, list of journalists). The link (`invite.php`) lets a new journalist register with the invited email (`register.php?invite=…`) or an existing member join after logging in; they become a journalist of that organisation and their reports go to its review list. Invites sent, withdrawn and accepted are in the audit log. New `backend/invites.php` and invite email in `mailer.php`. `AI_ENABLED=1` set in the local `.env` (the System status shows "AI service: Working"). FAQ and Privacy notice updated. |
| 01/12/2026 | Super admin page: System status box (website, database, AI service, email, blockchain service, live with short timeouts; "Record on blockchain now" is switched off with the reason while the blockchain does not work), summary numbers, audit log for every admin action (also organisations, partner admins and contact messages) with grouping of repeated entries, filters and Export CSV, contact messages New/Handled with "Mark as handled" and delete (confirmation step), one date format `DD/MM/YYYY HH:MM UTC` on the admin pages, section buttons in page order and a smaller hero on Admin, Organisations and Review. Migration `2026-12-01_admin_tools.sql` (database backed up first to `database/backups/dissent_local-2026-12-01-before-admin-tools.sql`). Fabric started again from Ubuntu and report #1 "Border Crossing Incident" recorded on the blockchain with "Record on blockchain now". Privacy notice: the super admin can delete Contact form messages. |
| 01/12/2026 | Partner review workflow, step 3: role checks on the server for every page and action (`require_role()`, `account_current()` and `can_review_report()` in `backend/content.php`). Report review moved from the Admin page to a new **Review** page for partner admins (`review.php`, logic in `backend/report_review.php`): their organisation's reports and the shared queue, reject needs a reason the journalist sees, every decision logged with reason and organisation, no deciding your own or another organisation's reports. The Admin page is now "Site Administration" for the super admin only (no report review). New **Organisations** page for the super admin (`organisations.php`, `backend/organisations.php`). New reports get the author's organisation (journalists and partner admins) or go to the shared queue. Menu: "Admin" for the super admin, "Review" for partner admins. Texts on About, Home, Dashboard, Reports, Verification, Terms, Privacy notice, FAQ and User guide now say a partner admin reviews reports. |
| 01/12/2026 | Partner review workflow, step 2: database backed up (`database/backups/dissent_local-2026-12-01-before-partner-review.sql`), then migration `2026-12-01_partner_review.sql`: new tables `organisations` (MiCT, ECHO), `organisation_invites` and `report_ai_checks`; `users.organisation_id` and `reports.organisation_id`; `admin_actions` gets `reason` and `organisation_id`; the admin account is now `super_admin`. Dashboard, Profile and Settings show the account type ("Super admin", "Partner admin, MiCT", ...). New local setup `database/seed/partner_admins.php` for one test partner admin per organisation (password set through a Mailpit link). Partner admins cannot open the Admin page yet; their review page comes in step 3. |
| 01/12/2026 | Blockchain and About: the Admin page lists published reports that have no blockchain record and has a "Record on blockchain now" button (admin only, server-side check, every attempt logged in admin_actions; a report only counts as recorded when the service returns a block hash). The Verification page shows "Waiting to be recorded on the blockchain" only when such reports exist, and the recorded list has a plain-English intro. About: "What You Can Do" cards are now Messaging, Report Submission, Report Management and Media Centre Collaboration; blockchain recording is its own step in the report diagram, after publication (as in the code); "Why blockchain?" no longer says the Verification page compares the current text. FAQ and User guide updated. |
| 01/12/2026 | Partner review workflow, step 1 (Media Centre): the hero now shows the media partners MiCT (link, new tab) and ECHO ("Website coming soon" until its URL is known) with the caption "Our media partners"; the "Media organisations" section at the bottom and the "Browse publications" / "Submit a report" hero buttons were removed. Partner names and URLs are in `partner_list()` in `docs/backend/content.php`. |
| 26/11/2026 | Messaging: "New message" refuses anything that is not a full email address (such as a name) with "Please type their full email address, e.g. name@example.com" next to the box, in the browser and on the server; the contact search is labelled "Search your contacts" with clearer texts for no contacts and no search results. User guide and FAQ updated. |
| 26/11/2026 | Research plan steps 0–2: requirements from the workshops (`docs-research/requirements.md`); baseline evaluation of the current rules on 62 fictional test messages (`ai/eval/`: accuracy 67.7 %, recall 38.7 %, 19 missed risks); new **AI compliance service** `dissent-ai` (FastAPI, RAG with Chroma and local embeddings, ReAct loop, MOCK model, SAMPLE knowledge for IE, DE, UA, IR, AF) on 127.0.0.1:8090; the website uses it when `AI_ENABLED=1` (default 0) and holds the message if it is down, slow or answers wrongly; the Admin page shows "AI suggestion – the admin decides" with reasons, cited passages and steps, and records whether the admin agreed (migration `2026-11-26_ai_checks.sql`, database backed up first). Mock results: accuracy 98.4 %, recall 96.8 %, 1 missed risk (optimistic: the mock and the test set were written together; see `ai/eval/compare.md`). |
| 26/11/2026 | Profile pictures: hidden data (EXIF such as GPS location, camera and date; PNG text chunks) is removed on upload, the same way as message images, and the photo is turned upright. The 4 existing pictures were cleaned once in place (none had a GPS location; two JPEGs had other EXIF data); the originals were backed up to `database/backups/profile_pictures-2026-11-26-before-clean/` (not in git). Privacy notice, FAQ and Profile help text updated. |
| 26/11/2026 | Password reset wording: the Forgot password page, the reset email, the FAQ, the User guide and the Privacy notice now say the link is sent straight away and works for 60 minutes (the expiry is unchanged). About diagram labels moved halfway down their arrows, with space above and below. |
| 26/11/2026 | Header profile button with a round picture (or first letter) and the name underneath; the same small pictures in the Messaging contact list and chat header. Language list shows only the language names. Media Centre partner cards are white and readable (the ECHO card turned navy with grey text on hover); only MiCT is a link. "Back to top" has a white outline and turns white with navy text over the dark footer. FAQ "User guide" link readable on the dark help box. |
| 26/11/2026 | Messaging privacy: members no longer see everyone in Messaging. Contacts are made by message request (exact email address, same reply whether or not the account exists, no suggestions), with Accept, Decline and Block; limits of 20 requests a day and 5 a week to one address; the first message goes through the compliance check. New tables `contacts` and `contact_request_log` (migration `2026-11-26_contacts.sql`, database backed up first); the 21 pairs with an earlier conversation became contacts. FAQ, User guide and Privacy notice updated. |
| 26/11/2026 | Ready for a public launch on dissent.ie: Terms of use and Privacy notice rewritten with only true statements from the code (no placeholders); "Draft", "prototype" and "student project" wording removed from every page; review criteria on About kept without the Draft tag. |
| 26/11/2026 | Smooth movement: links within a page scroll smoothly and pages fade into each other (CSS View Transitions; browsers without support load normally); both are off for "reduce motion". One shared "Back to top" button (`includes/footer.php`, `app.js`) on the long pages (FAQ, User guide, Terms, Privacy, About, Media Centre, Verification, Reports, Dashboard, Admin) after 1.5 screens of scrolling. About diagram labels now sit in boxes beside the arrows (Approve green, Reject red, Yes/No navy). |
| 26/11/2026 | Workshop feedback and usability: the menu shows only public pages to visitors; members' pages send visitors to Login ("Please log in to view that page.") and back afterwards. "Skip to main content" on every page, meta descriptions on all pages, "Media Centre" spelled the same everywhere, "Create an account" on every register link. Language list says "Translations coming soon" and closes on iPhone too. Styled 404 page. Deleted the unused `image_123.jpg`. |
| 26/11/2026 | Messaging: newest conversation first, unread numbers per contact and in the menu (new `messages.read_at`, migration `2026-11-26_message_read.sql`), separate list and chat screens on phones, initial and category in the chat, one wording for the secure-transfer badge. |
| 26/11/2026 | Register and Profile: one category list with "Other" and a text box; Profile no longer changes passwords (Settings only). Register has a required Terms/Privacy tick box; the time is saved (`users.consent_at`, migration `2026-11-26_consent.sql`). Reports: category list and exact upload errors. Status tags explain themselves. |
| 26/11/2026 | Content: new Home (what it is, who it is for, 3 steps, two SVG illustrations), About diagrams with review criteria and "Why blockchain?", Media Centre without repeated cards, Verification searches by ID or title only and lists "Published, not yet on the blockchain", Dashboard got the moved numbers and a "Getting started" box. New User guide, Terms of use and Privacy notice (with `[TO CONFIRM WITH SUPERVISOR]` places). GitHub Pages preview: the note is at the top of pages with forms, and sample items marked "Sample data – preview only" appear only there. |
| 26/11/2026 | Login limit per IP for all emails raised from 30 to 100 in 15 minutes, so a class sharing one Wi-Fi is not blocked. |
| 26/11/2026 | Security fixes from the workshop: after 5 wrong passwords (or 5 reset requests) for one email from one place in 15 minutes, that is blocked for 15 minutes. Reset links are stored as SHA-256 hashes, only the newest one works, and old links stopped working. Changing or resetting a password logs out the other devices (everyone was logged out once). Register no longer shows whether an email is already registered; the owner gets an email instead. |
| 26/11/2026 | Web server: security headers (Content-Security-Policy, HSTS on https, nosniff, Referrer-Policy, no framing by other sites), Secure login cookie on https, PHP and Apache versions hidden. `backend/`, `includes/`, `.sql`, backup and config files are never served, and PHP never runs in `uploads/`. Moved `schema_updates.sql` to `database/migrations/` and the Messaging script to `assets/JavaScript/messaging.js`. `db_count()` only counts listed tables and conditions. |
| 26/11/2026 | `APP_DEBUG` is now `0` by default and reset links are only shown on screen to a browser on this computer. New `start-demo.ps1 -Share` starts the public tunnel with `APP_DEBUG=0` and the public `APP_URL` (tested with a fake cloudflared, nothing went public). |
| 26/11/2026 | Java services: removed the built-in AES key. They now need `API_CRYPTO_AES_KEY_BASE64` (32 bytes) from `.env` and stop with a clear message without it. A new key was made (the old one is still in the git history, so it must never be used again). Kafka and ZooKeeper now only listen on 127.0.0.1. Removed `connection-org1.json.backup-*` from git. Checked that a message reaches "Secure transfer: verified ✓" with the new key. |
| 25/11/2026 | Messages are checked before delivery. If they have a file, phone number, email address, ID-like number or IBAN, they wait for an admin, who approves or rejects them. The receiver sees nothing and nothing goes to Kafka until then. Every decision is logged. Rules are in `backend/compliance.php`. |
| 25/11/2026 | Messages can have one image or PDF (max 5 MB). Files are stored outside the website, checked by content, and only the right people can open them. Location data is removed from images. Deleting an account deletes the files it sent. |
| 25/11/2026 | New emails: password changed, account deleted, Contact form reply and admin notification (`ADMIN_EMAIL`). Password reset now only says "updated" if the change was really saved. |
| 25/11/2026 | Members who open the Admin page see a styled "You don't have permission to view this page". Register shows "This email is already registered" next to the email box. |
| 25/11/2026 | Checked that `users.email` has no duplicates and is already unique, and added a migration so other copies of the database match. Chat times are now right in every time zone (they were read as local time). |
| 25/11/2026 | Responsive check of all 16 pages at 8 widths as visitor, member and admin. Fixed: the footer floating above the bottom on short pages, its links wrapping on small phones, cut-off search hints, form hints and long account names, and small links on Verification, Reports and Admin. |
| 25/11/2026 | `start-demo.ps1` now starts existing stopped `kafka` and `zookeeper` containers instead of failing with "container name already in use". |
| 25/11/2026 | New site icon (navy with a white "D"), linked from the shared header and copied to the GitHub Pages preview. |
| 25/11/2026 | Used a Cloudflare quick-tunnel link to share the website for the workshop, and added the steps to this README. |
| 25/11/2026 | Noted that the domain dissent.ie has been bought; the Cloudflare setup is waiting for the nameserver change. |
| 10/11/2026 | Added email with PHPMailer: a "Welcome to DiSSENT" email after registration and a "Reset your DiSSENT password" email (link valid 60 minutes), in DiSSENT colours with a plain-text version. Added Mailpit as a local test inbox (http://127.0.0.1:8025); real SMTP can be set in `.env`. Sending problems are logged, never shown to visitors. |
| 10/11/2026 | GitHub Pages preview: removed the fixed blue bar at the bottom. Submitting a form now shows a small friendly message below it ("This is a preview of DiSSENT…") instead of a browser alert, and nothing is sent, so there are no "405" errors. |
| 10/11/2026 | Dashboard: added My Profile and Settings to Quick Actions (Settings was already in the header menu and phone sidebar). |
| 10/11/2026 | GitHub Actions: deleted `gh-pages.yml`, which deployed at the same time as `deploy-dissent.yml` and made the live site change at random. Updated every action in `deploy-dissent.yml` to its newest version that runs on Node.js 24 (no more "Node.js 20 is deprecated" warnings). The build report now marks pages that need a login (dashboard, profile, settings, etc.) as "Needs login" instead of "Built". |
| 10/11/2026 | Deleting an account no longer deletes the other person's conversation: messages are kept and shown from "Deleted user", the conversation can still be read but not replied to, and the server refuses new messages to a deleted account. |
| 10/11/2026 | Reviewed the remaining pages so they all match: one shared page banner, button colour, message box and form-field style in `base.css`; removed duplicate and unused CSS; no inline styles left; every page checked at 390, 820, 1024, 1440 and 1600px as visitor, member and admin. Added a site icon (`favicon.ico`). |
| 10/11/2026 | Dashboard now shows real numbers from the database and your own activity instead of fixed example values. |
| 10/11/2026 | Admin page: added the standard page banner, quick section links and a "Contact messages" section so admins can read messages from the Contact page (newest first). |
| 10/11/2026 | Fixed the messaging helpers: `send_message.php` checks the recipient and message length, `get_new_messages.php` answers with JSON instead of a login redirect when logged out, and `message_status.php` no longer sends a stray blank line before its JSON. |
| 10/11/2026 | Added a Settings page: change password, choose a language, choose email notifications (saved in a new `user_settings` table, see `database/migrations/`), and delete your account. Deleting removes your login, settings and unpublished reports; approved reports stay published as "Deleted user". |
| 10/11/2026 | Added an FAQ page with 26 short questions and answers in 6 groups and a search box. Added FAQ to the menu and footer, and Settings next to your name. The two-row menu now covers screens up to 1599px so all links fit. Footer links are easier to tap. |
| 10/11/2026 | Improved the register, login, forgot password, reset password, logout and profile pages: one shared design, an eye icon inside password boxes, strong password rules checked in PHP and shown as a live checklist, a live "Passwords match" message, and correct browser autofill. Fixed the Full name box on Register showing "My profile". Logout now shows "You have been logged out". Reset links use the right http/https and are shown on screen locally only. |
| 10/11/2026 | Fixed the missing Admin link on the Dashboard page for admin users. |
| 10/11/2026 | Made every page responsive for phones, iPad and desktop. Added a hamburger sidebar menu (up to 1024px) and a two-row menu for laptops. Wide tables scroll inside their own box, and the Messaging page now works on phones. |
| 10/11/2026 | Gave DiSSENT its own MongoDB on 127.0.0.1:27018 (it was using another project's `mongodb` container) and moved the existing DiSSENT data across. |
| 10/11/2026 | Added `start-demo.ps1`, a one-click script that starts the containers and both Java services and opens the website. |
| 10/11/2026 | Turned off OpenTelemetry in both Java services, so the "Failed to connect to localhost:4317" errors no longer appear. |
| 10/11/2026 | PHP and both Java services now share one API key (`DISSENT_API_KEY`) from the `.env` file. The Java services will not start without it. |
| 10/11/2026 | Fixed CSS files that did not load (404 errors) on the Register, Login and Media Centre pages. |
| 10/11/2026 | Made the Docker setup safer: only `docs/` is served, uploaded reports in `private/` are outside the website, ports only work on this computer, and PHP settings were added (6 MB uploads, errors hidden from visitors, safer login cookies). |
| 10/11/2026 | Moved the website, MySQL (port 3307) and phpMyAdmin (port 8089) into Docker. XAMPP is no longer needed. |
| 09/11/2026 | Updated login, register and other pages with new CSS and JavaScript. Cleaned up project folder structure. Fixed Maven Wrapper so Spring Boot runs with `.\mvnw spring-boot:run`. Set up local PHP server for testing. Removed private keys and uploaded files from the repository. |

> Add a new row (at the top) each time you push important changes.

---

## Future Work

**Done**
- [x] Run the website, MySQL and phpMyAdmin in Docker
- [x] One shared API key between PHP and the Java services
- [x] Responsive pages and hamburger menu
- [x] Strong password rules, eye icons and new design on the account pages
- [x] Show the forgot-password link on screen when testing locally
- [x] Site works offline for the demo (no outside fonts, CSS or JavaScript are loaded)
- [x] FAQ page (questions also ready to use as an AI assistant's knowledge base)
- [x] Settings page with delete my account
- [x] Show real numbers on the Dashboard
- [x] Let admins read Contact form messages (Admin page)
- [x] Same design on every page (shared banner, buttons, message boxes and form fields)
- [x] Deleted the old `gh-pages.yml` workflow; `deploy-dissent.yml` is the only one that deploys
- [x] Send welcome and password reset emails (tested locally with Mailpit)
- [x] Public demo link using a Cloudflare quick tunnel
- [x] Message attachments and admin review of held messages
- [x] Password changed, account deleted and Contact form emails
- [x] Proper "no permission" page when a member opens Admin
- [x] Security fixes from the workshop (login limits, hashed reset links, logging out other devices, security headers, no built-in AES key)
- [x] Log out other devices when a password changes
- [x] Re-test that a message reaches "Secure transfer: verified ✓" with Java, Kafka and Fabric running
- [x] Workshop feedback and usability changes (menu by login state, unread counts, phone messaging, categories, User guide, Terms, Privacy, 404 page)
- [x] Write a user guide (`user_guide.php`)

**Still to do**
- [ ] Translate the site and use the saved language preference. Plan: about 900–1,100 pieces of text (about 10,000 words: ~313 on public pages, the rest on members' pages, error messages and 6 emails). Put them behind a `t('key')` function with `lang/en.php` and `lang/fa.php`, choose the language from Settings (or a cookie for visitors), set `<html lang dir>`, and change 47 CSS left/right rules to start/end for right-to-left languages. About 3–5 days of coding and testing, plus a **human** Farsi translation (not machine)
- [ ] Facts to add to the Privacy notice and Terms before launch (they are left out of the pages until they are known): the organisation's legal name, a contact email address, the hosting country, the email provider, the exact retention period, and the legal basis for using personal data
- [ ] Let members see and undo the people they declined or blocked, and remove a contact
- [ ] Partner review workflow (super admin, partner admins of MiCT and ECHO, journalists by invite, AI-flagged report review): steps 1–5 done (Media Centre buttons; migration, roles and test partner admins; role checks on every page, Review page for partner admins, Organisations page for the super admin; invites; automatic check on reports, flag badge, status emails, journalist dashboard). Still a mock model (see the AI items below). The `contacts` table already has `source` and `centre_id` so members of the same centre can be connected later: plan agreed in part; invite link vs. join request, journalists with no media centre, messaging across centres and the MiCT/ECHO agreements still to be confirmed
- [ ] Choose a licence with the supervisor (UL rules); for now "all rights reserved"
- [ ] Send email notifications using the saved notification preferences
- [x] Let authors delete waiting/rejected reports and ask for published ones to be withdrawn (11/12/2026)
- [ ] Let users edit their own reports
- [ ] Put real SMTP settings in `.env` on the public server (emails currently go to the local Mailpit inbox)
- [ ] Let admins mark contact messages as handled or delete them
- [ ] Database: add the missing foreign keys and add a clean `schema.sql` (only `database/migrations/schema_updates.sql`, migrations and a database export exist now)
- [ ] Connect dissent.ie (waiting for the nameserver change) to a permanent tunnel or host
- [x] RAG + ReAct compliance pipeline with a mock model, sample knowledge, fail-safe, admin view and evaluation (`ai/README.md`)
- [ ] Choose the real model with the supervisor (local Ollama or an approved cloud model) and finish `OllamaModel` or `CloudModel` in `ai/app/models.py`
- [ ] Replace the SAMPLE knowledge with the agreed legal texts for each country (`ai/knowledge/README.md`)
- [ ] Decide whether to store a country for each member, so the AI searches the right laws (sensitive for exiled journalists)
- [ ] Write a held-out test set with people other than the developer (the mock's results are optimistic) and fill in the "Real model" column of `ai/eval/compare.md`
- [ ] Switch `AI_ENABLED=1` on the public server once the real model is evaluated
- [x] Help assistant using the Help answers (local embeddings in `dissent-ai`, keyword fallback; 10/12/2026)
- [ ] Encrypt stored messages and files, and remove hidden details from PDFs
- [x] Remove metadata (author name, software, dates) from report PDFs (exiftool + qpdf, 10/12/2026)
- [ ] Second admin account (an admin cannot review their own messages)
- [ ] Write up the evaluation from the workshop on 25/11/2026
- [ ] Re-test approving a report → blockchain with Java, Kafka and Fabric running
- [x] Email confirmation before a new member can submit reports or send message requests (10/12/2026; on a public server it needs real SMTP settings, see `DEPLOY-NOTES.md`)
- [ ] Let the super admin remove the "Verified independent journalist" status again (today only by changing the role in the database)
- [x] Registration limit raised from 5 to 20 an hour per IP address (workshops and NGO offices share one connection)
- [ ] Passwords for Kafka and ZooKeeper (SASL) if they ever run on a shared server (now they only listen on 127.0.0.1)
- [ ] Confirm the organisations shown on the Media Centre page, and ECHO's website (shown without a link for now)
- [ ] Add automated tests
- [ ] Prepare demo day script and backup recording
- [ ] Test on a real iPhone and iPad (so far tested in Chrome at phone and tablet sizes)

---

## Third-party content and permissions

There is **no licence file yet**: the project is "all rights reserved" until the supervisor confirms the University of Limerick rules. Any licence chosen later covers only our own code, not the items below.

**Logos and images**

| Item | Where | Status |
|---|---|---|
| University of Limerick logo | `site/assets/university-of-limerick.svg` (GitHub Pages landing page) | Permission to be confirmed with the supervisor |
| Dublin City University logo | `site/assets/dublin-city-university.svg` | Permission to be confirmed with the supervisor |
| Research Ireland logo | `site/assets/research-ireland.svg` | Permission to be confirmed with the supervisor |
| Banner photos | `docs/assets/images/image_111.jpg`, `image_333.jpg` | Source unknown (git does not record it). Confirm permission or replace |
| Home and About illustrations | Inline SVG in `home.php` and `about.php` | Drawn for DiSSENT, no permission needed |

`image_123.jpg` was not used and was deleted on 26/11/2026.

**Downloaded code:** the `Cross-Border-Systems-using-Kafka-Broker-Architecture-and-Hyper-ledger-Fabric-main` folder (securecomm, securecomm2, chaincode). Origin and licence: **to be confirmed with the supervisor** (its `pom.xml` has no licence).

**Libraries and tools**

| Library or tool | Used for | Licence |
|---|---|---|
| PHPMailer | Sending emails | LGPL-2.1 |
| PHP, Apache HTTP Server (`php:8.2-apache` image) | Website | PHP License 3.01, Apache-2.0 |
| Spring Boot, Spring Kafka | securecomm and securecomm2 | Apache-2.0 |
| Hyperledger Fabric, Fabric Gateway for Java | Blockchain records | Apache-2.0 |
| Bouncy Castle (`bcprov-jdk15on`) | Cryptography in Java | MIT-style Bouncy Castle licence |
| Lombok | Java code generation (build only) | MIT |
| Apache Kafka, ZooKeeper (`confluentinc/cp-*` images) | Message queue | Apache-2.0 (check Confluent's terms for the images) |
| MongoDB (`mongo:7` image) | securecomm databases | SSPL (server) |
| MySQL 8.0 | Website database | GPL-2.0 |
| phpMyAdmin | Database admin page (local only) | GPL-2.0 |
| Mailpit | Local test inbox | MIT |
| Composer | Installing PHPMailer | MIT |
| cloudflared | Demo link | Apache-2.0 |

---

## Team

To be completed.
