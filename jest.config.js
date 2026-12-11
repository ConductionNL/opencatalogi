// Every spec runs west of UTC, where a date-only value read as UTC midnight shows the day before. CI runs in UTC,
// where reading a day in the wrong zone passes unseen. Set here, before Jest starts its workers, which inherit it.
// Node on Windows ignores TZ, so there the specs run in the local zone.
process.env.TZ = 'America/New_York'

module.exports = {
	transform: {
		// `@vue/vue2-jest` compiles SFCs with `vue-template-compiler`, which was
		// dropped with Vue 2. Its Vue 3 counterpart uses `@vue/compiler-sfc`.
		'^.+\\.vue$': '@vue/vue3-jest',
		// .babelrc does not reach into node_modules, so the library modules the
		// local patches wrap get their preset here (see transformIgnorePatterns).
		'node_modules[/\\\\]@conduction[/\\\\]nextcloud-vue[/\\\\]dist[/\\\\]esm[/\\\\](?:utils|components[/\\\\]CnDataTable)[/\\\\].+\\.js$':
			['babel-jest', { presets: ['@babel/preset-env'] }],
		'^.+\\.js$': 'babel-jest',
		'^.+\\.ts$': 'ts-jest',
		'.+\\.(css|styl|less|sass|scss|png|jpg|ttf|woff|woff2)$':
			'jest-transform-stub',
	},
	globals: {
		'vue-jest': {
			// vue3-jest babel-compiles <script> and <template> separately and
			// concatenates them, so both `import ... from 'vue'` (template) and
			// `import ... from '@nextcloud/vue'` (script) become `var _vue` and the
			// template's wins: every Nc* component resolves to undefined. Importing
			// the template helpers from @vue/runtime-dom (the same instance `vue`
			// re-exports) gives that require a different name.
			compilerOptions: { runtimeModuleName: '@vue/runtime-dom' },
		},
	},
	moduleFileExtensions: ['js', 'json', 'vue', 'ts'],
	// The local library patches (webpack.config.js `libraryPatches`) wrap modules
	// of the library's ESM dist (its utils and CnDataTable's filter panel), so
	// their specs need those modules transformed.
	// Either separator, as Jest matches Windows paths with backslashes.
	transformIgnorePatterns: [
		'[/\\\\]node_modules[/\\\\](?!@conduction[/\\\\]nextcloud-vue[/\\\\]dist[/\\\\]esm[/\\\\](?:utils|components[/\\\\]CnDataTable)[/\\\\])',
	],
	testEnvironment: 'jest-environment-jsdom',
	// Jest owns the unit specs under src/**. tests/e2e/** belongs to Playwright
	// (npm run test:e2e) and tests/vitest/** to Vitest (npm run test:unit) —
	// without this, Jest collected all three and every Playwright spec died on
	// "Class extends value undefined" while importing @playwright/test, and the
	// vitest specs failed on importing 'vitest' from CommonJS.
	testPathIgnorePatterns: [
		'/node_modules/',
		'<rootDir>/tests/e2e/',
		'<rootDir>/tests/vitest/',
		// And `vendor/` — composer's tree, not ours. hydra-gates ships
		// Playwright fixtures under
		// `vendor/conduction/hydra-gates/.../scripts/test-fixtures/`, which are
		// deliberately-planted inputs for the gates' own acceptance matrix.
		// Jest collected all 7 and failed every one on "Class extends value
		// undefined" from importing @playwright/test, so `npm test` exited 1 on
		// a tree whose own 61 specs were green. The count moves whenever the
		// gates package is updated, which is the tell that they are not ours.
		'<rootDir>/vendor/',
	],
	moduleNameMapper: {
		'^@/(.*)$': '<rootDir>/src/$1',
		// Mock the @conduction/nextcloud-vue barrel in unit tests so we
		// don't pull the full Vue component bundle (CSS + ESM dist) into
		// the store-only spec. The store wrapper still uses the barrel at
		// runtime — webpack resolves it correctly in production.
		'^@conduction/nextcloud-vue$':
			'<rootDir>/tests/mocks/conduction-nextcloud-vue.js',
		// Same rationale as above: stub the handful of NC components used by
		// widget specs so Jest never has to parse @nextcloud/vue's CSS-bearing
		// dist bundle.
		'^@nextcloud/vue$': '<rootDir>/tests/mocks/nextcloud-vue.js',
		// Untranspiled .vue SFCs inside node_modules — see the mock's docblock.
		'^vue-material-design-icons/(.*)\\.vue$':
			'<rootDir>/tests/mocks/vue-material-design-icon.js',
	},
	coveragePathIgnorePatterns: ['index.js', 'index.ts'],
	coverageDirectory: '<rootDir>/coverage-frontend/',
}
