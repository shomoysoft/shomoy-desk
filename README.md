# Shomoysoft Manager

Internal project & finance manager for Shomoysoft. Every project is a central record holding its client, proposals, payment requests (proforma invoices), payments, receipts, documents and a timeline.

**Stack:** Laravel 13 · Filament 5 (admin UI) · MySQL · DomPDF · Docker + Traefik on the VPS.

## Modules

| Area | What it does |
|---|---|
| **Dashboard** | Projects / active / completed, total value, received, outstanding & overdue, 12-month revenue chart, payments due, recent projects |
| **Leads** | Potential clients, each with the services they want. The status (*Not Contacted*, *Contacted*, *Interested* … *Won*, *Lost*) is changed in the list or at the top of the lead page; a first call or meeting turns *Not Contacted* into *Contacted* by itself. Phone numbers are saved as + and the country code, whatever way they are typed, and leads and clients can be filtered by country. A phone number, WhatsApp number or email that another lead or client already has gives a warning (on leads, contacts and clients), also when that lead belongs to a colleague. It shows the name, contact person, business type and assigned person, without a link. *Upcoming* lists the leads with a scheduled meeting. The lead page has the tabs *Overview*, *Meetings* (notes of every phone call, chat and meeting, and what is scheduled), *Requirements*, *Contacts* and *Documents*, and every section has its own *Edit* button. *Schedule meeting* plans one; writing its notes completes it. The assigned person gets a reminder in the bell 30 minutes before (sent by the `scheduler` container; locally run `php artisan schedule:work`). *Start meeting* opens the question bank next to the lead and saves every answer as it is typed. *Convert to client* creates the project, reuses a matching client, and keeps contacts, history and documents |
| **Call Guide** | Habits and questions to check before and after a call |
| **Question Bank** | The questions that are open during every call (admins) |
| **Clients** | Contacts and meetings of a client, with all projects, payment history, documents and timeline |
| **Projects** | `PRJ-2026-001` IDs, status pipeline (Lead → Proposal Sent → Approved → Payment Pending → In Progress → Review → Completed / Cancelled), value / received / outstanding, assignee & team |
| **Proposals & Quotations** | Line items, discount, scope, timeline, payment terms → `SS-PROP-2026-001.pdf`. Marking *Sent* / *Accepted* moves the project forward automatically |
| **Payment Requests** | Proforma invoices per stage (e.g. 50% commencement) → `SS-PI-2026-001.pdf`, with bank / bKash details. Status updates itself as payments arrive; overdue ones are flagged |
| **Payments & Receipts** | Bank transfer, cash, bKash, Nagad, cheque, other + reference no. Each payment generates a money receipt `SS-RCPT-2026-001.pdf` with amount in words |
| **Documents** | Generated PDFs + uploads (agreements, logos, content…), stored privately per project under `storage/app/private/projects/{PRJ-code}/` |
| **Timeline** | Automatic log of every event (status changes, PDFs, payments) plus manual notes, meetings and calls |
| **Users & roles** | *Admin*: everything. *Staff*: create & edit, but cannot delete records (except meetings and notes they added) or manage users / settings |
| **Settings** | Company name, logo, address, bank & mobile banking details, signatory, default terms — printed on every PDF |

## Typical flow

Starting from a lead: **Leads → Add lead**, then **Start meeting**: write the answers and the date of the next meeting. Then **More → Convert to client** and continue from step 3.

1. **Clients → New client** (or create the client from inside the project form).
2. **Projects → New project**, set the value.
3. On the project page, **More → New proposal**. Add items, then **Generate PDF**. Mark it *Sent*, then *Accepted*.
4. On the project page, click **Payment request**: e.g. *Project Commencement*, 50%. The amount is calculated for you and the PDF is generated.
5. When the money arrives, click **Record payment** (on the project, on the request, or from the dashboard). The receipt is generated and offered for download.

## Local development (WSL)

```bash
cp .env.example .env            # set DB_* and ADMIN_* values
composer install
php artisan key:generate
php artisan migrate --seed      # creates the admin from ADMIN_EMAIL / ADMIN_PASSWORD
php artisan storage:link
php artisan serve --port=8010   # http://localhost:8010
```

Optional sample data: `php artisan db:seed --class=DemoSeeder`. Reset to a clean database: `php artisan migrate:fresh --seed`. This deletes everything.

Tests: `php artisan test`. Style: `vendor/bin/pint`.

## Deployment

The pipeline is the same as gov-service and gas-distribution. A push to `main` runs CI (Pint + tests), builds the `app` and `nginx` images on GitHub, pushes them to GHCR (`ghcr.io/shomoysoft/shomoysoft-manager-*`), then SSHes into the VPS and runs `docker compose pull && up -d`.

One-time VPS setup:

1. Clone the repo to the deploy path and `cp .env.docker.example .env.docker`. Fill in the `DB_*` and `ADMIN_PASSWORD` values. Leave `APP_KEY` empty; the first deploy generates it.
2. Create the database: `CREATE DATABASE shomoy_desk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`
3. Point the domain's DNS A record at the VPS. The domain is set in `docker/docker-compose.prod.yml` (currently `desk.shomoysoft.com`) and in `APP_URL`.
4. Add the repo secrets `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY` and `VPS_DEPLOY_PATH`, then push to `main`.
5. After the first deploy, create the admin:
   `docker compose -f docker/docker-compose.yml -f docker/docker-compose.prod.yml --env-file .env.docker exec app php artisan db:seed --force`

**Back up both** the MySQL database and the `storage-data` Docker volume, which holds every document and receipt.

## Notes

- PDFs show amounts as `BDT 17,500.00`, because DomPDF's fonts have no ৳ glyph. The web UI uses ৳.
- Numbers restart each year (`SS-PI-2027-001`) and never repeat, even if a record is deleted.
- **PDF** on any proposal, request or receipt always rebuilds it from the current data and replaces the stored file.
