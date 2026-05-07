#!/bin/sh
set -eu

MAGENTO_ROOT=/var/www/html
MODULE_ROOT=/opt/colibrix-module
ARCHIVE_PATH=/tmp/magento2.tar.gz
EXTRACT_DIR=/tmp/magento2-src

wait_for_mysql() {
    until mysqladmin ping --skip-ssl -h"${MYSQL_HOST}" -P"${MYSQL_PORT}" -u"${MYSQL_USER}" -p"${MYSQL_PASSWORD}" --silent; do
        sleep 3
    done
}

wait_for_opensearch() {
    until curl -fsS "http://${OPENSEARCH_HOST}:${OPENSEARCH_PORT}" >/dev/null 2>&1; do
        sleep 3
    done
}

bootstrap_magento_source() {
    if [ -f "${MAGENTO_ROOT}/app/etc/env.php" ] || [ -f "${MAGENTO_ROOT}/bin/magento" ]; then
        return
    fi

    rm -rf "${MAGENTO_ROOT:?}/"*
    mkdir -p "${MAGENTO_ROOT}" "${EXTRACT_DIR}"
    curl -fsSL "${MAGENTO_DIST_URL}" -o "${ARCHIVE_PATH}"
    tar -xzf "${ARCHIVE_PATH}" -C "${EXTRACT_DIR}" --strip-components=1
    cp -R "${EXTRACT_DIR}/." "${MAGENTO_ROOT}/"
}

install_dependencies() {
    if [ ! -f "${MAGENTO_ROOT}/vendor/autoload.php" ]; then
        cd "${MAGENTO_ROOT}"
        composer install --no-interaction --prefer-dist
    fi
}

overlay_module() {
    mkdir -p "${MAGENTO_ROOT}/app/code/Colibrix/Gateway"
    rsync -a --delete "${MODULE_ROOT}/" "${MAGENTO_ROOT}/app/code/Colibrix/Gateway/"
    chown -R www-data:www-data "${MAGENTO_ROOT}/app/code/Colibrix"
}

install_magento() {
    if [ -f "${MAGENTO_ROOT}/app/etc/env.php" ]; then
        return
    fi

    cd "${MAGENTO_ROOT}"
    php -d memory_limit=2G bin/magento setup:install \
        --base-url="${MAGENTO_BASE_URL}" \
        --backend-frontname="${MAGENTO_BACKEND_FRONTNAME}" \
        --db-host="${MYSQL_HOST}" \
        --db-name="${MYSQL_DATABASE}" \
        --db-user="${MYSQL_USER}" \
        --db-password="${MYSQL_PASSWORD}" \
        --search-engine=opensearch \
        --opensearch-host="${OPENSEARCH_HOST}" \
        --opensearch-port="${OPENSEARCH_PORT}" \
        --opensearch-index-prefix=magento2 \
        --opensearch-enable-auth=0 \
        --cache-backend=redis \
        --cache-backend-redis-server="${REDIS_HOST}" \
        --cache-backend-redis-port="${REDIS_PORT}" \
        --page-cache=redis \
        --page-cache-redis-server="${REDIS_HOST}" \
        --page-cache-redis-port="${REDIS_PORT}" \
        --session-save=files \
        --admin-firstname="${MAGENTO_ADMIN_FIRSTNAME}" \
        --admin-lastname="${MAGENTO_ADMIN_LASTNAME}" \
        --admin-email="${MAGENTO_ADMIN_EMAIL}" \
        --admin-user="${MAGENTO_ADMIN_USER}" \
        --admin-password="${MAGENTO_ADMIN_PASSWORD}" \
        --language="${MAGENTO_LANGUAGE}" \
        --currency="${MAGENTO_CURRENCY}" \
        --timezone="${MAGENTO_TIMEZONE}" \
        --use-rewrites=1 \
        --cleanup-database
}

enable_module() {
    cd "${MAGENTO_ROOT}"
    php -d memory_limit=2G bin/magento module:enable Colibrix_Gateway || true
    php -d memory_limit=2G bin/magento setup:upgrade
    php -d memory_limit=2G bin/magento cache:flush
    chown -R www-data:www-data "${MAGENTO_ROOT}"
}

wait_for_mysql
wait_for_opensearch
bootstrap_magento_source
install_dependencies
#overlay_module
install_magento
enable_module

exec apache2-foreground
