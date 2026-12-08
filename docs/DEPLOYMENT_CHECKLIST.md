# Deployment checklist and verification record

This is the sign-off sheet for putting Loan Bridge into service. Work down it for every new installation. The second half records what was
verified on this version and what was **not** (be honest with yourself about the second list before real money moves through the system).

## 1. Before go-live (every installation)

| # | Check | How |
|---|---|---|
| 1 | Server meets the requirements | Open `hostcheck.php` once; every required line green; **delete `hostcheck.php`** |
| 2 | `env.php` is correct | `APP_ENV` (`lan` on an office network, `production` online with HTTPS), a long random `APP_KEY` (kept safely), data folders **outside** the web folder, `SELF_REGISTRATION` = `0` |
| 3 | Data folders exist and are writable | `db`, `uploads`, `backups` (see `env.php`); the web server user can write to them |
| 4 | Nothing internal is reachable from a browser | `env.php`, `app/`, `database/`, `storage/`, `tools/`, `docs/`, `deploy/`, `*.sqlite`, `*.log` must all answer **403 or 404** (the shipped `.htaccess` does this on Apache; on Nginx/Caddy copy the same deny rules) |
| 5 | First organisation created | "Set up a new organisation"; write down its **organisation code** (menu → Organisation code) |
| 6 | Multi-factor authentication decision | Settings → Security & recovery. **Switch it ON before real use** (it is OFF on the office LAN copy while testing on phones) |
| 7 | Strong-password rules ON | Settings → Security & recovery (default ON) |
| 8 | Users, roles, branches, approval limits, products, fees, penalties | Settings, Users & Access, Branches |
| 9 | Opening balances and the first business day | Cash & End of Day |
| 10 | Backups | Backup & Recovery → *Back up now*; **Verify** and **Test restore** it; set a second location (Settings → Security & recovery → copy folder) and schedule `deploy\lan\backup-copy.bat` |
| 11 | Email (optional) | Settings → Email, then send yourself a test. Needed for password-reset links and for "email me my organisation code" |
| 12 | SMS (optional) | Administration → SMS Notifications: start in test mode, check the wording, then connect the gateway |
| 13 | Phones | Open the address on a phone; check sign-in, the bottom menu and a receipt print. HTTPS is needed for "Add to home screen" as an installable app |
| 14 | Demo data absent | Real installations must **not** run `tools/seed_demo.php`; the Docker image removes `tools/`, the LAN package blocks it on the web |
| 15 | Time zone and date | The server clock and time zone (East Africa Time) are right: business dates depend on them |

## 2. Daily and monthly routine

* Daily: tills counted and reconciled → Branch Manager reviews → System Administrator runs End of Day (a verified backup is taken first).
* Daily: copy the new backup file off the server (second location, USB disk or another PC).
* Weekly: look at *Administration → System Activity* and *Security Monitoring* (failed sign-ins, locked accounts); run *Check log integrity* (Transaction Trace page).
* Monthly: *Backup & Recovery → Test restore* on the latest backup; restore it on a spare PC once a quarter as a full drill.

## 3. What was verified on this version

Everything below was run against the final code on SQLite (the engine used on an office LAN and on shared hosting).

| Area | Result |
|---|---|
| PHP syntax | all PHP files lint clean |
| Unit and business-rule suite (`php tests/run.php`) | **990 checks pass, 0 fail**; includes a check that the whole run raises **no PHP warning or notice** |
| End-to-end flows over HTTP as real users (`tests/flows.php`) | **244 checks pass, 0 fail**; PHP error log empty afterwards |
| Link crawl as ten different roles (`tests/crawl.php`) | about 2,500 pages: no server error, no PHP error; three dead links found and fixed (see section 4) |
| First installation over HTTP (`tests/firstrun.php`) | 9 of 9 pass |
| Upgrade from an older database | a database at migration 25 upgrades cleanly to 35: `integrity_check` ok, no foreign-key violations, a second run applies nothing |
| Live data check | the office databases of the development installation (a main organisation and a second organisation) pass SQLite `integrity_check`, have no foreign-key violations, and pass the business-rule integrity report (payments = allocations, balances = history, cash = movements) |
| Speed with 4,000 clients, 4,000 loans, 6,000 payments | every screen 40–450 ms (dashboard 450 ms) after the fix in section 4 |
| Web-server exposure (real Apache) | `env.php`, `app/`, `database/`, `storage/`, `tools/`, docs, deploy files, `.sqlite` and logs return 403/404; only `index.php` and static assets are served |
| Security review | CSRF token on every POST; all SQL parameterised; output escaped; Content-Security-Policy with a per-request nonce; secure, HttpOnly, SameSite session cookie (`__Host-` and HSTS in production); uploads checked by extension **and** content, random names, served only through a signed-in route; passwords hashed; rate limits on sign-in, organisation lookup and organisation creation; no default passwords in shipped code |
| Audit trail | append-only (database triggers) and chained with fingerprints; the integrity check detects an edited entry |

