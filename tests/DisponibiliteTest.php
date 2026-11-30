<?php

namespace Yamoo\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yamoo\Base;
use Yamoo\Disponibilite;
use Yamoo\Flotte;

// Base jetable créée par tests/bootstrap.php (BASE_SQLITE), vidée avant chaque test.
#[RequiresPhpExtension('pdo_sqlite')]
final class DisponibiliteTest extends TestCase
{
    private array $v;
    private DateTimeImmutable $lundi;

    protected function setUp(): void
    {
        Base::pdo()->exec('DELETE FROM journal; DELETE FROM reservations; DELETE FROM indisponibilites;');
        $this->v = Flotte::trouve('jetour-t2');
        $this->lundi = maintenant()->modify('next monday')->modify('+7 days')->setTime(9, 0);
    }

    public function testLibreSansReservation(): void
    {
        $this->assertTrue($this->libre('+0 hours', '+2 days'));
        $this->assertSame([], Disponibilite::occupations('jetour-t2'));
    }

    public function testReservationConfirmeeOccupeLeVehicule(): void
    {
        $this->reserve('+0 hours', '+2 days', 'confirmee');

        $this->assertFalse($this->libre('+1 day', '+3 days'));
        $this->assertFalse($this->libre('-1 day', '+1 hour'));
        $this->assertTrue($this->libre('+3 days', '+4 days'));
    }

    public function testLHeureDeToleranceResteAuClient(): void
    {
        $this->reserve('+0 hours', '+2 days', 'confirmee');
        $tolerance = config('regles.tolerance_retour_minutes');

        $this->assertFalse($this->libre('+2 days', '+3 days'));
        $this->assertFalse($this->libre('+2 days +' . ($tolerance - 1) . ' minutes', '+3 days'));
        $this->assertTrue($this->libre("+2 days +$tolerance minutes", '+3 days'));
    }

    // Mardi 9 h, un client part. Une location qui rendrait le véhicule mardi à 9 h prendrait
    // son heure de tolérance sur ce départ : refusée, comme si elle avait été réservée en premier.
    public function testLHeureDeToleranceVautQuelQueSoitLOrdreDesReservations(): void
    {
        $tolerance = config('regles.tolerance_retour_minutes');
        $this->reserve('+1 day', '+2 days', 'confirmee');

        $this->assertFalse($this->libre('+0 hours', '+1 day'));
        $this->assertFalse($this->libre('+0 hours', '+1 day -' . ($tolerance - 1) . ' minutes'));
        $this->assertTrue($this->libre('+0 hours', "+1 day -$tolerance minutes"));

        Base::pdo()->exec('DELETE FROM reservations');
        $this->reserve('+0 hours', '+1 day', 'confirmee');
        $this->assertFalse($this->libre('+1 day', '+2 days'));
    }

    public function testRetourAuPlusTardAvantUnDepartQuiSuit(): void
    {
        $tolerance = config('regles.tolerance_retour_minutes');
        $this->reserve('+1 day', '+2 days', 'confirmee');

        $retour = Disponibilite::retourAuPlusTard($this->v, $this->lundi, $this->lundi->modify('+1 day'));

        $this->assertSame($this->a("+1 day -$tolerance minutes"), $retour?->format('Y-m-d H:i'));
        // Le véhicule n'est pas pris pendant la location : rien à dire de « réservé jusqu'au ».
        $this->assertNull(Disponibilite::libreA($this->v, $this->lundi, $this->lundi->modify('+1 day')));
        $this->assertTrue(Disponibilite::estLibre($this->v, $this->lundi, $retour));
    }

    public function testPasDeRetourAuPlusTardQuandLaLocationChevaucheUnDepart(): void
    {
        $this->reserve('+1 day', '+2 days', 'confirmee');

        $this->assertNull(Disponibilite::retourAuPlusTard($this->v, $this->lundi, $this->lundi->modify('+1 day +1 hour')));
        $this->assertNotNull(Disponibilite::libreA($this->v, $this->lundi, $this->lundi->modify('+1 day +1 hour')));
        $this->assertNull(Disponibilite::retourAuPlusTard($this->v, $this->lundi->modify('+3 days'), $this->lundi->modify('+4 days')));
    }

