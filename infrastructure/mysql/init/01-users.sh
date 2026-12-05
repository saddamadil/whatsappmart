#!/bin/bash
# Runs once, when the MySQL data volume is first created.
# The application user gets only the privileges Laravel needs (data + schema migrations),
# not GRANT, FILE, PROCESS or SUPER. A separate read-only user is used for backups.
set -euo pipefail

mysql -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
CREATE USER IF NOT EXISTS '${DB_USERNAME}'@'%' IDENTIFIED BY '${DB_PASSWORD}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE TEMPORARY TABLES, LOCK TABLES
  ON \`${DB_DATABASE}\`.* TO '${DB_USERNAME}'@'%';

CREATE USER IF NOT EXISTS '${DB_BACKUP_USERNAME}'@'%' IDENTIFIED BY '${DB_BACKUP_PASSWORD}';
GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT ON \`${DB_DATABASE}\`.* TO '${DB_BACKUP_USERNAME}'@'%';
GRANT PROCESS ON *.* TO '${DB_BACKUP_USERNAME}'@'%';

FLUSH PRIVILEGES;
SQL
