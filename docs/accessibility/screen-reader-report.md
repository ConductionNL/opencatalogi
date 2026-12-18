---
title: Screen reader report
---

# Screen reader report

Report date: 2026-11-30

This report says which screen reader passes have been run over OpenCatalogi,
by whom, when, and with what result. A pass that nobody has run says
"not yet run". A pass is only reported as run with the name of the person who
ran it and the date.

Two flows are covered:

- **Officer flow**: create a publication with a title and a category, attach a
  document, publish it, and withdraw it with a reason.
- **Citizen flow**: open the public catalogue, search for a publication, open
  it, and open one of its documents.

## Virtual screen reader

Status: run
Run by: the OpenCatalogi build lane (automated, Playwright)
Date: 2026-11-30
Versions: `@guidepup/virtual-screen-reader` 0.33.0, `@conduction/nextcloud-vue` 2.266.0, Chromium (Playwright), Nextcloud 34, MariaDB, OpenRegister main 12774b4c
What worked: the virtual pass walks the officer flow with `@guidepup/virtual-screen-reader`
in Playwright (`tests/e2e/officer-screen-reader.spec.ts`) and stores the spoken
transcript as the `screen-reader-transcript` artefact of the run. Every control
the walk uses is announced with a role and a name: Add Publication, each
property row, the Woo information category select, Create, Add File, the Labels
select, Add a file or files, Done, the page's Actions menu and its Publish item,
the Publication Date box, Publish, Withdraw, Reason and the withdraw dialog's
button. Both outcomes are announced in the status card's polite live region:
"The publication is public." after the publish from the Actions menu, and
"Withdrawn." with the channels still to confirm after the withdraw. The
transcript holds 235 phrases.
What failed: nothing in this pass. The Title, Summary and Description boxes of
the create dialog are read with their names ("textbox, Title, placeholder
Title"). On 2026-11-29 they were read as "textbox, placeholder Title": a
placeholder, no name. nextcloud-vue 2.265.1 gave `CnPropertyValueCell` an
`aria-label` of the property's name, and the app is on 2.266.0. Before an
earlier fix in this app, a publish from the Actions menu was not announced at
all.

## NVDA with Firefox on Windows

### Officer flow

Status: not yet run
Run by:
Date:
Versions:
What worked:
What failed:

### Citizen flow

Status: not yet run
Run by:
Date:
Versions:
What worked:
What failed:

## VoiceOver with Safari on macOS

### Officer flow

Status: not yet run
Run by:
Date:
Versions:
What worked:
What failed:

### Citizen flow

Status: not yet run
Run by:
Date:
Versions:
What worked:
What failed:

## How to run a pass

You need a test instance with the demo data loaded, an officer account, and
about an hour per screen reader.

1. Note the versions: the screen reader, the browser, the operating system,
   and the OpenCatalogi version (Apps, OpenCatalogi).
2. Start the screen reader before you open the browser. Use the keyboard only.
3. Officer flow. Sign in as the officer and open OpenCatalogi, then Publications.
   - Create a publication. Listen for: the button's name, the dialog's title
     when it opens, a name for every field, and that focus moves into the dialog.
   - Fill in a title and pick a category. Listen for: the category list's name,
     the number of options, and the option you chose after closing it.
   - Save, then attach a document on the publication page. Listen for: a name on
     the attach control, and an announcement that the upload finished.
   - Publish. Listen for: an announcement that the publication is published.
   - Withdraw with a reason. Listen for: the reason field's name, and an
     announcement that the publication is withdrawn.
   - Close each dialog with Escape. Listen for: focus returning to the control
     that opened it.
4. Citizen flow. Sign out and open the public catalogue page.
   - Search for a word from the demo data. Listen for: the search field's name
     and the number of results.
   - Open a publication. Listen for: its title as a heading, and the page's
     landmarks (navigation, main).
   - Open a document. Listen for: the link's name saying what it opens.
5. Fill in the section for this screen reader and flow above: change "not yet
   run" to "passed" or "failed", and fill in your name, the date
   (YYYY-MM-DD), the versions, what worked, and what failed. Give each failure
   an issue link in the OpenCatalogi repository, or upstream when the control
   comes from Nextcloud or `@nextcloud/vue`.
6. Change the report date at the top to the date of your pass.
