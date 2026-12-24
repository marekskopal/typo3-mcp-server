<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\OAuth;

use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use const FILTER_FLAG_IPV4;
use const FILTER_VALIDATE_IP;
use const JSON_THROW_ON_ERROR;

readonly class ClientRepository
{
    public const int MAX_REDIRECT_URIS = 10;

    private const string TABLE = 'tx_msmcpserver_oauth_client';

    private const int MAX_REDIRECT_URI_LENGTH = 2000;

    /** Width of the `client_name` column. */
    public const int MAX_CLIENT_NAME_LENGTH = 255;

    public function __construct(private ConnectionPool $connectionPool)
    {
    }

    /**
     * Validate redirect URIs supplied at (unauthenticated) dynamic client registration.
     * Per RFC 8252 a public-client redirect URI must be https, an http loopback address,
     * or a private-use (reverse-domain) scheme — never plain http to a remote host.
     *
     * @param list<string> $redirectUris
     * @return string|null Error description, or null if every URI is acceptable.
     */
    public function validateRedirectUrisForRegistration(array $redirectUris): ?string
    {
        if (count($redirectUris) > self::MAX_REDIRECT_URIS) {
            return 'Too many redirect_uris (maximum ' . self::MAX_REDIRECT_URIS . ')';
        }

        foreach ($redirectUris as $uri) {
            if (strlen($uri) > self::MAX_REDIRECT_URI_LENGTH) {
                return 'redirect_uri exceeds maximum length';
            }

            if (!$this->isRegisterableRedirectUri($uri)) {
                return 'Invalid redirect_uri: ' . $uri;
            }
        }

        return null;
    }

    private function isRegisterableRedirectUri(string $uri): bool
    {
        $parsed = parse_url($uri);
        if ($parsed === false || !isset($parsed['scheme']) || !$this->isUnambiguousRedirectUri($uri)) {
            return false;
        }

        $scheme = strtolower($parsed['scheme']);
        $host = strtolower($parsed['host'] ?? '');

        if ($scheme === 'https') {
            return $host !== '';
        }

        // Plain http is only acceptable for loopback redirect URIs (RFC 8252 §7.3).
        if ($scheme === 'http') {
            return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        }

        // Private-use URI scheme for native apps must be reverse-domain (contain a dot).
        return str_contains($scheme, '.');
    }

    /**
     * Whether parse_url() and a browser are certain to read the same target from the URI.
     *
     * They disagree on malformed ones: in `http://evil.example\@localhost/cb` PHP sees the host
     * `localhost`, while a browser takes the backslash for a slash and goes to `evil.example`. So
     * only printable ASCII without a backslash or a fragment passes, and an http(s) URI must have a
     * plain host with nothing in front of it (no userinfo, no percent-encoding). A browser also reads
     * a host ending in a number as an IPv4 address (`3221226219` is `192.0.2.235`), so such a host
     * must be written as one, or the consent screen would show a name nobody can recognise.
     */
    private function isUnambiguousRedirectUri(string $uri): bool
    {
        if (preg_match('/^[\x21-\x7E]+$/D', $uri) !== 1 || strpbrk($uri, '\\#') !== false) {
            return false;
        }

        if (preg_match('/^https?:/i', $uri) !== 1) {
            return true;
        }

        if (preg_match('~^https?://([a-z0-9._-]+|\[[0-9a-f:.]+])(?::\d+)?(?:[/?]|$)~Di', $uri, $matches) !== 1) {
            return false;
        }

        return preg_match('/(?:^|\.)(?:\d+|0x[0-9a-f]*)\.?$/Di', $matches[1]) !== 1
            || filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    /**
     * Reduces an attacker-controlled client name to what the consent screen can show honestly.
     *
     * Control and format characters go (a bidi override reverses the displayed name, zero-width
     * joiners hide in it), runs of whitespace collapse so padding cannot push the rest of the
     * screen out of view, and the result is capped at the column width. Returns '' when nothing
     * displayable is left; the caller substitutes a default.
     */
    public static function normalizeClientName(string $clientName): string
    {
        $stripped = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cn}]+/u', '', $clientName);
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $stripped));

        return mb_substr($collapsed, 0, self::MAX_CLIENT_NAME_LENGTH);
    }

    /** @return array{uid: int, client_id: string, client_name: string, redirect_uris: string, be_user: int, dynamically_registered: int}|null */
    public function findByClientId(string $clientId): ?array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        /** @var array{uid: int, client_id: string, client_name: string, redirect_uris: string, be_user: int, dynamically_registered: int}|false $row */
        $row = $queryBuilder
            ->select('uid', 'client_id', 'client_name', 'redirect_uris', 'be_user', 'dynamically_registered')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('client_id', $queryBuilder->createNamedParameter($clientId)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('hidden', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
            )
            ->executeQuery()
            ->fetchAssociative();

        return $row !== false ? $row : null;
    }

    public function validateRedirectUri(string $clientId, string $redirectUri): bool
    {
        $client = $this->findByClientId($clientId);
        if ($client === null) {
            return false;
        }

        /** @var list<string> $allowedUris */
        $allowedUris = json_decode($client['redirect_uris'], true, 2, JSON_THROW_ON_ERROR);

        foreach ($allowedUris as $allowedUri) {
            if ($this->matchesRedirectUri($allowedUri, $redirectUri)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the client is bound to a backend user other than $beUserUid.
     *
     * An administrator can restrict a client to one account in the backend module ("Backend User
     * (optional, restricts authorization to this user)"); the row's `be_user` then names that
     * account and `0` means any user. Every place that turns a client into a grant — the consent
     * screen, the code exchange and the refresh — has to ask this, or the setting is decorative.
     *
     * @param array<string, mixed> $client a row as returned by findByClientId()
     */
    public function restrictsToAnotherUser(array $client, int $beUserUid): bool
    {
        $boundUser = $client['be_user'] ?? 0;
        $boundUserUid = is_numeric($boundUser) ? (int) $boundUser : 0;

        return $boundUserUid > 0 && $boundUserUid !== $beUserUid;
    }

    /**
     * True for a client that registered itself through RFC 7591 rather than being created by an
     * administrator in the backend module. The consent screen says so, because a self-registered
     * client's name is whatever the registrant typed.
     *
     * @param array<string, mixed> $client a row as returned by findByClientId()
     */
    public function isSelfRegistered(array $client): bool
    {
        $flag = $client['dynamically_registered'] ?? 0;

        return is_numeric($flag) && (int) $flag === 1;
    }

    /**
     * @param list<string> $redirectUris
     * @return array{client_id: string, client_name: string, redirect_uris: list<string>}
     */
    public function registerClient(string $clientName, array $redirectUris): array
    {
        $clientId = bin2hex(random_bytes(16));

        $now = time();
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->insert(self::TABLE, [
            'client_id' => $clientId,
            'client_name' => $clientName,
            'redirect_uris' => json_encode($redirectUris, JSON_THROW_ON_ERROR),
            'be_user' => 0,
            // Marks unauthenticated RFC 7591 registrations so mcp:cleanup can purge them when they
            // stay unused; clients created by an admin in the backend module are never purged.
            'dynamically_registered' => 1,
            'crdate' => $now,
            'tstamp' => $now,
        ]);

        return [
            'client_id' => $clientId,
            'client_name' => $clientName,
            'redirect_uris' => $redirectUris,
        ];
    }

    private function matchesRedirectUri(string $allowedUri, string $requestedUri): bool
    {
        // Also covers clients registered before the check existed. Everything below, and the host on
        // the consent screen, relies on parse_url() reading the URI as the browser will.
        if (!$this->isUnambiguousRedirectUri($requestedUri)) {
            return false;
        }

        $allowedParsed = parse_url($allowedUri);
        $requestedParsed = parse_url($requestedUri);

        if ($allowedParsed === false || $requestedParsed === false) {
            return false;
        }

        $allowedHost = $allowedParsed['host'] ?? '';
        $requestedHost = $requestedParsed['host'] ?? '';

        // Allow loopback redirect URIs to vary only by port (RFC 8252 §7.3); scheme, host,
        // path, and query must still match exactly.
        if (in_array($allowedHost, ['localhost', '127.0.0.1', '::1'], true)
            && $allowedHost === $requestedHost
            && ($allowedParsed['scheme'] ?? '') === ($requestedParsed['scheme'] ?? '')
            && ($allowedParsed['path'] ?? '/') === ($requestedParsed['path'] ?? '/')
            && ($allowedParsed['query'] ?? '') === ($requestedParsed['query'] ?? '')
        ) {
            return true;
        }

        return $allowedUri === $requestedUri;
    }
}
