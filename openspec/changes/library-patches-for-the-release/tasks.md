# Tasks: library-patches-for-the-release

- [x] **T01**: Add `libraryPatches` to `webpack.config.js`: a NormalModuleReplacementPlugin that swaps a module of the library's `dist/esm`, when the library imports it, for the file under `src/patches/nextcloud-vue/` at the same path. Verify: the plugin's callback swaps the library's own imports of `utils/objectLock.js` and leaves other library modules, the patch's import of the original and app code alone.
- [x] **T02**: Add `src/patches/nextcloud-vue/utils/objectLock.js`, which fills `expiresAt` from OpenRegister's `expiration` before calling the library's lock helpers (LPR-001). Verify: Jest in `objectLock.spec.js` against the library's module, with `jest.config.js` transforming the library's `dist/esm/utils/`.
- [ ] **T03**: Drop the patch and its `libraryPatches` entry once the app updates to a library that reads `expiration`.
