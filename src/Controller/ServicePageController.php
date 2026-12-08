<?php

namespace App\Controller;

use App\Seo\PagesServices;
use App\Seo\ZoneIntervention;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pages de service détaillées et page « Zone d'intervention » (08/12/2026) —
 * le contenu vit dans `App\Seo\PagesServices` et `App\Seo\ZoneIntervention`.
 */
final class ServicePageController extends AbstractController
{
    #[Route('/services/{slug}', name: 'app_service_page', requirements: ['slug' => '[a-z0-9-]+'])]
    public function service(string $slug): Response
    {
        if (!PagesServices::existe($slug)) {
            throw new NotFoundHttpException();
        }

        return $this->render('services/page.html.twig', [
            'slug'   => $slug,
            'page'   => PagesServices::PAGES[$slug],
            'autres' => array_diff_key(PagesServices::PAGES, [$slug => true]),
        ]);
    }

    #[Route('/zone-intervention', name: 'app_zone')]
    public function zone(): Response
    {
        return $this->render('services/zone.html.twig', [
            'departements' => ZoneIntervention::DEPARTEMENTS,
            'services'     => PagesServices::PAGES,
        ]);
    }
}
