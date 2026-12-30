<?php
namespace plant;

require_once LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php';

/**
 * Une espèce qu'une structure saisit sous un autre nom d'une espèce du référentiel (« Petit pois » pour le pois) y renvoie
 * dès sa création, et au premier enregistrement de sa fiche quand elle est plus ancienne :
 *
 * - un nom entier de `PlantReferenceLib::NAMES` ou d'une fournée, sans égard aux accents ni aux majuscules, et aucun autre :
 *   ni une sorte, ni un nom de côté, ni un nom qu'une migration décompose ;
 * - elle reçoit la `reference`, et la famille si personne ne l'a donnée ; son `fqn`, ses usages et ses ateliers restent vides ;
 * - la copie du référentiel que la structure a à côté ne change pas, et son absence n'empêche rien ;
 * - une référence ou un `fqn` déjà choisi reste, et une espèce reliée puis renommée le reste ;
 * - un renommage refusé n'écrit rien ;
 * - ses variétés rejoignent celles du référentiel, et ses traitements passés prennent sa culture au registre.
 *
 * Les lignes de paniers se testent avec les paniers (`CompositionSpeciesReferenceTest`), la copie d'un plan avec les séries
 * (`CopyPlanTest`), les deux routes de l'API avec elle (`PlantApiTest`).
 *
 * Décor : les espèces du référentiel que les noms désignent, et une structure à qui l'on retire, dans la transaction, celles
 * qui porteraient déjà un des noms.
 *
 * Lancement : dev/test package=plant file=PlantNameReference
 */
class PlantNameReferenceTest extends PlantFixtureTest {

	use \structure\PageReplayFixture;

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		Plant::model()
			->whereStructure($this->eStructure)
			->whereName('IN', ['Petit pois', 'Petits pois', 'Petit poi', 'Brocoli', 'Potimarron', 'Pois gourmand'])
			->delete();

		// Les pages demandent un membre qui gère la structure
		$this->eUserInitial = \user\ConnectionLib::getOnline();

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get();

		if($eUser->empty()) {
			throw new \Exception('Le décor n\'a pas le compte decor.f1.admin@example.org');
		}

		\user\ConnectionLib::setOnline($eUser);

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testThePageLinksTheNewPlant(): void {

		$ePlantReference = $this->getReference('pois');

		$this->assertTrue($ePlantReference['family']->notEmpty(), 'le pois du référentiel a une famille');

		$this->post('doCreate', ['name' => 'Petit pois', 'family' => '']);

		$row = $this->getRowByName('Petit pois');

		$expected = [
			'fqn' => NULL,
			'reference' => $ePlantReference['id'],
			'family' => $ePlantReference['family']['id'],
			'color' => '#123456',
			'cycle' => Plant::PERENNIAL,
			'aliases' => NULL,
			'organ' => NULL,
			'usageVegetable' => FALSE,
			'productions' => [],
		];

		$this->assertEquals(array_merge($row, $expected), $row, 'la référence et la famille du pois, et rien d\'autre que ce qui est envoyé');

	}

	public function testThePageKeepsTheFamilyChosen(): void {

		$ePlantFamily = $this->getFamily();

		$this->post('doCreate', ['name' => 'Petit pois', 'family' => (string)$ePlantFamily['id']]);

		$row = $this->getRowByName('Petit pois');

		$this->assertEquals([$this->getReference('pois')['id'], $ePlantFamily['id']], [$row['reference'], $row['family']]);

	}

