<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\ErrorContract\Application;

use Erpify\Shared\ErrorContract\Application\RequestUriRedaction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RequestUriRedaction::class)]
final class RequestUriRedactionTest extends TestCase
{
    #[Test]
    #[DataProvider('provideItReplacesTheSensitiveValueAndKeepsItsKeyCases')]
    public function itReplacesTheSensitiveValueAndKeepsItsKey(string $requestUri, string $expected): void
    {
        $this->assertSame($expected, RequestUriRedaction::redact($requestUri));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideItReplacesTheSensitiveValueAndKeepsItsKeyCases(): iterable
    {
        yield from self::namedKeyCases();
        yield from self::searchGrammarCases();
    }

    /**
     * Axes addressed by their own parameter name — the secrets, and the identity axes the audit screen puts
     * in the document URL.
     *
     * @return iterable<string, array{string, string}>
     */
    private static function namedKeyCases(): iterable
    {
        yield 'single-use invitation/reset secret' => [
            '/accept-invitation?token=019f.aSecret',
            '/accept-invitation?token=REDACTED',
        ];

        yield 'mercure subscriber jwt' => [
            '/.well-known/mercure?authorization=eyJhbGciOi',
            '/.well-known/mercure?authorization=REDACTED',
        ];

        yield 'acting person id, as the audit document URL carries it' => [
            '/api/v1/backoffice/audit?actorId=019f-abc',
            '/api/v1/backoffice/audit?actorId=REDACTED',
        ];

        yield 'subject person id' => [
            '/api/v1/backoffice/audit?resourceId=019f-abc',
            '/api/v1/backoffice/audit?resourceId=REDACTED',
        ];

        yield 'correlation id, which reconstructs a session' => [
            '/api/v1/backoffice/audit?correlationId=019f-abc',
            '/api/v1/backoffice/audit?correlationId=REDACTED',
        ];

        yield 'a forward keyset cursor' => [
            '/api/v1/backoffice/users?sort=email&after=b3BhcXVl&limit=25',
            '/api/v1/backoffice/users?sort=email&after=REDACTED&limit=25',
        ];

        yield 'a backward keyset cursor, in any casing' => [
            '/api/v1/backoffice/users?Before=b3BhcXVl',
            '/api/v1/backoffice/users?Before=REDACTED',
        ];

        yield 'a keyset cursor spelled as an array, which fails mapping and is logged' => [
            '/api/v1/backoffice/users?after[]=b3BhcXVl&before%5B0%5D=b3BhcXVl&after[a][b]=b3BhcXVl',
            '/api/v1/backoffice/users?after[]=REDACTED&before%5B0%5D=REDACTED&after[a][b]=REDACTED',
        ];

        yield 'an array suffix is whole or it is another parameter' => [
            '/api/v1/backoffice/users?after[a]b=kept&after[=kept&[]after=kept&after[[a]=b3BhcXVl',
            '/api/v1/backoffice/users?after[a]b=kept&after[=kept&[]after=kept&after[[a]=REDACTED',
        ];

        yield 'a keyset cursor inside the session-expiry redirect' => [
            '/login?next=%2Fbackoffice%2Fusers%3Fafter%3Db3BhcXVl',
            '/login?next=' . \rawurlencode('/backoffice/users?after=REDACTED'),
        ];

        yield 'identity axes match irrespective of casing' => [
            '/api/v1/backoffice/audit?ACTORID=019f-abc&ResourceId=019f-def',
            '/api/v1/backoffice/audit?ACTORID=REDACTED&ResourceId=REDACTED',
        ];

        yield 'denylisted key as a substring' => [
            '/api/v1/backoffice/users?holder_email=someone@example.test',
            '/api/v1/backoffice/users?holder_email=REDACTED',
        ];
    }

    /**
     * The first length is past what a backtracking search for the suffix can answer, the second past what the engine
     * reads at all: a question it cannot answer is answered as sensitive.
     */
    public function testACursorUnderManySubKeysIsRedacted(): void
    {
        foreach ([200_000, 2_000_000] as $subKeys) {
            $uri = '/api/v1/backoffice/users?after' . \str_repeat('[a]', $subKeys);

            // Compared here because a failure would print both strings.
            $redacted = $uri . '=REDACTED' === RequestUriRedaction::redact($uri . '=b3BhcXVl');

            $this->assertTrue($redacted, $subKeys . ' sub-keys');
        }
    }

    /**
     * The positional search grammar, which carries the same identities under a key no name-based rule
     * reaches. The rule here is a PATTERN, so no filter index can outgrow it — which is the property the
     * cases below exist to pin, and the reason an index far past `SearchQuery::MAX_FILTERS` is used.
     *
     * @return iterable<string, array{string, string}>
     */
    private static function searchGrammarCases(): iterable
    {
        yield 'search value axis, percent-encoded as it travels on the wire' => [
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bfield%5D=actorId'
                . '&filters%5B0%5D%5Boperator%5D=eq&filters%5B0%5D%5Bvalue%5D=019f-abc',
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bfield%5D=actorId'
                . '&filters%5B0%5D%5Boperator%5D=eq&filters%5B0%5D%5Bvalue%5D=REDACTED',
        ];

        // The index deliberately sits far past `SearchQuery::MAX_FILTERS`: the API refuses such a filter,
        // but the log line is written before it validates anything, so the redaction has to hold over an
        // index no request will ever be served with.
        yield 'search value axis at an index past what the API accepts' => [
            '/api/v1/backoffice/audit?filters%5B23%5D%5Bvalue%5D=019f-abc',
            '/api/v1/backoffice/audit?filters%5B23%5D%5Bvalue%5D=REDACTED',
        ];

        yield 'search value axis in the repeated `in` form' => [
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bvalue%5D%5B%5D=019f-abc'
                . '&filters%5B0%5D%5Bvalue%5D%5B%5D=019f-def',
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bvalue%5D%5B%5D=REDACTED'
                . '&filters%5B0%5D%5Bvalue%5D%5B%5D=REDACTED',
        ];

        // The producer never double-encodes, so this is a crafted URI rather than one the app emits. It still
        // has to be redacted: what the rule protects is the log sink, and the sink records whatever the
        // caller sent. Over-redacting a log is the safe direction to be wrong in.
        yield 'search value axis, double-encoded' => [
            '/api/v1/backoffice/audit?filters%255B0%255D%255Bvalue%255D=019f-abc',
            '/api/v1/backoffice/audit?filters%255B0%255D%255Bvalue%255D=REDACTED',
        ];

        yield 'search value axis, encoded deeper still' => [
            '/api/v1/backoffice/audit?filters%25255B0%25255D%25255Bvalue%25255D=019f-abc',
            '/api/v1/backoffice/audit?filters%25255B0%25255D%25255Bvalue%25255D=REDACTED',
        ];

        // Five levels: the depth the loop DECODES to but, without a final check, never tests. The bound has
        // to be honoured where it is drawn rather than one decoding short of it, or the cap advertises a
        // reach it does not have.
        yield 'search value axis, encoded to the decode bound' => [
            '/api/v1/backoffice/audit?filters%252525255B0%252525255D%252525255Bvalue%252525255D=019f-abc',
            '/api/v1/backoffice/audit?filters%252525255B0%252525255D%252525255Bvalue%252525255D=REDACTED',
        ];

        // The array suffix is spelled `[]` by the PWA, `[0]` by `http_build_query`, axios with
        // `arrayFormat: "indices"` and jQuery. All three are the same axis to the server.
        yield 'search value axis in the explicitly indexed array form' => [
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bvalue%5D%5B0%5D=019f-abc',
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bvalue%5D%5B0%5D=REDACTED',
        ];

        yield 'search value axis with an empty index' => [
            '/api/v1/backoffice/audit?filters%5B%5D%5Bvalue%5D=019f-abc',
            '/api/v1/backoffice/audit?filters%5B%5D%5Bvalue%5D=REDACTED',
        ];
    }

    /**
     * The whole class of leak that a name-matching rule cannot see. When a session expires mid-investigation
     * the client redirects to `/login?next=<the audit URL>`, so the ids arrive under a name no denylist will
     * ever hold. Measured in the access log before this rule existed.
     */
    #[Test]
    #[DataProvider('provideItRedactsAnIdentifierCarriedInsideAValueCases')]
    public function itRedactsAnIdentifierCarriedInsideAValue(string $requestUri, string $expected): void
    {
        $this->assertSame($expected, RequestUriRedaction::redact($requestUri));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideItRedactsAnIdentifierCarriedInsideAValueCases(): iterable
    {
        yield 'the session-expiry redirect the PWA builds' => [
            '/login?next=%2Fbackoffice%2Faudit%3FactorId%3D019f-abc%26resourceId%3D019f-def'
                . '&reason=session-expired',
            '/login?next=%2Fbackoffice%2Faudit%3FactorId%3DREDACTED%26resourceId%3DREDACTED'
                . '&reason=session-expired',
        ];

        yield 'a nested search grammar' => [
            '/login?next=%2Fbackoffice%2Faudit%3Ffilters%5B0%5D%5Bvalue%5D%3D019f-abc',
            '/login?next=%2Fbackoffice%2Faudit%3Ffilters%5B0%5D%5Bvalue%5D%3DREDACTED',
        ];

        yield 'a nested secret' => [
            '/login?next=%2Faccept-invitation%3Ftoken%3D019f.s3cr3t',
            '/login?next=%2Faccept-invitation%3Ftoken%3DREDACTED',
        ];

        // A key is read through several decodings, so a value has to be too, or the same identifier walks
        // in simply by being wrapped one level deeper than the follower reaches.
        yield 'a nested URI whose query only surfaces after a second decoding' => [
            '/login?next=%252Fbackoffice%252Faudit%253FactorId%253D019f-abc',
            '/login?next=%2Fbackoffice%2Faudit%3FactorId%3DREDACTED',
        ];
    }

    /**
     * The identity axes are matched whole, so one byte of padding used to be enough to miss them. The
     * request 4xxs — no DTO property carries the padded name — and a 4xx is exactly what `fingers_crossed`
     * buffers and flushes on the next 5xx, so the value reaches the sink either way.
     */
    #[Test]
    #[DataProvider('provideItRedactsAnAxisPaddedToMissAWholeMatchCases')]
    public function itRedactsAnAxisPaddedToMissAWholeMatch(string $requestUri, string $expected): void
    {
        $this->assertSame($expected, RequestUriRedaction::redact($requestUri));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideItRedactsAnAxisPaddedToMissAWholeMatchCases(): iterable
    {
        yield 'a NUL byte' => [
            '/api/v1/backoffice/audit?actorId%00=019f-abc',
            '/api/v1/backoffice/audit?actorId%00=REDACTED',
        ];

        yield 'a newline' => [
            '/api/v1/backoffice/audit?actorId%0A=019f-abc',
            '/api/v1/backoffice/audit?actorId%0A=REDACTED',
        ];

        yield 'a space' => [
            '/api/v1/backoffice/audit?actorId%20=019f-abc',
            '/api/v1/backoffice/audit?actorId%20=REDACTED',
        ];

        // `+` is a space on the wire, so this is the same padding wearing the query-string spelling.
        yield 'a plus, which the wire spells for a space' => [
            '/api/v1/backoffice/audit?actor+Id=019f-abc',
            '/api/v1/backoffice/audit?actor+Id=REDACTED',
        ];

        yield 'padding inside the positional search grammar' => [
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bvalue%5D%20=019f-abc',
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bvalue%5D%20=REDACTED',
        ];

        yield 'padding around a denylisted secret' => [
            '/accept-invitation?to%00ken=019f.s3cr3t',
            '/accept-invitation?to%00ken=REDACTED',
        ];

        // PCRE's `\s` is ASCII-only. A caller spells a non-breaking space, an en quad or a BOM as easily as
        // a space, and the PWA's JS `\s` already covers all three — a class one side strips and the other
        // does not is the same id kept out of one sink and let into the other.
        yield 'a non-breaking space' => [
            '/api/v1/backoffice/audit?actorId%C2%A0=019f-abc',
            '/api/v1/backoffice/audit?actorId%C2%A0=REDACTED',
        ];

        yield 'an en quad' => [
            '/api/v1/backoffice/audit?actorId%E2%80%80=019f-abc',
            '/api/v1/backoffice/audit?actorId%E2%80%80=REDACTED',
        ];

        yield 'a byte-order mark' => [
            '/api/v1/backoffice/audit?actorId%EF%BB%BF=019f-abc',
            '/api/v1/backoffice/audit?actorId%EF%BB%BF=REDACTED',
        ];

        // The padding does not only hide the name, it splits the escape that would reveal it: `%250%0A0`
        // only heals into a decodable `%00` once the padding is gone, so the reduced form has to be what
        // the next decoding starts from rather than only what the comparison sees.
        yield 'padding splitting the escape that hides the name' => [
            '/api/v1/backoffice/audit?%250%0A0actorId=019f-abc',
            '/api/v1/backoffice/audit?%250%0A0actorId=REDACTED',
        ];
    }

    #[Test]
    #[DataProvider('provideItLeavesADiagnosticRequestUriByteIdenticalCases')]
    public function itLeavesADiagnosticRequestUriByteIdentical(string $requestUri): void
    {
        $this->assertSame($requestUri, RequestUriRedaction::redact($requestUri));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideItLeavesADiagnosticRequestUriByteIdenticalCases(): iterable
    {
        yield 'no query at all' => ['/api/v1/backoffice/users/019f-abc'];
        yield 'empty query' => ['/api/v1/backoffice/audit?'];
        yield 'the shape of a filtered search' => [
            '/api/v1/backoffice/audit?filters%5B0%5D%5Bfield%5D=level'
                . '&filters%5B0%5D%5Boperator%5D=eq&limit=25',
        ];
        yield 'a resource type is not a person id' => ['/api/v1/backoffice/audit?resourceType=User'];
        // A cursor key is matched whole: a parameter that merely contains the word is not one.
        yield 'a parameter that only contains a cursor key' => [
            '/api/v1/report?createdAfter=2026&beforeTax=1&afterwards[]=x',
        ];
        // Nothing to leak, and rewriting it would corrupt a shape the operator reads the request by.
        yield 'a valueless parameter' => ['/api/v1/backoffice/audit?debug'];
        // A value that IS a URI but carries nothing sensitive keeps the caller's bytes: following a value
        // must not become a licence to re-encode every request that happens to hold a link.
        yield 'a nested URI with nothing to redact' => [
            '/login?next=%2Fbackoffice%2Fbanks%3Fsort%3Dname%26limit%3D25',
        ];
        // A nested URI whose query is empty reaches "nothing to redact" through an empty string rather
        // than through the rules declining a pair, so the caller's bytes have to survive that path too.
        yield 'a nested URI with an empty query' => ['/login?next=%2Fbackoffice%2Fbanks%3F'];
    }

    /**
     * The path is what an operator reads first, and a redactor that mangled it would make the log line
     * useless in exactly the case it is written for.
     */
    #[Test]
    public function itNeverTouchesThePath(): void
    {
        $redacted = RequestUriRedaction::redact('/api/v1/backoffice/users/019f-abc?token=aSecret');

        $this->assertStringStartsWith('/api/v1/backoffice/users/019f-abc?', $redacted);
    }
}
