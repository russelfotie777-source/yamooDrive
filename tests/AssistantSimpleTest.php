<?php

namespace Yamoo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yamoo\Assistant\Simple;
use Yamoo\Base;
use Yamoo\Flotte;
use Yamoo\Langue;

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

    public static function weekEnds(): array
    {
        return [
            'même mois en français' => ['fr', '2026-12-12', 'ce week-end (12–13 décembre)'],
            'même mois en allemand' => ['de', '2026-12-12', 'an diesem Wochenende (12.–13. Dezember)'],
            'deux mois en français' => ['fr', '2026-10-31', 'ce week-end (31 octobre – 1 novembre)'],
            'deux mois en anglais' => ['en', '2026-10-31', 'this weekend (31 October – 1 November)'],
            'deux mois en allemand' => ['de', '2026-10-31', 'an diesem Wochenende (31. Oktober – 1. November)'],
            'deux années en espagnol' => ['es', '2033-12-31', 'este fin de semana (31 de diciembre – 1 de enero)'],
            'deux mois en chinois' => ['zh', '2026-10-31', '本周末（10月31日—11月1日）'],
        ];
    }

    // « (31–1 novembre) » placerait le samedi en novembre ; en allemand, le jour seul prend
    // son point.
    #[DataProvider('weekEnds')]
    public function testTexteDuWeekEnd(string $langue, string $samedi, string $attendu): void
    {
        $this->assertSame($attendu, Langue::dans($langue, fn () => Simple::weekEnd(date_locale("$samedi 09:00"))));
    }

    public function testJourDeLaSemaine(): void
    {
        $samedi = date_texte(maintenant()->modify('next saturday'), 'EEEEdMMMM');

        $this->assertMatchesRegularExpression("/^\\d+ véhicules sont libres le $samedi\\./", $this->reponse('Un SUV libre samedi ?'));
    }

    public static function duSamediAuLundi(): array
    {
        return [
            'français' => ['Un SUV du samedi au lundi'],
            'anglais' => ['A car from Saturday to Monday'],
            'espagnol' => ['Un coche del sábado al lunes'],
            'allemand' => ['Ein Auto von Samstag bis Montag'],
            'chinois' => ['周六到周一有车吗'],
            'arabe' => ['سيارة من السبت إلى الاثنين'],
        ];
    }

    // Le départ est le premier jour écrit, pas le premier de la semaine, et le retour le
    // second : « du samedi au lundi » ne donne ni lundi ni une seule journée.
    #[DataProvider('duSamediAuLundi')]
    public function testDuSamediAuLundi(string $question): void
    {
        $samedi = maintenant()->modify('next saturday')->setTime(9, 0);
        $lundi = $samedi->modify('+2 days');

        $reponse = $this->reponseComplete($question);

        $this->assertMatchesRegularExpression('/^\d+ véhicules sont libres du ' . date_texte($samedi, 'EEEEdMMMM') . ' au ' . date_texte($lundi, 'EEEEdMMMM') . '\./', $reponse['texte']);
        $this->assertSame([$samedi->format('Y-m-d\TH:i'), $lundi->format('Y-m-d\TH:i')], $this->datesDeLaCarte($reponse));
    }

    public function testDeDemainAUnJourDeLaSemaine(): void
    {
        $demain = maintenant()->modify('tomorrow')->setTime(9, 0);
        $retour = $demain->modify('+3 days');

        $reponse = $this->reponseComplete('Le X50 de demain à ' . date_texte($retour, 'EEEE') . ' ?');

        $this->assertStringStartsWith('Le Jetour X50 est libre du ' . date_texte($demain, 'EEEEdMMMM') . ' au ' . date_texte($retour, 'EEEEdMMMM') . '. Total : ', $reponse['texte']);
        $this->assertStringContainsString('pour 3 jours', $reponse['texte']);
        $this->assertSame([$demain->format('Y-m-d\TH:i'), $retour->format('Y-m-d\TH:i')], $this->datesDeLaCarte($reponse));
    }

    // « demain dimanche » nomme deux fois le même jour : une journée, pas une semaine.
    public function testUnJourQuiRediLeDepartNeFaitPasUnePeriode(): void
    {
        $demain = maintenant()->modify('tomorrow')->setTime(9, 0);

        $reponse = $this->reponseComplete('Une voiture demain ' . date_texte($demain, 'EEEE'));

        $this->assertSame([$demain->format('Y-m-d\TH:i'), $demain->modify('+1 day')->format('Y-m-d\TH:i')], $this->datesDeLaCarte($reponse));
    }

    // « samedi, ou demain ? » hésite entre deux jours : demain ne peut pas être le retour.
    public function testUnJourAvantLeDepartNeFaitPasUnePeriode(): void
    {
        $samedi = maintenant()->modify('next saturday')->setTime(9, 0);

        $reponse = $this->reponseComplete('Une voiture samedi, ou demain ?');

        $this->assertMatchesRegularExpression('/^\d+ véhicules sont libres le ' . date_texte($samedi, 'EEEEdMMMM') . '\./', $reponse['texte']);
        $this->assertSame([$samedi->format('Y-m-d\TH:i'), $samedi->modify('+1 day')->format('Y-m-d\TH:i')], $this->datesDeLaCarte($reponse));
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

    public static function matins(): array
    {
        return [
            'por la mañana del sábado' => ['Un coche por la mañana del sábado', 'samedi'],
            'el sábado por la mañana' => ['Un coche para el sábado por la mañana', 'samedi'],
            'am Morgen des Samstags' => ['Am Morgen des Samstags ein Auto', 'samedi'],
            'Samstagmorgen' => ['Ein Auto für Samstagmorgen', 'samedi'],
            'heute Morgen' => ['Haben Sie heute Morgen ein Auto?', null],
            'morgens' => ['Sind morgens Autos frei?', null],
            'esta mañana' => ['¿Tienen un coche esta mañana?', null],
            'morgen früh' => ['Ein Auto morgen früh', 'demain'],
            'mañana por la mañana' => ['Un coche para mañana por la mañana', 'demain'],
            'déjeuner en arabe' => ['سيارة مع سائق لغداء عمل يوم السبت', 'samedi'],
        ];
    }

    // « Morgen » et « mañana » disent aussi le matin, « غداء » (le déjeuner) commence comme
    // « غدا » (demain) : seul le vrai demain donne une location pour demain.
    #[DataProvider('matins')]
    public function testLeMatinNEstPasDemain(string $question, ?string $jour): void
    {
        $attendu = match ($jour) {
            'samedi' => maintenant()->modify('next saturday')->setTime(9, 0),
            'demain' => maintenant()->modify('tomorrow')->setTime(9, 0),
            null => null,
        };

        $reponse = $this->reponseComplete($question);

        if ($attendu === null) {
            $this->assertStringStartsWith('Voici les véhicules qui correspondent', $reponse['texte']);
            return;
        }
        $this->assertSame([$attendu->format('Y-m-d\TH:i'), $attendu->modify('+1 day')->format('Y-m-d\TH:i')], $this->datesDeLaCarte($reponse));
    }

    // Les voyelles arabes sont facultatives : « غدًا », comme le site l'écrit, est demain.
    public function testDemainEnArabeAvecSesVoyelles(): void
    {
        $demain = maintenant()->modify('tomorrow')->setTime(9, 0);

        $this->assertSame([$demain->format('Y-m-d\TH:i'), $demain->modify('+1 day')->format('Y-m-d\TH:i')], $this->datesDeLaCarte($this->reponseComplete('سيارة غدًا')));
        $this->assertStringContainsString('L’annulation est gratuite', $this->reponse('هل يمكنني إلْغاء الحجز؟'));
    }

    public static function apresDemain(): array
    {
        return [
            'français' => ['Une voiture après-demain'],
            'anglais' => ['A car the day after tomorrow'],
            'espagnol' => ['Un coche pasado mañana'],
            'allemand' => ['Ein Auto übermorgen'],
            'chinois' => ['后天有车吗'],
            'arabe' => ['سيارة بعد غدٍ'],
        ];
    }

    // « demain » se lit dans « après-demain », « tomorrow » dans « day after tomorrow » :
    // seul le mot entier compte.
    #[DataProvider('apresDemain')]
    public function testApresDemain(string $question): void
    {
        $jour = maintenant()->modify('tomorrow +1 day')->setTime(9, 0);

        $reponse = $this->reponseComplete($question);

        $this->assertMatchesRegularExpression('/^\d+ véhicules sont libres après-demain \(' . date_texte($jour, 'EEEEdMMMM') . '\)\./', $reponse['texte']);
        $this->assertSame([$jour->format('Y-m-d\TH:i'), $jour->modify('+1 day')->format('Y-m-d\TH:i')], $this->datesDeLaCarte($reponse));
    }

    public function testDeDemainAApresDemain(): void
    {
        $demain = maintenant()->modify('tomorrow')->setTime(9, 0);

        $this->assertSame([$demain->format('Y-m-d\TH:i'), $demain->modify('+1 day')->format('Y-m-d\TH:i')], $this->datesDeLaCarte($this->reponseComplete('Une voiture de demain à après-demain')));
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
        return $this->reponseComplete($question)['texte'];
    }

    private function reponseComplete(string $question): array
    {
        return (new Simple())->reponds([['role' => 'user', 'texte' => $question]]);
    }

    /** @return array{0: string, 1: string} départ et retour du lien de la première carte */
    private function datesDeLaCarte(array $reponse): array
    {
        parse_str((string) parse_url($reponse['cartes'][0]['lien'], PHP_URL_QUERY), $params);
        return [$params['debut'] ?? '', $params['fin'] ?? ''];
    }
}