    // Un départ moins d'une heure après le départ demandé : aucun retour ne laisse l'heure de
    // tolérance avant lui, le véhicule est simplement pris.
    public function testPasDeRetourAvantLeDepartDemande(): void
    {
        $this->reserve('+30 minutes', '+1 day', 'confirmee');

        $this->assertNull(Disponibilite::retourAuPlusTard($this->v, $this->lundi, $this->lundi->modify('+20 minutes')));
    }

    public function testDemandeAConfirmerOccupeAussi(): void
    {
        $this->reserve('+0 hours', '+1 day', 'demande');

        $this->assertFalse($this->libre('+0 hours', '+1 day'));
    }

    public function testPaiementEnAttenteBloqueJusquaSonExpiration(): void
    {
        $this->reserve('+0 hours', '+1 day', 'attente_paiement', maintenant()->modify('+20 minutes'));
        $this->assertFalse($this->libre('+0 hours', '+1 day'));

        Base::pdo()->exec('DELETE FROM reservations');
        $this->reserve('+0 hours', '+1 day', 'attente_paiement', maintenant()->modify('-1 minute'));
        $this->assertTrue($this->libre('+0 hours', '+1 day'));
    }

    public function testReservationsTermineesOuAnnuleesNeComptentPas(): void
    {
        foreach (['annulee', 'terminee', 'expiree'] as $statut) {
            $this->reserve('+0 hours', '+1 day', $statut);
        }

        $this->assertTrue($this->libre('+0 hours', '+1 day'));
    }

    // Le blocage commence à la fin de l'heure de tolérance au plus tôt, comme un départ.
    public function testBlocageDeLEquipe(): void
    {
        Base::pdo()->prepare('INSERT INTO indisponibilites (vehicule, debut, fin, motif, cree_le) VALUES (?, ?, ?, ?, ?)')
            ->execute(['jetour-t2', $this->a('+1 day'), $this->a('+2 days'), 'Vidange', $this->a('-7 days')]);
        $tolerance = config('regles.tolerance_retour_minutes');

        $this->assertFalse($this->libre('+0 hours', '+1 day +1 hour'));
        $this->assertFalse($this->libre('+0 hours', '+1 day'));
        $this->assertTrue($this->libre('+0 hours', "+1 day -$tolerance minutes"));
        $this->assertSame('blocage', Disponibilite::occupations('jetour-t2')[0]['type']);
    }

    public function testAutreVehiculeNonConcerne(): void
    {
        $this->reserve('+0 hours', '+2 days', 'confirmee', null, 'jetour-x50');

        $this->assertTrue($this->libre('+0 hours', '+2 days'));
    }

    public function testUneReservationNeSeGenePasElleMeme(): void
    {
        $id = $this->reserve('+0 hours', '+2 days', 'confirmee');

        $this->assertTrue(Disponibilite::estLibre($this->v, $this->lundi, $this->lundi->modify('+2 days'), $id));
    }

    public function testLibreAPartirDeLaFinPlusLaTolerance(): void
    {
        $this->reserve('+0 hours', '+2 days', 'confirmee');
        $this->reserve('+3 days', '+5 days', 'confirmee');
        $tolerance = config('regles.tolerance_retour_minutes');

        $libre = Disponibilite::libreA($this->v, $this->lundi->modify('+1 day'), $this->lundi->modify('+4 days'));

        $this->assertSame($this->a("+5 days +$tolerance minutes"), $libre->format('Y-m-d H:i'));
        $this->assertNull(Disponibilite::libreA($this->v, $this->lundi->modify('+6 days'), $this->lundi->modify('+7 days')));
    }

    public function testEtatActuel(): void
    {
        $this->assertNull(Disponibilite::etatActuel($this->v));

        $fin = maintenant()->modify('+1 day')->setTime(18, 0);
        $this->insere(maintenant()->modify('-1 day')->format('Y-m-d H:i'), $fin->format('Y-m-d H:i'), 'confirmee');

        $tolerance = config('regles.tolerance_retour_minutes');
        $this->assertSame($fin->modify("+$tolerance minutes")->format('Y-m-d H:i'), Disponibilite::etatActuel($this->v)->format('Y-m-d H:i'));
    }

