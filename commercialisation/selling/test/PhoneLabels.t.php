<?php
namespace selling;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les ventes dont on imprime les étiquettes de colisage (`SaleUi::getLabels()`), au téléphone : un rang par vente, que l'on
 * coche par le nom de son client, et le compte des ventes cochées à côté du bouton.
 *
 * Les cas lisent ce que le téléphone montre (`PhoneFixture`), sauf un, qui lit le bureau, et celui du compte, joué sous node
 * (`ScreenNodeFixture`). Le rendu, la barre qui reste en vue et le lien du client qui ne s'ouvre plus au téléphone se jugent
 * dans Chrome. Les ventes sont écrites à la main : aucune base n'est lue. L'envoi des ventes cochées et le document sont
 * dans `PdfDocuments`.
 *
 * Lancement : dev/test package=selling file=PhoneLabels
 */
class PhoneLabelsTest extends \Test {

	use \main\PhoneFixture;
	use \util\ScreenNodeFixture;

	/** Un nom de 50 signes, à échapper : coupé ou écrit deux fois, il se lit dans la différence. */
	const NAME_LONG = 'Fromagerie <des Hauts Plateaux> du Cézallier & Fils';

	const COLOR = '#1a2b3c';

	/** La case, le client, la date, puis le numéro, les articles et le montant, que des colonnes portaient. */
	public function testARowSaysWhichSaleItIs(): void {

		$document = $this->getPhoneDocument($this->getLabels([
			$this->getSale(101),
			$this->getSale(102, ['customer' => $this->getCustomer(52, self::NAME_LONG), 'items' => 12, 'priceExcludingVat' => 12345.6, 'deliveredAt' => '2026-11-09']),
			$this->getSale(103, ['items' => 0, 'priceExcludingVat' => NULL]),
		]));

		$this->assertEquals([
			['', 'Épicerie du Lac', '28/10/2026', 'n° 1101 · 1 article · 10,00 € HT'],
			['', self::NAME_LONG, '09/11/2026', 'n° 1102 · 12 articles · 12 345,60 € HT'],
			['', 'Épicerie du Lac', '28/10/2026', 'n° 1103 · 0 article'],
		], $this->readCells($document));

		$this->assertTrue(str_contains($document->querySelector('tbody > tr')->textContent, "n°\u{a0}1101 · 1\u{a0}article · 10,00\u{a0}€ HT"), 'aucun nombre ne quitte son mot en fin de ligne');

	}

	/** Deux ventes du même client : toucher le nom coche celle de son rang sans rien ouvrir, et la couleur du client reste. */
	public function testTheNameChecksTheSaleOfItsRow(): void {

		$document = $this->getPhoneDocument($this->getLabels([
			$this->getSale(101),
			$this->getSale(102),
			$this->getSale(103, ['customer' => $this->getCustomer(52, self::NAME_LONG, color: NULL)]),
		]));

		$rows = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {

			$label = $row->querySelector('label');
			$box = $document->getElementById($label->getAttribute('for'));

			$rows[] = [$box?->getAttribute('value'), $row->contains($box), $this->getPhoneText($label), str_contains($label->innerHTML, self::COLOR), $this->countLinks($row)];

		}

		$this->assertEquals([
			['101', TRUE, 'Épicerie du Lac', TRUE, 0],
			['102', TRUE, 'Épicerie du Lac', TRUE, 0],
			['103', TRUE, self::NAME_LONG, FALSE, 0],
		], $rows, 'la vente, sa case dans le rang, le nom, sa couleur, les liens qu\'un doigt atteint');

	}

	public function testTheFormSendsTheSalesOfItsList(): void {

		$form = $this->getPhoneDocument($this->getLabels([$this->getSale(101), $this->getSale(102)]))->querySelector('form');

		$this->assertEquals('/selling/sale:downloadLabels', $form->getAttribute('action'));

		$this->assertEquals([
			['id', '41', FALSE],
			['checkSales', '1', FALSE],
			['sales[]', '101', FALSE],
			['sales[]', '102', FALSE],
		], array_map(fn(\Dom\Element $input) => [$input->getAttribute('name'), $input->getAttribute('value'), $input->hasAttribute('checked')], iterator_to_array($form->querySelectorAll('input[name]'))), 'aucune vente cochée d\'avance');

		$this->assertEquals(['Générer les étiquettes'], array_map($this->getPhoneText(...), iterator_to_array($form->querySelectorAll('button'))));

	}

