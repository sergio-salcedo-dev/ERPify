<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Domain\Versioning;

use Erpify\Documents\Document\Domain\DocumentIdentifiers;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\OriginalContent;
use Erpify\Documents\Document\Domain\Versioning\VersionReach;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid as RandomUuid;

/**
 * Which documents an actor may file a version of: any, for an actor who may read documents; otherwise only the ones
 * that actor uploaded.
 *
 * @internal
 */
#[CoversClass(VersionReach::class)]
#[CoversClass(Document::class)]
final class VersionReachTest extends TestCase
{
    #[Test]
    public function anActorWhoMayReadDocumentsReachesAnyOfThem(): void
    {
        $reach = VersionReach::of(true);

        $this->assertSame(VersionReach::AnyDocument, $reach);
        $this->assertTrue($reach->covers($this->documentUploadedBy(Uuid::generate()), Uuid::generate()));
    }

    #[Test]
    public function anActorWhoMayNotReadDocumentsReachesOnlyItsOwnUploads(): void
    {
        $actor = Uuid::generate();
        $reach = VersionReach::of(false);

        $this->assertSame(VersionReach::OwnUploads, $reach);
        $this->assertTrue($reach->covers($this->documentUploadedBy($actor), $actor));
        $this->assertFalse($reach->covers($this->documentUploadedBy(Uuid::generate()), $actor));
    }

    #[Test]
    public function aDocumentKnowsItsUploaderWhateverTheSpellingOfTheId(): void
    {
        $actor = Uuid::generate();
        $document = $this->documentUploadedBy($actor);

        $this->assertTrue($document->wasUploadedBy($actor));
        $this->assertTrue($document->wasUploadedBy(\strtoupper($actor)));
        $this->assertFalse($document->wasUploadedBy(Uuid::generate()));
    }

    private function documentUploadedBy(string $uploaderId): Document
    {
        return Document::receive(
            new DocumentIdentifiers(
                Uuid::generate(),
                FixedTenantContext::ORGANIZATION_ID,
                RandomUuid::v4()->toRfc4122(),
                $uploaderId,
            ),
            new OriginalContent(\hash('sha256', 'original'), 8),
        );
    }
}
