<?php
/**
 * WOO-536 repair step for publication + document read-rule shape.
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/fix-fts-catalog-model-alignment/tasks.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Service\PublicationDates;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Repair step that backfills the two-rule `depublicationDate` read-shape
 * on the `publication` and `document` schemas for existing installations, and
 * (WOO-573) translates the Dutch 1.x match-keys `publicatiedatum` /
 * `depublicatiedatum` those legacy schemas still carry after
 * RenameDutchPublicationColumns renamed the object columns to English.
 *
 * WOO-536 (Robert Zondervan, 2026-08-12) requires the public search endpoint
 * to filter depublished objects. The seed JSON in
 * `lib/Settings/publication_register.json` was updated to the two-rule shape:
 *
 *   read: [
 *     { group: public, match: { publicationDate $lte $now, depublicationDate $gte $now } },
 *     { group: public, match: { publicationDate $lte $now, depublicationDate $exists false } },
 *     "authenticated"
 *   ]
 *
 * Fresh installs pick this up via the standard seed-import path
 * (InitializeSettings::run → SettingsService::loadSettings). Existing
 * installations may still carry the older single-rule shape from before
 * this change — this repair step upgrades them.
 *
 * Guards (in order of check):
 *   1. OR must be installed (skip otherwise).
 *   2. The schema's `authorization.read` must exist on disk.
 *   3. The read block must be on the single-rule shape (missing
 *      depublicationDate). Admin-customised shapes are left alone.
 *   4. Update is idempotent — re-running has no effect once schema is on
 *      the two-rule shape.
 *
 * @SuppressWarnings(PHPMD.CyclomaticComplexity) Guard branches are the point of the class.
 *
 * @spec openspec/specs/search/spec.md
 */
class WOO536RepairReadRules implements IRepairStep
{

    /**
     * Bundled schemas whose read rules encode the publication lifecycle and
     * therefore get the WOO-536 two-rule upgrade. Translation of Dutch keys
     * (WOO-573) is NOT limited to this list.
     *
     * @var string[]
     */
    private const TWO_RULE_SLUGS = ['publication', 'document'];

    /**
     * Constructor.
     *
     * @param IAppManager        $appManager The app manager.
     * @param ContainerInterface $container  The container.
     * @param LoggerInterface    $logger     The logger.
     */
    public function __construct(
        private readonly IAppManager $appManager,
        private readonly ContainerInterface $container,
        private readonly LoggerInterface $logger
    ) {

    }//end __construct()

    /**
     * Get the name of this repair step.
     *
     * @return string
     */
    public function getName(): string
    {
        return "Backfill publication + document read-rule two-rule shape (WOO-536)";

    }//end getName()

    /**
     * Run the repair step.
     *
     * Walks EVERY OpenRegister schema (WOO-573): the Dutch 1.x match-keys can
     * live on any schema an operator copied its rules from, not only on the two
     * bundled ones, and after RenameDutchPublicationColumns they all become SQL
     * against a column that no longer exists. Translation therefore runs
     * everywhere; the WOO-536 two-rule upgrade stays limited to the bundled
     * `publication` / `document` slugs whose lifecycle fields it encodes.
     *
     * @param IOutput $output The output interface.
     *
     * @return void
     *
     * @spec openspec/specs/search/spec.md
     */
    public function run(IOutput $output): void
    {
        // Guard 1: OR must be enabled (schema authorization lives in OR).
        // `isEnabledForAnyone()` replaces the deprecated `getInstalledApps()`
        // membership check in NC 30+.
        if ($this->appManager->isEnabledForAnyone('openregister') === false) {
            $output->warning('OpenRegister app is not enabled - skipping WOO-536 read-rule backfill');
            return;
        }

        try {
            $schemaMapper = $this->container->get('OCA\\OpenRegister\\Db\\SchemaMapper');
            $schemas      = $schemaMapper->findAll();
        } catch (\Throwable $e) {
            $output->warning('OpenRegister SchemaMapper unavailable - skipping WOO-536 read-rule backfill: '.$e->getMessage());
            return;
        }

        $updated = 0;
        $skipped = 0;
        foreach ($schemas as $schema) {
            $repair = new SchemaRepair(schemaMapper: $schemaMapper, output: $output, schema: $schema);
            if ($this->repairSchema(repair: $repair) === true) {
                $updated++;
                continue;
            }

            $skipped++;
        }

        $output->info(
            sprintf(
                'WOO-536 read-rule backfill: %d schema(s) updated, %d skipped (no Dutch keys, already correct or customised)',
                $updated,
                $skipped
            )
        );

    }//end run()


