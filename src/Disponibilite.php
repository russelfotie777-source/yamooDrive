<?php

namespace Yamoo;

use DateTimeImmutable;

// Un véhicule est pris par les réservations en attente de paiement (non expirées),
// les demandes à confirmer, les réservations confirmées et les blocages de l'équipe.
// L'heure de tolérance au retour reste réservée au client.
final class Disponibilite
{
    // Heures que le calendrier propose au départ et au retour.
    public const PREMIERE_HEURE = '06:00';
    public const DERNIERE_HEURE = '22:00';

    /**
     * « fin » compte l'heure de tolérance. Une réservation donne aussi son code, son état et
     * son heure de retour prévue (« retour »), pour l'espace équipe.
     * @return list<array{debut: string, fin: string, type: string, code?: string, statut?: string, retour?: string}>
     */
    public static function occupations(string $vehicule, ?string $depuis = null, ?int $saufId = null): array
    {
        $tolerance = (int) config('regles.tolerance_retour_minutes');
        $maintenant = maintenant()->format('Y-m-d H:i');
        $depuis ??= $maintenant;
        // Une location dont le retour prévu vient de passer occupe encore le véhicule
        // jusqu'à la fin de son heure de tolérance.
        $retourDepuis = date_locale($depuis)->modify("-$tolerance minutes")->format('Y-m-d H:i');
        $q = Base::pdo()->prepare(
            "SELECT id, code, debut, fin, statut FROM reservations
             WHERE vehicule = :v AND fin >= :retour_depuis AND (:sauf IS NULL OR id != :sauf)
               AND (statut IN ('demande', 'confirmee') OR (statut = 'attente_paiement' AND expire_le > :maintenant))"
        );
        $q->execute(['v' => $vehicule, 'retour_depuis' => $retourDepuis, 'sauf' => $saufId, 'maintenant' => $maintenant]);
        $liste = [];
        foreach ($q as $r) {
            $liste[] = [
                'debut' => $r['debut'],
                'fin' => date_locale($r['fin'])->modify("+$tolerance minutes")->format('Y-m-d H:i'),
                'type' => 'reservation',
                'code' => $r['code'],
                'statut' => $r['statut'],
                'retour' => $r['fin'],
            ];
        }
        $q = Base::pdo()->prepare('SELECT debut, fin, motif FROM indisponibilites WHERE vehicule = ? AND fin >= ?');
        $q->execute([$vehicule, $depuis]);
        foreach ($q as $r) {
            $liste[] = ['debut' => $r['debut'], 'fin' => $r['fin'], 'type' => 'blocage'];
        }
        usort($liste, fn ($a, $b) => strcmp($a['debut'], $b['debut']));
        return $liste;
    }

    public static function estLibre(array $v, DateTimeImmutable $debut, DateTimeImmutable $fin, ?int $saufId = null): bool
    {
        return count(self::genantes($v, $debut, $fin, $saufId)) < $v['unites'];
    }

    // Occupations qui gênent une location du $debut au $fin. La location demandée garde
    // elle aussi son heure de tolérance : un départ prévu pendant cette heure gênerait son
    // retour, que ce départ ait été réservé avant elle ou après.
    private static function genantes(array $v, DateTimeImmutable $debut, DateTimeImmutable $fin, ?int $saufId = null): array
    {
        $d = $debut->format('Y-m-d H:i');
        $f = $fin->modify('+' . (int) config('regles.tolerance_retour_minutes') . ' minutes')->format('Y-m-d H:i');
        return array_filter(
            self::occupations($v['slug'], null, $saufId),
            fn ($o) => $o['debut'] < $f && $o['fin'] > $d
        );
    }

    // Fin de l'occupation qui gêne la période demandée : « réservé jusqu'au … ». Un départ
    // qui ne gêne que l'heure de tolérance du retour n'y compte pas : le véhicule n'est pas
    // pris pendant la location, il faut seulement le rendre plus tôt.
    public static function libreA(array $v, DateTimeImmutable $debut, DateTimeImmutable $fin): ?DateTimeImmutable
    {
        $f = $fin->format('Y-m-d H:i');
        $fins = array_map(
            fn ($o) => $o['fin'],
            array_filter(self::genantes($v, $debut, $fin), fn ($o) => $o['debut'] < $f)
        );
        return $fins ? date_locale(max($fins)) : null;
    }

