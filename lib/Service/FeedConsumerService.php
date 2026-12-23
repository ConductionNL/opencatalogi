<?php

/**
 * OpenCatalogi Feed Consumer Service.
 *
 * Gives an outside consumer its own keys for one catalogue's protected feeds
 * (integration-feed-consumer-credentials). A consumer acts as a Nextcloud
 * account the app creates, in one group per catalogue, so OpenRegister's schema
 * authorization keeps deciding what it reads. A key reads
 * `oc_<consumerId>.<keyId>.<secret>`: the consumer and key ids make the lookup
 * one read, and only a one-way hash of the secret is stored, so the secret
 * exists only in the answer that creates it.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\FeedConsumerServiceInterface;
use OCA\OpenCatalogi\Service\Portal\PortalObjectStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use OutOfBoundsException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Issues, verifies and revokes the keys of feed consumers.
 *
 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) one cohesive class; the units are already small (opencatalogi main-green 2026-12-23)
 */
class FeedConsumerService implements FeedConsumerServiceInterface {

	/**
	 * The consumer schema in the publication register.
	 */
	public const SCHEMA = 'feedConsumer';

	/**
	 * What every key starts with.
	 */
	public const KEY_PREFIX = 'oc_';

	/**
	 * The most keys a consumer holds unrevoked: an old and a new one while it switches.
	 */
	public const MAX_ACTIVE_KEYS = 2;

	/**
	 * Seconds between two writes of a key's last use.
	 */
	public const LAST_USED_INTERVAL = 3600;

	/**
	 * The prefix of the Nextcloud account a consumer acts as.
	 */
	public const ACCOUNT_PREFIX = FeedConsumerAccounts::ACCOUNT_PREFIX;

	/**
	 * The prefix of a catalogue's consumer group.
	 */
	public const GROUP_PREFIX = FeedConsumerAccounts::GROUP_PREFIX;

	/**
	 * The most consumers one catalogue lists.
	 */
	private const LIST_LIMIT = 1000;

