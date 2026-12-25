<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Backoffice\BankAccount\Application\Command\CreateBankAccountCommand;
use Erpify\Backoffice\BankAccount\Application\Command\UpdateBankAccountCommand;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Tests\Support\ConstraintMessages;
use Erpify\Tests\Support\ConstraintTranslations;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A validation message may describe the RULE it enforced, never the VALUE it rejected.
 *
 * A violation message is interpolated before anyone sees it, and its destinations are not the
 * caller's screen alone: `ValidationFailedException::getMessage()` renders the whole violation list,
 * and that string reaches the per-error log line and the Sentry event. Both are sinks no erasure path
 * reaches, so a placeholder carrying the rejected value writes a person's data into records that
 * outlive the erasure the application confirmed to them.
 *
 * Measured, not hypothetical: `Assert\Bic`'s default `ibanMessage` is
 * "…is not associated with IBAN {{ iban }}.", `BankAccount::$iban` is `#[PersonalData]`, and a
 * mismatched BIC put a real account number into `var/log` on a live request.
 *
 * The universe is every class under `src` that declares a constraint — not only the ones classified
 * `#[PersonalData]`. The command DTOs hold the same holder name, IBAN and alias straight off the wire
 * and declare no such attribute, and they are the layer that rejects first, so scoping the gate to the
 * classification would point the control away from the class it protects.
 *
 * The translations of those messages are held to the same rule.
 *
 * What a green does NOT prove:
 * - that a message with no placeholder is safe — a constraint could hard-code something sensitive,
 *   which no automation can judge;
 * - that an allowlisted placeholder is safe in a constraint that chose to fill it with input;
 * - anything about constraints declared on METHODS, or nested inside a composite (`All`,
 *   `Sequentially`, `Collection`, `AtLeastOneOf`, `When`) — a composite exposes no message option of
 *   its own, so `#[Assert\All([new Assert\Bic()])]` carries the untouched default past this gate;
 * - anything about private properties declared on a PARENT class, which reflection does not surface
 *   here;
 * - that the message ever reaches a sink — reducing what the log and Sentry carry is
 *   `ExceptionResponder`'s job and has its own tests.
 *
 * @internal
 */
#[CoversNothing]
final class ConstraintMessageValueGateTest extends TestCase
{
    private const string RULE = 'A constraint message must not interpolate the value it rejected: '
        . 'violation messages are rendered into the per-error log line and the Sentry event, neither '
        . 'of which any erasure path reaches. Give the constraint a message that names the rule.';

    /**
     * Placeholders that describe the constraint's own CONFIGURATION and so cannot carry input: a
     * declared bound, charset, choice list or comparand. Measured against the tree — `src` authors
     * only `{{ limit }}` and `{{ choices }}` today — and deliberately an allowlist, because the
     * dangerous names are whatever a future constraint invents.
     */
    private const array STRUCTURAL_PLACEHOLDERS = [
        '{{ limit }}',
        '{{ charset }}',
        '{{ choices }}',
        '{{ compared_value }}',
    ];

    /**
     * A floor rather than an exact pin. The set is 27 classes and grows with every DTO, so pinning it
     * would produce a routine red that a reader learns to satisfy without reading — while a walk that
     * silently stopped reaching the tree is the failure this guards. The three named classes are the
     * ones the measured leak travelled through.
     */
    private const int MINIMUM_CLASSES_WALKED = 20;

    #[Test]
    public function noConstraintMessageInterpolatesTheValueItRejected(): void
    {
        $classes = $this->classesDeclaringConstraints();

        $this->assertGreaterThanOrEqual(
            self::MINIMUM_CLASSES_WALKED,
            \count($classes),
            self::RULE . PHP_EOL . 'The walk reached fewer classes than the tree holds, so a green '
                . 'here would prove nothing. Fix the walk before touching this number.',
        );

        foreach ([BankAccount::class, CreateBankAccountCommand::class, UpdateBankAccountCommand::class] as $required) {
            $this->assertContains($required, $classes, self::RULE . PHP_EOL . \sprintf(
                'The walk no longer reaches %s, which is one of the classes the leak travelled through.',
                $required,
            ));
        }

        $offenders = [];

        foreach ($classes as $class) {
            $offenders = [...$offenders, ...$this->offendersIn(ConstraintMessages::declaredOn($class))];
        }

        $this->assertSame([], $offenders, self::RULE . PHP_EOL . \implode(PHP_EOL, $offenders));
    }

