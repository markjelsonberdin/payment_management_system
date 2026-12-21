#!/bin/sh
set -eu

CORE_DB="${SMS2_CORE_DB_NAME:-pms_core_db}"
PAY_DB="${MARIADB_DATABASE:-payment_db}"
APP_USER="${MARIADB_USER:-sms2_local}"

mariadb --protocol=socket -uroot -p"${MARIADB_ROOT_PASSWORD}" <<-EOSQL
    CREATE DATABASE IF NOT EXISTS \`${CORE_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE IF NOT EXISTS \`${PAY_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON \`${CORE_DB}\`.* TO '${APP_USER}'@'%';
    GRANT ALL PRIVILEGES ON \`${PAY_DB}\`.* TO '${APP_USER}'@'%';
    FLUSH PRIVILEGES;
EOSQL

mariadb --protocol=socket -uroot -p"${MARIADB_ROOT_PASSWORD}" "${CORE_DB}" < /docker-entrypoint-schemas/pms_core_schema.sql
mariadb --protocol=socket -uroot -p"${MARIADB_ROOT_PASSWORD}" "${PAY_DB}" < /docker-entrypoint-schemas/staging_payment_schema.sql
