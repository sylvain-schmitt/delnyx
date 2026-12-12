<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CarteScan;
use App\Entity\CarteVisite;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CarteScan>
 */
class CarteScanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CarteScan::class);
    }

    /**
     * Ouvertures par source depuis une date, toujours avec les deux clés.
     *
     * @return array{nfc: int, qr: int, total: int}
     */
    public function compterDepuis(\DateTimeImmutable $depuis, ?CarteVisite $carte = null): array
    {
        // Sans carte = MA carte (/carte) : les ouvertures des cartes clients ne s'y ajoutent pas.
        $qb = $this->createQueryBuilder('s')
            ->select('s.source AS source, COUNT(s.id) AS n')
            ->andWhere('s.createdAt >= :depuis')
            ->setParameter('depuis', $depuis)
            ->groupBy('s.source');
        if ($carte === null) {
            $qb->andWhere('s.carte IS NULL');
        } else {
            $qb->andWhere('s.carte = :carte')->setParameter('carte', $carte);
        }
        $lignes = $qb->getQuery()->getArrayResult();

        $compte = ['nfc' => 0, 'qr' => 0];
        foreach ($lignes as $ligne) {
            if (isset($compte[$ligne['source']])) {
                $compte[$ligne['source']] = (int) $ligne['n'];
            }
        }
        $compte['total'] = $compte['nfc'] + $compte['qr'];

        return $compte;
    }

    /**
     * Ouvertures totales de chaque carte client, en une requête.
     *
     * @return array<int, int> id de carte => nombre
     */
    public function compterParCarte(): array
    {
        $lignes = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.carte) AS carte, COUNT(s.id) AS n')
            ->andWhere('s.carte IS NOT NULL')
            ->groupBy('s.carte')
            ->getQuery()
            ->getArrayResult();

        $compte = [];
        foreach ($lignes as $ligne) {
            $compte[(int) $ligne['carte']] = (int) $ligne['n'];
        }

        return $compte;
    }
}
