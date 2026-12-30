<?php
namespace external;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un ticket ou une facture qui n'imprime qu'un taux de TVA, et dont un article n'est pas compris dans la base
 * imprimée : il ne prend ni ce taux ni une part de la TVA imprimée, et la structure renseigne sa TVA. Un écart que
 * rien n'attribue à un seul article se signale. La TVA se saisit par la page de la ligne, et l'écran se lit sur la
 * page du document.
 *
 * Lancement : dev/test package=external file=LineOutOfBase
 */
class LineOutOfBaseTest extends ImportFixtureTest {

	use \structure\PageReplayFixture;

	/** Les articles compris dans la base d'un vrai ticket de balance : 798,57 € TTC, dont 41,63 € de TVA. */
	const AMOUNTS = [
		5.27, 17.19, 22.47, 19.22, 1.57, 10.36, 47.96, 17.57, 16.25, 33.71, 20.51, 12.89, 20.43, 21.75, 12.46,
		33.81, 21.30, 24.19, 18.33, 3.34, 19.75, 73.47, 32.40, 37.70, 138.12, 32.50, 20.00, 28.50, 25.58, 9.97
	];

	/** Le même ticket, avec un article de 31,00 € que sa base ne comprend pas. */
	const BALANCE = [
		'total' => 829.57,
		'tva' => 41.63,
		'tva_par_taux' => [['taux' => 5.5, 'base' => 756.94, 'tva' => 41.63]],
		'especes' => 829.57,
		'tickets' => 60,
	];

	/** Une facture hors taxes : 150,00 € à 5,5 %, soit 8,25 € de TVA, et 31,00 € que sa base ne comprend pas. */
	const INVOICE = [
		'type' => 'facture',
		'numero' => 'F-2026-31',
		'date_document' => '2026-10-01',
		'base' => 'ht',
		'total' => 189.25,
		'tva' => 8.25,
		'tva_par_taux' => [['taux' => 5.5, 'base' => 150.00, 'tva' => 8.25]],
		'acquittee' => FALSE,
	];

	/** Un ticket de caisse : 105,50 € TTC à 5,5 %, dont 5,50 € de TVA, et 30,00 € que sa base ne comprend pas. */
	const RECEIPT = [
		'type' => 'caisse',
		'numero' => '000931',
		'date_document' => '2026-10-04',
		'base' => 'ttc',
		'total' => 135.50,
		'tva' => 5.50,
		'tva_par_taux' => [['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50]],
	];

	/** Le même ticket avec 30,00 € TTC de plus à 20 %, et toujours 30,00 € hors de ses bases. */
	const RECEIPT_TWO_RATES = [
		'total' => 165.50,
		'tva' => 10.50,
		'tva_par_taux' => [
			['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50],
			['taux' => 20, 'base' => 25.00, 'tva' => 5.00],
		],
	] + self::RECEIPT;

	private bool $hasVat;

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		// Posé sur le mémo des réglages, sans écrire en base, et rendu en fin de méthode : la dev peut ne plus être assujettie
		$this->hasVat = $this->eStructure->conf()['hasVat'];
		$this->eStructure->conf()['hasVat'] = TRUE;

	}

	public function tearDown(): void {

		$this->eStructure->conf()['hasVat'] = $this->hasVat;

		parent::tearDown();

	}

	/**
	 * L'article hors de la base reste sans taux ni TVA, et les autres portent toute la TVA imprimée.
	 */
	public function testLineOutOfTheBaseHasNoRate(): void {

		$eDocument = $this->readBalance();

		$this->assertLine([NULL, 0.0, 31.00], $eDocument, 'Comptage libre');
		$this->assertOthers(756.94, 41.63, $eDocument, 'Comptage libre');

	}

	/**
	 * Sur une facture hors taxes, le total compte l'article sans TVA en plus : son montant hors taxes est son TTC.
	 */
	public function testLineOutOfTheBaseOfAnInvoiceExcludingVat(): void {

		$eDocument = $this->readInvoice();
		DocumentLib::confirmSeller($this->getDocument($eDocument));

		$this->assertLine([NULL, 0.0, 31.00], $eDocument, 'Divers');
		$this->assertOthers(150.00, 8.25, $eDocument, 'Divers');
		$this->assertBlock('Il manque la TVA d\'un article', 'L\'article « Divers » de 31,00 € n\'est pas compté dans la TVA de la facture. Modifiez la ligne et saisissez la TVA. Saisissez 0 si l\'article est vendu sans TVA.', $eDocument);

		// 31,00 € TTC à 5,5 % font 1,62 € de TVA, comprise dans ce que le client a payé
		$this->saveVat($eDocument, 'Divers', '1.62');

		$this->assertLine([NULL, 1.62, 31.00], $eDocument, 'Divers');
		$this->assertOthers(150.00, 8.25, $eDocument, 'Divers');
		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'vat' => 9.87, 'ready' => FALSE, 'rateUnknown' => []], $eDocument);
		$this->assertBlock('La TVA d\'un article est ajoutée à celle de la facture', 'L\'article « Divers » de 31,00 € n\'est pas compté dans la TVA de la facture. La TVA de la vente sera plus élevée de 1,62 €.', $eDocument);

		// 1,00 sur 30,00 ne tombe sur aucun taux
		$this->saveVat($eDocument, 'Divers', '1.00');
		$this->assertBlock('La TVA d\'un article ne correspond à aucun taux', 'L\'article « Divers » de 31,00 € n\'est pas compté dans la TVA de la facture. Vérifiez la TVA saisie.', $eDocument);

		// La TVA vidée revient à inconnue, sans changer le montant payé
		$this->saveVat($eDocument, 'Divers', '');

		$this->assertLine([NULL, 0.0, 31.00], $eDocument, 'Divers');
		$this->assertOthers(150.00, 8.25, $eDocument, 'Divers');

	}

	/**
	 * Sans taux, l'import attend, et la page nomme l'article. La TVA que la structure saisit s'ajoute à celle du
	 * ticket, jusque dans la vente importée.
	 */
	public function testVatEnteredIsAddedToTheVatOfTheTicket(): void {

		$eDocument = $this->readBalance();

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			$eLine['free'] = TRUE;
			LineLib::update($eLine, ['free']);
		}

		$this->assertControl(['rateUnknown' => [0], 'ready' => FALSE], $eDocument);

		$this->assertBlock('Il manque la TVA d\'un article', 'L\'article « Comptage libre » de 31,00 € n\'est pas compté dans la TVA du ticket. Associez-le à un produit qui a un taux de TVA, ou modifiez la ligne et saisissez la TVA. Saisissez 0 si l\'article est vendu sans TVA.', $eDocument);

		$this->saveVat($eDocument, 'Comptage libre', '1.62');

