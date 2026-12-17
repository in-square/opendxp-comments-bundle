<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Controller\Frontend;

use DomainException;
use InSquare\OpendxpCommentsBundle\Form\CommentSubmissionEvent;
use InSquare\OpendxpCommentsBundle\Form\CommentType;
use InSquare\OpendxpCommentsBundle\Service\CommentRepository;
use InSquare\OpendxpCommentsBundle\Service\CommentsConfig;
use InSquare\OpendxpCommentsBundle\Service\CommentService;
use InSquare\OpendxpCommentsBundle\Subject\CommentSubjectResolver;
use InvalidArgumentException;
use OpenDxp\Model\DataObject;
use OpenDxp\Model\DataObject\Concrete;
use OpenDxp\Tool;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/comments')]
final class CommentController extends AbstractController
{
    private const PREVIEW_LIMIT = 20;

    public function __construct(
        private readonly CommentRepository $repository,
        private readonly CommentService $comments,
        private readonly CommentsConfig $config,
        private readonly CommentSubjectResolver $subjects,
        private readonly EventDispatcherInterface $events,
        private readonly TranslatorInterface $translator,
        private readonly LocaleSwitcher $localeSwitcher,
        #[Autowire(service: 'limiter.insquare_comments')]
        private readonly RateLimiterFactoryInterface $limiter,
        private readonly ?CommentAuthorProviderInterface $authors = null,
    ) {
    }

    #[Route('/widget/{objectId}', name: 'insquare_opendxp_comments_widget', requirements: ['objectId' => '[1-9]\\d*'], methods: ['GET'])]
    public function widgetAction(int $objectId, Request $request): Response
    {
        $locale = $this->locale($request);
        $subject = $this->subject($objectId, $locale);
        $focus = $request->query->getInt('focus');

        if ($focus > 0) {
            return $this->focusResponse($subject, $locale, $focus, $request, false);
        }

        return $this->renderInLocale('widget', $locale, [
            'objectId' => $objectId,
            'form' => $this->commentForm($subject, $locale, null, $this->authors?->resolve($request))->createView(),
            'listing' => $this->listing($request, $subject, $locale, 'roots', defaultLimit: self::PREVIEW_LIMIT),
            'subjectUrl' => $this->subjects->publicUrl($subject, $locale),
        ]);
    }

    #[Route('/{objectId}', name: 'insquare_opendxp_comments_list', requirements: ['objectId' => '[1-9]\\d*'], methods: ['GET'])]
    public function listAction(int $objectId, Request $request): Response
    {
        $json = $this->wantsJson($request);
        $locale = $this->locale($request);
        $subject = $this->subject($objectId, $locale);
        $view = $request->query->getString('view', 'roots');

        if (!\in_array($view, ['flat', 'roots', 'replies'], true)) {
            throw new BadRequestHttpException('Unknown comment list view.');
        }

        $parentId = $request->query->getInt('parentId');

        if ('replies' === $view) {
            if ($parentId <= 0) {
                throw new BadRequestHttpException('A parent comment is required for replies.');
            }

            $this->publicComment($subject, $locale, $parentId);
        } elseif (0 !== $parentId) {
            throw new BadRequestHttpException('A parent comment is only supported for replies.');
        }

        $listing = $this->listing($request, $subject, $locale, $view, $parentId ?: null);

        if ($json) {
            return $this->json($listing)->setVary('Accept');
        }

        return $this->renderInLocale('_list', $locale, $listing);
    }

    #[Route('/{objectId}/comment/{commentId}', name: 'insquare_opendxp_comments_focus', requirements: ['objectId' => '[1-9]\\d*', 'commentId' => '[1-9]\\d*'], methods: ['GET'])]
    public function focusAction(int $objectId, int $commentId, Request $request): Response
    {
        $json = $this->wantsJson($request);
        $locale = $this->locale($request);
        $subject = $this->subject($objectId, $locale);

        return $this->focusResponse($subject, $locale, $commentId, $request, $json);
    }

