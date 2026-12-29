<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;

/** What a hub token of the 0.x protocol allows, read without checking its signature. */
final readonly class MercureClaims
{
    /**
     * @param list<string> $subscribe
     * @param list<string> $publish
     */
    private function __construct(public array $subscribe, public array $publish)
    {
    }

    public static function of(string $jwt): self
    {
        $payload = \explode('.', $jwt)[1] ?? throw new RuntimeException('Not a JWT.');
        $claims = \json_decode((string) \base64_decode(\strtr($payload, '-_', '+/'), true), true);

        return new self(self::topics($claims, 'subscribe'), self::topics($claims, 'publish'));
    }

    /** @return list<string> */
    private static function topics(mixed $claims, string $action): array
    {
        $mercure = \is_array($claims) ? $claims['mercure'] ?? null : null;
        $topics = \is_array($mercure) ? $mercure[$action] ?? [] : throw new RuntimeException('No mercure claim.');

        return \is_array($topics) ? \array_values(\array_filter($topics, \is_string(...))) : [];
    }
}
