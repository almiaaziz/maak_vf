<?php

namespace App\Controller;

use App\Service\CatalogueProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(CatalogueProvider $catalogueProvider): Response
    {
        $homeData = $catalogueProvider->getHomeData();

        return $this->render('home/index.html.twig', [
            'courses' => $homeData['courses'],
            'subjects' => $homeData['subjects'],
            'featuredTeachers' => $homeData['featuredTeachers'],
            'homeStats' => $homeData['stats'],
        ]);
    }
}
