<?php

namespace App\Controller;

use App\Form\ContactType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;

final class ContactController extends AbstractController
{
    #[Route('/contact', name: 'app_contact')]
    public function index(Request $request, MailerInterface $mailer): Response
    {
        $form = $this->createForm(ContactType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            // Spam : on affiche le même succès, mais on n'envoie RIEN — ni la notification,
            // ni surtout la confirmation, qui partirait vers l'adresse du spammeur.
            $raison = $this->estUnSpam($form, $data);
            if ($raison !== null) {
                // Tracé : un faux positif doit pouvoir se lire dans les logs de Coolify.
                // ⚠️ error_log() et pas LoggerInterface : sans Monolog, le journal par défaut
                // de Symfony n'arrive PAS dans la sortie du conteneur (vérifié le 01/12/2026).
                error_log(sprintf('CONTACT: écarté comme spam (%s) — %s', $raison, $data['email'] ?? '?'));

                $this->addFlash('success', '✅ Votre message a bien été envoyé ! Vous recevrez une réponse sous 24h maximum.');

                return $this->redirectToRoute('app_contact');
            }

            try {
                // Email de notification pour vous
                $notificationEmail = (new Email())
                    ->from(new Address('contact@delnyx.fr', 'Site Delnyx'))
                    ->to('contact@delnyx.fr')
                    ->subject('Nouvelle demande de contact - ' . ($data['sujet'] ?: 'Sans sujet'))
                    ->html($this->renderView('emails/contact_notification.html.twig', [
                        'data' => $data,
                        'ip' => $request->getClientIp(),
                        'userAgent' => $request->headers->get('User-Agent'),
                    ]));

                // Email de confirmation pour le client
                $confirmationEmail = (new Email())
                    ->from(new Address('contact@delnyx.fr', 'Delnyx - Développeur Web'))
                    ->to($data['email'])
                    ->subject('Confirmation de réception - Votre demande chez Delnyx')
                    ->html($this->renderView('emails/contact_confirmation.html.twig', [
                        'data' => $data,
                    ]));

                // Envoi des emails
                $mailer->send($notificationEmail);
                $mailer->send($confirmationEmail);
                error_log('CONTACT: envoyé — ' . $data['email']);

                // Message de succès et redirection
                $this->addFlash('success', '✅ Votre message a bien été envoyé ! Vous recevrez une réponse sous 24h maximum.');

                return $this->redirectToRoute('app_contact');
            } catch (\Exception $e) {
                error_log('CONTACT: envoi en échec — ' . $e->getMessage());
                $this->addFlash('error', '❌ Une erreur est survenue lors de l\'envoi. Veuillez réessayer ou nous contacter directement.');
            }
        }

        // Formulaire refusé (le 422 qui forçait un second clic, 01/12/2026) : on trace
        // quels champs, sinon rien ne dit pourquoi.
        if ($form->isSubmitted() && !$form->isValid()) {
            $erreurs = [];
            foreach ($form->getErrors(true) as $erreur) {
                $origine = $erreur->getOrigin();
                $erreurs[] = ($origine ? $origine->getName() : 'formulaire') . ' : ' . $erreur->getMessage();
            }
            error_log('CONTACT: formulaire refusé — ' . implode(' | ', $erreurs));
        }

        return $this->render('contact/index.html.twig', [
            'contactForm' => $form,
        ]);
    }

    /**
     * Domaines de démarchage reçus en boucle (01/12/2026 : je-partage.online, avec un lien
     * personnalisé « …/delnyx »). À compléter quand un nouveau revient.
     */
    private const DOMAINES_SPAM = ['je-partage.'];

    /**
     * Quatre signes, aucun ne touche un vrai prospect :
     * - le champ piège invisible est rempli (nommé `zx_ref` et non `website` : la saisie
     *   automatique d'iOS remplit un champ « website » avec la fiche contact, caché ou non) ;
     * - le formulaire est envoyé moins de 4 s après son affichage ;
     * - le message pointe vers un domaine de démarchage connu ;
     * - le message contient un lien vers un AUTRE site qui porte « delnyx » dans son
     *   adresse : la page de démarchage générée à notre nom, quel que soit le domaine.
     *   Un prospect qui donne l'adresse de son propre site passe.
     */
    private function estUnSpam(FormInterface $form, array $data): ?string
    {
        if (trim((string) $form->get('zx_ref')->getData()) !== '') {
            return 'champ piège rempli';
        }

        $affiche = (int) $form->get('_submitted_at')->getData();
        if ($affiche > 0 && (time() - $affiche) < 4) {
            return sprintf('envoyé %d s après affichage', time() - $affiche);
        }

        $message = mb_strtolower((string) $data['message']);
        foreach (self::DOMAINES_SPAM as $domaine) {
            if (str_contains($message, $domaine)) {
                return 'domaine de démarchage ' . $domaine;
            }
        }

        preg_match_all('~(?:https?://|www\.)[^\s<>"]+~', $message, $liens);
        foreach ($liens[0] as $lien) {
            $hote = (string) parse_url(str_starts_with($lien, 'www.') ? 'http://' . $lien : $lien, PHP_URL_HOST);
            $chezNous = $hote === 'delnyx.fr' || str_ends_with($hote, '.delnyx.fr');
            if (!$chezNous && str_contains($lien, 'delnyx')) {
                return 'lien externe à notre nom ' . $hote;
            }
        }

        return null;
    }
}
