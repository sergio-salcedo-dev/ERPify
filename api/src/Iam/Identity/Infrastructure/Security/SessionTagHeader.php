<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * The header a page sends its {@see SessionTag} in, and the same header on the answer that opened a new session for the
 * page that asked: signing in, or replacing a password, which signs the device in again. Without it that page would go
 * on with the tag of a session that is over, and {@see StalePageGuard} would refuse it as if another tab had moved.
 *
 * It is not announced when the new session is of another organization than the page was drawn for. That page has to be
 * loaded again, and being refused is how it learns.
 */
final readonly class SessionTagHeader
{
    public const string NAME = 'X-Session-Tag';

    private const string ANNOUNCED = '_iam_session_tag';

    public static function announce(Request $request, SessionId $opened): void
    {
        $request->attributes->set(self::ANNOUNCED, SessionTag::of($opened));
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $tag = $event->getRequest()->attributes->get(self::ANNOUNCED);

        if ($event->isMainRequest() && \is_string($tag)) {
            $event->getResponse()->headers->set(self::NAME, $tag);
        }
    }
}
