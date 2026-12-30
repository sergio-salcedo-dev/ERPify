<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Domain;

use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SessionTag::class)]
final class SessionTagTest extends TestCase
{
    public function testItIsOneValuePerSessionAndNeverTheIdItself(): void
    {
        $tag = SessionTag::of(SessionId::fromString(SessionMother::DEFAULT_ID));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $tag);
        $this->assertSame($tag, SessionTag::of(SessionId::fromString(\strtoupper(SessionMother::DEFAULT_ID))));
        $this->assertNotSame($tag, SessionTag::of(SessionId::generate()));
        $this->assertStringNotContainsString($tag, \str_replace('-', '', SessionMother::DEFAULT_ID));
    }
}
