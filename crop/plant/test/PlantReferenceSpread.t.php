<?php
namespace plant;

/**
 * Une fournée d'espèces entre au référentiel puis dans les structures (`PlantReferenceLib`), comme les fruits de
 * `migration/2026-11-30-bibliotheque-fruits.php` :
 *
 * - un nom saisi se rattache à l'espèce qu'il nomme, et un nom qui porte un autre mot reste tel quel ;
 * - un nom entier désigne son espèce, même quand un de ses mots en nomme une autre ;
 * - les familles et les espèces ne se créent qu'une fois, et aucune espèce quand une famille manque ;
 * - une espèce porte les autres noms, la conservation, la culture du ministère et les usages que la fournée lui donne ;
 * - une structure reçoit le rattachement et la copie une fois, et rejouer n'y change rien ;
 * - de plusieurs espèces saisies pour une même, une seule en porte le `fqn`, et les autres n'en reçoivent que la
 *   référence, comme un nom de `PlantReferenceLib::NAMES`, même sans l'espèce qu'il désigne ;
 * - celles qui n'en reçoivent que la référence prennent aussi sa famille quand elles n'en ont pas, même reliées plus tôt ;
 * - la copie d'une espèce gagne les autres noms que le référentiel a reçus depuis, sans en perdre ;
 * - une espèce rattachée prend la famille du référentiel, remplit ce qu'elle a de vide et garde le reste ;
 * - la copie est celle qu'une structure neuve reçoit ;
 * - une structure dont le rattachement s'arrête en route reste telle qu'avant.
 *
 * Les lignes de paniers d'une espèce rattachée se testent avec les paniers (`CompositionSpeciesReferenceTest`).
 *
 * Le décor vit dans la transaction : une fournée à fqn aléatoires, et une structure du décor, servie par une
 * carotte posée au besoin.
 *
 * Lancement : dev/test package=plant file=PlantReferenceSpread
 */
class PlantReferenceSpreadTest extends PlantFixtureTest {

	public function testFruitsMatchTheirNamesOnly(): void {

		$plants = PlantReferenceLib::getFruits();

		$expected = [
			'Orange' => 'orange',
			'oranges' => 'orange',
			'Citronnier' => 'citron',
			'Clémentine' => 'clementine',
			'Pamplemousse' => 'pomelo',
			'Pomelos' => 'pomelo',
			'Kaki' => 'kaki',
			'Amandier' => 'amande',
			'Grenadier' => 'grenade',
		];

		foreach($expected as $name => $fqn) {
			$this->assertEquals(['fqn' => $fqn, 'blocked' => NULL], PlantReferenceLib::match($name, $plants), '« '.$name.' » se rattache à '.$fqn);
		}

		$falseFriends = [
			'carotte orange' => 'carotte',
			'Thym citron' => 'thym',
			'Basilic citron' => 'basilic',
			'Oranger du Mexique' => 'du, mexique',
			'Orange citron' => 'citron + orange',
		];

		foreach($falseFriends as $name => $blocked) {
			$this->assertEquals(['fqn' => NULL, 'blocked' => $blocked], PlantReferenceLib::match($name, $plants), '« '.$name.' » ne se rattache pas');
		}

		$this->assertEquals(['fqn' => NULL, 'blocked' => NULL], PlantReferenceLib::match('Carotte', $plants), 'un nom sans fruit n\'est pas un candidat');

	}

	public function testACompleteNameWinsOverItsWords(): void {

		$plants = [
			'tagete' => ['names' => ['tagete', 'oeillet d inde', 'rose d inde'], 'accepted' => []],
			'oeillet' => ['names' => ['oeillet', 'oeillets'], 'accepted' => []],
			'rose' => ['names' => ['rose', 'roses'], 'accepted' => ['de', 'provins']],
		];

		$expected = [
			'Œillet d\'Inde' => 'tagete',
			'oeillet d’inde' => 'tagete',
			'Rose d\'Inde' => 'tagete',
			'Œillet' => 'oeillet',
			'Rose de Provins' => 'rose',
		];

		foreach($expected as $name => $fqn) {
			$this->assertEquals(['fqn' => $fqn, 'blocked' => NULL], PlantReferenceLib::match($name, $plants), '« '.$name.' » se rattache à '.$fqn);
		}

		$refused = [
			'Rose d\'Inde naine' => 'd, inde, naine',
			'Rose tagète' => 'tagete + rose',
			'Radis rose' => 'radis',
		];

		foreach($refused as $name => $blocked) {
			$this->assertEquals(['fqn' => NULL, 'blocked' => $blocked], PlantReferenceLib::match($name, $plants), '« '.$name.' » ne se rattache pas');
		}

	}

