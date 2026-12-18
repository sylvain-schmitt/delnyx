<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Invoice;
use App\Service\StripeService;
use App\Service\PaymentService;
use App\Service\InvoiceService;
use Psr\Log\LoggerInterface;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\SubscriptionRepository;
use App\Repository\ClientRepository;
use App\Service\AqualizeNotifierService;
use App\Service\EmailService;
use App\Service\InvoiceNumberGenerator;
use App\Entity\InvoiceStatus;
use App\Entity\Payment;
use App\Entity\PaymentProvider;
use App\Entity\PaymentStatus;

#[Route('/webhook/stripe', name: 'webhook_stripe', methods: ['POST'])]
class WebhookController extends AbstractController
{
    public function __construct(
        private StripeService $stripeService,
        private PaymentService $paymentService,
        private InvoiceService $invoiceService,
        private LoggerInterface $logger,
        private EntityManagerInterface $entityManager,
        private SubscriptionRepository $subscriptionRepository,
        private ClientRepository $clientRepository,
        private InvoiceNumberGenerator $invoiceNumberGenerator,
        private AqualizeNotifierService $aqualizeNotifier,
        private EmailService $emailService,
        private string $aqualizeStripeProductId = '',
    ) {}

    public function __invoke(Request $request): Response
    {
        $payload = $request->getContent();
        $sigHeader = $request->headers->get('Stripe-Signature');
        $data = json_decode($payload, true);
        $this->logger->info('DEBUG WEBHOOK RAW: ' . ($data['type'] ?? 'unknown'));

        try {
            $event = Webhook::constructEvent(
                $payload,
                $sigHeader,
                $this->stripeService->getWebhookSecret() ?? ''
            );
        } catch (\UnexpectedValueException $e) {
            $this->logger->error('Webhook Error: Invalid payload');
            return new Response('Invalid payload', 400);
        } catch (SignatureVerificationException $e) {
            $this->logger->error('Webhook Error: Invalid signature');
            return new Response('Invalid signature', 400);
        }

        $this->logger->info('Stripe Webhook received: ' . $event->type);

        try {
            switch ($event->type) {
                case 'invoice.paid':
                    $this->stripeService->handleInvoicePaymentSucceeded($event->data->object);
                    break;
                case 'invoice.payment_failed':
                    $this->stripeService->handleInvoicePaymentFailed($event->data->object);
                    break;
                case 'checkout.session.completed':
                    $this->handleCheckoutSessionCompleted($event->data->object);
                    break;
                case 'customer.subscription.updated':
                case 'customer.subscription.deleted':
                    $this->handleSubscriptionUpdated($event->data->object);
                    break;
                case 'payment_intent.succeeded':
                    // On importe PaymentService si besoin ou on passe par StripeService
                    // Ici on utilise PaymentService via Injection si dispo,
                    // mais WebhookController n'a pas PaymentService injecté.
                    // Je vais l'ajouter au constructeur.
                    $this->paymentService->handlePaymentSuccess($event->data->object->id);
                    break;
                case 'payment_intent.payment_failed':
                    $this->paymentService->handlePaymentFailure(
                        $event->data->object->id,
                        $event->data->object->last_payment_error->message ?? 'Unknown error'
                    );
                    break;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Error processing webhook: ' . $e->getMessage(), [
                'type' => $event->type,
                'exception' => $e
            ]);
        }

