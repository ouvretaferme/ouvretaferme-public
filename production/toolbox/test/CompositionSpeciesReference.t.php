<?php
namespace toolbox;

/**
 * Une espèce propre à une structure, que ses paniers servent, devient la copie d'une espèce du référentiel : ses lignes
 * passent à l'espèce du référentiel (`CompositionSpeciesLib::moveToReference()`).
 *
 * - la ligne garde ses réglages, son produit vendu et ses semaines déjà composées, fréquence vide comprise ;
 * - elle est l'espèce nue du plan quand il n'en a pas, sinon une variante au nom de l'espèce de la structure, que
 *   l'espèce nue soit livrée ou retirée, avec un numéro quand ce nom est pris ;
 * - une variante déjà nommée garde son nom, une espèce sans référence ne bouge pas, un second passage ne trouve rien ;
 * - de deux espèces qui renvoient à la même, les lecteurs retiennent celle qui en porte le `fqn` ;
 * - une espèce renommée d'un autre nom d'une espèce du référentiel emmène ses lignes, sauf quand le renommage est refusé.
 *
 * L'espèce du référentiel est neuve à chaque cas : ni le plan, ni la communauté, ni la structure ne la connaissent.
 *
 * Isolation : la transaction de `TransactionTest`, annulée après chaque méthode.
 *
 * Lancement : dev/test package=toolbox file=CompositionSpeciesReference
 */
class CompositionSpeciesReferenceTest extends \dev\TransactionTest {

	const SEASON = 2026;

	private \structure\Structure $eStructure;

	protected function getTransactionModel(): \ModuleModel {
		return CompositionPlan::model();
	}

	public function setUp(): void {

		CompositionFixtureTest::useSource();
		CompositionFixtureTest::open();

		parent::setUp();

		CompositionFixtureTest::useCalendar();

		$this->eStructure = CompositionFixtureTest::getStructureWithoutPlan();

	}