	public function testPlantCarriesWhatTheBatchGives(): void {

		[$families, $plants] = $this->getBatch();
		[$fqnFull, $fqnBare] = array_keys($plants);

		$plants[$fqnFull] = [
			'aliases' => 'Œillet du décor, Oeillet du décor',
			'storage' => 12,
			'oepp' => 69001,
			'usages' => ['usageFlower', 'usageAromatic'],
		] + $plants[$fqnFull];

		PlantReferenceLib::createFamilies($families, TRUE);
		PlantReferenceLib::createPlants($plants, TRUE);

		$properties = ['aliases', 'storage', 'oepp', ...PlantReferenceLib::USAGES];

		$read = fn(string $fqn): array => \reference\Plant::model()
			->select($properties)
			->whereFqn($fqn)
			->get()
			->extracts($properties);

		$usages = array_fill_keys(PlantReferenceLib::USAGES, FALSE);

		$this->assertEquals(['aliases' => 'Œillet du décor, Oeillet du décor', 'storage' => 12, 'oepp' => 69001] + array_merge($usages, ['usageFlower' => TRUE, 'usageAromatic' => TRUE]), $read($fqnFull), 'ce que la fournée donne');
		$this->assertEquals(['aliases' => NULL, 'storage' => 0, 'oepp' => NULL] + array_merge($usages, ['usageFruit' => TRUE]), $read($fqnBare), 'ce qu\'elle ne donne pas reste vide');

	}

