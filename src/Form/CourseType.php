<?php

namespace App\Form;

use App\Entity\Course;
use App\Entity\SchoolLevel;
use App\Entity\Subject;
use App\Repository\SchoolLevelRepository;
use App\Repository\SubjectRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class CourseType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'Course title',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'e.g. Algebra Essentials: From Basics to Confidence',
                    'maxlength' => 255,
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Please enter a course title.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('shortDescription', TextareaType::class, [
                'label' => 'Short description',
                'empty_data' => '',
                'attr' => [
                    'rows' => 2,
                    'placeholder' => 'A concise summary shown on course cards...',
                    'maxlength' => 255,
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Please enter a short description.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Description',
                'required' => false,
                'attr' => [
                    'rows' => 5,
                    'placeholder' => 'Describe what the course covers, how lessons are structured, and who it helps...',
                ],
            ])
            ->add('language', ChoiceType::class, [
                'label' => 'Language',
                'choices' => [
                    'Arabic' => 'Arabic',
                    'French' => 'French',
                    'English' => 'English',
                ],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Choice(choices: ['Arabic', 'French', 'English']),
                ],
            ])
            ->add('priceMinor', IntegerType::class, [
                'label' => 'Price (minor units)',
                'attr' => [
                    'min' => 0,
                    'placeholder' => '25000',
                ],
                'constraints' => [
                    new Assert\NotNull(message: 'Please enter a price in minor units.'),
                    new Assert\GreaterThanOrEqual(value: 0, message: 'Price cannot be negative.'),
                ],
            ])
            ->add('currency', ChoiceType::class, [
                'label' => 'Currency',
                'choices' => [
                    'TND' => 'TND',
                    'EUR' => 'EUR',
                    'USD' => 'USD',
                ],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Choice(choices: ['TND', 'EUR', 'USD']),
                ],
            ])
            ->add('thumbnail', FileType::class, [
                'label' => 'Course thumbnail',
                'mapped' => false,
                'required' => false,
                'attr' => [
                    'accept' => 'image/jpeg,image/png,image/webp',
                ],
                'constraints' => [
                    new Assert\Image(
                        maxSize: '2M',
                        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
                        mimeTypesMessage: 'Please upload a valid JPG, PNG, or WEBP image.',
                    ),
                ],
            ])
            ->add('subject', EntityType::class, [
                'class' => Subject::class,
                'label' => 'Subject',
                'placeholder' => 'Select a subject',
                'choice_label' => 'name',
                'query_builder' => static function (SubjectRepository $repository) use ($options) {
                    $course = $options['data'] ?? null;
                    $currentSubjectId = $course instanceof Course ? $course->getSubject()?->getId() : null;

                    $qb = $repository->createQueryBuilder('s')
                        ->orderBy('s.position', 'ASC')
                        ->addOrderBy('s.id', 'ASC');

                    if ($currentSubjectId !== null) {
                        $qb->andWhere('s.isActive = :active OR s.id = :currentId')
                            ->setParameter('active', true)
                            ->setParameter('currentId', $currentSubjectId);
                    } else {
                        $qb->andWhere('s.isActive = :active')
                            ->setParameter('active', true);
                    }

                    return $qb;
                },
                'constraints' => [
                    new Assert\NotNull(message: 'Please select a subject.'),
                ],
            ])
            ->add('levels', EntityType::class, [
                'class' => SchoolLevel::class,
                'label' => 'School levels',
                'choice_label' => static fn (SchoolLevel $level): string => sprintf(
                    '%s (%s)',
                    (string) $level->getName(),
                    $level->getCycle()->label(),
                ),
                'multiple' => true,
                'expanded' => true,
                'by_reference' => false,
                'query_builder' => static function (SchoolLevelRepository $repository) use ($options) {
                    $course = $options['data'] ?? null;
                    $currentIds = [];
                    if ($course instanceof Course) {
                        foreach ($course->getLevels() as $level) {
                            if ($level->getId() !== null) {
                                $currentIds[] = $level->getId();
                            }
                        }
                    }

                    $qb = $repository->createQueryBuilder('l')
                        ->orderBy('l.position', 'ASC')
                        ->addOrderBy('l.id', 'ASC');

                    if ($currentIds !== []) {
                        $qb->andWhere('l.isActive = :active OR l.id IN (:currentIds)')
                            ->setParameter('active', true)
                            ->setParameter('currentIds', $currentIds);
                    } else {
                        $qb->andWhere('l.isActive = :active')
                            ->setParameter('active', true);
                    }

                    return $qb;
                },
                'constraints' => [
                    new Assert\Count(min: 1, minMessage: 'Select at least one school level.'),
                ],
            ])
            ->add('learningObjectives', CollectionType::class, [
                'label' => 'Learning objectives',
                'entry_type' => TextType::class,
                'entry_options' => [
                    'label' => false,
                    'attr' => [
                        'placeholder' => 'e.g. Solve linear equations step by step',
                        'maxlength' => 255,
                    ],
                ],
                'allow_add' => true,
                'allow_delete' => true,
                'prototype' => true,
                'delete_empty' => true,
                'constraints' => [
                    new Assert\Count(min: 1, minMessage: 'Add at least one learning objective.'),
                ],
            ])
            ->add('prerequisites', CollectionType::class, [
                'label' => 'Prerequisites',
                'required' => false,
                'entry_type' => TextType::class,
                'entry_options' => [
                    'label' => false,
                    'attr' => [
                        'placeholder' => 'e.g. Basic arithmetic and fractions',
                        'maxlength' => 255,
                    ],
                ],
                'allow_add' => true,
                'allow_delete' => true,
                'prototype' => true,
                'delete_empty' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Course::class,
            'csrf_protection' => true,
        ]);
    }
}