	/**
	 * Avant la conversion, la ligne d'une espèce rattachée n'a plus de durée de conservation, sur laquelle « Régler une
	 * espèce » s'arrête, et la vente ne retient plus son produit. Après, tout revient, et le reste de la ligne n'a pas
	 * changé.
	 */
	public function testAloneInThePlan(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlant = $this->createPlant('Tagète du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
		$eProduct = $this->createProduct($ePlant);

		// Le lien que « Produit vendu » enregistre, posé sans les contrôles du panneau : le produit est de la même espèce et de la même unité.
		CompositionSpecies::model()->update($eCompositionSpecies, ['product' => $eProduct]);

		$ePlantReference = $this->createReference(storage: 3);
		$this->attach($ePlant, $ePlantReference, carrier: TRUE);

		$before = $this->getRow($eCompositionSpecies);

		$this->assertEquals([0.5, 6.0, [[20, 38]], CompositionSpecies::CUSTOM, $eProduct['id']], [$before['quantityBasket'], $before['price'], $before['windowWeeks'], $before['status'], $before['product']], 'la quantité au panier, le prix, la saison et le produit sont remplis');
		$this->assertEquals([], CompositionLib::getStorage($this->eStructure, [$ePlant['id']])[$ePlant['id']] ?? [], 'avant la conversion, l\'espèce de la ligne n\'a plus de durée de conservation');
		$this->assertEquals([], $this->getProductsRetained($eCompositionPlan, $eCompositionSpecies), 'et la vente ne retient plus son produit');

		$moved = CompositionSpeciesLib::moveToReference($this->eStructure);

		$this->assertEquals([$eCompositionSpecies['id'] => ['plant' => $ePlant['id'], 'name' => NULL, 'frequency' => CompositionSpecies::BASE]], $moved, 'la conversion rend la ligne telle qu\'elle était');
		$this->assertEquals(array_merge($before, ['plant' => NULL, 'plantReference' => $ePlantReference['id']]), $this->getRow($eCompositionSpecies), 'la ligne cite l\'espèce du référentiel, et ses autres colonnes n\'ont pas bougé');

		$eCompositionPlan = $this->getPlan();
		$storage = CompositionSpeciesLib::getWithPrices($eCompositionPlan, CompositionLib::getSourceByPlan($eCompositionPlan))[$eCompositionSpecies['id']]['storage'];

		$this->assertEquals([3, $ePlant['id']], [$storage['weeks'], $storage['plant']['id']], '« Régler une espèce » lit la durée de conservation, sur l\'espèce de la structure');
		$this->assertEquals([$eCompositionSpecies['id'] => $eProduct['id']], $this->getProductsRetained($eCompositionPlan, $eCompositionSpecies), 'la vente retrouve le produit');
		$this->assertEquals($ePlant['id'], CompositionSpeciesLib::getPlantStructureId($eCompositionPlan, $eCompositionSpecies['id']), 'le « + » du rang mène à l\'espèce de la structure');

	}

	/** Le rattachement d'une autre fois, sans le `fqn`, se convertit comme celui du jour, et le second passage ne trouve rien. */
	public function testReplay(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlant = $this->createPlant('Tagète du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);

		$ePlantOther = $this->createPlant('Œillet du test');
		$eCompositionSpeciesOther = $this->add($eCompositionPlan, $ePlantOther);

		$ePlantReference = $this->createReference();
		$this->attach($ePlant, $ePlantReference, carrier: FALSE);
		$this->attach($ePlantOther, $ePlantReference, carrier: FALSE);

		$this->assertEquals([$eCompositionSpecies['id'], $eCompositionSpeciesOther['id']], array_keys(CompositionSpeciesLib::moveToReference($this->eStructure)), 'les deux lignes se convertissent, la première du plan d\'abord');

		$rows = [$this->getRow($eCompositionSpecies), $this->getRow($eCompositionSpeciesOther)];

		$this->assertEquals([NULL, 'Œillet du test'], array_column($rows, 'name'), 'l\'espèce nue et sa variante');
		$this->assertEquals([], CompositionSpeciesLib::moveToReference($this->eStructure), 'le second passage ne convertit rien');
		$this->assertEquals($rows, [$this->getRow($eCompositionSpecies), $this->getRow($eCompositionSpeciesOther)], 'et ne renomme rien');

	}

	/**
	 * Le plan porte déjà l'espèce du référentiel : la ligne en devient une variante, au nom que la structure donnait à son
	 * espèce. L'espèce nue n'est pas touchée, livrée comme retirée.
	 */
	public function testBareInThePlan(): void {

		$eCompositionPlan = $this->createStarted();

		foreach([FALSE, TRUE] as $excluded) {

			$message = $excluded ? 'espèce nue retirée' : 'espèce nue livrée';

			$ePlantReference = $this->createReference();

			$ePlantCarrier = $this->createPlant('Porteuse, '.$message);
			$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);
			$eCompositionSpeciesBare = $this->add($eCompositionPlan, $ePlantCarrier);

			if($excluded) {
				$eCompositionSpeciesBare['plan'] = $eCompositionPlan;
				$eCompositionSpeciesBare['status'] = CompositionSpecies::EXCLUDED;
				CompositionSpeciesLib::exclude($eCompositionSpeciesBare);
			}

			$ePlant = $this->createPlant('Mon espèce, '.$message);
			$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
			$this->attach($ePlant, $ePlantReference, carrier: FALSE);

			$beforeBare = $this->getRow($eCompositionSpeciesBare);
			$before = $this->getRow($eCompositionSpecies);

			$this->assertEquals([$ePlantReference['id'], NULL, $excluded], [$beforeBare['plantReference'], $beforeBare['name'], $beforeBare['status'] === CompositionSpecies::EXCLUDED], $message.' : le plan porte l\'espèce nue');

			$this->assertEquals([$eCompositionSpecies['id']], array_keys(CompositionSpeciesLib::moveToReference($this->eStructure)), $message.' : la seule ligne convertie');

			$this->assertEquals($beforeBare, $this->getRow($eCompositionSpeciesBare), $message.' : elle n\'est pas touchée');
			$this->assertEquals(array_merge($before, ['plant' => NULL, 'plantReference' => $ePlantReference['id'], 'name' => $ePlant['name']]), $this->getRow($eCompositionSpecies), $message.' : la ligne en devient une variante, à son nom');

		}

	}

	/**
	 * Deux espèces de la structure renvoient à la même, que le plan ne porte pas : celle qui en porte le `fqn` devient
	 * l'espèce nue, même entrée la dernière dans le plan.
	 */
	public function testTwoPlantsWithoutBare(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlantSecond = $this->createPlant('Seconde du test');
		$eCompositionSpeciesSecond = $this->add($eCompositionPlan, $ePlantSecond);

		$ePlantCarrier = $this->createPlant('Porteuse du test');
		$eCompositionSpeciesCarrier = $this->add($eCompositionPlan, $ePlantCarrier);

		$ePlantReference = $this->createReference();
		$this->attach($ePlantSecond, $ePlantReference, carrier: FALSE);
		$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);

		CompositionSpeciesLib::moveToReference($this->eStructure);

		$this->assertEquals([[$ePlantReference['id'], NULL], [$ePlantReference['id'], 'Seconde du test']], [
			$this->getIdentity($eCompositionSpeciesCarrier),
			$this->getIdentity($eCompositionSpeciesSecond),
		], 'celle qui porte le `fqn` est l\'espèce nue, l\'autre sa variante');

	}

