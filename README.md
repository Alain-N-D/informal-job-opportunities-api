# Informal Job Opportunities Management API

A REST API for sharing local informal job openings and managing applications. It is built with PHP 8.2+, PDO, and MySQL/MariaDB and is designed to run in XAMPP.

## Problem and objectives

Informal and short-term job opportunities are often shared through scattered word-of-mouth or social channels. Job seekers can miss openings, and employers have no consistent way to receive or track applications.

This API provides a shared, searchable listing of informal jobs, lets employers manage their own listings, and gives job seekers a way to apply and track application status.

### Intended users

- **Job seekers:** browse openings, apply once per opening, see or withdraw their applications.
- **Employers:** publish and manage their own openings, review applications, and update application status.
- **Administrators:** manage all listings and applications using an account granted the `admin` role directly by an operator.

### Core requirements

- Register and authenticate users; public registration supports `job_seeker` and `employer` only.
- Create, read, update, and delete job listings with ownership checks.
- Browse and filter open jobs; apply to open jobs and manage application status.
- Validate inputs, return consistent JSON errors, and enforce role/ownership access.

## Technology and design

- PHP 8.2+ with PDO and native prepared statements.
- MySQL/MariaDB with InnoDB foreign keys and integrity constraints.
- Opaque bearer tokens are generated with a cryptographically secure random source. Only SHA-256 token hashes are persisted; tokens expire after the configured lifetime.
- Passwords use PHP `password_hash()` / `password_verify()`.
- All SQL values are passed as prepared-statement parameters.

### Data model

```mermaid
erDiagram
    USERS ||--o{ JOBS : posts
    USERS ||--o{ APPLICATIONS : submits
    JOBS ||--o{ APPLICATIONS : receives
    USERS ||--o{ API_TOKENS : owns
    USERS {
        bigint id PK
        string name
        string email UK
        string password_hash
        enum role
    }
    JOBS {
        bigint id PK
        bigint posted_by FK
        string title
        string location
        string employment_type
        decimal pay
        enum status
    }
    APPLICATIONS {
        bigint id PK
        bigint job_id FK
        bigint applicant_id FK
        text cover_letter
        enum status
    }
    API_TOKENS {
        bigint id PK
        bigint user_id FK
        string token_hash UK
        datetime expires_at
    }
```

The schema is in [`database/schema.sql`](database/schema.sql). Applications have a unique `(job_id, applicant_id)` constraint so an account cannot apply twice to the same job. Foreign keys cascade dependent records when a user or job is removed.

## Run locally with XAMPP

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Create the database and tables by importing `database/schema.sql` in phpMyAdmin, or from PowerShell:

   ```powershell
   C:\xampp\mysql\bin\mysql.exe -u root < database\schema.sql
   ```

3. Copy `.env.example` to `.env` and set the database values to match your local MySQL account. `.env` is intentionally excluded from source control and blocked from HTTP access.
4. Visit `http://localhost/informal_api/api/health`. A healthy response is `{"data":{"status":"ok"}}`.
5. To create an administrator, first register an employer, then promote that account using phpMyAdmin or a trusted database client:

   ```sql
   UPDATE users SET role = 'admin' WHERE email = 'admin@example.com';
   ```

   There is no public admin-registration route.

The API base URL is `http://localhost/informal_api/api`. Apache rewrite support (`mod_rewrite`) must be enabled for clean `/api/...` routes; alternatively, use the built-in server with `C:\xampp\php\php.exe -S 127.0.0.1:8000 index.php` from the project directory and use `http://127.0.0.1:8000/api`.

## Authentication and authorization

Register or log in to receive a bearer token. Send it on protected requests:

```http
Authorization: Bearer <token>
Content-Type: application/json
```

Tokens expire after `TOKEN_TTL_HOURS` (default 24; accepted range 1–720 hours) and are revoked by `POST /api/auth/logout`. Do not share tokens or commit the real `.env` file.

## Endpoint reference

The OpenAPI definition is in [`docs/openapi.yaml`](docs/openapi.yaml). Swagger UI loads that definition and lets you explore and try the endpoints:

- Local XAMPP: `http://localhost/informal_api/docs/`
- Railway: `https://informal-job-opportunities-api-production.up.railway.app/docs/`

In Swagger UI, choose a server from the server selector. Use **Try it out** to send a request. To call a protected endpoint, register and log in using the API, then select **Authorize** and enter the returned token. Swagger UI adds the `Bearer` prefix. Do not share screenshots containing passwords or tokens.

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/health` | Public | Check database connectivity |
| POST | `/api/auth/register` | Public | Create a job-seeker or employer account |
| POST | `/api/auth/login` | Public | Authenticate and receive a bearer token |
| POST | `/api/auth/logout` | Authenticated | Revoke the current token |
| GET | `/api/jobs` | Public | List open jobs; supports `q`, `location`, `status`, `limit`, `offset` |
| GET | `/api/jobs/{id}` | Public | Read one job |
| POST | `/api/jobs` | Employer/admin | Create a job |
| PATCH/PUT | `/api/jobs/{id}` | Owner/admin | Update a job |
| DELETE | `/api/jobs/{id}` | Owner/admin | Delete a job and its applications |
| POST | `/api/jobs/{id}/applications` | Job seeker | Apply to an open job |
| GET | `/api/applications` | Authenticated | List the caller's applications or applications to the caller's jobs |
| GET | `/api/applications/{id}` | Applicant, job owner, or admin | Read an application |
| PATCH/PUT | `/api/applications/{id}` | Job owner/admin | Update application status |
| DELETE | `/api/applications/{id}` | Applicant/admin | Withdraw/delete an application |

### Example requests and responses

Register:

```http
POST /api/auth/register
Content-Type: application/json

