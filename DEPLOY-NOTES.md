# DiSSENT – deploy notes

Things to do on a server (or a fresh laptop) when a change needs more than copying the code.
Newest first. Back up the database before every migration (README, "Back up the database first").

---

## Report links, Publications as a news page, author names on new reports (11/12/2026)

**1. Back up the database, check the backup file exists and is not empty, then run the
migration** (safe to run twice; after the report withdrawal one):

```powershell
Get-Content .\database\migrations\2026-12-11_author_names_shown.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```

What it does, Gabriel:
- **New reports** show the author's name by default. The form now has "Hide my name (show
  'DiSSENT contributor' instead)", unticked by default.
- **Existing reports are not made public with a name.** Their authors sent them under the old
  rule (name hidden unless they ticked "Show my name publicly") and never agreed to show it, so
  they keep exactly the value they had. The only exception: reports written by a
  `super_admin` or `partner_admin` account (our own staff and partner staff) are set to show
  the name.
- It adds `reports.author_name_choice_at`, the time the author last chose on the form or under
  "My reports". A report with a recorded choice is never changed, so running the migration
  again cannot undo anyone's choice.
- Check afterwards (expect only admin-written reports with `name_shown = 1`):
  `SELECT r.id, u.role, r.show_author_name AS name_shown FROM reports r LEFT JOIN users u ON u.id = r.user_id;`

**2. Files.** New `docs/assets/JavaScript/publications.js`. `docs/Pages/publication.php` is now
only a 301 redirect to `publications.php?id=N`; keep it (old links and emails use it).
No new `.env` settings, no container rebuild. Hard-refresh once after deploying
(`base.css?v=13`, `help.js?v=4`, `publications.css?v=9`, `publications.js?v=2`,
`media_center.css?v=5`, `reports.css?v=9`).

---

## Addition A – Deleting and withdrawing reports (11/12/2026)

**Run the migration** (safe to run twice):

```powershell
Get-Content .\database\migrations\2026-12-10_report_withdrawal.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```

It adds `reports.withdrawn_at` and the table `report_removal_requests`; reports can now have the status
"Withdrawn". New file: `docs/backend/report_manage.php`. No new `.env` settings, no container changes.
Withdrawn reports keep their blockchain record (it cannot be deleted).

Same release, CSS and JavaScript only: on phones "Need help?" is a small round "?" that stays out of
the way like "Back to top" (`base.css`, `help.js`, `app.js`, `footer.php`).

---

## Plan phase 3 – Find people by name or email (10/12/2026)

**Run the migration** (safe to run twice):

```powershell
Get-Content .\database\migrations\2026-12-10_name_search.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```

It adds `user_settings.hide_from_name_search` (default 0). No new files besides the migration, no new
`.env` settings, no container changes. Members are findable by name by default; tell existing
members about "Settings → Hide me from name search" when this goes live.

---

## Plan phase 5 – Round "Back to top" button (10/12/2026)

Only CSS and JavaScript (`docs/assets/css/base.css`, `docs/assets/JavaScript/app.js`,
`docs/includes/footer.php`). No migration, no new settings, no container changes. Browsers load the
new files by themselves (the version numbers in the page links changed).

---

## Plan phase 2 – Help page and help assistant (10/12/2026)

**1. Run the migration** (safe to run twice):

```powershell
Get-Content .\database\migrations\2026-12-10_help.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```

It adds `help_stats` (daily counts of help assistant questions; the questions themselves are never stored).

**2. Rebuild and recreate the AI container** (new `POST /help` and a new read-only folder in
`docker-compose.yml`: `./docs/backend/help:/app/help:ro`):

```powershell
docker compose build ai
docker compose up -d --no-deps ai
```

Check: `curl http://127.0.0.1:8090/health` shows `"help_answers"` above 0.

**3. The folder `docs/backend/help/` must be writable by the web server.** The website writes
`help_answers.json` there whenever the Help answers change; the AI service reads it and rebuilds its
separate "help" collection (in memory, never mixed with the legal knowledge base). If the folder is
not writable or the AI is off (`AI_ENABLED=0`), the assistant uses keyword search instead, so it
always answers. The JSON file is blocked from the web by the Apache rules.