	/**
	 * Une ligne « selon la saison », sans fréquence, devient une variante, qui en veut une : « base » s'écrit, et aucune
	 * ligne des paniers déjà composés ne change. Recomposer les changerait, ce que le même plan montre ensuite.
	 */
	public function testWeeksDoNotMove(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlantReference = $this->createReference();
		$ePlantCarrier = $this->createPlant('Porteuse du test');
		$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);
		$this->add($eCompositionPlan, $ePlantCarrier);

		$ePlant = $this->createPlant('Mon espèce du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);

		$eCompositionSpecies['plan'] = $eCompositionPlan;
		$eCompositionSpecies['frequency'] = NULL;
		CompositionSpeciesLib::update($eCompositionSpecies, ['frequency']);

		$this->attach($ePlant, $ePlantReference, carrier: FALSE);

		$before = $this->getLines($eCompositionPlan);

		$this->assertTrue(count($before) > 100, 'les paniers sont composés');
		$this->assertEquals(NULL, $this->getRow($eCompositionSpecies)['frequency'], 'la fréquence est vide au départ');

		$moved = CompositionSpeciesLib::moveToReference($this->eStructure);

		$this->assertEquals(NULL, $moved[$eCompositionSpecies['id']]['frequency'], 'la conversion rend la fréquence vide d\'avant');
		$this->assertEquals([CompositionSpecies::BASE, 'Mon espèce du test'], [$this->getRow($eCompositionSpecies)['frequency'], $this->getRow($eCompositionSpecies)['name']], 'la variante prend la fréquence « base »');
		$this->assertEquals($before, $this->getLines($eCompositionPlan), 'aucune ligne de semaine ne change');

		$eCompositionPlan = $this->getPlan();
		$source = CompositionLib::getSourceByPlan($eCompositionPlan);
		CompositionLib::recomposePlan($eCompositionPlan, $source, $source['pricesPlan']);

		$this->assertTrue($before !== $this->getLines($eCompositionPlan), 'une recomposition les aurait changées, sans quoi le contrôle ne verrait rien');

	}

