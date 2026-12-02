<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Client;
use App\Entity\Subscription;
use App\Entity\Tariff;
use App\Repository\SubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\InvoiceService;
use App\Entity\Invoice;
use App\Entity\InvoiceStatus;
use App\Entity\InvoiceLine;
use App\Service\EmailService;
use App\Service\MagicLinkService; // AJOUTÉ
use Psr\Log\LoggerInterface;
use Stripe\StripeClient;

class StripeService
{
    private ?StripeClient $stripe = null;
    private ?string $fallbackSecretKey;

    public function __construct(
        private readonly \App\Repository\CompanySettingsRepository $settingsRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SubscriptionRepository $subscriptionRepository,
        private readonly \App\Repository\ClientRepository $clientRepository,
        private readonly InvoiceService $invoiceService,
        private readonly EmailService $emailService,
        private readonly MagicLinkService $magicLinkService,
        private readonly LoggerInterface $logger,
        private readonly AqualizeNotifierService $aqualizeNotifier,
        ?string $stripeSecretKey = null
    ) {
        // Stocke la clé .env comme fallback
        $this->fallbackSecretKey = $stripeSecretKey;
    }

    /**
     * Récupère le client Stripe avec la clé depuis CompanySettings ou .env en fallback
     */
    private function getStripeClient(): ?StripeClient
    {
        if ($this->stripe !== null) {
            return $this->stripe;
        }

        // Priorité 1 : Clé depuis CompanySettings
        $settings = $this->settingsRepository->findFirst();
        if ($settings && $settings->hasValidStripeConfig()) {
            $this->stripe = new StripeClient($settings->getStripeSecretKey());
            return $this->stripe;
        }

        // Priorité 2 : Fallback sur .env
        if (!empty($this->fallbackSecretKey)) {
            $this->stripe = new StripeClient($this->fallbackSecretKey);
            return $this->stripe;
        }

        return null;
    }

    /**
     * Vérifie si Stripe est configuré
     */
    public function isConfigured(): bool
    {
        return $this->getStripeClient() !== null;
    }

    /**
     * Récupère la clé publique Stripe
     */
    public function getPublishableKey(): ?string
    {
        $settings = $this->settingsRepository->findFirst();
        if ($settings && $settings->hasValidStripeConfig()) {
            return $settings->getStripePublishableKey();
        }

        // Fallback sur env (pas idéal mais rétrocompatible)
        return $_ENV['STRIPE_PUBLISHABLE_KEY'] ?? null;
    }

    /**
     * Récupère le secret webhook Stripe
     */
    public function getWebhookSecret(): ?string
    {
        $settings = $this->settingsRepository->findFirst();
        if ($settings && !empty($settings->getStripeWebhookSecret())) {
            return $settings->getStripeWebhookSecret();
        }

        // Fallback sur env
        return $_ENV['STRIPE_WEBHOOK_SECRET'] ?? null;
    }

    /**
     * Récupère la clé secrète Stripe pour les appels API directs
     * Note: Préférez utiliser getStripeClient() quand possible
     */
    public function getSecretKey(): ?string
    {
        $settings = $this->settingsRepository->findFirst();
        if ($settings && $settings->hasValidStripeConfig()) {
            return $settings->getStripeSecretKey();
        }

        // Fallback sur env
        return $this->fallbackSecretKey ?: ($_ENV['STRIPE_SECRET_KEY'] ?? null);
    }


