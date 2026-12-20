<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class TeacherVerificationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('proof', FileType::class, [
            'label' => 'Student card or enrollment certificate (PDF, JPG, or PNG)',
            'mapped' => false,
            'required' => true,
            'attr' => [
                'accept' => '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png',
            ],
            'constraints' => [
                new Assert\NotNull(message: 'Please attach a PDF, JPG, or PNG file.'),
                new Assert\File(
                    maxSize: '5M',
                    mimeTypes: ['application/pdf', 'image/jpeg', 'image/png'],
                    maxSizeMessage: 'The file is too large ({{ size }} {{ suffix }}). Maximum allowed size is 5 MB.',
                    mimeTypesMessage: 'Only PDF, JPG, or PNG files are accepted.',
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
