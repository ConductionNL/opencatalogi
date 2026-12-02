<?php
/**
 * SSRF guard for outbound federation requests.
 *
 * Backport of the guard OpenCatalogi 1.0.11 carries in DirectoryService
 * (assertSafeOutboundUrl, isBlockedIp, safeGet), extracted into one class so
 * DirectoryService and BroadcastService share a single implementation.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

namespace OCA\OpenCatalogi\Service;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use OCP\IAppConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Validates outbound URLs before OpenCatalogi contacts another directory.
 *
 * Only http and https are allowed, and the host may not be, or resolve to, a
 * loopback, private, link-local, unique-local, reserved or cloud-metadata
 * address. Redirects are never followed blindly: safeGet() re-validates every
 * hop.
 *
 * Two opt-ins exist for test rigs, both OFF by default and both identical to
 * 1.0.11 so the configuration carries over on upgrade:
 * - `local_federation_hosts`: comma-separated host names that skip the guard;
 * - `allow_internal_directories` = yes: private ranges are allowed (logged at
 *   WARNING); loopback, 0.0.0.0/:: and 169.254.169.254 stay blocked.
 */
class OutboundUrlGuard
{

    /**
     * The name of the app.
     *
     * @var string
     */
    private string $appName = 'opencatalogi';

    /**
     * Maximum number of redirects safeGet() follows.
     *
     * @var int
     */
    private const MAX_REDIRECTS = 5;

    /**
     * Addresses that are refused whatever the configuration says.
     *
     * @var string[]
     */
    private const BLOCKED_EXACT = [
        '169.254.169.254',
        '::1',
        '0.0.0.0',
        '::',
    ];

    /**
     * Constructor.
     *
     * @param IAppConfig      $config App configuration (opt-in switches).
     * @param LoggerInterface $logger Logger for the private-range bypass warning.
     */
    public function __construct(
        private readonly IAppConfig $config,
        private readonly LoggerInterface $logger,
    ) {

    }//end __construct()

