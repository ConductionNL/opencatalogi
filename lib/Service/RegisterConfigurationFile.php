<?php
/**
 * The shipped register configuration file.
 *
 * Reads publication_register.json with its register.d fragments merged in
 * (ADR-037) and attaches the schemas no register declares. Split out of
 * SettingsService, which stays within the maintainability class-length bound.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenCatalogi.nl
 *
 * @spec openspec/specs/admin-settings/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use RuntimeException;

/**
 * Reads and merges the register configuration the app ships.
 *
 * @spec openspec/specs/admin-settings/spec.md
 */
class RegisterConfigurationFile {

	/**
	 * Read publication_register.json with its register.d fragments merged in.
	 *
	 * Schemas no register declares are attached to the publication register, and
	 * the file location is recorded as the payload's source for the cron job.
	 *
	 * @param string $appPath The absolute app directory.
	 *
	 * @return array<mixed> The configuration payload to import.
	 * @throws \RuntimeException If the file is missing, unreadable or not valid JSON.
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	public function read(string $appPath): array {
		$absoluteFilePath = $appPath . '/lib/Settings/publication_register.json';

		$data = $this->mergeRegisterFragments(
			data: $this->readConfigurationFile(path: $absoluteFilePath),
			fragmentDir: $appPath . '/lib/Settings/register.d'
		);

		// ADR-037 guard: a fragment that declares a schema but forgets to list it
		// under `components.registers.publication.schemas` gets the schema created
		// and then orphaned — no register holds it, so no magic table is provisioned
		// and the app's `{type}_register`/`{type}_schema` pair points at a register
		// without that schema (how OOAPI course/program/offering broke). This
		// pipeline only ever provisions one register, so attach the strays.
		$data = $this->attachOrphanSchemasToPublicationRegister(data: $data);

		return $this->withSourceTracking(
			data: $data,
			sourceUrl: $this->relativeSourcePath(appPath: $appPath, absoluteFilePath: $absoluteFilePath)
		);

	}//end read()

	/**
	 * Read and decode a JSON configuration file.
	 *
	 * @param string $path The absolute file path.
	 *
	 * @return mixed The decoded JSON.
	 * @throws \RuntimeException If the file is missing, unreadable or not valid JSON.
	 *
	 * @spec exclude Internal read step of read().
	 */
	private function readConfigurationFile(string $path): mixed {
		if (file_exists($path) === false) {
			throw new RuntimeException("Configuration file not found: {$path}");
		}

		$jsonContent = file_get_contents($path);
		if ($jsonContent === false) {
			throw new RuntimeException("Failed to read configuration file: {$path}");
		}

		$data = json_decode($jsonContent, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			throw new RuntimeException('Invalid JSON in configuration file: ' . json_last_error_msg());
		}

		return $data;
	}//end readConfigurationFile()

	/**
	 * Merge the modular register fragments onto the base config (ADR-037).
	 *
	 * Each OpenSpec change drops its own fragment file instead of editing the
	 * monolith, so concurrent builds touch disjoint files. Fragments merge in
	 * file name order; an unreadable or malformed fragment is skipped.
	 *
	 * @param mixed $data The base config.
	 * @param string $fragmentDir The fragment directory.
	 *
	 * @return mixed The merged config.
	 *
	 * @spec exclude Internal merge step of read().
	 */
	private function mergeRegisterFragments(mixed $data, string $fragmentDir): mixed {
		foreach ($this->fragmentFiles(directory: $fragmentDir) as $fragmentFile) {
			$fragmentContent = file_get_contents($fragmentFile);
			if ($fragmentContent === false) {
				continue;
			}

			$fragmentData = json_decode($fragmentContent, true);
			if (json_last_error() !== JSON_ERROR_NONE) {
				continue;
			}

			$data = $this->deepMergeConfig(base: $data, overlay: $fragmentData);
		}

		return $data;
	}//end mergeRegisterFragments()

	/**
	 * The JSON fragment files of a directory, sorted by name.
	 *
	 * @param string $directory The fragment directory.
	 *
	 * @return array<int, string> The file paths, none when the directory is absent.
	 *
	 * @spec exclude Internal listing step of mergeRegisterFragments().
	 */
	private function fragmentFiles(string $directory): array {
		if (is_dir($directory) === false) {
			return [];
		}

		$fragmentFiles = glob($directory . '/*.json');
		sort($fragmentFiles);
		return $fragmentFiles;
	}//end fragmentFiles()

