<?php

declare(strict_types=1);

namespace InSquare\OpendxpCommentsBundle\Form;

use InSquare\OpendxpCommentsBundle\Service\CommentsConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class CommentType extends AbstractType
{
    public function __construct(private readonly CommentsConfig $config)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['guest']) {
            $builder
                ->add('authorName', TextType::class, [
                    'label' => 'comment.author_name',
                    'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 190)],
                    'attr' => ['maxlength' => 190, 'autocomplete' => 'name'],
                ])
                ->add('authorEmail', EmailType::class, [
                    'label' => 'comment.author_email',
                    'constraints' => [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 255)],
                    'attr' => ['maxlength' => 255, 'autocomplete' => 'email'],
                ]);
        }

        $builder
            ->add('content', TextareaType::class, [
                'label' => 'comment.content',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: $this->config->maxContentLength())],
                'attr' => ['maxlength' => $this->config->maxContentLength()],
            ])
            ->add('subscribeToReplies', CheckboxType::class, [
                'label' => 'comment.subscribe',
                'required' => false,
                'disabled' => !$options['can_subscribe'],
            ])
            ->add('website', TextType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'comment.website',
                'constraints' => [new Assert\Blank()],
                'row_attr' => ['hidden' => true],
                'attr' => ['autocomplete' => 'off', 'tabindex' => '-1'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'guest' => true,
                'can_subscribe' => true,
                'csrf_protection' => true,
                'translation_domain' => 'insquare_comments',
            ])
            ->setAllowedTypes('guest', 'bool')
            ->setAllowedTypes('can_subscribe', 'bool');
    }
}
