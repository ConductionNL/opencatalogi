# App name in the header and page title

## Why
The navigation entry says "Catalogi", while the board opencatalogi/OcDashboard and the app itself are called Opencatalogi.

## What changes
- The navigation entry's name is the app's own name, "Opencatalogi". It is a proper noun, so it is no longer passed through translation.

## Impact
- `lib/AppInfo/Application.php` (navigation entry), `tests/Unit/AppInfo/ApplicationTest.php`.

Story: ConductionNL/opencatalogi#4082
