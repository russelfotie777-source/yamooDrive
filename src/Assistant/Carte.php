<?php

namespace Yamoo\Assistant;

use Yamoo\Demande;
use Yamoo\Devis;
use Yamoo\Disponibilite;
use Yamoo\Flotte;

// Petite fiche de véhicule affichée dans la conversation.
final class Carte
{
    public static function depuis(array $v, ?string $formule = null, ?Demande $d = null): array
    {
        $formule = Flotte::formuleParDefaut($v, $formule);
        $prix = $v['tarifs'][$formule];
        $carte = [
            'slug' => $v['slug'],
            'nom' => $v['court'],
            'detail' => $v['type'] . ' · ' . $v['places_texte'],
            'prix' => fcfa($prix),
            'prix_brut' => $prix,
            'unite' => t('par jour') . ', ' . ($formule === 'sans' ? t('sans chauffeur') : t('avec chauffeur')),
            'disponible' => true,
            'etat' => null,
            'lien' => url('/vehicules/' . $v['slug'], ['formule' => $formule]),
            'image' => asset('img/flotte/' . $v['slug'] . '-480.webp'),
        ];
        if ($d && $d->aDesDates() && $d->fin > $d->debut) {
            $copie = clone $d;
            $copie->vehicule = $v;
            $copie->formule = $formule;
            $devis = Devis::calcule($copie);
            $carte['prix'] = fcfa($devis['total']);
            $carte['unite'] = t('pour {duree}', ['duree' => nb_jours($devis['jours'])]);
            $carte['disponible'] = Disponibilite::estLibre($v, $d->debut, $d->fin);
            if (!$carte['disponible']) {
                $carte['etat'] = self::etat($v, $d);
            }
            $carte['lien'] = url('/vehicules/' . $v['slug'], $copie->versParams());
        }
        return $carte;
    }

    // Mention courte d'un véhicule pris, sur les cartes du catalogue et de l'assistant.
    public static function etat(array $v, Demande $d): string
    {
        if ($libre = Disponibilite::libreA($v, $d->debut, $d->fin)) {
            return t('Réservé jusqu’au {date}, {heure}', ['date' => date_texte($libre, 'dMMM'), 'heure' => heure($libre)]);
        }
        if ($retour = Disponibilite::retourAuPlusTard($v, $d->debut, $d->fin)) {
            return t('Retour au plus tard le {date}, {heure}', ['date' => date_texte($retour, 'dMMM'), 'heure' => heure($retour)]);
        }
        return t('Réservé à ces dates');
    }
}
