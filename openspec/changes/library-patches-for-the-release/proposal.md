---
kind: code
depends_on: []
---

# Proposal: library-patches-for-the-release

## Why

This release stays on `@conduction/nextcloud-vue` 2.129.0. A newer version would carry the fixes the app needs, but
also every other change since, which this release cannot take untested. Bugs in the library are therefore fixed in
the app, one module at a time, until the app updates.

The first is the lock padlock. The library reads a lock as expired from `@self.locked.expiresAt`, but OpenRegister
stores the lock's end as `expiration` (with `created` and `duration`). So every lock that has run out but not been
cleared on the server kept its padlock in the publications table, on records anyone may edit.

## What changes

- `webpack.config.js` gets `libraryPatches`: a list of the library's `dist/esm` modules the app replaces, each with a
  file under `src/patches/nextcloud-vue/` at the same path. Only imports made from inside the library are swapped, so
  a patch can import and wrap the original.
- `src/patches/nextcloud-vue/utils/objectLock.js` wraps the library's lock helpers and hands them the record with
  `expiresAt` taken from `expiration`, so an expired OpenRegister lock reads as no lock.
- Jest transforms the library's `dist/esm/utils/` modules, so the patch is tested against the library's own code.
