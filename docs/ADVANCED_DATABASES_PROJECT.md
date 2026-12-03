# LeaveSync — Advanced Database Systems Project

**Course:** Advanced Database Systems (PfC5108-B)  
**Project:** Database Systems Project  
**System:** LeaveSync HRIS / Leave Management System  
**Database:** `leavesync` (MySQL, InnoDB, `utf8mb4`)

## 1. System overview

LeaveSync is a web-based human-resources and leave-management system. Employees
submit leave requests and track their balances; managers and HR review requests
through an approval workflow; administrators manage users, policies, and leave
types. The application also records audit activity and supports authentication
and approval security features.

The database is central to the system: it stores employee accounts, leave
requests and balances, approval assignments, policy configuration, and the
history needed to review system activity.

## 2. Database overview and integration

The application connects to MySQL through the PHP `mysqli` extension. Database
credentials are read from the application environment. Application queries use
prepared statements through `Database::query()`; the schema uses InnoDB foreign
keys, unique constraints, and indexes.

The complete, executable schema is
[`../src/database/schema.sql`](../src/database/schema.sql). Apply it to a
database named `leavesync` as described in [`../SETUP.md`](../SETUP.md). For an
existing deployment, check the applicable migration scripts in
[`../src/database/`](../src/database/).

Database-backed operations are exposed through the application APIs, including
leave-request creation, listing, updating, cancellation, approvals, balances,
and leave-type lookup in [`../api/leave_requests.php`](../api/leave_requests.php).
The HRIS read API provides paginated employee, leave-request, leave-balance, and
leave-type queries in [`../api/hris.php`](../api/hris.php).

## 3. Table inventory and data dictionary

The following inventory describes the tables in the current base schema. `PK`
means primary key; `FK` identifies foreign-key relationships. Full nullability,
defaults, lengths, indexes, and storage options are defined in
[`../src/database/schema.sql`](../src/database/schema.sql).