    private function focusResponse(Concrete $subject, string $locale, int $commentId, Request $request, bool $json): Response
    {
        $comment = $this->publicComment($subject, $locale, $commentId);
        $replyList = $this->listing($request, $subject, $locale, 'replies', $commentId, self::PREVIEW_LIMIT);

        if ($json) {
            return $this->json([
                'comment' => $comment,
                'path' => $this->repository->publicPath($subject, $locale, $commentId),
                'replies' => $replyList,
            ])->setVary('Accept');
        }

        $replyForm = $this->config->allowsReplies((string) $subject->getClassName())
            ? $this->commentForm($subject, $locale, $commentId, $this->authors?->resolve($request))->createView()
            : null;

        return $this->renderInLocale('focus', $locale, [
            'objectId' => $subject->getId(),
            'comment' => $comment,
            'listing' => $replyList,
            'form' => $replyForm,
            'subjectUrl' => $this->subjects->publicUrl($subject, $locale),
        ]);
    }

    #[Route('/{objectId}/submit', name: 'insquare_opendxp_comments_submit', requirements: ['objectId' => '[1-9]\\d*'], methods: ['POST'])]
    public function submitAction(int $objectId, Request $request): Response
    {
        $json = $this->wantsJson($request, true);
        $locale = $this->locale($request);
        $subject = $this->subject($objectId, $locale);
        $parentId = $request->query->getInt('parentId') ?: null;

        if (null !== $parentId) {
            if (!$this->config->allowsReplies((string) $subject->getClassName())) {
                throw new BadRequestHttpException('Replies are disabled.');
            }

            $this->publicComment($subject, $locale, $parentId);
        }

        $this->limitSubmission($request);

        return $this->localeSwitcher->runWithLocale(
            $locale,
            fn (): Response => $this->submitForm($subject, $locale, $parentId, $request, $json),
        );
    }

    private function submitForm(Concrete $subject, string $locale, ?int $parentId, Request $request, bool $json): Response
    {
        $objectId = (int) $subject->getId();
        $author = $this->authors?->resolve($request);
        $form = $this->commentForm($subject, $locale, $parentId, $author);
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            throw new BadRequestHttpException('The comment form payload is missing.');
        }

        if ($form->isValid()) {
            $this->events->dispatch(new CommentSubmissionEvent($request, $subject, $form));
        }

        if ($form->isValid()) {
            $data = $form->getData();

            try {
                $comment = $this->comments->create(
                    $subject,
                    $locale,
                    $author?->name ?? (string) $data['authorName'],
                    null !== $author ? $author->email : (string) $data['authorEmail'],
                    null === $author ? 'guest' : 'user',
                    (bool) ($data['subscribeToReplies'] ?? false),
                    (string) $data['content'],
                    $parentId,
                    $author?->id,
                );
            } catch (DomainException|InvalidArgumentException) {
                $form->addError(new FormError($this->translate('comment.unavailable', $locale)));
            }

            if (isset($comment)) {
                $visible = null !== $this->repository->publicComment($subject, $locale, (int) $comment->getId());
                $message = $this->translate($visible ? 'comment.published' : 'comment.pending', $locale);

                if ($json) {
                    return $this->json(['id' => $comment->getId(), 'visible' => $visible, 'message' => $message], Response::HTTP_CREATED);
                }

                $this->addFlash('insquare_comments', $message);

                if ($visible || null !== $parentId) {
                    return $this->redirectToRoute('insquare_opendxp_comments_focus', [
                        'objectId' => $objectId,
                        'commentId' => $visible ? $comment->getId() : $parentId,
                        'locale' => $locale,
                    ], Response::HTTP_SEE_OTHER);
                }

                return $this->redirectToRoute('insquare_opendxp_comments_widget', [
                    'objectId' => $objectId,
                    'locale' => $locale,
                ], Response::HTTP_SEE_OTHER);
            }
        }

