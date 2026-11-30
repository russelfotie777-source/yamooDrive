<?php

namespace Yamoo\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yamoo\Base;
use Yamoo\Langue;

// Un client part mardi à 9 h. Celui qui veut rendre le même véhicule mardi à 9 h prendrait
// son heure de tolérance sur ce départ : la fiche, le devis et le catalogue lui disent de le
// rendre au plus tard à 8 h, au lieu d'un « réservé » sans issue.
#[RequiresPhpExtension('pdo_sqlite')]
final class RetourAvantDepartTest extends TestCase
{
    use AvecServeur;

    private DateTimeImmutable $lundi;
    private DateTimeImmutable $retour;

    protected function setUp(): void
    {
        Base::pdo()->exec('DELETE FROM journal; DELETE FROM reservations; DELETE FROM indisponibilites;');
        $this->lundi = maintenant()->modify('next monday')->modify('+7 days')->setTime(9, 0);
        $mardi = $this->lundi->modify('+1 day');
        Base::pdo()->prepare(
            "INSERT INTO reservations (code, jeton, vehicule, formule, lieu_depart, lieu_retour, debut, fin, jours, prix_jour,
                montant_location, total, client_nom, client_telephone, paiement_mode, statut, cree_le, maj_le)
             VALUES ('YD-MARDI9', 'jeton', 'jetour-t2', 'sans', 'douala-agence', 'douala-agence', ?, ?, 1, 1, 1, 1, 'Client de mardi', '+237600000000', 'remise', 'confirmee', ?, ?)"
        )->execute([$mardi->format('Y-m-d H:i'), $mardi->modify('+2 days')->format('Y-m-d H:i'), maintenant()->format('Y-m-d H:i:s'), maintenant()->format('Y-m-d H:i:s')]);
        $this->retour = $mardi->modify('-' . config('regles.tolerance_retour_minutes') . ' minutes');
    }

    public function testLeDevisDitDeRendreLeVehiculePlusTot(): void
    {
        [$code, $corps] = $this->demande('/api/devis?' . $this->dates());
        $devis = json_decode($corps, true);

        $this->assertSame(200, $code);
        $this->assertFalse($devis['disponible']);
        $this->assertSame($this->message(), $devis['message']);
    }

    public function testLeDevisLeDitDansLaLangueDeLaPage(): void
    {
        [, $corps] = $this->demande('/en/api/devis?' . $this->dates());

        $this->assertSame(
            Langue::dans('en', fn () => t('Le véhicule repart juste après. Choisissez un retour au plus tard le {date} à {heure}.', ['date' => date_texte($this->retour, 'EEEEdMMMM'), 'heure' => heure($this->retour)])),
            json_decode($corps, true)['message']
        );
    }

    public function testLaFicheLeDitSansJavaScript(): void
    {
        [, $corps] = $this->demande('/vehicules/jetour-t2?' . $this->dates());

        $this->assertStringContainsString(e($this->message()), $corps);
    }

    public function testLaCarteDuCatalogueDonneLHeureDeRetour(): void
    {
        [, $corps] = $this->demande('/vehicules?' . $this->dates());

        $this->assertStringContainsString(e('Retour au plus tard le ' . date_texte($this->retour, 'dMMM') . ', ' . heure($this->retour)), $corps);
    }

    public function testUnRetourAssezTotEstLibre(): void
    {
        [, $corps] = $this->demande('/api/devis?' . $this->dates($this->retour));

        $this->assertTrue(json_decode($corps, true)['disponible']);
    }

    private function dates(?DateTimeImmutable $fin = null): string
    {
        return http_build_query([
            'vehicule' => 'jetour-t2',
            'debut' => $this->lundi->format('Y-m-d\TH:i'),
            'fin' => ($fin ?? $this->lundi->modify('+1 day'))->format('Y-m-d\TH:i'),
        ]);
    }

    private function message(): string
    {
        return 'Le véhicule repart juste après. Choisissez un retour au plus tard le ' . date_texte($this->retour, 'EEEEdMMMM') . ' à ' . heure($this->retour) . '.';
    }
}
