<?php
namespace plant;

/**
 * Le script `migration/2026-12-29-especes-autres-noms.php` : vingt espèces du référentiel gagnent d'autres noms.
 *
 * - un nom gagné se range après ceux que l'espèce a déjà, une fois ;
 * - joué, le script ne revient pas sur un nom retiré ;
 * - un arrêt n'écrit rien ;
 * - les noms de `PlantReferenceLib::NAMES` se trouvent ensuite par la recherche, sauf les fautes, les pluriels et les
 *   écritures voisines que `NOT_FOUND` nomme.
 *
 * Une base de dev où il est déjà joué ne porte plus l'état qu'il trouve : chaque cas repose les autres noms des espèces, dans
 * une transaction que `tearDown()` annule.
 *
 * Lancement : dev/test package=plant file=OtherNamesScript
 */
class OtherNamesScriptTest extends \dev\TransactionTest {

	/** Les vingt espèces, et une qui n'est pas du script. */
	const array PLANTS = [
		'abricot', 'calendula', 'chou-blanc', 'chou-pak-choi', 'chou-pe-tsai', 'ciboule-de-chine', 'figue', 'framboise', 'gombo', 'navet', 'noix',
		'pois', 'pomme', 'prune', 'radis-rave', 'reine-marguerite', 'rutabaga', 'statice', 'vigne', 'zinnia',
		'claytone-cuba',
	];

	/** Ce qu'une personne tape, par nom de `NAMES`. */
	const array FOUND = [
		'Abricotier' => 'abricot',
		'Calendula' => 'calendula',
		'Calendula officinalis' => 'calendula',
		'Chou Cabus Blanc' => 'chou-blanc',
		'Brocoli' => 'chou-brocoli',
		'Chou Pak Choï' => 'chou-pak-choi',
		'Pak Choï' => 'chou-pak-choi',
		'Pak Choy' => 'chou-pak-choi',
		'Chou chinois' => 'chou-pe-tsai',
		'Chrysanthème' => 'chrysantheme',
		'Ciboule' => 'ciboule-de-chine',
		'Oignon ciboule' => 'ciboule-de-chine',
		'Pourpier d\'hiver' => 'claytone-cuba',
		'Figuier' => 'figue',
		'Framboisier' => 'framboise',
		'Okra' => 'gombo',
		'Rabiole' => 'navet',
		'Noyer' => 'noix',
		'Shiso' => 'perilla',
		'Petit pois' => 'pois',
		'Pommier' => 'pomme',
		'Prunier' => 'prune',
		'Radis d\'hiver' => 'radis-rave',
		'Aster de Chine' => 'reine-marguerite',
		'Chou rutabaga' => 'rutabaga',
		'Limonium' => 'statice',
		'Raisin' => 'vigne',
		'Zinnia elegans' => 'zinnia',
	];

	/** Ce que la fiche d'une espèce ne montre pas parmi ses autres noms, et que la recherche ne trouve donc pas. */
	const array NOT_FOUND = [
		// Fautes et écritures voisines
		'amaranthe', 'chou pe tsai', 'pe tsai', 'dalhia', 'echalotte', 'ognon', 'radis hiver', 'rudbekia', 'sariette',
		// Pluriels
		'abricotiers', 'amaranthes', 'asters de chine', 'brocolis', 'calendulas', 'choux cabus blancs', 'choux chinois', 'choux pak choi', 'choux pe tsai',
		'choux rave', 'choux raves', 'choux rutabagas', 'chrysanthemes', 'ciboules', 'courges', 'dalhias', 'echalottes', 'epinards', 'feves', 'figuiers', 'fraises',
		'framboisiers', 'noyers', 'ognons', 'oignons ciboules', 'petits pois', 'poireaux', 'pommiers', 'pruniers', 'rabioles', 'raisins', 'rudbekias', 'sariettes', 'soucis',
		// Les huit premiers noms, que le script ne reprend pas (décidés le 2026-12-26)
		'echalion', 'echallion', 'chicoree rouge', 'chicoree pain de sucre', 'chicoree chioggia', 'pain de sucre', 'radicchio', 'prunus avium',
	];

	protected function getTransactionModel(): \ModuleModel {
		return new \reference\PlantModel();
	}

