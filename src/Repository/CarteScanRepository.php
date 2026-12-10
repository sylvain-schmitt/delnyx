<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CarteScan;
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
    public function compterDepuis(\DateTimeImmutable $depuis): array
    {
        $lignes = $this->createQueryBuilder('s')
            ->select('s.source AS source, COUNT(s.id) AS n')
            ->andWhere('s.createdAt >= :depuis')
            ->setParameter('depuis', $depuis)
            ->groupBy('s.source')
            ->getQuery()
            ->getArrayResult();

        $compte = ['nfc' => 0, 'qr' => 0];
        foreach ($lignes as $ligne) {
            if (isset($compte[$ligne['source']])) {
                $compte[$ligne['source']] = (int) $ligne['n'];
            }
        }
        $compte['total'] = $compte['nfc'] + $compte['qr'];

        return $compte;
    }
}
