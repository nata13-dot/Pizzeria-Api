#!/bin/sh
# Pizzería v1 · Respaldo completo antes de borrar las tablas.
# Uso (en el servidor):  sh 01_respaldo_v1.sh NOMBRE_BD USUARIO
# Pide la contraseña de MariaDB y deja un archivo .sql.gz junto a este script.
set -eu

DB="${1:?Falta el nombre de la base de datos. Uso: sh 01_respaldo_v1.sh NOMBRE_BD USUARIO}"
USER="${2:?Falta el usuario de MariaDB. Uso: sh 01_respaldo_v1.sh NOMBRE_BD USUARIO}"
OUT="respaldo_v1_${DB}_$(date +%Y%m%d_%H%M%S).sql.gz"

DUMP=$(command -v mariadb-dump || command -v mysqldump || true)
if [ -z "$DUMP" ]; then
  echo "No se encontró mariadb-dump ni mysqldump en este servidor." >&2
  exit 1
fi

"$DUMP" --user="$USER" --password --single-transaction --routines --triggers \
  --default-character-set=utf8mb4 "$DB" | gzip > "$OUT"

# Un respaldo vacío o truncado no sirve: lo comprobamos.
if ! gzip -t "$OUT" || [ "$(gzip -dc "$OUT" | grep -c '^CREATE TABLE')" -eq 0 ]; then
  echo "El respaldo $OUT está vacío o dañado. NO borres las tablas." >&2
  exit 1
fi

echo "Respaldo listo: $OUT ($(du -h "$OUT" | cut -f1), $(gzip -dc "$OUT" | grep -c '^CREATE TABLE') tablas)."
echo "Cópialo fuera del servidor antes de continuar."