	public function testANameLinksWhateverItsWriting(): void {

		$expected = [
			'PETIT POIS' => 'pois',
			'petits pois' => 'pois',
			'Brocolis' => 'chou-brocoli',
			'Choux chinois' => 'chou-pe-tsai',
			'Pé-tsaï' => 'chou-pe-tsai',
			'Pourpier d\'hiver' => 'claytone-cuba',
			'Échalion' => 'echalote',
			// Les noms des fournées, fruits compris
			'Cacahuète' => 'arachide',
			'Christophine' => 'chayotte',
			'Absinthes' => 'absinthe',
			'Œillet d\'Inde' => 'tagete',
			'Pamplemousse' => 'pomelo',
		];

		// Une base peut être en retard des dernières fournées
		PlantReferenceLib::createPlants(array_intersect_key(PlantReferenceLib::getSpecies(), array_flip($expected)), TRUE);

		foreach($expected as $name => $fqn) {

			$ePlantReference = PlantReferenceLib::getByName($name);

			$this->assertEquals($fqn, $ePlantReference->empty() ? NULL : $ePlantReference['fqn'], '« '.$name.' » désigne '.$fqn);

		}

	}

	public function testOtherNamesDoNotLink(): void {

		$names = [
			'Potimarron', 'Tomate cerise', 'Pois gourmand', 'Pois à écosser', 'Radis noir', // Des sortes
			'Roquette', 'Chou de Chine', 'Chou pommé', 'Radis', // Des noms de côté
			'Trèfle incarnat', 'Pensée sauvage du jardin', // Des noms qu'une migration décompose
			'Petit pois nain', 'Mon espèce',
		];

		// Sans elles, le nom ne désignerait rien faute d'espèce, et non faute de la nommer
		PlantReferenceLib::createPlants(array_intersect_key(PlantReferenceLib::getSpecies(), array_flip(['trefle', 'pensee'])), TRUE);

		foreach($names as $name) {
			$this->assertTrue(PlantReferenceLib::getByName($name)->empty(), '« '.$name.' » ne désigne aucune espèce');
		}

		$this->post('doCreate', ['name' => 'Potimarron', 'family' => '']);

		$row = $this->getRowByName('Potimarron');

		$this->assertEquals([NULL, NULL, NULL], [$row['fqn'], $row['reference'], $row['family']], 'le potimarron reste comme saisi');

	}

	public function testAReferenceAlreadyChosenStays(): void {

		$ePlantReference = $this->getPlantGlobal();

		$ePlant = $this->createOwned('Petit pois', ['reference' => $ePlantReference]);

		$this->assertEquals([NULL, $ePlantReference['id'], NULL], $this->getLink($ePlant), 'la référence choisie reste');

		$ePlantCarrier = $this->createOwned('Brocoli', ['fqn' => 'zz-espece-du-decor']);

		$this->assertEquals(['zz-espece-du-decor', NULL, NULL], $this->getLink($ePlantCarrier), 'le `fqn` choisi reste, sans référence');

	}

	/** La structure a la copie du pois, puis l'a désactivée, puis ne l'a plus : la même référence, et la copie ne bouge pas. */
	public function testTheCopyDoesNotMatter(): void {

		$ePlantReference = $this->getReference('pois');
		$link = [NULL, $ePlantReference['id'], $ePlantReference['family']['id']];

		$getCopies = fn(): array => Plant::model()
			->select(['id', 'name', 'fqn', 'reference', 'aliases', 'status'])
			->whereStructure($this->eStructure)
			->whereFqn('pois')
			->getCollection()
			->makeArray(fn(Plant $ePlant) => [$ePlant['id'], $ePlant['name'], $ePlant['reference']['id'], $ePlant['aliases'], $ePlant['status']]);

		Plant::model()->whereStructure($this->eStructure)->whereName('Pois')->delete();
		PlantLib::duplicateReference($this->eStructure, $ePlantReference);

		foreach([Plant::ACTIVE, Plant::INACTIVE] as $status) {

			Plant::model()->whereStructure($this->eStructure)->whereFqn('pois')->update(['status' => $status]);

			$copies = $getCopies();

			$this->assertEquals([[$ePlantReference['id'], $status]], array_map(fn(array $copy) => [$copy[2], $copy[4]], array_values($copies)), 'la structure a une copie, '.$status);

			$ePlant = $this->createOwned('Petit pois');

			$this->assertEquals($link, $this->getLink($ePlant), 'à côté de la copie, '.$status);
			$this->assertEquals($copies, $getCopies(), 'la copie ne change pas, '.$status);

			Plant::model()->delete($ePlant);

		}

		Plant::model()->whereStructure($this->eStructure)->whereFqn('pois')->delete();

		$this->assertEquals($link, $this->getLink($this->createOwned('Petit pois')), 'sans la copie');
		$this->assertEquals([], $getCopies(), 'la copie ne revient pas');

	}

