# LeadWave v1

A WhatsApp Business Platform dashboard for QuickInsight and its clients: one login per client, a live inbox, templates, contacts, broadcasts and Click-to-WhatsApp lead tracking.

Built for PHP 8.1+ and MySQL 5.7+ or MariaDB 10.3+, with no framework or build step. It runs on Hostinger Premium shared hosting.

## Deploy on Hostinger

1. **Domain:** point the new domain (e.g. leadwave.in) at Hostinger, then add it as a website (PHP/HTML). Use `app.` as a subdomain if the main domain will be a marketing site. Turn on SSL.
2. **Database:** Websites › Databases › create a MySQL database and user. Note the name, user and password.
3. **Upload:** put the contents of this folder into the site's `public_html` (or the subdomain folder).
4. **Install:** open `https://YOUR-DOMAIN/setup.php`. Enter the database details, the Meta App ID and App Secret (LeadWave app › App settings › Basic), and your admin login. Setup writes `config.php` and then locks itself.
5. **Webhook:** in LeadWave go to *WhatsApp number*, copy the Callback URL and Verify token, then paste them into the Meta app at WhatsApp › Configuration and subscribe to the **messages** field.
6. **Connect a number:** for now, connect it manually with a permanent System User token (Business Settings › System users › generate token with `whatsapp_business_messaging` and `whatsapp_business_management`). After Tech Provider App Review is approved, set `embedded_signup_config_id` in `config.php` and clients can connect themselves with "Connect WhatsApp".

## Pages

| Page | What it does |
|---|---|
| Overview | New chats, ad leads, won value, delivery and read rates, top Click-to-WhatsApp ads |
| Inbox | Real-time chats; enforces the 24-hour reply rule and switches to templates when the window is closed; ticks for sent, delivered and read |
| Leads | Kanban pipeline (New › Contacted › Qualified › Site visit › Won, plus Lost and Junk with a reason) with deal values; ad source shown on each card |
| Integrations › Marketio | Sends each ad lead's stage to Marketio once a minute (cron worker), for cost per qualified lead and cost per sale. Phones go only as a SHA-256 hash |
| Contacts | Add, CSV import, tags, opt-in tracking with source, start a chat with a template |
| Broadcasts | Template to opted-in contacts (all, or by tag), `{name}` personalisation, live progress, auto-stop on account errors |
| Templates | Sync from Meta, create new ones (variables, header, footer, quick replies) with a live preview |
| WhatsApp number | Connect or disconnect numbers, quality rating, webhook details |
| Clients (admin) | Create client workspaces and logins, switch between clients, pause accounts |
| Webhook log (admin) | Last 100 webhook calls from Meta, for debugging |

## Security notes
- Access tokens are encrypted at rest (AES-256-GCM using `app_key` in config.php). Don't change `app_key` once clients are connected.
- Every webhook request is checked against Meta's `X-Hub-Signature-256` with the app secret.
- CSRF protection on every form and API call, sessions use HttpOnly cookies, `.htaccess` blocks `lib/`, `install/` and `config.php`.
- Data for each client is scoped to its workspace on every query.

## Local testing
`php test/outcomes_test.php` checks the Marketio lead outcome rules.

`test/mock_graph.php` imitates the Cloud API. Add `'graph_base' => 'http://127.0.0.1:9090'` to config.php to use it. Never set this in production.