	public function testAnUnknownFamilyStopsTheBatch(): void {

		[$families, $plants] = $this->getBatch();

		// La seconde famille manque : la première espèce aurait la sienne
		PlantReferenceLib::createFamilies(array_slice($families, 0, 1), TRUE);

		$message = NULL;

		try {
			PlantReferenceLib::createPlants($plants, TRUE);
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertEquals('Famille '.array_key_last($families).' introuvable', $message);
		$this->assertEquals(0, \reference\Plant::model()->whereFqn('IN', array_keys($plants))->count(), 'aucune espèce de la fournée n\'est créée');

	}

	/** Une base en retard ne porte pas toutes les colonnes que le module déclare : la lecture d'une famille ne nomme que son id. */
	public function testAFamilyIsReadByItsId(): void {

		[$families, $plants] = $this->getBatch();

		PlantReferenceLib::createFamilies($families, TRUE);

		$queries = array_values(array_filter(
			\Database::capture(fn() => PlantReferenceLib::createPlants($plants, TRUE)),
			fn(string $query) => str_contains($query, 'referencePlantFamily')
		));

		$this->assertEquals(2, count($queries), 'une lecture par famille');

		foreach($queries as $query) {
			$this->assertFalse(str_contains(strstr($query, 'FROM', TRUE), 'name'), 'le nom de la famille n\'est pas lu : '.$query);
		}

	}

	public function testAPlantReceivesEveryUsage(): void {

		[$families, $plants] = $this->getBatch();
		[$fqnTyped, $fqnCopied] = array_keys($plants);

		$plants[$fqnTyped]['usages'] = ['usageFlower', 'usageAromatic'];
		$plants[$fqnCopied]['usages'] = ['usageVegetable', 'usageField'];

		$this->serve();
		$this->createOwned(ucfirst($plants[$fqnTyped]['names'][0]));

		PlantReferenceLib::createFamilies($families, TRUE);
		$plants = PlantReferenceLib::createPlants($plants, TRUE);

		PlantReferenceLib::spread($plants, new \Collection([$this->eStructure]), TRUE);

		foreach([$fqnTyped => 'rattachée', $fqnCopied => 'copiée'] as $fqn => $origin) {

			$usages = Plant::model()
				->select(PlantReferenceLib::USAGES)
				->whereStructure($this->eStructure)
				->whereFqn($fqn)
				->get()
				->extracts(PlantReferenceLib::USAGES);

			$this->assertEquals($plants[$fqn]['usages'], array_keys(array_filter($usages)), 'les deux usages de l\'espèce '.$origin);

		}

	}

	public function testFamiliesAndPlantsAreCreatedOnce(): void {

		[$families, $plants] = $this->getBatch();

		$this->assertEquals(array_fill_keys(array_keys($families), 'missing'), PlantReferenceLib::createFamilies($families, FALSE), 'la simulation n\'écrit rien');
		$this->assertEquals(array_fill_keys(array_keys($families), 'created'), PlantReferenceLib::createFamilies($families, TRUE), 'les familles sont créées');
		$this->assertEquals(array_fill_keys(array_keys($families), 'existing'), PlantReferenceLib::createFamilies($families, TRUE), 'puis retrouvées');

		$this->assertEquals(['created'], array_values(array_unique(array_column(PlantReferenceLib::createPlants($plants, TRUE), 'state'))), 'les espèces sont créées');

		$plantsAgain = PlantReferenceLib::createPlants($plants, TRUE);

		$this->assertEquals(['existing'], array_values(array_unique(array_column($plantsAgain, 'state'))), 'puis retrouvées');
		$this->assertEquals(count($plants), \reference\Plant::model()->whereFqn('IN', array_keys($plants))->count(), 'une ligne par espèce');

		$ePlantReference = \reference\Plant::model()
			->select(['organ', 'storage', 'cycle', 'usageFruit', 'family' => ['fqn']])
			->whereFqn(array_key_first($plants))
			->get();

		$this->assertEquals([\reference\Plant::FRUIT, 0, \reference\Plant::PERENNIAL, TRUE, array_key_first($families)], [$ePlantReference['organ'], $ePlantReference['storage'], $ePlantReference['cycle'], $ePlantReference['usageFruit'], $ePlantReference['family']['fqn']], 'le modèle porte les valeurs de la fournée');

	}

	public function testSpreadAttachesThenCopiesOnce(): void {

		[$families, $plants] = $this->getBatch();
		[$fqnTyped, $fqnCopied] = array_keys($plants);

		$this->serve();

		$ePlantTyped = $this->createOwned(ucfirst($plants[$fqnTyped]['names'][0]));
		$ePlantFalseFriend = $this->createOwned('Carotte '.$plants[$fqnTyped]['names'][0]);

		PlantReferenceLib::createFamilies($families, TRUE);
		$plants = PlantReferenceLib::createPlants($plants, TRUE);

		$cStructure = new \Collection([$this->eStructure]);

		$report = PlantReferenceLib::spread($plants, $cStructure, TRUE);

		$this->assertEquals([$ePlantTyped['name'] => 1], $report['attached'][$fqnTyped], 'le nom saisi est rattaché');
		$this->assertEquals('carotte', $report['blocked'][$ePlantFalseFriend['name']], 'le faux ami est écarté');
		$this->assertEquals([$fqnTyped => 0, $fqnCopied => 1], $report['created'], 'seule l\'espèce absente est copiée');

		$ePlantTypedAfter = Plant::model()
			->select(['fqn', 'reference', 'family', 'usageFruit'])
			->whereId($ePlantTyped)
			->get();

		$this->assertEquals($fqnTyped, $ePlantTypedAfter['fqn']);
		$this->assertTrue($ePlantTypedAfter['reference']->is($plants[$fqnTyped]['ePlant']), 'rattachée au modèle');
		$this->assertTrue($ePlantTypedAfter['family']->is($plants[$fqnTyped]['ePlant']['family']), 'la famille manquante vient du modèle');
		$this->assertTrue($ePlantTypedAfter['usageFruit'], 'l\'usage manquant vient de la fournée');

		$this->assertEquals(NULL, Plant::model()->select(['fqn'])->whereId($ePlantFalseFriend)->get()['fqn'], 'le faux ami reste tel quel');

		$ePlantCopy = Plant::model()
			->select(['name', 'reference', 'organ'])
			->whereStructure($this->eStructure)
			->whereFqn($fqnCopied)
			->get();

		$this->assertEquals([$plants[$fqnCopied]['name'], Plant::FRUIT], [$ePlantCopy['name'], $ePlantCopy['organ']]);
		$this->assertTrue($ePlantCopy['reference']->is($plants[$fqnCopied]['ePlant']), 'la copie pend du modèle');

		$countBefore = Plant::model()->whereStructure($this->eStructure)->count();

		$reportAgain = PlantReferenceLib::spread($plants, $cStructure, TRUE);

		$this->assertEquals(array_fill_keys(array_keys($plants), []), $reportAgain['attached'], 'rejouer ne rattache rien');
		$this->assertEquals(array_fill_keys(array_keys($plants), 0), $reportAgain['created'], 'rejouer ne copie rien');
		$this->assertEquals($countBefore, Plant::model()->whereStructure($this->eStructure)->count(), 'rejouer n\'ajoute aucune espèce');
		$this->assertEquals([], $reportAgain['doubles'], 'aucune espèce en double');

	}

	/**
	 * Quatre noms saisis pour deux espèces : l'espèce en activité passe devant celle du nom exact, qui passe devant la
	 * plus ancienne. Les autres ne reçoivent que la référence, et un second passage ne change rien.
	 */
	public function testOnePlantCarriesTheFqn(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch();

		$ePlantInactive = $this->createOwned($plants[$fqnA]['name'], ['status' => Plant::INACTIVE]);
		$ePlantActive = $this->createOwned($plants[$fqnA]['names'][1]);
		$ePlantOlder = $this->createOwned($plants[$fqnB]['names'][1]);
		$ePlantExact = $this->createOwned($plants[$fqnB]['name']);

		$inactiveBefore = $this->getRow($ePlantInactive);
		$olderBefore = $this->getRow($ePlantOlder);

		PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$this->assertEquals([NULL, $fqnA, NULL, $fqnB], array_map(fn(Plant $ePlant) => $this->getRow($ePlant)['fqn'], [$ePlantInactive, $ePlantActive, $ePlantOlder, $ePlantExact]), 'celle en activité, puis celle du nom exact');

		$this->assertEquals(array_merge($inactiveBefore, ['reference' => $plants[$fqnA]['ePlant']['id'], 'family' => $plants[$fqnA]['ePlant']['family']['id']]), $this->getRow($ePlantInactive), 'la désactivée ne reçoit que la référence et la famille');
		$this->assertEquals(array_merge($olderBefore, ['reference' => $plants[$fqnB]['ePlant']['id'], 'family' => $plants[$fqnB]['ePlant']['family']['id']]), $this->getRow($ePlantOlder), 'l\'autre aussi');

		$rows = array_map($this->getRow(...), [$ePlantInactive, $ePlantActive, $ePlantOlder, $ePlantExact]);

		// Saisie depuis le premier passage : la copie est déjà portée
		$ePlantLate = $this->createOwned(strtoupper($plants[$fqnA]['names'][0]).' vivace');

		$report = PlantReferenceLib::spreadByStructure($this->eStructure, array_replace_recursive($plants, [$fqnA => ['accepted' => ['vivace']]]), TRUE);

		$this->assertEquals([NULL, $plants[$fqnA]['ePlant']['id']], [$this->getRow($ePlantLate)['fqn'], $this->getRow($ePlantLate)['reference']], 'une espèce saisie à côté de celle qui porte déjà le fqn n\'en reçoit que la référence');
		$this->assertEquals($rows, array_map($this->getRow(...), [$ePlantInactive, $ePlantActive, $ePlantOlder, $ePlantExact]), 'les quatre autres ne changent plus');
		$this->assertEquals([], $report['doubles'], 'aucun fqn en double');

	}

	/**
	 * L'espèce rattachée prend la famille du référentiel à la place de la sienne, garde tout ce que la structure a choisi, et
	 * ne remplit que ce qui est vide.
	 */
	public function testACarrierKeepsWhatItsStructureChose(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch();

		$chosen = [
			'family' => $plants[$fqnB]['ePlant']['family'],
			'color' => '#123456',
			'organ' => Plant::LEAF,
			'usageFlower' => TRUE,
			'vignette' => str_repeat('a', 30),
			'storage' => 4,
			'crateWeight' => 2.5,
			'plantsSafetyMargin' => 7,
		];

		$ePlantChosen = $this->createOwned($plants[$fqnA]['names'][1], $chosen);
		$ePlantEmpty = $this->createOwned($plants[$fqnB]['names'][1]);

		$chosenBefore = $this->getRow($ePlantChosen);
		$emptyBefore = $this->getRow($ePlantEmpty);

		$this->assertEquals([NULL, NULL, PlantReferenceLib::COLOR_DEFAULT, FALSE], [$emptyBefore['family'], $emptyBefore['organ'], $emptyBefore['color'], $emptyBefore['usageFruit']], 'la seconde n\'a rien de renseigné');

		$report = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$this->assertEquals(array_merge($chosenBefore, [
			'fqn' => $fqnA,
			'reference' => $plants[$fqnA]['ePlant']['id'],
			'family' => $plants[$fqnA]['ePlant']['family']['id'],
			'aliases' => $plants[$fqnA]['name'],
		]), $this->getRow($ePlantChosen), 'la famille change, l\'ancien nom de l\'espèce s\'ajoute aux autres noms, et le reste ne bouge pas');

		$this->assertEquals(array_merge($emptyBefore, [
			'fqn' => $fqnB,
			'reference' => $plants[$fqnB]['ePlant']['id'],
			'family' => $plants[$fqnB]['ePlant']['family']['id'],
			'aliases' => $plants[$fqnB]['name'],
			'color' => '#d9a766',
			'organ' => Plant::FRUIT,
			'usageFruit' => TRUE,
			'productions' => $this->getProductionIds(['arboriculture', 'vigne']),
		]), $this->getRow($ePlantEmpty), 'ce qui était vide se remplit');

		$this->assertTrue(in_array('structure '.$this->eStructure['id'].', espèce '.$ePlantChosen['id'].' « '.$ePlantChosen['name'].' » porte '.$fqnA.', avant : family '.$chosenBefore['family'].', aliases NULL, photo gardée', $report['details'], TRUE), 'le compte rendu dit la famille d\'avant et la photo gardée');

	}

	/** L'espèce garde ses autres noms, prend celui du référentiel et les siens, sans son propre nom ni deux fois le même. */
	public function testACarrierReceivesTheOtherNames(): void {

		[$fqnA, , $plants] = $this->createBatch(['aliases' => 'Œillet du décor, Oeillet du décor, Mon nom']);

		$ePlant = $this->createOwned('oeillet du décor', ['aliases' => 'Mon nom']);
		$plants[$fqnA]['names'][] = 'oeillet du decor';

		PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$row = $this->getRow($ePlant);

		$this->assertEquals([$fqnA, 'Mon nom, '.$plants[$fqnA]['name'].', Œillet du décor'], [$row['fqn'], $row['aliases']]);

	}

	/** Des autres noms qui ne tiendraient plus dans la colonne ne s'ajoutent pas, et n'arrêtent pas la structure. */
	public function testOtherNamesStopAtTheColumn(): void {

		[$fqnA, , $plants] = $this->createBatch(['aliases' => 'Court']);

		$aliases = str_repeat('é', 246);
		$ePlant = $this->createOwned($plants[$fqnA]['names'][1], ['aliases' => $aliases]);

		PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$this->assertEquals($aliases.', Court', $this->getRow($ePlant)['aliases'], 'le nom de l\'espèce ne tient pas, le suivant tient');

	}

	/**
	 * Un nom qui désigne une espèce que le référentiel avait déjà n'en reçoit que la référence, et la famille s'il lui en
	 * manque une, que la structure ait l'espèce ou non, et l'espèce ne se copie pas chez elle. Le même nom dans un nom plus
	 * long ne désigne rien.
	 */
	public function testAKnownNameOnlyRefersToItsPlant(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch();
		$this->serve();

		$names = ['radicchio du decor' => $fqnA, 'echalion du decor' => $fqnB];

		$ePlantCarrier = $this->createOwned('Porteuse du décor '.uniqid(), ['fqn' => $fqnB, 'reference' => $plants[$fqnB]['ePlant']]);
		$ePlantAbsent = $this->createOwned('Radicchio du décor');
		$ePlantPresent = $this->createOwned('Échalion du décor', ['family' => $this->getFamily()]);
		$ePlantLonger = $this->createOwned('Radicchio du décor rouge');

		$before = array_map($this->getRow(...), [$ePlantAbsent, $ePlantPresent, $ePlantLonger, $ePlantCarrier]);

		$report = PlantReferenceLib::spreadByStructure($this->eStructure, [], TRUE, $names);

		$this->assertEquals([
			array_merge($before[0], ['reference' => $plants[$fqnA]['ePlant']['id'], 'family' => $plants[$fqnA]['ePlant']['family']['id']]),
			array_merge($before[1], ['reference' => $plants[$fqnB]['ePlant']['id']]),
			$before[2],
			$before[3],
		], array_map($this->getRow(...), [$ePlantAbsent, $ePlantPresent, $ePlantLonger, $ePlantCarrier]), 'la référence, la famille du premier qui n\'en avait pas, et rien sur les deux autres');

		$this->assertFalse(Plant::model()->whereStructure($this->eStructure)->whereFqn($fqnA)->exists(), 'l\'espèce que la structure n\'a pas ne se copie pas');
		$this->assertEquals([$fqnA => ['Radicchio du décor' => 1], $fqnB => ['Échalion du décor' => 1]], $report['attached']);
		$this->assertEquals([
			'structure '.$this->eStructure['id'].', espèce '.$ePlantAbsent['id'].' « Radicchio du décor » renvoie à '.$fqnA.', avant : family NULL',
			'structure '.$this->eStructure['id'].', espèce '.$ePlantPresent['id'].' « Échalion du décor » renvoie à '.$fqnB,
		], array_values(array_filter($report['details'], fn(string $detail) => str_contains($detail, 'du décor » renvoie'))), 'le compte rendu dit la famille remplie');

	}

	/**
	 * Reliée par une migration qui ne donnait pas la famille, une espèce la reçoit au passage suivant. Une famille saisie, la
	 * copie du référentiel et une espèce sans référence gardent la leur, vide comprise.
	 */
	public function testAnOlderLinkReceivesItsFamily(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch();

		$ePlantReference = $plants[$fqnA]['ePlant'];
		$suffix = uniqid();

		$ePlantOlder = $this->createOwned('Reliée '.$suffix, ['reference' => $ePlantReference]);
		$ePlantTyped = $this->createOwned('Reliée avec famille '.$suffix, ['reference' => $ePlantReference, 'family' => $this->getFamily()]);
		$ePlantCopy = $this->createOwned('Copie '.$suffix, ['reference' => $plants[$fqnB]['ePlant'], 'fqn' => $fqnB]);
		$ePlantOwn = $this->createOwned('Propre '.$suffix);

		// Une espèce que le référentiel n'a plus : le passage ne s'y arrête pas
		$ePlantLost = $this->createOwned('Perdue '.$suffix, ['reference' => new \reference\Plant(['id' => 99999999])]);

		$getRows = fn(): array => array_map($this->getRow(...), [$ePlantOlder, $ePlantTyped, $ePlantCopy, $ePlantOwn, $ePlantLost]);
		$before = $getRows();
		$detail = 'structure '.$this->eStructure['id'].', espèce '.$ePlantOlder['id'].' « '.$ePlantOlder['name'].' » prend la famille de '.$fqnA.', avant : family NULL';

		$simulated = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, FALSE);

		$this->assertEquals([$before, TRUE], [$getRows(), in_array($detail, $simulated['details'], TRUE)], 'la simulation l\'annonce sans l\'écrire');

		$report = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$expected = $before;
		$expected[0]['family'] = $ePlantReference['family']['id'];

		$this->assertEquals([$expected, TRUE], [$getRows(), in_array($detail, $report['details'], TRUE)]);

	}