{"name":"Aline Uwase","email":"aline@example.com","password":"StrongPass123!","role":"job_seeker"}
```

```json
{
  "data": {
    "user": {
      "id": 12,
      "name": "Aline Uwase",
      "email": "aline@example.com",
      "role": "job_seeker",
      "created_at": "2026-01-15 10:30:00"
    }
  }
}
```

Create a job with an employer token:

```http
POST /api/jobs
Authorization: Bearer <token>
Content-Type: application/json

{"title":"Weekend market assistant","description":"Help vendors set up and serve customers at the Saturday market.","location":"Kigali","employment_type":"Part-time","pay":15000}
```

Validation errors use `422` and a field-keyed `details` object. Other common statuses are `200` (success), `201` (created), `400` (invalid JSON), `401` (missing/invalid token or credentials), `403` (insufficient permission), `404` (unknown resource), and `409` (duplicate email/application or closed job).

## Testing

Run PHP syntax checks on the API source files:

```powershell
Get-ChildItem src,index.php -Recurse -Filter *.php | ForEach-Object { C:\xampp\php\php.exe -l $_.FullName }
```

With the schema loaded and the API reachable, run the end-to-end smoke tests from PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\Smoke.ps1
```

By default the script tests `http://127.0.0.1:8000/api` and cleans up its generated accounts using the XAMPP MySQL client. Set `$env:API_BASE_URL` to test another local deployment URL or `$env:MYSQL_CLI` if the MySQL client is elsewhere. The script checks health, registration/login, duplicate protection, job search and ownership, application creation/status updates, authorization, and logout.

## Deployment checklist

The project includes a Railway-ready [`Dockerfile`](Dockerfile). Railway builds this image with PHP 8.2, PDO MySQL, `mbstring`, and Apache rewrite enabled; the entrypoint configures Apache to listen on Railway's injected `PORT`.

### Deploy this project to Railway

1. **Push the project to GitHub.** Create a private GitHub repository, open this folder in VS Code, initialize Git from Source Control if needed, commit the project files, and push to GitHub. Do not commit `.env`, passwords, or access tokens; the root `.gitignore` excludes local environment and Postman data. Railway deploys from a connected GitHub repository, so the repository must contain the root `Dockerfile`.
2. **Create a Railway project and deploy the repository.** In Railway, create a project, choose **Deploy from GitHub Repo**, and select the repository. Railway should detect the root `Dockerfile`.
3. **Add MySQL to the same Railway project.** On the project canvas choose **+ New → Database → MySQL** and wait until it is running. Leave the database private; the API connects over Railway's private network.
4. **Create the schema.** In Railway, open the MySQL service's **Database → Query** view and create the four tables from `database/schema.sql` in the selected database. This deployment uses Railway's default database, `railway`. The local schema file starts by creating and selecting `informal_jobs`; omit those two database-selection statements when creating tables in Railway's existing `railway` database. Keep database credentials private.
5. **Configure the API service variables.** In the API service's **Variables** tab, add:

   | Variable | Value |
   |---|---|
   | `DB_HOST` | `${{MySQL.MYSQLHOST}}` |
   | `DB_PORT` | `${{MySQL.MYSQLPORT}}` |
   | `DB_USER` | `${{MySQL.MYSQLUSER}}` |
   | `DB_PASSWORD` | `${{MySQL.MYSQLPASSWORD}}` |
   | `DB_NAME` | `railway` |
   | `TOKEN_TTL_HOURS` | `24` |

   Replace `MySQL` in the references with the exact Railway database service name if you named it differently. Railway resolves these references at runtime; do not make the database publicly accessible just to connect the API.
6. **Deploy and expose the API.** Apply the staged changes and redeploy. In the API service, open **Settings → Networking → Public Networking → Generate Domain**. Railway provides a public HTTPS domain after deployment succeeds.
7. **Verify it.** Open `https://informal-job-opportunities-api-production.up.railway.app/api/health` or send a GET request to that URL in Postman. Expect `200` and `{"data":{"status":"ok"}}`. The interactive API documentation is at `https://informal-job-opportunities-api-production.up.railway.app/docs/`. Use the Swagger UI server selector to choose the hosted API or a local server.

## Presentation and demonstration

Suggested demonstration sequence:

1. Describe how scattered informal job notices cause missed opportunities and explain the goals of a single searchable listing and application workflow.
2. Walk through the ERD and explain the user/job/application relationships, foreign keys, and the one-application-per-job constraint.
3. Show the public job search, register/log in as an employer and create a job, then register/log in as a job seeker and apply.
4. As the employer, update the application to `reviewed`; demonstrate that a different employer receives `403` when trying to edit the job.
5. Explain password hashing, hashed expiring bearer tokens, role/ownership checks, prepared SQL statements, validation, and environment-based database configuration.
6. Run the smoke-test script and show the health endpoint, then discuss deployment configuration and HTTPS.

Be prepared to explain why an administrator role is not publicly assignable, how duplicate applications are prevented at both API and database levels, and what must be configured before production deployment.
