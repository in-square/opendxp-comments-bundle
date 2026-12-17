<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Controller\Subscription;

use Doctrine\DBAL\Connection;
use InSquare\OpendxpCommentsBundle\Service\CommentFieldAccessor;
use InSquare\OpendxpCommentsBundle\Service\CommentRepository;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Model\Version;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;

final class UnsubscribeController extends AbstractController
{
    #[Route('/comments/unsubscribe/{commentId}', name: 'insquare_opendxp_comments_unsubscribe', requirements: ['commentId' => '\d+'], methods: ['GET', 'POST'])]
    public function __invoke(
        int $commentId,
        Request $request,
        UriSigner $signer,
        Connection $connection,
        CommentRepository $repository,
        CommentFieldAccessor $fields,
    ): Response {
        if (!$signer->checkRequest($request)) {
            throw $this->createAccessDeniedException();
        }

        $confirmed = $request->isMethod('POST');
        $comment = $confirmed
            ? $connection->transactional(static function () use ($repository, $fields, $commentId): ?Concrete {
                $comment = $repository->lockComment($commentId);

                if (null !== $comment && $fields->getField($comment, 'subscribeToReplies')) {
                    $fields->setField($comment, 'subscribeToReplies', false);
                    Version::withDisabledVersioning(static fn () => $comment->save());
                }

                return $comment;
            })
            : $repository->findById($commentId);

        if (!$comment instanceof Concrete) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('@InSquareOpendxpComments/frontend/comments/unsubscribe.html.twig', [
            'confirmed' => $confirmed,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