	/** Une base dont le référentiel n'a pas encore l'espèce : la création passe, sans référence. */
	public function testAnAbsentReferenceLinksNothing(): void {

		\reference\Plant::model()->whereFqn('pois')->update(['fqn' => 'pois-parti-du-decor']);

		$this->assertEquals([NULL, NULL, NULL], $this->getLink($this->createOwned('Petit pois')));

	}

	public function testAVarietyFollows(): void {

		$eVarietyReference = $this->createVarietyGlobal($this->getReference('pois'));
		$ePlant = $this->createOwned('Petit pois');

		// Le nom par lequel une variété saisie rejoint celle-ci, que `create()` ne pose pas : aucun écran n'en saisit
		\reference\PlantVarietyNameLib::create(new \reference\PlantVarietyName([
			'variety' => $eVarietyReference,
			'plant' => $this->getReference('pois'),
			'name' => $eVarietyReference['name'],
			'searchKey' => \reference\PlantVarietyNameLib::getSearchKey($eVarietyReference['name']),
			'sortKey' => \reference\PlantVarietyNameLib::getSortKey($eVarietyReference['name']),
		]));

		// Sans `build()`, qui aurait vérifié la saisie du nom : c'est celui de la variété du référentiel.
		$eVariety = new Variety([
			'name' => $eVarietyReference['name'],
			'structure' => $this->eStructure,
			'plant' => $ePlant,
			'supplierSeed' => new \work\Supplier(),
			'supplierPlant' => new \work\Supplier(),
		]);

		VarietyLib::create($eVariety);

		$eVarietyWritten = Variety::model()->select(['reference'])->whereId($eVariety)->get();

		$this->assertEquals($eVarietyReference['id'], $eVarietyWritten['reference']->empty() ? NULL : $eVarietyWritten['reference']['id']);

	}

	public function testThePageLinksARenamedPlant(): void {

		$ePlantReference = $this->getReference('pois');
		$ePlant = $this->createOwned('Petit poi');

		$this->assertEquals([NULL, NULL, NULL], $this->getLink($ePlant), 'le nom mal écrit ne désigne rien');

		$this->post('doUpdate', ['id' => (string)$ePlant['id'], 'name' => 'Petit pois', 'family' => '']);

		$row = $this->getRow($ePlant);

		$this->assertEquals(['Petit pois', NULL, $ePlantReference['id'], $ePlantReference['family']['id']], [$row['name'], $row['fqn'], $row['reference'], $row['family']]);

	}

	/** Le formulaire envoie toujours le nom : enregistrer la fiche d'une espèce d'avant suffit à la relier. */
	public function testThePageLinksAnOlderPlant(): void {

		$ePlantFamily = $this->getFamily();
		$ePlant = $this->createBefore('Petit pois');

		$this->post('doUpdate', ['id' => (string)$ePlant['id'], 'name' => 'Petit pois', 'family' => (string)$ePlantFamily['id']]);

		$this->assertEquals([NULL, $this->getReference('pois')['id'], $ePlantFamily['id']], $this->getLink($ePlant), 'la famille envoyée passe devant celle du pois');

	}

	/** Une écriture du nom seul lit la famille en base, et non celle de l'élément en mémoire, qui a pu vieillir. */
	public function testTheNameAloneKeepsTheFamilyWritten(): void {

		$ePlantFamily = $this->getFamily();
		$ePlant = $this->createBefore('Petit pois', ['family' => $ePlantFamily]);

		$ePlant['family'] = new \reference\PlantFamily();
		PlantLib::update($ePlant, ['name']);

		$this->assertEquals([NULL, $this->getReference('pois')['id'], $ePlantFamily['id']], $this->getLink($ePlant));

	}

