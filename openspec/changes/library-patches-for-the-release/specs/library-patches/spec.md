# library-patches

## ADDED Requirements

### Requirement: An expired object lock shows no padlock (LPR-001)

The app SHALL read an object's lock as held only until the moment OpenRegister stores in `@self.locked.expiration`.
A record whose lock has passed that moment SHALL show no padlock in a table or list, and SHALL NOT count as locked by
anyone, including the current user. A lock that has not expired SHALL keep its padlock and its holder. The fix SHALL
live in the app, replacing the library's `utils/objectLock.js` at build time, until the library reads `expiration`
itself.

#### Scenario: A lock that ran out shows no padlock

- **GIVEN** a publication whose `@self.locked.expiration` lies in the past
- **WHEN** a user opens the catalog's publications table
- **THEN** the publication's row SHALL show no padlock

> @e2e exclude Needs a publication with a lock that ran out, which a seeded fixture cannot age; asserted by Jest in src/patches/nextcloud-vue/utils/objectLock.spec.js against the library's own module.

#### Scenario: A running lock keeps its padlock

- **GIVEN** a publication locked until a moment in the future
- **WHEN** a user opens the catalog's publications table
- **THEN** the publication's row SHALL show the padlock with its holder

> @e2e exclude Asserted by Jest in src/patches/nextcloud-vue/utils/objectLock.spec.js.
