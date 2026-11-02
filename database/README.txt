SMS 2 – Database & Security Adoption
====================================

1. Start Apache + MySQL (XAMPP)
2. Create an empty database, then import database/pms_core_schema.sql into it.
   It holds the users, roles, and login tables for the Payment system.
3. Create the first MIS Admin from database/pms_core_first_admin.example.sql.
4. Point the app at the database with SMS2_DB_DATABASE, or DB_NAME in config/local.php.
5. Sign in as MIS Admin. Add Payment staff in Payment Users.

What install creates:
  - roles, role_permissions, system_settings, empty users table

What install does NOT create:
  - demo logins / sample users