	public function testPlaysOnce(): void {

		$this->setBefore();

		$script = $this->getScript();

		$this->assertFalse($script->check(), 'sans aucun des noms, le script est à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'joué, il se dit joué');

		$after = $this->readAliases();

		$this->assertEquals([
			'Petit pois', 'Chou pommé, Chou cabus blanc', 'Calendula, Calendula officinalis', 'Claytonia perfoliée, Pourpier d\'hiver',
		], [$after['pois'], $after['chou-blanc'], $after['calendula'], $after['claytone-cuba']], 'les noms gagnés viennent à la suite, et la claytone ne change pas');
		$this->assertEquals([], array_keys(array_filter($after, fn(?string $aliases) => $aliases === NULL)), 'chaque espèce du script a reçu les siens');

		$script->run();

		$this->assertEquals($after, $this->readAliases(), 'un second passage ne change rien');

	}

	public function testANameRemovedLaterStaysRemoved(): void {

		$this->setBefore();

		$script = $this->getScript();
		$script->run();

		foreach(array_diff(self::PLANTS, ['zinnia']) as $plantFqn) {
			$this->setAliases($plantFqn, NULL);
		}

		$this->assertTrue($script->check(), 'le seul nom du zinnia suffit à le dire joué');

		$this->setAliases('zinnia', NULL);
		$this->setAliases('claytone-cuba', 'Petit pois');

		$this->assertFalse($script->check(), 'un nom du script sur une autre espèce ne prouve rien');

	}

	public function testANameAlreadyThereIsNotDoubled(): void {

		$this->setBefore();
		$this->setAliases('calendula', 'calendula, Fleur de tous les mois');

		$this->getScript()->run();

		$this->assertEquals('calendula, Fleur de tous les mois, Calendula officinalis', $this->readAliases()['calendula']);

	}

	/** Le zinnia vient en dernier : les autres sont déjà écrits quand le script s'arrête. */
	public function testAStopLeavesNothing(): void {

		$this->setBefore();

		\reference\Plant::model()->whereFqn('zinnia')->update(['fqn' => 'zinnia-parti-du-decor']);
		$this->assertStops('Espèce absente du référentiel : zinnia');
		\reference\Plant::model()->whereFqn('zinnia-parti-du-decor')->update(['fqn' => 'zinnia']);

		$this->setAliases('zinnia', str_repeat('é', 250));
		$this->assertStops('Autres noms trop longs : zinnia');

		$this->setAliases('zinnia', NULL);
		$this->getScript()->run();

		$this->assertEquals('Zinnia elegans', $this->readAliases()['zinnia'], 'l\'arrêt levé, le script se joue');

	}

	public function testEveryNameIsFoundOrDeclared(): void {

		$this->setBefore();
		$this->getScript()->run();

		$keys = array_map(fn(string $name) => toFqn($name, ' '), array_keys(self::FOUND));

		$declared = [...$keys, ...self::NOT_FOUND];
		$names = array_keys(PlantReferenceLib::NAMES);
		sort($declared);
		sort($names);

		$this->assertEquals($names, $declared, 'chaque nom est d\'un côté ou de l\'autre, une fois');

		foreach(self::FOUND as $name => $fqn) {

			$this->assertEquals($fqn, PlantReferenceLib::NAMES[toFqn($name, ' ')], '« '.$name.' » désigne '.$fqn);
			$this->assertTrue(in_array($fqn, PlantLib::getReferenceFromQuery($name)->getColumn('fqn'), TRUE), '« '.$name.' » trouve '.$fqn);

		}

		foreach(self::NOT_FOUND as $name) {
			$this->assertFalse(in_array(PlantReferenceLib::NAMES[$name], PlantLib::getReferenceFromQuery($name)->getColumn('fqn'), TRUE), '« '.$name.' » ne trouve pas son espèce, sinon il va dans FOUND');
		}

	}

	/* ------------------------------------------------------------------ le décor de ce fichier */

	private function getScript(): \data\UpgradeLib {
		return require LIME_DIRECTORY.'/migration/2026-12-29-especes-autres-noms.php';
	}

	private function assertStops(string $message): void {

		$before = $this->readAliases();
		$script = $this->getScript();
		$stopped = NULL;

		try {
			$script->run();
		} catch(\Exception $e) {
			$stopped = $e->getMessage();
		}

		$this->assertEquals($message, $stopped);
		$this->assertFalse($script->check(), 'le script est encore à jouer');
		$this->assertEquals($before, $this->readAliases(), 'les noms écrits avant l\'arrêt sont repartis');

	}

	private function setBefore(): void {

		foreach(self::PLANTS as $plantFqn) {
			$this->setAliases($plantFqn, match($plantFqn) {
				'chou-blanc' => 'Chou pommé',
				'claytone-cuba' => 'Claytonia perfoliée, Pourpier d\'hiver',
				default => NULL,
			});
		}

		$this->assertEquals(count(self::PLANTS), count($this->readAliases()), 'le référentiel porte les espèces');

	}

	private function setAliases(string $plantFqn, ?string $aliases): void {

		\reference\Plant::model()
			->whereFqn($plantFqn)
			->update(['aliases' => $aliases]);

	}

	/** Les autres noms de chaque espèce du décor que le référentiel porte. */
	private function readAliases(): array {

		$aliases = [];

		foreach(\reference\Plant::model()
			->select(['fqn', 'aliases'])
			->whereFqn('IN', self::PLANTS)
			->sort('fqn')
			->getCollection() as $ePlantReference) {
			$aliases[$ePlantReference['fqn']] = $ePlantReference['aliases'];
		}

		return $aliases;

	}

}
?>
