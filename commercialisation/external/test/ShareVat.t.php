<?php
namespace external;

/**
 * Un document qui n'imprime sa TVA qu'au total, par taux : la lecture la répartit sur ses lignes. Chaque
 * cas passe par la file de lecture et relit les lignes en base, sauf ceux qu'aucune lecture n'ajoute à
 * ce contrat, joués sur `ReadLib::shareVat()` seule ; les parts attendues sont calculées à la main.
 *
 * Lancement : dev/test package=external file=ShareVat
 */
class ShareVatTest extends ImportFixtureTest {

	/** 24,90 € HT à 5,5 %, soit 1,37 € de TVA, et 11,14 € HT à 20 %, soit 2,23 €. */
	const INVOICE = [
		'type' => 'facture',
		'numero' => 'F-2026-77',
		'date_document' => '2026-10-01',
		'base' => 'ht',
		'total' => 39.64,
		'tva' => 3.60,
		'tva_par_taux' => [
			['taux' => 5.5, 'base' => 24.90, 'tva' => 1.37],
			['taux' => 20, 'base' => 11.14, 'tva' => 2.23],
		],
		'acquittee' => FALSE,
	];

	/** 8,05 € TTC à 5,5 %, dont 0,42 € de TVA. */
	const RECEIPT = [
		'type' => 'caisse',
		'numero' => '000777',
		'date_document' => '2026-10-04',
		'base' => 'ttc',
		'total' => 8.05,
		'tva' => 0.42,
		'tva_par_taux' => [
			['taux' => 5.5, 'base' => 7.63, 'tva' => 0.42],
		],
	];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	public function testInvoiceSharesTheVatOfEachRateOnItsLines(): void {

		$eDocument = $this->readDocument(self::INVOICE, $this->getArticlesInvoice(), pdf: TRUE);

		$this->assertLines([
			'Carottes' => [5.5, 0.56, 10.66],
			'Confiture' => [20.0, 0.67, 4.00],
			'Persil' => [5.5, 0.26, 4.91],
			'Tisane' => [20.0, 0.23, 1.36],
			'Navets' => [5.5, 0.55, 10.70],
			'Miel' => [20.0, 1.33, 8.01],
		], $eDocument);

		$this->assertGaps(0.0, 0.0, $eDocument);

	}

	/**
	 * La part de chaque ligne va jusqu'à l'article de la vente, sans être recalculée depuis le taux.
	 */
	public function testImportedSaleKeepsTheShares(): void {

		$eDocument = $this->readDocument(self::INVOICE, $this->getArticlesInvoice(), pdf: TRUE, eCustomer: $this->createCustomer(\selling\Customer::PRO, NULL));

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			$eLine['free'] = TRUE;
			LineLib::update($eLine, ['free']);
		}

		// La facture du décor n'imprime pas d'émetteur : la lecture le laisse à confirmer
		DocumentLib::confirmSeller($this->getDocument($eDocument));

		$eSale = ImportLib::import($this->getDocument($eDocument), [
			'deliveredAt' => '2026-10-01',
			'paid' => '0',
			'payments' => $this->getPaymentsInput([\payment\MethodLib::CASH => 39.64]),
		]);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals(39.64, $eSale['priceIncludingVat']);
		$this->assertEquals(3.60, $eSale['vat']);

		$items = array_map(fn(\selling\Item $eItem) => [$eItem['vatRate'], round($eItem['vat'], 2)], $this->getSaleItems($eSale));
		ksort($items);

