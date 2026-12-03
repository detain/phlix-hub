<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\OAuth;

use InvalidArgumentException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Http\Controllers\OAuthController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthClient;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Workerman\MySQL\Connection;

use function base64_decode;
use function base64_encode;
use function hash;
use function is_string;
use function str_contains;
use function strlen;
use function strpos;
use function substr;

/**
 * Unit tests for {@see OAuthClient}, with the redirect-URI matcher as the
 * centrepiece, plus the RFC 6749 §2.3.1 Basic-credentials decode seam of
 * {@see OAuthController} (S-hub-identity-19).
 *
 * @package Phlix\Hub\Tests\Unit\OAuth
 */
final class OAuthClientTest extends TestCase
{
    private const REDIRECT = 'https://layla.amazon.com/api/skill/link/M2ABCDEFG';

    /**
     * @param list<string> $redirectUris
     * @param list<string> $scopes
     */
    private static function client(
        array $redirectUris = [self::REDIRECT],
        array $scopes = [OAuthScopes::PROFILE_READ, McpScopes::LIBRARY_READ],
        ?string $secret = null,
    ): OAuthClient {
        return OAuthClient::create(
            'row-id',
            'alexa-skill',
            'Phlix for Alexa',
            $redirectUris,
            $scopes,
            $secret !== null,
            $secret !== null ? hash('sha256', $secret) : null,
        );
    }

    // ---- redirect_uri: exact, and only exact --------------------------------

    public function testAnExactlyRegisteredRedirectUriIsAccepted(): void
    {
        self::assertTrue(self::client()->allowsRedirectUri(self::REDIRECT));
    }