	public function testALinkedPlantStaysLinked(): void {

		$ePlant = $this->createOwned('Petit pois');
		$link = $this->getLink($ePlant);

		$this->assertEquals($this->getReference('pois')['id'], $link[1], 'elle renvoie au pois');

		// Un nom qui ne désigne rien, puis celui d'une autre espèce
		foreach(['Pois gourmand', 'Brocoli'] as $name) {

			$this->post('doUpdate', ['id' => (string)$ePlant['id'], 'name' => $name, 'family' => (string)$link[2]]);

			$this->assertEquals([$name, $link], [$this->getRow($ePlant)['name'], $this->getLink($ePlant)], 'renommée « '.$name.' »');

		}

		// L'élément en mémoire ignore la référence : c'est celle de la base qui compte
		$ePlant['reference'] = new \reference\Plant();
		$ePlant['name'] = 'Brocoli';
		PlantLib::update($ePlant, ['name']);

		$this->assertEquals($link, $this->getLink($ePlant), 'la référence en base passe devant celle de l\'élément');

	}

	public function testAnotherPropertyLinksNothing(): void {

		$ePlant = $this->createBefore('Petit pois');
		$before = $this->getRow($ePlant);

		$ePlant['color'] = '#654321';
		PlantLib::update($ePlant, ['color']);

		$this->assertEquals(array_merge($before, ['color' => '#654321']), $this->getRow($ePlant), 'la couleur seule');

	}

