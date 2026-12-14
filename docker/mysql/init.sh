#!/bin/bash
set -e

mysql -uroot -p"${MYSQL_ROOT_PASSWORD}" <<-EOSQL
    CREATE DATABASE IF NOT EXISTS order_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE IF NOT EXISTS inventory_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE IF NOT EXISTS payment_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE IF NOT EXISTS notification_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

    GRANT ALL PRIVILEGES ON order_db.* TO '${MYSQL_USER}'@'%';
    GRANT ALL PRIVILEGES ON inventory_db.* TO '${MYSQL_USER}'@'%';
    GRANT ALL PRIVILEGES ON payment_db.* TO '${MYSQL_USER}'@'%';
    GRANT ALL PRIVILEGES ON notification_db.* TO '${MYSQL_USER}'@'%';
    FLUSH PRIVILEGES;
EOSQL