    /**
     * Assert that a URL is safe to contact.
     *
     * @param string $url The URL to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException When the URL or its resolved host is not safe.
     */
    public function assertSafe(string $url): void
    {
        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['scheme']) === false || isset($parsed['host']) === false) {
            throw new InvalidArgumentException('Invalid directory URL provided');
        }

        $scheme = strtolower($parsed['scheme']);
        if (in_array($scheme, ['http', 'https'], true) === false) {
            throw new InvalidArgumentException('Directory URL scheme must be http or https');
        }

        $host = strtolower(trim($parsed['host'], '[]'));

        if ($this->isAllowlistedFederationHost($host) === true) {
            return;
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') === true
            || str_ends_with($host, '.localhost') === true
        ) {
            throw new InvalidArgumentException('Directory URL host is not allowed');
        }

        $ipsToCheck = $this->resolve($host);
        if (empty($ipsToCheck) === true) {
            throw new InvalidArgumentException('Directory URL host could not be resolved');
        }

        foreach ($ipsToCheck as $ipAddress) {
            if ($this->isBlockedIp($ipAddress) === true) {
                throw new InvalidArgumentException('Directory URL resolves to a disallowed (internal) address');
            }
        }

    }//end assertSafe()

    /**
     * Whether a URL passes assertSafe(), without throwing.
     *
     * @param string $url The URL to validate.
     *
     * @return boolean True when the URL may be contacted.
     */
    public function isSafe(string $url): bool
    {
        try {
            $this->assertSafe($url);
        } catch (InvalidArgumentException $e) {
            return false;
        }

        return true;

    }//end isSafe()

    /**
     * GET a validated URL, validating every redirect hop.
     *
     * @param Client               $client  The Guzzle client to use.
     * @param string               $url     The URL; it is validated here too.
     * @param array<string, mixed> $options Extra Guzzle options (redirects are always off).
     *
     * @return ResponseInterface The final response.
     *
     * @throws InvalidArgumentException When a hop is not safe or there are too many redirects.
     * @throws \GuzzleHttp\Exception\GuzzleException On transport errors.
     */
    public function safeGet(Client $client, string $url, array $options=[]): ResponseInterface
    {
        $this->assertSafe($url);

        $options[RequestOptions::ALLOW_REDIRECTS] = false;
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $client->get($current, $options);

            $status = $response->getStatusCode();
            if ($status < 300 || $status >= 400) {
                return $response;
            }

            $location = $response->getHeaderLine('Location');
            if ($location === '') {
                return $response;
            }

            $current = $this->resolveRedirect($current, $location);
            $this->assertSafe($current);
        }

        throw new InvalidArgumentException('Too many redirects while fetching directory');

    }//end safeGet()

    /**
     * Resolve a Location header against the URL that returned it.
     *
     * @param string $current  The URL that returned the redirect.
     * @param string $location The Location header value.
     *
     * @return string The absolute redirect target.
     */
    private function resolveRedirect(string $current, string $location): string
    {
        if (parse_url($location, PHP_URL_HOST) !== null) {
            if (str_starts_with($location, '//') === true) {
                return (parse_url($current, PHP_URL_SCHEME) ?? 'https').':'.$location;
            }

            return $location;
        }

        $base     = parse_url($current);
        $scheme   = ($base['scheme'] ?? 'https');
        $hostPart = ($base['host'] ?? '');
        if (isset($base['port']) === true) {
            $hostPart .= ':'.$base['port'];
        }

        if (str_starts_with($location, '/') === false) {
            $location = '/'.$location;
        }

        return $scheme.'://'.$hostPart.$location;

    }//end resolveRedirect()

    /**
     * Collect the IP addresses a host stands for.
     *
     * @param string $host Lower-cased host without IPv6 brackets.
     *
     * @return string[] The literal IP, or every A/AAAA address the host resolves to.
     */
    protected function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips     = [];
        $records = @dns_get_record($host, (DNS_A | DNS_AAAA));
        if (is_array($records) === true) {
            foreach ($records as $record) {
                if (isset($record['ip']) === true) {
                    $ips[] = $record['ip'];
                }

                if (isset($record['ipv6']) === true) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if (empty($ips) === true) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $resolved;
            }
        }

        return $ips;

    }//end resolve()

    /**
     * Whether an IP address may not be contacted.
     *
     * @param string $ipAddress The IP address.
     *
     * @return boolean True when the address is blocked.
     */
    private function isBlockedIp(string $ipAddress): bool
    {
        if (filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        $ipAddress = $this->unmapIpv4($ipAddress);

        if (in_array($ipAddress, self::BLOCKED_EXACT, true) === true) {
            return true;
        }

        // Loopback is never allowed, not even with allow_internal_directories.
        if (str_starts_with($ipAddress, '127.') === true) {
            return true;
        }

        $isPublic = filter_var(
            value: $ipAddress,
            filter: FILTER_VALIDATE_IP,
            options: (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        );
        if ($isPublic !== false && $this->isBlockedIpv6Prefix($ipAddress) === false) {
            return false;
        }

        if ($this->config->getValueString($this->appName, 'allow_internal_directories', 'no') !== 'yes') {
            return true;
        }

        $this->logger->warning(
            '[OpenCatalogi] SSRF guard bypassed for a private address: allow_internal_directories is ON',
            ['ip' => $ipAddress]
        );

        return false;

    }//end isBlockedIp()

    /**
     * Turn an IPv4-mapped IPv6 address (::ffff:a.b.c.d) into its IPv4 form.
     *
     * @param string $ipAddress A valid IP address.
     *
     * @return string The IPv4 address for a mapped address, else the input.
     */
    private function unmapIpv4(string $ipAddress): string
    {
        if (filter_var(value: $ipAddress, filter: FILTER_VALIDATE_IP, options: FILTER_FLAG_IPV6) === false) {
            return $ipAddress;
        }

        $packed = inet_pton($ipAddress);
        if ($packed !== false && strlen($packed) === 16
            && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff"
        ) {
            $ipv4 = inet_ntop(substr($packed, 12));
            if ($ipv4 !== false) {
                return $ipv4;
            }
        }

        return strtolower($ipAddress);

    }//end unmapIpv4()

    /**
     * Whether an IPv6 address is unique-local (fc00::/7) or link-local (fe80::/10).
     *
     * @param string $ipAddress The IP address.
     *
     * @return boolean True for a blocked IPv6 prefix.
     */
    private function isBlockedIpv6Prefix(string $ipAddress): bool
    {
        $lower = strtolower($ipAddress);
        foreach (['fc', 'fd', 'fe8', 'fe9', 'fea', 'feb'] as $prefix) {
            if (str_starts_with($lower, $prefix) === true) {
                return true;
            }
        }

        return false;

    }//end isBlockedIpv6Prefix()

    /**
     * Whether a host is on the local-federation allowlist.
     *
     * @param string $host Lower-cased host name.
     *
     * @return boolean True when explicitly allowlisted.
     */
    private function isAllowlistedFederationHost(string $host): bool
    {
        $allowlist = $this->config->getValueString($this->appName, 'local_federation_hosts', '');
        if ($allowlist === '') {
            return false;
        }

        $allowed = array_filter(array_map('trim', explode(',', strtolower($allowlist))));

        return in_array($host, $allowed, true);

    }//end isAllowlistedFederationHost()
}//end class
