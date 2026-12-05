<?php

namespace Yamoo\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yamoo\Base;
use Yamoo\Demande;
use Yamoo\Devis;
use Yamoo\Reservations;

// L'espace équipe servi par le vrai serveur, avec le mot de passe de tests/bootstrap.php.
#[RequiresPhpExtension('pdo_sqlite')]
final class EspaceEquipeTest extends TestCase
{
    use AvecServeur;

    protected function setUp(): void
    {
        Base::pdo()->exec('DELETE FROM journal; DELETE FROM reservations; DELETE FROM indisponibilites; DELETE FROM essais_connexion;');
    }

    public function testConnexionOuvreLesPagesDeLEquipe(): void
    {
        $cookie = $this->connecteEquipe();

        [$code, $corps] = $this->demande('/equipe/flotte', null, $cookie);

        $this->assertSame(200, $code);
        $this->assertStringContainsString('<h1 class="outil-titre">Flotte</h1>', $corps);
    }

    public function testSansConnexionRetourALaPageDeConnexion(): void
    {
        [$code, , $entetes] = $this->demande('/equipe/flotte');

        $this->assertSame(303, $code);
        $this->assertContains('Location: /equipe', $entetes);
        $this->assertStringContainsString('Connexion de l’équipe', $this->demande('/equipe')[1]);
    }

    // Un retour prévu à 23 h 30 tombe le même jour, même si l'heure de tolérance déborde
    // sur le lendemain ; chaque réservation mène à sa page.
    public function testReservationsAVenirDeLaFlotte(): void
    {
        $debut = maintenant()->modify('+3 days')->setTime(9, 0);
        $confirmee = $this->reserve($debut, $debut->modify('+2 days')->setTime(23, 30), 'confirmee');
        $aConfirmer = $this->reserve($debut->modify('+5 days'), $debut->modify('+6 days'), 'demande');

        [, $corps] = $this->demande('/equipe/flotte', null, $this->connecteEquipe());

        $this->assertStringContainsString(
            '<a class="code" href="/equipe/reservations/' . $confirmee['code'] . '">' . $confirmee['code'] . '</a> · '
            . date_texte($debut, 'dMMM') . ' – ' . date_texte($debut->modify('+2 days'), 'dMMM') . '</span>',
            $corps
        );
        $this->assertStringContainsString(
            '>' . $aConfirmer['code'] . '</a> · ' . date_texte($debut->modify('+5 days'), 'dMMM') . ' – ' . date_texte($debut->modify('+6 days'), 'dMMM')
            . ' <span class="statut statut-demande">À confirmer</span>',
            $corps
        );
    }

    public function testAuDelaDeTroisReservationsLaFlotteDitCombienSuivent(): void
    {
        $debut = maintenant()->modify('+3 days')->setTime(9, 0);
        for ($i = 0; $i < 5; $i++) {
            $this->reserve($debut->modify('+' . (2 * $i) . ' days'), $debut->modify('+' . (2 * $i + 1) . ' days'), 'confirmee');
        }

        [, $corps] = $this->demande('/equipe/flotte', null, $this->connecteEquipe());

        $this->assertSame(3, substr_count($corps, 'href="/equipe/reservations/'));
        $this->assertStringContainsString('<span class="discret">et 2 autres</span>', $corps);
    }

    public function testBlocageDeDatesLibresConfirme(): void
    {
        $du = maintenant()->modify('+30 days');

        $page = $this->bloque($du, $du->modify('+1 day'));

        $this->assertStringContainsString('<p class="message message-succes" role="status">', $page);
        $this->assertStringContainsString('Jetour T2 bloqué du ' . date_texte($du, 'dMMM') . ' au ' . date_texte($du->modify('+1 day'), 'dMMM') . ' inclus.</p>', $page);
        $this->assertSame(1, $this->blocages());
    }

    // Une panne n'attend pas : le blocage est gardé, mais l'équipe doit prévenir les clients.
    public function testBlocageSurUneReservationPrevientLEquipe(): void
    {
        $debut = maintenant()->modify('+3 days')->setTime(9, 0);
        $r = $this->reserve($debut, $debut->modify('+2 days'), 'confirmee');
        $this->reserve($debut->modify('+10 days'), $debut->modify('+11 days'), 'confirmee');

        $page = $this->bloque($debut->modify('+1 day'), $debut->modify('+1 day'));

        $this->assertStringContainsString('<p class="message message-alerte" role="alert">', $page);
        $this->assertSame(1, preg_match('#<p class="message message-alerte".*?</p>#s', $page, $m));
        $this->assertStringContainsString('<a class="code" href="/equipe/reservations/' . $r['code'] . '">' . $r['code'] . '</a>', $m[0]);
        $this->assertStringContainsString('a déjà ce véhicule sur ces dates : prévenez le client', $m[0]);
        $this->assertSame(1, substr_count($m[0], '<a '));
        $this->assertStringNotContainsString('message-succes', $page);
        $this->assertSame(1, $this->blocages());
    }