	/**
	 * The configuration file's path relative to the Nextcloud root.
	 *
	 * The root is taken as three levels above the app directory; when that
	 * does not give an `apps-extra/` or `apps/` path, the standard one is used.
	 *
	 * @param string $appPath The absolute app directory.
	 * @param string $absoluteFilePath The absolute configuration file path.
	 *
	 * @return string The relative path.
	 *
	 * @spec exclude Internal path step of read().
	 */
	private function relativeSourcePath(string $appPath, string $absoluteFilePath): string {
		$nextcloudRoot = dirname(dirname(dirname($appPath)));
		$relativeFilePath = str_replace($nextcloudRoot . '/', '', $absoluteFilePath);

		if (str_starts_with($relativeFilePath, 'apps-extra/') === false
			&& str_starts_with($relativeFilePath, 'apps/') === false
		) {
			return 'apps-extra/opencatalogi/lib/Settings/publication_register.json';
		}

		return $relativeFilePath;
	}//end relativeSourcePath()

	/**
	 * Set the payload's source url and type where it does not declare them.
	 *
	 * The cron job reads them to track the file location.
	 *
	 * @param array<mixed> $data The configuration payload.
	 * @param string $sourceUrl The relative file path.
	 *
	 * @return array<mixed> The payload with its source set.
	 *
	 * @spec exclude Internal source step of read().
	 */
	private function withSourceTracking(array $data, string $sourceUrl): array {
		if (isset($data['x-openregister']) === false) {
			$data['x-openregister'] = [];
		}

		if (isset($data['x-openregister']['sourceUrl']) === false) {
			$data['x-openregister']['sourceUrl'] = $sourceUrl;
		}

		if (isset($data['x-openregister']['sourceType']) === false) {
			$data['x-openregister']['sourceType'] = 'local';
		}

		return $data;
	}//end withSourceTracking()


	/**
	 * Deep-merge a register fragment onto the base config (ADR-037).
	 *
	 * Associative arrays (OpenAPI objects like `components.schemas`, `paths`) are
	 * merged by key union (recursing on shared keys); list arrays are concatenated;
	 * scalars in the fragment overwrite the base. Disjoint fragments never collide.
	 *
	 * @param array<mixed> $base The accumulated config.
	 * @param array<mixed> $overlay The fragment to merge in.
	 *
	 * @return array<mixed> The merged config.
	 */
	private function deepMergeConfig(array $base, array $overlay): array {
		foreach ($overlay as $key => $value) {
			$base[$key] = $this->mergedConfigValue(base: ($base[$key] ?? null), overlay: $value);
		}

		return $base;
	}//end deepMergeConfig()

	/**
	 * One key of a deep merge: two lists concatenate, two arrays merge, anything else takes the overlay.
	 *
	 * @param mixed $base The base value, null when the key is new.
	 * @param mixed $overlay The fragment's value.
	 *
	 * @return mixed The merged value.
	 */
	private function mergedConfigValue(mixed $base, mixed $overlay): mixed {
		if (is_array($overlay) === false || is_array($base) === false) {
			return $overlay;
		}

		if ($this->isConfigList(value: $base) === true && $this->isConfigList(value: $overlay) === true) {
			return array_merge($base, $overlay);
		}

		return $this->deepMergeConfig(base: $base, overlay: $overlay);
	}//end mergedConfigValue()

	/**
	 * Whether a config array is a list (empty, or keyed 0..n-1 in order).
	 *
	 * @param array<mixed> $value The array.
	 *
	 * @return bool True for a list.
	 */
	private function isConfigList(array $value): bool {
		return $value === [] || array_keys($value) === range(0, (count($value) - 1));
	}//end isConfigList()

	/**
	 * Attach every unreferenced `components.schemas` slug to the publication register.
	 *
	 * Runs on the fully merged payload (monolith + every register.d fragment). A slug
	 * that no register in the payload declares is added to the publication register's
	 * schema list, plus a magic-mapping/auto-create-table entry so its physical table is
	 * provisioned like every other schema in that register.
	 *
	 * Idempotent, and never reorders or drops an existing declaration.
	 *
	 * @param array<mixed> $data The merged configuration payload.
	 *
	 * @return array<mixed> The payload with stray schemas attached.
	 */
	private function attachOrphanSchemasToPublicationRegister(array $data): array {
		// The publication register must already be declared (it lives in the monolith);
		// without it there is nothing to attach to.
		$schemas = ($data['components']['schemas'] ?? null);
		$register = ($data['components']['registers']['publication'] ?? null);
		if (is_array($schemas) === false || $schemas === [] || is_array($register) === false) {
			return $data;
		}

		// Every slug any register in this payload already declares.
		$declared = $this->collectDeclaredSchemaSlugs(registers: ($data['components']['registers'] ?? []));
		foreach ($this->orphanSlugs(schemas: $schemas, declared: $declared) as $slug) {
			$register = $this->withOrphanSchema(register: $register, slug: $slug);
		}

		$data['components']['registers']['publication'] = $register;
		return $data;
	}//end attachOrphanSchemasToPublicationRegister()