| Table | Purpose and principal fields | Primary and foreign keys |
|---|---|---|
| `users` | User account, organization, role, activation, and public-key data: `id`, `username`, `email`, `password_hash`, `full_name`, `department`, `position`, `gender`, `supervisor_id`, `backup_approver_id`, `role`, `is_active`, `device_fingerprint`, `profile_picture_url`, `public_key`, `password_set`, `deleted_at`, timestamps. | PK `id`; unique `username`, `email`; self-referencing FKs `supervisor_id`, `backup_approver_id` → `users.id`. |
| `employee_profile_details` | Optional personal/contact details: `user_id`, `nickname`, `contact_number`, `address`, `date_of_birth`, `civil_status`, emergency-contact fields, `updated_at`. | PK/FK `user_id` → `users.id`. |
| `user_id_sequence` | Stores the next application-assigned user ID: `id`, `next_id`. | PK `id`. |
| `mfa_secrets` | MFA secret, backup codes, and enablement status: `id`, `user_id`, `secret`, `backup_codes`, `is_enabled`, timestamps. | PK `id`; unique FK `user_id` → `users.id`. |
| `device_fingerprints` | Known device identity and trust information: `id`, `user_id`, `fingerprint_hash`, `device_info`, `ip_address`, `browser_info`, `is_trusted`, usage and creation timestamps. | PK `id`; FK `user_id` → `users.id`. |
| `sessions` | Session token hashes, device association, expiry, and creation time: `id`, `user_id`, `token_hash`, `device_id`, `ip_address`, `expires_at`, `created_at`. | PK `id`; unique `token_hash`; FKs `user_id` → `users.id`, `device_id` → `device_fingerprints.id`. |
| `leave_types` | Leave catalog: `id`, `name`, `description`, `days_per_year`, `is_paid`, `requires_documentation`, timestamps. | PK `id`. |
| `leave_requests` | Request details and workflow state: `id`, `user_id`, `leave_type_id`, `start_date`, `end_date`, `number_of_days`, `reason`, `status`, `supervisor_status`, `hr_status`, `manager_id`, `assigned_supervisor_id`, comments, `hr_id`, signature fields, timestamps. | PK `id`; FKs to `users.id` for requester and approvers, and `leave_types.id` for type. |
| `audit_log` | Actor, action, entity reference, old/new JSON values, request/device metadata, timestamp: `id`, `user_id`, `action`, `entity_type`, `entity_id`, `old_values`, `new_values`, `ip_address`, `device_fingerprint`, `created_at`. | PK `id`; nullable FK `user_id` → `users.id`. |
| `digital_signatures` | Signature evidence: `id`, `document_id`, `document_type`, `signer_id`, `signature_hash`, `certificate_data`, `timestamp`, `is_valid`, `created_at`. | PK `id`; FK `signer_id` → `users.id`. `document_id` is a polymorphic reference and is not constrained to one table. |
| `device_change_requests` | Requests to approve a new device: `id`, `user_id`, fingerprint/device/network fields, `status`, request/resolution times, `resolved_by`, `assigned_approver_id`. | PK `id`; FKs to `users.id` for requester and approvers. |
| `leave_balances` | Per-user, per-leave-type balance counters: `id`, `user_id`, `leave_type_id`, `total_days`, `used_days`, `pending_days`, `balance`, `fiscal_year`, timestamps. | PK `id`; unique (`user_id`, `leave_type_id`); FKs to `users.id` and `leave_types.id`. |
| `hris_api_rate_limit` | Shared HRIS API rate-limit window and request count: `id`, `window_start`, `request_count`. | PK `id`. |
| `notifications` | User-facing messages and read state: `id`, `user_id`, `title`, `message`, `notification_type`, related entity fields, `is_read`, `created_at`, `read_at`. | PK `id`; FK `user_id` → `users.id`. |
| `app_settings` | Configurable application settings: `setting_key`, `setting_value`, `updated_by`, `updated_at`. | PK `setting_key`; nullable FK `updated_by` → `users.id`. |
| `role_permissions` | Permission grants by role: `role`, `permission`, `granted`, `updated_by`, `updated_at`. | Composite PK (`role`, `permission`); nullable FK `updated_by` → `users.id`. |
| `leave_policies` | Leave rules by leave type, department, gender, and fiscal year: `id`, `leave_type_id`, `department`, `gender`, `fiscal_year`, `days_per_year`, approval/routing fields, `is_active`, creator/updater IDs, timestamps. | PK `id`; FKs to `leave_types.id` and `users.id`; composite lookup index. |
| `approval_escalations` | Escalation history and resolution: `id`, `leave_request_id`, `from_user_id`, `to_user_id`, `reason`, `status`, `created_at`, `resolved_at`. | PK `id`; FKs to `leave_requests.id` and `users.id`. |
| `webauthn_credentials` | Passkey credential and public-key metadata: `id`, `user_id`, `credential_id`, `public_key`, attestation/device fields, `sign_count`, timestamps. | PK `id`; unique `credential_id`; FK `user_id` → `users.id`. |
| `webauthn_challenges` | Expiring authentication/approval challenge and context: `id`, `user_id`, `challenge`, `purpose`, `context_type`, `context_id`, `expires_at`, `created_at`. | PK `id`; FK `user_id` → `users.id`. |
| `leave_attachments` | Supporting document metadata and bytes: `id`, `leave_request_id`, `user_id`, `original_name`, `mime_type`, `file_size`, `file_data`, `created_at`. | PK `id`; FKs to `leave_requests.id` and `users.id`. |

### Core table structures

These are the central entities in the leave-management workflow. The complete
definitions—including indexes, defaults, and all remaining fields—are in the
schema file linked above.

