<?php

namespace App\Form;

use App\Entity\TeacherProfile;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class TeacherProfileType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('photo', FileType::class, [
                'label' => 'Profile photo',
                'mapped' => false,
                'required' => false,
                'attr' => [
                    'accept' => 'image/jpeg,image/png,image/webp',
                ],
                'constraints' => [
                    new Assert\Image(
                        maxSize: '2M',
                        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
                        maxSizeMessage: 'The profile photo is too large ({{ size }} {{ suffix }}). Maximum allowed size is 2 MB.',
                        mimeTypesMessage: 'Only JPG, PNG, or WebP images are accepted.',
                    ),
                ],
            ])
            ->add('removePhoto', CheckboxType::class, [
                'label' => 'Remove current photo',
                'mapped' => false,
                'required' => false,
            ])
            ->add('university', TextType::class, [
                'label' => 'University',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'e.g. University of Tunis El Manar',
                    'maxlength' => 255,
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Please enter your university.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('fieldOfStudy', TextType::class, [
                'label' => 'Field of study',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'e.g. Mathematics',
                    'maxlength' => 255,
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Please enter your field of study.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('studyYear', IntegerType::class, [
                'label' => 'Study year',
                'required' => false,
                'attr' => [
                    'min' => 1,
                    'max' => 8,
                    'placeholder' => 'e.g. 4',
                ],
                'constraints' => [
                    new Assert\Range(
                        min: 1,
                        max: 8,
                        notInRangeMessage: 'Study year must be between {{ min }} and {{ max }}.',
                    ),
                ],
            ])
            ->add('academicDegree', TextType::class, [
                'label' => 'Academic degree',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'e.g. Master’s degree',
                    'maxlength' => 255,
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Please enter your academic degree.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('phone', TelType::class, [
                'label' => 'Phone number',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => '+216 20 000 000',
                    'maxlength' => 30,
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Please enter your phone number.'),
                    new Assert\Length(max: 30),
                ],
            ])
            ->add('bio', TextareaType::class, [
                'label' => 'Short bio',
                'required' => false,
                'attr' => [
                    'rows' => 4,
                    'maxlength' => 255,
                    'placeholder' => 'Tell families about your teaching style and experience...',
                ],
                'constraints' => [
                    new Assert\Length(max: 255),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TeacherProfile::class,
            'csrf_protection' => true,
        ]);
    }
}