	public function testARefusedRenameWritesNothing(): void {

		$this->createOwned('Petit pois');

		$ePlant = $this->createOwned('Petit poi');
		$before = $this->getRow($ePlant);

		$thrown = $this->replayPost('/plant/plant:doUpdate', $this->getInput(['id' => (string)$ePlant['id'], 'name' => 'Petit pois', 'family' => '']));

		$this->assertTrue($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), 'Plant::name.duplicate'), $this->describeThrown($thrown));
		$this->assertEquals($before, $this->getRow($ePlant), 'ni le nom, ni la référence, ni la famille');

		// `update()` ferme la transaction qu'elle ouvre, refus compris
		$getDepth = fn(): int => array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));

		$ePlant = Plant::model()->select(Plant::getSelection())->whereId($ePlant)->get();
		$ePlant['name'] = 'Petit pois';

		$fw = new \FailWatch();

		$depth = $getDepth();

		PlantLib::update($ePlant, ['name']);

		$this->assertEquals([['Plant::name.duplicate'], $depth], [array_column($fw->get(), 1), $getDepth()], 'refusée');
		$this->assertEquals([TRUE, TRUE], [$ePlant['reference']->empty(), $ePlant['family']->empty()], 'l\'élément ne garde pas ce qui n\'est pas écrit');

		$ePlant['name'] = 'Brocoli';

		PlantLib::update($ePlant, ['name']);

		$this->assertEquals($depth, $getDepth(), 'acceptée');

		$this->assertEquals($this->getReference('chou-brocoli')['id'], $this->getLink($ePlant)[1], 'le nom libre relie');

	}

	/** Une référence que l'appelant écrit avec le nom reste la sienne. */
	public function testAReferenceWrittenWithTheNameStays(): void {

		$ePlantReference = $this->getReference('tomate');

		$ePlant = $this->createOwned('Mon espèce '.uniqid());
		$ePlant['name'] = 'Petit pois';
		$ePlant['reference'] = $ePlantReference;

		PlantLib::update($ePlant, ['name', 'reference', 'fqn', 'family']);

		$this->assertEquals($ePlantReference['id'], $this->getLink($ePlant)[1]);

	}

	/** Le registre se lit à l'affichage : un traitement d'avant le rattachement change de dénomination avec lui. */
	public function testAPastTreatmentTakesTheCultureOfTheCatalogue(): void {

		$ePlantReference = $this->getReference('pois');

		$this->assertTrue(isset(\reference\OeppLib::CULTURES[$ePlantReference['oepp']]), 'le pois a une culture au ministère');

		$ePlant = $this->createBefore('Petit pois');

		$this->assertEquals('Petit pois', $this->getCropName($ePlant), 'avant, le nom saisi');

		PlantLib::update($ePlant, ['name']);

		$this->assertEquals(\reference\OeppLib::CULTURES[$ePlantReference['oepp']][0], $this->getCropName($ePlant), 'après, la culture du ministère');

	}

	/* ------------------------------------------------------------------ le décor de ce fichier */

	private function getReference(string $fqn): \reference\Plant {

		$ePlantReference = \reference\Plant::model()
			->select(['id', 'fqn', 'family', 'oepp'])
			->whereFqn($fqn)
			->get();

		if($ePlantReference->empty()) {
			throw new \Exception('Le référentiel n\'a pas l\'espèce '.$fqn.' que ce cas lit');
		}

		return $ePlantReference;

	}

	/** Ce que le formulaire de l'espèce envoie, complété par `$input`. */
	private function getInput(array $input): array {

		return $input + [
			'structure' => (string)$this->eStructure['id'],
			'color' => '#123456',
			'cycle' => Plant::PERENNIAL,
			'plantsSafetyMargin' => '',
			'seedsSafetyMargin' => '',
			'storage' => '',
			'origin' => '',
		];

	}

	private function post(string $action, array $input): void {

		$thrown = $this->replayPost('/plant/plant:'.$action, $this->getInput($input));

		$this->assertTrue($thrown instanceof \ViewAction, $action.' : '.$this->describeThrown($thrown));

	}

	private function createOwned(string $name, array $values = []): Plant {

		// Sans `build()`, qui aurait vérifié la saisie de la fiche : les noms sont ceux du cas, le cycle est une constante du schéma.
		$ePlant = new Plant($values + [
			'name' => $name,
			'structure' => $this->eStructure,
			'cycle' => Plant::ANNUAL,
		]);

		PlantLib::create($ePlant);

		return $ePlant;

	}

	/** Une espèce créée avant que son nom ne la relie. */
	private function createBefore(string $name, array $values = []): Plant {

		$ePlant = $this->createOwned('Espèce d\'avant '.uniqid(), $values);
		$ePlant['name'] = $name;

		Plant::model()->update($ePlant, ['name' => $name]);

		$this->assertEquals(NULL, $this->getLink($ePlant)[1], 'l\'espèce d\'avant n\'est pas reliée');

		return $ePlant;

	}

	private function getRow(Plant $ePlant): array {

		$ePlantWritten = Plant::model()
			->select(PlantElement::getSelection())
			->whereId($ePlant['id'])
			->get();

		return array_map(fn(mixed $value) => ($value instanceof \Element) ? ($value->empty() ? NULL : $value['id']) : $value, $ePlantWritten->getArrayCopy());

	}

	private function getRowByName(string $name): array {

		$ePlant = Plant::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereName($name)
			->get();

		$this->assertTrue($ePlant->notEmpty(), '« '.$name.' » est créée');

		return $this->getRow($ePlant);

	}

	/** Le `fqn`, la référence et la famille de l'espèce, relus en base. */
	private function getLink(Plant $ePlant): array {

		$row = $this->getRow($ePlant);

		return [$row['fqn'], $row['reference'], $row['family']];

	}

	/** Le nom que le registre donne à la culture d'un traitement hors série sur l'espèce, relue en base. */
	private function getCropName(Plant $ePlant): string {

		$ePlantWritten = Plant::model()
			->select(['id', 'name', 'reference'])
			->whereId($ePlant['id'])
			->get();

		$eTask = new \series\Task([
			'series' => new \series\Series(),
			'cultivation' => new \series\Cultivation(),
			'plant' => $ePlantWritten,
			'variety' => new Variety(),
			'area' => 100,
			'areaPlanned' => FALSE,
		]);

		return \toolbox\TreatmentLib::getCrops($eTask, $ePlantWritten, [], [], new \Collection(), VarietyLib::getOeppReference(new \Collection([$ePlantWritten]), new \Collection()))[0]['name'];

	}

}
?>