```sql
CREATE TABLE leave_types (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(50) NOT NULL,
    description TEXT,
    days_per_year INT NOT NULL,
    is_paid BOOLEAN DEFAULT TRUE,
    requires_documentation BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE leave_balances (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    leave_type_id INT NOT NULL,
    total_days DECIMAL(6, 2),
    used_days DECIMAL(6, 2) DEFAULT 0,
    pending_days DECIMAL(6, 2) DEFAULT 0,
    balance DECIMAL(6, 2),
    fiscal_year INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (leave_type_id) REFERENCES leave_types(id),
    UNIQUE KEY unique_user_leave_type (user_id, leave_type_id),
    INDEX idx_fiscal_year (fiscal_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

`leave_requests` also uses foreign keys to the requester, leave-type catalog,
and approval users; status columns use `ENUM` values to constrain workflow
states. Date, status, role, and lookup columns have indexes to support common
filters and joins. See the canonical schema rather than this excerpt for the
full request-table definition.

## 4. ERD and relationships

The diagram focuses on workflow and policy data. The user-to-user reporting
relationship is shown as a self-reference. Other authentication, notification,
and audit tables also reference `users`; see the data dictionary for those
relationships.

```mermaid
erDiagram
    USERS ||--o{ USERS : supervises
    USERS ||--o| EMPLOYEE_PROFILE_DETAILS : has_profile
    USERS ||--o{ LEAVE_REQUESTS : submits
    LEAVE_TYPES ||--o{ LEAVE_REQUESTS : classifies
    USERS o|--o{ LEAVE_REQUESTS : assigned_approver
    USERS ||--o{ LEAVE_BALANCES : owns
    LEAVE_TYPES ||--o{ LEAVE_BALANCES : balance_for
    LEAVE_TYPES ||--o{ LEAVE_POLICIES : governed_by
    LEAVE_REQUESTS ||--o{ LEAVE_ATTACHMENTS : includes
    USERS ||--o{ LEAVE_ATTACHMENTS : uploads
    LEAVE_REQUESTS ||--o{ APPROVAL_ESCALATIONS : escalated_as
    USERS ||--o{ APPROVAL_ESCALATIONS : receives
    USERS ||--o{ DIGITAL_SIGNATURES : signs

    USERS {
        int id PK
        string username UK
        string email UK
        int supervisor_id FK
        int backup_approver_id FK
        enum role
    }
    EMPLOYEE_PROFILE_DETAILS {
        int user_id PK, FK
        string contact_number
        date date_of_birth
    }
    LEAVE_TYPES {
        int id PK
        string name
        int days_per_year
    }
    LEAVE_REQUESTS {
        int id PK
        int user_id FK
        int leave_type_id FK
        int assigned_supervisor_id FK
        date start_date
        date end_date
        enum status
    }
    LEAVE_BALANCES {
        int id PK
        int user_id FK
        int leave_type_id FK
        decimal balance
        int fiscal_year
    }
    LEAVE_POLICIES {
        int id PK
        int leave_type_id FK
        int fiscal_year
        decimal days_per_year
    }
    LEAVE_ATTACHMENTS {
        int id PK
        int leave_request_id FK
        int user_id FK
    }
    APPROVAL_ESCALATIONS {
        int id PK
        int leave_request_id FK
        int from_user_id FK
        int to_user_id FK
    }
    DIGITAL_SIGNATURES {
        int id PK
        int signer_id FK
        int document_id
    }
```

Cardinality summary:

- One user can submit zero or many requests; each request has one requester.
- One leave type can classify zero or many requests; each request references one
  leave type.
- A user has at most one profile-details row. Each profile row belongs to one
  user.
- A user can have multiple leave-balance rows, one per leave type under the
  current unique constraint.
- A request can have multiple attachments and escalation records.
- Approver and escalation relationships are optional where the corresponding
  foreign key is nullable.

## 5. Normalization

- **First normal form (1NF):** table rows have primary keys and ordinary
  attributes hold single values. JSON columns are limited to naturally
  semi-structured data such as device details and backup codes.
- **Second normal form (2NF):** non-key permission attributes depend on the
  complete (`role`, `permission`) key in `role_permissions`; lookup/catalog
  details are not repeated on each leave request.
- **Third normal form (3NF):** employee profile details, leave-type definitions,
  user accounts, leave requests, and policy rules are separated into entities.
  Requests store foreign keys rather than repeating employee and leave-type
  descriptions.
- `leave_balances` stores operational counters (`balance`, `used_days`, and
  `pending_days`) for quick lookups. These are maintained values rather than
  immutable facts; application workflows update them along with request state.
  Their consistency must therefore be verified during testing and demos.

## 6. SQL implementation and sample queries

### CRUD demonstration

Run this example against a development database and replace `@demo_user_id`
with the ID of an existing test user. It creates a temporary notification,
reads it, updates it, and deletes that same row. The transaction is rolled back
so it does not leave demonstration data behind.

```sql
SET @demo_user_id = 1; -- Replace with an existing test user's ID.
START TRANSACTION;

INSERT INTO notifications (user_id, title, message, notification_type)
VALUES (@demo_user_id, 'Database demo', 'Temporary CRUD test row', 'system');
SET @demo_notification_id = LAST_INSERT_ID();

-- SELECT
SELECT id, user_id, title, is_read, created_at
FROM notifications
WHERE id = @demo_notification_id AND user_id = @demo_user_id;

-- UPDATE
UPDATE notifications
SET is_read = TRUE, read_at = CURRENT_TIMESTAMP
WHERE id = @demo_notification_id AND user_id = @demo_user_id;

-- DELETE (limited to the temporary row created above)
DELETE FROM notifications
WHERE id = @demo_notification_id AND user_id = @demo_user_id;

ROLLBACK;

-- Confirm that the temporary row was not retained.
SELECT COUNT(*) AS remaining_demo_rows
FROM notifications
WHERE id = @demo_notification_id AND user_id = @demo_user_id;
```

In normal use, leave requests are created through the authenticated application
API, which validates the dates, leave type, overlap, device trust, and available
balance before writing the request. Users cancel eligible requests rather than
physically deleting workflow history.

### Meaningful queries

Pending approvals with requester and leave-type names:

```sql
SELECT lr.id, u.full_name AS employee, lt.name AS leave_type,
       lr.start_date, lr.end_date, lr.number_of_days,
       lr.supervisor_status, lr.hr_status
FROM leave_requests AS lr
JOIN users AS u ON u.id = lr.user_id
JOIN leave_types AS lt ON lt.id = lr.leave_type_id
WHERE lr.status = 'pending'
ORDER BY lr.created_at ASC;
```

Remaining leave balances for one employee:

```sql
SELECT lt.name AS leave_type, lb.fiscal_year,
       lb.total_days, lb.used_days, lb.pending_days, lb.balance
FROM leave_balances AS lb
JOIN leave_types AS lt ON lt.id = lb.leave_type_id
WHERE lb.user_id = ? AND lb.fiscal_year = ?
ORDER BY lt.name;
```

Approved leave days by department and leave type:

```sql
SELECT u.department, lt.name AS leave_type,
       SUM(lr.number_of_days) AS approved_days
FROM leave_requests AS lr
JOIN users AS u ON u.id = lr.user_id
JOIN leave_types AS lt ON lt.id = lr.leave_type_id
WHERE lr.status = 'approved'
  AND lr.start_date >= ? AND lr.end_date <= ?
GROUP BY u.department, lt.name
ORDER BY u.department, lt.name;
```

The `?` markers in application queries are bound parameters, not string
concatenation.

## 7. Advanced database feature: transaction

The application uses a MySQL transaction when updating a request's schedule and
its associated leave-balance reservations. If the leave type or dates change,
the old reservation is released, the new reservation is made, and the request
is updated in the same transaction. The application commits when all writes
succeed and rolls back if an exception occurs. This prevents a failed update
from leaving the request and its balance counters out of sync.

The implementation is in the request-update path of
[`../api/leave_requests.php`](../api/leave_requests.php): it calls
`begin_transaction()`, updates `leave_balances` when required, updates
`leave_requests`, then calls `commit()`; the exception path calls `rollback()`.
This is the advanced feature to demonstrate. A separate, destructive
maintenance procedure also illustrates transactions and an SQL exception
handler in [`../src/database/reset_registered_users.sql`](../src/database/reset_registered_users.sql);
it is **not** needed for the classroom demonstration and must not be run on
production data.

## 8. Database integration and evidence checklist

The database connection and prepared-query helper are implemented in
[`../src/database/Database.php`](../src/database/Database.php). Application
integration can be demonstrated by signing in as a test employee, creating a
request, and then showing the corresponding request and balance rows in MySQL.
The repository includes database-focused tests; for example,
[`../tests/hris_mysql_test.php`](../tests/hris_mysql_test.php) requires a
separate test database named `hris_test` and is skipped unless explicitly
enabled.

Capture screenshots from the actual local/test environment before submission:

1. MySQL Workbench (or equivalent) showing the schema and table list.
2. The ERD, showing primary keys, foreign keys, and cardinalities.
3. The CRUD demonstration before and after each operation, including the final
   rollback.
4. The application showing a submitted request and its database row/balance
   effect.
5. The transaction demonstration showing successful commit behavior and a
   controlled failure/rollback in a disposable test database.

Use synthetic test accounts and leave data in screenshots. Do not include
passwords, authentication tokens, MFA secrets, employee personal information,
or production records.

## 9. Setup and presentation sequence

1. Create the `leavesync` database and apply `src/database/schema.sql`.
2. Configure database connection values in the local environment and start the
   PHP application as described in `SETUP.md`.
3. Create or activate a test employee and ensure that account has a
   `leave_balances` row for a seeded leave type.
4. Demonstrate the application request workflow and the SQL queries above.
5. Show the transaction's related request/balance updates and explain
   commit/rollback.
6. Collect the screenshots listed in section 8 and present this paper with the
   schema script.