	/**
	 * Constructor.
	 *
	 * @param PortalObjectStore    $store    Reads and writes publication-register objects as the system.
	 * @param FeedConsumerAccounts $accounts Creates and finds the consumer accounts.
	 * @param IHasher              $hasher   Hashes and verifies key secrets.
	 * @param ISecureRandom        $random   Key ids and secrets.
	 * @param ITimeFactory         $time     The clock.
	 * @param LoggerInterface      $logger   The logger.
	 */
	public function __construct(
		private readonly PortalObjectStore $store,
		private readonly FeedConsumerAccounts $accounts,
		private readonly IHasher $hasher,
		private readonly ISecureRandom $random,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Add a consumer to a catalogue, with an account of its own in the catalogue's consumer group.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 * @param array<string, mixed> $input   name, contact.
	 *
	 * @return array<string, mixed> The consumer, without key verifiers.
	 *
	 * @throws InvalidArgumentException When the name, contact or catalogue is refused.
	 * @throws RuntimeException When the account cannot be created.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function addConsumer(array $catalog, array $input): array {
		$name = $this->records()->text(input: $input, field: 'name', max: 200, required: true);
		$contact = $this->records()->text(input: $input, field: 'contact', max: 255, required: false);
		$catalogId = $this->records()->catalogId(catalog: $catalog);
		$catalogSlug = (string)($catalog['slug'] ?? '');
		if ($catalogSlug === '') {
			throw new InvalidArgumentException('The catalogue has no slug');
		}

		$user = $this->accounts->create(name: $name, catalogSlug: $catalogSlug);

		$data = ['name' => $name, 'contact' => $contact, 'catalog' => $catalogId, 'account' => $user->getUID(), 'enabled' => true, 'keys' => []];
		$consumer = $this->store->save(schema: self::SCHEMA, data: $data);

		return $this->publicView(consumer: $consumer);
	}//end addConsumer()

	/**
	 * The consumers of a catalogue, without key verifiers.
	 *
	 * @param string $catalogId The catalogue id.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-keys-rotate-without-an-outage-req-fcc-003
	 */
	public function consumersOf(string $catalogId): array {
		if ($catalogId === '') {
			return [];
		}

		$rows = $this->store->findWhere(schema: self::SCHEMA, filters: ['catalog' => $catalogId], limit: self::LIST_LIMIT);
		return array_values(array_map(fn (array $consumer): array => $this->publicView(consumer: $consumer), $rows));
	}//end consumersOf()

	/**
	 * One consumer of a catalogue, without key verifiers.
	 *
	 * @param string $catalogId  The catalogue id.
	 * @param string $consumerId The consumer id.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws OutOfBoundsException When the catalogue has no such consumer.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-a-key-reads-only-its-catalogues-protected-feeds-req-fcc-002
	 */
	public function consumerOf(string $catalogId, string $consumerId): array {
		$consumer = $this->consumer(consumerId: $consumerId);
		if ($catalogId === '' || (string)($consumer['catalog'] ?? '') !== $catalogId) {
			throw new OutOfBoundsException('Feed consumer not found');
		}

		return $this->publicView(consumer: $consumer);
	}//end consumerOf()

	/**
	 * Generate a key for a consumer. The key is in this answer and nowhere else;
	 * the consumer keeps only a hash of its secret.
	 *
	 * @param string               $consumerId The consumer id.
	 * @param array<string, mixed> $input      label, expiresAt (ISO 8601, in the future).
	 *
	 * @return array{key: string, consumer: array<string, mixed>}
	 *
	 * @throws OutOfBoundsException When there is no such consumer.
	 * @throws InvalidArgumentException When the consumer is disabled, holds two active keys or the input is refused.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-keys-rotate-without-an-outage-req-fcc-003
	 */
	public function generateKey(string $consumerId, array $input): array {
		$consumer = $this->consumer(consumerId: $consumerId);
		if (($consumer['enabled'] ?? true) === false) {
			throw new InvalidArgumentException('A disabled consumer gets no new keys');
		}

		$keys = $this->records()->keysOf(consumer: $consumer);
		if (count(array_filter($keys, fn (array $key): bool => $this->isActive(key: $key))) >= self::MAX_ACTIVE_KEYS) {
			throw new InvalidArgumentException('A consumer holds at most two active keys; revoke one first');
		}

		[$key, $secret] = $this->newKey(input: $input);
		$consumer['keys'] = array_merge($keys, [$key]);
		$saved = $this->store->save(schema: self::SCHEMA, data: $consumer, id: $consumerId);

		return ['key' => self::KEY_PREFIX.$consumerId.'.'.$key['id'].'.'.$secret, 'consumer' => $this->publicView(consumer: $saved)];
	}//end generateKey()

	/**
	 * A new key record with its secret hashed, and the plain secret to show once.
	 *
	 * @param array<string, mixed> $input The posted key fields.
	 *
	 * @return array{0: array<string, mixed>, 1: string} The key record to store and the plain secret.
	 */
	private function newKey(array $input): array {
		$label = $this->records()->text(input: $input, field: 'label', max: 100, required: false);
		$expiresAt = $this->expiry(input: $input);
		$keyId = $this->random->generate(16, ISecureRandom::CHAR_LOWER.ISecureRandom::CHAR_DIGITS);
		$secret = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);

		$key = ['id' => $keyId, 'label' => $label, 'hash' => $this->hasher->hash($secret), 'createdAt' => $this->now()];

		// A moment that has not happened (expiry, last use, revocation) is left
		// out rather than stored as null: the schema types each as one string.
		if ($expiresAt !== null) {
			$key['expiresAt'] = $expiresAt;
		}

		return [$key, $secret];
	}//end newKey()

	/**
	 * Revoke one key of a consumer. Revoking a revoked key keeps its first revocation time.
	 *
	 * @param string $consumerId The consumer id.
	 * @param string $keyId      The key id.
	 *
	 * @return array<string, mixed> The consumer, without key verifiers.
	 *
	 * @throws OutOfBoundsException When there is no such consumer or key.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-keys-rotate-without-an-outage-req-fcc-003
	 */
	public function revokeKey(string $consumerId, string $keyId): array {
		$consumer = $this->consumer(consumerId: $consumerId);
		$keys = $this->records()->keysOf(consumer: $consumer);
		$index = $this->records()->keyIndex(keys: $keys, keyId: $keyId);
		if ($index === null) {
			throw new OutOfBoundsException('Key not found');
		}

		if (($keys[$index]['revokedAt'] ?? null) === null) {
			$keys[$index]['revokedAt'] = $this->now();
		}

		$consumer['keys'] = $keys;
		return $this->publicView(consumer: $this->store->save(schema: self::SCHEMA, data: $consumer, id: $consumerId));
	}//end revokeKey()