	/** La structure cherche dans sa copie : elle y gagne les autres noms du référentiel, et garde les siens. */
	public function testACopyGainsTheOtherNames(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch(['aliases' => 'Autre nom du décor, Œillet du décor']);

		$ePlantCopy = $this->createOwned($plants[$fqnA]['name'], ['fqn' => $fqnA, 'reference' => $plants[$fqnA]['ePlant'], 'aliases' => 'œillet du décor, Mon nom']);
		$ePlantSecond = $this->createOwned('Seconde du décor '.uniqid(), ['reference' => $plants[$fqnA]['ePlant']]);
		$ePlantOther = $this->createOwned($plants[$fqnB]['name'], ['fqn' => $fqnB, 'reference' => $plants[$fqnB]['ePlant'], 'aliases' => 'Le sien']);

		$getRows = fn(): array => array_map($this->getRow(...), [$ePlantCopy, $ePlantSecond, $ePlantOther]);

		$expected = $getRows();
		$expected[0]['aliases'] = 'œillet du décor, Mon nom, Autre nom du décor';

		foreach(['au premier passage', 'au second'] as $label) {
			PlantReferenceLib::fillAliases($this->eStructure, [$fqnA, $fqnB]);
			$this->assertEquals($expected, $getRows(), $label.', la copie gagne le nom qui lui manque, et ni la seconde espèce ni celle dont le référentiel n\'a pas d\'autre nom ne bougent');
		}

		$this->assertEquals([$ePlantCopy['id']], array_values(PlantLib::getFromQuery('autre nom du decor', $this->eStructure, properties: ['id', 'name'])->getColumn('id')), 'elle se trouve par ce nom');

	}

