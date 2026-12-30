# MAAK

MAAK is a Symfony-based educational marketplace prototype. It brings together parents, teachers and administrators around a course catalogue, teacher profiles and role-specific dashboard areas.

> **Project status:** this repository contains a working application foundation and several demonstration workflows. Some marketplace and dashboard data is currently static/demo data; it should not be treated as a complete production e-learning platform yet.

## Contents

- [Technology stack](#technology-stack)
- [Implemented features](#implemented-features)
- [Roles and access](#roles-and-access)
- [Project structure](#project-structure)
- [Requirements](#requirements)
- [Installation after cloning](#installation-after-cloning)
- [Useful commands](#useful-commands)
- [Important notes](#important-notes)

## Technology stack

- **PHP:** 8.4 or newer
- **Framework:** Symfony 8.1
- **Database layer:** Doctrine ORM and Doctrine Migrations
- **Database:** PostgreSQL (the supplied migrations use PostgreSQL SQL syntax)
- **Templates:** Twig
- **Frontend assets:** Symfony AssetMapper / Importmap and Symfony UX Turbo
- **Styling:** SymfonyCasts Tailwind bundle
- **Mail:** Symfony Mailer

There is no separate Node/npm frontend build in the current Symfony application. Frontend assets are managed through Symfony's AssetMapper and the Tailwind bundle.

## Implemented features

### 1. Authentication and accounts

- Login using the user's email address and password.
- Logout with session invalidation.
- Password hashing through Symfony's password hasher.
- CSRF protection on the login form.
- Login throttling: up to 5 attempts per 15 minutes.
- Separate registration flows for **parents** and **teachers**.
- Acceptance of terms during registration.
- Account status and email-verification timestamp stored on the user.
- Email verification using one-time tokens.
- Forgot-password and reset-password workflows using one-time tokens.
- Tokens are stored as SHA-256 hashes, have an expiration time, and previous unused tokens for the same purpose are invalidated when a new token is issued.

Email verification tokens are configured with a 24-hour lifetime. Password-reset tokens are configured with a 1-hour lifetime. Email delivery depends on the `MAILER_DSN` configuration.

### 2. User roles and profiles

The application defines these roles:

| Role | Purpose | Profile information |
|---|---|---|
| `ROLE_PARENT` | Parent account | First name, last name, phone, preferred language, maximum number of students and optional address |
| `ROLE_TEACHER` | Teacher account | First name, last name, phone, university, field of study, academic degree, bio and verification information |
| `ROLE_ADMIN` | Administrator account | Display name, MFA settings and super-administrator flag |

The `User` entity stores authentication and account information (email, roles, password hash, status and timestamps). Names and role-specific information belong to the corresponding profile entity, not to `User`.

Each profile is associated with a `User` through a one-to-one relationship. User tokens are associated with a user through a many-to-one relationship.

**Administrator registration is not exposed.** The public registration forms are for parents and teachers. An administrator account must be provisioned by an authorized setup process (for example, a controlled database migration/seed) and can then sign in through the normal login page.

### 3. Role-based dashboards

After authentication, `/dashboard` redirects the user according to their role:

- Parent: `/parent/dashboard`
- Teacher: `/teacher/dashboard`
- Administrator: `/admin/dashboard`

The dashboard routes are protected with role checks. The current source groups these dashboard actions in `DashboardController` and renders the role/section views through `templates/dashboard/index.html.twig`.

Dashboard navigation includes demonstration sections:

- **Parent:** children, courses, orders, notifications, profile and settings.
- **Teacher:** courses, notifications, profile, sales, students and settings.
- **Administrator:** audit logs, categories, courses, orders, payments, reports, school levels, settings, subjects and users, plus pending-course review routes.

The teacher course-creation page currently validates the CSRF token but does **not** persist a course. It displays a demo flash message instead.

### 4. Public course catalogue

The public-facing pages include:

- Home page.
- Course catalogue with course details.
- Public teacher profile pages.
- About page.
- Checkout, payment-status and learning-page routes.

The current `MarketplaceCatalog` service supplies sample course, lesson, subject and teacher data from PHP arrays. These catalogue entries are demonstration content and are not yet loaded from persistent Course/Section/Lesson database entities.

## Project structure

```text
maak/
├── config/
│   └── packages/          # Symfony, Doctrine, Security, Mailer, Twig configuration
├── migrations/            # Doctrine database migrations
├── src/
│   ├── Controller/        # Home, marketplace, security and dashboard controllers
│   ├── Entity/            # User, role profiles and user tokens
│   ├── Enum/              # Roles, account status, token purpose and verification status
│   ├── Form/              # Parent/teacher registration and password forms
│   ├── Repository/        # Doctrine repositories
│   └── Service/           # Marketplace catalogue and token/email workflows
├── templates/
│   ├── catalogue/
│   ├── components/
│   ├── dashboard/
│   ├── home/
│   ├── pages/
│   ├── security/
│   └── teachers/
├── assets/                # Frontend assets (if present in the checkout)
├── public/                # Web entry point and public files
├── .env                   # Default environment configuration
└── composer.json
```

## Requirements

Install the following before setting up the project:

- PHP **8.4+**
- Composer 2
- PostgreSQL (a version supported by your local Doctrine DBAL installation)
- PHP extensions required by Symfony and the packages in `composer.json`, including `ctype` and `iconv`
- Symfony CLI (recommended, but optional)

Check your versions:

```bash
php -v
composer --version
```

## Installation after cloning

The commands below assume that the repository directory is named `maak` and that PostgreSQL is running.

### 1. Clone the repository

```bash
git clone <REPOSITORY_URL>
cd maak
```

Replace `<REPOSITORY_URL>` with the Git repository URL.

### 2. Configure environment variables

Create a local environment override:

**Windows PowerShell**
```powershell
Copy-Item .env .env.local
```

**Linux / macOS**
```bash
cp .env .env.local
```

Edit `.env.local` and configure at least:

```dotenv
APP_ENV=dev
APP_SECRET=replace_with_a_long_random_secret
DATABASE_URL="postgresql://DB_USER:DB_PASSWORD@127.0.0.1:5432/maak_db?serverVersion=16&charset=utf8"
MAILER_FROM="no-reply@example.test"
MAILER_DSN="null://null"
```

- Replace the database username, password and database name with your local PostgreSQL values.
- Adjust `serverVersion` to the PostgreSQL version installed on your machine.
- `null://null` disables actual email delivery. Use a real SMTP DSN or a local mail-catcher DSN to test email verification and password reset end-to-end.
- Do not commit `.env.local` or real credentials to Git.

Create the PostgreSQL database named in `DATABASE_URL`, or let Doctrine create it in the next step.

### 3. Install PHP dependencies

```bash
composer install
```

Composer's project scripts run Symfony auto-scripts, including cache clearing and the configured asset/importmap installation tasks.

### 4. Create the database

```bash
php bin/console doctrine:database:create
```

If the database already exists, Doctrine may report that; continue only after confirming that `DATABASE_URL` points to the intended development database.

### 5. Run database migrations

```bash
php bin/console doctrine:migrations:migrate
```

Review the migration confirmation before accepting schema changes. These migrations are intended to initialize a fresh database. If you are connecting to an existing database whose tables were created manually or by partially executed migrations, inspect the migration status and schema first rather than dropping tables or blindly rerunning migrations.

### 6. Build frontend assets

The project uses Symfony's Tailwind bundle and AssetMapper. Run:

```bash
php bin/console tailwind:build
php bin/console asset-map:compile
```

For development, Tailwind's watch mode can be used in a separate terminal if desired:

```bash
php bin/console tailwind:build --watch
```

### 7. Start the application

With Symfony CLI:

```bash
symfony server:start
```

Then open the local URL printed by Symfony CLI (usually `https://127.0.0.1:8000` or `http://127.0.0.1:8000`).

Alternatively, use PHP's built-in server for a basic local run:

```bash
php -S 127.0.0.1:8000 -t public
```

Open `http://127.0.0.1:8000`.

## Quick setup command sequence

After cloning and configuring `.env.local`, the usual setup sequence is:

```bash
composer install
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
php bin/console tailwind:build
php bin/console asset-map:compile
symfony server:start
```

Run the commands from the project root (the directory containing `composer.json`).

## Useful commands

```bash
# Clear Symfony cache
php bin/console cache:clear

# List routes
php bin/console debug:router

# Check Doctrine mapping
php bin/console doctrine:schema:validate

# Show migration status
php bin/console doctrine:migrations:status

# List migrations
php bin/console doctrine:migrations:list

# Run migrations
php bin/console doctrine:migrations:migrate

# Validate Twig templates
php bin/console lint:twig templates

# Validate the Symfony service container
php bin/console lint:container
```

## Important notes

1. **Create an administrator securely.** There is no administrator sign-up page. Provision the administrator account and its `AdminProfile` through a controlled migration or setup script. Use a password hash generated by Symfony; never store a plaintext password in a migration.
2. **Email needs configuration.** Verification and password-reset emails will not reach an inbox until `MAILER_DSN` and `MAILER_FROM` are configured correctly.
3. **Demo catalogue data is static.** Course and teacher catalogue records currently come from `MarketplaceCatalog`; checkout/payment/learning pages should be treated as prototype flows until connected to real persistence and payment services.
4. **Course creation is not persisted yet.** The teacher course form currently demonstrates the UI/CSRF flow only.
5. **Use a fresh development database for initial setup.** Do not drop tables to resolve migration errors without first checking the schema and Doctrine migration history.
6. **Production hardening is still required.** Configure production secrets and mail transport, review account lifecycle and authorization rules, enable appropriate MFA for administrators, and complete automated tests before deployment.
The project is currently marked as `proprietary` in `composer.json`. Do not assume that it is open-source or redistribute it under another license without the project owner's permission.



## Phase 3: catalogue, orders, payments, enrollments and reviews
## What's included
- New entities: Order, OrderItem, Enrollment, Review (+ migration, 4 tables)
- Order statuses PENDING / PAID / FAILED / REFUNDED
- CheckoutService and a simulated payment gateway
- Real checkout, payment and review routes (PurchaseController, parents only)
- Catalogue search, filters (subject, level, language, price) and sorting done in SQL
- Course page: real ratings, approved reviews only, "You own this course" / "Write a review"
- CourseResourceVoter: free previews for everyone, all lessons for enrolled parents
- Parent dashboard: My Courses and Orders now use real data
- Admin Orders page uses the real order table, with refunds (access is removed)
- 8 tests for the checkout service

## After merging
Run on both databases:
php bin/console doctrine:migrations:migrate
php bin/console doctrine:migrations:migrate --env=test --no-interaction

## Notes for the team
- Admin Reviews page is not built yet: Review has approve()/reject() and ReviewRepository::findForModeration().
- Phase 4: Enrollment has no link to Student yet. The "Start learning" button was removed from the payment success page until /learn uses real courses.
- I changed the app_course_show route in MarketplaceController. Phase 4 also edits this file: possible merge conflict.
