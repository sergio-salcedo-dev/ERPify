<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Identity\Application\ConfirmTotpFactor;
use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\TotpAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorConfirmThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorDisableThrottle;
use Erpify\Tests\Support\CodeProofRules;
use Erpify\Tests\Support\CredentialProofRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Falsifiability of the proof the credential-proof gate applies to every `code-proof` route's action: each rule is
 * driven over a controller or use case that violates it, so a rule that could detect nothing would red here rather
 * than read green over the tree. The budget is recognised by the interface it implements, never by a class name,
 * which the second case pins: a password budget in its place is no second-factor budget.
 *
 * @internal
 */
#[CoversClass(CodeProofRules::class)]
#[CoversClass(CredentialProofRules::class)]
final class CodeProofRulesGateTest extends TestCase
{
    private const string VERIFYING_USE_CASE = <<<'PHP'
        <?php
        final class ConfirmTotpFactor {
            public function enableWithCode(): void {
                $this->transactionManager->transactional(function (): void {
                    $step = $this->totp->matchingStep($secret, $code, $now, null);
                });
            }
        }
        PHP;

    private const string CONTROLLER = <<<'PHP'
        <?php
        final class ConfirmController {
            public function __invoke(): void {
                $this->budget->ensureWithinBudget($id);
                $this->confirmTotpFactor->enableWithCode($id, $code);
            }
        }
        PHP;

    public function testACorrectControllerPasses(): void
    {
        $this->assertSame([], $this->violations(self::CONTROLLER));
    }

    public function testABudgetThatIsNoSecondFactorBudgetReds(): void
    {
        $collaborators = $this->collaborators();
        $collaborators['budget'] = [CurrentPasswordProofThrottle::class];

        $this->assertViolation(
            'injects no SecondFactorProofBudget',
            $this->violations(self::CONTROLLER, $collaborators),
        );
    }

    /**
     * Any implementation of the budget is one, and each route needs one of its own: two routes resolving to the same
     * budget class red, although each passes alone.
     */
    public function testEveryImplementationIsABudgetAndNoTwoRoutesShareOne(): void
    {
        $collaborators = $this->collaborators();
        $collaborators['budget'] = [SecondFactorDisableThrottle::class];

        $this->assertSame([], $this->violations(self::CONTROLLER, $collaborators));
        $this->assertSame(SecondFactorDisableThrottle::class, CodeProofRules::budgetClass($collaborators));
        $this->assertNull(CodeProofRules::budgetClass(['budget' => [CurrentPasswordProofThrottle::class]]));
        $this->assertSame([], CodeProofRules::sharedBudgetViolations([
            'confirm' => SecondFactorConfirmThrottle::class,
            'disable' => SecondFactorDisableThrottle::class,
        ]));
        $this->assertViolation('confirm, disable spend the same', CodeProofRules::sharedBudgetViolations([
            'confirm' => SecondFactorConfirmThrottle::class,
            'disable' => SecondFactorConfirmThrottle::class,
        ]));
    }

    public function testAnActionThatNeverSpendsReds(): void
    {
        $controller = \str_replace('$this->budget->ensureWithinBudget($id);', '', self::CONTROLLER);

        $this->assertViolation('never calls ensureWithinBudget()', $this->violations($controller));
    }

    public function testSpendingAfterReachingTheVerificationReds(): void
    {
        $controller = <<<'PHP'
            <?php
            final class ConfirmController {
                public function __invoke(): void {
                    $this->confirmTotpFactor->enableWithCode($id, $code);
                    $this->budget->ensureWithinBudget($id);
                }
            }
            PHP;

        $this->assertViolation('before it spends', $this->violations($controller));
    }

    public function testAnActionTheControllerDoesNotDeclareReds(): void
    {
        $this->assertViolation(
            'declares no method confirm()',
            CodeProofRules::violations('r', self::CONTROLLER, 'confirm', $this->collaborators(), $this->useCases()),
        );
    }

