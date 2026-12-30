<?php
namespace toolbox;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';

/**
 * Les onglets « Synthèse » et « Espèces » des paniers au téléphone : l'année d'une espèce garde la quantité de chaque taille
 * sous son nom, et le rang d'une espèce ouvre les gestes que le bureau lui donne en boutons.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`). Les quantités, les prix et les semaines de relevé sont posés
 * sur le plan lu, qui les tire de la règle : le cas juge où chacun s'affiche. Le rendu à 360 px, le menu et le glissé se
 * jugent dans Chrome, et ce que l'observateur ne voit pas l'est par `RightsTest::testCompositionSpeciesTab()`.
 *
 * Isolation : la transaction de `TransactionTest`, annulée après chaque méthode, sur F1 du décor, qui n'a pas de plan. Celui du
 * cas ne passe pas par `build()` : il veut ces noms et ces prix, dont les refus sont éprouvés par `CompositionPanel`.
 *
 * Lancement : dev/test package=toolbox file=PhoneBaskets
 */
class PhoneBasketsTest extends \dev\TransactionTest {

	use \main\PhoneFixture;
	use \main\ListSwipeFixture;

	const SEASON = 2026;

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return CompositionPlan::model();
	}

	public function setUp(): void {

		CompositionFixtureTest::open();

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		CompositionFixtureTest::useSource();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	/** Une taille qui ne sert pas l'espèce laisse sa place vide : la quantité de la suivante se lirait sinon sous son nom. */
	public function testTheSynthesisKeepsEachSizeUnderItsName(): void {

		$eStructure = $this->createPlan(['zz Panier solidaire', 'zz Petit panier']);

		if($eStructure->empty()) {
			return;
		}

		$eCompositionPlan = $this->getSynthesis($eStructure, [
			[1234.0, 36.0],
			[NULL, 8.0],
		]);

		$this->assertEquals([
			['Espèce' => $this->getLabel($eCompositionPlan, 0), 'zz Panier solidaire' => '1 234 kg', 'zz Petit panier' => '36 kg', 'Total' => '1 270 kg'],
			['Espèce' => $this->getLabel($eCompositionPlan, 1), 'zz Panier solidaire' => '', 'zz Petit panier' => '8 kg', 'Total' => '8 kg'],
			['Espèce' => $this->getLabel($eCompositionPlan, 2), 'zz Panier solidaire' => '', 'zz Petit panier' => '', 'Total' => 'Dans aucun panier'],
		], $this->getQuantitiesRows($eCompositionPlan), 'chaque quantité est sous le nom de sa taille, et le total de l\'année au bout');

	}

	public function testTheSynthesisOfASingleSizeKeepsItsName(): void {

		$eStructure = $this->createPlan(['zz Panier solidaire']);

		if($eStructure->empty()) {
			return;
		}

		$eCompositionPlan = $this->getSynthesis($eStructure, [
			[1234.0],
			[8.0],
		]);

		$this->assertEquals([
			['Espèce' => $this->getLabel($eCompositionPlan, 0), 'zz Panier solidaire' => '1 234 kg'],
			['Espèce' => $this->getLabel($eCompositionPlan, 1), 'zz Panier solidaire' => '8 kg'],
			['Espèce' => $this->getLabel($eCompositionPlan, 2), 'zz Panier solidaire' => 'Dans aucun panier'],
		], $this->getQuantitiesRows($eCompositionPlan), 'sans colonne de total, la quantité est sous le nom de la seule taille');

	}

	/** Une variante n'en reçoit pas d'autre. */
	public function testASpeciesOpensItsGestures(): void {

		$eStructure = $this->createPlan(['zz Panier solidaire']);

		if($eStructure->empty()) {
			return;
		}

		$eCompositionPlan = CompositionPlanLib::getForScreen($eStructure, NULL, tab: CompositionPlan::TAB_SPECIES);
		$cCompositionSpecies = $eCompositionPlan['cCompositionSpecies'];

		[$speciesIdBare, $speciesIdVariant] = $cCompositionSpecies->getKeys();

		$cCompositionSpecies[$speciesIdBare]->merge(['name' => NULL, 'basketQuantity' => 0.75, 'reference' => ['unitPrice' => 2.4, 'weekCommunity' => 34] + $cCompositionSpecies[$speciesIdBare]['reference']]);
		$cCompositionSpecies[$speciesIdVariant]->merge(['name' => 'zz Vrac', 'basketQuantity' => 0.5, 'reference' => ['unitPrice' => 3.0, 'weekCommunity' => NULL] + $cCompositionSpecies[$speciesIdVariant]['reference']]);
		$eCompositionPlan['weekCommunity'] = NULL;

		$html = new CompositionUi()->getSpecies($eCompositionPlan);
		$document = $this->getPhoneDocument($html);

		$getRow = fn(int $speciesId) => $document->querySelector('#toolbox-composition-species-row-'.$speciesId);

		$structureId = $eStructure['id'];
		$formulaId = $eCompositionPlan['eCompositionFormula']['id'];

		$urlUpdate = fn(int $speciesId) => '/toolbox/compositionSpecies:update?structure='.$structureId.'&formula='.$formulaId.'&id='.$speciesId.'&origin=species';
		$urlVariant = '/toolbox/composition:addSpecies?id='.$structureId.'&species='.$speciesIdBare;

		$getExclude = fn(int $speciesId) => ['data-ajax' => '/toolbox/compositionSpecies:doExclude', 'data-confirm' => TRUE, 'post-formula' => (string)$formulaId, 'post-id' => (string)$speciesId, 'post-origin' => 'species', 'post-structure' => (string)$structureId];

		$row = $getRow($speciesIdBare);

		$this->assertEquals([
			[$cCompositionSpecies[$speciesIdBare]->getPlant()['name'], 'Prix relevé semaine 34'],
			['Régler l\'espèce' => $urlUpdate($speciesIdBare), 'Ajouter une variante' => $urlVariant, 'Retirer de mes cultures' => $getExclude($speciesIdBare)],
		], $this->getMenu($row), 'une espèce nue se règle, reçoit une variante et se retire, et son menu dit de quand date son prix');
		$this->assertSwipe(['Régler' => $urlUpdate($speciesIdBare), 'Variante' => $urlVariant], $row, 'une espèce nue');
		$this->assertTrue(str_contains($this->getPhoneText($row), '0,75 kg'), 'sa quantité au panier est sur son rang');
		$this->assertTrue(str_contains($this->getPhoneText($row), '2,40 € / kg'), 'et son prix');

		$row = $getRow($speciesIdVariant);

		$this->assertEquals([
			[$cCompositionSpecies[$speciesIdVariant]->getPlant()['name'].' · zz Vrac'],
			['Régler l\'espèce' => $urlUpdate($speciesIdVariant), 'Retirer de mes cultures' => $getExclude($speciesIdVariant)],
		], $this->getMenu($row), 'une variante se règle et se retire, et un prix fixé par la structure n\'a pas de relevé');
		$this->assertSwipe(['Régler' => $urlUpdate($speciesIdVariant)], $row, 'une variante');

		$documentDesktop = $this->getDesktopDocument($html);

		foreach([
			$speciesIdBare => [$urlUpdate($speciesIdBare), $urlUpdate($speciesIdBare), $urlVariant, $getExclude($speciesIdBare)],
			$speciesIdVariant => [$urlUpdate($speciesIdVariant), $urlUpdate($speciesIdVariant), $getExclude($speciesIdVariant)],
		] as $speciesId => $gestures) {
			$this->assertEquals($gestures, array_map($this->getGesture(...), iterator_to_array($documentDesktop->querySelector('#toolbox-composition-species-row-'.$speciesId)->querySelectorAll('a'))), 'au bureau, le nom et la roue règlent l\'espèce, et la corbeille la retire comme le menu');
		}

	}

	/** Ce qu'un lien ouvre, ou ce qu'il envoie, et s'il demande confirmation avant. */
	private function getGesture(\Dom\Element $link): string|array {

		$attributes = $this->getGestureAttributes($link);

		return $attributes['href'] ?? array_replace($attributes, ['data-confirm' => isset($attributes['data-confirm'])]);

	}

	/** Les lignes du titre du menu d'un rang, puis ce que chaque entrée ouvre ou envoie. */
	private function getMenu(\Dom\Element $row): array {

		$gestures = [];

		foreach($row->querySelectorAll('.dropdown-list a.dropdown-item') as $item) {
			$gestures[$this->getPhoneText($item)] = $this->getGesture($item);
		}

		return [
			array_map(fn(\Dom\Node $line) => trim($line->textContent), iterator_to_array($row->querySelector('.dropdown-list > .dropdown-title')->childNodes)),
			$gestures,
		];

	}

	/** Les rangs de la Synthèse, chaque valeur par l'intitulé de la tête qui est à sa place, sans les mois ; `NULL`, le rang n'a pas cette cellule. */
	private function getQuantitiesRows(CompositionPlan $eCompositionPlan): array {

		$document = $this->getPhoneDocument(new CompositionUi()->getQuantities($eCompositionPlan));

		$getTexts = fn(\Dom\Element $row) => array_map($this->getPhoneText(...), array_values(array_filter(iterator_to_array($row->children), fn(\Dom\Element $cell) => $cell->querySelector('.util-bars-axis') === NULL)));

		$labels = $getTexts($document->querySelector('.util-table-head'));
		$rows = [];

		foreach($document->querySelectorAll('.util-table-row') as $row) {
			$rows[] = array_combine($labels, array_pad(array_slice($getTexts($row), 0, count($labels)), count($labels), NULL));
		}

		return $rows;

	}

	private function getLabel(CompositionPlan $eCompositionPlan, int $position): string {
		return $eCompositionPlan['quantities']['groups'][0]['rows'][$position]['species']->getLabel();
	}

	/**
	 * La Synthèse du plan, réduite à une espèce par ligne de `$quantities`, qui dit au kilo ce que chaque taille lui prend, et à
	 * une dernière qui n'est dans aucun panier.
	 */
	private function getSynthesis(\structure\Structure $eStructure, array $quantities): CompositionPlan {

		$eCompositionPlan = CompositionPlanLib::getForScreen($eStructure, NULL, tab: CompositionPlan::TAB_SYNTHESIS);

		$formulaIds = $eCompositionPlan['cCompositionFormula']->getIds();
		$eUnitKg = \product\Unit::model()->select(\product\Unit::getSelection())->whereStructure(NULL)->whereFqn('kg')->get();

		$served = array_values(array_filter(array_merge(...array_column($eCompositionPlan['quantities']['groups'], 'rows')), fn(array $row) => $row['unit']->notEmpty()));

		$this->assertTrue(count($served) > count($quantities), 'le plan sert plus d\'espèces que le cas n\'en lit');

		$rows = [];

		foreach($quantities as $position => $values) {
			$rows[] = ['unit' => $eUnitKg, 'formulas' => array_combine($formulaIds, $values), 'total' => array_sum($values), 'eCompositionSpecies' => new CompositionSpecies()] + $served[$position];
		}

		$rows[] = ['unit' => new \product\Unit(), 'formulas' => array_fill_keys($formulaIds, NULL), 'total' => 0.0] + $served[count($quantities)];

		$groups = [['organ' => $eCompositionPlan['quantities']['groups'][0]['organ'], 'rows' => $rows]];

		$eCompositionPlan['quantities'] = ['groups' => $groups] + $eCompositionPlan['quantities'];

		return $eCompositionPlan;

	}

	/** F1 avec un plan de paniers qui porte ces tailles, son administrateur connecté ; vide, avec un échec, quand le décor s'en écarte. */
	private function createPlan(array $names): \structure\Structure {

		$eMember = CompositionFixtureTest::getManagerWithoutPlan();

		if($this->assertDecorPresent($eMember->notEmpty(), 'F1 sans plan de paniers, avec un administrateur') === FALSE) {
			return new \structure\Structure();
		}

		\user\ConnectionLib::setOnline($eMember['user']);

		$eStructure = \structure\StructureLib::getById($eMember['structure']['id']);

		$eCompositionPlan = CompositionPlanLib::getForStart($eStructure, self::SEASON);
		$eCompositionPlan->merge(['weeks' => range(10, 40), 'reference' => CompositionPlan::COMMUNITY, 'climate' => NULL]);

		$cCompositionFormula = new \Collection();

		foreach($names as $position => $name) {
			$cCompositionFormula[] = new CompositionFormula(['plan' => $eCompositionPlan, 'base' => new CompositionFormula(), 'name' => $name, 'price' => 18.0 - 6 * $position, 'baskets' => 10]);
		}

		$eCompositionPlan['cCompositionFormula'] = $cCompositionFormula;

		CompositionPlanLib::create($eCompositionPlan);

		return $eStructure;

	}

}
?>
