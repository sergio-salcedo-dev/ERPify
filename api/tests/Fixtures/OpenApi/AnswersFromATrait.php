<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Symfony\Component\HttpFoundation\Response;

/**
 * An answer built outside the controller's own file, where the reader does not look.
 */
trait AnswersFromATrait
{
    private function fromElsewhere(): Response
    {
        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
