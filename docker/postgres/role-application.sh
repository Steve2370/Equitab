#!/bin/sh
# Crée (ou met à jour) le rôle limité utilisé par l'application Equitab.
#
# Le compte POSTGRES_USER (equitab) est superutilisateur : il reste réservé aux
# migrations. L'application se connecte avec DB_APP_USER, qui ne peut que lire
# et écrire les données (pas de DDL, pas de COPY ... PROGRAM, pas de lecture de
# fichiers du serveur).
#
# Utilisation, depuis le dossier du projet, base démarrée :
#   DB_APP_USER=equitab_app DB_APP_PASSWORD='…' sh docker/postgres/role-application.sh
# Puis, dans .env : DB_USERNAME=equitab_app et DB_PASSWORD=<le même mot de passe>,
# et lancer les migrations avec le compte propriétaire :
#   docker compose exec -e DB_USERNAME=equitab -e DB_PASSWORD="$DB_OWNER_PASSWORD" app php artisan migrate --force
set -eu

: "${DB_APP_USER:=equitab_app}"
: "${DB_APP_PASSWORD:?Définissez DB_APP_PASSWORD (mot de passe du rôle applicatif).}"
: "${DB_DATABASE:=equitab}"
: "${DB_OWNER:=equitab}"

case "$DB_APP_USER" in
    *[!a-z0-9_]*|'') echo "DB_APP_USER doit contenir seulement a-z, 0-9 et _." >&2; exit 1 ;;
esac

docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U "$DB_OWNER" -d "$DB_DATABASE" \
    -v app_user="$DB_APP_USER" -v app_password="$DB_APP_PASSWORD" -v db_name="$DB_DATABASE" -v owner="$DB_OWNER" <<'SQL'
SELECT format('CREATE ROLE %I LOGIN', :'app_user')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'app_user') \gexec
ALTER ROLE :"app_user" WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'app_password';

REVOKE ALL ON DATABASE :"db_name" FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE :"db_name" TO :"app_user";
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"app_user";

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO :"app_user";
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO :"app_user";

-- Les tables créées plus tard par les migrations (compte propriétaire) héritent des mêmes droits.
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app_user";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO :"app_user";
SQL

echo "Rôle $DB_APP_USER prêt. Mettez DB_USERNAME=$DB_APP_USER dans .env puis redémarrez app, queue-worker et scheduler."
