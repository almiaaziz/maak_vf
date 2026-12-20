<?php

namespace App\Form;

use App\Entity\Course;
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
    // TEMPORARY: Replace with EntityType::class once the Subject entity is created.
    public const TEMPORARY_SUBJECTS = [
        'Mathematics' => 'Mathematics',
        'Physics' => 'Physics',
        'Chemistry' => 'Chemistry',
        'Biology' => 'Biology',
        'English' => 'English',
        'French' => 'French',
        'Computer Science' => 'Computer Science',
        'Programming' => 'Programming',
    ];

    // TEMPORARY: Replace with EntityType::class once the SchoolLevel entity is created.
    public const TEMPORARY_LEVELS = [
        'Primary (Grades 1-6)' => 'Primary (Grades 1-6)',
        'Middle school (Grades 7-9)' => 'Middle school (Grades 7-9)',
    ];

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
            // TEMPORARY unmapped field until Subject entity exists.
            ->add('subject', ChoiceType::class, [
                'label' => 'Subject (temporary list)',
                'mapped' => false,
                'choices' => self::TEMPORARY_SUBJECTS,
                'constraints' => [
                    new Assert\NotBlank(message: 'Please select a subject.'),
                ],
            ])
            // TEMPORARY unmapped field until SchoolLevel entity exists.
            ->add('levels', ChoiceType::class, [
                'label' => 'School levels (temporary list)',
                'mapped' => false,
                'choices' => self::TEMPORARY_LEVELS,
                'multiple' => true,
                'expanded' => true,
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
