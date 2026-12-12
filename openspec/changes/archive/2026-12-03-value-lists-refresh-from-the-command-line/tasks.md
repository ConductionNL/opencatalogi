# Tasks: value-lists-refresh-from-the-command-line

## 1. Command

- [x] 1.1 Add `opencatalogi:value-lists:refresh` over `ValueListRefreshInterface::refreshAll()`, register it in `appinfo/info.xml` (REQ-IMC-004). Verify: `tests/Unit/Command/ValueListRefreshCommandTest.php` (lines, failure exit, JSON); `CommandRegistrationTest`.
- [x] 1.2 Document it in `docs/Administrator/onderhoudscommando.md` (REQ-IMC-004).
- [x] 1.3 Live: on a fresh NC34 + PostgreSQL 16 with OpenRegister main, the Zuiddrecht example set installed right after the command writes its Woo publications (REQ-IMC-004).