    /**
     * Crée ou récupère un client Stripe pour un client Delnyx
     */
    public function ensureStripeCustomer(Client $client): string
    {
        if ($client->getStripeCustomerId()) {
            return $client->getStripeCustomerId();
        }

        try {
            // Chercher par email d'abord pour éviter doublons
            $existing = $this->getStripeClient()->customers->search([
                'query' => "email:'" . $client->getEmail() . "'",
            ]);

            if (count($existing->data) > 0) {
                $customerId = $existing->data[0]->id;
            } else {
                $customer = $this->getStripeClient()->customers->create([
                    'email' => $client->getEmail(),
                    'name' => $client->getNomComplet(),
                    'phone' => $client->getTelephone(),
                    'metadata' => [
                        'client_id' => $client->getId(),
                    ]
                ]);
                $customerId = $customer->id;
            }

            $client->setStripeCustomerId($customerId);
            $this->entityManager->flush();

            return $customerId;
        } catch (\Exception $e) {
            $this->logger->error('Erreur création client Stripe: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Crée un abonnement pour un client
     *
     * @param Client $client
     * @param array $items Liste d'items formatés (soit ['price' => 'id'], soit ['price_data' => ...])
     * @return \Stripe\Subscription
     */
    public function createSubscription(Client $client, array $items): \Stripe\Subscription
    {
        $customerId = $this->ensureStripeCustomer($client);

        try {
            $subscription = $this->getStripeClient()->subscriptions->create([
                'customer' => $customerId,
                'items' => $items,
                'payment_behavior' => 'default_incomplete',
                'payment_settings' => ['save_default_payment_method' => 'on_subscription'],
                'collection_method' => 'charge_automatically',
                'expand' => ['latest_invoice.payment_intent'],
                'metadata' => [
                    'source' => 'delnyx_admin'
                ]
            ]);

            return $subscription;
        } catch (\Exception $e) {
            $this->logger->error('Erreur création abonnement Stripe: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Annule un abonnement
     */
    public function cancelSubscription(Subscription $subscription): void
    {
        if (!$subscription->getStripeSubscriptionId()) {
            return;
        }

        try {
            $stripeSub = $this->getStripeClient()->subscriptions->cancel(
                $subscription->getStripeSubscriptionId(),
                []
            );

            if ($stripeSub->status === 'canceled') {
                $subscription->setStatus('canceled');
                $this->entityManager->flush();

                // Notification Admin
                try {
                    $this->emailService->sendSubscriptionNotificationAdmin('résiliation', $subscription);
                } catch (\Exception $e) {
                    $this->logger->error('Erreur notification admin annulation sub: ' . $e->getMessage());
                }
            } else {
                $this->logger->warning('Annulation incomplète Stripe le statut retourné est : ' . $stripeSub->status);
                // On peut décider de mettre 'canceled' ou un autre statut intermédiaire
                // Pour l'instant on garde le comportement : seulement si confirmé annulé
            }
        } catch (\Exception $e) {
            $this->logger->error('Erreur annulation abonnement Stripe: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Synchronise le statut d'un abonnement local avec Stripe
     */
    public function syncSubscriptionStatus(Subscription $subscription): void
    {
        if (!$subscription->getStripeSubscriptionId()) {
            return;
        }

        try {
            $stripeSub = $this->getStripeClient()->subscriptions->retrieve($subscription->getStripeSubscriptionId(), ['expand' => ['items.data.price']]);
            $subscription->setStatus($stripeSub->status);

            // Synchroniser le montant et l'unité de l'abonnement
            if (!empty($stripeSub->items->data)) {
                $item = $stripeSub->items->data[0];
                $price = $item->price;
                if ($price && isset($price->unit_amount)) {
                    $subscription->setAmount((string) ($price->unit_amount / 100));
                }



                if ($price && isset($price->recurring->interval)) {
                    $subscription->setIntervalUnit($price->recurring->interval);
                }
            }

            if (!empty($stripeSub->current_period_start)) {
                $subscription->setCurrentPeriodStart((new \DateTime())->setTimestamp($stripeSub->current_period_start));
            }

            if (!empty($stripeSub->current_period_end)) {
                $subscription->setCurrentPeriodEnd((new \DateTime())->setTimestamp($stripeSub->current_period_end));
            }

            $this->entityManager->flush();
        } catch (\Exception $e) {
            $this->logger->error('Erreur sync abonnement: ' . $e->getMessage());
        }
    }

    /**
     * Récupère un PaymentIntent Stripe
     */
    public function retrievePaymentIntent(string $paymentIntentId): ?\Stripe\PaymentIntent
    {
        try {
            return $this->getStripeClient()->paymentIntents->retrieve($paymentIntentId);
        } catch (\Exception $e) {
            $this->logger->error('Erreur récupération PaymentIntent Stripe: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Crée un remboursement Stripe
     */
    public function createRefund(string $paymentIntentId, float $amount, array $metadata = []): \Stripe\Refund
    {
        try {
            return $this->getStripeClient()->refunds->create([
                'payment_intent' => $paymentIntentId,
                'amount' => (int) round($amount * 100),
                'metadata' => $metadata
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Erreur remboursement Stripe: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Récupère une session Stripe Checkout
     */
    public function retrieveSession(string $sessionId): ?\Stripe\Checkout\Session
    {
        try {
            return $this->getStripeClient()->checkout->sessions->retrieve($sessionId, ['expand' => ['customer']]);
        } catch (\Exception $e) {
            $this->logger->error('Erreur récupération session Stripe: ' . $e->getMessage());
            return null;
        }
    }
    /**
     * Crée ou met à jour une souscription locale à partir d'une session Stripe
     */
    public function createOrUpdateSubscriptionFromSession(\Stripe\Checkout\Session $session): void
    {
        $stripeSubscriptionId = $session->subscription;
        $stripeCustomerId = $session->customer instanceof \Stripe\Customer ? $session->customer->id : $session->customer;

        // Récupérer les métadonnées depuis la session
        $clientId = $session->metadata->client_id ?? null;
        $invoiceId = $session->metadata->invoice_id ?? null;

        // Si métadonnées manquantes dans la session, tenter de les récupérer de l'abonnement lui-même
        if ((!$clientId || !$invoiceId) && $stripeSubscriptionId && is_string($stripeSubscriptionId)) {
            try {
                $stripeSub = $this->getStripeClient()->subscriptions->retrieve($stripeSubscriptionId);
                $clientId = $clientId ?? ($stripeSub->metadata->client_id ?? null);
                $invoiceId = $invoiceId ?? ($stripeSub->metadata->invoice_id ?? null);
                error_log(sprintf('DEBUG: Metadata from Subscription object. Client: %s, Invoice: %s', $clientId ?? 'NULL', $invoiceId ?? 'NULL'));
            } catch (\Exception $e) {
                error_log('DEBUG: Could not retrieve subscription for metadata: ' . $e->getMessage());
            }
        }

        error_log(sprintf(
            'DEBUG: StripeService::createOrUpdateSubscriptionFromSession. Session: %s, Sub: %s, Client: %s, Invoice: %s',
            $session->id,
            $stripeSubscriptionId ?? 'NULL',
            $clientId ?? 'NULL',
            $invoiceId ?? 'NULL'
        ));

        if (!$stripeSubscriptionId) {
            error_log('DEBUG: No stripeSubscriptionId found in session metadata or object.');
            return;
        }

        // 1. Sync Customer ID
        $client = null;
        if ($clientId) {
            $client = $this->clientRepository->find($clientId);
            if ($client && $stripeCustomerId && !$client->getStripeCustomerId()) {
                $client->setStripeCustomerId((string) $stripeCustomerId);
                $this->entityManager->flush();
                $this->logger->info('Stripe Customer ID synchronisé via session', ['client_id' => $clientId]);
            }
        }

        if (!$client && $stripeCustomerId) {
            // Tentative de retrouver le client par Stripe ID
            $client = $this->clientRepository->findOneBy(['stripeCustomerId' => $stripeCustomerId]);
        }

        if (!$client) {
            // Auto-création client Delnyx depuis les données Stripe Customer
            if ($stripeCustomerId) {
                try {
                    $stripeCustomer = $this->getStripeClient()->customers->retrieve((string) $stripeCustomerId);
                    $stripeEmail = $stripeCustomer->email ?? '';

                    // Cherche d'abord par email pour éviter la violation de contrainte d'unicité
                    $client = $stripeEmail ? $this->clientRepository->findOneBy(['email' => $stripeEmail]) : null;

                    if ($client) {
                        // Client existant sans stripeCustomerId — on le lie
                        if (!$client->getStripeCustomerId()) {
                            $client->setStripeCustomerId((string) $stripeCustomerId);
                            $this->entityManager->flush();
                        }
                        $this->logger->info('Client Delnyx existant lié à Stripe', ['email' => $stripeEmail]);
                    } else {
                        $nameParts = explode(' ', $stripeCustomer->name ?? 'Aqualize User', 2);
                        $client = new Client();
                        $client->setNom($nameParts[0] ?? 'Aqualize');
                        $client->setPrenom($nameParts[1] ?? 'User');
                        $client->setEmail($stripeEmail);
                        $client->setStripeCustomerId((string) $stripeCustomerId);
                        $client->setStatut(\App\Entity\ClientStatus::ACTIF);
                        $this->entityManager->persist($client);
                        $this->entityManager->flush();
                        $this->logger->info('Client Delnyx auto-créé depuis Stripe', ['email' => $stripeEmail]);
                    }
                } catch (\Exception $e) {
                    $this->logger->error('Échec auto-création client Delnyx: ' . $e->getMessage());
                    return;
                }
            } else {
                $this->logger->error('Client introuvable et pas de stripeCustomerId pour la session ' . $session->id);
                return;
            }
        }

        // 2. Vérifier si l'abonnement existe déjà
        $subscription = $this->subscriptionRepository->findOneBy(['stripeSubscriptionId' => $stripeSubscriptionId]);

        if (!$subscription) {
            error_log('DEBUG: Subscription not found locally for Stripe ID ' . $stripeSubscriptionId . '. Creating one.');
        } else {
            error_log('DEBUG: Subscription found locally with ID ' . $subscription->getId());
        }

        if (!$subscription && $invoiceId) {
            // Upgrade d'abonnement manuel ?
            $invoice = $this->entityManager->getRepository(Invoice::class)->find($invoiceId);
            if ($invoice && $invoice->getSubscription()) {
                $subToCheck = $invoice->getSubscription();
                if (!$subToCheck->getStripeSubscriptionId()) {
                    $subscription = $subToCheck;
                    $subscription->setStripeSubscriptionId($stripeSubscriptionId);
                    $this->logger->info('Abonnement manuel upgradé vers Stripe', ['sub_id' => $subscription->getId()]);
                    error_log('DEBUG: Manual subscription upgraded to Stripe ID.');
                }
            }
        }

        if (!$subscription) {
            $subscription = new Subscription();
            $subscription->setClient($client);
            $subscription->setStripeSubscriptionId($stripeSubscriptionId);
            $subscription->setStatus('active');
            $subscription->setIntervalUnit('month'); // Valeur par défaut, sera mise à jour par sync
            $subscription->setAmount('0.00');
            $subscription->setCurrentPeriodStart(new \DateTime());
            $subscription->setCurrentPeriodEnd((new \DateTime())->modify('+1 month'));

            // Lier le Tariff si présent dans les métadonnées (checkout self-service)
            $tariffId = $session->metadata->tariff_id ?? null;
            if ($tariffId) {
                $tariff = $this->entityManager->getRepository(Tariff::class)->find((int) $tariffId);
                if ($tariff) {
                    $subscription->setTariff($tariff);
                    $subscription->setAmount($session->metadata->interval === 'yearly'
                        ? ($tariff->getPrixAnnuel() ?? '0.00')
                        : ($tariff->getPrixMensuel() ?? '0.00')
                    );
                    $subscription->setIntervalUnit($session->metadata->interval === 'yearly' ? 'year' : 'month');
                }
            }

            $this->entityManager->persist($subscription);

            // Lier l'abonnement à la facture si on a l'ID
            if ($invoiceId) {
                $invoice = $this->entityManager->getRepository(Invoice::class)->find($invoiceId);
                if ($invoice) {
                    $invoice->setSubscription($subscription);
                    $this->logger->info('Abonnement lié à la facture', ['invoice_id' => $invoiceId]);
                }
            }

            $this->entityManager->flush();
            $this->logger->info('Nouvel abonnement créé localement', ['stripe_id' => $stripeSubscriptionId]);
            error_log('DEBUG: New subscription persisted local ID ' . $subscription->getId());

            // Notification Admin
            try {
                $this->emailService->sendSubscriptionNotificationAdmin('création', $subscription);
            } catch (\Exception $e) {
                $this->logger->error('Erreur notification admin création sub: ' . $e->getMessage());
            }

            // Récupérer la facture Stripe déjà payée (invoice.paid arrive AVANT checkout.session.completed)
            // et créer la facture locale + envoyer le mail si elle n'a pas encore été traitée
            try {
                $stripeInvoices = $this->getStripeClient()->invoices->all([
                    'subscription' => $stripeSubscriptionId,
                    'limit'        => 1,
                ]);
                if (!empty($stripeInvoices->data)) {
                    $stripeInvoice = $stripeInvoices->data[0];
                    if ($stripeInvoice->status === 'paid') {
                        $existingLocalInvoice = $this->entityManager->getRepository(Invoice::class)->findOneBy(['stripeInvoiceId' => $stripeInvoice->id]);
                        if (!$existingLocalInvoice) {
                            $this->logger->info('Facture Stripe déjà payée — création locale rétroactive', ['stripe_invoice_id' => $stripeInvoice->id]);
                            $this->handleInvoicePaymentSucceeded($stripeInvoice);
                        } else {
                            $this->logger->info('Facture locale déjà existante pour stripe invoice', ['stripe_invoice_id' => $stripeInvoice->id]);
                        }
                    }
                }
            } catch (\Exception $e) {
                $this->logger->error('Erreur récupération facture Stripe rétroactive: ' . $e->getMessage());
            }
        }

        // 3. Synchroniser les détails
        $this->syncSubscriptionStatus($subscription);

        // 4. Notifier Aqualize si c'est un abonnement Aqualize (self-service)
        $isAqualize = ($session->metadata->aqualize ?? null) === 'true';
        if ($isAqualize && $client->getEmail()) {
            $this->aqualizeNotifier->notifyPlanUpdate(
                $client->getEmail(),
                'PREMIUM',
                (string) $stripeCustomerId
            );
        }
    }
    /**
     * Récupère les items d'un abonnement Stripe
     */
    public function getSubscriptionItems(string $subscriptionId): array
    {
        try {
            $items = $this->getStripeClient()->subscriptionItems->all([
                'subscription' => $subscriptionId,
            ]);
            return $items->data;
        } catch (\Exception $e) {
            $this->logger->error('Erreur récupération items abonnement Stripe: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Met à jour le prix ou la quantité d'un item d'abonnement
     */
    public function updateSubscriptionItem(string $itemId, array $params): void
    {
        try {
            $this->getStripeClient()->subscriptionItems->update($itemId, $params);
        } catch (\Exception $e) {
            $this->logger->error('Erreur mise à jour item abonnement Stripe: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Gère le webhook invoice.payment_succeeded pour le renouvellement d'abonnement
     */
    /**
     * @param \Stripe\Invoice|object $stripeInvoice
     */
    public function handleInvoicePaymentSucceeded(object $stripeInvoice): void
    {
        $this->logger->info("DEBUG: handleInvoicePaymentSucceeded ENTERED for Invoice ID: " . ($stripeInvoice->id ?? 'unknown'));
        $subscriptionId = $stripeInvoice->subscription ?? null;

        // Fallback 1: Check in lines
        if (!$subscriptionId && isset($stripeInvoice->lines->data[0]->subscription)) {
            $subscriptionId = $stripeInvoice->lines->data[0]->subscription;
        }

        // Fallback 2: Check in parent (new structure?)
        if (!$subscriptionId && isset($stripeInvoice->parent->subscription_details->subscription)) {
            $subscriptionId = $stripeInvoice->parent->subscription_details->subscription;
        }

        // Fallback 3: Check in lines parent
        if (!$subscriptionId && isset($stripeInvoice->lines->data[0]->parent->subscription_item_details->subscription)) {
            $subscriptionId = $stripeInvoice->lines->data[0]->parent->subscription_item_details->subscription;
        }


        $billingReason = $stripeInvoice->billing_reason ?? 'unknown';
        $amount = $stripeInvoice->amount_paid ?? 0;

        $this->logger->info("Webhook invoice.payment_succeeded. ID: {$stripeInvoice->id}, Sub: " . ($subscriptionId ?? 'NULL') . ", Reason: $billingReason, Amount: $amount");
        $this->logger->info("Invoice Dump: " . json_encode($stripeInvoice->toArray()));

        // On ne traite que les factures liées à un abonnement
        if (!$subscriptionId) {
            $this->logger->info("Ignored invoice {$stripeInvoice->id}: No subscription ID found (checked top-level and lines).");
            return;
        }

        // On vérifie le billing_reason
        $allowedReasons = ['subscription_cycle', 'subscription_create', 'subscription_update', 'upcoming_invoice_now', 'manual'];
        if (!in_array($billingReason, $allowedReasons) && strpos($billingReason, 'subscription') === false) {
            $this->logger->info("Ignored invoice {$stripeInvoice->id}: Reason '$billingReason' not supported.");
            return;
        }

        $subscription = $this->subscriptionRepository->findOneBy(['stripeSubscriptionId' => $subscriptionId]);
        $invoiceId = $stripeInvoice->metadata->invoice_id ?? null;
        $clientId = $stripeInvoice->metadata->client_id ?? null;

        if (!$subscription) {
            if ($clientId) {
                $client = $this->entityManager->getRepository(Client::class)->find($clientId);
                if ($client) {
                    $subscription = new Subscription();
                    $subscription->setClient($client);
                    $subscription->setStripeSubscriptionId($subscriptionId);
                    $subscription->setStatus('active');
                    $subscription->setAmount('0.00'); // Default
                    $subscription->setIntervalUnit('month'); // Default
                    $subscription->setCurrentPeriodStart(new \DateTime());
                    $subscription->setCurrentPeriodEnd((new \DateTime())->modify('+1 month'));
                    $this->entityManager->persist($subscription);

                    // On force une synchro pour avoir les vraies dates et montants
                    $this->syncSubscriptionStatus($subscription);
                    $this->entityManager->flush();
                }
            }
        }

        if (!$subscription) {
            $this->logger->warning('Subscription not found for webhook invoice', ['stripe_sub_id' => $subscriptionId]);
            return;
        }

        if ($invoiceId && $subscription) {
            $localInvoice = $this->entityManager->getRepository(Invoice::class)->find($invoiceId);
            if ($localInvoice && !$localInvoice->getSubscription()) {
                $localInvoice->setSubscription($subscription);
            }
        }

        // Si c'est subscription_create, on a peut-être déjà créé la facture via le checkout flow.
        // On vérifie si une facture existe déjà pour cette période ?
        // Simplification : On traite 'subscription_cycle' prioritairement pour le renouvellement.
        if ($billingReason === 'subscription_cycle') {
            $this->logger->info('Processing subscription renewal invoice', ['stripe_invoice_id' => $stripeInvoice->id]);

            // VERIFICATION IDEMPOTENCE
            $existingInvoice = $this->entityManager->getRepository(Invoice::class)->findOneBy(['stripeInvoiceId' => $stripeInvoice->id]);
            if ($existingInvoice) {
                $this->logger->info("Invoice {$stripeInvoice->id} already processed. Skipping.");
                return;
            }

            // Créer une nouvelle facture locale
            $invoice = new Invoice();
            $invoice->setClient($subscription->getClient());
            $invoice->setSubscription($subscription);
            $invoice->setStripeInvoiceId($stripeInvoice->id);

            // Période de SERVICE, lue sur la ligne et non sur la facture.
            //
            // Sur une facture d'abonnement, invoice.period_start / period_end désignent la
            // période ÉCOULÉE : la documentation Stripe précise que ces champs « regardent
            // une période en arrière ». Les utiliser produisait une facture annonçant
            // « du 06/07 au 06/08 » là où Stripe facturait en réalité le 06/08 au 06/09 —
            // un décalage d'un mois entier sur le document remis au client.
            //
            // La période réellement facturée est portée par la ligne. Repli sur les champs
            // de la facture si elle n'est pas exploitable, pour ne jamais rester sans date.
            $lignePeriode = $stripeInvoice->lines->data[0]->period ?? null;

            $periodStart = (new \DateTime())->setTimestamp(
                $lignePeriode->start ?? $stripeInvoice->period_start
            );
            $periodEnd = (new \DateTime())->setTimestamp(
                $lignePeriode->end ?? $stripeInvoice->period_end
            );

            // Mise à jour immédiate des dates pour assurer la cohérence
            $subscription->setCurrentPeriodStart($periodStart);
            $subscription->setCurrentPeriodEnd($periodEnd);
            $this->entityManager->flush();

            $this->logger->info("Syncing dates for sub {$subscription->getId()} from invoice: start={$periodStart->format('Y-m-d')}, end={$periodEnd->format('Y-m-d')}");

            $invoice->setCompanyId($this->resoudreCompanyId($subscription->getClient()));

            $invoice->setStatutEnum(InvoiceStatus::DRAFT);

            // On utilise la date de création de Stripe pour la cohérence (surtout pour les Test Clocks)
            $stripeInvoiceDate = (new \DateTime())->setTimestamp($stripeInvoice->created);
            $invoice->setDateCreation($stripeInvoiceDate);
            $invoice->setDateEcheance((clone $stripeInvoiceDate)->modify('+30 days'));
            $invoice->setNotes('Renouvellement automatique abonnement : ' . $subscription->getLabel());
            $invoice->setConditionsPaiement('Paiement automatique Stripe');

            // Créer la ligne de facture
            $line = new InvoiceLine();

            $periodStr = sprintf(" (Période du %s au %s)", $periodStart->format('d/m/Y'), $periodEnd->format('d/m/Y'));

            $line->setDescription($subscription->getLabel() . ' - Renouvellement' . $periodStr);
            $line->setQuantity(1);
            $line->setUnitPrice($subscription->getAmount()); // Montant en euros

            // Recalculer le total
            $line->recalculateTotalHt();

            // Appliquer la TVA - On suit la logique de Stripe
            // Si Stripe n'a pas appliqué de taxes, on met 0 à la TVA locale pour que les montants correspondent
            $stripeTax = $stripeInvoice->tax ?? 0;
            if (empty($stripeTax) && empty($stripeInvoice->total_tax_amounts)) {
                $line->setTvaRate('0.00');
            } else {
                // Si Stripe a appliqué des taxes, on devrait idéalement récupérer le taux.
                // Pour l'instant on garde le fallback 20% si un tariff est lié, ou 20% par défaut
                $line->setTvaRate('20.00');
            }

            $invoice->addLine($line);
            $this->appliquerCreditStripe($invoice, $line, $stripeInvoice);
            $invoice->recalculateTotalsFromLines();

            $this->entityManager->persist($invoice);
            $this->entityManager->flush();

            // Emettre et Payer la facture
            try {
                // FORCE BYPASS SECURITY car on est en Webhook (pas d'utilisateur connecté)
                $this->invoiceService->issue($invoice, true);

                // Marquer payée par paiement externe (Stripe)
                $amountPaid = (float) ($stripeInvoice->amount_paid / 100);
                $this->invoiceService->markPaidByExternalPayment($invoice, $amountPaid, false, $stripeInvoiceDate);

                // Mettre à jour les dates de l'abonnement depuis l'objet Stripe Subscription (plus fiable)
                $this->syncSubscriptionStatus($subscription);

                // Logging pour débug
                $this->logger->info("Next deadline set to: " . ($subscription->getCurrentPeriodEnd() ? $subscription->getCurrentPeriodEnd()->format('Y-m-d') : 'NULL'));

                // Envoyer la facture par email (FORCE BYPASS SECURITY)
                // On l'envoie APRES le paiement pour que le client reçoive la version "PAYÉE"
                try {
                    // On utilise directement EmailService pour être sûr de l'envoi
                    $this->emailService->sendInvoice($invoice);

                    // On marque comme envoyé dans l'entité
                    $invoice->setStatutEnum(InvoiceStatus::SENT);
                    $invoice->setDateEnvoi(new \DateTime());
                    $invoice->incrementSentCount();
                    $this->entityManager->flush();
                } catch (\Exception $e) {
                    $this->logger->error('Erreur envoi email invoice renewal: ' . $e->getMessage());
                }

                // Mettre à jour les dates de l'abonnement
                $subscription->setCurrentPeriodStart((new \DateTime())->setTimestamp($stripeInvoice->period_start));
                $subscription->setCurrentPeriodEnd((new \DateTime())->setTimestamp($stripeInvoice->period_end));
                $this->entityManager->flush();

                $this->logger->info('Renewal invoice created, paid and sent', ['invoice_id' => $invoice->getId()]);
            } catch (\Exception $e) {
                $this->logger->error('Error processing renewal invoice: ' . $e->getMessage());
            }

        } elseif (in_array($billingReason, ['subscription_create', 'subscription_update'], true)) {
            $this->logger->info('Processing first-payment invoice', ['stripe_invoice_id' => $stripeInvoice->id]);

            // Idempotence
            $existingInvoice = $this->entityManager->getRepository(Invoice::class)->findOneBy(['stripeInvoiceId' => $stripeInvoice->id]);
            if ($existingInvoice) {
                $this->logger->info("First-payment invoice {$stripeInvoice->id} already processed. Skipping.");
                return;
            }

            // Chercher une facture locale existante via metadata->invoice_id
            $invoice = null;
            if ($invoiceId) {
                $invoice = $this->entityManager->getRepository(Invoice::class)->find($invoiceId);
            }

            // Sinon créer une nouvelle facture (flux self-service Aqualize)
            if (!$invoice) {
                $invoice = new Invoice();
                $invoice->setClient($subscription->getClient());
                $invoice->setSubscription($subscription);

                // Période lue sur la ligne, comme au renouvellement : les champs de la
                // facture désignent la période écoulée sur les factures d'abonnement.
                $lignePeriode = $stripeInvoice->lines->data[0]->period ?? null;
                $debutTs = $lignePeriode->start ?? $stripeInvoice->period_start ?? null;
                $finTs   = $lignePeriode->end   ?? $stripeInvoice->period_end   ?? null;

                $periodStart = $debutTs !== null ? (new \DateTime())->setTimestamp($debutTs) : new \DateTime();
                $periodEnd   = $finTs   !== null ? (new \DateTime())->setTimestamp($finTs)   : (new \DateTime())->modify('+1 month');

                $invoice->setCompanyId($this->resoudreCompanyId($subscription->getClient()));
                $invoice->setStatutEnum(InvoiceStatus::DRAFT);

                $stripeInvoiceDate = isset($stripeInvoice->created) ? (new \DateTime())->setTimestamp($stripeInvoice->created) : new \DateTime();
                $invoice->setDateCreation($stripeInvoiceDate);
                $invoice->setDateEcheance((clone $stripeInvoiceDate)->modify('+30 days'));
                $invoice->setNotes('Abonnement ' . $subscription->getLabel() . ' — Paiement initial');
                $invoice->setConditionsPaiement('Paiement automatique Stripe');

                $line = new InvoiceLine();
                $periodStr = sprintf(' (Période du %s au %s)', $periodStart->format('d/m/Y'), $periodEnd->format('d/m/Y'));
                $line->setDescription($subscription->getLabel() . $periodStr);
                $line->setQuantity(1);
                $line->setUnitPrice($subscription->getAmount());
                $line->recalculateTotalHt();
                $line->setTvaRate('0.00');
                $invoice->addLine($line);
                $this->appliquerCreditStripe($invoice, $line, $stripeInvoice);
                $invoice->recalculateTotalsFromLines();
                $this->entityManager->persist($invoice);
                $this->entityManager->flush();
            }

            $invoice->setStripeInvoiceId($stripeInvoice->id);

            try {
                $this->invoiceService->issue($invoice, true);

                $amountPaid = (float) ($stripeInvoice->amount_paid / 100);
                $stripeInvoiceDate = isset($stripeInvoice->created) ? (new \DateTime())->setTimestamp($stripeInvoice->created) : new \DateTime();
                $this->invoiceService->markPaidByExternalPayment($invoice, $amountPaid, false, $stripeInvoiceDate);

                $this->syncSubscriptionStatus($subscription);

                try {
                    $this->emailService->sendInvoice($invoice);
                    $invoice->setStatutEnum(InvoiceStatus::SENT);
                    $invoice->setDateEnvoi(new \DateTime());
                    $invoice->incrementSentCount();
                    $this->entityManager->flush();
                } catch (\Exception $e) {
                    $this->logger->error('Erreur envoi email première facture: ' . $e->getMessage());
                }

                $this->logger->info('First-payment invoice issued, paid and sent', ['invoice_id' => $invoice->getId()]);
            } catch (\Exception $e) {
                $this->logger->error('Error processing first-payment invoice: ' . $e->getMessage());
            }
        }
    }

    /**
     * Synchronise un Tariff avec Stripe : crée le produit et les prix manquants.
     * Appelé au save du tariff depuis TariffController.
     */
    public function syncTariffWithStripe(\App\Entity\Tariff $tariff): void
    {
        if (!$this->isConfigured()) {
            return;
        }

        try {
            // 1. Créer le produit Stripe si absent
            if (!$tariff->getStripeProductId()) {
                $product = $this->getStripeClient()->products->create([
                    'name'        => $tariff->getNom(),
                    'description' => $tariff->getDescription() ?? $tariff->getNom(),
                    'metadata'    => ['delnyx_tariff_id' => (string) $tariff->getId()],
                ]);
                $tariff->setStripeProductId($product->id);
                $this->logger->info('Stripe product créé', ['product_id' => $product->id, 'tariff' => $tariff->getNom()]);
            }

            // 2. Créer le prix mensuel si absent et prixMensuel défini
            if (!$tariff->getStripePriceIdMonthly() && $tariff->getPrixMensuel()) {
                $price = $this->getStripeClient()->prices->create([
                    'product'    => $tariff->getStripeProductId(),
                    'unit_amount' => (int) round((float) $tariff->getPrixMensuel() * 100),
                    'currency'   => 'eur',
                    'recurring'  => ['interval' => 'month'],
                    'nickname'   => $tariff->getNom() . ' — Mensuel',
                ]);
                $tariff->setStripePriceIdMonthly($price->id);
                $this->logger->info('Stripe price mensuel créé', ['price_id' => $price->id]);
            }

            // 3. Créer le prix annuel si absent et prixAnnuel défini
            if (!$tariff->getStripePriceIdYearly() && $tariff->getPrixAnnuel()) {
                $price = $this->getStripeClient()->prices->create([
                    'product'    => $tariff->getStripeProductId(),
                    'unit_amount' => (int) round((float) $tariff->getPrixAnnuel() * 100),
                    'currency'   => 'eur',
                    'recurring'  => ['interval' => 'year'],
                    'nickname'   => $tariff->getNom() . ' — Annuel',
                ]);
                $tariff->setStripePriceIdYearly($price->id);
                $this->logger->info('Stripe price annuel créé', ['price_id' => $price->id]);
            }

        } catch (\Exception $e) {
            $this->logger->error('Erreur sync Tariff → Stripe: ' . $e->getMessage(), ['tariff' => $tariff->getNom()]);
            // On ne remonte pas l'exception pour ne pas bloquer la sauvegarde
        }
    }

    /**
     * Crée une Stripe Checkout Session (utilisé par le checkout Aqualize self-service)
     */
    public function findOrCreateStripeCustomer(
        ?string $email,
        ?string $name = null,
        ?string $existingCustomerId = null,
    ): ?string {
        if (!$email) {
            return null;
        }

        try {
            $stripe = $this->getStripeClient();

            // Si on a déjà un customer ID Stripe, on met à jour le nom si besoin
            if ($existingCustomerId) {
                $customer = $stripe->customers->retrieve($existingCustomerId);
                if (!$customer->isDeleted()) {
                    if ($name && empty($customer->name)) {
                        $stripe->customers->update($existingCustomerId, ['name' => $name]);
                    }
                    return $existingCustomerId;
                }
            }

            // Cherche par email
            $existing = $stripe->customers->search(['query' => 'email:"' . $email . '"', 'limit' => 1]);
            if (count($existing->data) > 0) {
                $customer = $existing->data[0];
                if ($name && empty($customer->name)) {
                    $stripe->customers->update($customer->id, ['name' => $name]);
                }
                return $customer->id;
            }

            // Crée un nouveau customer
            $params = ['email' => $email];
            if ($name) {
                $params['name'] = $name;
            }
            $customer = $stripe->customers->create($params);

            return $customer->id;
        } catch (\Exception $e) {
            $this->logger->warning('findOrCreateStripeCustomer failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Cherche, chez Stripe, un abonnement EN COURS à un produit donné pour une personne.
     *
     * ── Pourquoi cette méthode existe ────────────────────────────────────────────
     *
     * Le 01/12/2026, un abonné Aqualize a payé DEUX fois le même jour : deux fiches
     * client Stripe avec le même e-mail, deux abonnements actifs. Stripe ne sait pas ce
     * qu'est « être Premium » : chaque page de paiement crée son client et son abonnement
     * sans rien vérifier. Pire, en annulant le doublon, le webhook a envoyé « FREE » à
     * Aqualize — l'abonné payant a perdu son Premium et le compte a été relié à la fiche
     * annulée.
     *
     * ⚠️ `customers->all(['email' => …])` et PAS `customers->search()` : la recherche
     * Stripe a un index décalé d'environ une minute, or un double paiement se joue en
     * quelques secondes. La liste, elle, est à jour immédiatement.
     *
     * ⚠️ Le filtre se fait par e-mail ET par fiche connue : une même personne peut avoir
     * plusieurs fiches (c'est précisément le cas qu'on traque), et la fiche que connaît
     * Aqualize peut avoir un autre e-mail que celui saisi au paiement.
     *
     * @param string[] $statuts statuts Stripe considérés comme « en cours »
     */
    public function findActiveSubscriptionForProduct(
        string $productId,
        ?string $email,
        ?string $knownCustomerId = null,
        ?string $excludeSubscriptionId = null,
        array $statuts = ['active', 'trialing', 'past_due'],
    ): ?\Stripe\Subscription {
        $stripe = $this->getStripeClient();
        if (!$stripe || $productId === '' || (!$email && !$knownCustomerId)) {
            return null;
        }

        $customerIds = $knownCustomerId ? [$knownCustomerId] : [];
        if ($email) {
            foreach ($stripe->customers->all(['email' => $email, 'limit' => 20])->data as $customer) {
                $customerIds[] = $customer->id;
            }
        }

        foreach (array_unique($customerIds) as $customerId) {
            try {
                $subs = $stripe->subscriptions->all(['customer' => $customerId, 'status' => 'all', 'limit' => 20]);
            } catch (\Stripe\Exception\InvalidRequestException) {
                continue; // fiche supprimée chez Stripe
            }

            foreach ($subs->data as $sub) {
                if ($sub->id === $excludeSubscriptionId || !in_array($sub->status, $statuts, true)) {
                    continue;
                }
                foreach ($sub->items->data as $item) {
                    $product = $item->price->product ?? null;
                    $product = is_string($product) ? $product : ($product->id ?? null);
                    if ($product === $productId) {
                        return $sub;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Première fiche client Stripe portant cet e-mail, ou null. Liste, pas recherche :
     * voir findActiveSubscriptionForProduct().
     */
    public function findCustomerIdByEmail(string $email): ?string
    {
        $stripe = $this->getStripeClient();
        if (!$stripe) {
            return null;
        }

        return $stripe->customers->all(['email' => $email, 'limit' => 1])->data[0]->id ?? null;
    }

    /**
     * Crée une Stripe Billing Portal Session pour la gestion d'abonnement self-service.
     */
    public function createBillingPortalSession(string $stripeCustomerId, string $returnUrl): string
    {
        $session = $this->getStripeClient()->billingPortal->sessions->create([
            'customer'   => $stripeCustomerId,
            'return_url' => $returnUrl,
        ]);

        return $session->url;
    }

    public function createCheckoutSession(
        string $priceId,
        string $successUrl,
        string $cancelUrl,
        array $metadata = [],
        ?string $stripeCustomerId = null,
        ?string $customerEmail = null,
    ): \Stripe\Checkout\Session {
        $params = [
            'mode'       => 'subscription',
            'line_items' => [['price' => $priceId, 'quantity' => 1]],
            'success_url' => $successUrl,
            'cancel_url'  => $cancelUrl,
            'metadata'    => $metadata,
            'subscription_data' => ['metadata' => $metadata],
            // 31 min au lieu des 24 h par défaut : une page de paiement oubliée dans un
            // onglet ne doit pas pouvoir être payée le lendemain, par-dessus un abonnement
            // déjà pris ailleurs (double paiement du 01/12/2026). 30 min est le minimum
            // Stripe ; la minute de plus absorbe un décalage d'horloge.
            'expires_at' => time() + 31 * 60,
        ];

        if ($stripeCustomerId) {
            // Utilisateur existant — pré-remplit email + infos sauvegardées
            $params['customer'] = $stripeCustomerId;
        } elseif ($customerEmail) {
            // Nouvel utilisateur — pré-remplit uniquement l'email
            $params['customer_email'] = $customerEmail;
        }

        try {
            return $this->getStripeClient()->checkout->sessions->create($params);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            // ── Identifiant client périmé : on repart de l'e-mail ────────────────
            //
            // L'identifiant est stocké côté Aqualize et transmis dans l'URL de
            // checkout. Il peut ne plus correspondre à rien : client supprimé chez
            // Stripe, bascule entre clés de test et de production, changement de
            // compte. Rencontré le 02/10/2026 en développement.
            //
            // Sans ce repli, l'utilisateur reçoit une erreur 500 en cliquant sur
            // « Passer à Premium ». C'est une vente perdue, et perdue EN SILENCE :
            // il n'a aucune raison de signaler ce qu'il prend pour une panne
            // passagère, et rien côté serveur ne distingue ce cas d'un autre 500.
            if ($stripeCustomerId === null || !str_contains($e->getMessage(), 'No such customer')) {
                throw $e;
            }

            $this->logger->warning('Stripe : client inconnu, repli sur l\'e-mail pour le checkout', [
                'stripeCustomerId' => $stripeCustomerId,
                'email'            => $customerEmail,
            ]);

            unset($params['customer']);
            if ($customerEmail) {
                $params['customer_email'] = $customerEmail;
            }

            return $this->getStripeClient()->checkout->sessions->create($params);
        }
    }

    /**
     * Gère le webhook invoice.payment_failed
     */
    public function handleInvoicePaymentFailed(object $stripeInvoice): void
    {
        $this->logger->warning("Webhook invoice.payment_failed. ID: {$stripeInvoice->id}");

        $invoice = $this->entityManager->getRepository(Invoice::class)->findOneBy(['stripeInvoiceId' => $stripeInvoice->id]);

        if (!$invoice) {
            $this->logger->warning("Invoice local non trouvée pour {$stripeInvoice->id} - Impossible d'envoyer l'email d'échec.");
            return;
        }

        try {
            $actionUrl = $this->magicLinkService->generatePayLink($invoice);
            // Raison simplifiée
            $reason = "Le prélèvement automatique a échoué.";
            if (isset($stripeInvoice->next_payment_attempt)) {
                $next = (new \DateTime())->setTimestamp($stripeInvoice->next_payment_attempt);
                $reason .= " Une nouvelle tentative aura lieu le " . $next->format('d/m/Y');
            }

            $this->emailService->sendPaymentFailed($invoice, $reason, $actionUrl);
            $this->logger->info("Email d'échec envoyé pour la facture {$invoice->getId()}");
        } catch (\Exception $e) {
            $this->logger->error("Erreur envoi email échec: " . $e->getMessage());
        }
    }

    /**
     * Récompense concours "Bac du mois" d'Aqualize : crédite le compte Stripe du client
     * de la valeur d'1 mois. Stripe impute automatiquement ce crédit sur la prochaine facture.
     * Montant = prix mensuel, ou prix annuel / 12 pour un abonnement annuel.
     *
     * Échec métier (pas d'abo, montant invalide, Stripe non configuré) → array success=false.
     * Erreur API Stripe transitoire → exception propagée (le contrôleur renverra 500 pour retry).
     *
     * @return array{success:bool,reason?:string,amount?:int}
     */
    /**
     * Détermine le companyId d'une facture créée par un webhook.
     *
     * Le cloisonnement multi-tenant compare `invoice.companyId` à un UUID v5 dérivé de
     * l'e-mail de l'administrateur connecté. Un webhook n'ayant pas d'utilisateur, le code
     * se rabattait sur la chaîne '1' quand le client n'avait aucune facture antérieure.
     * Or '1' n'est jamais un UUID valide : ces factures devenaient invisibles à leur
     * propriétaire, qui se voyait répondre « Vous n'avez pas accès à cette facture » en
     * tentant d'émettre un avoir. Constaté sur la facture du gagnant du concours.
     *
     * On remonte donc au companyId d'une facture existante — celle du client si elle
     * existe, sinon la plus récente toutes factures confondues, qui porte forcément
     * l'UUID réel dans une installation mono-société. Le repli '1' n'est conservé que
     * pour une base entièrement vide, et il est journalisé.
     */
    private function resoudreCompanyId(?Client $client): string
    {
        $repo = $this->entityManager->getRepository(Invoice::class);

        if ($client !== null) {
            $derniere = $repo->findOneBy(['client' => $client], ['id' => 'DESC']);
            if ($derniere !== null && $derniere->getCompanyId() !== null && $derniere->getCompanyId() !== '1') {
                return $derniere->getCompanyId();
            }
        }

        // Aucune facture pour ce client (cas du tout premier abonnement) : on prend
        // l'UUID de la facture la plus récente, en écartant les '1' déjà écrits par
        // l'ancien comportement pour ne pas propager l'erreur.
        $reference = $repo->createQueryBuilder('i')
            ->where('i.companyId IS NOT NULL')
            ->andWhere("i.companyId != '1'")
            ->orderBy('i.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($reference !== null) {
            return $reference->getCompanyId();
        }

        $this->logger->warning(
            'Aucune facture de référence pour déterminer le companyId : repli sur "1", '
            . 'la facture sera inaccessible depuis l\'administration.'
        );

        return '1';
    }

    /**
     * Reporte sur la facture locale le crédit de solde client consommé par Stripe.
     *
     * Les lignes de facture reprennent le montant NOMINAL de l'abonnement, alors que
     * Stripe peut n'avoir rien encaissé si un crédit couvrait l'échéance — c'est le cas
     * du « 1 mois offert » du concours Bac du mois d'Aqualize, accordé via
     * grantOneMonthCredit() plus bas.
     *
     * Sans cette remise, la facture affiche le plein tarif pour un encaissement nul.
     * Deux conséquences, fâcheuses l'une comme l'autre en auto-entreprise où l'on déclare
     * les recettes ENCAISSÉES : un chiffre d'affaires surévalué, et une facture qui reste
     * éternellement impayée, puisque markPaidByExternalPayment() n'accorde le statut PAID
     * que si le versement couvre le solde dû — ce que 0 € ne fera jamais sur 4,99 €.
     *
     * @param InvoiceLine $ligneBase ligne d'abonnement, dont on reprend le taux de TVA
     * @param \Stripe\Invoice|object $stripeInvoice
     */
    private function appliquerCreditStripe(Invoice $invoice, InvoiceLine $ligneBase, object $stripeInvoice): void
    {
        // Les soldes sont NÉGATIFS quand du crédit est disponible ; leur différence donne
        // le montant réellement consommé sur cette facture, en centimes. Un crédit plus
        // gros que la facture n'est donc consommé qu'à hauteur du dû, le reste demeurant
        // au solde du client pour les échéances suivantes.
        $soldeAvant = (int) ($stripeInvoice->starting_balance ?? 0);
        $soldeApres = (int) ($stripeInvoice->ending_balance ?? 0);
        $creditCentimes = $soldeApres - $soldeAvant;

        if ($creditCentimes <= 0) {
            return;
        }

        $creditTtc = $creditCentimes / 100;

        // Le crédit Stripe porte sur le TTC, la ligne de facture se saisit en HT :
        // sans retirer la TVA, la remise serait trop forte.
        $tauxTva  = (float) $ligneBase->getTvaRate();
        $creditHt = $tauxTva > 0 ? $creditTtc / (1 + $tauxTva / 100) : $creditTtc;

        $remise = new InvoiceLine();
        $remise->setDescription('Remise — crédit client appliqué');
        $remise->setQuantity(1);
        $remise->setUnitPrice(number_format(-$creditHt, 2, '.', ''));
        $remise->setTvaRate($ligneBase->getTvaRate());
        $remise->recalculateTotalHt();
        $invoice->addLine($remise);

        $this->logger->info(
            'Crédit Stripe de {c} centimes reporté en remise sur la facture locale (stripe invoice {i})',
            ['c' => $creditCentimes, 'i' => $stripeInvoice->id ?? '?']
        );
    }

    public function grantOneMonthCredit(string $stripeCustomerId, string $month): array
    {
        $stripe = $this->getStripeClient();
        if ($stripe === null) {
            return ['success' => false, 'reason' => 'stripe_not_configured'];
        }

        $subs = $stripe->subscriptions->all([
            'customer' => $stripeCustomerId,
            'status'   => 'active',
            'limit'    => 1,
            'expand'   => ['data.items.data.price'],
        ]);
        $sub = $subs->data[0] ?? null;
        if ($sub === null) {
            return ['success' => false, 'reason' => 'no_active_subscription'];
        }

        $price = $sub->items->data[0]->price;
        $unit  = (int) $price->unit_amount; // centimes
        $monthly = (($price->recurring->interval ?? 'month') === 'year')
            ? intdiv($unit, 12)   // annuel → 1/12
            : $unit;              // mensuel

        if ($monthly <= 0) {
            return ['success' => false, 'reason' => 'invalid_amount'];
        }

        // Négatif = crédit. Idempotence par (customer, mois du concours) : pas de double crédit.
        $stripe->customers->createBalanceTransaction(
            $stripeCustomerId,
            [
                'amount'      => -$monthly,
                'currency'    => strtolower((string) $price->currency),
                'description' => 'Aqualize — Bac du mois : 1 mois offert (' . $month . ')',
            ],
            ['idempotency_key' => 'contest_reward_' . $stripeCustomerId . '_' . $month]
        );

        $this->logger->info("Aqualize contest reward: {$monthly} centimes crédités à {$stripeCustomerId}");

        return ['success' => true, 'amount' => $monthly];
    }
}