    /**
     * Repair one schema: translate Dutch match-keys (or, for a date the schema
     * declares only under its Dutch name, restore them), then (bundled slugs
     * only) upgrade the single-rule read shape, and persist when anything changed.
     *
     * @param SchemaRepair $repair The schema, its mapper and the output.
     *
     * @return bool True when the schema was updated.
     *
     * @spec openspec/specs/search/spec.md
     */
    private function repairSchema(SchemaRepair $repair): bool
    {
        $slug          = $repair->slug();
        $label         = $repair->label();
        $authorization = $repair->schema->getAuthorization();
        if (is_array($authorization) === false) {
            if (in_array($slug, self::TWO_RULE_SLUGS, true) === true) {
                $repair->output->warning("WOO-536: {$label} has no authorization block — skipping (anonymous read rules missing)");
            }

            return false;
        }

        $result = $this->computeAuthorizationChanges(
            authorization: $authorization,
            slug: $slug,
            dutchOnly: self::dutchOnlyDates(schema: $repair->schema)
        );
        foreach ($result['dropped'] as $where) {
            $repair->output->warning(
                "WOO-573: {$label} — Dutch key dropped at {$where} because the English key already exists; verify the two conditions agreed"
            );
        }

        foreach ($result['restoreDropped'] as $where) {
            $repair->output->warning(
                "PSA-006: {$label} — English key dropped at {$where} because the Dutch key already exists; verify the two conditions agreed"
            );
        }

        if (empty($result['changes']) === true) {
            if (in_array($slug, self::TWO_RULE_SLUGS, true) === true) {
                $repair->output->info("WOO-536: {$label} already on two-rule shape or admin-customised — skipping");
            }

            return false;
        }

        $repair->schema->setAuthorization($result['authorization']);

        return $this->persist(repair: $repair, changes: $result['changes']);

    }//end repairSchema()


    /**
     * Save a repaired schema and report the change.
     *
     * @param SchemaRepair $repair  The schema, its mapper and the output.
     * @param string[]     $changes The human-readable change list.
     *
     * @return bool True when the schema was saved.
     *
     * @spec openspec/specs/search/spec.md
     */
    private function persist(SchemaRepair $repair, array $changes): bool
    {
        $label = $repair->label();
        try {
            $repair->schemaMapper->update($repair->schema);
        } catch (\Throwable $e) {
            $repair->output->warning("WOO-536: failed to update {$label}: {$e->getMessage()}");
            return false;
        }

        $repair->output->info("WOO-536: {$label} ".implode(' + ', $changes));
        $this->logger->info(
            'WOO-536 repair: schema authorization updated',
            ['schema' => $repair->slug(), 'schemaId' => $repair->schema->getId(), 'changes' => $changes]
        );

        return true;

    }//end persist()


    /**
     * Pure computation of the repaired authorization block.
     *
     * Step 1 (WOO-573, every schema): translate the Dutch 1.x property names in
     * every action's match-clauses, except a date the schema declares only
     * under its Dutch name. Step 2 (WOO-536, bundled slugs only): upgrade the
     * single-rule read shape to the depublicationDate-aware two-rule shape,
     * preserving non-conditional elements such as "authenticated". Step 3
     * (PSA-006): for the dates the schema declares only under the Dutch name,
     * rename the English keys an earlier run of step 1 or step 2 wrote back to
     * the Dutch names.
     *
     * @param array                 $authorization The current authorization block.
     * @param string                $slug          The schema slug (decides whether step 2 applies).
     * @param array<string, string> $dutchOnly     English name => Dutch name of each date the
     *                                             schema declares under its Dutch name only.
     *
     * @return array{authorization: array, changes: string[], dropped: string[], restoreDropped: string[]} The new
     *     block, a human-readable change list (empty = nothing to write), the "action[index].key" of Dutch keys
     *     dropped in favour of an existing English key, and of English keys dropped in favour of an existing
     *     Dutch key.
     *
     * @spec openspec/specs/search/spec.md
     * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
     */
    private function computeAuthorizationChanges(array $authorization, string $slug, array $dutchOnly=[]): array
    {
        $dropped        = [];
        $restoreDropped = [];
        $changes        = [];

        $toEnglish  = array_diff_key(self::dutchToEnglish(), array_flip($dutchOnly));
        $translated = $this->renameMatchKeys(authorization: $authorization, map: $toEnglish, dropped: $dropped);
        if ($translated !== $authorization) {
            $changes[] = 'Dutch keys translated (WOO-573)';
        }

        $read = ($translated['read'] ?? null);
        if (in_array($slug, self::TWO_RULE_SLUGS, true) === true
            && is_array($read) === true
            && $this->isSingleRuleShape(read: $read) === true
        ) {
            $translated['read'] = $this->buildTwoRuleRead(existing: $read);
            $changes[]          = 'upgraded to two-rule shape';
        }

        // After the upgrade, which writes English keys of its own.
        $restored = $this->renameMatchKeys(authorization: $translated, map: $dutchOnly, dropped: $restoreDropped);
        if ($restored !== $translated) {
            $changes[] = 'English date keys restored to the Dutch names the schema declares (PSA-006)';
        }

        return [
            'authorization'  => $restored,
            'changes'        => $changes,
            'dropped'        => $dropped,
            'restoreDropped' => $restoreDropped,
        ];

    }//end computeAuthorizationChanges()