    public static function blocagesRefuses(): array
    {
        return [
            'dates dans le désordre' => ['+5 days', '+3 days', 'Choisissez un véhicule et deux dates dans l’ordre.'],
            'dates passées' => ['-5 days', '-3 days', 'Ces dates sont passées. Choisissez des dates à venir.'],
        ];
    }

    #[DataProvider('blocagesRefuses')]
    public function testBlocageRefuseEnErreur(string $du, string $au, string $message): void
    {
        $page = $this->bloque(maintenant()->modify($du), maintenant()->modify($au));

        $this->assertStringContainsString('<p class="message message-erreur" role="alert">', $page);
        $this->assertStringContainsString($message . '</p>', $page);
        $this->assertStringNotContainsString('message-succes', $page);
        $this->assertSame(0, $this->blocages());
    }

    // L'équipe écrit en français, mais le premier message part dans la langue du client,
    // avec le lien de sa réservation dans cette langue.
    public function testMessageAuClientDansSaLangue(): void
    {
        $debut = maintenant()->modify('+3 days')->setTime(9, 0);
        $r = $this->reserve($debut, $debut->modify('+2 days'), 'confirmee');
        Reservations::maj($r['id'], ['langue' => 'en']);

        [$code, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $this->connecteEquipe());

        $this->assertSame(200, $code);
        $this->assertSame(1, preg_match('#href="https://wa\.me/237672894084\?text=([^"]+)"[^>]*>.*?Écrire au client</a>#s', $page, $m));
        $this->assertSame(
            "Hello Client de test, this is Yamoo Drive about your booking {$r['code']}.\n"
            . 'Your booking link: ' . self::$adresse . "/en/reservation/{$r['code']}?j={$r['jeton']}",
            rawurldecode(html_entity_decode($m[1]))
        );
    }

    // Sous /en/equipe, les libellés français côtoieraient des dates et des montants à
    // l'anglaise : l'espace équipe n'a qu'une adresse, à la racine.
    public static function adressesSousUneLangue(): array
    {
        return [
            'réservations' => ['/en/equipe', '/equipe'],
            'flotte' => ['/ar/equipe/flotte', '/equipe/flotte'],
            'recherche' => ['/de/equipe?q=672', '/equipe?q=672'],
            'une réservation' => ['/zh/equipe/reservations/YD-ABC234', '/equipe/reservations/YD-ABC234'],
        ];
    }

    #[DataProvider('adressesSousUneLangue')]
    public function testEspaceEquipeSeulementALaRacine(string $adresse, string $attendue): void
    {
        [$code, , $entetes] = $this->demande($adresse);

        $this->assertSame(308, $code);
        $this->assertContains("Location: $attendue", $entetes);
    }

    // Une page de connexion ouverte sous /en/equipe avant ce renvoi envoie son formulaire
    // là : le 308 le fait repartir tel quel vers la racine, et la connexion aboutit.
    public function testConnexionEnvoyeeSousUneLangueAboutit(): void
    {
        [, $corps, $entetes] = $this->demande('/equipe');
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $corps, $csrf);
        $cookie = self::cookieDeSession($entetes);
        $formulaire = ['_csrf' => $csrf[1], 'mot_de_passe' => getenv('ADMIN_MOT_DE_PASSE')];

        [$code, , $entetes] = $this->demande('/en/equipe/connexion', $formulaire, $cookie);
        $this->assertSame(308, $code);
        $this->assertContains('Location: /equipe/connexion', $entetes);