	/**
	 * Disable a consumer and the account it acts as.
	 *
	 * @param string $consumerId The consumer id.
	 *
	 * @return array<string, mixed> The consumer, without key verifiers.
	 *
	 * @throws OutOfBoundsException When there is no such consumer.
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
	 */
	public function disableConsumer(string $consumerId): array {
		$consumer = $this->consumer(consumerId: $consumerId);
		$user = $this->accounts->find(uid: (string)($consumer['account'] ?? ''));
		if ($user !== null) {
			$user->setEnabled(false);
		}

		$consumer['enabled'] = false;
		return $this->publicView(consumer: $this->store->save(schema: self::SCHEMA, data: $consumer, id: $consumerId));
	}//end disableConsumer()

	/**
	 * Let a consumer act for signed-in readers, or stop it (REQ-PSR-003).
	 *
	 * A portal holding a key of such a consumer may read a publication limited
	 * to signed-in readers for a reader whose login level it sends.
	 *
	 * @param string $consumerId The consumer id.
	 * @param bool   $allowed    Whether it may.
	 *
	 * @return array<string, mixed> The consumer, without verifiers.
	 *
	 * @throws OutOfBoundsException When the consumer does not exist.
	 *
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
	 */
	public function setActForSignedInReaders(string $consumerId, bool $allowed): array {
		$consumer = $this->consumer(consumerId: $consumerId);
		$consumer['actForSignedInReaders'] = $allowed;

		return $this->publicView(consumer: $this->store->save(schema: self::SCHEMA, data: $consumer, id: $consumerId));
	}//end setActForSignedInReaders()

	/**
	 * The consumer and account a presented key belongs to, or null when the key
	 * is malformed, unknown, revoked, expired or wrong, or its consumer or
	 * account is disabled. A key that passes has its last use recorded, at most hourly.
	 *
	 * @param string $presented The key as sent.
	 *
	 * @return array{consumer: array<string, mixed>, user: IUser}|null
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-a-key-reads-only-its-catalogues-protected-feeds-req-fcc-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function authenticate(string $presented): ?array {
		$verified = $this->verifiedConsumer(presented: $presented);
		if ($verified === null) {
			return null;
		}

		$consumer = $verified['consumer'];
		$user     = $this->enabledAccount(consumer: $consumer);
		if ($user === null) {
			return null;
		}

		$this->recordUse(consumer: $consumer, use: ['consumerId' => $verified['consumerId'], 'index' => $verified['index']]);
		return ['consumer' => $this->publicView(consumer: $consumer), 'user' => $user];
	}//end authenticate()

	/**
	 * The enabled consumer a parsed key belongs to and the index of the key that matched, or null.
	 *
	 * @param string $presented The key as sent.
	 *
	 * @return array{consumer: array<string, mixed>, consumerId: mixed, index: mixed}|null
	 */
	private function verifiedConsumer(string $presented): ?array {
		$parts = $this->records()->parseKey(presented: $presented);
		if ($parts === null) {
			return null;
		}

		$consumer = $this->enabledConsumer(consumerId: $parts['consumerId']);
		if ($consumer === null) {
			return null;
		}

		$index = $this->verifiedKeyIndex(consumer: $consumer, parts: $parts);
		if ($index === null) {
			return null;
		}

		return ['consumer' => $consumer, 'consumerId' => $parts['consumerId'], 'index' => $index];
	}//end verifiedConsumer()

	/**
	 * The consumer with this id, unless it is unknown or switched off.
	 *
	 * @param string $consumerId The consumer's id from the presented key.
	 *
	 * @return array<string, mixed>|null The consumer, or null when it is unknown or disabled.
	 */
	private function enabledConsumer(string $consumerId): ?array {
		$consumer = $this->store->find(schema: self::SCHEMA, id: $consumerId);
		if ($consumer === null || ($consumer['enabled'] ?? true) === false) {
			return null;
		}

		return $consumer;
	}//end enabledConsumer()

	/**
	 * The consumer's Nextcloud account, unless it is missing or disabled.
	 *
	 * @param array<string, mixed> $consumer The consumer.
	 *
	 * @return IUser|null The account, or null when it is missing or disabled.
	 */
	private function enabledAccount(array $consumer): ?IUser {
		$user = $this->accounts->find(uid: (string)($consumer['account'] ?? ''));
		if ($user === null || $user->isEnabled() === false) {
			return null;
		}

		return $user;
	}//end enabledAccount()

