<?php

declare(strict_types=1);

namespace Erpify\Shared\Realtime\Domain;

use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;

/**
 * What a realtime message is about, inside an organization: `backoffice:banks`, or `backoffice:bank:{id}` for any one
 * bank. It is not an address yet: the only way to one is {@see inOrganization()}, so a topic that names no organization
 * cannot be written.
 *
 * `{id}` is an RFC 6570 expression that stops at a `:`. The hub reads it in a subscriber's token, and a client puts
 * the id in its place.
 */
final readonly class RealtimeTopic
{
    private const string PLACEHOLDER = '/\{[A-Za-z]+\}/';

    private const string NAME = '/^[a-z]+(?::(?:[a-z0-9-]+|\{[A-Za-z]+\}))+$/D';

    private function __construct(private string $name)
    {
    }

    /** @throws LogicException when the name is not segments joined by `:`, each a word or a placeholder */
    public static function named(string $name): self
    {
        if (1 !== \preg_match(self::NAME, $name)) {
            throw new LogicException(\sprintf('"%s" is not the name of a realtime topic.', $name));
        }

        return new self($name);
    }

    /**
     * The topic of one record.
     *
     * @throws InvalidUuidException
     * @throws LogicException       when the topic has not exactly one placeholder
     */
    public function of(string $id): self
    {
        Uuid::ensure($id);

        if (1 !== \preg_match_all(self::PLACEHOLDER, $this->name)) {
            throw new LogicException(\sprintf('The realtime topic "%s" does not take one id.', $this->name));
        }

        return new self((string) \preg_replace(self::PLACEHOLDER, \strtolower($id), $this->name));
    }

    /** Whether it covers every record of its kind rather than naming one. */
    public function isTemplate(): bool
    {
        return 1 === \preg_match(self::PLACEHOLDER, $this->name);
    }

    /**
     * The address at the hub. The id is lower-cased because the hub compares topics byte by byte.
     *
     * @throws InvalidUuidException
     */
    public function inOrganization(string $organizationId): string
    {
        Uuid::ensure($organizationId);

        return \sprintf('urn:erpify:org:%s:%s', \strtolower($organizationId), $this->name);
    }
}
