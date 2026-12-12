<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CarteVisite;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * @extends ServiceEntityRepository<CarteVisite>
 */
class CarteVisiteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CarteVisite::class);
    }

    /**
     * Adresse libre tirée d'un nom : « Hélène Dupré » → helene-dupre, puis helene-dupre-2…
     * si elle est déjà prise. Coupée à 36 caractères pour laisser la place au suffixe.
     */
    public function slugLibre(string $nom): string
    {
        $base = trim(substr((new AsciiSlugger('fr'))->slug($nom)->lower()->toString(), 0, 36), '-') ?: 'carte';
        $slug = $base;
        for ($n = 2; $this->findOneBy(['slug' => $slug]) !== null; ++$n) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }
}