        if ($json) {
            $errors = [];

            foreach ($form->getErrors(true) as $error) {
                if (!$error instanceof FormError) {
                    continue;
                }

                $origin = $error->getOrigin();
                $key = $origin === $form || null === $origin ? '_form' : $origin->getName();
                $errors[$key][] = $error->getMessage();
            }

            return $this->json(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->renderInLocale('_form', $locale, [
            'form' => $form->createView(),
            'isReply' => null !== $parentId,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function subject(int $id, string $locale): Concrete
    {
        $subject = DataObject::getById($id);

        if (
            !$subject instanceof Concrete
            || null === $subject->getClassName()
            || !$this->config->isEnabledForClass($subject->getClassName())
            || !$this->subjects->isPubliclyAvailable($subject, $locale)
        ) {
            throw $this->createNotFoundException('Comment subject is not available.');
        }

        return $subject;
    }

    private function publicComment(Concrete $subject, string $locale, int $id): array
    {
        return $this->repository->publicComment($subject, $locale, $id)
            ?? throw $this->createNotFoundException('Comment is not available.');
    }

    private function locale(Request $request): string
    {
        $locale = $request->query->getString('locale', $request->getLocale());

        if (!preg_match('/^[a-zA-Z]{2,8}(?:[-_][a-zA-Z0-9]{1,8}){0,3}$/D', $locale) || \strlen($locale) > 32) {
            throw new BadRequestHttpException('Invalid comment locale.');
        }

        $languages = Tool::getValidLanguages();

        if ([] !== $languages && !\in_array($locale, $languages, true)) {
            throw new BadRequestHttpException('Comment locale is not configured.');
        }

        return $locale;
    }

    private function wantsJson(Request $request, bool $xhrDefault = false): bool
    {
        $explicit = $request->query->getString('format');

        if ('' !== $explicit && !\in_array($explicit, ['html', 'json'], true)) {
            throw new BadRequestHttpException('Unsupported comment response format.');
        }

        $json = '' !== $explicit
            ? 'json' === $explicit
            : ('json' === $request->getPreferredFormat() || ($xhrDefault && $request->isXmlHttpRequest()));

        $request->setRequestFormat($json ? 'json' : 'html');

        return $json;
    }

    private function listing(
        Request $request,
        Concrete $subject,
        string $locale,
        string $view,
        ?int $parentId = null,
        int $defaultLimit = 0,
    ): array {
        $limit = $request->query->getInt('limit', $defaultLimit);
        $page = $request->query->getInt('page', 1);
        $order = strtolower($request->query->getString('order', 'replies' === $view ? 'asc' : 'desc'));

        if ($limit < 1) {
            throw new BadRequestHttpException('A positive integer limit is required.');
        }

        if ($page < 1 || $page - 1 > intdiv(\PHP_INT_MAX, $limit)) {
            throw new BadRequestHttpException('Invalid comment page for the requested limit.');
        }

        if (!\in_array($order, ['asc', 'desc'], true)) {
            throw new BadRequestHttpException('Invalid comment sort order.');
        }

        $result = $this->repository->publicPage($subject, $locale, $parentId, 'roots' === $view, $page, $limit, $order);
        $totalPages = intdiv($result['total'], $limit) + ($result['total'] % $limit !== 0 ? 1 : 0);

        return $result + [
            'objectId' => $subject->getId(),
            'page' => $page,
            'limit' => $limit,
            'nextPage' => $page < $totalPages ? $page + 1 : null,
            'previousPage' => $page > 1 ? $page - 1 : null,
            'order' => $order,
            'view' => $view,
            'parentId' => $parentId,
            'locale' => $locale,
        ];
    }

    private function commentForm(Concrete $subject, string $locale, ?int $parentId, ?CommentAuthor $author): FormInterface
    {
        $canSubscribe = null === $author || null !== $author->email;
        $data = ['subscribeToReplies' => $canSubscribe];
        $params = ['objectId' => $subject->getId(), 'locale' => $locale, 'parentId' => $parentId];

        return $this->createForm(CommentType::class, $data, [
            'action' => $this->generateUrl('insquare_opendxp_comments_submit', $params),
            'method' => 'POST',
            'guest' => null === $author,
            'can_subscribe' => $canSubscribe,
            'csrf_token_id' => sprintf('comment.%d.%s.%d', $subject->getId(), $locale, $parentId),
        ]);
    }

    private function limitSubmission(Request $request): void
    {
        if (0 === $this->config->rateLimit()) {
            return;
        }

        $limit = $this->limiter->create($request->getClientIp() ?? 'unknown')->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }

    private function renderInLocale(string $template, string $locale, array $parameters, int $status = Response::HTTP_OK): Response
    {
        $response = new Response(status: $status);
        $response->setVary('Accept');

        return $this->localeSwitcher->runWithLocale($locale, fn (): Response => $this->render(
            '@InSquareOpendxpComments/frontend/comments/' . $template . '.html.twig',
            ['locale' => $locale] + $parameters,
            $response,
        ));
    }

    private function translate(string $message, string $locale): string
    {
        return $this->translator->trans($message, domain: 'insquare_comments', locale: $locale);
    }
}
