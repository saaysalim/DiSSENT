# DiSSENT – deploy notes

Things to do on a server (or a fresh laptop) when a change needs more than copying the code.
Newest first. Back up the database before every migration (README, "Back up the database first").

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

- **Registration limit:** at most 5 registrations an hour from one IP address. People in the same
  office or workshop often share one IP address, so a group registering together can hit the limit.
  Organisation invite links are not limited. To change the number, edit
  `REGISTRATIONS_PER_IP_PER_HOUR` in `docs/Pages/register.php`.
- **Behind Cloudflare** the visitor's address comes from `CF-Connecting-IP` (only trusted when the
  request comes from the server's own network, as before). Without that, every visitor would share
  one address and the limit would block everyone.
- **No scheduled job needed:** request details are deleted 30 days after the decision automatically,
  whenever the Review page or the "Apply for verification" page is opened.
- **No outside services:** the anti-robot check (a hidden field, a small sum and a 3-second minimum)
  runs on DiSSENT's own server. Nothing is loaded from Google or anyone else.
