<?php

namespace App\Form;

use App\Enum\UserRole;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class AdminUserType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $passwordConstraints = [
            new Assert\Length(
                min: 8,
                max: 255,
                minMessage: 'Temporary password must be at least {{ limit }} characters.',
            ),
        ];

        if (!$isEdit) {
            array_unshift(
                $passwordConstraints,
                new Assert\NotBlank(message: 'Temporary password is required.'),
            );
        }

        $builder
            ->add('firstName', TextType::class, [
                'label' => 'First name',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'e.g. Amira',
                    'maxlength' => 100,
                ],
                'constraints' => [
                    new Assert\NotBlank(normalizer: 'trim', message: 'First name is required.'),
                    new Assert\Length(max: 100),
                ],
            ])
            ->add('lastName', TextType::class, [
                'label' => 'Last name',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'e.g. Ben Salem',
                    'maxlength' => 100,
                ],
                'constraints' => [
                    new Assert\NotBlank(normalizer: 'trim', message: 'Last name is required.'),
                    new Assert\Length(max: 100),
                ],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Email address',
                'empty_data' => '',
                'attr' => [
                    'placeholder' => 'user@example.com',
                    'maxlength' => 180,
                ],
                'constraints' => [
                    new Assert\NotBlank(normalizer: 'trim', message: 'Enter a valid email address.'),
                    new Assert\Email(message: 'Enter a valid email address.'),
                    new Assert\Length(max: 180),
                ],
            ])
            ->add('role', ChoiceType::class, [
                'label' => 'Role',
                'choices' => [
                    'Parent' => UserRole::ROLE_PARENT->value,
                    'Teacher' => UserRole::ROLE_TEACHER->value,
                    'Admin' => UserRole::ROLE_ADMIN->value,
                ],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Choice(choices: [
                        UserRole::ROLE_PARENT->value,
                        UserRole::ROLE_TEACHER->value,
                        UserRole::ROLE_ADMIN->value,
                    ], message: 'Please select a valid role.'),
                ],
            ])
            ->add('isSuperAdmin', CheckboxType::class, [
                'label' => 'Super administrator',
                'required' => false,
            ])
            ->add('temporaryPassword', PasswordType::class, [
                'label' => $isEdit ? 'New temporary password' : 'Temporary password',
                'required' => !$isEdit,
                'attr' => [
                    'placeholder' => 'At least 8 characters',
                    'autocomplete' => 'new-password',
                ],
                'constraints' => $passwordConstraints,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'is_edit' => false,
            'csrf_protection' => true,
        ]);

        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