    #[DataProvider('provideAUseCaseThatVerifiesNothingRedsCases')]
    public function testAUseCaseThatVerifiesNothingReds(string $useCase): void
    {
        $this->assertViolation(
            'verifies a second-factor proof',
            $this->violations(self::CONTROLLER, useCase: $useCase),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAUseCaseThatVerifiesNothingRedsCases(): iterable
    {
        $call = '$step = $this->totp->matchingStep($secret, $code, $now, null);';

        yield 'verification removed' => [\str_replace($call, '', self::VERIFYING_USE_CASE)];
        yield 'verification only in a comment' => [\str_replace($call, '// ' . $call, self::VERIFYING_USE_CASE)];
        yield 'verification only in a sibling method' => [<<<'PHP'
            <?php
            final class ConfirmTotpFactor {
                public function check(): void { $this->totp->matchingStep($secret, $code, $now, null); }
                public function enableWithCode(): void { $this->factors->save($factor); }
            }
            PHP];
        yield 'a method of the port that verifies nothing' => [
            \str_replace('matchingStep(', 'newSecret(', self::VERIFYING_USE_CASE),
        ];
    }

    public function testTheOneSecondStepCountsAsAVerifier(): void
    {
        $useCase = '<?php final class ConfirmTotpFactor { public function enableWithCode(): void {'
            . ' $this->verifySecondStep->verify($id, $code); } }';
        $useCases = ['confirmTotpFactor' => [
            'source' => $useCase,
            'collaborators' => ['verifySecondStep' => [VerifySecondStep::class]],
        ]];

        $this->assertSame(
            [],
            CodeProofRules::violations('r', self::CONTROLLER, '__invoke', $this->collaborators(), $useCases),
        );
    }

    /**
     * A use case that verifies the code through the password proof re-proves the password too, so the action owes the
     * password rules as well: the shared budget, the hasher, and the spend before the proof.
     */
    public function testAUseCaseProvingThroughThePasswordOwesThePasswordRulesToo(): void
    {
        $useCase = '<?php final class DisableTotpFactor { public function disable(): void {'
            . ' $this->proveCurrentPassword->ensure($user, $verify, $code); } }';
        $useCases = ['disableTotpFactor' => [
            'source' => $useCase,
            'collaborators' => ['proveCurrentPassword' => [CredentialProofRules::PROOF]],
        ]];
        $withoutPassword = <<<'PHP'
            <?php
            final class DisableController {
                public function __invoke(): void {
                    $this->budget->ensureWithinBudget($id);
                    $this->disableTotpFactor->disable($id, $verify, $code);
                }
            }
            PHP;
        $withPassword = <<<'PHP'
            <?php
            final class DisableController {
                public function __invoke(): void {
                    $this->currentPasswordProofThrottle->ensureWithinBudget($id);
                    $this->budget->ensureWithinBudget($id);
                    $this->disableTotpFactor->disable($id, fn ($s): bool => $this->passwordHasher->verify($p, $s));
                }
            }
            PHP;
        $collaborators = [
            'disableTotpFactor' => [DisableTotpFactor::class],
            'budget' => [SecondFactorDisableThrottle::class],
            'passwordHasher' => [CredentialProofRules::HASHER],
            'currentPasswordProofThrottle' => [CredentialProofRules::THROTTLE],
        ];

        $this->assertSame([], CodeProofRules::violations('r', $withPassword, '__invoke', $collaborators, $useCases));
        $this->assertViolation(
            'never calls ensureWithinBudget() on CurrentPasswordProofThrottle',
            CodeProofRules::violations('r', $withoutPassword, '__invoke', $collaborators, $useCases),
        );
    }

    /**
     * @param list<string> $violations
     */
    private function assertViolation(string $expected, array $violations): void
    {
        $this->assertStringContainsString($expected, \implode("\n", $violations));
    }

    /**
     * @param array<string, list<string>>|null $collaborators
     *
     * @return list<string>
     */
    private function violations(
        string $controller,
        ?array $collaborators = null,
        string $useCase = self::VERIFYING_USE_CASE,
    ): array {
        return CodeProofRules::violations(
            'r',
            $controller,
            '__invoke',
            $collaborators ?? $this->collaborators(),
            $this->useCases($useCase),
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function collaborators(): array
    {
        return [
            'confirmTotpFactor' => [ConfirmTotpFactor::class],
            'budget' => [SecondFactorConfirmThrottle::class],
        ];
    }

    /**
     * @return array<string, array{source: string, collaborators: array<string, list<string>>}>
     */
    private function useCases(string $source = self::VERIFYING_USE_CASE): array
    {
        return ['confirmTotpFactor' => ['source' => $source, 'collaborators' => ['totp' => [TotpAlgorithm::class]]]];
    }
}