	/**
	 * Le rattachement d'une structure (`plant\PlantReferenceLib::spreadByStructure()`) convertit ses lignes de paniers dans le
	 * même passage, celles d'un rattachement d'avant comprises, et la simulation annonce les mêmes sans y toucher.
	 */
	public function testSpreadMovesTheLines(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlantBefore = $this->createPlant('Rattachée avant');
		$eCompositionSpeciesBefore = $this->add($eCompositionPlan, $ePlantBefore);
		$this->attach($ePlantBefore, $this->createReference(), carrier: TRUE);

		$ePlantReference = $this->createReference();
		$ePlant = $this->createPlant('Tagète du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);

		$eCompositionSpeciesOwn = $this->add($eCompositionPlan, $this->createPlant('Espèce propre du test'));

		$rows = fn(): array => array_map($this->getRow(...), [$eCompositionSpeciesBefore, $eCompositionSpecies, $eCompositionSpeciesOwn]);
		$before = $rows();

		$names = ['tagete du test' => $ePlantReference['fqn']];

		$simulated = \plant\PlantReferenceLib::spreadByStructure($this->eStructure, [], FALSE, $names);

		$this->assertEquals($before, $rows(), 'la simulation ne convertit rien');

		$report = \plant\PlantReferenceLib::spreadByStructure($this->eStructure, [], TRUE, $names);

		$this->assertEquals([NULL, NULL, $before[2]['plant']], array_column($rows(), 'plant'), 'les deux espèces rattachées passent au référentiel, pas la troisième');
		$this->assertEquals($ePlantReference['id'], $rows()[1]['plantReference']);

		$details = array_values(array_filter($report['details'], fn(string $detail) => str_contains($detail, 'ligne de paniers')));

		$this->assertEquals(2, count($details), 'le compte rendu dit les deux lignes');
		$this->assertTrue(in_array('structure '.$this->eStructure['id'].', ligne de paniers '.$eCompositionSpecies['id'].', espèce '.$ePlant['id'].', nom NULL, fréquence base', $details, TRUE), 'avec leurs valeurs d\'avant');

		sort($simulated['details']);
		sort($report['details']);

		$this->assertEquals($report, $simulated, 'la simulation avait annoncé les mêmes');

	}

	/**
	 * Renommée « Shiso », l'espèce renvoie à la périlla et sa ligne la suit dans le même enregistrement (`PlantLib::update()`).
	 * Le nom pris par une autre espèce refuse tout : ni référence, ni ligne déplacée.
	 */
	public function testARenameMovesTheLines(): void {

		$ePlantReference = \reference\Plant::model()->select(['id'])->whereFqn('perilla')->get();

		$this->assertTrue($ePlantReference->notEmpty(), 'le référentiel a la périlla');

		\plant\Plant::model()->whereStructure($this->eStructure)->whereName('Shiso')->delete();

		$eCompositionPlan = $this->createStarted();

		$ePlant = $this->createPlant('Chiso du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
		$eCompositionSpeciesOwn = $this->add($eCompositionPlan, $this->createPlant('Espèce propre du test'));

		// Une ligne à déplacer que ce renommage ne vise pas : un refus qui continuerait la déplacerait
		$ePlantWaiting = $this->createPlant('En attente du test');
		$eCompositionSpeciesWaiting = $this->add($eCompositionPlan, $ePlantWaiting);
		\plant\Plant::model()->update($ePlantWaiting, ['reference' => $ePlantReference]);

		$getRows = fn(): array => array_map($this->getRow(...), [$eCompositionSpecies, $eCompositionSpeciesOwn, $eCompositionSpeciesWaiting]);
		$getReference = fn(): ?int => \plant\Plant::model()->select(['reference'])->whereId($ePlant)->get()['reference']['id'] ?? NULL;

		$before = $getRows();

		$ePlantTaken = $this->createPlant('Shiso');

		$fw = new \FailWatch();

		$ePlant['name'] = 'Shiso';
		\plant\PlantLib::update($ePlant, ['name']);

		$this->assertEquals(['Plant::name.duplicate'], array_column($fw->get(), 1), 'le nom est pris');
		$this->assertEquals([$before, NULL], [$getRows(), $getReference()], 'le refus ne relie ni ne déplace rien');

		\plant\Plant::model()->delete($ePlantTaken);
		\plant\Plant::model()->update($ePlantWaiting, ['reference' => new \reference\Plant()]);

		// L'élément relu, comme le fait la page à chaque envoi
		$ePlantRead = \plant\Plant::model()->select(\plant\Plant::getSelection())->whereId($ePlant)->get();
		$ePlantRead['structure'] = $this->eStructure;
		$ePlantRead['name'] = 'Shiso';

		\plant\PlantLib::update($ePlantRead, ['name']);

		$rows = $getRows();

		$this->assertEquals([$ePlantReference['id'], NULL, $ePlantReference['id']], [$getReference(), $rows[0]['plant'], $rows[0]['plantReference']], 'l\'espèce et sa ligne vont à la périlla');
		$this->assertEquals(array_diff_key($before[0], ['plant' => 1, 'plantReference' => 1, 'name' => 1]), array_diff_key($rows[0], ['plant' => 1, 'plantReference' => 1, 'name' => 1]), 'les réglages de la ligne restent');
		$this->assertEquals($before[1], $rows[1], 'la ligne d\'une autre espèce ne bouge pas');

	}

	/** Une espèce nue garde sa fréquence vide : « selon la saison » se dit d'une espèce du référentiel. */
	public function testBareKeepsNoFrequency(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlant = $this->createPlant('Mon espèce du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
		CompositionSpecies::model()->update($eCompositionSpecies, ['frequency' => NULL]);

		$this->attach($ePlant, $this->createReference(), carrier: TRUE);

		CompositionSpeciesLib::moveToReference($this->eStructure);

		$row = $this->getRow($eCompositionSpecies);

		$this->assertEquals([NULL, NULL, NULL], [$row['plant'], $row['name'], $row['frequency']]);

	}

	/**
	 * Le nom d'une variante neuve est déjà pris dans le plan, une fois sous une autre casse et sans son accent, que
	 * l'index unique ne distingue pas : elle prend un numéro, le premier libre.
	 */
	public function testNameTaken(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlantReference = $this->createReference();
		$ePlantCarrier = $this->createPlant('Porteuse du test');
		$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);
		$this->add($eCompositionPlan, $ePlantCarrier);
		$this->add($eCompositionPlan, $ePlantCarrier, 'tagete du test');

		$ePlant = $this->createPlant('Tagète du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);

		// Une variante de l'espèce de la structure garde son nom, sauf quand l'espèce du référentiel en a une du même nom.
		$eCompositionSpeciesNamed = $this->add($eCompositionPlan, $ePlant, 'En bouquet');
		$this->add($eCompositionPlan, $ePlantCarrier, 'Séchée');
		$this->add($eCompositionPlan, $ePlantCarrier, 'Séchée 2');
		$eCompositionSpeciesNamedTaken = $this->add($eCompositionPlan, $ePlant, 'Séchée');

		$this->attach($ePlant, $ePlantReference, carrier: FALSE);

		CompositionSpeciesLib::moveToReference($this->eStructure);

		$this->assertEquals([$ePlantReference['id'], 'Tagète du test 2'], $this->getIdentity($eCompositionSpecies), 'le nom de l\'espèce, pris, prend un numéro');
		$this->assertEquals([$ePlantReference['id'], 'En bouquet'], $this->getIdentity($eCompositionSpeciesNamed), 'une variante nommée garde son nom');
		$this->assertEquals([$ePlantReference['id'], 'Séchée 3'], $this->getIdentity($eCompositionSpeciesNamedTaken), 'le numéro suivant quand le premier est pris');

	}

	/** Un nom aussi long que la colonne, déjà pris, se coupe pour porter son numéro, et n'arrête pas la structure. */
	public function testALongNameTaken(): void {

		$eCompositionPlan = $this->createStarted();
		$name = str_repeat('é', 255);

		$ePlantReference = $this->createReference();
		$ePlantCarrier = $this->createPlant('Porteuse du test');
		$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);
		$this->add($eCompositionPlan, $ePlantCarrier);
		$this->add($eCompositionPlan, $ePlantCarrier, $name);

		$ePlant = $this->createPlant($name);
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
		$this->attach($ePlant, $ePlantReference, carrier: FALSE);

		CompositionSpeciesLib::moveToReference($this->eStructure);

		$this->assertEquals([$ePlantReference['id'], str_repeat('é', 253).' 2'], $this->getIdentity($eCompositionSpecies));

	}

	/**
	 * Une espèce que les paniers servent ne se supprime pas, avant comme après la conversion, tant qu'une ligne vend un de
	 * ses produits ou que la structure n'a qu'elle pour l'espèce du référentiel. Sinon elle part, et la ligne reste au plan.
	 */
	public function testAPlantServedIsNotDeleted(): void {

		$eCompositionPlan = $this->createStarted();
		$ePlantReference = $this->createReference();

		$ePlant = $this->createPlant('Seconde du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
		$this->attach($ePlant, $ePlantReference, carrier: FALSE);

		$delete = function() use($ePlant): array {
			$fw = new \FailWatch();
			\plant\PlantLib::delete($ePlant);
			return array_column($fw->get(), 1);
		};

		$this->assertEquals(['Plant::deleteComposition'], $delete(), 'avant la conversion');

		CompositionSpeciesLib::moveToReference($this->eStructure);

		$this->assertEquals(['Plant::deleteComposition'], $delete(), 'convertie, seule espèce de la structure pour cette ligne');

		$ePlantCarrier = $this->createPlant('Porteuse du test');
		$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);

		$eProduct = $this->createProduct($ePlant);
		CompositionSpecies::model()->update($eCompositionSpecies, ['product' => $eProduct]);

		$this->assertEquals(['Plant::deleteComposition'], $delete(), 'une autre espèce porte la ligne, mais celle-ci en porte le produit');
		$this->assertTrue(\plant\Plant::model()->whereId($ePlant)->exists(), 'l\'espèce est toujours là');

		CompositionSpecies::model()->update($eCompositionSpecies, ['product' => $this->createProduct($ePlantCarrier, 'Produit de la porteuse')]);
		$before = $this->getRow($eCompositionSpecies);

		$this->assertEquals([], $delete(), 'la ligne ne dépend plus d\'elle');
		$this->assertFalse(\plant\Plant::model()->whereId($ePlant)->exists(), 'l\'espèce part');
		$this->assertEquals($before, $this->getRow($eCompositionSpecies), 'et la ligne reste au plan');

	}

	/** Une espèce de la structure sans référence ne bouge pas, à côté d'une autre qui se convertit. */
	public function testPlantWithoutReference(): void {

		$eCompositionPlan = $this->createStarted();

		$ePlantOwn = $this->createPlant('Espèce propre du test');
		$eCompositionSpeciesOwn = $this->add($eCompositionPlan, $ePlantOwn);

		$ePlant = $this->createPlant('Tagète du test');
		$eCompositionSpecies = $this->add($eCompositionPlan, $ePlant);
		$this->attach($ePlant, $this->createReference(), carrier: TRUE);

		$before = $this->getRow($eCompositionSpeciesOwn);

		$this->assertEquals([$eCompositionSpecies['id']], array_keys(CompositionSpeciesLib::moveToReference($this->eStructure)), 'seule l\'espèce rattachée se convertit');
		$this->assertEquals([$ePlantOwn['id'], $before], [$before['plant'], $this->getRow($eCompositionSpeciesOwn)], 'l\'espèce propre garde sa ligne');

	}

	/**
	 * Deux espèces de la structure renvoient à la même : les paniers et la bibliothèque de cultures lisent celle qui en
	 * porte le `fqn`, et non la plus ancienne, en activité ou non.
	 */
	public function testReadersFollowTheCarrier(): void {

		$eCompositionPlan = $this->createStarted();

		foreach([\plant\Plant::ACTIVE, \plant\Plant::INACTIVE] as $status) {

			$ePlantReference = $this->createReference(storage: 1);

			// Le nom de la seconde vient avant aussi : une lecture sans tri, par id ou par nom, la rendrait la première
			$ePlantSecond = $this->createPlant('Autre '.$status);
			$ePlantCarrier = $this->createPlant('Porteuse '.$status);

			$this->attach($ePlantSecond, $ePlantReference, carrier: FALSE);
			$this->attach($ePlantCarrier, $ePlantReference, carrier: TRUE);

			$eCompositionSpecies = $this->add($eCompositionPlan, $ePlantCarrier);

			\plant\Plant::model()->update($ePlantSecond, ['status' => $status, 'storage' => 7]);
			\plant\Plant::model()->update($ePlantCarrier, ['storage' => 2]);

			$this->assertTrue($ePlantSecond['id'] < $ePlantCarrier['id'], 'la seconde est la plus ancienne');

			$this->assertEquals([$ePlantCarrier['id'], $ePlantSecond['id']], array_values(CompositionLib::getPlantsStructure($this->eStructure, [$ePlantReference['id']])->getIds()), 'seconde '.$status.' : les deux se lisent, la porteuse d\'abord');

			$storage = CompositionLib::getStorage($this->eStructure, [$ePlantReference['id']])[$ePlantReference['id']];

			$this->assertEquals([2, $ePlantCarrier['id']], [$storage['weeks'], $storage['plant']['id']], 'seconde '.$status.' : la conservation des paniers est celle de la porteuse');
			$this->assertEquals($ePlantCarrier['id'], CompositionSpeciesLib::getPlantStructureId($eCompositionPlan, $eCompositionSpecies['id']), 'seconde '.$status.' : le « + » du rang choisit la porteuse');
			$this->assertEquals($ePlantCarrier['id'], \plant\CommunityLib::getPlantByStructure($this->eStructure, $ePlantReference)['id'], 'seconde '.$status.' : la bibliothèque de cultures ouvre la porteuse');

		}

	}

	/**
	 * Le plan que le départ écrit pour F1, sur la saison de la communauté et sans climat.
	 */
	private function createStarted(): CompositionPlan {

		if($this->eStructure->empty()) {
			throw new \Exception('F1 a un plan de paniers : le contrôle ne verrait rien');
		}

		\structure\StructureLib::connectDatabase($this->eStructure, migrate: FALSE);

		$eCompositionPlan = CompositionPlanLib::getForStart($this->eStructure, self::SEASON);
		$eCompositionPlan['weeks'] = range(10, 40);
		$eCompositionPlan['reference'] = CompositionPlan::COMMUNITY;
		$eCompositionPlan['climate'] = NULL;
		$eCompositionPlan['cCompositionFormula']->first()->merge(['name' => 'Le panier', 'price' => 18.0, 'baskets' => 10]);

		CompositionPlanLib::create($eCompositionPlan);

		return $this->getPlan();

	}

	private function getPlan(): CompositionPlan {

		$eCompositionPlan = CompositionPlanLib::getByStructure($this->eStructure);
		$eCompositionPlan['structure'] = $this->eStructure;

		return $eCompositionPlan;

	}

	private function createPlant(string $name): \plant\Plant {

		// Sans `build()`, qui aurait vérifié un nom et un cycle saisis : le nom est libre dans F1, le cycle est une constante du schéma.
		$ePlant = new \plant\Plant([
			'structure' => $this->eStructure,
			'name' => $name,
			'cycle' => \plant\Plant::ANNUAL,
		]);

		\plant\PlantLib::create($ePlant);

		return $ePlant;

	}

	private function createReference(?int $storage = 0): \reference\Plant {

		$name = 'Espèce commune du test '.uniqid();

		// Sans `build()` : aucun écran ne saisit une espèce du référentiel.
		$ePlantReference = new \reference\Plant([
			'name' => $name,
			'fqn' => toFqn($name),
			'storage' => $storage,
			'cycle' => \reference\Plant::ANNUAL,
		]);

		\reference\PlantLib::create($ePlantReference);

		return $ePlantReference;

	}

	/**
	 * Rattache l'espèce de la structure à celle du référentiel, comme la migration le fait : aucun écran ne le permet.
	 * `$carrier` dit qu'elle en porte aussi le `fqn`.
	 */
	private function attach(\plant\Plant $ePlant, \reference\Plant $ePlantReference, bool $carrier): void {

		\plant\Plant::model()->update($ePlant, [
			'reference' => $ePlantReference,
			'fqn' => $carrier ? $ePlantReference['fqn'] : NULL,
		]);

	}

	/**
	 * L'espèce de la structure entre dans le plan par les appels de `composition:doAddSpecies`, un demi-kilo à 6 € des
	 * semaines 20 à 38. `$name` ajoute une variante de l'espèce que le plan livre déjà.
	 */
	private function add(CompositionPlan $eCompositionPlan, \plant\Plant $ePlant, ?string $name = NULL): CompositionSpecies {

		$eCompositionSpecies = CompositionSpeciesLib::getForAdd($eCompositionPlan, $ePlant['id'], $name);

		$fw = new \FailWatch();

		if($name !== NULL) {
			$eCompositionSpecies->build(['name'], ['name' => $name]);
		}

		$eCompositionSpecies->build(['unit', 'quantityBasket', 'price'], ['unit' => (string)$this->getUnit()['id'], 'quantityBasket' => '0.5', 'price' => '6']);
		$eCompositionSpecies->build(['status', 'windowWeeks'], ['status' => CompositionSpecies::CUSTOM, 'windowWeeks' => [['20', '38']]]);

		$this->assertEquals([], array_column($fw->get(), 1), $ePlant['name'].' s\'ajoute au plan');

		CompositionSpeciesLib::add($eCompositionSpecies, FALSE);

		return CompositionSpecies::model()
			->select(CompositionSpecies::getSelection())
			->whereId($eCompositionSpecies['id'])
			->get();

	}

	private function createProduct(\plant\Plant $ePlant, string $name = 'Produit du test des paniers'): \product\Product {

		// Sans `build()`, qui aurait vérifié la saisie de la fiche : le cas ne lit que l'espèce, l'unité et l'état du produit.
		$eProduct = new \product\Product([
			'structure' => $this->eStructure,
			'status' => \product\Product::ACTIVE,
			'profile' => \product\Product::PLANT,
			'name' => $name,
			'plant' => $ePlant,
			'unit' => $this->getUnit(),
			'duplicateOf' => new \product\Product(),
			'vat' => 2,
			'organic' => \product\Product::NO,
			'qualities' => new \Set([]),
			'private' => TRUE,
			'privatePrice' => 6.0,
			'pro' => FALSE,
			'proPrice' => NULL,
		]);

		\product\ProductLib::create($eProduct);

		return $eProduct;

	}

	private function getUnit(): \product\Unit {

		return \product\Unit::model()
			->select(['id', 'fqn'])
			->whereFqn('kg')
			->whereStructure(NULL)
			->get();

	}

	/** Les produits que la page « Mettre en vente » retient pour la ligne, par son id. */
	private function getProductsRetained(CompositionPlan $eCompositionPlan, CompositionSpecies $eCompositionSpecies): array {

		$cCompositionSpecies = CompositionSpeciesLib::getByPlan($eCompositionPlan)
			->find(fn(CompositionSpecies $eCompositionSpeciesFound) => $eCompositionSpeciesFound->is($eCompositionSpecies));

		return array_map(fn(array $retained) => $retained['product'], CompositionSaleLib::getRetained($this->eStructure, $cCompositionSpecies));

	}

	/** Toutes les colonnes de la ligne, relues en base, un élément réduit à son id. */
	private function getRow(CompositionSpecies $eCompositionSpecies): array {

		$eCompositionSpeciesWritten = CompositionSpecies::model()
			->select(CompositionSpeciesElement::getSelection())
			->whereId($eCompositionSpecies['id'])
			->get();

		return array_map(fn(mixed $value) => ($value instanceof \Element) ? ($value->empty() ? NULL : $value['id']) : $value, $eCompositionSpeciesWritten->getArrayCopy());

	}

	private function getIdentity(CompositionSpecies $eCompositionSpecies): array {

		$row = $this->getRow($eCompositionSpecies);

		return [$row['plantReference'], $row['name']];

	}

	/** Les lignes de toutes les semaines du plan, relues en base. */
	private function getLines(CompositionPlan $eCompositionPlan): array {

		return CompositionLine::model()
			->select([
				'id',
				'week' => new \Sql('m1.week', 'int'),
				'species' => new \Sql('m1.species', 'int'),
				'unit' => new \Sql('m1.unit', 'int'),
				'quantity', 'quantityProposed', 'unitPrice', 'origin',
			])
			->join(CompositionSpecies::model(), 'm1.species = m2.id')
			->where('m2.plan', $eCompositionPlan)
			->sort(['m1.id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(CompositionLine $eCompositionLine) => $eCompositionLine->getArrayCopy());

	}

}
?>