	/**
	 * The string schema slugs no register declares, in `components.schemas` order.
	 *
	 * @param array<mixed> $schemas The `components.schemas` map.
	 * @param array<string, bool> $declared The declared slugs, keyed by slug.
	 *
	 * @return array<int, string> The orphan slugs.
	 */
	private function orphanSlugs(array $schemas, array $declared): array {
		$orphans = [];
		foreach (array_keys($schemas) as $slug) {
			if (is_string($slug) === true && isset($declared[$slug]) === false) {
				$orphans[] = $slug;
			}
		}

		return $orphans;
	}//end orphanSlugs()

	/**
	 * Add one schema slug to the publication register, with the magic-mapping default.
	 *
	 * @param array<mixed> $register The publication register.
	 * @param string $slug The schema slug no register declares.
	 *
	 * @return array<mixed> The register.
	 */
	private function withOrphanSchema(array $register, string $slug): array {
		$register['schemas'][] = $slug;

		// Only supply the magic-mapping default when the fragment said nothing —
		// an explicit `magicMapping: false` stays untouched.
		if (isset($register['configuration']['schemas'][$slug]) === false) {
			$register['configuration']['schemas'][$slug] = [
				'magicMapping' => true,
				'autoCreateTable' => true,
				'comment' => 'Auto-attached: declared in components.schemas without a register reference.',
			];
		}

		return $register;
	}//end withOrphanSchema()

	/**
	 * Collect every schema slug that any register in the payload already declares.
	 *
	 * @param array<mixed> $registers The `components.registers` map from the payload.
	 *
	 * @return array<string, boolean> Declared slugs, keyed by slug for O(1) lookup.
	 *
	 * @spec exclude Internal collection step of attachOrphanSchemasToPublicationRegister().
	 */
	private function collectDeclaredSchemaSlugs(array $registers): array {
		$declared = [];
		foreach ($registers as $registerData) {
			foreach ($this->declaredSlugsOf(register: $registerData) as $declaredSlug) {
				$declared[$declaredSlug] = true;
			}
		}

		return $declared;
	}//end collectDeclaredSchemaSlugs()

	/**
	 * The string schema slugs one register declares.
	 *
	 * @param mixed $register One entry of `components.registers`.
	 *
	 * @return array<int|string, string> The slugs, or none when the register has no schema list.
	 *
	 * @spec exclude Internal collection step of attachOrphanSchemasToPublicationRegister().
	 */
	private function declaredSlugsOf(mixed $register): array {
		if (is_array($register) === false || is_array($register['schemas'] ?? null) === false) {
			return [];
		}

		return array_filter($register['schemas'], 'is_string');
	}//end declaredSlugsOf()

	/**
	 * One schema of the shipped register, as it is imported: the base register with every fragment merged.
	 *
	 * Read from the app's own files, so a caller that publishes a declaration
	 * (the publication lifecycle table) never answers from a copy.
	 *
	 * @param string $settingsDir The app's lib/Settings directory.
	 * @param string $slug        The schema key under components.schemas.
	 *
	 * @return array<string, mixed> The merged schema, empty when the register or the schema is missing.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-the-publication-declares-one-lifecycle-with-named-transitions-req-plc-001
	 */
	public function shippedSchema(string $settingsDir, string $slug): array {
		$path = $settingsDir . '/publication_register.json';
		$base = null;
		if (is_readable($path) === true) {
			$base = json_decode((string)file_get_contents($path), true);
		}

		if (is_array($base) === false) {
			return [];
		}

		$schema = ($this->mergeRegisterFragments(data: $base, fragmentDir: $settingsDir . '/register.d')['components']['schemas'][$slug] ?? []);
		if (is_array($schema) === true) {
			return $schema;
		}

		return [];
	}//end shippedSchema()
}//end class
