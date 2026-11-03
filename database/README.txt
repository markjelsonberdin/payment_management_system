SMS 2 – Database & Security Adoption
====================================

1. Start Apache + MySQL (XAMPP)
2. Create an empty database, then import database/pms_core_schema.sql into it.
   It holds the users, roles, and login tables for the Payment system.
3. Create the first MIS Admin from database/pms_core_first_admin.example.sql.
4. Point the app at the database with SMS2_DB_DATABASE, or DB_NAME in config/local.php.
5. Sign in as MIS Admin. Add Payment staff in Payment Users.

Settings:
  Security and email defaults are in pms_core_schema.sql. There is no settings page.
  Email also needs the smtp_username and smtp_password rows. Copy both from the
  current database when moving, and keep the same encryption key. They are private,
  so they are not in this repository.

Audit log:
  activity_logs is append-only: triggers in pms_core_schema.sql block UPDATE and DELETE.
  For a database created before these triggers, see pms_core_audit_append_only.sql.

What install creates:
  - roles, role_permissions, system_settings, empty users table

What install does NOT create:
  - demo logins / sample users
