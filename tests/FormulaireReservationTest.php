<?php

namespace Yamoo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Yamoo\Base;
use Yamoo\Conducteur;
use Yamoo\Langue;

// Le formulaire de réservation sans chauffeur contrôle l'âge et le permis pendant la
// saisie : ses limites et ses messages doivent être ceux du serveur, tirés des réglages.
#[RequiresPhpExtension('pdo_sqlite')]
final class FormulaireReservationTest extends TestCase
{
    use AvecServeur;

    protected function setUp(): void
    {
        Base::pdo()->exec('DELETE FROM journal; DELETE FROM reservations; DELETE FROM indisponibilites;');
    }

    public static function langues(): array
    {
        return ['français' => ['fr'], 'anglais' => ['en'], 'arabe' => ['ar']];
    }

    #[DataProvider('langues')]
    public function testLeFormulaireReprendLesMessagesDuServeur(string $langue): void
    {
        $debut = maintenant()->modify('+5 days')->setTime(9, 0);
        $params = http_build_query(['formule' => 'sans', 'debut' => $debut->format('Y-m-d\TH:i'), 'fin' => $debut->modify('+2 days')->format('Y-m-d\TH:i')]);

        [$code, $page] = $this->demande(Langue::prefixe($langue) . '/reserver/jetour-x70-plus?' . $params);

        $this->assertSame(200, $code);
        $this->assertSame(1, preg_match('/<form [^>]*data-formulaire[^>]*>/', $page, $form));
        $attendus = Langue::dans($langue, fn () => [Conducteur::messageAge(), Conducteur::messagePermis()]);
        $this->assertStringContainsString('data-naissance-erreur="' . e($attendus[0]) . '"', $form[0]);
        $this->assertStringContainsString('data-permis-erreur="' . e($attendus[1]) . '"', $form[0]);
        $this->assertStringContainsString('data-naissance-max="' . $debut->modify('-' . config('regles.age_minimum') . ' years')->format('Y-m-d') . '"', $form[0]);
        $this->assertStringContainsString('data-permis-max="' . $debut->modify('-' . config('regles.anciennete_permis_ans') . ' years')->format('Y-m-d') . '"', $form[0]);
    }

    // Parti lundi 9 h pour un retour mercredi 18 h, le client paie trois journées. Le résumé
    // lui annonçait un retour jeudi 10 h, alors qu'un autre client peut partir mercredi 19 h.
    public function testLeResumeAnnonceLeRetourGardeAuClient(): void
    {
        $debut = maintenant()->modify('+5 days')->setTime(9, 0);
        $fin = $debut->modify('+2 days')->setTime(18, 0);
        $garde = $fin->modify('+' . config('regles.tolerance_retour_minutes') . ' minutes');
        $params = http_build_query(['formule' => 'sans', 'debut' => $debut->format('Y-m-d\TH:i'), 'fin' => $fin->format('Y-m-d\TH:i')]);

        [, $page] = $this->demande('/reserver/jetour-x70-plus?' . $params);

        $this->assertStringContainsString(e('Retour au plus tard le ' . date_texte($garde, 'dMMMM') . ' à ' . heure($garde) . ', tolérance comprise'), $page);
    }

    // Le formulaire, ouvert pour un départ encore permis, est envoyé une fois ce départ trop
    // proche. Il n'a pas de champ de date : l'erreur se lit sous le départ, et le lien de la
    // liste des erreurs y mène.
    public function testUnDepartDevenuTropProcheSAfficheSousLeDepart(): void
    {
        $proche = maintenant()->modify('+1 hour');
        [$cookie, $csrf] = $this->ouvreLeFormulaire();

        [$code, $page] = $this->demande('/reserver/jetour-x50', [
            '_csrf' => $csrf,
            'formule' => 'sans',
            'debut' => $proche->format('Y-m-d\TH:i'),
            'fin' => $proche->modify('+2 days')->format('Y-m-d\TH:i'),
            'nom' => 'Client de test',
        ], $cookie);

        $message = e(t('Le départ doit être au moins {heures} heures après maintenant. Choisissez une heure plus tardive.', ['heures' => config('regles.delai_minimum_heures')]));
        $this->assertSame(422, $code);
        $this->assertStringContainsString('<a href="#c-debut">' . $message . '</a>', $page);
        $this->assertSame(1, preg_match('#<div id="c-debut">.*?</div>#s', $page, $depart));
        $this->assertStringContainsString('id="err-debut"', $depart[0]);
        $this->assertStringContainsString($message, $depart[0]);
        $this->assertSame(0, (int) Base::pdo()->query('SELECT COUNT(*) FROM reservations')->fetchColumn());
    }

    // Sans ses dates (formulaire bricolé, robot), l'envoi repart de la fiche du véhicule au
    // lieu de tomber en erreur fatale.
    public function testUnFormulaireSansDatesRepartDeLaFiche(): void
    {
        [$cookie, $csrf] = $this->ouvreLeFormulaire();

        [$code, , $entetes] = $this->demande('/reserver/jetour-x50', ['_csrf' => $csrf, 'formule' => 'sans', 'nom' => 'Client de test'], $cookie);
        [, $fiche] = $this->demande('/vehicules/jetour-x50', null, $cookie);

        $this->assertSame(303, $code);
        $this->assertContains('Location: /vehicules/jetour-x50?formule=sans&lieu=douala-agence#reserver', $entetes);
        $this->assertStringContainsString(e(t('Indiquez le jour et l’heure de départ.')), $fiche);
    }

    /** @return array{string, string} cookie de session et jeton du formulaire de réservation */
    private function ouvreLeFormulaire(): array
    {
        $debut = maintenant()->modify('+5 days')->setTime(9, 0);
        [, $page, $entetes] = $this->demande('/reserver/jetour-x50?' . http_build_query(['formule' => 'sans', 'debut' => $debut->format('Y-m-d\TH:i'), 'fin' => $debut->modify('+2 days')->format('Y-m-d\TH:i')]));
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $csrf);
        return [self::cookieDeSession($entetes), $csrf[1]];
    }
}
