<?php
namespace external;

/**
 * Les chiffres d'un ticket de balance dont la lecture fait douter, que l'écran marque d'un « ! » orange
 * (`LineLib::fillStates()`, `figures`) : un poids non lu, un prix unitaire loin du prix habituel de son
 * produit ou de son numéro sur les rapports déjà importés de la même balance, un numéro qui recule, le
 * « Divers » ajouté par la lecture. Les tickets sont ceux du décor (`ImportFixtureTest`), sur des
 * balances que la structure de décor n'a jamais importées.
 *
 * Lancement : dev/test package=external file=DoubtFigure
 */
class DoubtFigureTest extends ImportFixtureTest {

	/** Aubergine Violette, 5,150 kg pour 28,35 €, soit 5,50 € le kg */
	const AUBERGINE = 4;

	/** Betterave Vrac, 8,445 kg pour 29,11 €, soit 3,45 € le kg */
	const BETTERAVE = 5;

	/** Haricot Vert, numéro 58, 5,605 kg pour 54,93 €, soit 9,80 € le kg */
	const HARICOT = 19;

	/** Navet Vrac, numéro 67, 11,515 kg pour 40,32 €, soit 3,50 € le kg */
	const NAVET = 20;

	public function testAPriceFarFromTheUsualOneIsMarked(): void {

		$this->setClock(self::NOW);

		$this->createImported('91', 3);

		$articles = self::ARTICLES;
		$articles[self::AUBERGINE][2] = 51.5;
		$articles[self::BETTERAVE][2] = 6.5;

		$eDocument = $this->createScale('91', '20261004001', $articles);
		$cLine = $this->fillStates($eDocument);

		$eLineAubergine = $this->getLine($cLine, 'Aubergine Violette');
		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 0.55, 'usual' => 5.5, 'by' => 'number']], $eLineAubergine['figures'], 'dix fois sous son prix habituel, avec les deux prix');

		$eLineBetterave = $this->getLine($cLine, 'Betterave Vrac');
		$this->assertEquals([], $eLineBetterave['figures'], 'un prix de saison, 4,48 € le kg pour 3,45 €, reste dans les bornes');

		$this->assertEquals(1, $cLine->find(fn(Line $eLine) => $eLine['figures'] !== [])->count(), 'seule l\'aubergine est marquée');
		$this->assertTrue(DocumentLib::getControl($eDocument, LineLib::getByDocument($eDocument), $this->eStructure)['ready'], 'un prix inhabituel ne retient pas l\'import');

	}

	public function testOnlyTheImportedReportsOfTheSameScaleCount(): void {

		$this->setClock(self::NOW);

		$this->createImported('92', 2);
		$this->createScale('93', '20261002001');

		$articles = self::ARTICLES;
		$articles[self::AUBERGINE][2] = 51.5;

		$eDocument = $this->createScale('93', '20261004002', $articles);

		$this->assertEquals([], LineLib::getPricesUsualByDocument($eDocument, LineLib::getByDocument($eDocument)), 'un rapport lu mais pas importé, ni ceux d\'une autre balance, ne donnent de prix habituel');
		$this->assertEquals([], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures']);

	}

	public function testTheMedianOfTheReportsIsTheUsualPrice(): void {

		$this->setClock(self::NOW);

		$this->createImported('94', 2);

		$articles = self::ARTICLES;
		$articles[self::AUBERGINE][2] = 0.515;

		$this->createImported('94', 1, $articles);

		$articles = self::ARTICLES;
		$articles[self::AUBERGINE][2] = 1.705;

		$eDocument = $this->createScale('94', '20261004003', $articles);

		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 16.63, 'usual' => 5.5, 'by' => 'number']], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'trois fois au-dessus de la médiane, qu\'un rapport à 55 € le kg ne déplace pas');

	}

	public function testAReportComparesToItsScaleAndToTheReportsWithoutScale(): void {

		$this->setClock(self::NOW);

		$this->createImported(NULL, 3);
		$this->createImported('98', 3, $this->getArticlesAubergine(51.5));

		$eDocument = $this->createScale('97', '20261004007', $this->getArticlesAubergine(2.5));

		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 11.34, 'usual' => 5.5, 'by' => 'number']], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'deux fois au-dessus du prix des rapports sans balance lue, ceux de la balance 98 ne comptant pas');

	}

	public function testAReportWithoutScaleComparesToAllReports(): void {

		$this->setClock(self::NOW);

		$this->createImported('96', 3);

		$eDocument = $this->createScale(NULL, '20261004011', $this->getArticlesAubergine(2.5));

		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 11.34, 'usual' => 5.5, 'by' => 'number']], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'un rapport qui ne dit pas sa balance se compare aux rapports de toutes');

	}

	public function testAnAssociatedLineComparesToItsProduct(): void {

		$this->setClock(self::NOW);

		$eProduct = $this->createProduct('Aubergine', privatePrice: 5.5);

		$this->createImported('99', 3, products: ['Aubergine Violette' => $eProduct]);

		// La ligne lue sous le numéro 6 en porte un autre, et garde le produit associé
		$articles = $this->getArticlesAubergine(51.5);
		$articles[self::AUBERGINE][0] = '7';

		$eDocument = $this->createScale('99', '20261004008', $articles);
		$this->associate($eDocument, ['Aubergine Violette' => $eProduct]);

		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 0.55, 'usual' => 5.5, 'by' => 'product']], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'le prix habituel du produit associé, quel que soit le numéro');

	}

	public function testANumberCarryingTheNeighbourProductIsMarked(): void {

		$this->setClock(self::NOW);

		$eProductHaricot = $this->createProduct('Haricot');
		$eProductNavet = $this->createProduct('Navet');

		$this->createImported('88', 3, products: ['Haricot Vert' => $eProductHaricot, 'Navet Vrac' => $eProductNavet]);

		// Le numéro et le libellé du haricot, la quantité et le montant du navet, et le produit du navet : le
		// prix lu tient pour le produit, pas pour le numéro
		$articles = self::ARTICLES;
		[$articles[self::HARICOT][2], $articles[self::HARICOT][4]] = [self::ARTICLES[self::NAVET][2], self::ARTICLES[self::NAVET][4]];

		$eDocument = $this->createScale('88', '20261004012', $articles);
		$this->associate($eDocument, ['Haricot Vert' => $eProductNavet]);

		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 3.5, 'usual' => 9.8, 'by' => 'number']], $this->getLine($this->fillStates($eDocument), 'Haricot Vert')['figures'], 'loin du prix habituel du numéro 58, quand le produit associé ne s\'en écarte pas');

	}

	public function testAVaryingPriceHasNoUsualPrice(): void {

		$this->setClock(self::NOW);

		$this->createImported('90', 1);
		$this->createImported('90', 1, $this->getArticlesAubergine(1.03), suffix: 'b');
		$this->createImported('90', 1, $this->getArticlesAubergine(2.06), suffix: 'c');

		$eDocument = $this->createScale('90', '20261004009', $this->getArticlesAubergine(51.5));

		$this->assertEquals([], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'trois prix sans majorité, 5,50, 27,52 et 13,76 € le kg : pas de prix habituel');

	}

	public function testTwoCloseReportsGiveTheUsualPrice(): void {

		$this->setClock(self::NOW);

		$this->createImported('89', 1);
		$this->createImported('89', 1, $this->getArticlesAubergine(4.8), suffix: 'b');

		$eDocument = $this->createScale('89', '20261004010', $this->getArticlesAubergine(51.5));

		$this->assertEquals(['quantity' => ['doubt' => 'price', 'price' => 0.55, 'usual' => 5.71, 'by' => 'number']], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'deux prix à 5,50 et 5,91 € le kg, à moins de 10 % l\'un de l\'autre');

	}

	public function testTwoDistantReportsGiveNoUsualPrice(): void {

		$this->setClock(self::NOW);

		$this->createImported('87', 1);
		$this->createImported('87', 1, $this->getArticlesAubergine(4.5), suffix: 'b');

		$eDocument = $this->createScale('87', '20261004013', $this->getArticlesAubergine(51.5));

		$this->assertEquals([], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'deux prix à 5,50 et 6,30 € le kg, à plus de 10 % l\'un de l\'autre');

	}

	public function testOneReportGivesNoUsualPrice(): void {

		$this->setClock(self::NOW);

		$this->createImported('86', 1);

		$eDocument = $this->createScale('86', '20261004014', $this->getArticlesAubergine(51.5));

		$this->assertEquals([], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures']);

	}

	public function testAWeightNotReadIsMarkedAndHoldsTheImport(): void {

		$this->setClock(self::NOW);

		$this->createImported('95', 1);

		$articles = self::ARTICLES;
		$articles[self::AUBERGINE][2] = 0.0;

		$eDocument = $this->createScale('95', '20261004004', $articles);

		$this->assertEquals(['quantity' => ['doubt' => 'weight']], $this->getLine($this->fillStates($eDocument), 'Aubergine Violette')['figures'], 'le poids et non le prix, qui ne se calcule pas');
		$this->assertFalse(DocumentLib::getControl($eDocument, LineLib::getByDocument($eDocument), $this->eStructure)['ready']);

	}

	public function testANumberGoingBackIsMarked(): void {

		$this->setClock(self::NOW);

		$articles = self::ARTICLES;
		[$articles[self::AUBERGINE], $articles[self::BETTERAVE]] = [$articles[self::BETTERAVE], $articles[self::AUBERGINE]];

		$eDocument = $this->createScale('96', '20261004005', $articles);
		$cLine = $this->fillStates($eDocument);

		$this->assertEquals(['number' => ['doubt' => 'numbers', 'previous' => 9]], $this->getLine($cLine, 'Aubergine Violette')['figures']);
		$this->assertEquals([], $this->getLine($cLine, 'Betterave Vrac')['figures'], 'le numéro qui précède n\'est pas en cause');

	}

	public function testTheRemainderAddedByTheReadingIsMarked(): void {

		$this->setClock(self::NOW);

		$articles = self::ARTICLES;
		unset($articles[self::AUBERGINE]);

		$eDocument = $this->createScale('97', '20261004006', $articles);
		$cLine = $this->fillStates($eDocument);

		$cLineMarked = $cLine->find(fn(Line $eLine) => $eLine['figures'] !== []);

		$this->assertEquals(1, $cLineMarked->count());
		$this->assertTrue(DocumentLib::isRemainder($cLineMarked->first()));
		$this->assertEquals(['amount' => ['doubt' => 'remainder']], $cLineMarked->first()['figures']);
		$this->assertEquals(28.35, $cLineMarked->first()['amountIncludingVat'], 'le « Divers » reprend l\'aubergine perdue');

	}

	/**
	 * Les rapports déjà importés d'une balance. Le statut s'écrit en direct : l'import passe par la vente
	 * entière (client, date, produits), dont ce test n'éprouve rien, et seul le statut fait d'un rapport
	 * un repère de prix.
	 */
	private function createImported(?string $scale, int $count, array $articles = self::ARTICLES, array $products = [], string $suffix = ''): void {

		for($index = 0; $index < $count; $index++) {

			$eDocument = $this->createScale($scale, '2026092'.$scale.$count.$index.$suffix, $articles);

			if($products !== []) {
				$this->associate($eDocument, $products);
			}

			$eDocument['status'] = Document::IMPORTED;

			Document::model()->select(['status'])->update($eDocument);

		}

	}

	/** Les articles d'exemple, l'aubergine lue à `$quantity` kg pour ses 28,35 €. */
	private function getArticlesAubergine(float $quantity): array {

		$articles = self::ARTICLES;
		$articles[self::AUBERGINE][2] = $quantity;

		return $articles;

	}

	private function createScale(?string $scale, string $report, array $articles = self::ARTICLES): Document {

		return $this->createDocument($articles, ['balance' => $scale, 'rapport' => $report] + self::HEADER, files: 1);

	}

	private function fillStates(Document $eDocument): \Collection {

		$cLine = LineLib::getByDocument($eDocument);
		$control = DocumentLib::getControl($eDocument, $cLine, $this->eStructure);

		LineLib::fillStates($cLine, $control, $control['suggestions'], LineLib::getPricesUsualByDocument($eDocument, $cLine));

		return $cLine;

	}

	private function getLine(\Collection $cLine, string $label): Line {

		return $cLine->find(fn(Line $eLine) => $eLine['label'] === $label)->first();

	}

}
