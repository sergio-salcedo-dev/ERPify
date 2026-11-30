<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Domain\IssuedRecoveryCodes;
use Erpify\Iam\Identity\Domain\RecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The recovery codes' shape and digest: ten distinct codes of twelve Crockford characters (60 bits each) shown in
 * three groups, a digest keyed by the factor's secret that the folded spellings of a code all reach, and no digest at
 * all for anything that does not fold to a recovery code — a six-digit authenticator code included.
 *
 * @internal
 */
#[CoversClass(CrockfordRecoveryCodeAlgorithm::class)]
#[CoversClass(IssuedRecoveryCodes::class)]
final class CrockfordRecoveryCodeAlgorithmTest extends TestCase
{
    private const string SECRET = 'twenty-bytes-secret!';

    #[Test]
    public function anIssueHoldsTenDistinctCodesInThreeGroupsOfFour(): void
    {
        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::SECRET);

        $this->assertCount(RecoveryCodeAlgorithm::CODES_PER_ISSUE, $issued->codes);
        $this->assertCount(RecoveryCodeAlgorithm::CODES_PER_ISSUE, \array_unique($issued->codes));
        $this->assertCount(RecoveryCodeAlgorithm::CODES_PER_ISSUE, \array_unique($issued->digests));

        foreach ($issued->codes as $code) {
            $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}(-[0-9A-HJKMNP-TV-Z]{4}){2}$/D', $code);
        }
    }

    /**
     * Each code carries sixty bits — twelve characters, each drawn from all thirty-two symbols. Twenty issues draw
     * 2 400 characters, so a symbol the generator never draws reds this, while a sound generator misses one with a
     * probability below 1e-30.
     */
    #[Test]
    public function eachCharacterIsDrawnFromTheWholeAlphabet(): void
    {
        $algorithm = new CrockfordRecoveryCodeAlgorithm();
        $seen = [];

        for ($issue = 0; $issue < 20; ++$issue) {
            foreach ($algorithm->issue(self::SECRET)->codes as $code) {
                $folded = \str_replace('-', '', $code);
                $this->assertSame(CrockfordRecoveryCodeAlgorithm::CODE_LENGTH, \strlen($folded));
                $seen = [...$seen, ...\str_split($folded)];
            }
        }

        $distinct = \array_values(\array_unique($seen));
        \sort($distinct);
        $alphabet = \str_split(CrockfordRecoveryCodeAlgorithm::ALPHABET);
        \sort($alphabet);

        $this->assertSame($alphabet, $distinct);
    }

    #[Test]
    public function theDigestOfEachIssuedCodeIsTheOneIssuedBesideIt(): void
    {
        $algorithm = new CrockfordRecoveryCodeAlgorithm();
        $issued = $algorithm->issue(self::SECRET);

        foreach ($issued->codes as $position => $code) {
            $this->assertSame($issued->digests[$position] ?? null, $algorithm->digest(self::SECRET, $code));
            $this->assertStringNotContainsString(\str_replace('-', '', $code), $issued->digests[$position] ?? '');
        }
    }

    #[Test]
    #[DataProvider('provideEverySpellingAPersonMightTypeReachesTheSameDigestCases')]
    public function everySpellingAPersonMightTypeReachesTheSameDigest(string $typed): void
    {
        $algorithm = new CrockfordRecoveryCodeAlgorithm();

        $this->assertSame($algorithm->digest(self::SECRET, '7KQ2-M9XH-410A'), $algorithm->digest(self::SECRET, $typed));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEverySpellingAPersonMightTypeReachesTheSameDigestCases(): iterable
    {
        yield 'lower case' => ['7kq2-m9xh-410a'];
        yield 'without hyphens' => ['7KQ2M9XH410A'];
        yield 'with spaces' => ['7KQ2 M9XH 410A'];
        yield 'I and L for one, O for zero' => ['7KQ2-M9XH-4IOA'];
        yield 'L for one' => ['7KQ2-M9XH-4lOa'];
        yield 'tabs and a line break' => ["7KQ2\tM9XH\n410A"];
        yield 'non-breaking spaces' => ["7KQ2\u{00A0}M9XH\u{00A0}410A"];
        yield 'en and em dashes' => ["7KQ2\u{2013}M9XH\u{2014}410A"];
        yield 'a trailing newline from a copied line' => ["7KQ2-M9XH-410A\n"];
    }

    #[Test]
    #[DataProvider('provideWhatIsNoRecoveryCodeHasNoDigestCases')]
    public function whatIsNoRecoveryCodeHasNoDigest(string $code): void
    {
        $this->assertNull((new CrockfordRecoveryCodeAlgorithm())->digest(self::SECRET, $code));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWhatIsNoRecoveryCodeHasNoDigestCases(): iterable
    {
        yield 'a six-digit authenticator code' => ['123456'];
        yield 'one character short' => ['7KQ2-M9XH-410'];
        yield 'one character long' => ['7KQ2-M9XH-410AB'];
        yield 'a letter the alphabet leaves out' => ['7KQ2-M9XH-410U'];
        yield 'empty' => [''];
        yield 'not valid UTF-8' => ["7KQ2-M9XH-410A\xff"];
    }

    #[Test]
    public function theDigestIsKeyedByTheFactorsSecret(): void
    {
        $algorithm = new CrockfordRecoveryCodeAlgorithm();

        $this->assertNotSame(
            $algorithm->digest(self::SECRET, '7KQ2-M9XH-410A'),
            $algorithm->digest('another-factor-secret', '7KQ2-M9XH-410A'),
        );
    }
}
