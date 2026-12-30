<?php
namespace main;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La recherche de lieux des champs d'adresse (`PlaceLib`) : le pays qui borne la recherche, et ce qu'elle rend quand
 * le service de géocodage ne répond pas.
 *
 * Aucun appel ne part : les requêtes sont refusées par le verrou de `CurlLib`, qui lève comme une panne de connexion.
 * Les structures sont des éléments en mémoire, rien ne s'écrit en base.
 *
 * Lancement : dev/test package=main file=PlaceSearch
 */
class PlaceSearchTest extends \Test {

	use \structure\PageReplayFixture;

	/**
	 * La recherche d'un numéro de SIRET ou de SIREN dans l'annuaire se compte pour un visiteur sans compte, et pour lui seul.
	 */
	public function testCompanySearchIsCountedForAVisitorOnly(): void {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get();

		if($this->assertDecorPresent($eUser->notEmpty(), 'compte decor.f1.admin@example.org introuvable : monte le décor par dev/test package=structure file=Fixture') === FALSE) {
			return;
		}

		\user\ThrottleLib::clear('place-ip', getIp());

		try {

			foreach(['siret' => '00000001800010', 'siren' => '000000018'] as $name => $value) {
				$this->assertTrue($this->replayPage('main/place', $name, 'GET', $eUser, [$name => $value]) instanceof \JsonAction, $name.' répond à un membre');
			}

			$this->assertEquals(0, \user\ThrottleLib::count('place-ip', getIp()), 'les recherches d\'un membre ne comptent pas');

			foreach(['siret' => '00000001800010', 'siren' => '000000018'] as $name => $value) {
				$this->assertTrue($this->replayPage('main/place', $name, 'GET', new \user\User(), [$name => $value]) instanceof \JsonAction, $name.' répond à un visiteur');
			}

			$this->assertEquals(2, \user\ThrottleLib::count('place-ip', getIp()), 'celles d\'un visiteur comptent');

		} finally {
			\user\ThrottleLib::clear('place-ip', getIp());
		}

	}

	/**
	 * Une structure sans pays légal ne borne pas la recherche : un pays vide remis à `get()` chargerait la première
	 * ligne de la table des pays, et Mapbox chercherait l'adresse dans ce pays-là.
	 */
	public function testStructureWithoutLegalCountryIsNotBounded(): void {

		$method = new \ReflectionMethod(PlaceLib::class, 'getCountryArguments');

		$eStructure = new \structure\Structure(['id' => 1, 'legalCountry' => new \user\Country()]);

		$this->assertEquals([], $method->invoke(NULL, $eStructure), 'aucun pays sans pays légal');

		$eStructure = new \structure\Structure(['id' => 1, 'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR])]);

		$this->assertEquals(['country' => 'FR'], $method->invoke(NULL, $eStructure), 'le pays légal quand il est connu');

		$this->assertEquals([], $method->invoke(NULL, new \structure\Structure()), 'aucun pays sans structure');

	}

	/**
	 * Un service de géocodage qui ne répond pas ne fait rien échouer : la recherche ne rend aucune proposition.
	 */
	public function testUnreachableServiceGivesNoProposal(): void {

		$eStructure = new \structure\Structure(['id' => 1, 'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR])]);

		\util\CurlLib::setLocked(TRUE);

		try {

			$this->assertEquals([], PlaceLib::searchCitiesByName($eStructure, 'Clermont'), 'les communes par Mapbox');
			$this->assertEquals([], PlaceLib::searchCitiesByName($eStructure, '63000'), 'les communes par leur code postal');
			$this->assertEquals([], PlaceLib::searchCitiesByFrenchName('Clermont', 5), 'les communes françaises par leur nom');
			$this->assertEquals([], PlaceLib::searchAddressesByName($eStructure, '1 rue de la Gare'), 'les adresses');
			$this->assertEquals(NULL, PlaceLib::searchCityByLngLat([3.08, 45.77]), 'la commune d\'un point');
			$this->assertEquals(NULL, PlaceLib::searchAltitudeByLngLat([3.08, 45.77]), 'l\'altitude d\'un point');

		} finally {
			\util\CurlLib::setLocked(FALSE);
		}

	}

}
?>