### 3b. Flexible set-up for each organisation (verified)

| Capability | How it was checked |
|---|---|
| Neutral sign-in page that names no organisation | HTTP: the page shows "Sign in" and asks for the organisation code; the tab title says "Loan Bridge" |
| An organisation creates itself, gets a permanent code, and its administrator is taken to the Setup guide | HTTP onboarding run (register, code shown, sign in with the code) |
| Add, edit and remove **custom roles**; copy from a standard role; plain-language permissions; technical rights can never be handed to a business role | unit tests and HTTP flow |
| Roles of any name appear in the **loan process** table, in user pick-lists, in officer and cashier filters and in notices (all based on what a role may do, not its name) | unit tests |
| **Two or three approval levels** with the organisation's own names; a level per role; amounts per level, everywhere and **per office**; amounts above a limit go to the next level; the top level is named in every message | unit tests (limits at three levels, office override, escalation message) and HTTP flow |
| Who approves in each office, with a warning where nobody does | HTTP flow and screen check |
| **Setup guide**: six stages, 15 steps that tick themselves, a dashboard reminder that can be hidden | unit and HTTP |
| Upgrade of the live databases | the new migration (36) was applied to **copies** of both live databases: integrity ok, no foreign-key violations, roles keep their approval levels |

## 4. Problems found by this review, and fixed

1. **Transfer request notice** used an undefined variable (a PHP warning, and a notice filed against no branch). Fixed; the test run now fails on any PHP warning so this cannot return unseen.
2. **Fresh installs logged a database error** while syncing the administrator's stored rights before the roles existed. Fixed.
3. **Slow dashboard, portfolio and arrears pages with thousands of loans** (1.1–1.5 s): every view re-checked the status of every open loan. Now refreshed at most once per ten minutes per branch and business date (payments, restructures and End of Day still refresh immediately). 1.5 s → 0.45 s; portfolio 1.1 s → 0.08 s.
4. **Period selector on Branch Performance did nothing** under the Content-Security-Policy (inline event handler). Replaced with the safe pattern.
5. **Dead links** offered to people without permission: voucher and disbursement receipt buttons for Loan Officers, the Branch Compliance link for Branch Managers, and notification links to applications that were already decided (these now open the loan file).
6. **`env.php` and `tools/` were reachable by URL** on Apache (they did not leak data, but should not answer at all). Now denied; only `index.php` (and the one-time `hostcheck.php`) can be run from the web. `tools/seed_demo.php` refuses to start from the web.
7. `hostcheck.php` now also reports the optional `phar` extension (full data export and document archiving in backups).
8. **Notification links broke** when the notice had been created from the command line (seeding, scheduled tasks) or the site moved folder, because a full web path was stored. Notices now store only the page and parameters and build the address when shown.
9. **One flaky test** (two generated organisation codes could collide inside the same test). The generator now never hands out the same code twice in a request.

## 5. NOT verified: do these before relying on them

* **PostgreSQL.** The code and migrations are written for both engines, the migrations convert cleanly and the PostgreSQL-specific statements are reviewed, but **no PostgreSQL server was available here**: run the whole suite against a test PostgreSQL before choosing it for production (`DB_DRIVER=pgsql`, see `docs/CLOUD_DEPLOYMENT.md`).
* **Docker / cloud hosting.** The Dockerfile, compose file and Caddyfile were not built or run here.
* **Real email and SMS delivery.** Messages are queued, logged and shown in the history, but no mail server or SMS gateway was connected. Send a test from Settings first.
* **A real second PC / router.** The LAN steps follow the shipped guide but were not run on new hardware.
* **Real phones.** Phone layouts were checked at phone width in a browser, not on physical devices.
* **Load from many people at once.** SQLite serves a small office well (WAL mode, 8-second busy timeout); for many branches writing all day, use PostgreSQL.
* **Backup restore end-to-end on the target server.** *Test restore* proves a backup opens and reads; do one real restore on a spare machine before go-live.

## 6. After go-live: if something looks wrong

1. *Administration → System Health* and *System Activity*: errors, failed backups, pending migrations.
2. `storage/logs/php-error.log` (on LAN: the `storage` folder of the program) should normally be empty.
3. Do not edit the database by hand. Corrections are reversals and adjustments, never deletions.
4. Take a backup before every program update; copy new files over the old, never over `env.php` or the data folders. Database changes apply automatically.
