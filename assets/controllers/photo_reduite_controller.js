import { Controller } from "@hotwired/stimulus"

/**
 * Réduit une photo DANS LE NAVIGATEUR avant l'envoi (12/12/2026).
 *
 * Une photo d'iPhone en pleine résolution pèse 20 Mo : nginx la refusait (413), et la
 * page se rechargeait sans message. La carte n'en garde que 400 px : on redimensionne
 * ici à COTE_MAX px de côté, en JPEG, et c'est ce fichier-là qui part.
 *
 * Si le navigateur ne sait pas faire (ancien appareil), le fichier d'origine part tel
 * quel : le serveur accepte jusqu'à 25 Mo et sait aussi le réduire.
 *
 * Usage : sur l'input file, data-controller="photo-reduite"
 *         data-action="change->photo-reduite#reduire"
 */
const COTE_MAX = 1600
const QUALITE = 0.88

export default class extends Controller {
    async reduire() {
        const input = this.element
        const fichier = input.files && input.files[0]
        if (!fichier || !fichier.type.startsWith('image/') || typeof DataTransfer === 'undefined') {
            return
        }

        const boutons = input.form ? input.form.querySelectorAll('button[type="submit"]') : []
        boutons.forEach((b) => { b.disabled = true })
        this.annoncer('Préparation de la photo…')

        try {
            const image = await this.charger(fichier)
            const echelle = Math.min(1, COTE_MAX / Math.max(image.naturalWidth, image.naturalHeight))
            const largeur = Math.round(image.naturalWidth * echelle)
            const hauteur = Math.round(image.naturalHeight * echelle)

            const canvas = document.createElement('canvas')
            canvas.width = largeur
            canvas.height = hauteur
            const ctx = canvas.getContext('2d')
            // Fond blanc sous la transparence d'un PNG, comme le fait le serveur
            ctx.fillStyle = '#ffffff'
            ctx.fillRect(0, 0, largeur, hauteur)
            ctx.drawImage(image, 0, 0, largeur, hauteur)
            URL.revokeObjectURL(image.src)

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITE))
            if (!blob || blob.size >= fichier.size) {
                this.annoncer('')
                return
            }

            const nom = fichier.name.replace(/\.[^.]+$/, '') + '.jpg'
            const transfert = new DataTransfer()
            transfert.items.add(new File([blob], nom, { type: 'image/jpeg' }))
            input.files = transfert.files
            this.annoncer('Photo prête (' + Math.round(blob.size / 1024) + ' Ko)')
        } catch (e) {
            // Le fichier d'origine reste sélectionné : le serveur s'en chargera.
            this.annoncer('')
        } finally {
            boutons.forEach((b) => { b.disabled = false })
        }
    }

    charger(fichier) {
        return new Promise((resolve, reject) => {
            const image = new Image()
            image.onload = () => resolve(image)
            image.onerror = reject
            image.src = URL.createObjectURL(fichier)
        })
    }

    annoncer(texte) {
        let zone = this.element.parentElement.querySelector('[data-photo-reduite-etat]')
        if (!zone) {
            zone = document.createElement('p')
            zone.setAttribute('data-photo-reduite-etat', '')
            zone.setAttribute('role', 'status')
            zone.className = 'text-white/70 text-sm mt-1'
            this.element.insertAdjacentElement('afterend', zone)
        }
        zone.textContent = texte
    }
}