    /**
     * Every near-miss below is a real, documented code-exfiltration or
     * open-redirect vector. Each one is what a prefix, substring, origin or
     * trailing-slash-tolerant matcher would let through, and each sits beside
     * the exact-match control above.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function nearMissRedirectUriProvider(): iterable
    {
        yield 'trailing slash appended'   => [self::REDIRECT . '/'];
        yield 'path segment appended'     => [self::REDIRECT . '/evil'];
        yield 'query appended'            => [self::REDIRECT . '?next=https://evil.example'];
        yield 'fragment appended'         => [self::REDIRECT . '#evil'];
        yield 'suffix makes a new host'   => ['https://layla.amazon.com.evil.example/api/skill/link/M2ABCDEFG'];
        yield 'registered value is a prefix of the attacker host'
            => ['https://layla.amazon.com/api/skill/link/M2ABCDEFGH'];
        yield 'registered value embedded in a query'
            => ['https://evil.example/?u=' . self::REDIRECT];
        yield 'registered value embedded in a path'
            => ['https://evil.example/' . self::REDIRECT];
        yield 'scheme downgraded'         => ['http://layla.amazon.com/api/skill/link/M2ABCDEFG'];
        yield 'host case changed'         => ['https://LAYLA.amazon.com/api/skill/link/M2ABCDEFG'];
        yield 'path case changed'         => ['https://layla.amazon.com/api/skill/link/m2abcdefg'];
        yield 'userinfo injected'         => ['https://layla.amazon.com@evil.example/api/skill/link/M2ABCDEFG'];
        yield 'traversal'                 => ['https://layla.amazon.com/api/skill/link/M2ABCDEFG/../../evil'];
        yield 'truncated'                 => ['https://layla.amazon.com/api/skill/link/'];
        yield 'origin only'               => ['https://layla.amazon.com'];
        yield 'empty'                     => [''];
        yield 'whitespace padded'         => [' ' . self::REDIRECT];
        yield 'newline appended'          => [self::REDIRECT . "\n"];
        yield 'null byte appended'        => [self::REDIRECT . "\0"];
    }

    #[DataProvider('nearMissRedirectUriProvider')]
    public function testANearMissRedirectUriIsRefused(string $candidate): void
    {
        $client = self::client();

        self::assertFalse(
            $client->allowsRedirectUri($candidate),
            'redirect_uri matching must be whole-string; ' . var_export($candidate, true) . ' got through',
        );

        // The succeeding control, in the SAME test: this proves the matcher is
        // not simply returning false for everything.
        self::assertTrue($client->allowsRedirectUri(self::REDIRECT));
    }

    public function testEachOfSeveralRegisteredUrisMatchesAndNothingBetweenThemDoes(): void
    {
        $a = 'https://alexa.amazon.co.jp/api/skill/link/M2ABCDEFG';
        $b = 'https://layla.amazon.com/api/skill/link/M2ABCDEFG';
        $c = 'https://pitangui.amazon.com/api/skill/link/M2ABCDEFG';

        $client = self::client([$a, $b, $c]);

        self::assertTrue($client->allowsRedirectUri($a));
        self::assertTrue($client->allowsRedirectUri($b));
        self::assertTrue($client->allowsRedirectUri($c));
        self::assertFalse($client->allowsRedirectUri('https://amazon.com/api/skill/link/M2ABCDEFG'));
        self::assertFalse($client->allowsRedirectUri('https://layla.amazon.com/api/skill/link/'));
    }

    // ---- the empty-allow-list fail-open, refused at construction ------------

    public function testAClientWithNoRegisteredRedirectUrisCannotExist(): void
    {
        // The failure this refuses to allow: an empty list means the loop in
        // allowsRedirectUri() has nothing to compare against. This estate has
        // already shipped a rating cap built from [] that emitted no WHERE
        // clause and authorised everything.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no registered redirect URIs');

        self::client([]);
    }

    public function testAClientWhoseRedirectUrisAreAllBlankCannotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no registered redirect URIs');

        self::client(['', '']);
    }

    public function testAClientWithNoRecognisedScopesCannotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no recognised allowed scopes');

        self::client([self::REDIRECT], ['admin:*', 'nonsense']);
    }

    public function testAClientWithAnEmptyScopeListCannotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no recognised allowed scopes');

        self::client([self::REDIRECT], []);
    }

    public function testAConfidentialClientWithNoSecretHashCannotExist(): void
    {
        // It could never be authenticated, so it would be a client that is
        // permanently unusable — or, worse, one a lenient token endpoint waves
        // through.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('stores no secret hash');

        OAuthClient::create('row-id', 'c', 'C', [self::REDIRECT], [OAuthScopes::PROFILE_READ], true, null);
    }

    public function testAClientWithABlankClientIdCannotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('client_id must not be empty');

        OAuthClient::create('row-id', '', 'C', [self::REDIRECT], [OAuthScopes::PROFILE_READ], false, null);
    }

    public function testAValidClientIsBuiltAndNormalised(): void
    {
        // Control for every refusal above: the same factory does succeed.
        $client = self::client(
            [self::REDIRECT, '', '  '],
            [McpScopes::LIBRARY_READ, 'admin:*', OAuthScopes::PROFILE_READ],
        );

        self::assertSame('alexa-skill', $client->clientId);
        self::assertSame([self::REDIRECT], $client->redirectUris, 'blank URIs are dropped, not stored');
        self::assertSame(
            [OAuthScopes::PROFILE_READ, McpScopes::LIBRARY_READ],
            $client->allowedScopes,
            'unknown scopes are dropped and the order is normalised',
        );
        self::assertFalse($client->requiresSecret());
    }

    // ---- scope ceiling ------------------------------------------------------

    public function testPermitsAcceptsASubsetAndRefusesAnythingOutsideTheCeiling(): void
    {
        $client = self::client([self::REDIRECT], [OAuthScopes::PROFILE_READ, McpScopes::LIBRARY_READ]);

        // Controls.
        self::assertTrue($client->permits([OAuthScopes::PROFILE_READ]));
        self::assertTrue($client->permits([OAuthScopes::PROFILE_READ, McpScopes::LIBRARY_READ]));

        // Outside the ceiling.
        self::assertFalse($client->permits([McpScopes::PLAYBACK_CONTROL]));
        self::assertFalse($client->permits([OAuthScopes::PROFILE_READ, McpScopes::PLAYBACK_CONTROL]));
    }

    public function testPermitsRefusesAnEmptyScopeListRatherThanPassingItVacuously(): void
    {
        // A `foreach` over an empty list falls straight through to `return
        // true`. "Requested nothing recognised" must not read as "requested
        // nothing forbidden" — that is the fail-open reading.
        self::assertFalse(self::client()->permits([]));

        // Control.
        self::assertTrue(self::client()->permits([OAuthScopes::PROFILE_READ]));
    }

    // ---- client secret ------------------------------------------------------

    public function testAConfidentialClientVerifiesOnlyTheRightSecret(): void
    {
        $client = self::client([self::REDIRECT], [OAuthScopes::PROFILE_READ], 'super-secret-value');

        self::assertTrue($client->requiresSecret());
        self::assertTrue($client->verifySecret('super-secret-value'));

        self::assertFalse($client->verifySecret('super-secret-valu'));
        self::assertFalse($client->verifySecret('super-secret-value '));
        self::assertFalse($client->verifySecret('SUPER-SECRET-VALUE'));
        self::assertFalse($client->verifySecret(''));
        self::assertFalse(
            $client->verifySecret(hash('sha256', 'super-secret-value')),
            'presenting the stored HASH as the secret must not authenticate',
        );
    }

    public function testAPublicClientNeverVerifiesASecret(): void
    {
        $client = self::client();

        self::assertFalse($client->requiresSecret());
        self::assertFalse($client->verifySecret('anything'));
        self::assertFalse($client->verifySecret(''));
    }

    // ---- Basic credentials: RFC 6749 §2.3.1 percent-decode ------------------

    /**
     * Both halves of an `Authorization: Basic` credential arrive percent-encoded
     * (RFC 6749 §2.3.1 with Appendix B.3's urlencoding rules) and must be
     * decoded before the registry lookup and the secret comparison — an id or
     * secret containing `:`/`%`/`-` (on the wire as `%3A`/`%25`/`%2D`) could
     * otherwise never authenticate. The raw arm is the byte-identity control:
     * ids and secrets this estate mints are lowercase hex, decoding is the
     * identity there, and that path must stay byte-unchanged.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function basicCredentialsDecodeProvider(): iterable
    {
        yield 'percent-encoded id and secret authenticate only decoded' => [
            'Basic ' . base64_encode('callback%2Dclient:sup3r%3As3cr3t%25final'),
            'callback-client',
            'sup3r:s3cr3t%final',
            false,
        ];

        yield 'raw hex id and secret pass through byte-identical' => [
            'Basic ' . base64_encode(
                'd4e8a1f0b7c3429e9e1f5d2c8b7a6f0e'
                    . ':2f6a9c0e1b2d3c4f5061728394a5b6c7d8e9f0a1b2c3d4e5f6071829a3b4c5d6',
            ),
            'd4e8a1f0b7c3429e9e1f5d2c8b7a6f0e',
            '2f6a9c0e1b2d3c4f5061728394a5b6c7d8e9f0a1b2c3d4e5f6071829a3b4c5d6',
            true,
        ];
    }

    #[DataProvider('basicCredentialsDecodeProvider')]
    public function testBasicCredentialsDecodeTheirPartsBeforeAuthentication(
        string $authorization,
        string $storedClientId,
        string $storedSecret,
        bool $wireValueVerifies,
    ): void {
        // 1. Extraction seam — both parts decoded, byte-exact.
        $extract = new ReflectionMethod(OAuthController::class, 'basicCredentials');
        self::assertSame(
            ['id' => $storedClientId, 'secret' => $storedSecret],
            $extract->invoke(null, self::headerRequest($authorization)),
        );

        // 2. Authentication seam — the decoded id reaches the registry lookup
        //    and the decoded secret reaches the hash comparison. A dropped
        //    urldecode lands this arm on unknown_client (null) instead.
        $authenticate = new ReflectionMethod(OAuthController::class, 'authenticateClient');
        $authenticated = $authenticate->invoke(
            $this->makeDecodingController($storedClientId, $storedSecret),
            self::headerRequest($authorization),
        );

        self::assertInstanceOf(OAuthClient::class, $authenticated);
        self::assertSame($storedClientId, $authenticated->clientId);

        // 3. Mutation witness — does the secret exactly as delivered on the
        //    wire (before any decoding) verify? False for the encoded arm:
        //    checking that value is precisely what a missing decode would do,
        //    and it fails the hash — invalid_client. True for the raw hex arm:
        //    the bytes are identical, so the pass-through is byte-unchanged.
        $wire = base64_decode(substr($authorization, strlen('Basic ')), true);
        self::assertIsString($wire);
        $colon = strpos($wire, ':');
        self::assertIsInt($colon);
        self::assertSame(
            $wireValueVerifies,
            $authenticated->verifySecret(substr($wire, $colon + 1)),
        );
    }

    /**
     * A token POST carrying only the `Authorization` header under test.
     */
    private static function headerRequest(string $authorization): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/oauth/token';
        $request->headers = ['AUTHORIZATION' => $authorization];

