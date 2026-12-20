<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class TeacherVerificationRejectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('rejectionReason', TextareaType::class, [
            'label' => 'Rejection reason',
            'required' => true,
            'attr' => [
                'rows' => 4,
                'maxlength' => 255,
                'placeholder' => 'Explain what is unclear or missing so the teacher can resubmit...',
            ],
            'constraints' => [
                new Assert\NotBlank(
                    normalizer: 'trim',
                    message: 'A rejection reason is required.',
                ),
                new Assert\Length(
                    max: 255,
                    maxMessage: 'Rejection reason must be {{ limit }} characters or fewer.',
                ),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'csrf_protection' => true,
        ]);
    }
}
