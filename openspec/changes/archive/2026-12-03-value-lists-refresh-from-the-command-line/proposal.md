# Proposal: value-lists-refresh-from-the-command-line

## Why

The TOOI value lists (Woo information categories, document types, document actions, languages, organisations) only arrive with the daily `TooiSchemeRefresh` job. On a fresh install nothing has run yet, so every Woo publication written before the first cron run is refused: "This Woo publication cannot be made public, the DiWoo metadata is incomplete: wooCategory, soortHandeling". A setup script that installs an example set right after enabling the app (the workspace-demo municipality setup does) gets no Woo publications, and everything that refers to them (a resident's dossier, a Woo decision) is not written either.

## What changes

- New `occ opencatalogi:value-lists:refresh`: runs the same refresh the daily job runs, prints one line per list with its counts or its error, `--output=json`, exit 0 / 1 / 2 like the other maintenance commands.
- The administrator docs say to run it before writing Woo publications in a setup script.

## Out of scope

Bundling a copy of the lists in the app. The lists stay data from their national source.