        return new Response('Received', 200);
    }

    private function handleCheckoutSessionCompleted(object $session): void
    {
        $this->stripeService->createOrUpdateSubscriptionFromSession($session);

        $this->logger->info('Session handled (subscription/metadata updated)');

        $this->signalerDoublonAqualize($session);
    }

    /**
     * Prévient l'administrateur quand un paiement Aqualize crée un DEUXIÈME abonnement.
     *
     * Le contrôle à l'ouverture du paiement (AqualizeCheckoutController) ne voit pas deux
     * pages ouvertes en même temps, AVANT qu'aucune ne soit payée : les deux passent.
     * Ce cas ne se rattrape qu'après coup. On ne rembourse PAS automatiquement — rendre
     * de l'argent reste une décision humaine — mais on le dit tout de suite, au lieu de
     * le découvrir au relevé du client.
     */
    private function signalerDoublonAqualize(object $session): void
    {
        if (empty($this->aqualizeStripeProductId) || ($session->metadata->aqualize ?? null) !== 'true') {
            return;
        }

        $subId      = is_string($session->subscription ?? null) ? $session->subscription : null;
        $customerId = is_string($session->customer ?? null) ? $session->customer : null;
        $email      = $session->customer_details->email ?? null;

        try {
            $autre = $this->stripeService->findActiveSubscriptionForProduct(
                $this->aqualizeStripeProductId,
                $email,
                $customerId,
                $subId,
            );
        } catch (\Throwable $e) {
            $this->logger->error('Contrôle de doublon Aqualize impossible: ' . $e->getMessage());
            return;
        }

        if (!$autre) {
            return;
        }

        $this->logger->warning('DOUBLON Aqualize : deux abonnements actifs pour la même personne', [
            'email'   => $email,
            'nouveau' => $subId,
            'ancien'  => $autre->id,
        ]);

        $subscription = $subId ? $this->subscriptionRepository->findOneBy(['stripeSubscriptionId' => $subId]) : null;
        if (!$subscription) {
            return;
        }

        try {
            $this->emailService->sendSubscriptionNotificationAdmin(
                sprintf('DOUBLON — déjà abonné (%s) : annuler et rembourser le nouveau (%s)', $autre->id, $subId),
                $subscription,
            );
        } catch (\Exception $e) {
            $this->logger->error('Erreur email admin doublon: ' . $e->getMessage());
        }
    }

    private function handleInvoicePaymentSucceeded(object $stripeInvoice): void
    {
        $this->stripeService->handleInvoicePaymentSucceeded($stripeInvoice);
    }

    private function handleSubscriptionUpdated(object $stripeSubscription): void
    {
        $subscription = $this->subscriptionRepository->findOneBy(['stripeSubscriptionId' => $stripeSubscription->id]);

        // cancel_at_period_end OU cancel_at (date fixe) = résiliation programmée
        $cancelAtTimestamp  = $stripeSubscription->cancel_at ?? null;
        $cancelAtPeriodEnd  = (bool) ($stripeSubscription->cancel_at_period_end ?? false) || $cancelAtTimestamp !== null;

        // Motif de résiliation recueilli par le portail client.
        //
        // Le réglage « Motif de l'annulation » (dashboard.stripe.com/settings/billing/portal,
        // section Annulations) est ACTIF PAR DÉFAUT : l'abonné choisit un motif au clic sur
        // « Annuler », plus un champ libre sur « Autre motif ». Stripe le range dans
        // `cancellation_details`, que cette méthode recevait déjà sans le lire — la réponse
        // restait dans le tableau de bord Stripe, où personne n'allait la chercher.
        //
        // `reason` n'est pas transmis : il dit COMMENT la résiliation est arrivée
        // (cancellation_requested, payment_failed…), pas pourquoi l'abonné part.
        $details = $stripeSubscription->cancellation_details ?? null;
        $motifResiliation = array_filter([
            'feedback' => $details->feedback ?? null,
            'comment'  => $details->comment  ?? null,
        ], static fn($v) => $v !== null && $v !== '');

        // current_period_start/end sont dans items.data[0] sur les nouveaux webhooks Stripe
        $item = $stripeSubscription->items->data[0] ?? null;
        $periodStart = $stripeSubscription->current_period_start ?? ($item->current_period_start ?? null);
        $periodEnd   = $stripeSubscription->current_period_end   ?? ($item->current_period_end   ?? null);

        if ($subscription) {
            $subscription->setStatus($stripeSubscription->status);

            if ($periodStart) {
                $subscription->setCurrentPeriodStart((new \DateTime())->setTimestamp($periodStart));
            }
            if ($periodEnd) {
                $subscription->setCurrentPeriodEnd((new \DateTime())->setTimestamp($periodEnd));
            }
            $subscription->setCancelAtPeriodEnd($cancelAtPeriodEnd);

            $this->entityManager->flush();
            $this->logger->info('Abonnement mis à jour: ' . $subscription->getId() . ' statut: ' . $stripeSubscription->status . ' cancelAtPeriodEnd: ' . ($cancelAtPeriodEnd ? 'oui' : 'non'));

            // Email admin si résiliation programmée — avec le motif, qui est la seule
            // chose exploitable dans cette notification.
            if ($cancelAtPeriodEnd) {
                try {
                    $this->emailService->sendSubscriptionNotificationAdmin(
                        'résiliation programmée',
                        $subscription,
                        $motifResiliation,
                    );
                } catch (\Exception $e) {
                    $this->logger->error('Erreur email admin résiliation: ' . $e->getMessage());
                }
            }
        }

        // Notification Aqualize si c'est le produit Aqualize Premium
        if (empty($this->aqualizeStripeProductId)) {
            return;
        }

        $productId = $item->price->product ?? null;
        if ($productId !== $this->aqualizeStripeProductId) {
            return;
        }

        $email = $subscription?->getClient()?->getEmail();
        if (!$email) {
            $this->logger->warning('handleSubscriptionUpdated Aqualize: email introuvable', ['stripe_sub' => $stripeSubscription->id]);
            return;
        }

        $stripeCustomerId = is_string($stripeSubscription->customer)
            ? $stripeSubscription->customer
            : ($stripeSubscription->customer->id ?? '');

        // `past_due` GARDE le Premium (décision du 18/12/2026) : un prélèvement refusé pour
        // provision insuffisante coupait l'accès dès le premier échec, alors que Stripe
        // représente le paiement plusieurs fois les jours suivants. On ne bascule en FREE
        // qu'une fois les tentatives épuisées, quand Stripe passe l'abonnement en
        // `canceled` ou `unpaid`.
        // ⚠️ Cela suppose que le réglage Stripe « après la dernière tentative » soit
        //    « annuler » ou « marquer comme impayé », et NON « laisser en retard de paiement » :
        //    sinon l'abonnement resterait `past_due` à jamais, et le Premium avec.
        $statutsPremium = ['active', 'trialing', 'past_due'];
        $plan = in_array($stripeSubscription->status, $statutsPremium, true) ? 'PREMIUM' : 'FREE';

        // ── Un AUTRE abonnement Aqualize tient le compte ? Alors celui-ci se tait ─────
        //
        // Le 01/12/2026, l'annulation d'un abonnement EN DOUBLE a envoyé « FREE » à
        // Aqualize : l'abonné, qui payait toujours l'autre, a perdu son Premium, et son
        // compte a été relié à la fiche Stripe annulée. Aqualize ne connaît qu'un plan
        // par e-mail : un abonnement qui s'arrête (ou va s'arrêter) ne doit rien dire
        // tant qu'un autre court encore. Mêmes statuts que
        // dans le calcul de `$plan` juste au-dessus (`$statutsPremium`).
        if ($plan === 'FREE' || $cancelAtPeriodEnd) {
            try {
                $autre = $this->stripeService->findActiveSubscriptionForProduct(
                    $this->aqualizeStripeProductId,
                    $email,
                    $stripeCustomerId ?: null,
                    $stripeSubscription->id,
                    $statutsPremium,
                );
            } catch (\Throwable $e) {
                // Dans le doute, on notifie comme avant : un Premium retiré à tort se
                // voit et se répare, un Premium laissé à un ex-abonné ne se voit jamais.
                $this->logger->error('Vérification d\'un autre abonnement Aqualize impossible: ' . $e->getMessage());
                $autre = null;
            }

            if ($autre) {
                $this->logger->warning('Aqualize NON notifié : un autre abonnement actif tient le compte', [
                    'email'       => $email,
                    'sub_arrete'  => $stripeSubscription->id,
                    'sub_en_cours' => $autre->id,
                ]);
                return;
            }
        }

        // Date de fin : cancel_at (date fixe) ou current_period_end (cancel_at_period_end)
        $cancelAt = null;
        if ($cancelAtPeriodEnd) {
            $endTs = $cancelAtTimestamp ?? $periodEnd;
            if ($endTs) {
                $cancelAt = (new \DateTime())->setTimestamp($endTs);
            }
        }

        $this->aqualizeNotifier->notifyPlanUpdate($email, $plan, $stripeCustomerId, $cancelAt, $motifResiliation);
        $this->logger->info('Aqualize notifié via subscription update', [
            'email'    => $email,
            'plan'     => $plan,
            'cancelAt' => $cancelAt?->format('Y-m-d'),
            'motif'    => $motifResiliation['feedback'] ?? null,
        ]);
    }
}