	/** Les noms acceptés s'écrivent comme ils se comparent, et chacun désigne une espèce du référentiel. */
	public function testAcceptedNames(): void {

		$this->assertEquals(79, count(PlantReferenceLib::NAMES));

		foreach(PlantReferenceLib::NAMES as $name => $fqn) {
			$this->assertEquals($name, toFqn($name, ' '), '« '.$name.' » se compare en minuscules et sans accents');
		}

		$fqns = array_values(array_unique(PlantReferenceLib::NAMES));
		sort($fqns);

		$fqnsRead = \reference\Plant::model()->whereFqn('IN', $fqns)->getColumn('fqn');
		sort($fqnsRead);

		$this->assertEquals($fqns, $fqnsRead, 'les espèces désignées sont au référentiel');

	}

	/** Un nom qui relie une espèce saisie ne mène qu'à une espèce, et n'est le nom d'aucune autre du référentiel. */
	public function testANameDesignatesOnePlant(): void {

		$fqnsByName = array_map(fn(string $fqn) => [$fqn], PlantReferenceLib::NAMES);

		foreach(PlantReferenceLib::getSpecies() + PlantReferenceLib::getFruits() as $fqn => $plant) {
			foreach($plant['names'] as $name) {
				$fqnsByName[$name][] = $fqn;
			}
		}

		$this->assertTrue(count($fqnsByName) > count(PlantReferenceLib::NAMES), 'les noms des fournées sont lus');
		$this->assertEquals([], array_filter($fqnsByName, fn(array $fqns) => count($fqns) > 1), 'un nom désigne deux espèces');

		$others = [];

		foreach(\reference\Plant::model()->select(['fqn', 'name'])->getCollection() as $ePlantReference) {

			$name = toFqn($ePlantReference['name'], ' ');

			if(array_key_exists($name, $fqnsByName) and $fqnsByName[$name] !== [$ePlantReference['fqn']]) {
				$others[$ePlantReference['name']] = $fqnsByName[$name];
			}

		}

		$this->assertEquals([], $others, 'un nom est celui d\'une autre espèce');

	}

