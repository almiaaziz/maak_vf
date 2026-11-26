<?php

namespace App\Controller;

use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Entity\UserToken;
use App\Enum\AccountStatus;
use App\Enum\TokenPurpose;
use App\Enum\UserRole;
use App\Form\ForgotPasswordType;
use App\Form\RegisterParentType;
use App\Form\RegisterTeacherType;
use App\Form\ResetPasswordType;
use App\Service\UserTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    #[Route('/register', name: 'app_register', methods: ['GET'])]
    public function registerChoice(): Response
    {
        return $this->render('security/register.html.twig');
    }
        #[Route('/register/parent', name: 'app_register_parent', methods: ['GET', 'POST'])]
    public function registerParent(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        UserTokenService $tokenService,

    ): Response {
        $user = new User();

        $form = $this->createForm(RegisterParentType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();

            $user->setRoles([UserRole::ROLE_PARENT->value]);
            $user->setStatus(AccountStatus::STATUS_PENDING_VERIFICATION->value);
            $user->setTermsAcceptedAt(new \DateTimeImmutable());
            $user->setCreatedAt(new \DateTimeImmutable());

            $user->setPassword(
                $passwordHasher->hashPassword($user, $plainPassword)
            );

            $parentProfile = new ParentProfile();
            $parentProfile->setUser($user);
            $parentProfile->setFirstName($form->get('firstName')->getData());
            $parentProfile->setLastName($form->get('lastName')->getData());
            $parentProfile->setPhone($form->get('phone')->getData());
            $parentProfile->setAddress($form->get('address')->getData());

            $entityManager->persist($user);
            $entityManager->persist($parentProfile);
            $entityManager->flush();

            $tokenService->createEmailVerificationToken($user);

            $this->addFlash(
                'success',
                'Your account has been created. Email verification will be available in the next step.'
            );

            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/parent.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/register/teacher', name: 'app_register_teacher', methods: ['GET', 'POST'])]
    public function registerTeacher(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        UserTokenService $tokenService,
    ): Response {
        $user = new User();

        $form = $this->createForm(RegisterTeacherType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();

            $user->setRoles([UserRole::ROLE_TEACHER->value]);
            $user->setStatus(AccountStatus::STATUS_PENDING_VERIFICATION->value);
            $user->setTermsAcceptedAt(new \DateTimeImmutable());
            $user->setCreatedAt(new \DateTimeImmutable());

            $user->setPassword(
                $passwordHasher->hashPassword($user, $plainPassword)
            );

            $teacherProfile = new TeacherProfile();
            $teacherProfile->setUser($user);
            $teacherProfile->setFirstName($form->get('firstName')->getData());
            $teacherProfile->setLastName($form->get('lastName')->getData());
            $teacherProfile->setPhone($form->get('phone')->getData());
            $teacherProfile->setUniversity($form->get('university')->getData());
            $teacherProfile->setFieldOfStudy($form->get('fieldOfStudy')->getData());
            $teacherProfile->setAcademicDegree($form->get('academicDegree')->getData());

            $entityManager->persist($user);
            $entityManager->persist($teacherProfile);
            $entityManager->flush();

            $tokenService->createEmailVerificationToken($user);


            $this->addFlash(
                'success',
                'Your account has been created. Email verification will be available in the next step.'
            );

            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/teacher.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route(path: '/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // get the login error if there is one
        $error = $authenticationUtils->getLastAuthenticationError();

        // last username entered by the user
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
        ]);
    }

    #[Route(path: '/logout', name: 'app_logout')]
    public function logout(): void
    {
        throw new \LogicException('This method can be blank - it will be intercepted by the logout key on your firewall.');
    }

    #[Route('/verify-email/{token}', name: 'app_verify_email', methods: ['GET'])]
    public function verify(
        string $token,
        Request $request,
        UserTokenService $tokenService,
        EntityManagerInterface $entityManager,
    ): Response {
       
        $verificationToken = $tokenService->findValidToken(
            $token,
            TokenPurpose::PURPOSE_EMAIL_VERIFICATION->value
        );

        if (!$verificationToken) {
            $this->addFlash('error', 'This verification link is invalid, expired, or already used.');
            return $this->redirectToRoute('app_login');
        }

        $user = $verificationToken->getUser();

        if (!$user instanceof User) {
            throw $this->createNotFoundException();
        }

        $user->setEmailVerifiedAt(new \DateTimeImmutable());

        if ($user->getStatus() === AccountStatus::STATUS_PENDING_VERIFICATION->value) {
            $user->setStatus(AccountStatus::STATUS_ACTIVE->value);
        }

        $tokenService->consumeToken($verificationToken);
        $entityManager->flush();

        $this->addFlash(
            'success',
            'Your email has been verified. You can now log in.'
        );

        return $this->redirectToRoute('app_login');
    }

#[Route('/forgot-password', name: 'app_forgot_password', methods: ['GET', 'POST'])]
public function requestReset(
    Request $request,
    EntityManagerInterface $entityManager,
    UserTokenService $tokenService,
): Response {
    $form = $this->createForm(ForgotPasswordType::class);

    $form->handleRequest($request);

    if ($form->isSubmitted() && $form->isValid()) {

        $email = strtolower(trim((string) $form->get('email')->getData()));

        $user = $entityManager
            ->getRepository(User::class)
            ->findOneBy(['email' => $email]);

        if (
            $user instanceof User
            && $user->isEmailVerified()
            && $user->getStatus() === AccountStatus::STATUS_ACTIVE->value
        ) {
            $tokenService->createPasswordResetToken($user);
        }

        $this->addFlash(
            'success',
            'If an eligible account exists with that email, a password reset link will be sent.'
        );

        return $this->redirectToRoute('app_forgot_password');
    }

    return $this->render('security/forgot-password.html.twig', [
        'form' => $form->createView(),
    ]);
}

#[Route('/reset-password/{token}', name: 'app_reset_password', methods: ['GET', 'POST'])]
public function reset(
    string $token,
    Request $request,
    UserTokenService $tokenService,
    UserPasswordHasherInterface $passwordHasher,
    EntityManagerInterface $entityManager
): Response {
    $resetToken = $tokenService->findValidToken(
        $token,
        TokenPurpose::PURPOSE_PASSWORD_RESET->value
    );

    if (!$resetToken) {
        $this->addFlash(
            'error',
            'This password reset link is invalid, expired, or already used.'
        );

        return $this->redirectToRoute('app_forgot_password');
    }

    $user = $resetToken->getUser();

    if (!$user instanceof User) {
        throw $this->createNotFoundException();
    }

    $form = $this->createForm(ResetPasswordType::class, $user);

    $form->handleRequest($request);

    if ($form->isSubmitted() && $form->isValid()) {
        $password = $form->get('plainPassword')->getData();

        $user->setPassword(
            $passwordHasher->hashPassword($user, $password)
        );

        $tokenService->consumeToken($resetToken);

        // Invalidate all other outstanding password-reset tokens.
        $otherTokens = $entityManager
            ->getRepository(UserToken::class)
            ->findBy([
                'user' => $user,
                'purpose' => TokenPurpose::PURPOSE_PASSWORD_RESET->value,
                'usedAt' => null,
            ]);

        foreach ($otherTokens as $otherToken) {
            $otherToken->setUsedAt(new \DateTimeImmutable());
        }

        $entityManager->flush();

        $this->addFlash(
            'success',
            'Your password has been changed. You can now log in.'
        );

        return $this->redirectToRoute('app_login');
    }

    return $this->render('security/reset.html.twig', [
        'form' => $form->createView(),
        'token' => $token,
    ]);
}
}