    /**
     * A schema's properties, or null when the schema does not expose them.
     *
     * @param object $schema The schema.
     *
     * @return array|null The properties.
     */
    private static function propertiesOf(object $schema): ?array
    {
        $properties = self::attributeOf(schema: $schema, getter: 'getProperties');
        if (is_array($properties) === false) {
            return null;
        }

        return $properties;

    }//end propertiesOf()


    /**
     * One attribute of a schema through its getter, or null when it has none.
     * OpenRegister's Schema serves most getters through Entity::__call, which
     * method_exists() does not see.
     *
     * @param object $schema The schema.
     * @param string $getter The getter, e.g. `getTitle`.
     *
     * @return mixed The value.
     */
    private static function attributeOf(object $schema, string $getter): mixed
    {
        if (is_callable([$schema, $getter]) === false) {
            return null;
        }

        try {
            return $schema->$getter();
        } catch (\BadFunctionCallException) {
            return null;
        }

    }//end attributeOf()


    /**
     * Whether RenameDutchPublicationColumns moved this schema's data to the
     * English columns. It selects schemas by title with SQL `IN`, so the title
     * is compared trimmed and without regard to case, as the database does.
     *
     * @param object $schema The schema.
     *
     * @return bool
     */
    private static function hasRenamedColumns(object $schema): bool
    {
        $title = self::attributeOf(schema: $schema, getter: 'getTitle');
        if (is_string($title) === false) {
            return false;
        }

        $titles = array_map('mb_strtolower', RenameDutchPublicationColumns::SCHEMA_TITLES);

        return in_array(mb_strtolower(trim($title)), $titles, true);

    }//end hasRenamedColumns()


    /**
     * The Dutch 1.x date names and the English names WOO-573 renames them to.
     *
     * @return array<string, string> Dutch name => English name.
     */
    private static function dutchToEnglish(): array
    {
        return [
            PublicationDates::PUBLICATION[1]   => PublicationDates::PUBLICATION[0],
            PublicationDates::DEPUBLICATION[1] => PublicationDates::DEPUBLICATION[0],
        ];

    }//end dutchToEnglish()


    /**
     * The dates a schema declares under the Dutch name without the English one.
     * Its objects carry the Dutch property, so a read rule keyed on the English
     * name would never match them (PSA-006). None for a schema whose data
     * RenameDutchPublicationColumns moved to the English columns, whatever
     * names it still declares.
     *
     * @param object $schema The schema.
     *
     * @return array<string, string> English name => Dutch name, per such date.
     *
     * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
     */
    private static function dutchOnlyDates(object $schema): array
    {
        if (self::hasRenamedColumns(schema: $schema) === true) {
            return [];
        }

        $properties = (self::propertiesOf(schema: $schema) ?? []);
        $dutchOnly  = [];
        foreach (self::dutchToEnglish() as $dutch => $english) {
            if (array_key_exists($dutch, $properties) === true && array_key_exists($english, $properties) === false) {
                $dutchOnly[$english] = $dutch;
            }
        }

        return $dutchOnly;

    }//end dutchOnlyDates()