        return $request;
    }

    /**
     * Controller whose registry answers the ONE oauth_clients lookup from an
     * in-memory row (the projecting fixture pattern from the rate-limit
     * tests — the registry is final and cannot be mocked, and answering by the
     * DECODED id is the point of this step).
     */
    private function makeDecodingController(string $clientId, string $secret): OAuthController
    {
        $row = [
            'id'                 => 'aaaaaaaa-0000-4000-8000-000000000001',
            'client_id'          => $clientId,
            'name'               => 'Decode Probe',
            'redirect_uris'      => self::REDIRECT,
            'allowed_scopes'     => OAuthScopes::PROFILE_READ,
            'is_confidential'    => '1',
            'client_secret_hash' => hash('sha256', $secret),
            'disabled_at'        => null,
        ];

        $db = $this->createMock(Connection::class);
        $db->expects(self::atLeastOnce())->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use ($row): array {
                if (!str_contains($sql, 'FROM oauth_clients')) {
                    self::fail('fixture saw a query it does not model: ' . $sql);
                }

                /** @var mixed $presented */
                $presented = $params['client_id'] ?? null;
                if (!is_string($presented)) {
                    self::fail('the lookup query must bind a string client_id');
                }

                return $presented === $row['client_id'] ? [$row] : [];
            },
        );

        return new OAuthController(
            new OAuthClientRegistry($db),
            new ConsentTicketService($db),
            new AuthorizationCodeService($db),
            new OAuthTokenService($db),
            $this->createStub(AuditLogger::class),
            $this->createStub(StructuredLogger::class),
            $this->createStub(UserRepository::class),
        );
    }
}