		$this->assertOthers(756.94, 41.63, $eDocument, 'Comptage libre');
		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'vat' => 43.25, 'rateUnknown' => [], 'ready' => TRUE], $eDocument);
		$this->assertBlock('La TVA d\'un article est ajoutée à celle du ticket', 'L\'article « Comptage libre » de 31,00 € n\'est pas compté dans la TVA du ticket. La TVA de la vente sera plus élevée de 1,62 €.', $eDocument);

		$eSale = ImportLib::import($this->getDocument($eDocument), [
			'deliveredAt' => '2026-10-03',
			'payments' => $this->getPaymentsInput([\payment\MethodLib::CASH => 829.57]),
		]);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals([829.57, 43.25], [$eSale['priceIncludingVat'], $eSale['vat']], 'la vente porte la TVA du ticket et celle de l\'article');

		$eItem = $this->getSaleItems($eSale)['Comptage libre'];
		$this->assertEquals([5.5, 1.62], [$eItem['vatRate'], round($eItem['vat'], 2)]);

	}

	/**
	 * 0 saisi est un choix, et non la TVA vide que le formulaire montrait.
	 */
	public function testZeroEnteredIsARate(): void {

		$eDocument = $this->readBalance();

		$this->assertEquals(NULL, $this->readVat($eDocument, 'Comptage libre'), 'le formulaire ne propose pas 0');

		$this->saveVat($eDocument, 'Comptage libre', '');
		$this->assertTrue($this->getLine($eDocument, 'Comptage libre')['vatDeduced'], 'une TVA laissée vide reste inconnue');

		$this->saveVat($eDocument, 'Comptage libre', '0');

		$control = $this->assertControl(['vatGap' => 0.0, 'vat' => 41.63, 'rateUnknown' => []], $eDocument);
		$this->assertEquals(0.0, $control['rates'][0], 'l\'article est à 0 %');
		$this->assertOthers(756.94, 41.63, $eDocument, 'Comptage libre');

	}

	/**
	 * L'article associé prend le taux de son produit, 5,5 % puis 20 %, sans rien retirer aux autres.
	 */
	public function testProductGivesItsRate(): void {

		foreach([[2, 5.5, 1.62], [4, 20.0, 5.17]] as [$vat, $rate, $vatAmount]) {

			$eProduct = $this->createProduct('Produit à '.$rate, NULL, $vat);

			$this->assertEquals($rate, (float)\product\ProductSetting::getVatRates($this->eStructure)[$vat], 'prémisse : le taux du produit');

			$eDocument = $this->readBalance();
			$this->associate($eDocument, ['Comptage libre' => $eProduct]);

			$control = $this->assertControl(['vatGap' => 0.0, 'vat' => round(41.63 + $vatAmount, 2), 'vatMissing' => []], $eDocument);
			$this->assertEquals($rate, $control['rates'][0]);
			$this->assertOthers(756.94, 41.63, $eDocument, 'Comptage libre');

		}

	}

	/**
	 * Deux articles au montant de l'écart : aucun n'est choisi, la répartition reste et la page les nomme. Modifier l'un
	 * d'eux sans saisir de TVA ne le désigne pas. La TVA saisie le désigne, 0 et le montant de sa part compris, et les
	 * autres reprennent la base et la TVA imprimées.
	 */
	public function testSeveralLinesOfTheAmountAreReported(): void {

		$eDocument = $this->readReceipt(['Comptage libre' => 30.00, 'Panier' => 30.00, 'Carottes' => 75.50]);

		$cLine = LineLib::getByDocument($eDocument);
		$this->assertEquals([5.5, 5.5, 5.5], $cLine->getColumn('vatRate'), 'la répartition d\'avant reste');
		$this->assertEquals(5.50, round($cLine->sum('vatAmount'), 2));

		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0], $eDocument);
		$this->assertGap(['keys' => [], 'remaining' => 30.0, 'exact' => [0, 1]], $eDocument);

		$block = $this->readBlock($eDocument);
		$this->assertTrue(str_contains($block, 'Comptage libre') and str_contains($block, 'Panier'), 'la page nomme les deux articles : '.$block);
		$this->assertFalse(str_contains($block, 'Carottes'), 'et eux seuls');

		// 30,00 / 135,50 × 5,50 = 1,22 : la part, que le formulaire ne montre pas
		$this->assertLine([5.5, 1.22, 30.00], $eDocument, 'Panier');
		$this->assertEquals(NULL, $this->readVat($eDocument, 'Panier'));

		$this->saveLine($eDocument, 'Panier', ['quantity' => '2', 'vatAmount' => '']);
		$this->assertLine([5.5, 1.22, 30.00], $eDocument, 'Panier');
		$this->assertGap(['keys' => []], $eDocument);

		foreach([['0', 0.0, 0.0], ['1.22', 1.22, NULL], ['1.56', 1.56, 5.5]] as [$vat, $vatAmount, $rate]) {

			$this->saveVat($eDocument, 'Panier', $vat);

			$this->assertLine([NULL, $vatAmount, 30.00], $eDocument, 'Panier');
			$this->assertOthers(100.00, 5.50, $eDocument, 'Panier');

			$control = $this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'vat' => round(5.50 + $vatAmount, 2)], $eDocument);
			$this->assertGap(['keys' => [1], 'remaining' => 0.0], $eDocument);

			if($rate !== NULL) {
				$this->assertEquals($rate, $control['rates'][1], $vat.' : son taux');
			}

			// Vidée, elle rend le choix
			$this->saveVat($eDocument, 'Panier', '');
			$this->assertLine([5.5, 1.22, 30.00], $eDocument, 'Panier');

		}

		$this->saveVat($eDocument, 'Comptage libre', '1.56');

		$this->assertOthers(100.00, 5.50, $eDocument, 'Comptage libre');

	}

	/**
	 * Deux articles qui impriment chacun leur TVA, sans taux : celui dont la TVA est corrigée est désigné.
	 */
	public function testPrintedVatCorrectedChoosesTheLine(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Comptage libre', 30.00, NULL, vat: 1.56),
			$this->getArticle('Panier', 30.00, NULL, vat: 1.56),
			$this->getArticle('Carottes', 75.50, NULL, vat: 3.94),
		]);

		$this->assertEquals(1.56, $this->readVat($eDocument, 'Panier'), 'la TVA imprimée se montre');
		$this->assertGap(['keys' => []], $eDocument);

		$this->saveVat($eDocument, 'Comptage libre', '5.00');

		$this->assertLine([NULL, 5.00, 30.00], $eDocument, 'Comptage libre');
		$this->assertLine([5.5, 1.56, 30.00], $eDocument, 'Panier');
		$this->assertControl(['vatGap' => 0.0, 'vat' => 10.50], $eDocument);

	}

	/**
	 * Un seul article au montant de l'écart, à qui la lecture a donné le taux qu'il imprime.
	 */
	public function testLineReadWithTheRateIsChosen(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Carottes', 105.50, 5.5),
			$this->getArticle('Miel', 30.00, 5.5),
		]);

		$this->assertTrue(str_contains($this->readBlock($eDocument), '« Miel »'), 'la page nomme l\'article');

		$this->saveVat($eDocument, 'Miel', '5.00');

		$this->assertLine([NULL, 5.00, 30.00], $eDocument, 'Miel');
		$this->assertOthers(100.00, 5.50, $eDocument, 'Miel');
		$this->assertControl(['vatGap' => 0.0, 'vat' => 10.50], $eDocument);

	}

	/**
	 * Sur une facture hors taxes, le TTC montré comprend la part : l'article désigné la rend, et le client a payé 30,00.
	 */
	public function testLineChosenOnAnInvoiceExcludingVat(): void {

		$eDocument = $this->readDocument(['total' => 188.25] + self::INVOICE, [
			$this->getArticle('Carottes', 120.00, NULL),
			$this->getArticle('Divers', 30.00, NULL),
			$this->getArticle('Port', 30.00, NULL),
		], pdf: TRUE);

		// 8,25 × 30,00 / 180,00 = 1,375
		$this->assertLine([5.5, 1.38, 31.38], $eDocument, 'Port');

		$this->saveVat($eDocument, 'Port', '');
		$this->assertLine([5.5, 1.38, 31.38], $eDocument, 'Port');

		$this->saveVat($eDocument, 'Port', '1.56');

		$this->assertLine([NULL, 1.56, 30.00], $eDocument, 'Port');
		$this->assertOthers(150.00, 8.25, $eDocument, 'Port');
		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'vat' => 9.81], $eDocument);

		$this->saveVat($eDocument, 'Port', '');
		$this->assertLine([5.5, 1.38, 31.38], $eDocument, 'Port');

	}

	/**
	 * Deux articles d'une facture hors taxes ajoutés avec leur TVA : corriger celle de l'un le désigne, et son TTC
	 * reste le montant payé.
	 */
	public function testAddedLineChosenOnAnInvoiceExcludingVat(): void {

		$eDocument = $this->readDocument(['total' => 188.25] + self::INVOICE, [
			$this->getArticle('Carottes', 121.56, NULL),
		], pdf: TRUE);

		$this->addLine($eDocument, 'Divers', '30.00', '1.56');
		$this->addLine($eDocument, 'Port', '30.00', '1.56');

		// Le premier complète la base, le second en est hors
		$this->assertGap(['keys' => [2], 'exceeded' => FALSE], $eDocument);
		$this->assertLine([5.5, 1.56, 30.00], $eDocument, 'Divers');

		$this->saveVat($eDocument, 'Port', '5.00');

		$this->assertLine([NULL, 5.00, 30.00], $eDocument, 'Port');
		$this->assertGap(['keys' => [2], 'remaining' => 0.0], $eDocument);

		// Le choix se déplace : Port vidé, la TVA corrigée de Divers le désigne, et son TTC ne monte pas
		$this->saveVat($eDocument, 'Port', '');
		$this->assertGap(['keys' => [], 'remaining' => 30.0], $eDocument);

		$this->saveVat($eDocument, 'Divers', '5.00');

		$this->assertLine([NULL, 5.00, 30.00], $eDocument, 'Divers');

	}

	/**
	 * « Ajouter un article de … » quand les lignes lues portent déjà toute la TVA imprimée : aucune n'est proposée, et
	 * l'article ajouté sans elle retient l'import jusqu'à sa saisie.
	 */
	public function testRemainderBeyondTheVatIsLeftToEnter(): void {

		foreach([
			'ticket' => [self::RECEIPT, [$this->getArticle('Carottes', 105.50, NULL)], '30.00', 5.50, 1.56, 100.00],
			'facture' => [self::INVOICE, [$this->getArticle('Carottes', 150.00, NULL)], '31.00', 8.25, 1.62, 150.00],
		] as $case => [$header, $articles, $amount, $vatPrinted, $vat, $base]) {

			$eDocument = $this->readDocument($header, $articles, pdf: $case === 'facture');

			$thrown = $this->replayCreate('create', 'GET', $eDocument, ['remainder' => '1']);
			$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

			$eLine = $this->getElementReplayed();
			$this->assertEquals([(float)$amount, NULL], [$eLine['amountIncludingVat'], $eLine['vatAmount']], $case.' : le montant proposé, sans TVA');
			$this->assertEquals('panel-line-create', new LineUi()->create($eLine)->id, 'le formulaire se rend');

			$input = ['label' => 'Divers', 'quantity' => '1', 'unit' => '', 'amountIncludingVat' => $amount, 'vatAmount' => '', 'free' => '1'];

			// Un autre montant prendrait le taux du document : sa TVA reste demandée
			$fw = new \FailWatch();
			$this->replayCreate('doCreate', 'POST', $eDocument, ['amountIncludingVat' => '12.00'] + $input);
			$this->assertTrue($fw->has('Line::vatAmount.required'), $case.' : '.$fw);
			$this->assertEquals(1, LineLib::getByDocument($eDocument)->count());

			$thrown = $this->replayCreate('doCreate', 'POST', $eDocument, $input);
			$this->assertTrue($thrown instanceof \ReloadAction, $this->describeThrown($thrown));

			$this->assertLine([NULL, 0.0, (float)$amount], $eDocument, 'Divers');
			$this->assertOthers($base, $vatPrinted, $eDocument, 'Divers');
			$this->assertControl(['amountGap' => 0.0, 'rateUnknown' => [1], 'ready' => FALSE], $eDocument);

			$this->saveVat($eDocument, 'Divers', (string)$vat);
			$this->assertControl(['rateUnknown' => [], 'vatGap' => 0.0, 'vat' => round($vatPrinted + $vat, 2)], $eDocument);

		}

	}

	/**
	 * Deux taux imprimés, déjà couverts : l'article ajouté sans TVA n'a aucun taux, le formulaire le montre vide, et 0
	 * saisi est un taux nul qui rend l'import possible.
	 */
	public function testLineWithoutRateAmongSeveralRates(): void {

		foreach(['ajouté', 'lu'] as $case) {

			$articles = [
				$this->getArticle('Carottes', 105.50, 5.5),
				$this->getArticle('Miel', 30.00, 20),
			];

			if($case === 'lu') {
				$articles[] = $this->getArticle('Divers', 30.00, NULL);
			}

			$eDocument = $this->readDocument(self::RECEIPT_TWO_RATES, $articles);

			if($case === 'ajouté') {
				$thrown = $this->replayCreate('doCreate', 'POST', $eDocument, ['label' => 'Divers', 'quantity' => '1', 'unit' => '', 'amountIncludingVat' => '30.00', 'vatAmount' => '', 'free' => '1']);
				$this->assertTrue($thrown instanceof \ReloadAction, $this->describeThrown($thrown));
			}

			$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Divers');
			$this->assertEquals(NULL, $this->readVat($eDocument, 'Divers'), $case.' : une TVA que l\'import attend ne se montre pas à 0');
			$this->assertEquals(5.00, $this->readVat($eDocument, 'Miel'), $case.' : une ligne avec un taux montre sa TVA');

			$this->saveVat($eDocument, 'Divers', '');
			$this->assertEquals(NULL, $this->getControl($eDocument)['rates'][2], $case.' : laissée vide, elle est encore attendue');

			$this->saveVat($eDocument, 'Divers', '0');
			$control = $this->assertControl(['rateUnknown' => [], 'vatGap' => 0.0, 'vat' => 10.50], $eDocument);
			$this->assertEquals(0.0, $control['rates'][2], $case.' : 0 saisi est un taux');

		}

	}

	/**
	 * L'étoile de « Dont TVA » dit ce que le serveur accepte, que l'article soit proposé ou non. Avec un seul taux
	 * imprimé, seul l'article de l'écart peut rester sans TVA, et l'aide donne son montant.
	 */
	public function testAsteriskSaysWhatIsAccepted(): void {

		$two = [$this->getArticle('Carottes', 105.50, 5.5), $this->getArticle('Miel', 30.00, 20)];

		foreach([
			'écart hors de la base' => [self::RECEIPT, [$this->getArticle('Carottes', 105.50, NULL)], '30.00', TRUE, 'Pour un article de 30,00'],
			'document complet' => [['total' => 105.50] + self::RECEIPT, [$this->getArticle('Carottes', 105.50, NULL)], '30.00', FALSE, NULL],
			'TVA à couvrir' => [['type' => 'facture', 'total' => 105.50] + self::RECEIPT, [$this->getArticle('Carottes', 52.75, 5.5, vat: 2.75)], '52.75', FALSE, NULL],
			'deux taux' => [self::RECEIPT_TWO_RATES, $two, '12.00', TRUE, 'Vous pouvez ajouter cet article sans sa TVA'],
		] as $case => [$header, $articles, $amount, $optional, $info]) {

			$eDocument = $this->readDocument($header, $articles, pdf: ($header['type'] === 'facture'));

			foreach([[], ['remainder' => '1']] as $input) {

				$this->replayCreate('create', 'GET', $eDocument, $input);

				$html = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new LineUi()->create($this->getElementReplayed())->body, LIBXML_NOERROR);
				$group = $html->querySelector('input[name="vatAmount"]')->closest('.form-group');

				$this->assertEquals($optional, $group->querySelector('.form-asterisk') === NULL, $case.' : l\'étoile');

				if($info !== NULL) {
					$this->assertTrue(str_contains($group->textContent, $info), $case.' : '.$group->textContent);
				}

			}

			$fw = new \FailWatch();
			$this->replayCreate('doCreate', 'POST', $eDocument, ['label' => 'Divers', 'quantity' => '1', 'unit' => '', 'amountIncludingVat' => $amount, 'vatAmount' => '', 'free' => '1']);
			$this->assertEquals($optional, $fw->has('Line::vatAmount.required') === FALSE, $case.' : le serveur : '.$fw);

		}

	}

	/**
	 * Deux articles du même nom et du même montant : la phrase dit combien ils sont, un nom seul en désignerait un.
	 */
	public function testLinesOfTheSameLabelAreCounted(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Panier', 30.00, NULL),
			$this->getArticle('Panier', 30.00, NULL),
			$this->getArticle('Carottes', 75.50, NULL),
		]);

		$block = $this->readBlock($eDocument);
		$this->assertTrue(str_contains($block, '2 articles « Panier » coûtent chacun 30,00 €. Si l\'un des deux n\'est pas compté dans la TVA du ticket, modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA.'), $block);

	}

	/**
	 * Tant qu'il reste de la TVA à couvrir, l'article ajouté la propose, et elle reste obligatoire.
	 */
	public function testRemainderStillProposesTheVatLeft(): void {

		// 150,00 € hors taxes imprimés, 100,00 lus : 8,25 - 5,50 = 2,75 € de TVA et 52,75 € TTC à ajouter
		$eDocument = $this->readDocument(['total' => 158.25] + self::INVOICE, [$this->getArticle('Carottes', 100.00, NULL)], pdf: TRUE);

		$this->replayCreate('create', 'GET', $eDocument, ['remainder' => '1']);

		$eLine = $this->getElementReplayed();
		$this->assertEquals([52.75, 2.75], [$eLine['amountIncludingVat'], $eLine['vatAmount']]);

		$fw = new \FailWatch();
		$this->replayCreate('doCreate', 'POST', $eDocument, ['label' => 'Divers', 'quantity' => '1', 'unit' => '', 'amountIncludingVat' => '52.75', 'vatAmount' => '', 'free' => '1']);
		$this->assertTrue($fw->has('Line::vatAmount.required'), (string)$fw);

	}

	/**
	 * La base et la TVA doivent être couvertes l'une et l'autre pour que la TVA proposée reste vide.
	 */
	public function testRemainderNeedsBothTheBaseAndTheVatCovered(): void {

		foreach([
			'la base sans toute la TVA' => [135.50, 105.50, 5.00, [30.00, 0.50]],
			'la TVA sans toute la base' => [105.50, 52.75, 5.50, [52.75, 0.0]],
		] as $case => [$total, $amount, $vat, $expected]) {

			$eDocument = $this->readDocument(['type' => 'facture', 'total' => $total] + self::RECEIPT, [$this->getArticle('Carottes', $amount, 5.5, vat: $vat)], pdf: TRUE);

			$this->replayCreate('create', 'GET', $eDocument, ['remainder' => '1']);

			$eLine = $this->getElementReplayed();
			$this->assertEquals($expected, [$eLine['amountIncludingVat'], $eLine['vatAmount']], $case);

		}

	}

	/**
	 * Un ticket qui n'imprime aucune TVA : l'article ajouté sans elle prend le taux de son produit, comme une ligne
	 * lue, jusque dans la vente. Sans produit, il attend sa TVA, et 0 saisi est un taux nul.
	 */
	public function testAddedLineTakesTheRateOfItsProduct(): void {

		$eProduct = $this->createProduct('Fraise', NULL);
		$eProductCarrot = $this->createProduct('Carotte', NULL);
		$eProductJar = $this->createProduct('Pot', NULL);

		$eDocument = $this->readDocument(['total' => 40.55, 'tva' => NULL, 'especes' => 40.55], [$this->getArticle('Carottes', 10.55, NULL)]);
		$this->assertFalse($eDocument['vatPrinted'], 'prémisse : aucune TVA imprimée');

		$thrown = $this->replayCreate('create', 'GET', $eDocument, []);
		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

		$html = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new LineUi()->create($this->getElementReplayed())->body, LIBXML_NOERROR);
		$this->assertEquals('', $html->querySelector('input[name="vatAmount"]')->getAttribute('value') ?? '', 'le formulaire ne propose aucune TVA');
		$this->assertTrue(str_contains($html->body->textContent, 'Laissez ce champ vide pour calculer la TVA au taux du produit que vous associez à l\'article. Saisissez 0 si l\'article est vendu sans TVA.'), 'le formulaire dit que la TVA se laisse vide');

		$input = ['quantity' => '1', 'unit' => '', 'vatAmount' => ''];

		foreach([
			['label' => 'Fraises', 'amountIncludingVat' => '21.10'] + $input,
			['label' => 'Consigne', 'amountIncludingVat' => '4.00', 'vatAmount' => '0'] + $input,
			['label' => 'Divers', 'amountIncludingVat' => '4.90', 'free' => '1'] + $input,
		] as $line) {
			$thrown = $this->replayCreate('doCreate', 'POST', $eDocument, $line);
			$this->assertTrue($thrown instanceof \ReloadAction, $line['label'].' : '.$this->describeThrown($thrown));
		}

		$this->assertEquals([TRUE, TRUE, FALSE, TRUE], LineLib::getByDocument($eDocument)->getColumn('vatDeduced'), 'seule la TVA saisie ne se calcule pas');

		$this->associate($eDocument, ['Carottes' => $eProductCarrot, 'Fraises' => $eProduct, 'Consigne' => $eProductJar]);

		// 21,10 € TTC à 5,5 % font 1,10 € de TVA, et 10,55 € en font 0,55 €
		$control = $this->assertControl(['amountGap' => 0.0, 'vat' => 1.65, 'rateUnknown' => [3], 'ready' => FALSE], $eDocument);
		$this->assertEquals([5.5, 5.5, 0.0, NULL], array_values($control['rates']));

		// Sans produit, la ligne ajoutée reçoit 0 comme les autres valeurs
		$this->assertEquals(NULL, $this->readVat($eDocument, 'Divers'), 'une TVA inconnue ne se montre pas à 0');
		$this->saveVat($eDocument, 'Divers', '');
		$this->assertControl(['rateUnknown' => [3]], $eDocument);
		$this->saveVat($eDocument, 'Divers', '0');
		$this->assertControl(['rateUnknown' => [], 'ready' => TRUE], $eDocument);

		$eSale = ImportLib::import($this->getDocument($eDocument), [
			'deliveredAt' => '2026-10-03',
			'payments' => $this->getPaymentsInput([\payment\MethodLib::CASH => 40.55]),
		]);

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$this->assertEquals([40.55, 1.65], [$eSale['priceIncludingVat'], $eSale['vat']]);

		$items = $this->getSaleItems($eSale);
		$this->assertEquals([0.0, 0.0], [$items['Pot']['vatRate'], $items['Pot']['vat']], '0 saisi passe avant le taux du produit');

		$eItem = $items['Fraise'];
		$this->assertEquals([5.5, 1.10], [$eItem['vatRate'], round($eItem['vat'], 2)], 'l\'article ajouté est vendu au taux de son produit');

	}

	/**
	 * Sur une facture hors taxes sans TVA imprimée, le taux du produit ne vaut pas : l'article ajouté sans TVA l'attend.
	 */
	public function testAddedLineWaitsForItsVatExcludingVat(): void {

		$eDocument = $this->readDocument(['total' => 30.00, 'tva' => NULL, 'tva_par_taux' => []] + self::INVOICE, [$this->getArticle('Carottes', 20.00, NULL)], pdf: TRUE);
		$this->assertEquals([FALSE, Document::EXCLUDING], [$eDocument['vatPrinted'], $eDocument['taxes']], 'prémisse');

		$this->replayCreate('create', 'GET', $eDocument, []);
		$this->assertTrue(str_contains(new LineUi()->create($this->getElementReplayed())->body, 'Vous pouvez ajouter cet article sans sa TVA et la saisir avant d\'importer. Saisissez 0 si l\'article est vendu sans TVA.'), 'l\'aide du champ vide');

		$thrown = $this->replayCreate('doCreate', 'POST', $eDocument, ['label' => 'Port', 'quantity' => '1', 'unit' => '', 'amountIncludingVat' => '10.00', 'vatAmount' => '', 'free' => '1']);
		$this->assertTrue($thrown instanceof \ReloadAction, $this->describeThrown($thrown));

		// La ligne lue est encore à associer, ce qui n'est pas une erreur
		$this->assertControl(['amountGap' => 0.0, 'rateUnknown' => [1], 'open' => [0], 'ready' => FALSE], $eDocument);

	}

	/**
	 * L'écart de deux articles réunis n'est celui d'aucun : la page le dit sans en nommer.
	 */
	public function testNoLineOfTheAmountIsReported(): void {

		$eDocument = $this->readReceipt(['Consigne' => 10.00, 'Port' => 20.00, 'Carottes' => 105.50]);

		$this->assertEquals([5.5, 5.5, 5.5], LineLib::getByDocument($eDocument)->getColumn('vatRate'));

		$this->assertControl(['vatGap' => 0.0], $eDocument);
		$this->assertGap(['keys' => [], 'remaining' => 30.0, 'candidates' => [0, 1], 'exact' => []], $eDocument);
		$this->assertTrue(str_contains($this->readBlock($eDocument), '30,00'), 'la page dit l\'écart');

	}

	/**
	 * L'écart de deux articles : chacun est désigné par sa TVA, 0 compris, et la page annonce ce qui reste jusqu'au
	 * dernier. Aucune des deux TVA ne se retire aux carottes.
	 */
	public function testEachLineOutOfTheBaseIsChosen(): void {

		$eDocument = $this->readReceipt(['Consigne' => 10.00, 'Port' => 20.00, 'Carottes' => 105.50]);

		$this->assertBlock('Il manque 30,00 € d\'articles dans la TVA du ticket', 'La TVA du ticket est calculée sur 105,50 € d\'articles, pour un total de 135,50 €. Modifiez la ligne de chaque article qui n\'est pas compté dans la TVA du ticket et saisissez la TVA, ou 0 si l\'article est vendu sans TVA. Si vous importez sans rien modifier, la TVA du ticket sera répartie entre tous les articles.', $eDocument);

		$this->saveVat($eDocument, 'Port', '3.33');

		$this->assertLine([NULL, 3.33, 20.00], $eDocument, 'Port');
		$this->assertControl(['vatGap' => 0.0, 'vat' => 8.83], $eDocument);
		$this->assertGap(['keys' => [1], 'remaining' => 10.0, 'exact' => [0]], $eDocument);

		$this->assertBlock('Il manque encore 10,00 € d\'articles dans la TVA du ticket', 'L\'article « Consigne » coûte 10,00 €. S\'il n\'est pas compté dans la TVA du ticket, modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA. Si vous importez sans rien modifier, la TVA du ticket sera répartie entre les articles à 5,5 %, y compris « Consigne ». La TVA de la vente sera de 8,83 € au total.', $eDocument);
		$this->assertBlock('La TVA d\'un article est ajoutée à celle du ticket', 'L\'article « Port » de 20,00 € n\'est pas compté dans la TVA du ticket. La TVA de la vente sera plus élevée de 3,33 €.', $eDocument);

		$this->saveVat($eDocument, 'Consigne', '0');

		$this->assertLine([NULL, 0.0, 10.00], $eDocument, 'Consigne');
		$this->assertLine([5.5, 5.50, 105.50], $eDocument, 'Carottes');
		$control = $this->assertControl(['vatGap' => 0.0, 'vat' => 8.83, 'rateUnknown' => []], $eDocument);
		$this->assertEquals([0.0, 20.0, 5.5], array_values($control['rates']));
		$this->assertGap(['keys' => [0, 1], 'remaining' => 0.0, 'exceeded' => FALSE], $eDocument);

		$this->assertFalse(str_contains($this->readPage($eDocument), 'Il manque'), 'plus de reste');
		// La consigne à 0 n'ajoute aucune TVA : le titre ne compte que le port
		$this->assertBlock('La TVA d\'un article est ajoutée à celle du ticket', 'Les articles « Consigne » et « Port », 30,00 € au total, ne sont pas comptés dans la TVA du ticket. La TVA de la vente sera plus élevée de 3,33 €.', $eDocument);

		$this->saveVat($eDocument, 'Consigne', '0.52');
		$this->assertBlock('La TVA de 2 articles est ajoutée à celle du ticket', 'Les articles « Consigne » et « Port », 30,00 € au total, ne sont pas comptés dans la TVA du ticket. La TVA de la vente sera plus élevée de 3,85 €.', $eDocument);

		// Vidée, elle rend l'article à la base
		$this->saveVat($eDocument, 'Port', '');
		$this->assertEquals(5.5, $this->getLine($eDocument, 'Port')['vatRate']);
		$this->assertGap(['keys' => [0], 'remaining' => 20.0], $eDocument);

	}

	/**
	 * Importée sans rien modifier, la vente a la TVA du ticket répartie entre tous ses articles, et la page l'a dit. Un
	 * premier article désigné, sa TVA s'y ajoute et la phrase donne le montant qui sera importé.
	 */
	public function testImportWithoutChoosingKeepsTheVatOfTheTicket(): void {

		$products = [];

		foreach(['Consigne', 'Port', 'Carottes'] as $label) {
			$products[$label] = $this->createProduct($label, NULL);
		}

		foreach([
			'rien de modifié' => [NULL, 'la TVA du ticket sera répartie entre tous les articles.', [135.50, 5.50], [
				'Consigne' => [5.5, 9.59, 0.41], 'Port' => [5.5, 19.19, 0.81], 'Carottes' => [5.5, 101.22, 4.28],
			]],
			'le port à 0' => ['0', 'la TVA du ticket sera répartie entre les articles à 5,5 %, y compris « Consigne ».', [135.50, 5.50], [
				'Consigne' => [5.5, 9.52, 0.48], 'Port' => [0.0, 20.00, 0.0], 'Carottes' => [5.5, 100.48, 5.02],
			]],
			'le port à 20 %' => ['3.33', 'la TVA du ticket sera répartie entre les articles à 5,5 %, y compris « Consigne ». La TVA de la vente sera de 8,83 € au total.', [135.50, 8.83], [
				'Consigne' => [5.5, 9.52, 0.48], 'Port' => [20.0, 16.67, 3.33], 'Carottes' => [5.5, 100.48, 5.02],
			]],
		] as $case => [$vat, $sentence, $expected, $expectedItems]) {

			$eDocument = $this->readReceipt(['Consigne' => 10.00, 'Port' => 20.00, 'Carottes' => 105.50], ['numero' => 'T'.uniqid()]);

			if($vat !== NULL) {
				$this->saveVat($eDocument, 'Port', $vat);
			}

			$this->associate($eDocument, $products);

			$block = array_find($this->readBlocks($eDocument), fn(string $text) => str_contains($text, 'Si vous importez')) ?? '';
			$this->assertTrue(str_ends_with($block, 'Si vous importez sans rien modifier, '.$sentence), $case.' : '.$block);

			$eSale = ImportLib::import($this->getDocument($eDocument), [
				'deliveredAt' => '2026-10-03',
				'payments' => $this->getPaymentsInput([\payment\MethodLib::CASH => 135.50]),
			]);

			$eSale = \selling\SaleLib::getById($eSale['id']);
			$this->assertEquals($expected, [$eSale['priceIncludingVat'], $eSale['vat']], $case);

			$items = $this->getSaleItems($eSale);

			foreach($expectedItems as $label => [$rate, $priceExcludingVat, $vatItem]) {
				$eItem = $items[$label];
				$this->assertEquals([$rate, $vatItem, $priceExcludingVat], [$eItem['vatRate'], round($eItem['vat'], 2), round($eItem['price'] - $eItem['vat'], 2)], $case.' : '.$label);
			}

		}

	}

	/**
	 * La page ne dit pas l'effet d'un import qu'un écart de TVA retient.
	 */
	public function testEffectOfTheImportIsNotToldWhenItIsHeld(): void {

		$eDocument = $this->readDocument(['type' => 'facture', 'numero' => 'F'.uniqid()] + self::RECEIPT, [
			$this->getArticle('Consigne', 10.00, 5.5, vat: 0.52),
			$this->getArticle('Port', 20.00, 5.5, vat: 1.04),
			$this->getArticle('Carottes', 105.50, 5.5, vat: 5.50),
		], pdf: TRUE);
		DocumentLib::confirmSeller($this->getDocument($eDocument));

		$text = $this->readPage($eDocument);
		$this->assertTrue(str_contains($text, 'Il manque 30,00 € d\'articles dans la TVA de la facture'), $text);
		$this->assertFalse(str_contains($text, 'Si vous importez'), $text);

		$eDocument = $this->readDocument(['total' => 188.25] + self::INVOICE, [
			$this->getArticle('Carottes', 120.00, NULL),
			$this->getArticle('Divers', 30.00, NULL),
			$this->getArticle('Port', 30.00, NULL),
		], pdf: TRUE);
		DocumentLib::confirmSeller($this->getDocument($eDocument));

		$this->assertBlock('Il manque 30,00 € d\'articles dans la TVA de la facture', 'La TVA de la facture est calculée sur 158,25 € d\'articles, pour un total de 188,25 €. Les articles « Divers » et « Port » coûtent chacun 30,00 €. Si l\'un des deux n\'est pas compté dans la TVA de la facture, modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA. Si vous importez sans rien modifier, la TVA de la facture sera répartie entre tous les articles.', $eDocument);

		// 2,50 sur 17,50 ne tombe sur aucun taux : la ligne à vérifier retient l'import
		$eDocument = $this->readReceipt(['Consigne' => 10.00, 'Port' => 20.00, 'Carottes' => 105.50]);
		$this->saveVat($eDocument, 'Port', '2.50');

		$this->assertControl(['vatGap' => 0.0, 'rateUnknown' => [1]], $eDocument);
		$this->assertBlock('Il manque encore 10,00 € d\'articles dans la TVA du ticket', 'L\'article « Consigne » coûte 10,00 €. S\'il n\'est pas compté dans la TVA du ticket, modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA.', $eDocument);

	}

	/**
	 * Un article désigné puis corrigé au-delà de l'écart : la page le dit et l'import attend, sans TVA négative ailleurs.
	 */
	public function testChosenLineBeyondTheGapIsReported(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);

		$this->saveVat($eDocument, 'Miel', '5.00');
		$this->assertControl(['vat' => 10.50], $eDocument);

		$this->saveLine($eDocument, 'Miel', ['amountIncludingVat' => '36.00', 'vatAmount' => '6.00']);
		$this->saveLine($eDocument, 'Carottes', ['amountIncludingVat' => '69.50']);

		// 69,50 et 30,00 TTC à 5,5 % : 3,62 et 1,56
		$this->assertLine([5.5, 3.62, 69.50], $eDocument, 'Carottes');
		$this->assertLine([5.5, 1.56, 30.00], $eDocument, 'Navets');
		$this->assertControl(['amountGap' => 0.0, 'ready' => FALSE], $eDocument);
		$this->assertGap(['keys' => [0], 'candidates' => [], 'exceeded' => TRUE], $eDocument);

		$this->assertBlock('Vérifiez la TVA de « Miel »', 'Une TVA est indiquée pour cet article, qui coûte 36,00 €. Mais il n\'y a que 30,00 € d\'articles qui ne sont pas comptés dans la TVA du ticket.'."\n".'S\'il est déjà compté dans la TVA du ticket, modifiez la ligne et effacez la TVA. Sinon, corrigez le montant de l\'article.', $eDocument);

		$text = $this->readPage($eDocument);
		$this->assertFalse(str_contains($text, 'de TVA en trop') or preg_match('/Il manque [0-9,]+ € de TVA/', $text) === 1 or str_contains($text, 'est ajoutée à celle du ticket'), 'un seul bloc pour un seul défaut');

		$this->saveLine($eDocument, 'Carottes', ['amountIncludingVat' => '75.50']);
		$this->saveLine($eDocument, 'Miel', ['amountIncludingVat' => '30.00', 'vatAmount' => '5.00']);
		$this->assertControl(['vatGap' => 0.0, 'vat' => 10.50], $eDocument);
		$this->assertGap(['exceeded' => FALSE], $eDocument);

	}

	/**
	 * Un second article reçoit sa TVA alors que le premier fait déjà l'écart : elle ne se retire pas aux carottes, et
	 * vider celle du premier rend le document juste.
	 */
	public function testSecondLineChosenByMistakeKeepsTheVatOfTheOthers(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);

		$this->saveVat($eDocument, 'Miel', '5.00');
		$this->saveVat($eDocument, 'Navets', '1.60');

		$this->assertLine([5.5, 3.94, 75.50], $eDocument, 'Carottes');
		$this->assertControl(['ready' => FALSE], $eDocument);
		$this->assertGap(['keys' => [0, 1], 'exceeded' => TRUE], $eDocument);
		$this->assertBlock('Vérifiez la TVA de « Miel » et « Navets »', 'Une TVA est indiquée pour chacun de ces articles, qui coûtent 60,00 € au total. Mais il n\'y a que 30,00 € d\'articles qui ne sont pas comptés dans la TVA du ticket.'."\n".'Si l\'un d\'eux est déjà compté dans la TVA du ticket, modifiez la ligne et effacez la TVA. Sinon, corrigez le montant de l\'article qui est faux.', $eDocument);

		$this->saveVat($eDocument, 'Miel', '');

		$this->assertOthers(100.00, 5.50, $eDocument, 'Navets');
		$this->assertControl(['vatGap' => 0.0, 'vat' => 7.10], $eDocument);

	}

	/**
	 * Un article d'un autre montant que l'écart est compris dans la base : sa TVA saisie en fait partie.
	 */
	public function testLineLargerThanTheGapIsInTheBase(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);

		$this->saveVat($eDocument, 'Carottes', '3.94');

		$this->assertLine([5.5, 3.94, 75.50], $eDocument, 'Carottes');
		$this->assertGap(['keys' => [], 'remaining' => 30.0], $eDocument);
		$this->assertEquals(5.50, $this->getControl($eDocument)['vat']);

	}

	/**
	 * Un article qui manquait, ajouté avec sa TVA et trop grand pour l'écart, est compris dans la base.
	 */
	public function testAddedLineLargerThanTheGapIsInTheBase(): void {

		$eDocument = $this->readDocument(['type' => 'facture'] + self::RECEIPT, [$this->getArticle('Consigne', 30.00, NULL), $this->getArticle('Carottes', 55.50, NULL)], pdf: TRUE);

		$this->addLine($eDocument, 'Navets', '50.00', '2.61');

		$this->assertLine([5.5, 2.61, 50.00], $eDocument, 'Navets');
		$this->assertGap(['keys' => [], 'exact' => [0], 'exceeded' => FALSE], $eDocument);

	}

	/**
	 * Une facture hors taxes dont le total compte la TVA de l'article en plus : la TVA saisie ne rend aucune part
	 * négative, et l'import attend.
	 */
	public function testNoShareIsNegative(): void {

		$eDocument = $this->readDocument(['type' => 'facture', 'base' => 'ht', 'total' => 141.50] + self::RECEIPT, [
			$this->getArticle('Carottes', 100.00, NULL),
			$this->getArticle('Miel', 30.00, NULL),
		], pdf: TRUE);

		$this->saveVat($eDocument, 'Miel', '6.00');

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			$this->assertTrue($eLine['vatAmount'] >= 0.0, $eLine['label'].' : '.$eLine['vatAmount']);
		}

		$this->assertControl(['ready' => FALSE], $eDocument);

	}

	/**
	 * Une TVA saisie qui ne tombe sur aucun taux : la page dit de la vérifier, et ne prétend pas qu'elle manque.
	 */
	public function testVatEnteredWithoutRateIsToCheck(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Carottes' => 105.50]);

		$this->saveVat($eDocument, 'Miel', '1.22');

		$this->assertBlock('La TVA d\'un article ne correspond à aucun taux', 'L\'article « Miel » de 30,00 € n\'est pas compté dans la TVA du ticket. Vérifiez la TVA saisie, ou effacez-la et associez l\'article à un produit qui a un taux de TVA.', $eDocument);
		$this->assertFalse(str_contains($this->readPage($eDocument), 'Il manque la TVA d\'un article'));

		// Le geste annoncé : vidée, la TVA vient du produit
		$this->saveVat($eDocument, 'Miel', '');
		$this->associate($eDocument, ['Miel' => $this->createProduct('Miel', NULL)]);
		$control = $this->assertControl(['rateUnknown' => []], $eDocument);
		$this->assertEquals([5.5, 1.56], [$control['rates'][0], $control['cLine'][0]['vatAmount']]);

	}

	/**
	 * Le libellé vient du document : il est échappé. Un écart au total se corrige avant l'écart à la base.
	 */
	public function testBlockEscapesTheLabelAndWaitsForTheTotal(): void {

		$eDocument = $this->readReceipt(['<i>Miel</i>' => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);
		$this->assertTrue(str_contains($this->readBlock($eDocument), '« <i>Miel</i> »'), 'le libellé tel que le document l\'imprime');

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Navets' => 30.00, 'Carottes' => 85.50]);
		$this->assertEquals('', $this->readBlock($eDocument), 'le total d\'abord');

	}

	/**
	 * L'aide du champ laissé vide sur une ligne qui peut être hors de la base, et sur elle seule.
	 */
	public function testEmptyVatIsExplained(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);

		foreach(['Miel' => TRUE, 'Carottes' => FALSE] as $label => $explained) {

			$thrown = $this->replayLine('update', 'GET', $this->getLine($eDocument, $label));
			$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

			$html = new LineUi()->update($this->getElementReplayed())->body;
			$this->assertEquals($explained, str_contains($html, 'Laissez ce champ vide si l\'article est déjà compté dans la TVA du document.'), $label);
			$this->assertFalse(str_contains($html, 'base de TVA'), $label);

		}

	}

	/**
	 * La confirmation donne la TVA de la vente, et ne dit imprimée que celle du ticket.
	 */
	public function testImportGivesTheVatOfTheSale(): void {

		$eDocument = $this->readBalance();
		$this->saveVat($eDocument, 'Comptage libre', '1.60');

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			if($eLine['label'] !== 'Comptage libre') {
				$this->associate($eDocument, [$eLine['label'] => $this->createProduct($eLine['label'], NULL)]);
			}
		}

		$thrown = $this->replayPage('external/document', 'import', 'GET', \user\ConnectionLib::getOnline(), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eDocument['id'],
			'deliveredAt' => '2026-10-03',
			'payments' => $this->getPaymentsInput([\payment\MethodLib::CASH => 829.57]),
		]);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

		$text = html_entity_decode(strip_tags(str_replace('</dt>', ' ', new DocumentUi()->import($this->getElementReplayed())->body)));

		$this->assertTrue(str_contains($text, 'Dont TVA 43,23'), $text);
		$this->assertTrue(str_contains($text, 'sera de 43,23'), $text);
		$this->assertTrue(str_contains($text, 'dont 41,63'), $text);
		$this->assertFalse(str_contains($text, 'celle imprimée sur le ticket'), $text);

	}

	/**
	 * Un ticket dont une partie des articles n'est pas lue : ceux qui le sont n'atteignent pas la base, rien ne dit que
	 * l'un d'eux en est hors.
	 */
	public function testLinesBelowTheBaseAreInIt(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Carottes' => 60.00]);

		$this->assertLine([5.5, 1.56, 30.00], $eDocument, 'Miel');
		$this->assertEquals(NULL, $this->getControl($eDocument)['outOfBase']);

	}

	/**
	 * Une ventilation imprimée à zéro ne laisse aucun article hors d'une base : elle n'en imprime pas.
	 */
	public function testZeroBaseLeavesNothingOut(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00], ['total' => 30.00, 'tva' => 0.0, 'tva_par_taux' => [['taux' => 5.5, 'base' => 0.0, 'tva' => 0.0]]]);

		$this->assertEquals(NULL, $this->getControl($eDocument)['outOfBase']);
		$this->assertEquals('', $this->readBlock($eDocument));

	}

	/**
	 * Une base mal lue, ou un taux que la lecture a manqué, n'est pas un article hors de la base : la TVA imprimée couvre
	 * alors tous les articles et s'y répartit. Montants de documents réels, chacun avec un article du montant du faux écart.
	 */
	public function testMisreadBaseLeavesNothingOut(): void {

		foreach([
			'base à 0,27 de sa TVA, 28 lignes' => ['ttc', 811.22, 42.29, 763.93, 42.29, 5.00, 28],
			'base très loin de sa TVA' => ['ttc', 489.05, 25.48, 356.32, 25.48, 107.25, 12],
			'facture, base à 0,22 de sa TVA, 9 lignes' => ['ht', 241.90, 12.61, 225.20, 12.61, 4.09, 9],
			'TVA du document au-delà de la ventilation' => ['ttc', 1033.98, 53.68, 958.16, 52.69, 23.13, 20],
		] as $case => [$taxes, $total, $vatTotal, $base, $vat, $gap, $count]) {

			$eDocument = $this->readVentilation($taxes, $total, $vatTotal, $base, $vat, $gap, $count);
			$cLine = LineLib::getByDocument($eDocument);

			// `getColumn()` passe une ligne sans taux sous silence, sauf dans leur nombre
			$this->assertEquals(array_fill(0, $count, 5.5), $cLine->getColumn('vatRate'), $case.' : toutes les lignes ont le taux');
			$this->assertEquals($vat, round($cLine->sum('vatAmount'), 2), $case.' : la TVA imprimée est répartie');
			$this->assertControl(['amountGap' => 0.0, 'vatGap' => round($vatTotal - $vat, 2), 'outOfBase' => NULL], $eDocument);

		}

	}

	/**
	 * Une ventilation qui se tient, à l'arrondi près (8,29 imprimés pour 8,28 calculés), dit bien ce qu'elle laisse dehors.
	 */
	public function testConsistentBaseTellsTheGap(): void {

		foreach([
			['ttc', 899.68, 46.12, 838.56, 15.00, 12],
			['ttc', 1097.46, 56.11, 1020.22, 21.13, 12],
			['ttc', 829.57, 41.63, 756.94, 31.00, 31],
			['ttc', 740.89, 38.42, 698.51, 3.96, 12],
			['ht', 214.00, 8.29, 150.51, 55.20, 2],
		] as [$taxes, $total, $vat, $base, $gap, $count]) {

			$eDocument = $this->readVentilation($taxes, $total, $vat, $base, $vat, $gap, $count);

			$this->assertLine([NULL, 0.0, $gap], $eDocument, 'Divers');
			$this->assertOthers($base, $vat, $eDocument, 'Divers');
			$this->assertGap(['amount' => $gap, 'keys' => [0]], $eDocument);

		}

	}

	/**
	 * Un article qui fait l'écart à lui seul, puis un plus petit qui reçoit sa TVA : les deux sont dits, et la TVA du
	 * second ne se retire pas aux carottes.
	 */
	public function testSmallerLineIsNotHiddenByTheExactOne(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Port' => 20.00, 'Carottes' => 85.50]);

		$this->saveVat($eDocument, 'Miel', '5.00');
		$this->saveVat($eDocument, 'Port', '3.33');

		$this->assertGap(['keys' => [0, 1], 'exceeded' => TRUE], $eDocument);
		$this->assertLine([5.5, 4.46, 85.50], $eDocument, 'Carottes');

	}

	/**
	 * Quelques centimes de trop ne font pas d'écart de TVA : le dépassement retient seul l'import.
	 */
	public function testExceededGapHoldsTheImportAlone(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Carottes' => 105.50]);
		$this->associate($eDocument, ['Miel' => $this->createProduct('Miel', NULL), 'Carottes' => $this->createProduct('Carotte', NULL)]);

		$this->saveVat($eDocument, 'Miel', '5.00');
		$this->assertControl(['ready' => TRUE], $eDocument);

		$this->saveLine($eDocument, 'Miel', ['amountIncludingVat' => '30.05', 'vatAmount' => '5.00']);
		$this->saveLine($eDocument, 'Carottes', ['amountIncludingVat' => '105.45']);

		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'rateUnknown' => [], 'ready' => FALSE], $eDocument);
		$this->assertWaiting('Vérifiez d\'abord la TVA de « Miel »', $eDocument);

	}

	/**
	 * Plusieurs articles retiennent l'import : la raison les nomme comme l'encart. Leur libellé vient du document, il est
	 * échappé partout où il se lit.
	 */
	public function testExceededLinesAreNamedAndEscaped(): void {

		$label = '<b>Miel</b> & cire';

		$eDocument = $this->readReceipt([$label => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);
		$this->associateAll($eDocument);

		$this->saveVat($eDocument, $label, '5.00');
		$this->saveVat($eDocument, 'Navets', '1.60');

		$this->assertGap(['keys' => [0, 1], 'exceeded' => TRUE], $eDocument);
		$this->assertTrue(array_key_exists('Vérifiez la TVA de « '.$label.' » et « Navets »', $this->readBlocks($eDocument)), 'le titre de l\'encart');
		$this->assertWaiting('Vérifiez d\'abord la TVA de « '.$label.' » et « Navets »', $eDocument);

	}

	/**
	 * Des articles du même nom : un nom seul en désignerait un, le titre et la raison disent combien ils sont.
	 */
	public function testExceededLinesOfTheSameLabelAreCounted(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Panier', 30.00, NULL),
			$this->getArticle('Panier', 30.00, NULL),
			$this->getArticle('Carottes', 75.50, NULL),
		]);
		$this->associateAll($eDocument);

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			if($eLine['label'] === 'Panier') {
				$this->saveElement($eLine, ['vatAmount' => '5.00']);
			}
		}

		$this->assertGap(['keys' => [0, 1], 'exceeded' => TRUE], $eDocument);
		$this->assertBlock('Vérifiez la TVA de 2 articles « Panier »', 'Une TVA est indiquée pour chacun de ces articles, qui coûtent 60,00 € au total. Mais il n\'y a que 30,00 € d\'articles qui ne sont pas comptés dans la TVA du ticket.'."\n".'Si l\'un d\'eux est déjà compté dans la TVA du ticket, modifiez la ligne et effacez la TVA. Sinon, corrigez le montant de l\'article qui est faux.', $eDocument);
		$this->assertWaiting('Vérifiez d\'abord la TVA de 2 articles « Panier »', $eDocument);

	}

	/**
	 * Un seul article, plus grand d'un centime que l'écart arrondi.
	 */
	public function testLineOneCentAboveTheGapIsChosen(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Carottes' => 105.50], ['tva_par_taux' => [['taux' => 5.5, 'base' => 100.01, 'tva' => 5.50]]]);

		$this->saveVat($eDocument, 'Miel', '5.00');

		$this->assertLine([NULL, 5.00, 30.00], $eDocument, 'Miel');
		$this->assertLine([5.5, 5.50, 105.50], $eDocument, 'Carottes');

	}

	/**
	 * Une TVA saisie sur un article de la base, au-delà de celle du ticket : les autres gardent la TVA de leur taux.
	 */
	public function testVatBeyondTheTicketLeavesNoNegativeShare(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Navets' => 30.00, 'Carottes' => 75.50]);

		$this->saveVat($eDocument, 'Carottes', '8');

		$this->assertLine([5.5, 1.56, 30.00], $eDocument, 'Miel');
		$this->assertLine([5.5, 1.56, 30.00], $eDocument, 'Navets');
		$this->assertControl(['vatGap' => -5.62, 'ready' => FALSE], $eDocument);

	}

	/**
	 * Le second article hors de la base manquait à la lecture. À côté d'un article désigné, seules les lignes saisies le
	 * sont : sa TVA est demandée à l'ajout, et ne se retire pas aux carottes.
	 */
	public function testAddedLineCompletesTheChosenOne(): void {

		$eDocument = $this->readDocument(['type' => 'facture'] + self::RECEIPT, [$this->getArticle('Port', 20.00, NULL), $this->getArticle('Carottes', 105.50, NULL)], pdf: TRUE);

		$this->saveVat($eDocument, 'Port', '3.33');
		$this->assertGap(['keys' => [0], 'remaining' => 10.0], $eDocument);

		$input = ['label' => 'Consigne', 'quantity' => '1', 'unit' => '', 'amountIncludingVat' => '10.00', 'vatAmount' => '', 'free' => '1'];

		$fw = new \FailWatch();
		$this->replayCreate('doCreate', 'POST', $eDocument, $input);
		$this->assertTrue($fw->has('Line::vatAmount.required'), (string)$fw);

		$this->addLine($eDocument, 'Consigne', '10.00', '0');

		$this->assertLine([NULL, 0.0, 10.00], $eDocument, 'Consigne');
		$this->assertLine([5.5, 5.50, 105.50], $eDocument, 'Carottes');
		$this->assertGap(['keys' => [0, 2], 'remaining' => 0.0], $eDocument);
		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'vat' => 8.83], $eDocument);

	}

	/**
	 * La lecture trouve Miel par son montant, ce qui n'est qu'une déduction : dès qu'une TVA est saisie, seules les lignes
	 * saisies sont hors de la base. L'ordre des saisies ne change rien, et vider l'une revient à ne pas l'avoir saisie.
	 */
	public function testOrderOfTheGesturesDoesNotMatter(): void {

		$port = ['Port' => '3.33'];
		$honey = ['Miel' => '5.00'];
		$deposit = ['Consigne' => '0'];

		foreach([
			'port seul' => [[$port], [
				'Miel' => [5.5, 30.00], 'Port' => [NULL, 20.00], 'Consigne' => [5.5, 10.00], 'Carottes' => [5.5, 75.50],
			], 8.83, 10.0, FALSE],
			'port et consigne' => [[$port, $deposit], [
				'Miel' => [5.5, 30.00], 'Port' => [NULL, 20.00], 'Consigne' => [NULL, 10.00], 'Carottes' => [5.5, 75.50],
			], 8.83, 0.0, FALSE],
			'port et miel' => [[$port, $honey], [
				'Miel' => [NULL, 30.00], 'Port' => [NULL, 20.00], 'Consigne' => [5.5, 10.00], 'Carottes' => [5.5, 75.50],
			], NULL, 0.0, TRUE],
			'les trois' => [[$port, $honey, $deposit], [
				'Miel' => [NULL, 30.00], 'Port' => [NULL, 20.00], 'Consigne' => [NULL, 10.00], 'Carottes' => [5.5, 75.50],
			], NULL, 0.0, TRUE],
		] as $case => [$gestures, $expected, $vat, $remaining, $exceeded]) {

			$states = [];

			foreach($this->getPermutations($gestures) as $permutation) {

				$eDocument = $this->readReceipt(['Miel' => 30.00, 'Port' => 20.00, 'Consigne' => 10.00, 'Carottes' => 75.50]);
				$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Miel');

				foreach($permutation as $gesture) {
					$this->saveVat($eDocument, key($gesture), current($gesture));
				}

				$lines = [];

				foreach(LineLib::getByDocument($eDocument) as $eLine) {
					$lines[$eLine['label']] = [$eLine['vatRate'], $eLine['amountIncludingVat']];
				}

				$this->assertEquals($expected, $lines, $case);
				$this->assertGap(['remaining' => $remaining, 'exceeded' => $exceeded], $eDocument);

				$control = $this->getControl($eDocument);

				if($vat !== NULL) {
					$this->assertEquals([$vat, 0.0], [$control['vat'], $control['vatGap']], $case.' : la TVA de la vente');
				} else {
					$this->assertFalse($control['ready'], $case);
					$this->assertEquals(1, count(array_filter(array_keys($this->readBlocks($eDocument)), fn(string $title) => str_starts_with($title, 'Vérifiez la TVA de « Miel »'))), $case);
				}

				$states[] = LineLib::getByDocument($eDocument)->getColumn('vatAmount');

			}

			$this->assertEquals(1, count(array_unique(array_map(json_encode(...), $states))), $case.' : la même TVA sur chaque ligne dans tous les ordres');

		}

	}

	/**
	 * Le montant de Miel est celui de l'écart par hasard, Port et Consigne sont hors de la base : Miel associé à son
	 * produit, la vente s'importe à la bonne TVA.
	 */
	public function testLineFoundByChanceGoesBackToTheBase(): void {

		$eDocument = $this->readReceipt(['Miel' => 30.00, 'Port' => 20.00, 'Consigne' => 10.00, 'Carottes' => 75.50]);

		$this->saveVat($eDocument, 'Port', '3.33');
		$this->saveVat($eDocument, 'Consigne', '0');

		foreach(['Miel', 'Port', 'Consigne', 'Carottes'] as $label) {
			$this->associate($eDocument, [$label => $this->createProduct($label, NULL)]);
		}

		$control = $this->assertControl(['vat' => 8.83, 'vatGap' => 0.0, 'ready' => TRUE], $eDocument);
		$this->assertEquals([5.5, 20.0, 0.0, 5.5], array_values($control['rates']));
		$this->assertFalse(str_contains($this->readPage($eDocument), '« Miel »'), 'la page ne dit plus Miel hors de la base');

	}

	/**
	 * Une TVA imprimée au taux du ticket, sans ce taux, ne désigne pas l'article : sans geste, la vente garde la TVA du
	 * ticket. À un centime du taux ou à moins d'un point, c'est encore lui.
	 */
	public function testPrintedVatAtTheRateIsInTheBase(): void {

		foreach([1.30, 1.31, 1.25] as $vat) {

			$eDocument = $this->readDocument(self::RECEIPT, [
				$this->getArticle('Consigne', 10.00, NULL),
				$this->getArticle('Port', 20.00, NULL),
				$this->getArticle('Navets', 25.00, NULL, vat: $vat),
				$this->getArticle('Carottes', 80.50, NULL),
			]);

			$this->assertLine([5.5, $vat, 25.00], $eDocument, 'Navets');
			$this->assertControl(['vat' => 5.50, 'vatGap' => 0.0], $eDocument);
			$this->assertGap(['keys' => [], 'remaining' => 30.0], $eDocument);

		}

		// Une petite ligne : 0,02 sur 0,30 font 7,1 %, l'arrondi de 5,5 %
		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Sachet', 0.30, NULL, vat: 0.02),
			$this->getArticle('Port', 20.00, NULL),
			$this->getArticle('Carottes', 115.20, NULL),
		]);

		$this->assertLine([5.5, 0.02, 0.30], $eDocument, 'Sachet');
		$this->assertControl(['vat' => 5.50], $eDocument);

		// Une TVA à 20 % n'est pas dans une base à 5,5 % : l'article en est hors, imprimée ou saisie
		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Port', 20.00, NULL, vat: 3.33),
			$this->getArticle('Carottes', 115.50, NULL),
		]);

		$this->assertLine([NULL, 3.33, 20.00], $eDocument, 'Port');
		$this->assertControl(['vat' => 8.83, 'vatGap' => 0.0], $eDocument);

	}

	/**
	 * Un article de la base manquait, à côté de celui que la lecture a trouvé hors d'elle : ajouté avec sa TVA, il ne
	 * passe pas pour désigné à sa place.
	 */
	public function testAddedLineOfTheBaseIsNotChosen(): void {

		$eDocument = $this->readDocument(['type' => 'facture'] + self::RECEIPT, [$this->getArticle('Miel', 30.00, NULL), $this->getArticle('Carottes', 95.50, NULL)], pdf: TRUE);
		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Miel');

		$this->addLine($eDocument, 'Navets', '10.00', '0.52');

		$this->assertLine([5.5, 0.52, 10.00], $eDocument, 'Navets');
		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Miel');
		$this->assertGap(['keys' => [0]], $eDocument);

	}

	/**
	 * Les articles de la base impriment tous leur TVA, à quelques centimes de celle du ticket : l'arrondi se répartit, et
	 * les autres articles ne prennent pas chacun la TVA du taux.
	 */
	public function testRoundingOfThePrintedVatIsShared(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Navets', 25.00, NULL, vat: 1.31),
			$this->getArticle('Carottes', 80.50, NULL, vat: 4.20),
			$this->getArticle('Port', 20.00, NULL),
			$this->getArticle('Consigne', 10.00, NULL),
		]);

		$this->assertControl(['vat' => 5.50, 'vatGap' => 0.0], $eDocument);
		$this->assertGap(['keys' => [], 'remaining' => 30.0], $eDocument);

	}

	/**
	 * Aucun article ne tient dans l'écart : « autre » ne se dit que si un article est déjà désigné.
	 */
	public function testNoArticleFitsInTheGap(): void {

		$eDocument = $this->readReceipt(['Meuble' => 40.00, 'Carottes' => 95.50]);
		$this->assertBlock('Il manque 30,00 € d\'articles dans la TVA du ticket', 'La TVA du ticket est calculée sur 105,50 € d\'articles, pour un total de 135,50 €. Aucun article ne correspond à ces 30,00 €. Vérifiez les montants et la TVA des articles avant d\'importer.', $eDocument);

		$eDocument = $this->readReceipt(['Port' => 20.00, 'Meuble' => 40.00, 'Carottes' => 75.50]);
		$this->saveVat($eDocument, 'Port', '3.33');
		$this->assertBlock('Il manque encore 10,00 € d\'articles dans la TVA du ticket', 'Aucun autre article ne correspond à ces 10,00 €. Vérifiez les montants et la TVA des articles avant d\'importer.', $eDocument);

	}

	/**
	 * Ce que la page dit d'un écart sans article désigné, sur un ticket et sur une facture. Un article à un autre taux
	 * retire la phrase des deux montants, dont la différence n'est plus l'écart, et n'est pas de ceux qui se partagent la
	 * TVA imprimée.
	 */
	public function testGapWithoutChosenLineIsTold(): void {

		$base = 'La TVA du ticket est calculée sur 105,50 € d\'articles, pour un total de 135,50 €. ';
		$enter = 'modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA. ';
		$each = 'Modifiez la ligne de chaque article qui n\'est pas compté dans la TVA du ticket et saisissez la TVA, ou 0 si l\'article est vendu sans TVA. ';
		$import = 'Si vous importez sans rien modifier, la TVA du ticket sera répartie entre ';

		foreach([
			'un article' => [135.50, [['Miel', 30.00, 5.5], ['Carottes', 105.50, 5.5]],
				$base.'L\'article « Miel » coûte 30,00 €. S\'il n\'est pas compté dans la TVA du ticket, '.$enter.$import.'tous les articles.'],
			'deux articles' => [135.50, [['Miel', 30.00, NULL], ['Port', 30.00, NULL], ['Carottes', 75.50, NULL]],
				$base.'Les articles « Miel » et « Port » coûtent chacun 30,00 €. Si l\'un des deux n\'est pas compté dans la TVA du ticket, '.$enter.$import.'tous les articles.'],
			'trois articles' => [135.50, [['Miel', 30.00, NULL], ['Port', 30.00, NULL], ['Navets', 30.00, NULL], ['Carottes', 45.50, NULL]],
				$base.'Les articles « Miel », « Port » et « Navets » coûtent chacun 30,00 €. Si l\'un d\'eux n\'est pas compté dans la TVA du ticket, '.$enter.$import.'tous les articles.'],
			'trois du même nom' => [135.50, [['Miel', 30.00, NULL], ['Miel', 30.00, NULL], ['Miel', 30.00, NULL], ['Carottes', 45.50, NULL]],
				$base.'3 articles « Miel » coûtent chacun 30,00 €. Si l\'un d\'eux n\'est pas compté dans la TVA du ticket, '.$enter.$import.'tous les articles.'],
			'un article à 0 %' => [139.50, [['Miel', 30.00, NULL], ['Port', 30.00, NULL], ['Carottes', 75.50, NULL], ['Timbres', 4.00, 0]],
				'Les articles « Miel » et « Port » coûtent chacun 30,00 €. Si l\'un des deux n\'est pas compté dans la TVA du ticket, '.$enter.$import.'les articles à 5,5 %, y compris « Miel » et « Port ».'],
			'un article à 0 %, sans article du montant' => [139.50, [['Consigne', 10.00, NULL], ['Port', 20.00, NULL], ['Carottes', 105.50, NULL], ['Timbres', 4.00, 0]],
				$each.$import.'les articles à 5,5 %.'],
		] as $case => [$total, $articles, $expected]) {

			$rows = array_map(fn(array $article) => $this->getArticle(...$article), $articles);

			foreach([
				'ticket' => ['numero' => 'T'.uniqid()],
				'facture' => ['type' => 'facture', 'numero' => 'F'.uniqid()],
			] as $type => $header) {

				$invoice = ($type === 'facture');

				$eDocument = $this->readDocument(['total' => $total] + $header + self::RECEIPT, $rows, pdf: $invoice);

				if($invoice) {
					DocumentLib::confirmSeller($this->getDocument($eDocument));
				}

				$this->assertGap(['keys' => [], 'remaining' => 30.0], $eDocument);
				$this->assertBlock(
					$invoice ? 'Il manque 30,00 € d\'articles dans la TVA de la facture' : 'Il manque 30,00 € d\'articles dans la TVA du ticket',
					$invoice ? str_replace('du ticket', 'de la facture', $expected) : $expected,
					$eDocument
				);

			}

		}

	}

	/**
	 * Une remise à 0 % du montant de l'article désigné : le total et la base imprimée s'écartent alors du montant qui
	 * reste, et la page ne les cite pas pour autant à côté d'un article désigné.
	 */
	public function testPrintedAmountsAreNotToldBesideAChosenLine(): void {

		$eDocument = $this->readDocument(['total' => 115.50] + self::RECEIPT, [
			$this->getArticle('Port', 20.00, NULL),
			$this->getArticle('Consigne', 10.00, NULL),
			$this->getArticle('Remise', -20.00, 0),
			$this->getArticle('Carottes', 105.50, NULL),
		]);

		$this->saveVat($eDocument, 'Port', '3.33');
		$this->assertGap(['keys' => [0], 'remaining' => 10.0], $eDocument);

		$this->assertBlock('Il manque encore 10,00 € d\'articles dans la TVA du ticket', 'L\'article « Consigne » coûte 10,00 €. S\'il n\'est pas compté dans la TVA du ticket, modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA. Si vous importez sans rien modifier, la TVA du ticket sera répartie entre les articles à 5,5 %, y compris « Consigne ». La TVA de la vente sera de 8,83 € au total.', $eDocument);

	}

	/**
	 * Un ticket de caisse déjà importé se retire du rapport : la TVA de la vente n'est plus celle du ticket de balance, et la
	 * page le dit sans parler de tous les articles.
	 */
	public function testVatOfTheSaleIsToldWhenAReceiptIsDeducted(): void {

		$carrots = fn(float $amount, float $quantity, ?float $vat) => ['numero' => '14', 'quantite' => $quantity] + $this->getArticle('Carottes', $amount, NULL, vat: $vat);
		$report = ['balance' => '1', 'rapport' => '20261003001', 'date_document' => '2026-10-03'];

		$eDocumentReceipt = $this->readDocument($report + ['type' => 'caisse', 'numero' => 'T'.uniqid(), 'total' => 10.55, 'tva' => 0.55, 'especes' => 10.55], [$carrots(10.55, 1, 0.55)]);

		foreach(LineLib::getByDocument($eDocumentReceipt) as $eLine) {
			$eLine['free'] = TRUE;
			LineLib::update($eLine, ['free']);
		}

		ImportLib::import($this->getDocument($eDocumentReceipt), [
			'deliveredAt' => '2026-10-03',
			'payments' => $this->getPaymentsInput([\payment\MethodLib::CASH => 10.55]),
		]);

		$eDocument = $this->readDocument($report + ['type' => 'balance', 'especes' => 135.50] + self::RECEIPT, [
			$this->getArticle('Consigne', 10.00, NULL),
			$this->getArticle('Port', 20.00, NULL),
			$carrots(105.50, 10, NULL),
		]);

		$this->assertEquals(1, $this->getControl($eDocument)['deduction']['cDocument']->count(), 'prémisse : le ticket de caisse se retire');
		$this->assertBlock('Il manque 30,00 € d\'articles dans la TVA du ticket', 'La TVA du ticket est calculée sur 105,50 € d\'articles, pour un total de 135,50 €. Modifiez la ligne de chaque article qui n\'est pas compté dans la TVA du ticket et saisissez la TVA, ou 0 si l\'article est vendu sans TVA. Si vous importez sans rien modifier, la TVA du ticket sera répartie entre les articles à 5,5 %. La TVA de la vente sera de 4,95 € au total.', $eDocument);

	}

	/**
	 * Les mêmes phrases sur une facture dont un article est désigné : le reste, sans article du montant puis avec un, la
	 * TVA ajoutée et les articles désignés en trop.
	 */
	public function testChosenLinesOfAnInvoiceAreTold(): void {

		$header = ['type' => 'facture', 'numero' => 'F'.uniqid()] + self::RECEIPT;

		$eDocument = $this->readDocument($header, [
			$this->getArticle('Port', 20.00, NULL),
			$this->getArticle('Consigne', 6.00, NULL),
			$this->getArticle('Ficelle', 4.00, NULL),
			$this->getArticle('Carottes', 105.50, NULL),
		], pdf: TRUE);
		DocumentLib::confirmSeller($this->getDocument($eDocument));

		$this->saveVat($eDocument, 'Port', '3.33');

		$this->assertBlock('Il manque encore 10,00 € d\'articles dans la TVA de la facture', 'Modifiez la ligne de chaque article qui n\'est pas compté dans la TVA de la facture et saisissez la TVA, ou 0 si l\'article est vendu sans TVA. Si vous importez sans rien modifier, la TVA de la facture sera répartie entre les articles à 5,5 %. La TVA de la vente sera de 8,83 € au total.', $eDocument);

		$this->saveVat($eDocument, 'Consigne', '1.00');

		$this->assertBlock('Il manque encore 4,00 € d\'articles dans la TVA de la facture', 'L\'article « Ficelle » coûte 4,00 €. S\'il n\'est pas compté dans la TVA de la facture, modifiez la ligne et saisissez la TVA, ou 0 s\'il est vendu sans TVA. Si vous importez sans rien modifier, la TVA de la facture sera répartie entre les articles à 5,5 %, y compris « Ficelle ». La TVA de la vente sera de 9,83 € au total.', $eDocument);
		$this->assertBlock('La TVA de 2 articles est ajoutée à celle de la facture', 'Les articles « Port » et « Consigne », 26,00 € au total, ne sont pas comptés dans la TVA de la facture. La TVA de la vente sera plus élevée de 4,33 €.', $eDocument);

		$eDocument = $this->readDocument(['numero' => 'F'.uniqid()] + $header, [
			$this->getArticle('Miel', 30.00, NULL),
			$this->getArticle('Navets', 30.00, NULL),
			$this->getArticle('Carottes', 75.50, NULL),
		], pdf: TRUE);
		DocumentLib::confirmSeller($this->getDocument($eDocument));

		$this->saveVat($eDocument, 'Miel', '5.00');
		$this->saveVat($eDocument, 'Navets', '1.60');

		$this->assertBlock('Vérifiez la TVA de « Miel » et « Navets »', 'Une TVA est indiquée pour chacun de ces articles, qui coûtent 60,00 € au total. Mais il n\'y a que 30,00 € d\'articles qui ne sont pas comptés dans la TVA de la facture.'."\n".'Si l\'un d\'eux est déjà compté dans la TVA de la facture, modifiez la ligne et effacez la TVA. Sinon, corrigez le montant de l\'article qui est faux.', $eDocument);

		$this->saveVat($eDocument, 'Navets', '');
		$this->saveLine($eDocument, 'Miel', ['amountIncludingVat' => '36.00', 'vatAmount' => '6.00']);

		$this->assertBlock('Vérifiez la TVA de « Miel »', 'Une TVA est indiquée pour cet article, qui coûte 36,00 €. Mais il n\'y a que 30,00 € d\'articles qui ne sont pas comptés dans la TVA de la facture.'."\n".'S\'il est déjà compté dans la TVA de la facture, modifiez la ligne et effacez la TVA. Sinon, corrigez le montant de l\'article.', $eDocument);

	}

	/**
	 * Un arrondi d'un centime entre la base et les articles n'empêche pas d'en désigner un.
	 */
	public function testRoundingDoesNotKeepALineInTheBase(): void {

		$eDocument = $this->readReceipt(['Consigne' => 10.00, 'Port' => 20.00, 'Carottes' => 105.50], ['tva_par_taux' => [['taux' => 5.5, 'base' => 100.01, 'tva' => 5.50]]]);
		$this->assertGap(['remaining' => 29.99], $eDocument);

		$this->saveVat($eDocument, 'Port', '3.33');
		$this->saveVat($eDocument, 'Consigne', '0');

		$this->assertGap(['keys' => [0, 1], 'remaining' => 0.0, 'exceeded' => FALSE], $eDocument);
		$this->assertControl(['vatGap' => 0.0, 'vat' => 8.83], $eDocument);

	}

	/**
	 * Un article qui imprime sa TVA sans taux, à côté de celui que la lecture a trouvé hors de la base : la TVA saisie sur
	 * le second ne fait pas passer le premier pour désigné.
	 */
	public function testVatEnteredKeepsAPrintedLineInTheBase(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Miel', 30.00, NULL),
			$this->getArticle('Navets', 57.50, NULL, vat: 3.00),
			$this->getArticle('Carottes', 48.00, NULL),
		]);
		$this->assertGap(['keys' => [0]], $eDocument);

		$this->saveVat($eDocument, 'Miel', '5.00');

		$this->assertOthers(100.00, 5.50, $eDocument, 'Miel');
		$this->assertGap(['keys' => [0], 'exceeded' => FALSE], $eDocument);

	}

	/**
	 * Jusqu'à un centime par ligne, et deux au moins, l'écart est un arrondi. Un centime de plus est un article.
	 */
	public function testRoundingIsNotALine(): void {

		foreach([
			// Trois lignes : trois centimes sont un arrondi, même quand un article a ce montant
			[105.53, ['Ficelle' => 0.03, 'Navets' => 50.00, 'Carottes' => 55.50], [5.5, 5.5, 5.5], 5.50, FALSE],
			[105.54, ['Ficelle' => 0.04, 'Navets' => 50.00, 'Carottes' => 55.50], [NULL, 5.5, 5.5], 5.50, TRUE],
			// La lecture répare elle-même une TVA à deux centimes du total (`ReadLib::repairVatRates()`)
			[105.52, ['Carottes' => 105.52], [5.5], 5.52, FALSE],
			[105.53, ['Carottes' => 105.53], [5.5], 5.50, TRUE],
		] as [$total, $amounts, $rates, $vat, $reported]) {

			$eDocument = $this->readReceipt($amounts, ['total' => $total]);

			$rows = LineLib::getByDocument($eDocument);

			$this->assertEquals(count($rates), $rows->count());

			foreach($rates as $position => $rate) {
				$this->assertEquals($rate, $rows[$position]['vatRate'], $total.' : '.$rows[$position]['label']);
			}

			$this->assertEquals($vat, round($rows->sum('vatAmount'), 2), $total.' : toute la TVA imprimée est répartie');
			$this->assertEquals($reported, $this->getControl($eDocument)['outOfBase'] !== NULL, $total.' : l\'écart signalé');

		}

	}

	/**
	 * Un montant mal lu, 40,00 pour 10,00, dépasse la base de 30,00 comme un article de ce montant : le total
	 * imprimé, égal à la base et sa TVA, dit qu'aucun n'est en dehors.
	 */
	public function testMisreadAmountIsNotOutOfTheBase(): void {

		$eDocument = $this->readReceipt(['Navets' => 40.00, 'Panier' => 30.00, 'Carottes' => 65.50], ['total' => 105.50]);

		$this->assertEquals([5.5, 5.5, 5.5], LineLib::getByDocument($eDocument)->getColumn('vatRate'));
		$this->assertControl(['amountGap' => -30.0, 'outOfBase' => NULL], $eDocument);

	}

	/**
	 * Un autre article corrigé, qui éloigne les lignes du total, ne rend pas à l'article le taux du ticket : c'est
	 * encore le total qui dit l'écart.
	 */
	public function testCorrectingAnotherLineKeepsTheRateUnknown(): void {

		$eDocument = $this->readReceipt(['Comptage libre' => 30.00, 'Navets' => 40.00, 'Carottes' => 65.50]);

		$this->saveLine($eDocument, 'Navets', ['amountIncludingVat' => '41.00']);

		$this->assertControl(['amountGap' => -1.0], $eDocument);
		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Comptage libre');

		$this->saveLine($eDocument, 'Navets', ['amountIncludingVat' => '40.00']);

		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Comptage libre');
		$this->assertOthers(100.00, 5.50, $eDocument, 'Comptage libre');

	}

	/**
	 * Sans total lu, les lignes disent seules l'écart, dans la base du document.
	 */
	public function testLinesTellTheGapWithoutATotal(): void {

		foreach([
			[Document::INCLUDING, 105.50],
			[Document::EXCLUDING, 100.00],
		] as [$taxes, $amount]) {

			$lines = ReadLib::shareVat([
				['amount' => $amount, 'rate' => NULL, 'vat' => NULL],
				['amount' => 30.00, 'rate' => NULL, 'vat' => NULL],
			], $taxes, [['rate' => 5.5, 'base' => 100.0, 'vat' => 5.5]]);

			$this->assertEquals([[5.5, 5.5], [NULL, 0.0]], array_map(fn(array $line) => [$line['rate'], $line['vat']], $lines), $taxes);

		}

	}

	/**
	 * Une ligne au taux imprimé, une consigne à 0 % imprimée ou deux taux vendus : la règle ne joue pas.
	 */
	public function testPrintedRatesAreKept(): void {

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Carottes', 105.50, NULL),
			$this->getArticle('Consigne', 30.00, 0.0),
		]);

		$this->assertEquals([5.5, 0.0], LineLib::getByDocument($eDocument)->getColumn('vatRate'));
		$this->assertControl(['vatGap' => 0.0, 'outOfBase' => NULL], $eDocument);

		// La consigne imprimée à 0 % est comptée au total : l'écart de l'autre article ne la comprend pas
		$eDocument = $this->readDocument(['total' => 155.50] + self::RECEIPT, [
			$this->getArticle('Carottes', 105.50, NULL),
			$this->getArticle('Consigne', 20.00, 0.0),
			$this->getArticle('Divers', 30.00, NULL),
		]);

		$this->assertEquals([5.5, 0.0], LineLib::getByDocument($eDocument)->slice(0, 2)->getColumn('vatRate'));
		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Divers');

		$eDocument = $this->readDocument(self::RECEIPT, [
			$this->getArticle('Carottes', 105.50, 5.5),
			$this->getArticle('Miel', 30.00, 5.5),
		]);

		$this->assertEquals([5.5, 5.5], LineLib::getByDocument($eDocument)->getColumn('vatRate'), 'le taux imprimé d\'une ligne reste');

		$eDocument = $this->readDocument(['total' => 165.50, 'tva' => 10.50, 'tva_par_taux' => [
			['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50],
			['taux' => 20, 'base' => 25.00, 'tva' => 5.00],
		]] + self::RECEIPT, [
			$this->getArticle('Carottes', 105.50, 5.5),
			$this->getArticle('Miel', 30.00, 20),
			$this->getArticle('Divers', 30.00, NULL),
		]);

		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Divers');
		$this->assertControl(['outOfBase' => NULL], $eDocument);

	}

	/**
	 * Un article non lu se complète encore au taux du ticket, à côté de l'article hors de la base.
	 */
	public function testRemainderIsStillCompleted(): void {

		$eDocument = $this->readReceipt(['Comptage libre' => 30.00, 'Navets' => 40.00, 'Carottes' => 55.50]);

		// 105,50 - 95,50 = 10,00 € TTC, dont 5,50 - 2,09 - 2,89 = 0,52 € de TVA
		$this->assertLine([5.5, 0.52, 10.00], $eDocument, new LineUi()->getLabelRemainder(NULL));
		$this->assertLine([NULL, 0.0, 30.00], $eDocument, 'Comptage libre');
		$this->assertOthers(100.00, 5.50, $eDocument, 'Comptage libre');
		$this->assertControl(['amountGap' => 0.0], $eDocument);

	}

	/**
	 * L'article hors de la base d'une facture, non lu puis ajouté avec sa TVA : les articles lus gardent la leur, et
	 * le total est atteint. 150,51 € hors taxes à 5,5 % et 55,20 € TTC, les montants d'une vraie facture.
	 */
	public function testAddedLineTakesNothingFromTheOthers(): void {

		$eDocument = $this->readDocument([
			'total' => 214.00,
			'tva' => 8.29,
			'tva_par_taux' => [['taux' => 5.5, 'base' => 150.51, 'tva' => 8.29]],
		] + self::INVOICE, [
			$this->getArticle('Carottes', 100.51, NULL),
			$this->getArticle('Navets', 50.00, NULL),
		], pdf: TRUE);

		$this->assertControl(['amountGap' => 55.20], $eDocument);

		$this->addLine($eDocument, 'Divers', '55.20', '3.04');

		$this->assertOthers(150.51, 8.29, $eDocument, 'Divers');
		$this->assertControl(['amountGap' => 0.0, 'vatGap' => 0.0, 'vat' => 11.33], $eDocument);

	}

	/**
	 * Une structure non assujettie reprend les lignes sans TVA : rien ne se signale.
	 */
	public function testNothingIsReportedWithoutVat(): void {

		$eDocument = $this->readBalance();

		$this->assertTrue($this->getControl($eDocument)['outOfBase'] !== NULL, 'témoin : signalé à une structure assujettie');

		$this->eStructure->conf()['hasVat'] = FALSE;

		$this->assertControl(['outOfBase' => NULL, 'rateUnknown' => []], $eDocument);

	}

	private function readInvoice(): Document {

		return $this->readDocument(self::INVOICE, [
			$this->getArticle('Carottes', 100.00, NULL),
			$this->getArticle('Divers', 31.00, NULL),
			$this->getArticle('Navets', 50.00, NULL),
		], pdf: TRUE);

	}

	/**
	 * @param float[] $amounts le montant TTC de chaque article, par libellé
	 */
	private function readReceipt(array $amounts, array $header = []): Document {

		return $this->readDocument($header + self::RECEIPT, array_map(
			fn(string $label) => $this->getArticle($label, $amounts[$label], NULL),
			array_keys($amounts)
		));

	}

	private function getControl(Document $eDocument): array {
		return DocumentLib::getControl($this->getDocument($eDocument), LineLib::getByDocument($eDocument), $this->eStructure);
	}

	private function assertControl(array $expected, Document $eDocument): array {

		$control = $this->getControl($eDocument);

		foreach($expected as $key => $value) {
			$this->assertEquals($value, $control[$key], 'le contrôle, '.$key);
		}

		return $control;

	}

	private function replayLine(string $name, string $method, Line $eLine, array $input = []): \Throwable {

		return $this->replayPage('external/line', $name, $method, \user\ConnectionLib::getOnline(), $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eLine['id'],
		]);

	}

	private function replayCreate(string $name, string $method, Document $eDocument, array $input): \Throwable {

		return $this->replayPage('external/line', $name, $method, \user\ConnectionLib::getOnline(), $input + [
			'structure' => (string)$this->eStructure['id'],
			'document' => (string)$eDocument['id'],
		]);

	}

	/** La TVA que « Modifier la ligne » montre. */
	private function readVat(Document $eDocument, string $label): ?float {

		$thrown = $this->replayLine('update', 'GET', $this->getLine($eDocument, $label));

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

		$eLine = $this->getElementReplayed();

		$this->assertEquals('panel-line-update', new LineUi()->update($eLine)->id, 'le formulaire se rend');

		return $eLine['vatAmount'];

	}

	/** La TVA saisie seule, le formulaire repostant le reste de la ligne. */
	private function saveVat(Document $eDocument, string $label, string $vat): void {
		$this->saveLine($eDocument, $label, ['vatAmount' => $vat]);
	}

	private function saveLine(Document $eDocument, string $label, array $changes): void {
		$this->saveElement($this->getLine($eDocument, $label), $changes);
	}

	private function saveElement(Line $eLine, array $changes): void {

		$thrown = $this->replayLine('doUpdate', 'POST', $eLine, $changes + [
			'label' => $eLine['label'],
			'number' => (string)$eLine['number'],
			'quantity' => (string)$eLine['quantity'],
			'unit' => '',
			'amountIncludingVat' => (string)$eLine['amountIncludingVat'],
			'vatAmount' => (string)$eLine['vatAmount'],
			'product' => '',
			'free' => '1',
		]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la ligne s\'enregistre : '.$this->describeThrown($thrown));

	}

	private function addLine(Document $eDocument, string $label, string $amount, string $vat): void {

		$eLine = LineLib::getCreateElement($this->getDocument($eDocument));

		$fw = new \FailWatch();

		$eLine->build(LineLib::getPropertiesCreate(), [
			'label' => $label,
			'quantity' => '1',
			'amountIncludingVat' => $amount,
			'vatAmount' => $vat,
			'free' => '1',
		], new \PropertyList('create'));

		$this->assertTrue($fw->ok(), (string)$fw);

		LineLib::create($eLine);

	}

	/** Le premier bloc de la page du document qui parle des articles comptés dans la TVA imprimée. */
	private function readBlock(Document $eDocument): string {

		foreach($this->readBlocks($eDocument) as $title => $text) {
			if(preg_match('/dans la TVA (du ticket|de la facture)/', $title.' '.$text) === 1) {
				return $title.' '.$text;
			}
		}

		return '';

	}

	/**
	 * @return string[] le texte de chaque bloc de la page du document, par titre : un paragraphe par ligne, les espaces
	 * insécables en espaces
	 */
	private function readBlocks(Document $eDocument): array {

		$blocks = [];

		foreach($this->replayDocument($eDocument)->querySelectorAll('.util-block') as $node) {

			$title = $node->querySelector('h4');
			$texts = array_map(fn(\Dom\Element $text) => $this->getTextPlain($text->textContent), iterator_to_array($node->querySelectorAll('p')));

			if($title !== NULL and $texts !== []) {
				$blocks[$this->getTextPlain($title->textContent)] = implode("\n", $texts);
			}

		}

		return $blocks;

	}

	private function assertBlock(string $title, string $text, Document $eDocument): void {

		$blocks = $this->readBlocks($eDocument);

		$this->assertTrue(array_key_exists($title, $blocks), '« '.$title.' » parmi « '.implode(' », « ', array_keys($blocks)).' »');
		$this->assertEquals($text, $blocks[$title] ?? NULL, $title);

	}

	/** Ce qui retient l'import, tel qu'il se lit sous les lignes, dans la barre du téléphone et dans la liste des ventes. */
	private function assertWaiting(string $expected, Document $eDocument): void {

		$html = $this->replayDocument($eDocument);

		$this->assertEquals($expected, $this->getTextPlain($html->querySelector('#external-document-end')?->textContent ?? ''), 'sous le bouton d\'import');
		$this->assertEquals($expected, $this->getTextPlain($html->querySelector('#external-document-bar > span')?->textContent ?? ''), 'dans la barre du téléphone');

		$list = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new DocumentUi()->getWaitingTable(DocumentLib::getWaiting($this->eStructure)), LIBXML_NOERROR);
		$this->assertEquals($expected, $this->getTextPlain($list->querySelector('#external-waiting-'.$eDocument['id'].' .external-waiting-todo')?->textContent ?? ''), 'dans la liste des ventes à importer');

	}

	/** Chaque article a son produit : seule la TVA peut encore retenir l'import. */
	private function associateAll(Document $eDocument): void {

		$labels = array_unique(LineLib::getByDocument($eDocument)->getColumn('label'));

		$this->associate($eDocument, array_combine($labels, array_map(fn(string $label) => $this->createProduct('Produit '.$label, NULL), $labels)));

	}

	private function getTextPlain(string $text): string {
		return trim(preg_replace('/\s+/u', ' ', $text));
	}

	private function readPage(Document $eDocument): string {
		return $this->getTextPlain($this->replayDocument($eDocument)->body->textContent);
	}

	private function replayDocument(Document $eDocument): \Dom\HTMLDocument {

		$thrown = $this->replayPage('external/document', '/@/vente-externe/{id}', 'GET', \user\ConnectionLib::getOnline(), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eDocument['id'],
		]);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));

		$html = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$this->renderReplayed($thrown, 'external/document', '/@/vente-externe/{id}'), LIBXML_NOERROR);

		$this->assertFalse(str_contains($html->body->textContent, 'base de TVA'), 'la page ne parle pas de base de TVA');

		return $html;

	}

	private function assertGap(array $expected, Document $eDocument): void {
		$this->assertEquals($expected, array_intersect_key($this->getControl($eDocument)['outOfBase'] ?? [], $expected), 'l\'écart à la base');
	}

	/**
	 * Un document à 5,5 % dont les lignes totalisent ce qu'il imprime : un article de `$gap`, des articles à 1,00 € et un
	 * dernier qui prend le reste.
	 */
	private function readVentilation(string $taxes, float $total, float $vatTotal, float $base, float $vat, float $gap, int $count): Document {

		$amount = ($taxes === 'ht') ? round($total - $vatTotal, 2) : $total;

		$articles = [$this->getArticle('Divers', $gap, NULL)];

		for($i = 2; $i < $count; $i++) {
			$articles[] = $this->getArticle('Article '.$i, 1.00, NULL);
		}

		$articles[] = $this->getArticle('Carottes', round($amount - $gap - ($count - 2), 2), NULL);

		return $this->readDocument([
			'base' => $taxes,
			'total' => $total,
			'tva' => $vatTotal,
			'tva_par_taux' => [['taux' => 5.5, 'base' => $base, 'tva' => $vat]],
		] + (($taxes === 'ht') ? self::INVOICE : self::RECEIPT), $articles, pdf: ($taxes === 'ht'));

	}

	private function getPermutations(array $values): array {

		if(count($values) < 2) {
			return [$values];
		}

		$permutations = [];

		foreach($values as $key => $value) {
			foreach($this->getPermutations(array_values(array_diff_key($values, [$key => TRUE]))) as $permutation) {
				$permutations[] = [$value, ...$permutation];
			}
		}

		return $permutations;

	}

	private function readBalance(): Document {

		$articles = [$this->getArticle('Comptage libre', 31.00, NULL)];

		foreach(self::AMOUNTS as $position => $amount) {
			$articles[] = $this->getArticle('Article '.($position + 1), $amount, NULL);
		}

		return $this->readDocument(self::BALANCE, $articles);

	}

	private function getLine(Document $eDocument, string $label): Line {

		$cLine = LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === $label);

		$this->assertEquals(1, $cLine->count(), 'une seule ligne « '.$label.' »');

		return $cLine->first();

	}

	/**
	 * @param array $expected le taux, la TVA et le montant TTC de la ligne en base
	 */
	private function assertLine(array $expected, Document $eDocument, string $label): void {

		$eLine = $this->getLine($eDocument, $label);

		$this->assertEquals($expected, [$eLine['vatRate'], $eLine['vatAmount'], $eLine['amountIncludingVat']], 'le taux, la TVA et le TTC de « '.$label.' »');

	}

	/**
	 * La base et la TVA des lignes à 5,5 %, toutes celles du document sauf `$label`.
	 */
	private function assertOthers(float $base, float $vat, Document $eDocument, string $label): void {

		$cLine = LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] !== $label);

		$this->assertEquals(array_fill(0, $cLine->count(), 5.5), $cLine->getColumn('vatRate'), 'le taux des autres lignes');
		$this->assertEquals($vat, round($cLine->sum('vatAmount'), 2), 'la TVA des autres lignes');
		$this->assertEquals($base, round($cLine->sum('amountIncludingVat') - $cLine->sum('vatAmount'), 2), 'la base des autres lignes');

	}

}
?>
