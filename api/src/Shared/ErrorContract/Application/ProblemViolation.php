<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Application;

use JsonSerializable;
use Override;

/**
 * One entry of a problem's `violations`: what the client reads, and what it takes to say the message in another
 * language. Only `field`, `message` and `code` are ever written.
 */
final readonly class ProblemViolation implements JsonSerializable
{
    /**
     * @param string|null           $template  the constraint's own sentence, before its placeholders are filled;
     *                                         `null` when the message is not one the application can look up
     * @param array<string, string> $arguments what fills the template, by placeholder
     * @param int|null              $count     the number that picks the singular or the plural, where one does
     */
    public function __construct(
        public string $field,
        public string $message,
        public string $code,
        public ?string $template = null,
        public array $arguments = [],
        public ?int $count = null,
    ) {
    }

    public function withMessage(string $message): self
    {
        return new self($this->field, $message, $this->code, $this->template, $this->arguments, $this->count);
    }

    /**
     * @return array{field: string, message: string, code: string}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['field' => $this->field, 'message' => $this->message, 'code' => $this->code];
    }
}
