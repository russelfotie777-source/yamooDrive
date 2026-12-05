<?php

namespace Yamoo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yamoo\Assistant\Simple;
use Yamoo\Base;
use Yamoo\Flotte;

// Réponses intégrées de l'assistant, utilisées sans clé d'API ou quand l'API ne répond pas.
#[RequiresPhpExtension('pdo_sqlite')]
final class AssistantSimpleTest extends TestCase
{
    protected function setUp(): void
    {
        Base::pdo()->exec('DELETE FROM journal; DELETE FROM reservations; DELETE FROM indisponibilites;');
    }

    public static function questions(): array
    {
        return [
            'annulation en français' => ['Comment annuler ma réservation ?', 'L’annulation est gratuite'],
            'annulation en arabe' => ['كيف يمكنني إلغاء الحجز؟', 'L’annulation est gratuite'],
            'caution en chinois' => ['押金是多少？', 'Une caution remboursable'],
            'permis en allemand' => ['Welchen Führerschein brauche ich?', 'avoir au moins'],
            'aéroport en anglais' => ['Can you pick me up at the airport?', 'Nous livrons le véhicule aux aéroports'],
            'mariage en espagnol' => ['Necesito coches para una boda', 'Pour un mariage'],
            'humain' => ['Je veux parler à un humain', 'l’assistant automatique'],
            'paiement' => ['Je peux payer avec Orange Money ?', 'Orange Money'],
            'agence' => ['Où êtes-vous situés ?', 'Logpom'],
            'modèle' => ['Quel est le prix du Prado ?', 'Toyota Land Cruiser Prado'],
            'salutation' => ['Bonjour', 'Bonjour. Je peux vous montrer'],
            'incompris' => ['xyz', 'Je n’ai pas compris'],
        ];
    }

    #[DataProvider('questions')]
    public function testReponseSelonLaQuestion(string $question, string $attendu): void
    {
        $this->assertStringContainsString($attendu, $this->reponse($question));
    }

    public function testDemainDonneLesVehiculesLibres(): void
    {
        $this->assertMatchesRegularExpression('/^\d+ véhicules sont libres demain \(' . date_texte(maintenant()->modify('tomorrow'), 'EEEEdMMMM') . '\)\./', $this->reponse('Quels véhicules sont libres demain ?'));
    }

    public function testCeWeekEnd(): void
    {
        $this->assertMatchesRegularExpression('/^\d+ véhicules sont libres ce week-end /', $this->reponse('Une voiture pour ce week-end'));
    }

    public function testJourDeLaSemaine(): void
    {
        $samedi = date_texte(maintenant()->modify('next saturday'), 'EEEEdMMMM');

        $this->assertMatchesRegularExpression("/^\\d+ véhicules sont libres le $samedi\\./", $this->reponse('Un SUV libre samedi ?'));
    }

    public function testGutenMorgenEstUneSalutation(): void
    {
        $this->assertStringStartsWith('Bonjour. Je peux vous montrer', $this->reponse('Guten Morgen!'));
    }

    public function testGutenMorgenNePorteSurAucuneDate(): void
    {
        $this->assertStringNotContainsString('demain', $this->reponse('Guten Morgen, welche Autos haben Sie?'));
        $this->assertStringContainsString('sont libres demain', $this->reponse('Guten Morgen, welche Autos sind morgen frei?'));
    }

    // Le premier prix annoncé est celui des véhicules trouvés, dans la formule demandée :
    // un 7 places avec chauffeur ne se loue pas au prix du plus petit SUV sans chauffeur.
    public static function formulesDemandees(): array
    {
        return ['avec chauffeur' => ['avec'], 'sans chauffeur' => ['sans']];
    }

    #[DataProvider('formulesDemandees')]
    public function testPremierPrixDesSeptPlacesDansLaFormuleDemandee(string $formule): void
    {
        $prix = Flotte::plancher($formule, Flotte::filtre(null, $formule, 7));

        $this->assertSame(
            "Voici les véhicules qui correspondent, $formule chauffeur à partir de **" . fcfa($prix) . '** par jour. Choisissez vos dates sur la fiche pour voir le prix total.',
            $this->reponse("Un 7 places $formule chauffeur")
        );
    }

    public function testPremierPrixDesSeptPlacesDansLesDeuxFormules(): void
    {
        $sept = Flotte::filtre(null, null, 7);

        $this->assertSame(
            'Voici les véhicules qui correspondent. Sans chauffeur à partir de **' . fcfa(Flotte::plancher('sans', $sept)) . '** par jour, avec chauffeur à partir de **' . fcfa(Flotte::plancher('avec', $sept)) . '**. Choisissez vos dates sur la fiche pour voir le prix total.',
            $this->reponse('Un 7 places')
        );
    }

    // Les minibus ne se louent qu'avec chauffeur : l'assistant ne cite pas de prix sans.
    public function testPremierPrixAvecChauffeurSeulQuandAucunVehiculeTrouveNeSeLoueSans(): void
    {
        $douze = Flotte::filtre(null, null, 12);
        if (Flotte::plancher('sans', $douze) !== null) {
            $this->markTestSkipped('La grille propose un 12 places sans chauffeur.');
        }

        $this->assertSame(
            'Voici les véhicules qui correspondent, avec chauffeur à partir de **' . fcfa(Flotte::plancher('avec', $douze)) . '** par jour. Choisissez vos dates sur la fiche pour voir le prix total.',
            $this->reponse('Un 12 places')
        );
    }

    // Le Prado repart après-demain à 9 h : rendu à cette heure, il prendrait son heure de
    // tolérance sur ce départ. La réponse dit jusqu'à quand le rendre, pas « déjà réservé ».
    public function testRetourAuPlusTardQuandUnDepartSuitLeRetour(): void
    {
        $depart = maintenant()->modify('tomorrow')->setTime(9, 0)->modify('+1 day');
        $retour = $depart->modify('-' . config('regles.tolerance_retour_minutes') . ' minutes');
        Base::pdo()->prepare('INSERT INTO indisponibilites (vehicule, debut, fin, motif, cree_le) VALUES (?, ?, ?, ?, ?)')
            ->execute(['toyota-prado', $depart->format('Y-m-d H:i'), $depart->modify('+2 days')->format('Y-m-d H:i'), null, maintenant()->format('Y-m-d H:i:s')]);

        $this->assertSame(
            'Le Toyota Land Cruiser Prado repart juste après ce retour : choisissez un retour au plus tard le ' . date_texte($retour, 'EEEEdMMMM') . ' à ' . heure($retour) . '.',
            $this->reponse('Le Prado est-il libre demain ?')
        );
    }

    private function reponse(string $question): string
    {
        return (new Simple())->reponds([['role' => 'user', 'texte' => $question]])['texte'];
    }
}
