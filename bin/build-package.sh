#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MODULE_DIR="${ROOT_DIR}/src/app/code/Colibrix/Gateway"
BUILD_DIR="${ROOT_DIR}/build"
STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/colibrix-magento-build.XXXXXX")"

cleanup() {
  rm -rf "${STAGING_DIR}"
}
trap cleanup EXIT

VERSION="$(sed -n 's/^[[:space:]]*"version":[[:space:]]*"\([^"]*\)".*$/\1/p' "${MODULE_DIR}/composer.json" | head -n 1)"

if [[ -z "${VERSION}" ]]; then
  printf 'The version field is missing in %s\n' "${MODULE_DIR}/composer.json" >&2
  exit 1
fi

ARCHIVE_PATH="${BUILD_DIR}/colibrix-gateway-${VERSION}.zip"

cp -R "${MODULE_DIR}/." "${STAGING_DIR}/"
rm -rf "${STAGING_DIR}/Test"
find "${STAGING_DIR}" -name '.DS_Store' -delete

REQUIRED_PATHS=(
  "registration.php"
  "composer.json"
  "etc/module.xml"
  "etc/config.xml"
  "etc/db_schema.xml"
  "etc/adminhtml/system.xml"
  "Controller/Payment/Start.php"
  "Controller/Payment/Webhook.php"
  "Helper/Data.php"
  "Model/Api/Client.php"
)

for path in "${REQUIRED_PATHS[@]}"; do
  if [[ ! -f "${STAGING_DIR}/${path}" ]]; then
    printf 'Required module file is missing: %s\n' "${path}" >&2
    exit 1
  fi
done

find "${STAGING_DIR}" -exec touch -t 202001010000.00 {} +

mkdir -p "${BUILD_DIR}"
rm -f "${ARCHIVE_PATH}"
(
  cd "${STAGING_DIR}"
  COPYFILE_DISABLE=1 zip -X -q -r "${ARCHIVE_PATH}" .
)

if unzip -Z1 "${ARCHIVE_PATH}" | grep -q '^Test/'; then
  printf 'The archive must not contain Test/\n' >&2
  exit 1
fi

printf 'Built %s\n' "${ARCHIVE_PATH}"