	/** La copie est, colonne pour colonne, celle que le produit fait d'une espèce du référentiel. */
	public function testTheCopyIsTheOneOfANewStructure(): void {

		[$fqnA, , $plants] = $this->createBatch(['aliases' => 'Autre nom du décor', 'storage' => 12]);
		$this->serve();

		PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$getCopy = function() use($fqnA): array {
			$ePlant = Plant::model()->select(['id'])->whereStructure($this->eStructure)->whereFqn($fqnA)->get();
			return [$ePlant, array_diff_key($this->getRow($ePlant), ['id' => NULL])];
		};

		[$ePlantCopy, $copy] = $getCopy();

		$this->assertEquals(['Autre nom du décor', NULL, [], []], [$copy['aliases'], $copy['storage'], $copy['tagsAccepted'], $copy['criteria']], 'les autres noms suivent, la conservation reste celle du référentiel');

		Plant::model()->delete($ePlantCopy);
		PlantLib::duplicateReference($this->eStructure, $plants[$fqnA]['ePlant']);

		$this->assertEquals($getCopy()[1], $copy);

	}

	/** Un nom déjà pris dans la structure par une espèce qui renvoie ailleurs : l'espèce ne se copie pas, la suivante si. */
	public function testATakenNameIsNotCopied(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch();
		$this->serve();

		$ePlant = $this->createOwned(mb_strtoupper($plants[$fqnA]['name']), ['reference' => $plants[$fqnB]['ePlant'], 'family' => $this->getFamily()]);
		$before = $this->getRow($ePlant);

		$report = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$this->assertEquals([$fqnA => 0, $fqnB => 1], $report['created']);
		$this->assertEquals([$fqnB], Plant::model()->whereStructure($this->eStructure)->whereFqn('IN', [$fqnA, $fqnB])->getColumn('fqn'), 'seule la seconde est copiée');
		$this->assertEquals($before, $this->getRow($ePlant), 'l\'espèce qui porte le nom ne change pas');

	}