    // La période est libre, mais un départ suit le retour de moins d'une heure de tolérance :
    // heure de retour la plus tardive qui laisse cette heure au client avant ce départ.
    public static function retourAuPlusTard(array $v, DateTimeImmutable $debut, DateTimeImmutable $fin): ?DateTimeImmutable
    {
        $f = $fin->format('Y-m-d H:i');
        $genantes = self::genantes($v, $debut, $fin);
        if (!$genantes || array_filter($genantes, fn ($o) => $o['debut'] < $f)) {
            return null;
        }
        $limite = date_locale(min(array_column($genantes, 'debut')))
            ->modify('-' . (int) config('regles.tolerance_retour_minutes') . ' minutes');
        return $limite > $debut ? $limite : null;
    }

    // Disponible maintenant ou prochaine date de retour, pour la liste sans dates.
    public static function etatActuel(array $v): ?DateTimeImmutable
    {
        $m = maintenant()->format('Y-m-d H:i');
        foreach (self::occupations($v['slug']) as $o) {
            if ($o['debut'] <= $m && $o['fin'] > $m) {
                return date_locale($o['fin']);
            }
        }
        return null;
    }

    /**
     * Jours (AAAA-MM-JJ) touchés par une occupation, pour le calendrier. Un jour où le
     * véhicule revient le matin reste ouvert à un départ l'après-midi, un jour où il repart
     * le soir reste ouvert à un retour le matin : « partiels » donne, pour chacun, l'heure
     * de départ la plus tôt et l'heure de retour la plus tardive (null : impossible), aux
     * demi-heures du calendrier. « pris » liste les jours où ni l'un ni l'autre n'est possible.
     * @return array{pris: list<string>, partiels: array<string, array{depart: ?string, retour: ?string}>}
     */
    public static function calendrier(array $v, int $horizon = 180): array
    {
        $tolerance = (int) config('regles.tolerance_retour_minutes');
        $limite = maintenant()->modify("+$horizon days")->format('Y-m-d');
        $parJour = [];
        foreach (self::occupations($v['slug']) as $o) {
            $j = date_locale(substr($o['debut'], 0, 10));
            $fin = date_locale($o['fin']);
            while ($j < $fin && $j->format('Y-m-d') <= $limite) {
                $parJour[$j->format('Y-m-d')][] = $o;
                $j = $j->modify('+1 day');
            }
        }
        ksort($parJour);
        $pris = [];
        $partiels = [];
        foreach ($parJour as $jour => $liste) {
            $minuit = "$jour 00:00";
            $lendemain = date_locale($jour)->modify('+1 day')->format('Y-m-d 00:00');
            // Partir pour plusieurs jours : le véhicule doit être libre jusqu'à minuit.
            $depart = null;
            if (!array_filter($liste, fn ($o) => $o['fin'] > $lendemain)) {
                $depart = self::dansLaJournee($jour, self::demiHeure(max(array_column($liste, 'fin')), false), true);
            }
            // Revenir d'une location commencée avant : libre depuis minuit, et l'heure de
            // tolérance doit tenir avant le prochain départ.
            $retour = null;
            if (!array_filter($liste, fn ($o) => $o['debut'] <= $minuit)) {
                $retour = self::dansLaJournee($jour, self::demiHeure(date_locale(min(array_column($liste, 'debut')))->modify("-$tolerance minutes")->format('Y-m-d H:i'), true), false);
            }
            if ($depart === null && $retour === null) {
                $pris[] = $jour;
            } elseif ($depart !== self::PREMIERE_HEURE || $retour !== self::DERNIERE_HEURE) {
                $partiels[$jour] = ['depart' => $depart, 'retour' => $retour];
            }
        }
        return ['pris' => $pris, 'partiels' => $partiels];
    }

    // Heure du calendrier pour ce moment du jour, null s'il tombe un autre jour ou hors des
    // heures proposées du mauvais côté. Un départ possible dès 1 h l'est dès la première
    // heure, mais pas un départ possible dès 23 h ; un retour, l'inverse.
    private static function dansLaJournee(string $jour, string $moment, bool $depart): ?string
    {
        $heure = substr($moment, 11);
        if (substr($moment, 0, 10) !== $jour) {
            return null;
        }
        if ($depart) {
            return $heure > self::DERNIERE_HEURE ? null : max($heure, self::PREMIERE_HEURE);
        }
        return $heure < self::PREMIERE_HEURE ? null : min($heure, self::DERNIERE_HEURE);
    }

    // « AAAA-MM-JJ HH:MM » arrondi à la demi-heure : vers le bas pour un retour, vers le haut
    // pour un départ, pour ne jamais proposer une heure qui gêne.
    private static function demiHeure(string $moment, bool $versLeBas): string
    {
        $d = date_locale($moment);
        $minutes = (int) $d->format('i');
        $arrondi = $versLeBas ? intdiv($minutes, 30) * 30 : (int) ceil($minutes / 30) * 30;
        return $d->setTime((int) $d->format('H'), 0)->modify("+$arrondi minutes")->format('Y-m-d H:i');
    }
}