    // Retour prévu il y a une demi-heure : le client a encore son heure de tolérance, le
    // véhicule reste en location jusqu'à sa fin.
    public function testLocationQuiVientDeFinirGardeSonHeureDeTolerance(): void
    {
        $tolerance = config('regles.tolerance_retour_minutes');
        $fin = maintenant()->modify('-' . intdiv($tolerance, 2) . ' minutes');
        $this->insere(maintenant()->modify('-2 days')->format('Y-m-d H:i'), $fin->format('Y-m-d H:i'), 'confirmee');
        $rendu = $fin->modify("+$tolerance minutes");

        $this->assertSame($rendu->format('Y-m-d H:i'), Disponibilite::etatActuel($this->v)?->format('Y-m-d H:i'));
        $this->assertFalse(Disponibilite::estLibre($this->v, maintenant(), maintenant()->modify('+1 day')));
        $this->assertTrue(Disponibilite::estLibre($this->v, $rendu, $rendu->modify('+1 day')));
        // Aujourd'hui, aucun retour possible ; un départ seulement après l'heure de tolérance.
        $calendrier = Disponibilite::calendrier($this->v);
        $aujourdhui = maintenant()->format('Y-m-d');
        if (!in_array($aujourdhui, $calendrier['pris'], true)) {
            $this->assertNull($calendrier['partiels'][$aujourdhui]['retour']);
            $this->assertGreaterThanOrEqual($rendu->format('H:i'), $calendrier['partiels'][$aujourdhui]['depart']);
        }
    }

    public function testLocationDontLaToleranceEstPasseeNeComptePlus(): void
    {
        $tolerance = config('regles.tolerance_retour_minutes');
        $fin = maintenant()->modify('-' . ($tolerance + 1) . ' minutes');
        $this->insere(maintenant()->modify('-2 days')->format('Y-m-d H:i'), $fin->format('Y-m-d H:i'), 'confirmee');

        $this->assertNull(Disponibilite::etatActuel($this->v));
        $this->assertSame([], Disponibilite::occupations('jetour-t2'));
    }

    // Du lundi 9 h au mercredi 9 h : mardi est pris. Lundi, un autre client peut rendre le
    // véhicule jusqu'à 8 h, son heure de tolérance comprise ; mercredi, partir dès 10 h.
    public function testCalendrierDUneLocationDeLundiAMercredi(): void
    {
        $this->reserve('+0 hours', '+2 days', 'confirmee');

        $this->assertSame([
            'pris' => [$this->lundi->modify('+1 day')->format('Y-m-d')],
            'partiels' => [
                $this->lundi->format('Y-m-d') => ['depart' => null, 'retour' => '08:00'],
                $this->lundi->modify('+2 days')->format('Y-m-d') => ['depart' => '10:00', 'retour' => null],
            ],
        ], Disponibilite::calendrier($this->v));
    }

    // Rendu mardi à 10 h 15, le véhicule est gardé jusqu'à 11 h 15 : le calendrier propose
    // de partir dès 11 h 30, la demi-heure suivante. Le serveur accepte ce départ.
    public function testJourDeRetourOuvertAuDepartALaDemiHeureSuivante(): void
    {
        $this->reserve('-1 day', '+1 day +75 minutes', 'confirmee');
        $mardi = $this->lundi->modify('+1 day');

        $this->assertSame(['depart' => '11:30', 'retour' => null], Disponibilite::calendrier($this->v)['partiels'][$mardi->format('Y-m-d')]);
        $this->assertTrue(Disponibilite::estLibre($this->v, $mardi->setTime(11, 30), $mardi->modify('+2 days')));
    }