	/** Le compte suit chaque case, et une page rendue avec des cases déjà cochées les compte. */
	public function testTheCountFollowsTheCheckedSales(): void {

		$labels = $this->getLabels([$this->getSale(101), $this->getSale(102), $this->getSale(103)]);
		$checked = str_replace(['value="101"', 'value="102"'], ['value="101" checked="checked"', 'value="102" checked="checked"'], $labels, $count);

		$this->assertEquals(2, $count, 'deux ventes cochées d\'avance');

		$this->assertEquals(
			['0 vente cochée', '1 vente cochée', '2 ventes cochées', '3 ventes cochées', '2 ventes cochées', '1 vente cochée', '0 vente cochée'],
			$this->playCount($labels, [0, 1, 2, 1, 0, 2])
		);

		$this->assertEquals(['2 ventes cochées', '3 ventes cochées'], $this->playCount($checked, [2]));

	}

	/** Le bureau garde ses colonnes, leurs textes et leurs deux liens. */
	public function testTheDeskKeepsItsSales(): void {

		$html = $this->getLabels([
			$this->getSale(101),
			$this->getSale(102, ['customer' => $this->getCustomer(52, self::NAME_LONG), 'items' => 12, 'priceExcludingVat' => 12345.6]),
			$this->getSale(103, ['items' => 0, 'priceExcludingVat' => NULL]),
		]);

		$document = $this->getDesktopDocument($html);

		$this->assertEquals(['Vente', 'Client', 'Date', 'Montant', 'Articles'], $this->getPhoneHead($document));

		$this->assertEquals([
			['', '1101', 'Épicerie du Lac', '28/10/2026', '10,00 € HT', '1'],
			['', '1102', self::NAME_LONG, '28/10/2026', '12 345,60 € HT', '12'],
			['', '1103', 'Épicerie du Lac', '28/10/2026', '', '0'],
		], $this->readCells($document));

		$this->assertEquals([
			['/vente/101', '/client/51'],
			['/vente/102', '/client/52'],
			['/vente/103', '/client/51'],
		], array_map(
			fn(\Dom\Element $row) => array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a'))),
			iterator_to_array($document->querySelectorAll('tbody > tr'))
		));

		// Le compte n'a pas de texte avant son script : c'est l'élément qui manque au bureau, et le téléphone en est le témoin
		$this->assertEquals([0, 1], array_map(fn(\Dom\HTMLDocument $document) => $document->querySelectorAll('[data-count]')->length, [$document, $this->getPhoneDocument($html)]), 'le bureau ne montre pas le compte');
		$this->assertEquals(['Générer les étiquettes'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelector('form')->querySelectorAll('button'))));

	}

	/** Sans vente à étiqueter, la page le dit et garde les étiquettes vides. */
	public function testNoSaleLeavesTheEmptyLabels(): void {

		$document = $this->getPhoneDocument($this->getLabels([]));

		$this->assertTrue(str_contains($this->getPhoneText($document->body), 'Il n\'y a aucune vente confirmée ou préparée.'));
		$this->assertEquals(['Générer des étiquettes vides'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('form button'))));

	}

	private function getLabels(array $sales): string {

		$eStructure = new \structure\Structure([
			'id' => 41,
			'logo' => NULL,
			'legalName' => 'EARL du décor',
			'legalCity' => NULL,
			'organic' => \structure\Structure::NO,
		]);

		return '<div>'.new SaleUi()->getLabels($eStructure, new \Collection($sales)).'</div>';

	}

	/** Ce que la barre dit à l'ouverture de la page, puis après chaque case touchée, par son rang dans la liste. */
	private function playCount(string $screen, array $ranks): ?array {

		return $this->playScreen(['main/main/static/js/basketBar.js', 'commercialisation/selling/static/js/sale.js'], ['labels' => $screen], [], '

			open(screens.labels);

			const boxes = document.querySelectorAll("[name=\"sales[]\"]");
			const read = () => get("[data-count]").textContent;

			return [read(), ...'.json_encode($ranks).'.map(rank => {
				click(boxes[rank]);
				return read();
			})];

		');

	}

	private function readCells(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)), iterator_to_array($document->querySelectorAll('tbody > tr')));
	}

	/** Les liens qu'un doigt atteint dans un rang : le socle rend inerte le nom qui porte util-table-row-name. */
	private function countLinks(\Dom\Element $row): int {
		return $row->querySelectorAll('a:not(.util-table-row-name)')->length;
	}

	private function getSale(int $id, array $values = []): Sale {

		return new Sale($values + [
			'id' => $id,
			'document' => 1000 + $id,
			'customer' => $this->getCustomer(51, 'Épicerie du Lac'),
			'deliveredAt' => '2026-10-28',
			'items' => 1,
			'taxes' => Sale::EXCLUDING,
			'hasVat' => TRUE,
			'priceExcludingVat' => 10.0,
		]);

	}

	private function getCustomer(int $id, string $name, ?string $color = self::COLOR): Customer {
		return new Customer(['id' => $id, 'name' => $name, 'type' => Customer::PRO, 'color' => $color]);
	}

}
?>
