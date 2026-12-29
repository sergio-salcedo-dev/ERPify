<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Images;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Storage\ImageStorage;
use Erpify\Shared\Images\Infrastructure\Controller\ImageGetController;
use Erpify\Shared\Images\Infrastructure\Persistence\Doctrine\DoctrineImageRepository;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\Gate\TenantIsolation\WireAnswer;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whoever sends the digest of an image that is not of their organization is told what an id nobody minted is told, and
 * never that their copy is still good: a `304` would say that the image exists and what its bytes are.
 *
 * @internal
 */
#[CoversClass(ImageGetController::class)]
final class ImageOfAnotherOrganizationRevalidationTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;

    private KernelBrowser $client;

    /** @var list<ImageId> */
    private array $stored = [];

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->authenticateClient($this->client);
    }

    protected function tearDown(): void
    {
        foreach ($this->stored as $imageId) {
            $this->service(ImageStorage::class)->delete($imageId);
            OwnerConnection::beside($this->functionalConnection())
                ->executeStatement('DELETE FROM image WHERE id = ?', [$imageId->toString()])
            ;
        }

        parent::tearDown();
    }

    #[Test]
    public function theDigestOfAForeignLogoOrOfAnAvatarRevalidatesNothing(): void
    {
        $own = $this->plant(FixedTenantContext::ORGANIZATION_ID);
        $absent = new Image(ImageId::generate(), null, $own->digest(), 'image/png', 1, 1, 1);
        $notFound = $this->revalidate($absent)->comparable($absent->id()->toString());

        $this->assertSame(Response::HTTP_NOT_MODIFIED, $this->revalidate($own)->status, 'the digest is the validator');

        foreach ([FixedTenantContext::OTHER_ORGANIZATION_ID, null] as $organizationId) {
            $image = $this->plant($organizationId);
            $answer = $this->revalidate($image);

            $this->assertSame(Response::HTTP_NOT_FOUND, $answer->status);
            $this->assertSame($notFound, $answer->comparable($image->id()->toString()));
            $this->assertSame([], $answer->carries(['digest' => $image->digest()]));
        }
    }

    private function revalidate(Image $image): WireAnswer
    {
        $this->client->request(
            'GET',
            '/api/v1/images/' . $image->id()->toString(),
            server: ['HTTP_IF_NONE_MATCH' => \sprintf('"%s"', $image->digest())],
        );

        return new WireAnswer($this->client->getInternalResponse(), $this->service(CursorCodec::class));
    }

    private function plant(?string $organizationId): Image
    {
        $imageId = ImageId::generate();
        $bytes = 'bytes of ' . $imageId->toString();
        $image = new Image($imageId, $organizationId, \hash('sha256', $bytes), 'image/png', 1, 1, \strlen($bytes));
        $this->stored[] = $imageId;
        $this->service(ImageStorage::class)->store($imageId, $bytes);
        $owner = OwnerConnection::entityManagerBeside($this->service(EntityManagerInterface::class));
        (new DoctrineImageRepository($owner, $this->rowSecurity()))->save($image);
        $owner->getConnection()->close();

        return $image;
    }
}
