# Woo requests are handled by dossiq

OpenCatalogi publishes. Receiving a Woo request and keeping its statutory
term is case work, and that now happens in dossiq.

## What changes

- **With dossiq installed, nothing changes for the requester.** A new request
  from the portal form goes to dossiq. Dossiq gives it its reference and its
  term, and the answer the requester sees is dossiq's. Officers record a
  request in dossiq.
- **The requests already stored in OpenCatalogi move to dossiq** with their
  remaining time, on upgrade. Their old reference still finds them. OpenCatalogi
  stops its own term reminders for every request that moved, so the reminders
  never run twice. A request dossiq could not move keeps its reminders here.
- **Without dossiq, OpenCatalogi no longer takes Woo requests.** The portal
  form answers that the intake is unavailable. Install dossiq to keep taking them. Publishing decisions and
  documents works as before.

## What the administrator sees

The Woo section of the admin settings has a **Woo requests** block:

- Without dossiq it says that Woo requests are handled by dossiq, which is not
  installed, with a link to dossiq in the app store.
- With dossiq it shows how many stored requests are not moved yet, how many of
  those dossiq could not move, and when that was counted.
- Once every request has moved, it says the requests stored here are read-only.

The same counts are in the Woo readiness report, under `wooRequests`. They do
not decide the readiness verdict: they say nothing about whether the Woo index
can harvest the publications.

## Read-only

When a hand-over run leaves no request unmoved, the stored requests become
read-only and stay so:

- A write through OpenRegister is refused before it is saved, except the
  `migratedTo` and `migratedAt` stamp that dossiq's import writes.

## OpenCatalogi's own intake is removed

The release after the hand-over removes OpenCatalogi's own request intake:
the `/api/woo/requests` routes (receive, show, terms report, extend, pause,
resume, attach a batch), and the code behind them that minted a reference and
armed the statutory term. Every request route answers 404, with or without
dossiq. The stored requests stay in OpenRegister, read-only, for the record;
read them there, or follow them in dossiq. The terms report lives in dossiq.

## Settings

| Key | What |
| --- | --- |
| `woo_requests_unmigrated` | Stored requests not moved to dossiq at the last count |
| `woo_requests_failed` | Of those, the ones dossiq could not move |
| `woo_requests_migration_checked_at` | When they were counted |
| `woo_requests_read_only` | `1` once no request was left to move |
