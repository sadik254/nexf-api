# NEXF API (`nexf-api`)

Production **Laravel 12** REST API backend powering **[NEXF Lifestyle](https://nexflifestyle.com)** (built as Freelance Backend Developer via [Cyberspace Digital](https://cyberspace.digital)).

## Key Features

- **Multi-Vendor E-Commerce Core:** Checkout orchestration, sub-orders, inventory & restock alerts, product bundles, coupons with usage limits, and free-delivery rules.
- **Financial & Seller Workflows:** Wallet ledger & balance tracking, reward credits, manual payment expiry handling, and seller payout allocation.
- **Cloudflare Storage & Security:** Media upload/cleanup pipelines on **Cloudflare R2** (S3-compatible Flysystem), checkout bot protection, fraud guard, HTML/SVG sanitization, and audit logging.
- **Marketing & Delivery Integrations:** Server-side **Meta Conversions API (CAPI)**, **TikTok Events API**, and **Steadfast Courier API + Webhooks**.
- **Support Ticketing via IMAP:** Automated Mailcow IMAP inbox polling (`directorytree/imapengine`) to sync guest replies directly into support tickets.

## Tech Stack

- **Framework:** PHP 8.2+, Laravel 12, Laravel Sanctum
- **Database & Queues:** MySQL, Laravel Queues
- **Storage & Services:** Cloudflare R2, Meta CAPI, TikTok Events API, Steadfast Courier, IMAP
- **Tooling & Testing:** PHPUnit 11, Mockery, Laravel Pint, `saleh/smart-api-generator`, Postman collections (`postman/`), frontend integration docs (`docs/`)

## Local Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```

Run tests:

```bash
php artisan test
```
