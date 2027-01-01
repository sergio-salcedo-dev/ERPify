<?php

declare(strict_types=1);

use Rector\Arguments\Rector\ClassMethod\ArgumentAdderRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\DeadCode\Rector\Property\RemoveDefaultValueFromAssignedPropertyRector;
use Rector\Doctrine\Orm37\Rector\MethodCall\DoctrineQueryBuilderSortDirectionRector;
use Rector\Php83\Rector\Class_\ReadOnlyAnonymousClassRector;
use Rector\Php84\Rector\MethodCall\NewMethodCallWithoutParenthesesRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\AddSeeTestAnnotationRector;
use Rector\PHPUnit\PHPUnit120\Rector\Class_\AllowMockObjectsForDataProviderRector;
use Rector\Symfony\Symfony73\Rector\Class_\CommandHelpToAttributeRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/../../bin',
        __DIR__ . '/../../config',
        __DIR__ . '/../../features',
        __DIR__ . '/../../src',
        __DIR__ . '/../../tests',
        __DIR__ . '/../../tools',
        __DIR__ . '/../../public',
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        rectorPreset: true,
        phpunitCodeQuality: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
        symfonyConfigs: true,
    )
    ->withPhpSets(php85: true)
    ->withAttributesSets(
        symfony: true,
        doctrine: true,
        phpunit: true,
        fosRest: true,
        jms: true,
        sensiolabs: true,
        behat: true,
    )
    ->withComposerBased(
        doctrine: true,
        phpunit: true,
        symfony: true,
    )
    ->withSkip([
        '*/var/*',
        '*/vendor/*',
        '**/config/reference.php',
        // Its detector matches any call named `method()` inside a test carrying
        // #[DataProvider], without checking the receiver is a MockObject — so it fires on
        // createStub(), which is not one. PHPUnit runs here with failOnDeprecation,
        // failOnNotice and failOnWarning all on, and the affected classes are green, so the
        // attribute would suppress a deprecation this tree does not emit.
        AllowMockObjectsForDataProviderRector::class,
        // Moving setHelp() into #[AsCommand] splits one command's description across two
        // places: configure() survives regardless, holding addArgument/addOption/addUsage.
        // The heredoc also loses its indentation as an attribute argument and collapses the
        // attribute past the 120-character line limit.
        CommandHelpToAttributeRector::class,
        // It does not resolve an import alias: on `use SortDirection as NativeSortDirection` it
        // rewrites an already-native argument to `\SortDirection::…`, leaving the alias unused
        // and the call no longer spelled the way the ORM sort-direction rule names it. Skipped
        // only where that alias is imported, so it still converts a string direction elsewhere;
        // a new file importing the alias reds `php.rector.dry-run` and belongs on this list.
        DoctrineQueryBuilderSortDirectionRector::class => [
            __DIR__ . '/../../src/Iam/Identity/Infrastructure/Persistence/Doctrine/DoctrineErasureResweepRepository.php',
            __DIR__ . '/../../src/Iam/Invitation/Infrastructure/Persistence/Doctrine/DoctrineInvitationRepository.php',
            __DIR__ . '/../../src/Iam/Session/Infrastructure/Persistence/Doctrine/DoctrineSessionRepository.php',
            __DIR__ . '/../../src/Shared/Search/Infrastructure/Persistence/Doctrine/DoctrineSortDirection.php',
            __DIR__ . '/../../tests/Behat/Support/Tool/EntityManagerToolTrait.php',
            __DIR__ . '/../../tests/Unit/Shared/Search/Infrastructure/Persistence/Doctrine/DoctrineSortDirectionTest.php',
        ],
        // Do not simplify (new Class())->method()
        NewMethodCallWithoutParenthesesRector::class,
        // PDepend (bundled by phpmd 2.15) cannot parse `new readonly class` —
        // keep the explicit `readonly` on the inner property in the affected
        // files instead, so `make php.md` does not abort on a parser error.
        ReadOnlyAnonymousClassRector::class => [
            __DIR__ . '/../../tests/Unit/Shared/ErrorContract/Infrastructure/Http/EventListener/ExceptionResponderTest.php',
            __DIR__ . '/../../tests/Unit/Gate/AuditActionOperationAgreementRulesGateTest.php',
        ],
        // It counts only the constructor, and `unserialize()` runs none: without its default, the password of
        // this session user is uninitialised in a session stored without it, and every request of it is a 500.
        RemoveDefaultValueFromAssignedPropertyRector::class => [
            __DIR__ . '/../../src/Iam/Identity/Infrastructure/Security/SecurityUser.php',
        ],
        // Non-convergent against php-cs-fixer's `fully_qualified_strict_types`, which is on: Rector adds
        // `@see \Fully\Qualified\SubjectTest`, the fixer shortens it — it may, because subject and test
        // share a namespace — and the next run no longer recognises the short form and appends another.
        // Measured: one duplicate line per `make php.quality`.
        //
        // It never reaches `src`, and not for want of same-named pairs (`SymfonyClock`/`SymfonyClockTest`,
        // `Bank`/`BankTest` and others exist). `TestClassNameResolver` inserts exactly ONE `Tests`/`Test`
        // segment, while this tree's tests are `Erpify\Tests\Unit\…` — two — so no candidate ever
        // resolves. Adopt a one-segment test namespace and the rule would fire across `src` with this
        // blanket skip silently suppressing it.
        AddSeeTestAnnotationRector::class,
        // The composer-based Symfony set "adds" the `?AccessDecision` / `?TokenInterface` argument to
        // implementations that already declare it, and rewrites the existing short type to a
        // fully-qualified one the fixer's import rule then reverses: it never converges and adds nothing.
        // Skipped only where that happens, so a genuinely missing argument elsewhere is still reported.
        ArgumentAdderRector::class => [
            __DIR__ . '/../../src/Iam/Identity/Infrastructure/Security/UserChecker.php',
            __DIR__ . '/../../tests/Unit/Iam/Identity/Infrastructure/Security/Fixtures/ScriptedAccessDecisionManager.php',
            __DIR__ . '/../../tests/Unit/Iam/Invitation/Infrastructure/Http/RecordingAuthorizationChecker.php',
        ],
        // The anonymous class under test declares one method per port shape (`encrypt`, `open`,
        // `__invoke`, a protected one) and the assertion reads them back by reflection, so the empty
        // bodies ARE the fixture; stripping them leaves the test asserting against an empty class (the
        // `open` read method the assertion expects would be gone).
        RemoveEmptyClassMethodRector::class => [
            __DIR__ . '/../../tests/Unit/Gate/CryptoReadBoundaryRulesGateTest.php',
        ],
        // It reads `@return Type<*>|null` over a native `?Type` as a repeat of the signature, dropping
        // the generic argument PHPStan requires (`missingType.generics`), so the two gates cannot both
        // be green. Skipped only where that shape occurs; a new file with it belongs on this list.
        RemoveUselessUnionReturnDocblockRector::class => [
            __DIR__ . '/../../tests/Support/OpenApi/ResourceTyper.php',
        ],
    ])
;
