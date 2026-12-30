<?php
namespace quotation;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les relevés de prix ouverts à tous, lus au téléphone : la tête nomme le produit et le nombre de producteurs, et chaque
 * rang garde les siens. Le rendu à 360 px se juge dans Chrome.
 *
 * Les cotations sont écrites à la main, sans base. Toutes portent un prix : seules celles de `PublicUi::SAMPLE_QUOTATIONS`
 * le montrent, le reste étant la contrepartie des contributeurs.
 *
 * Lancement : dev/test package=quotation file=PhonePublic
 */
class PhonePublicTest extends \Test {

	use \main\PhoneFixture;

	public function testEachRowKeepsItsCountAndLeadsToTheContribution(): void {

		$document = $this->render(new PublicUi());

		$this->assertEquals(['Produit', 'Producteurs'], $this->getPhoneHead($document), 'la tête du téléphone');

		$url = ContributeUi::url();

		$this->assertEquals([
			['Carotte par kg', '385', '3,31 €', $url],
			['Carotte par botte', '276', '', $url],
			['Poireau par kg', '41', '', $url],
		], $this->getRows($document), 'le produit, ses producteurs, son prix s\'il est ouvert à tous, et la contribution');

		// La page servie en entier, et non ce que le téléphone en montre : un prix caché par une classe se lit dans sa source.
		$this->assertEquals(FALSE, str_contains($this->getReport(new PublicUi()), '1,87'), 'un prix réservé ne sort nulle part de la page');

	}

	public function testARowWithNowhereToContributeKeepsItsCount(): void {

		$document = $this->render(new PublicUi(TRUE));

		$this->assertEquals([
			['Carotte par kg', '385', '3,31 €', NULL],
			['Carotte par botte', '276', '', NULL],
			['Poireau par kg', '41', '', NULL],
		], $this->getRows($document), 'un compte sans ferme où donner ses prix lit les mêmes nombres, sans lien');

	}

	private function getReport(PublicUi $ui): string {

		$eSector = new Sector(['id' => 1, 'name' => 'Légumes']);

		$quotation = fn(string $name, ?string $plant, array $unit, int $n, float $price) => new Quotation([
			'name' => $name,
			'sector' => $eSector,
			'plant' => ($plant === NULL) ? new \plant\Plant() : new \plant\Plant(['id' => 1, 'fqn' => $plant, 'name' => $name, 'vignette' => NULL]),
			'unit' => new \product\Unit(['id' => 1] + $unit),
			'resultPrivate' => ['n' => $n, 'price' => $price],
		]);

		$cQuotation = new \Collection([
			$quotation('Carotte', 'carotte', ['fqn' => 'kg', 'singular' => 'kg'], 385, 3.31),
			$quotation('Carotte', 'carotte', ['fqn' => 'bunch', 'singular' => 'botte'], 276, 1.87),
			$quotation('Poireau', NULL, ['fqn' => 'kg', 'singular' => 'kg'], 41, 1.87),
		]);

		return $ui->getReport(647, '2026-12-17', $cQuotation, new \Collection([$eSector]));

	}

	private function render(PublicUi $ui): \Dom\HTMLDocument {

		$document = $this->getPhoneDocument($this->getReport($ui));

		// Les colonnes réservées ne se montrent que dès 992 px, par la feuille de la page.
		foreach($document->querySelectorAll('.quotation-public-locked') as $node) {
			$node->remove();
		}

		return $document;

	}

	/** Chaque rang : le nom, le nombre, le prix, et l'adresse du chevron, celle que le rang entier ouvre au téléphone. */
	private function getRows(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.quotation-table-name')),
			$this->getPhoneText($row->querySelector('.quotation-table-structures')),
			$this->getPhoneText($row->querySelector('.quotation-table-price')),
			$row->querySelector('.quotation-table-structures a')?->getAttribute('href'),
		], iterator_to_array($document->querySelectorAll('.quotation-public-table > .util-table-row')));

	}

}
?>