**4. New files:** `docs/Pages/help.php`, `docs/Pages/help_ask.php`, `docs/backend/help.php`,
`docs/backend/help/help_answers.json`, `docs/assets/JavaScript/help.js`, `docs/assets/css/help.css`,
`ai/app/help.py`. `faq.php` now only redirects to `help.php`. No new `.env` settings.

---

## Plan phase 1 – Publications pages (10/12/2026)

**1. Rebuild the web container** (it now includes `exiftool` and `qpdf`, which remove the metadata
from report PDFs):

```powershell
docker compose build web
docker compose up -d --no-deps web
```

Check: `docker exec dissent-web exiftool -ver` and `docker exec dissent-web qpdf --version` both print
a version.

**2. Run the migrations** after the Phase 7 one, in this order (both safe to run twice):

```powershell
Get-Content .\database\migrations\2026-12-10_publications.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
Get-Content .\database\migrations\2026-12-10_pdf_cleaning.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```

It adds `reports.show_author_name` and `reports.pdf_public` (both 0 for existing reports) and
`reports.approved_at` (filled from the audit log for reports that are already approved), and
`report_documents.cleaned_at` / `clean_failed` (which PDFs had their metadata removed).

**3. New files:** `docs/Pages/publications.php`, `docs/Pages/publication.php`,
`docs/Pages/publication_file.php`, `docs/backend/publications.php`, `docs/backend/pdf_clean.php`,
`docs/assets/css/publications.css`. No new `.env` settings and no new containers.

**4. Good to know**

- Published PDFs are read from `private/report-documents/` (outside the website) by
  `publication_file.php`; the folder must stay where it is and readable by the web server.
- **PDF metadata** is removed from every uploaded PDF (`exiftool -all:all=`, then a full rewrite with
  `qpdf`, then a check). A PDF that cannot be cleaned is kept for the reviewers but never published.
  Without the rebuilt container nothing can be cleaned, so no PDF would be published.
- Existing reports keep their PDFs private and show "DiSSENT contributor" until each author changes
  this under "My reports".

---

## Phase 7 – Email confirmation and independent journalists (10/12/2026)

**1. Run the migration** (safe to run twice):

```powershell
Get-Content .\database\migrations\2026-12-10_independent_journalists.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local
```

It adds `users.email_confirmed_at` (accounts that exist at that moment count as confirmed) and two
tables: `email_confirmations` (confirmation links, stored only as a hash) and
`journalist_applications` (verification requests). The new role `independent_journalist` needs no
schema change.

**2. Email must work on the server.** New members can log in, but they cannot submit reports or send
message requests until they press the link in the "Confirm your email address" email. If no email
arrives, nobody new can take part.

- Put real SMTP settings in `.env`: `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_FROM`,
  `SMTP_SECURE` (`tls` or `ssl`). Empty values mean the local Mailpit inbox, which real people never see.
- Set `APP_URL` to the public address (for example `https://dissent.ie`). The links in the emails
  are built from it; with the default `http://localhost:8888` the links do not work for anyone else.
- After changing `.env`, recreate the website container: `docker compose up -d web` (the service is called `web`, its container `dissent-web`).
- Check it: Admin page → System status → Email must say "Working". Then register a test account
  and confirm that the email arrives (also check the spam folder).

**3. Optional setting:** `PARTNER_ADMINS_VERIFY_JOURNALISTS=1` in `.env` lets partner admins (MiCT,
ECHO) decide verification requests too. Default `0`: only the super admin decides. Recreate
the website container (`docker compose up -d web`) after changing it.

**4. Good to know**

- **Registration limit:** at most 20 registrations an hour from one IP address (raised from 5,
  because people in the same office or workshop often share one IP address).
  Organisation invite links are not limited. To change the number, edit
  `REGISTRATIONS_PER_IP_PER_HOUR` in `docs/Pages/register.php`.
- **Behind Cloudflare** the visitor's address comes from `CF-Connecting-IP` (only trusted when the
  request comes from the server's own network, as before). Without that, every visitor would share
  one address and the limit would block everyone.
- **No scheduled job needed:** request details are deleted 30 days after the decision automatically,
  whenever the Review page or the "Apply for verification" page is opened.
- **No outside services:** the anti-robot check (a hidden field, a small sum and a 3-second minimum)
  runs on DiSSENT's own server. Nothing is loaded from Google or anyone else.