		$this->assertEquals([
			'Carottes' => [5.5, 0.56],
			'Confiture' => [20.0, 0.67],
			'Miel' => [20.0, 1.33],
			'Navets' => [5.5, 0.55],
			'Persil' => [5.5, 0.26],
			'Tisane' => [20.0, 0.23],
		], $items);

	}

	/**
	 * Un ticket TTC à un seul taux, qu'aucune ligne n'imprime : le montant payé ne bouge pas.
	 */
	public function testReceiptSharesItsOnlyRate(): void {

		$eDocument = $this->readDocument(self::RECEIPT, $this->getArticlesReceipt());

		$this->assertLines([
			'Carottes' => [5.5, 0.10, 2.00],
			'Navets' => [5.5, 0.10, 1.95],
			'Persil' => [5.5, 0.22, 4.10],
		], $eDocument);

		$this->assertGaps(0.0, 0.0, $eDocument);

	}

	/**
	 * Une caisse imprime souvent tous ses taux, ceux à zéro compris (`Read::testReadBalanceWithoutArticles()`) :
	 * un seul a de la TVA, celui des lignes.
	 */
	public function testReceiptIgnoresTheRatesPrintedAtZero(): void {

		$eDocument = $this->readDocument([
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 7.63, 'tva' => 0.42],
				['taux' => 10, 'base' => 0.00, 'tva' => 0.00],
				['taux' => 20, 'base' => 0.00, 'tva' => 0.00],
			],
		] + self::RECEIPT, $this->getArticlesReceipt());

		$this->assertLines([
			'Carottes' => [5.5, 0.10, 2.00],
			'Navets' => [5.5, 0.10, 1.95],
			'Persil' => [5.5, 0.22, 4.10],
		], $eDocument);

	}

	/**
	 * Le même taux sur deux rangées, marchandises puis port : les lignes de ce taux se partagent la TVA des deux.
	 */
	public function testSameRateOnTwoRows(): void {

		$eDocument = $this->readDocument([
			'total' => 116.05,
			'tva' => 6.05,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50],
				['taux' => 5.5, 'base' => 10.00, 'tva' => 0.55],
			],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 100.00, 5.5),
			$this->getArticle('Port', 10.00, 5.5),
		], pdf: TRUE);

		$this->assertLines([
			'Carottes' => [5.5, 5.50, 105.50],
			'Port' => [5.5, 0.55, 10.55],
		], $eDocument);

	}

	/**
	 * Une remise en ligne négative retire sa part de TVA.
	 */
	public function testDiscountLineTakesANegativeShare(): void {

		// 50,00 - 10,00 + 30,10 = 70,10 € HT, dont 3,86 € de TVA
		$eDocument = $this->readDocument([
			'total' => 73.96,
			'tva' => 3.86,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 70.10, 'tva' => 3.86]],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 50.00, 5.5),
			$this->getArticle('Remise', -10.00, 5.5),
			$this->getArticle('Navets', 30.10, 5.5),
		], pdf: TRUE);

		$this->assertLines([
			'Carottes' => [5.5, 2.75, 52.75],
			'Remise' => [5.5, -0.55, -10.55],
			'Navets' => [5.5, 1.66, 31.76],
		], $eDocument);

		$this->assertGaps(0.0, 0.0, $eDocument);

	}

	/**
	 * Un article offert en fin de facture ne prend pas le centime d'arrondi des autres.
	 */
	public function testFreeLastLineStaysAtZero(): void {

		$eDocument = $this->readDocument([
			'total' => 26.27,
			'tva' => 1.37,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 24.90, 'tva' => 1.37]],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 10.10, 5.5),
			$this->getArticle('Persil', 4.65, 5.5),
			$this->getArticle('Navets', 10.15, 5.5),
			$this->getArticle('Ciboulette offerte', 0.00, 5.5),
		], pdf: TRUE);

		$cLine = LineLib::getByDocument($eDocument);

		$this->assertEquals(4, $cLine->count());
		$this->assertEquals(1.37, round($cLine->sum('vatAmount'), 2), 'la TVA imprimée reste répartie en entier');
		$this->assertEquals('Ciboulette offerte', $cLine->last()['label']);
		$this->assertEquals([0.0, 0.0], [$cLine->last()['vatAmount'], $cLine->last()['amountIncludingVat']], 'un article offert n\'a ni TVA ni montant');

	}

	/**
	 * Les centimes d'arrondi d'une longue facture ne s'accumulent pas sur une petite dernière ligne, dont
	 * la TVA deviendrait négative : 0,20 € HT à 5,5 % en portent 0,01 €, à un centime près.
	 */
	public function testSmallLastLineKeepsAPlausibleShare(): void {

		$articles = [];

		for($position = 1; $position <= 12; $position++) {
			$articles[] = $this->getArticle('Panier '.$position, 10.10, 5.5);
		}

		$articles[] = $this->getArticle('Persil', 0.20, 5.5);

		// 12 × 10,10 + 0,20 = 121,40 € HT, dont 6,68 € de TVA
		$eDocument = $this->readDocument([
			'total' => 128.08,
			'tva' => 6.68,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 121.40, 'tva' => 6.68]],
		] + self::INVOICE, $articles, pdf: TRUE);

		$cLine = LineLib::getByDocument($eDocument);

		$this->assertEquals(13, $cLine->count());
		$this->assertEquals(6.68, round($cLine->sum('vatAmount'), 2), 'la TVA imprimée reste répartie en entier');

		$vat = $cLine->last()['vatAmount'];

		$this->assertEquals('Persil', $cLine->last()['label']);
		$this->assertTrue($vat >= 0.0 and $vat <= 0.02, 'la TVA du persil à 0,20 € vaut '.$vat);

	}

	/**
	 * Une ligne qui imprime sa TVA la garde, les autres se partagent ce qui reste du taux.
	 */
	public function testPrintedVatIsLeftOutOfTheSharing(): void {

		$eDocument = $this->readDocument([
			'total' => 31.65,
			'tva' => 1.65,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 30.00, 'tva' => 1.65]],
		] + self::RECEIPT, [
			$this->getArticle('Carottes', 10.55, 5.5, vat: 0.60),
			$this->getArticle('Persil', 10.55, 5.5),
			$this->getArticle('Navets', 10.55, 5.5),
		]);

		$this->assertLines([
			'Carottes' => [5.5, 0.60, 10.55],
			'Persil' => [5.5, 0.53, 10.55],
			'Navets' => [5.5, 0.52, 10.55],
		], $eDocument);

		$this->assertEquals([FALSE, TRUE, TRUE], LineLib::getByDocument($eDocument)->getColumn('vatDeduced'), 'seules les parts calculées se disent déduites');

	}

	/**
	 * Une consigne imprimée à 0 % sur une facture dont seul le 5,5 % porte de la TVA reste à 0 %.
	 */
	public function testLineAtZeroPercentTakesNoShare(): void {

		$eDocument = $this->readDocument([
			'total' => 32.27,
			'tva' => 1.37,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 24.90, 'tva' => 1.37]],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 10.10, NULL),
			$this->getArticle('Consigne', 6.00, 0.0),
			$this->getArticle('Persil', 4.65, NULL),
			$this->getArticle('Navets', 10.15, NULL),
		], pdf: TRUE);

		$this->assertLines([
			'Carottes' => [5.5, 0.56, 10.66],
			'Consigne' => [0.0, 0.0, 6.00],
			'Persil' => [5.5, 0.26, 4.91],
			'Navets' => [5.5, 0.55, 10.70],
		], $eDocument);

	}

	/**
	 * Une facture dont une ligne n'a pas été lue : la ligne lue ne prend pas la TVA de celle qui manque, et
	 * l'écart reste visible.
	 */
	public function testMissingLineLeavesItsVatUnshared(): void {

		$eDocument = $this->readDocument([
			'total' => 105.50,
			'tva' => 5.50,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50]],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 40.00, 5.5),
		], pdf: TRUE);

		$this->assertLines(['Carottes' => [5.5, 2.20, 42.20]], $eDocument);
		$this->assertGaps(63.30, 3.30, $eDocument);

	}

	/**
	 * Deux taux imprimés et une ligne qui n'en dit aucun : aucun taux n'est affirmé, sa TVA manque au
	 * contrôle, et la ligne au taux connu a sa part.
	 */
	public function testUnknownRateIsNotGuessed(): void {

		$eDocument = $this->readDocument([
			'total' => 33.10,
			'tva' => 3.10,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 20.00, 'tva' => 1.10],
				['taux' => 20, 'base' => 10.00, 'tva' => 2.00],
			],
		] + self::RECEIPT, [
			$this->getArticle('Carottes', 21.10, 5.5),
			$this->getArticle('Article 12', 12.00, NULL),
		]);

		$this->assertLines([
			'Carottes' => [5.5, 1.10, 21.10],
			'Article 12' => [NULL, 0.0, 12.00],
		], $eDocument);

		$this->assertGaps(0.0, 2.00, $eDocument);

	}

	/**
	 * Un document sans aucune TVA imprimée : ni taux ni TVA inventés, et il se dit sans TVA.
	 */
	public function testNoPrintedVatInventsNone(): void {

		$eDocument = $this->readDocument([
			'tva' => NULL,
			'tva_par_taux' => [],
		] + self::RECEIPT, $this->getArticlesReceipt());

		$this->assertLines([
			'Carottes' => [NULL, 0.0, 2.00],
			'Navets' => [NULL, 0.0, 1.95],
			'Persil' => [NULL, 0.0, 4.10],
		], $eDocument);

		$this->assertFalse($eDocument['vatPrinted']);

	}

	/**
	 * Une commande hors taxes dont la ventilation n'est que celle des frais du magasin : les articles n'en
	 * prennent pas le taux. La même commande, ventilée sur ses articles, la répartit.
	 */
	public function testOrderDoesNotTakeTheVatOfTheFees(): void {

		$header = ['type' => 'commande', 'numero' => 'BC-77', 'date_livraison' => '2026-10-15', 'total' => NULL, 'tva' => NULL] + self::INVOICE;

		$articles = [
			$this->getArticle('Carottes', 10.10, NULL),
			$this->getArticle('Persil', 4.65, NULL),
			$this->getArticle('Navets', 10.15, NULL),
		];

		$eDocument = $this->readDocument(['tva_par_taux' => [['taux' => 20, 'base' => 5.00, 'tva' => 1.00]]] + $header, $articles, pdf: TRUE);

		$this->assertEquals(Document::ORDER, $eDocument['type']);
		$this->assertLines([
			'Carottes' => [NULL, NULL, NULL],
			'Persil' => [NULL, NULL, NULL],
			'Navets' => [NULL, NULL, NULL],
		], $eDocument);
		$this->assertEquals([10.10, 4.65, 10.15], LineLib::getByDocument($eDocument)->getColumn('amountExcludingVatPrinted'), 'le montant hors taxes imprimé attend le taux du produit');

		$eDocument = $this->readDocument(['tva_par_taux' => [['taux' => 5.5, 'base' => 24.90, 'tva' => 1.37]]] + $header, $articles, pdf: TRUE);

		$this->assertLines([
			'Carottes' => [5.5, 0.56, 10.66],
			'Persil' => [5.5, 0.26, 4.91],
			'Navets' => [5.5, 0.55, 10.70],
		], $eDocument);

	}

	/**
	 * Un montant mal lu, 4,70 pour 4,10, corrigé à l'écran : la TVA de son taux se répartit de nouveau, celle
	 * de l'autre taux ne bouge pas.
	 */
	public function testCorrectedAmountSharesAgain(): void {

		$eDocument = $this->readDocument([
			'total' => 15.22,
			'tva' => 1.62,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 7.63, 'tva' => 0.42],
				['taux' => 20, 'base' => 5.97, 'tva' => 1.20],
			],
		] + self::RECEIPT, [
			$this->getArticle('Carottes', 2.00, 5.5),
			$this->getArticle('Navets', 1.95, 5.5),
			$this->getArticle('Persil', 4.70, 5.5),
			$this->getArticle('Miel', 7.17, 20),
		]);

		$this->assertLines([
			'Carottes' => [5.5, 0.10, 2.00],
			'Navets' => [5.5, 0.09, 1.95],
			'Persil' => [5.5, 0.23, 4.70],
			'Miel' => [20.0, 1.20, 7.17],
		], $eDocument);

		$this->correctAmount($eDocument, 'Persil', '4.10', vat: '0.23');

		$this->assertLines([
			'Carottes' => [5.5, 0.10, 2.00],
			'Navets' => [5.5, 0.10, 1.95],
			'Persil' => [5.5, 0.22, 4.10],
			'Miel' => [20.0, 1.20, 7.17],
		], $eDocument);

		$this->assertGaps(0.0, 0.0, $eDocument);

	}

	/**
	 * Un document lu avant que la lecture cumule les rangées d'un même taux : une ligne corrigée rejoue la
	 * répartition sur la TVA des deux rangées, et la ventilation en base reste celle qui est imprimée.
	 */
	public function testCorrectionAddsUpTheRowsOfARate(): void {

		$eDocument = $this->readDocument([
			'total' => 116.05,
			'tva' => 6.05,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50],
				['taux' => 5.5, 'base' => 10.00, 'tva' => 0.55],
			],
		] + self::RECEIPT, [
			$this->getArticle('Carottes', 105.50, 5.5),
			$this->getArticle('Port', 10.65, 5.5),
		]);

		$this->correctAmount($eDocument, 'Port', '10.55');

		$this->assertLines([
			'Carottes' => [5.5, 5.50, 105.50],
			'Port' => [5.5, 0.55, 10.55],
		], $eDocument);

		$vatRates = $this->getDocument($eDocument)['vatRates'];

		$this->assertEquals([100.0, 10.0], array_column($vatRates, 'base'), 'les deux rangées imprimées');
		$this->assertEquals([5.50, 0.55], array_column($vatRates, 'vat'));

	}

	/**
	 * Un document lu quand les taux imprimés à zéro empêchaient de reconnaître le seul taux : ses lignes
	 * sont en base sans taux ni TVA. Une correction leur donne l'un et l'autre, jamais l'un sans l'autre.
	 */
	public function testCorrectionGivesTheOnlyRateToLinesReadWithout(): void {

		$eDocument = $this->readDocument([
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 7.63, 'tva' => 0.42],
				['taux' => 20, 'base' => 0.00, 'tva' => 0.00],
			],
		] + self::RECEIPT, [
			$this->getArticle('Carottes', 2.00, NULL),
			$this->getArticle('Navets', 1.95, NULL),
			$this->getArticle('Persil', 4.70, NULL),
		]);

		// L'état que l'ancienne lecture laissait en base, sans formulaire à valider
		Line::model()
			->whereDocument($eDocument)
			->update(['vatRate' => NULL, 'vatAmount' => 0.0]);

		$this->correctAmount($eDocument, 'Persil', '4.10', vat: '0');

		$this->assertLines([
			'Carottes' => [5.5, 0.10, 2.00],
			'Navets' => [5.5, 0.10, 1.95],
			'Persil' => [5.5, 0.22, 4.10],
		], $eDocument);

	}

	/**
	 * La même facture hors taxes : le rejeu ramène chaque ligne au TTC de sa part et lui donne le taux.
	 * L'article offert garde une TVA nulle, que le rejeu ne change pas, et reçoit le taux quand même.
	 */
	public function testCorrectionGivesTheOnlyRateToLinesReadWithoutExcludingVat(): void {

		$eDocument = $this->readDocument([
			'total' => 30.94,
			'tva' => 1.37,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 24.90, 'tva' => 1.37],
				['taux' => 20, 'base' => 0.00, 'tva' => 0.00],
			],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 10.10, NULL),
			$this->getArticle('Persil', 4.65, NULL),
			$this->getArticle('Navets', 10.15, NULL),
			$this->getArticle('Ciboulette offerte', 0.00, NULL),
			$this->getArticle('Persil lu deux fois', 4.65, NULL),
		], pdf: TRUE);

		// L'état que l'ancienne lecture laissait en base, sans formulaire à valider : ni taux ni TVA, le TTC
		// réduit au HT imprimé
		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			Line::model()
				->whereId($eLine['id'])
				->update(['vatRate' => NULL, 'vatAmount' => 0.0, 'amountIncludingVat' => round($eLine['amountIncludingVat'] - $eLine['vatAmount'], 2)]);
		}

		LineLib::delete(LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === 'Persil lu deux fois')->first());

		// 1,37 × 10,10 / 24,90 = 0,56, 1,37 × 4,65 / 24,90 = 0,26 et 1,37 × 10,15 / 24,90 = 0,55, soit 1,37
		$this->assertLines([
			'Carottes' => [5.5, 0.56, 10.66],
			'Persil' => [5.5, 0.26, 4.91],
			'Navets' => [5.5, 0.55, 10.70],
			'Ciboulette offerte' => [5.5, 0.0, 0.0],
		], $eDocument);

	}

	/**
	 * Un ticket dont les articles n'atteignent pas le total, ventilé sur deux rangées du même taux : un seul
	 * « Divers » pour le taux, au reste des deux rangées.
	 */
	public function testRemainderAddsUpTheRowsOfARate(): void {

		$reading = [
			'total' => 116.05,
			'tva' => 6.05,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50],
				['taux' => 5.5, 'base' => 10.00, 'tva' => 0.55],
			],
		] + self::RECEIPT;

		$eDocument = $this->readDocument($reading, [$this->getArticle('Carottes', 63.30, 5.5)]);

		// 116,05 - 63,30 = 52,75 € TTC, dont 6,05 - 3,30 = 2,75 € de TVA
		$this->assertLines([
			'Carottes' => [5.5, 3.30, 63.30],
			new LineUi()->getLabelRemainder(NULL) => [5.5, 2.75, 52.75],
		], $eDocument);

		$this->assertGaps(0.0, 0.0, $eDocument);

		$eDocument = $this->readDocument(['numero' => '000778'] + $reading, []);

		$this->assertEquals([116.05], LineLib::getByDocument($eDocument)->getColumn('amountIncludingVat'), 'un ticket sans article se vend en une ligne par taux');

	}

	/**
	 * Une ligne à un taux imprimé à zéro n'est décomptée d'aucun reste : le ticket ne se complète pas, comme
	 * si ce taux n'était pas imprimé. Son total est déjà atteint, un « Divers » le dépasserait.
	 */
	public function testRemainderIgnoresTheRatesPrintedAtZero(): void {

		$eDocument = $this->readDocument([
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 7.63, 'tva' => 0.42],
				['taux' => 10, 'base' => 0.00, 'tva' => 0.00],
			],
		] + self::RECEIPT, [
			$this->getArticle('Carottes', 3.95, 5.5),
			$this->getArticle('Persil', 4.10, 10),
		]);

		$this->assertEquals(['Carottes', 'Persil'], LineLib::getByDocument($eDocument)->getColumn('label'));

	}

	/**
	 * Le seul taux d'une ventilation, donné à une ligne qui n'en imprime aucun : un taux à zéro ne compte
	 * pas, sauf quand sa base n'est pas lue, où rien ne dit qu'il n'a rien vendu.
	 */
	public function testOnlyRateOfTheRows(): void {

		$sold = ['rate' => 5.5, 'base' => 100.0, 'vat' => 5.5];

		foreach([
			[[$sold, ['rate' => 20.0, 'base' => 0.0, 'vat' => 0.0]], 5.5, 'un taux à zéro'],
			// Le json de la base rend un zéro en entier
			[[$sold, ['rate' => 20, 'base' => 0, 'vat' => 0]], 5.5, 'un taux à zéro relu en base'],
			[[$sold, ['rate' => 0.0, 'base' => 30.0, 'vat' => 0.0]], NULL, 'un vrai taux à 0 %'],
			[[$sold, ['rate' => 20.0, 'base' => NULL, 'vat' => 0.0]], NULL, 'un taux sans TVA dont la base n\'est pas lue'],
			[[$sold, ['rate' => 5.5, 'base' => 10.0, 'vat' => 0.55]], 5.5, 'le même taux sur deux rangées'],
			[[['rate' => 5.5, 'base' => 0.0, 'vat' => 0.0]], 5.5, 'une seule rangée, à zéro'],
			[[['rate' => 5.5, 'base' => 0.0, 'vat' => 0.0], ['rate' => 20.0, 'base' => 0.0, 'vat' => 0.0]], NULL, 'deux rangées à zéro'],
		] as [$vatRates, $expected, $message]) {

			$lines = ReadLib::shareVat([['amount' => 50.0, 'rate' => NULL, 'vat' => NULL]], Document::EXCLUDING, $vatRates);

			$this->assertEquals($expected, $lines[0]['rate'], $message);

		}

	}

	/**
	 * Une base non lue parmi les rangées d'un taux rend inconnue celle du taux : les lignes ne se
	 * comparent plus à elle, et se partagent la TVA des deux rangées.
	 */
	public function testMissingBaseAmongTheRowsOfARate(): void {

		$lines = ReadLib::shareVat([
			['amount' => 60.0, 'rate' => 5.5, 'vat' => NULL],
			['amount' => 40.0, 'rate' => 5.5, 'vat' => NULL],
		], Document::EXCLUDING, [
			['rate' => 5.5, 'base' => 200.0, 'vat' => 5.50],
			['rate' => 5.5, 'base' => NULL, 'vat' => 0.55],
		]);

		// 6,05 × 60 % et 6,05 × 40 %
		$this->assertEquals([3.63, 2.42], array_column($lines, 'vat'));

	}

	/**
	 * Le reste d'arrondi va à la ligne de plus fort montant, sans regard pour son signe ni sa place, et à la
	 * dernière quand plusieurs sont à égalité.
	 */
	public function testRoundingGoesToTheLargestLine(): void {

		foreach([
			// 3,30 × 10 / 29,90 = 1,104, 3,30 × 9,95 / 29,90 = 1,098, soit 1,10 + 1,10 + 1,10 = 3,30
			'sans reste' => [[10.0, 9.95, 9.95], 3.30, [1.10, 1.10, 1.10]],
			// 0,10 × 3 / 7 = 0,043 et 0,10 × 2 / 7 = 0,029, soit 0,04 + 0,03 + 0,03 = 0,10
			'sans reste, la plus forte en tête' => [[3.0, 2.0, 2.0], 0.10, [0.04, 0.03, 0.03]],
			// 0,11 × 4 / 10 = 0,044, 0,11 × 3 / 10 = 0,033, soit 0,04 + 0,03 + 0,03 = 0,10 : un centime de plus
			'la plus forte en tête' => [[4.0, 3.0, 3.0], 0.11, [0.05, 0.03, 0.03]],
			// 1,00 / 3 = 0,333, soit 0,99 : un centime de plus à la dernière
			'à égalité' => [[10.0, 10.0, 10.0], 1.00, [0.33, 0.33, 0.34]],
			// -0,11 × 4 / 10 = -0,044, soit -0,04 - 0,03 - 0,03 = -0,10 : un centime de moins
			'un avoir' => [[-4.0, -3.0, -3.0], -0.11, [-0.05, -0.03, -0.03]],
			// Base 4 : 0,21 × 9 / 4 = 0,4725, 0,21 × 6 / 4 = 0,315, 0,21 × 1 / 4 = 0,0525, soit
			// -0,47 + 0,32 + 0,32 + 0,05 = 0,22 : un centime de moins à la remise, la plus forte
			'une remise plus forte que les articles' => [[-9.0, 6.0, 6.0, 1.0], 0.21, [-0.48, 0.32, 0.32, 0.05]],
		] as $message => [$amounts, $vat, $expected]) {

			$lines = ReadLib::shareVat(
				array_map(fn(float $amount) => ['amount' => $amount, 'rate' => 5.5, 'vat' => NULL], $amounts),
				Document::EXCLUDING,
				[['rate' => 5.5, 'base' => NULL, 'vat' => $vat]]
			);

			$this->assertEquals($expected, array_column($lines, 'vat'), $message);
			$this->assertEquals($vat, round(array_sum(array_column($lines, 'vat')), 2), $message.' : la TVA imprimée, en entier');

		}

	}

	private function getArticlesInvoice(): array {

		return [
			$this->getArticle('Carottes', 10.10, 5.5),
			$this->getArticle('Confiture', 3.33, 20),
			$this->getArticle('Persil', 4.65, 5.5),
			$this->getArticle('Tisane', 1.13, 20),
			$this->getArticle('Navets', 10.15, 5.5),
			$this->getArticle('Miel', 6.68, 20),
		];

	}

	private function getArticlesReceipt(): array {

		return [
			$this->getArticle('Carottes', 2.00, NULL),
			$this->getArticle('Navets', 1.95, NULL),
			$this->getArticle('Persil', 4.10, NULL),
		];

	}

	/**
	 * La ligne corrigée par son formulaire, qui reposte la TVA qu'il montrait.
	 */
	private function correctAmount(Document $eDocument, string $label, string $amount, ?string $vat = NULL): void {

		$eLine = LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === $label)->first();

		$fw = new \FailWatch();

		$eLine->build(LineLib::getPropertiesUpdate(), [
			'label' => $label,
			'quantity' => '1',
			'amountIncludingVat' => $amount,
			'vatAmount' => $vat,
		], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), (string)$fw);

		LineLib::update($eLine, LineLib::getPropertiesUpdate());

	}

	/**
	 * @param array[] $expected par libellé, le taux, la TVA et le montant TTC de chaque ligne en base
	 */
	private function assertLines(array $expected, Document $eDocument): void {

		$lines = [];

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			$lines[$eLine['label']] = [$eLine['vatRate'], $eLine['vatAmount'], $eLine['amountIncludingVat']];
		}

		$this->assertEquals($expected, $lines, 'le taux, la TVA et le TTC de chaque ligne');

	}

	/** L'écart que l'écran de vérification montre entre le document et ses lignes. */
	private function assertGaps(float $amount, float $vat, Document $eDocument): void {

		$control = DocumentLib::getControl($eDocument, LineLib::getByDocument($eDocument), \structure\StructureLib::getById($this->eStructure['id']));

		$this->assertEquals([$amount, $vat], [$control['amountGap'], $control['vatGap']], 'les écarts du montant et de la TVA');

	}

}
?>
