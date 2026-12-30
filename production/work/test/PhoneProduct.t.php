<?php
namespace work;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * « Mes produits phytosanitaires » au téléphone : chaque produit garde sa dose, dont la tête dit le nom une fois, et son
 * rang ouvre le menu de sa roue, d'où sa fiche donne le reste. Une zone non traitée y garde sa distance à côté de son nom.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome. Les produits sont
 * écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=work file=PhoneProduct
 */
class PhoneProductTest extends \Test {

	use \main\PhoneFixture;

	public function setUp(): void {
		\structure\Structure::setConnected(new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]));
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	public function testEachProductKeepsItsDose(): void {

		$html = $this->render();
		$document = $this->getPhoneDocument($html);

		$this->assertEquals(['Nom', 'Dose par défaut'], $this->getPhoneHead($document), 'la tête nomme la dose une fois');

		$this->assertEquals([
			['Bouillie bordelaise', 'Fongicide', '2,5 kg/ha'],
			['Soufre mouillable', 'AMM retirée', '12 L/ha'],
		], array_map(fn(\Dom\Element $row) => array_map(fn(string $selector) => $this->getPhoneText($row->querySelector($selector)), [
			'.util-list-subject > a', '.util-annotation', '.util-table-stack-action-text',
		]), iterator_to_array($document->querySelectorAll('.util-table-row'))), 'chaque produit, ce qu\'il fait ou son retrait, et sa dose');

		$this->assertEquals(0, $document->querySelectorAll('[data-label]')->length, 'aucun rang ne redit le nom d\'une colonne');

		$served = $this->getServedDocument($html);

		$this->assertEquals(['Nom', 'AMM', 'Dose par défaut', 'Bouillie', 'Agriculture biologique'], $this->getPhoneHead($served), 'le bureau garde ses cinq colonnes');
		$this->assertEquals([
			['2010001', '2,5 kg/ha', '300 L/ha'],
			['2010002', '12 L/ha', 'Prêt à l\'emploi'],
		], array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), array_slice(iterator_to_array($row->children), 1, 3)), iterator_to_array($served->querySelectorAll('.util-table-row'))), 'et leurs valeurs');

	}

	/** Le numéro d'AMM et la bouillie, que le bureau met en colonnes, quittent le rang : la fiche les donne. */
	public function testTheSheetKeepsWhatTheRowLeaves(): void {

		$cTool = $this->getProducts();

		$rows = array_map($this->getPhoneText(...), iterator_to_array($this->getPhoneDocument($this->render())->querySelectorAll('.util-table-row')));

		foreach([
			['2010001', '2010001', '300 L/ha'],
			['2010002', '2010002AMM retirée', 'Prêt à l\'emploi'],
		] as $position => [$amm, $ammSheet, $water]) {

			$eTool = $cTool[$position];

			$this->assertEquals([FALSE, FALSE], [str_contains($rows[$position], $amm), str_contains($rows[$position], $water)], $eTool['name'].' : le rang garde sa place pour la dose');

			$sheet = $this->getPhoneDocument(new ToolUi()->display(new \structure\Structure(['id' => \structure\FixtureLib::F1]), $eTool)->body);

			$entries = array_combine(...array_map(fn(string $selector) => array_map($this->getPhoneText(...), iterator_to_array($sheet->querySelectorAll('.util-presentation > '.$selector))), ['dt', 'dd']));

			$this->assertEquals([$ammSheet, $water], [$entries['AMM'] ?? NULL, $entries['Bouillie'] ?? NULL], $eTool['name'].' : sa fiche donne le numéro et la bouillie');

		}

	}

	/** La fiche, que le nom ouvre au bureau, est la première entrée du menu : c'est elle qui porte l'AMM et la bouillie. */
	public function testARowOpensItsMenu(): void {

		$rows = iterator_to_array($this->getPhoneDocument($this->render())->querySelectorAll('.util-table-row'));

		$this->assertEquals([
			[TRUE, ['Voir la fiche', 'Modifier le produit', 'Ne plus utiliser le produit', 'Supprimer le produit']],
			[TRUE, ['Voir la fiche', 'Modifier le produit', 'Réutiliser le produit', 'Supprimer le produit']],
		], array_map(fn(\Dom\Element $row) => [
			$row->classList->contains('util-table-row-open') and $row->querySelector('.dropdown-toggle')->classList->contains('util-table-row-menu'),
			array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.dropdown-item'))),
		], $rows), 'aucune roue sur un rang : le rang entier ouvre son menu');

		foreach($rows as $position => $row) {

			$name = $row->querySelector('.util-list-subject > a');
			$item = $row->querySelector('.dropdown-item');

			$url = ToolUi::url(new Tool(['id' => $position + 11]));

			$this->assertEquals([$url, $url], [$name->getAttribute('href'), $item->getAttribute('href')], 'la première entrée mène où mène le nom');
			$this->assertTrue($name->classList->contains('util-table-row-name') and $item->classList->contains('hide-md-up'), 'le nom est un lien au bureau, l\'entrée au téléphone');

		}

	}

	/** La liste du matériel, qui partage cette roue, la garde sans l'entrée de la fiche. */
	public function testTheEquipmentKeepsItsGear(): void {

		$document = $this->getServedDocument(new ToolUi()->getDropdown(new Tool(['id' => 11, 'name' => 'Pulvérisateur', 'status' => Tool::ACTIVE]), NULL));

		$this->assertEquals(['Modifier le matériel', 'Désactiver le matériel', 'Supprimer le matériel'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.dropdown-item'))), 'les trois gestes du matériel');
		$this->assertEquals(0, $document->querySelectorAll('.util-table-row-menu')->length, 'et sa roue');

	}

	/** Le nom d'une zone et sa distance passent à la ligne ensemble : « 50 m » seul en tête de ligne ne dit rien. */
	public function testAZoneKeepsItsDistance(): void {

		$ePhytoUsage = new \reference\PhytoUsage(['zntWater' => 50, 'zntArthropods' => NULL, 'zntPlants' => 5]);

		foreach([
			'ZNT aquatique 50 m, plantes 5 m' => [TRUE, ['aquatique 50 m', 'plantes 5 m']],
			'Aquatique 50 m, plantes 5 m' => [FALSE, ['Aquatique 50 m', 'plantes 5 m']],
		] as $text => [$prefix, $zones]) {

			$document = $this->getPhoneDocument(RoutineUi::getZnt($ePhytoUsage, $prefix));

			$this->assertEquals($text, $this->getPhoneText($document->body), 'les zones que l\'usage fixe, sous le sigle ou sous le libellé qui le porte');
			$this->assertEquals($zones, array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.util-unit'))), 'chacune d\'un seul tenant');

		}

	}

	private function render(): string {
		return new RoutineUi()->getListPhyto($this->getProducts());
	}

	private function getProducts(): \Collection {

		$product = fn(int $id, string $name, string $status, array $value, \reference\Phyto $ePhyto) => new Tool([
			'id' => $id,
			'name' => $name,
			'status' => $status,
			'routineName' => 'phyto',
			'routineValue' => $value + ['functions' => NULL, 'water' => NULL, 'organic' => FALSE, 'readyToUse' => FALSE, 'formulation' => NULL],
			'ePhyto' => $ePhyto,
			'cPhytoUsage' => new \Collection(),
			'action' => new Action(),
			'vignette' => NULL,
			'stock' => NULL,
			'comment' => NULL,
		]);

		return new \Collection([
			$product(11, 'Bouillie bordelaise', Tool::ACTIVE, ['amm' => '2010001', 'dose' => 2.5, 'unit' => 'kg/ha', 'water' => 300, 'functions' => 'Fongicide'], new \reference\Phyto(['id' => 1, 'status' => \reference\Phyto::AUTHORIZED])),
			$product(12, 'Soufre mouillable', Tool::INACTIVE, ['amm' => '2010002', 'dose' => 12.0, 'unit' => 'L/ha', 'readyToUse' => TRUE], new \reference\Phyto()),
		]);

	}

}
?>