    /**
     * Rename keys inside every action's conditional rules: the Dutch 1.x date
     * names to the English ones used since #850 / RenameDutchPublicationColumns
     * (WOO-573), or back for a schema that declares only the Dutch names.
     *
     * Applies to `read`, `create`, `update` and `delete` alike (any action whose
     * value is a rule list; non-list siblings such as `inheritFromPublic` are
     * left untouched). Only the top-level keys of each rule's `match` that the
     * map names are renamed, in place; their conditions, all other keys,
     * operators and rules are returned untouched, so the caller can compare the
     * result with the input to learn whether anything changed. When the target
     * key already exists in the same match, the source key is dropped and
     * reported through `$dropped` so the operator can verify the two conditions
     * agreed. Pure function apart from that by-ref report.
     *
     * @param array                 $authorization The schema's authorization block.
     * @param array<string, string> $map           Source key => target key.
     * @param string[]              $dropped       By-ref: "action[index].key" of every dropped duplicate.
     *
     * @return array The authorization block with the keys renamed.
     *
     * @spec openspec/specs/search/spec.md
     */
    private function renameMatchKeys(array $authorization, array $map, array &$dropped): array
    {
        if ($map === []) {
            return $authorization;
        }

        foreach ($authorization as $action => $rules) {
            if (is_array($rules) === false) {
                continue;
            }

            foreach ($rules as $index => $rule) {
                if (is_array($rule) === false || isset($rule['match']) === false || is_array($rule['match']) === false) {
                    continue;
                }

                $match = [];
                foreach ($rule['match'] as $key => $condition) {
                    $newKey = ($map[$key] ?? $key);
                    // A target key that already exists wins over the source
                    // duplicate — never clobber a rule the admin already fixed.
                    if ($newKey !== $key && array_key_exists($newKey, $rule['match']) === true) {
                        $dropped[] = "{$action}[{$index}].{$key}";
                        continue;
                    }

                    $match[$newKey] = $condition;
                }

                $authorization[$action][$index]['match'] = $match;
            }
        }

        return $authorization;

    }//end renameMatchKeys()

    /**
     * Detect the old single-rule shape.
     *
     * Old shape (before this repair):
     *
     *   read: [
     *     { group: public, match: { publicationDate: { $lte: $now } } },
     *     "authenticated"     (optional third element)
     *   ]
     *
     * Any deviation from this shape (extra rules, different match keys,
     * additional operators on publicationDate) is considered admin-customised
     * and left alone.
     *
     * @param array $read The current read-block array.
     *
     * @return bool True when the block matches the pre-fix single-rule shape.
     */
    private function isSingleRuleShape(array $read): bool
    {
        // Expected shape: exactly one conditional public rule + optional simple
        // string elements (e.g., "authenticated"). More than one conditional
        // rule means admin has customised, and any two-rule shape (post-fix)
        // will have exactly two conditional public rules.
        $conditionalCount = 0;
        $matchedShape    = false;
        foreach ($read as $element) {
            if (is_string($element) === true) {
                // Simple element like "authenticated" or "public" — allowed.
                continue;
            }

            if (is_array($element) === false) {
                return false;
            }

            $conditionalCount++;
            if (($element['group'] ?? null) !== 'public') {
                return false;
            }

            $match = ($element['match'] ?? []);
            if (is_array($match) === false) {
                return false;
            }

            // Old shape: exactly one match key, `publicationDate: { $lte: $now }`.
            if (count($match) !== 1 || isset($match['publicationDate']) === false) {
                return false;
            }

            $publicationDate = $match['publicationDate'];
            if (is_array($publicationDate) === false
                || count($publicationDate) !== 1
                || ($publicationDate['$lte'] ?? null) !== '$now'
            ) {
                return false;
            }

            $matchedShape = true;
        }//end foreach

        // Exactly one conditional public rule with the old-shape match => needs upgrade.
        return $matchedShape === true && $conditionalCount === 1;

    }//end isSingleRuleShape()

    /**
     * Build the two-rule shape while preserving any non-conditional
     * elements (e.g., "authenticated") from the existing read block.
     *
     * @param array $existing The existing read-block array (must match single-rule shape).
     *
     * @return array The two-rule read block.
     */
    private function buildTwoRuleRead(array $existing): array
    {
        $twoRule = [
            [
                'group' => 'public',
                'match' => [
                    'publicationDate'   => ['$lte' => '$now'],
                    'depublicationDate' => ['$gte' => '$now'],
                ],
            ],
            [
                'group' => 'public',
                'match' => [
                    'publicationDate'   => ['$lte' => '$now'],
                    'depublicationDate' => ['$exists' => false],
                ],
            ],
        ];

        // Preserve simple-string elements (like "authenticated") from the
        // existing read block, in their original order after the two new rules.
        foreach ($existing as $element) {
            if (is_string($element) === true) {
                $twoRule[] = $element;
            }
        }

        return $twoRule;

    }//end buildTwoRuleRead()
}//end class