    /**
     * The gate's own falsifiability: the predicate has to be able to say NO. `Assert\Bic`'s untouched
     * default is the message this gate exists to refuse, so it is the fixture.
     */
    #[Test]
    public function thePlaceholderPredicateCanRefuse(): void
    {
        $default = 'This Business Identifier Code (BIC) is not associated with IBAN {{ iban }}.';

        $this->assertSame(['{{ iban }}'], ConstraintTranslations::placeholdersIn($default));
        $this->assertSame(['{{ value }}'], ConstraintTranslations::placeholdersIn('The value {{ value }} is taken.'));
        $this->assertSame([], ConstraintTranslations::placeholdersIn('The BIC does not match the IBAN country.'));
        $this->assertSame(
            ['{{ limit }}'],
            ConstraintTranslations::placeholdersIn(
                'This value is too long. It should have {{ limit }} characters or less.',
            ),
        );
    }

    /**
     * A translation reaches the client's body only, but it is filled from the same parameters: a placeholder the
     * English was careful not to name would print the value there.
     */
    #[Test]
    #[DataProvider('provideNoTranslationInterpolatesTheValueItRejectedCases')]
    public function noTranslationInterpolatesTheValueItRejected(Locale $locale): void
    {
        $own = ConstraintTranslations::ofTheApplication($locale);
        $shipped = ConstraintTranslations::ofTheValidator($locale);
        $declared = [];

        foreach ($this->classesDeclaringConstraints() as $class) {
            $declared = [...$declared, ...\array_values(ConstraintMessages::declaredOn($class))];
        }

        // What the validator ships counts where it answers: under a declared sentence the application leaves to it.
        $served = $own + \array_intersect_key($shipped, \array_flip($declared));
        $this->assertGreaterThan(\count($own), \count($served), 'No declared sentence is left to the validator.');

        $offenders = $this->offendersIn($served);

        $this->assertSame([], $offenders, self::RULE . PHP_EOL . \implode(PHP_EOL, $offenders));
    }

    /**
     * @return iterable<string, array{Locale}>
     */
    public static function provideNoTranslationInterpolatesTheValueItRejectedCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            if (Locale::source() !== $locale) {
                yield $locale->value => [$locale];
            }
        }
    }

    #[Test]
    public function aTranslationNamingTheValueIsRefused(): void
    {
        $offenders = $this->offendersIn([
            'This is not a valid IBAN.' => 'El IBAN {{ value }} no es válido.',
            'The name must not exceed {{ limit }}.' => 'El nombre no puede superar {{ limit }}.',
        ]);

        $this->assertCount(1, $offenders);
        $this->assertStringContainsString('This is not a valid IBAN. carries {{ value }}', $offenders[0]);
    }

    /**
     * @param array<array-key, mixed> $messages by where each is written
     *
     * @return list<string>
     */
    private function offendersIn(array $messages): array
    {
        $offenders = [];

        foreach ($messages as $where => $message) {
            $this->assertIsString($message);

            foreach (ConstraintTranslations::placeholdersIn($message) as $placeholder) {
                if (!\in_array($placeholder, self::STRUCTURAL_PLACEHOLDERS, true)) {
                    $offenders[] = \sprintf('%s carries %s in "%s"', $where, $placeholder, $message);
                }
            }
        }

        return $offenders;
    }

    /**
     * @return list<class-string>
     */
    private function classesDeclaringConstraints(): array
    {
        return \array_values(\array_filter(
            \array_keys(ConstraintMessages::classes()),
            static fn (string $class): bool => [] !== ConstraintMessages::declaredOn($class),
        ));
    }
}