	/** Une espèce que le référentiel n'a pas encore ne se rattache ni ne se copie : une base en avance sur lui ne casse rien. */
	public function testAnAbsentReferenceChangesNothing(): void {

		[, $plants] = $this->getBatch();
		$this->serve();

		$fqn = array_key_first($plants);
		$ePlant = $this->createOwned($plants[$fqn]['name']);
		$before = $this->getRow($ePlant);

		// Le référentiel a l'espèce d'un autre nom : le passage ne s'arrête pas faute d'espèces à lire
		$report = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE, ['zz' => 'carotte']);

		$this->assertEquals($before, $this->getRow($ePlant), 'l\'espèce saisie reste telle quelle');
		$this->assertEquals([0, []], [array_sum($report['created']), $report['details']], 'rien n\'est copié ni annoncé');

	}

	/** Sans écriture, le compte rendu est celui du passage réel, et rien ne change, même quand le référentiel reste à compléter. */
	public function testTheSimulationTellsWhatWillBeWritten(): void {

		[$families, $plants] = $this->getBatch();
		$this->serve();

		// La seconde espèce de la fournée reste à copier
		$names = ['echalion du decor' => 'carotte'];
		$ePlant = $this->createOwned($plants[array_key_first($plants)]['names'][1]);
		$ePlantNamed = $this->createOwned('Échalion du décor');

		PlantReferenceLib::createFamilies($families, TRUE);

		$getState = fn(): array => [$this->getRow($ePlant), $this->getRow($ePlantNamed), Plant::model()->whereStructure($this->eStructure)->count()];
		$before = $getState();

		$simulated = PlantReferenceLib::spreadByStructure($this->eStructure, PlantReferenceLib::createPlants($plants, FALSE), FALSE, $names);
		$plants = PlantReferenceLib::createPlants($plants, TRUE);
		$simulatedAgain = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, FALSE, $names);

		$this->assertEquals($before, $getState(), 'la simulation n\'écrit rien');

		$report = PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE, $names);

		$this->assertEquals([2, 1], [count($report['details']), array_sum($report['created'])], 'deux espèces changées, une copiée');
		$this->assertEquals($report, $simulatedAgain, 'ce que la simulation annonce est ce qui s\'écrit');
		$this->assertEquals($report, $simulated, 'même avant que le référentiel ait les espèces');

	}

	/** Un arrêt pendant la copie défait le rattachement qui la précède : la structure reste telle qu'avant, et le passage suivant la reprend. */
	public function testAStopLeavesTheStructureAsItWas(): void {

		[$fqnA, $fqnB, $plants] = $this->createBatch();
		$this->serve();

		$ePlant = $this->createOwned($plants[$fqnA]['names'][1]);
		$before = $this->getRow($ePlant);

		// Un nom d'espèce qui n'en est pas un arrête la copie, une fois le rattachement écrit
		$plantsBroken = $plants;
		$plantsBroken[$fqnB]['name'] = new \stdClass();

		$stopped = FALSE;

		try {
			PlantReferenceLib::spreadByStructure($this->eStructure, $plantsBroken, TRUE);
		} catch(\Throwable) {
			$stopped = TRUE;
		}

		$this->assertTrue($stopped, 'la copie s\'arrête, et l\'erreur remonte');
		$this->assertEquals($before, $this->getRow($ePlant), 'le rattachement est défait');

		PlantReferenceLib::spreadByStructure($this->eStructure, $plants, TRUE);

		$this->assertEquals($fqnA, $this->getRow($ePlant)['fqn'], 'le passage suivant la rattache');

	}

	/** La fournée de `getBatch()`, écrite au référentiel : ses deux fqn et ses espèces. `$values` complète la première. */
	private function createBatch(array $values = []): array {

		[$families, $plants] = $this->getBatch();
		[$fqnA, $fqnB] = array_keys($plants);

		$plants[$fqnA] = $values + $plants[$fqnA];

		PlantReferenceLib::createFamilies($families, TRUE);

		return [$fqnA, $fqnB, PlantReferenceLib::createPlants($plants, TRUE)];

	}

	/** Toutes les colonnes de l'espèce, relues en base, un élément réduit à son id. */
	private function getRow(Plant $ePlant): array {

		$ePlantWritten = Plant::model()
			->select(PlantElement::getSelection())
			->whereId($ePlant)
			->get();

		return array_map(fn(mixed $value) => ($value instanceof \Element) ? ($value->empty() ? NULL : $value['id']) : $value, $ePlantWritten->getArrayCopy());

	}

	/**
	 * Deux familles et deux espèces de fqn aléatoires, au format de la migration : le référentiel de la dev porte
	 * peut-être déjà les fruits.
	 */
	private function getBatch(): array {

		$suffix = uniqid();

		$families = [
			'famille-a-'.$suffix => ['name' => 'Famille A '.$suffix],
			'famille-b-'.$suffix => ['name' => 'Famille B '.$suffix],
		];

		$plants = [];

		foreach(['a', 'b'] as $index => $letter) {

			$word = 'zzfruit'.$letter.$suffix;

			$plants['zz-fruit-'.$letter.'-'.$suffix] = [
				'name' => ucfirst($word),
				'family' => array_keys($families)[$index],
				'color' => '#d9a766',
				'cycle' => Plant::PERENNIAL,
				'organ' => Plant::FRUIT,
				'usages' => ['usageFruit'],
				'names' => [$word, $word.'s'],
				'accepted' => [],
			];

		}

		return [$families, $plants];

	}

	/** La copie ne va qu'aux structures qui ont reçu le référentiel, reconnues à leur carotte. */
	private function serve(): void {

		if(Plant::model()->whereStructure($this->eStructure)->whereFqn('carotte')->exists()) {
			return;
		}

		PlantLib::create(new Plant([
			'name' => 'Carotte du décor '.uniqid(),
			'fqn' => 'carotte',
			'structure' => $this->eStructure,
			'cycle' => Plant::ANNUAL,
		]));

	}

	private function createOwned(string $name, array $values = []): Plant {

		// Sans `build()`, qui aurait vérifié la saisie de la fiche : les noms sont libres, les valeurs sont celles du schéma.
		$ePlant = new Plant($values + [
			'name' => $name,
			'structure' => $this->eStructure,
			'cycle' => Plant::PERENNIAL,
		]);

		PlantLib::create($ePlant);

		return $ePlant;

	}

}
?>
