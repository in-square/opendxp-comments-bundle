<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Controller\Admin;

use DomainException;
use InSquare\OpendxpCommentsBundle\Model\AdminActor;
use InSquare\OpendxpCommentsBundle\Service\CommentRepository;
use InSquare\OpendxpCommentsBundle\Service\CommentsConfig;
use InSquare\OpendxpCommentsBundle\Service\CommentService;
use InvalidArgumentException;
use OpenDxp\Bundle\AdminBundle\Controller\AdminAbstractController;
use OpenDxp\Bundle\AdminBundle\Security\CsrfProtectionHandler;
use OpenDxp\Model\DataObject\Folder;
use OpenDxp\Model\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CommentAdminController extends AdminAbstractController
{
    public function __construct(
        private readonly CommentRepository $repository,
        private readonly CommentService $comments,
        private readonly CommentsConfig $config,
        private readonly CsrfProtectionHandler $csrf,
    ) {
    }

    #[Route('', name: 'insquare_opendxp_comments_admin_queue', methods: ['GET'])]
    public function folder(Request $request): Response
    {
        $user = $this->requireViewer();

        if ('json' !== $request->getPreferredFormat()) {
            return $this->redirectToRoute('opendxp_admin_index', ['commentsFolder' => 1]);
        }

        $folder = Folder::getByPath($this->config->getCommentsRootPath());

        if (null === $folder) {
            return $this->json(['success' => false, 'notice' => 'folder_not_found'], Response::HTTP_NOT_FOUND);
        }

        if (!$folder->isAllowed('view', $user)) {
            throw $this->createAccessDeniedHttpException();
        }

        return $this->json(['success' => true, 'folderId' => $folder->getId()]);
    }

    #[Route('/{commentId}/reply', name: 'insquare_opendxp_comments_admin_reply', requirements: ['commentId' => '[1-9][0-9]*'], methods: ['POST'])]
    public function reply(Request $request, int $commentId): JsonResponse
    {
        $user = $this->requireViewer();
        $this->checkPermission('insquare_comments_reply');
        $this->csrf->checkCsrfToken($request);

        $comment = $this->repository->findById($commentId);

        if (null === $comment || !$comment->isAllowed('view', $user)) {
            throw $this->createNotFoundException();
        }

        if (!$comment->isAllowed('save', $user) || !$comment->isAllowed('publish', $user)) {
            throw $this->createAccessDeniedHttpException();
        }

        $content = trim($request->request->getString('content'));
        $name = trim($user->getFirstname() . ' ' . $user->getLastname());
        $actor = new AdminActor((int) $user->getId(), $name ?: ($user->getName() ?? 'Administrator'), $user->getEmail());

        try {
            $result = $this->comments->addAdminReply(
                $commentId,
                $content,
                $actor,
                $user->isAllowed('insquare_comments_moderate'),
            );
        } catch (InvalidArgumentException) {
            return $this->json(['success' => false, 'notice' => 'invalid_reply'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (DomainException) {
            return $this->json(['success' => false, 'notice' => 'parent_not_public'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'success' => true,
            'commentId' => $result['reply']->getId(),
            'parentPublished' => $result['auto_published_parent'],
        ], Response::HTTP_CREATED);
    }

    private function requireViewer(): User
    {
        $this->checkPermission('objects');
        $this->checkPermission('insquare_comments_view');
        $user = $this->getAdminUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedHttpException();
        }

        return $user;
    }
}
