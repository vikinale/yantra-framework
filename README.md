# Yantra Framework

A modern, lightweight PHP framework built for performance, security, and developer productivity. Yantra provides an elegant MVC architecture with a powerful ORM, WordPress-like hooks, comprehensive validation, and built-in security middleware — all with **zero production dependencies**.

**Version:** 0.1.1 &nbsp;•&nbsp; **PHP:** >= 8.0 &nbsp;•&nbsp; **License:** MIT

---

## Features

- **MVC Architecture** — Clean separation with controllers, models, and views
- **High-Performance Router** — Static routes via O(1) hash lookup, dynamic routes via compiled regex, per-method caching
- **Active Record ORM** — Models with relationships, scopes, accessors/mutators, casting, and eager loading
- **Fluent Query Builder** — Joins, CTEs, subqueries, aggregates, pagination
- **PHP Templating** — Native templates with layouts, sections, partials, and view namespaces
- **WordPress-like Hooks** — Actions and filters for an extensible, pluggable architecture
- **60+ Validation Rules** — Including database-aware rules (`unique`, `exists`), file validation, and India-specific ID rules
- **Security First** — CSRF protection, JWT, security headers, rate limiting, cookie hardening, and audit logging
- **Built-in CLI Tool** — 25 artisan-style commands for scaffolding, migrations, caching, and more
- **Queue, Mail, Scheduler, Webhooks** — Async jobs, SMTP/SendGrid/Mailgun mail, cron scheduling, signed webhook delivery
- **Zero Production Dependencies** — Only PHP 8.0+ and PDO; no external runtime libraries

---

## Requirements

- PHP >= 8.0 with `ext-pdo`, `ext-fileinfo`, `ext-iconv`
- A supported database: MySQL, MariaDB, PostgreSQL, or SQLite

---

## Installation

```bash
composer require yantra/framework
```

Scaffold a new application:

```bash
php vendor/bin/yantra app:scaffold
```

Create your entry point `public/index.php`:

```php
<?php
declare(strict_types=1);

define('BASEPATH', dirname(__DIR__));
define('APPPATH', BASEPATH . '/App');

require BASEPATH . '/vendor/autoload.php';

use System\Core\Application;

$app = Application::create(env('APP_ENV', 'production'));

$app->initRoutes([
    'web' => APPPATH . '/Routes/web.php',
    'api' => APPPATH . '/Routes/api.php',
]);

$app->boot()->run();
```

Add a route in `App/Routes/web.php`:

```php
use System\Core\Routing\RouteCollector;

return function (RouteCollector $r) {
    $r->get('/', 'HomeController@index');
};
```

See the [Installation guide](docs/guide/installation.md) for the full `.env` setup and manual configuration.

---

## Documentation

Full documentation lives in [`docs/`](docs/) and is published as a searchable site (VitePress). Run it locally with `npm install && npm run docs:dev`.

### Getting started
- [Introduction](docs/guide/introduction.md) — philosophy and feature tour
- [Installation](docs/guide/installation.md) · [Directory Structure](docs/guide/directory-structure.md) · [Configuration](docs/guide/configuration.md) · [Request Lifecycle](docs/guide/lifecycle.md)
- [Tutorial: Build a Blog](docs/tutorial/01-setup.md) — a 7-part walkthrough from install to a tested CRUD app with auth and a JSON API

### The essentials
- [Routing](docs/essentials/routing.md) · [Controllers](docs/essentials/controllers.md) · [Requests](docs/essentials/requests.md) · [Responses](docs/essentials/responses.md)
- [Views & Templating](docs/essentials/views.md) · [Middleware](docs/essentials/middleware.md) · [Validation](docs/essentials/validation.md) · [Session & Cookies](docs/essentials/session.md) · [Error Handling](docs/essentials/error-handling.md)

### Database
- [Getting Started](docs/database/getting-started.md) · [Query Builder](docs/database/query-builder.md) · [Models (ORM)](docs/database/models.md) · [Relationships](docs/database/relationships.md)
- [Migrations](docs/database/migrations.md) · [Seeders](docs/database/seeders.md) · [Pagination](docs/database/pagination.md)

### Features
- [Cache](docs/features/cache.md) · [Hooks (Events)](docs/features/hooks.md) · [Helpers](docs/features/helpers.md) · [Collections](docs/features/collections.md)
- [Mail](docs/features/mail.md) · [Queues](docs/features/queues.md) · [Task Scheduler](docs/features/scheduler.md) · [Webhooks](docs/features/webhooks.md)
- [Themes](docs/features/themes.md) · [Reporting](docs/features/reporting.md) · [CSV Imports](docs/features/imports.md) · [CLI](docs/features/cli.md) · [Service Container](docs/features/container.md)

### Security
- [Overview](docs/security/overview.md) · [CSRF](docs/security/csrf.md) · [Authentication](docs/security/authentication.md) · [JWT](docs/security/jwt.md) · [Hashing & Crypto](docs/security/crypto.md)

### Testing & recipes
- [Testing: Getting Started](docs/testing/getting-started.md) · [HTTP Tests](docs/testing/http-tests.md) · [Sandboxes & Fakes](docs/testing/sandboxes.md)
- [Cookbook](docs/cookbook/file-uploads.md) — task-oriented recipes (file uploads, JWT API, queued email, CSV import, deployment, and more)

### API reference
- Hand-written per-class reference: [Model](docs/api/model.md) · [QueryBuilder](docs/api/query-builder.md) · [Request](docs/api/request.md) · [Response](docs/api/response.md) · [Collection](docs/api/collection.md) · [Validator](docs/api/validator.md) · [Helper Functions](docs/api/helpers.md) · and more in [`docs/api/`](docs/api/)

---

## Testing

```bash
composer test            # Run all tests
./vendor/bin/phpunit     # Run with PHPUnit directly
```

---

## Contributing

1. Fork the repository
2. Create a feature branch: `git checkout -b feature/my-feature`
3. Commit your changes and open a Pull Request

Please run `composer test` before submitting.

---

## License

Yantra Framework is open-source software licensed under the [MIT License](LICENSE).
