<?php
namespace toolbox;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les listes de référence des outils au téléphone : les cultures et les matières du calculateur de fertilisation, et les
 * produits du catalogue E-Phy. La tête nomme une fois les valeurs, que chaque rang garde dans le même ordre.
 *
 * Le rendu à 360 px, et le pli d'une culture, se jugent dans Chrome. Le référentiel est monté par `FertilizationFixtureTest`
 * dans la transaction de la méthode ; les produits sont écrits à la main.
 *
 * Lancement : dev/test package=toolbox file=PhoneReference
 */
class PhoneReferenceTest extends FertilizationFixtureTest {

	use \main\PhoneFixture;

	private const array NO_OTHER = ['names' => [], 'doses' => [], 'harvestDelays' => [], 'zntWaters' => []];

	/**
	 * Deux rendements d'une même espèce, aux valeurs différentes : l'exporté de l'un lu sous l'autre, ou un exporté à la
	 * place du mobilisé, se lit dans la différence.
	 */
	public function testEachYieldKeepsItsValuesAndItsSources(): void {

		[$eToolboxFertilizationCrop, , , , $eToolboxFertilizationSource, $ePlant] = $this->createReference();

		$cToolboxFertilizationCrop = \reference\ToolboxFertilizationCropLib::getList()->find(fn(\reference\ToolboxFertilizationCrop $e) => $e->is($eToolboxFertilizationCrop));

		if($this->assertDecorPresent($cToolboxFertilizationCrop->count() === 1, 'la culture montée dans la liste du référentiel') === FALSE) {
			return;
		}

		$document = $this->render('getCropReference', $cToolboxFertilizationCrop);

		$this->assertEquals(['Mobilisé, kg / ha', 'Exporté, kg / ha', 'N', 'P₂O₅', 'K₂O', 'N', 'P₂O₅', 'K₂O'], $this->getPhoneHead($document), 'la tête du téléphone nomme les six valeurs');

		$rows = array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.npk-reference-name')),
			$this->getPhoneText($row->querySelector('.npk-reference-label')),
			$this->getPhoneText($row->querySelector('.npk-reference-yield')),
			array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.npk-reference-value'))),
			$this->getPhoneText($row->querySelector('.npk-reference-exceeded')),
			array_unique(array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('.npk-reference-sources a')))),
			$row->querySelectorAll('button.npk-reference-toggle')->length,
		], iterator_to_array($document->querySelectorAll('.util-table-row')));

		$url = [$eToolboxFertilizationSource['url']];

		$this->assertEquals([
			[$ePlant['name'], '', '20 t/ha', ['150', '?', '250', '40', '20', '100'], '', $url, 1],
			['', 'Plein champ', '40 t/ha', ['150', '60', '150', '80', '40', '200'], 'L\'exporté dépasse le mobilisé en K₂O', $url, 1],
		], $rows, 'l\'espèce une fois, puis la conduite, le rendement, les six valeurs, l\'alerte, le document et le geste du pli');

	}

	/** Une teneur inconnue s'écrit « ? », une disponibilité inconnue laisse sa case vide, comme au bureau. */
	public function testAMaterialKeepsItsValuesAndItsDocument(): void {

		[, , , $eToolboxFertilizationMaterial, $eToolboxFertilizationSource] = $this->createReference();

		$cToolboxFertilizationMaterial = \reference\ToolboxFertilizationMaterialLib::getList()->find(fn(\reference\ToolboxFertilizationMaterial $e) => $e->is($eToolboxFertilizationMaterial));

		if($this->assertDecorPresent($cToolboxFertilizationMaterial->count() === 1, 'la matière montée dans la liste du référentiel') === FALSE) {
			return;
		}

		$document = $this->render('getMaterialReference', $cToolboxFertilizationMaterial);

		$this->assertEquals(['Teneur', 'Disponible la première année', 'N', 'P₂O₅', 'K₂O', 'N', 'P₂O₅'], $this->getPhoneHead($document), 'la tête du téléphone nomme les cinq valeurs');

		$row = $document->querySelector('.util-table-row');

		$this->assertEquals([
			$eToolboxFertilizationMaterial['name'],
			['0,6 %', '0,3 %', '?', '20 %', ''],
			$eToolboxFertilizationSource['name'],
			$eToolboxFertilizationSource['url'],
		], [
			$this->getPhoneText($row->querySelector('.npk-reference-name')),
			array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.npk-reference-value'))),
			$this->getPhoneText($row->querySelector('.npk-reference-document')),
			$row->querySelector('.npk-reference-document a')->getAttribute('href'),
		], 'le nom, les cinq valeurs, puis le document, dont le nom seul se lit au téléphone');

	}

	/**
	 * Un produit à deux cultures, puis ses autres usages : trois rangs, dont chacun garde sa dose et son délai. Le deuxième
	 * n'a pas de délai, et la dose d'un rang ne se lit pas sur un autre.
	 */
	public function testEachUsageKeepsItsDoseAndItsDelay(): void {

		$document = $this->renderProduct([$this->getCrop('Tomate', 2.0, [3, 3]), $this->getCrop('Oignon', 4.0, [])], ['names' => ['Vigne'], 'doses' => ['kg/ha' => [6.0, 6.0]], 'harvestDelays' => [21, 21], 'zntWaters' => []]);

		$this->assertEquals(['Produit', 'Dose', 'Avant récolte'], $this->getPhoneHead($document), 'la tête du téléphone');

		$rows = [];

		foreach($document->querySelectorAll('a.util-table-row') as $row) {

			parse_str(parse_url($row->getAttribute('href'), PHP_URL_QUERY), $query);

			$rows[] = [
				$this->getPhoneText($row->querySelector('.catalog-products-name')) !== '',
				array_map(fn(\Dom\Element $logo) => $logo->closest('.catalog-products-name') !== NULL, iterator_to_array($row->querySelectorAll('img[src*="organic"]'))),
				$this->getPhoneText($row->querySelector('.catalog-products-usage')),
				$this->getPhoneText($row->querySelector('.catalog-products-dose')),
				$this->getPhoneText($row->querySelector('.catalog-products-delay')),
				$query['amm'],
			];

		}

		$this->assertEquals([
			[TRUE, [TRUE], 'Tomate', '2 kg/ha', '3 jours', 'TEST1'],
			[FALSE, [], 'Oignon', '4 kg/ha', '', 'TEST1'],
			[FALSE, [], 'Aussi sur vigne', '6 kg/ha', '21 jours', 'TEST1'],
		], $rows, 'le nom et le logo une fois, le logo au bout du nom, puis chaque usage, sa dose, son délai et la fiche du produit');

	}

	/**
	 * Une valeur se lit d'un seul tenant : un délai en entier, et dans une plage de doses la seconde avec son unité. Une
	 * espace ordinaire devant l'unité laisserait « 20 » au-dessus de « kg/ha » dans une colonne étroite.
	 */
	public function testAValueStaysWithItsUnit(): void {

		$row = $this->renderProduct([['doses' => ['L/ha' => [0.8, 1.25]], 'zntWaters' => [5, 20]] + $this->getCrop('Tomate', 2.0, [35, 56])], self::NO_OTHER)->querySelector('a.util-table-row');

		$this->assertEquals('35 à 56 jours', $row->querySelector('.catalog-products-delay .util-unit')?->textContent, 'le délai tient en entier dans ce qui ne se coupe pas');

		$dose = $row->querySelector('.catalog-products-dose');
		$last = $dose->querySelector('.util-unit-breakable .util-unit-breakable');

		$this->assertEquals('0,8 à 1,25 L/ha', $this->getPhoneText($dose), 'la plage de doses');
		$this->assertEquals("1,25\u{00A0}L/", $last?->textContent, 'la seconde dose ne se sépare pas de son unité');

		$this->assertEquals('ZNT aquatique 5 à 20 m', $this->getPhoneText($row->querySelector('.catalog-products-name .util-annotation')), 'la zone non traitée, en plage');
		$this->assertEquals('20 m', $row->querySelector('.catalog-products-name .util-unit')?->textContent, 'dont les mètres ne se séparent pas');

	}

	/**
	 * La zone non traitée se dit sous le nom du produit, qu'elle vienne de tous ses usages, de son seul rang ou de ses
	 * seuls autres usages. Un produit dont elle change d'un rang à l'autre la dit sur chacun : dite une fois, elle
	 * vaudrait pour un usage qui en demande une plus grande.
	 */
	public function testTheUntreatedZoneIsUnderTheName(): void {

		$tomato = ['zntWaters' => [20, 20]] + $this->getCrop('Tomate', 2.0, [3, 3]);
		$onion = ['zntWaters' => [5, 5]] + $this->getCrop('Oignon', 2.0, [3, 3]);
		$other = ['names' => ['Vigne'], 'doses' => ['kg/ha' => [6.0, 6.0]], 'harvestDelays' => [21, 21], 'zntWaters' => [50, 50]];

		$this->assertEquals([['ZNT aquatique 20 m', '']], $this->getZones([$tomato], self::NO_OTHER), 'un seul rang');
		$this->assertEquals([['ZNT aquatique 50 m', '']], $this->getZones([], $other), 'les seuls autres usages');
		$this->assertEquals([['ZNT aquatique 20 m', ''], ['', '']], $this->getZones([$tomato, ['zntWaters' => [20, 20]] + $onion], self::NO_OTHER, 20), 'la même pour tous les usages');
		$this->assertEquals([['', 'ZNT aquatique 20 m'], ['', 'ZNT aquatique 5 m']], $this->getZones([$tomato, $onion], self::NO_OTHER), 'deux zones, chacune sur son usage');
		$this->assertEquals([['', 'ZNT aquatique 20 m'], ['', 'ZNT aquatique 50 m']], $this->getZones([$tomato], $other), 'un usage et les autres, chacun la sienne');

	}

	/** Une plage garde les quatre décimales de ses deux bornes : « 0,018 » se lirait au-dessus de la dose autorisée, 0,0175. */
	public function testARangeOfDosesIsNeverRounded(): void {

		$row = $this->renderProduct([['doses' => ['L/hL' => [0.0175, 0.0625]]] + $this->getCrop('Tomate', 2.0, [3, 3])], self::NO_OTHER)->querySelector('a.util-table-row');

		$this->assertEquals('0,0175 à 0,0625 L/hL', $this->getPhoneText($row->querySelector('.catalog-products-dose')), 'les deux bornes de la plage');

	}

	/** La zone non traitée de chaque rang d'un produit, sous son nom puis sous son usage. */
	private function getZones(array $crops, array $cropsOther, ?int $shared = NULL): array {

		$read = function(\Dom\Element $row, string $selector): string {
			preg_match('/ZNT aquatique .*$/u', $this->getPhoneText($row->querySelector($selector)), $zone);
			return $zone[0] ?? '';
		};

		return array_map(
			fn(\Dom\Element $row) => [$read($row, '.catalog-products-name'), $read($row, '.catalog-products-usage')],
			iterator_to_array($this->renderProduct($crops, $cropsOther, zntWaterShared: $shared)->querySelectorAll('a.util-table-row'))
		);

	}

	/**
	 * La recherche nomme déjà l'espèce : le rang ne garde que ce qu'il en dit, ses cibles, et l'intitulé d'E-Phy quand il
	 * nomme une autre culture. Un usage sans cible garde l'espèce sous un autre, où sa dose se lirait sans sa culture ; en
	 * tête, il a le nom du produit.
	 */
	public function testASearchedCropIsNotRepeatedOnEachRow(): void {

		$this->assertEquals([
			['Bouillie', 'contre bactérioseUsage E-Phy « Cultures légumières »', '4 kg/ha'],
			['', 'contre mildiou', '2 kg/ha'],
		], $this->getSearchedRows([
			$this->getCrop('Cultures légumières', 4.0, [3, 3], ['Bactériose']),
			$this->getCrop('Tomate', 2.0, [3, 3], ['Mildiou']),
		]), 'les cibles de chaque usage, sans « Tomate »');

		$this->assertEquals([
			['Bouillie', '', '2 kg/ha'],
			['', 'TomateUsage E-Phy « Cultures légumières »', '4 kg/ha'],
		], $this->getSearchedRows([
			$this->getCrop('Tomate', 2.0, [3, 3]),
			$this->getCrop('Cultures légumières', 4.0, [3, 3]),
		]), 'sans cible, le premier rang a le nom de son produit, et le second garde « Tomate » devant l\'usage d\'E-Phy');

		$this->assertEquals([
			['Bouillie', 'Usage E-Phy « Cultures légumières »', '4 kg/ha'],
			['', 'Tomate', '2 kg/ha'],
		], $this->getSearchedRows([
			$this->getCrop('Cultures légumières', 4.0, [3, 3]),
			$this->getCrop('Tomate', 2.0, [3, 3]),
		]), 'un second usage sans cible garde « Tomate », le seul mot devant sa dose');

		$this->assertEquals([
			['Bouillie', 'Usage E-Phy « Cultures légumières »', '4 kg/ha'],
			['', 'TomateZNT aquatique 20 m', '2 kg/ha'],
		], $this->getSearchedRows([
			$this->getCrop('Cultures légumières', 4.0, [3, 3]),
			['zntWaters' => [20, 20]] + $this->getCrop('Tomate', 2.0, [3, 3]),
		]), 'une zone non traitée seule ne dit pas la culture');

	}

	/** Les rangs d'un produit sous la recherche « Tomate » : son nom, l'usage et la dose que le téléphone montre. */
	private function getSearchedRows(array $crops): array {

		$document = $this->renderProduct($crops, self::NO_OTHER, new \reference\Plant(['id' => 1, 'fqn' => 'tomate', 'name' => 'Tomate']));

		return array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.catalog-products-name')),
			$this->getPhoneText($row->querySelector('.catalog-products-usage')),
			$this->getPhoneText($row->querySelector('.catalog-products-dose')),
		], iterator_to_array($document->querySelectorAll('a.util-table-row')));

	}

	private function getCrop(string $name, float $dose, array $delays, array $targets = []): array {
		return ['name' => $name, 'plant' => strtolower($name), 'targets' => $targets, 'doses' => ['kg/ha' => [$dose, $dose]], 'harvestDelays' => $delays, 'zntWaters' => []];
	}

	private function renderProduct(array $crops, array $cropsOther, \reference\Plant $ePlant = new \reference\Plant(), ?int $zntWaterShared = NULL): \Dom\HTMLDocument {

		$ePhyto = new \reference\Phyto([
			'amm' => 'TEST1',
			'name' => 'BOUILLIE',
			'biocontrol' => FALSE,
			'organic' => TRUE,
			'tool' => NULL,
			'zntWaterShared' => $zntWaterShared,
			'crops' => $crops,
			'cropsOther' => $cropsOther,
		]);

		$filters = ['plant' => $ePlant, 'target' => NULL, 'function' => NULL, 'product' => new \reference\Phyto(), 'organic' => FALSE];
		$products = ['count' => 1, 'pages' => 1, 'groups' => [['name' => 'cuivre', 'count' => 1, 'cPhyto' => new \Collection([$ePhyto])]]];

		return $this->getPhoneDocument(new \ReflectionMethod(CatalogUi::class, 'getProducts')->invoke(new CatalogUi('/forum/catalog', '/communaute/outils/produits', add: FALSE), new \structure\Structure(), $filters, $products, 0, FALSE));

	}

	private function render(string $method, \Collection $c): \Dom\HTMLDocument {
		return $this->getPhoneDocument(new \ReflectionMethod(FertilizationUi::class, $method)->invoke(new FertilizationUi(), $c));
	}

}
?>