        [$code, , $entetes] = $this->demande('/equipe/connexion', $formulaire, $cookie);
        $this->assertSame(303, $code);
        $this->assertStringContainsString('Se déconnecter', $this->demande('/equipe', null, self::cookieDeSession($entetes) ?? $cookie)[1]);
    }

    public function testMauvaisMotDePasseRefuse(): void
    {
        [, $corps, $entetes] = $this->demande('/equipe');
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $corps, $csrf);
        $cookie = self::cookieDeSession($entetes);

        $this->demande('/equipe/connexion', ['_csrf' => $csrf[1], 'mot_de_passe' => 'pas-le-bon'], $cookie);

        [, $page] = $this->demande('/equipe', null, $cookie);
        $this->assertStringContainsString('Mot de passe incorrect', $page);
        $this->assertSame(303, $this->demande('/equipe/flotte', null, $cookie)[0]);
    }

    // Le client a validé sur son téléphone puis fermé sa page : aucune page ne l'a constaté
    // et le site n'a pas été prévenu. L'équipe qui ouvre la réservation voit le paiement reçu.
    public function testLaPageDeLaReservationMontreLePaiementValideSurLeTelephone(): void
    {
        $r = $this->paiementValideSurLeTelephone();

        [$code, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $this->connecteEquipe());

        $this->assertSame(200, $code);
        $this->assertStringContainsString('<span class="statut statut-confirmee">Confirmée</span>', $page);
        $this->assertStringContainsString(' · payé', $page);
        $this->assertStringNotContainsString('value="payee"', $page);
        $this->assertSame('paye', Reservations::parCode($r['code'])['paiement_statut']);
    }

    // Même chose depuis une page de l'équipe restée ouverte : « Marquer comme payée » ne fait
    // pas encaisser une seconde fois à l'agence un montant déjà reçu.
    public function testMarquerCommePayeeRefuseQuandLePaiementEstArrive(): void
    {
        $r = $this->paiementValideSurLeTelephone();
        $cookie = $this->connecteEquipe();
        [, $page] = $this->demande('/equipe', null, $cookie);
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $csrf);

        [$code] = $this->demande('/equipe/reservations/' . $r['code'], ['_csrf' => $csrf[1], 'action' => 'payee'], $cookie);
        [, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $cookie);

        $this->assertSame(303, $code);
        $this->assertStringContainsString('Rien n’a été modifié : le paiement de ' . fcfa($r['total']) . ' est arrivé entre-temps.', $page);
        $journal = array_column(Reservations::journal($r['id']), 'detail');
        $this->assertContains('Paiement reçu : ' . fcfa($r['total']) . '.', $journal);
        $this->assertSame([], array_filter($journal, fn ($l) => str_starts_with($l, 'Paiement encaissé à l’agence')));
    }

    // Le paiement sur le téléphone a échoué et le client a réglé à l'agence : sa page ne dit
    // pas qu'il a payé par MTN Mobile Money.
    public function testEncaisseALAgenceApresUnEchecDuMobileMoney(): void
    {
        $r = $this->demandeMobileMoney('+237672894000', 'echec');
        $cookie = $this->connecteEquipe();

        $this->encaisse($r, $cookie);
        [, $page] = $this->demande('/reservation/' . $r['code'] . '?j=' . $r['jeton']);

        $apres = Reservations::parCode($r['code']);
        $this->assertSame(['confirmee', 'paye', 'remise'], [$apres['statut'], $apres['paiement_statut'], $apres['paiement_mode']]);
        $this->assertStringContainsString('>Paiement reçu par l’équipe</p>', $page);
        $this->assertStringNotContainsString('Payé par', $page);
    }

    // La demande attend encore sur le téléphone : l'équipe est prévenue avant d'encaisser, et
    // le journal garde de quoi la retrouver si le client la valide aussi.
    public function testEncaisserPendantQuUneDemandeAttendSurLeTelephone(): void
    {
        $r = $this->demandeMobileMoney('+237672894084', 'en_cours');
        $cookie = $this->connecteEquipe();

        [, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $cookie);
        $this->assertStringContainsString('data-confirmer="Une demande Mobile Money de ' . e(fcfa($r['total'])) . ' attend encore sur le téléphone du client.', $page);

        $this->encaisse($r, $cookie);

        $this->assertSame('Paiement encaissé à l’agence : ' . fcfa($r['total']) . '. Une demande Mobile Money attendait encore sur le +237672894084 (référence ' . $r['paiement_reference'] . ') : si le client la valide aussi, remboursement à faire.', Reservations::journal($r['id'])[0]['detail']);
    }

    // Sans demande en attente, ni confirmation ni mention dans le journal.
    public function testEncaisserSansDemandeEnAttente(): void
    {
        $r = $this->reserve(maintenant()->modify('+3 days')->setTime(9, 0), maintenant()->modify('+5 days')->setTime(9, 0), 'demande');
        $cookie = $this->connecteEquipe();

        [, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $cookie);
        $this->assertStringNotContainsString('Une demande Mobile Money', $page);

        $this->encaisse($r, $cookie);

        $this->assertSame('Paiement encaissé à l’agence : ' . fcfa($r['total']) . '.', Reservations::journal($r['id'])[0]['detail']);
    }

    // Une réservation confirmée pour la semaine prochaine n'affiche pas « Retour du
    // véhicule », et un formulaire envoyé quand même ne la termine pas.
    public function testUneLocationAVenirNeSeTerminePas(): void
    {
        $debut = maintenant()->modify('+7 days')->setTime(9, 0);
        $r = $this->reserve($debut, $debut->modify('+2 days'), 'confirmee');
        $cookie = $this->connecteEquipe();

        [, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $cookie);
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $csrf);
        $this->assertStringNotContainsString('Terminer la location', $page);

        $this->demande('/equipe/reservations/' . $r['code'], ['_csrf' => $csrf[1], 'action' => 'terminer', 'releve' => 'Rendu'], $cookie);

        $this->assertSame('confirmee', Reservations::parCode($r['code'])['statut']);
    }

    /** Réservation Mobile Money dont la demande, envoyée il y a une minute, a été validée (paiement de démonstration). */
    private function paiementValideSurLeTelephone(): array
    {
        $debut = maintenant()->modify('+3 days')->setTime(9, 0);
        $r = $this->reserve($debut, $debut->modify('+2 days'), 'attente_paiement');
        Reservations::maj($r['id'], [
            'paiement_mode' => 'mobile',
            'paiement_operateur' => 'mtn',
            'paiement_numero' => '+237672894084',
            'paiement_reference' => 'DEMO-' . $r['code'] . '-' . (time() - 60),
            'paiement_statut' => 'en_cours',
            'expire_le' => maintenant()->modify('+29 minutes')->format('Y-m-d H:i'),
        ]);
        return Reservations::parCode($r['code']);
    }

    /**
     * Réservation Mobile Money dont la demande a échoué (numéro en 000) ou attend encore sur le
     * téléphone (référence de démonstration datée dans une heure : jamais payée pendant le test).
     */
    private function demandeMobileMoney(string $numero, string $etat): array
    {
        $debut = maintenant()->modify('+3 days')->setTime(9, 0);
        $r = $this->reserve($debut, $debut->modify('+2 days'), 'attente_paiement');
        Reservations::maj($r['id'], [
            'paiement_mode' => 'mobile',
            'paiement_operateur' => 'mtn',
            'paiement_numero' => $numero,
            'paiement_reference' => 'DEMO-' . $r['code'] . '-' . (time() + 3600),
            'paiement_statut' => $etat,
            'expire_le' => maintenant()->modify('+29 minutes')->format('Y-m-d H:i'),
        ]);
        return Reservations::parCode($r['code']);
    }

    /** « Marquer comme payée » depuis la page de la réservation. */
    private function encaisse(array $r, string $cookie): void
    {
        [, $page] = $this->demande('/equipe/reservations/' . $r['code'], null, $cookie);
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $csrf);
        [$code] = $this->demande('/equipe/reservations/' . $r['code'], ['_csrf' => $csrf[1], 'action' => 'payee'], $cookie);
        $this->assertSame(303, $code);
    }

    /** Bloque le Jetour T2 depuis la page Flotte et rend la page affichée ensuite. */
    private function bloque(DateTimeImmutable $du, DateTimeImmutable $au): string
    {
        $cookie = $this->connecteEquipe();
        [, $page] = $this->demande('/equipe/flotte', null, $cookie);
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $csrf);
        [$code, , $entetes] = $this->demande('/equipe/flotte', [
            '_csrf' => $csrf[1],
            'vehicule' => 'jetour-t2',
            'debut' => $du->format('Y-m-d'),
            'fin' => $au->format('Y-m-d'),
            'motif' => 'Vidange',
        ], $cookie);
        $this->assertSame(303, $code);
        $this->assertContains('Location: /equipe/flotte', $entetes);
        return $this->demande('/equipe/flotte', null, $cookie)[1];
    }

    private function blocages(): int
    {
        return (int) Base::pdo()->query('SELECT COUNT(*) FROM indisponibilites')->fetchColumn();
    }

    private function reserve(DateTimeImmutable $debut, DateTimeImmutable $fin, string $statut): array
    {
        $d = Demande::depuis([
            'vehicule' => 'jetour-t2',
            'formule' => 'avec',
            'debut' => $debut->format('Y-m-d\TH:i'),
            'fin' => $fin->format('Y-m-d\TH:i'),
        ]);
        $r = Reservations::cree($d, Devis::calcule($d), ['nom' => 'Client de test', 'telephone' => '+237672894084', 'email' => ''], ['paiement_mode' => 'remise']);
        Reservations::maj($r['id'], ['statut' => $statut]);
        return Reservations::parCode($r['code']);
    }
}