	/**
	 * The position of the presented key among the consumer's keys, when it is active and its secret verifies.
	 *
	 * @param array<string, mixed>  $consumer The consumer.
	 * @param array<string, string> $parts    The presented key: consumerId, keyId and secret.
	 *
	 * @return int|null The key's position, or null when the key is unknown, inactive or wrong.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function verifiedKeyIndex(array $consumer, array $parts): ?int {
		$keys  = $this->records()->keysOf(consumer: $consumer);
		$index = $this->records()->keyIndex(keys: $keys, keyId: $parts['keyId']);
		if ($index === null || $this->isActive(key: $keys[$index]) === false) {
			return null;
		}

		if ($this->hasher->verify($parts['secret'], (string)($keys[$index]['hash'] ?? '')) === false) {
			return null;
		}

		return $index;
	}//end verifiedKeyIndex()

	/**
	 * The instance-wide account list the OOAPI feed also accepts.
	 *
	 * @return array{accounts: list<string>, everyAccount: bool, setting: string}
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-account-based-access-keeps-working-and-is-visible-req-fcc-004
	 */
	public function instanceAccounts(): array {
		return $this->accounts->instanceAccounts();
	}//end instanceAccounts()

	/**
	 * Write the key's last use when the previous write is an hour old or more.
	 * A failed write never refuses the request.
	 *
	 * @param array<string, mixed>                $consumer The consumer as stored.
	 * @param array{consumerId: string, index: int} $use      The consumer id and the index of the key used.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-keys-rotate-without-an-outage-req-fcc-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function recordUse(array $consumer, array $use): void {
		['consumerId' => $consumerId, 'index' => $index] = $use;
		$keys = $this->records()->keysOf(consumer: $consumer);
		$last = $this->records()->timestamp(value: ($keys[$index]['lastUsedAt'] ?? null));
		if ($last !== null && ($this->time->getTime() - $last) < self::LAST_USED_INTERVAL) {
			return;
		}

		$keys[$index]['lastUsedAt'] = $this->now();
		$consumer['keys'] = $keys;
		try {
			$this->store->save(schema: self::SCHEMA, data: $consumer, id: $consumerId);
		} catch (Throwable $e) {
			$this->logger->warning('OpenCatalogi: could not record a feed key use', ['reason' => $e->getMessage()]);
		}
	}//end recordUse()

	/**
	 * Whether a key is neither revoked nor expired.
	 *
	 * @param array<string, mixed> $key The key.
	 *
	 * @return bool
	 */
	private function isActive(array $key): bool {
		if (($key['revokedAt'] ?? null) !== null) {
			return false;
		}

		$expires = $this->records()->timestamp(value: ($key['expiresAt'] ?? null));
		return $expires === null || $expires > $this->time->getTime();
	}//end isActive()

	/**
	 * A consumer by id.
	 *
	 * @param string $consumerId The consumer id.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws OutOfBoundsException When there is none.
	 */
	private function consumer(string $consumerId): array {
		$consumer = $this->store->find(schema: self::SCHEMA, id: $consumerId);
		if ($consumer === null) {
			throw new OutOfBoundsException('Feed consumer not found');
		}

		return $consumer;
	}//end consumer()

	/**
	 * The consumer as an administrator sees it: every key without its verifier.
	 *
	 * @param array<string, mixed> $consumer The consumer as stored.
	 *
	 * @return array<string, mixed>
	 */
	private function publicView(array $consumer): array {
		$consumer['keys'] = array_map(
			static function (array $key): array {
				unset($key['hash']);
				return $key;
			},
			$this->records()->keysOf(consumer: $consumer)
		);

		return $consumer;
	}//end publicView()

	/**
	 * The key's expiry: none, or a moment in the future.
	 *
	 * @param array<string, mixed> $input The input.
	 *
	 * @return string|null The expiry in ISO 8601, or null.
	 *
	 * @throws InvalidArgumentException When it is not a date or not in the future.
	 */
	private function expiry(array $input): ?string {
		$value = $input['expiresAt'] ?? null;
		if ($value === null || $value === '') {
			return null;
		}

		$stamp = $this->records()->timestamp(value: $value);
		if ($stamp === null || $stamp <= $this->time->getTime()) {
			throw new InvalidArgumentException('expiresAt must be a date in the future');
		}

		return gmdate('c', $stamp);
	}//end expiry()

	/**
	 * Now, in ISO 8601.
	 *
	 * @return string
	 */
	private function now(): string {
		return gmdate('c', $this->time->getTime());
	}//end now()

	/**
	 * The reader of consumer records and presented keys.
	 *
	 * @return FeedConsumerRecords The helper.
	 */
	private function records(): FeedConsumerRecords {
		return new FeedConsumerRecords();
	}//end records()
}//end class