    // Départ jeudi à 17 h 45 : un retour jeudi est possible jusqu'à 16 h 30, la demi-heure
    // d'avant qui laisse l'heure de tolérance. Le serveur accepte ce retour.
    public function testJourDeDepartOuvertAuRetourALaDemiHeurePrecedente(): void
    {
        $this->reserve('+3 days +525 minutes', '+5 days', 'confirmee');
        $jeudi = $this->lundi->modify('+3 days');

        $this->assertSame(['depart' => null, 'retour' => '16:30'], Disponibilite::calendrier($this->v)['partiels'][$jeudi->format('Y-m-d')]);
        $this->assertTrue(Disponibilite::estLibre($this->v, $this->lundi->modify('+1 day'), $jeudi->setTime(16, 30)));
    }

    // Une course de 10 h à 14 h : retour possible jusqu'à 9 h, départ dès 15 h.
    public function testLocationDansLaJournee(): void
    {
        $this->reserve('+2 days +1 hour', '+2 days +5 hours', 'confirmee');

        $this->assertSame(
            ['pris' => [], 'partiels' => [$this->lundi->modify('+2 days')->format('Y-m-d') => ['depart' => '15:00', 'retour' => '09:00']]],
            Disponibilite::calendrier($this->v)
        );
    }

    // Rendu à 22 h 45, le véhicule n'est libre qu'après la dernière heure proposée : ce jour-là
    // est pris. Le lendemain, plus rien ne gêne un départ.
    public function testRetourApresLaDerniereHeureDuCalendrier(): void
    {
        $this->reserve('-1 day', '+1 day +825 minutes', 'confirmee');

        $calendrier = Disponibilite::calendrier($this->v);

        $this->assertSame([$this->lundi->format('Y-m-d'), $this->lundi->modify('+1 day')->format('Y-m-d')], $calendrier['pris']);
        $this->assertArrayNotHasKey($this->lundi->modify('+2 days')->format('Y-m-d'), $calendrier['partiels']);
    }

    // Une location de nuit, de 23 h à 4 h : la veille, retour possible jusqu'à 22 h mais pas
    // de départ pour plusieurs jours ; le lendemain, départ dès 6 h mais pas de retour.
    public function testLocationDeNuit(): void
    {
        $this->reserve('+2 days +14 hours', '+2 days +19 hours', 'confirmee');

        $this->assertSame([
            'pris' => [],
            'partiels' => [
                $this->lundi->modify('+2 days')->format('Y-m-d') => ['depart' => null, 'retour' => '22:00'],
                $this->lundi->modify('+3 days')->format('Y-m-d') => ['depart' => '06:00', 'retour' => null],
            ],
        ], Disponibilite::calendrier($this->v));
    }

    private function libre(string $debut, string $fin): bool
    {
        return Disponibilite::estLibre($this->v, $this->lundi->modify($debut), $this->lundi->modify($fin));
    }

    private function a(string $decalage): string
    {
        return $this->lundi->modify($decalage)->format('Y-m-d H:i');
    }

    private function reserve(string $debut, string $fin, string $statut, ?DateTimeImmutable $expire = null, string $vehicule = 'jetour-t2'): int
    {
        return $this->insere($this->a($debut), $this->a($fin), $statut, $expire, $vehicule);
    }

    private function insere(string $debut, string $fin, string $statut, ?DateTimeImmutable $expire = null, string $vehicule = 'jetour-t2'): int
    {
        static $n = 0;
        $n++;
        $pdo = Base::pdo();
        $pdo->prepare(
            "INSERT INTO reservations (code, jeton, vehicule, formule, lieu_depart, lieu_retour, debut, fin, jours, prix_jour,
                montant_location, total, client_nom, client_telephone, paiement_mode, statut, expire_le, cree_le, maj_le)
             VALUES (?, 'jeton', ?, 'sans', 'douala-agence', 'douala-agence', ?, ?, 1, 1, 1, 1, 'Client de test', '+237600000000', ?, ?, ?, ?, ?)"
        )->execute([
            sprintf('YD-TEST%02d', $n), $vehicule, $debut, $fin,
            $statut === 'attente_paiement' ? 'mobile' : 'remise', $statut, $expire?->format('Y-m-d H:i'),
            maintenant()->format('Y-m-d H:i:s'), maintenant()->format('Y-m-d H:i:s'),
        ]);
        return (int) $pdo->lastInsertId();
    }
}
