# source scripts/qa_env.sh  — направляет приложение в QA-схему под учёткой с правами только на неё.
# .env не меняется: значения подменяют окружение процесса.
set -a
. <(grep -v '^#' "$(dirname "${BASH_SOURCE[0]}")/../storage/app/qa/_creds.env")
set +a
export DB_DATABASE="$QA_APP_SCHEMA" DB_USERNAME="$QA_APP_USER" DB_PASSWORD="$QA_APP_PASSWORD"
