#!/bin/sh
# Runs once, when the database volume is first initialised: creates the database used only by the tests.
set -e
psql --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" --command "CREATE DATABASE ${POSTGRES_DB}_test"
