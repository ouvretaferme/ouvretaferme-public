<?php
namespace external;

/**
 * La base de prix d'un document, hors taxes ou TTC, décidée sur ses totaux imprimés quand ils la
 * tranchent : une facture dont la colonne « Total TTC » est lue comme hors taxes ne majore pas ses lignes
 * de la TVA, et l'inverse. La base lue est gardée quand les totaux ne disent rien.
 *
 * Le même arbitrage sur un document d'un format inconnu est dans `ReadOther.t.php`.
 *
 * Lancement : dev/test package=external file=ReadBase
 */
class ReadBaseTest extends ImportFixtureTest {

	/** 105,50 € TTC, dont 5,50 € de TVA à 5,5 %. */
	const TOTALS = [
		'base' => 'ht',
		'total' => 105.50,
		'tva' => 5.50,
		'tva_par_taux' => [
			['taux' => 5.5, 'base' => 100.00, 'tva' => 5.50],
		],
	];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	/**
	 * La colonne du taux (« 5,50 ») est recopiée en montant de TVA sur chaque ligne : la TVA des lignes
	 * vient de la ventilation, 5,50 € au prorata de leur montant.
	 */
	public function testIncludingVatLinesReadAsExcluding(): void {

		$eDocument = $this->readInvoice(self::TOTALS, $this->getArticlesIncluding());

		$this->assertEquals(Document::READ, $eDocument['status']);
		$this->assertEquals(Document::INCLUDING, $eDocument['taxes']);
		$this->assertEquals([105.50, 5.50], [$eDocument['amountIncludingVat'], $eDocument['vat']]);

		$this->assertLines($this->getLinesIncluding(), $eDocument);

	}

	/** L'écart que la lecture reçoit pour décider d'une seconde lecture se mesure sur les mêmes lignes. */
	public function testGapGivenToTheReader(): void {

		$eDocument = new Document(['customer' => $this->getCustomer()]);
		DocumentLib::create($eDocument, new \Collection([FileLib::build(self::PDF, 0)]));

		$gaps = [];

		$this->read($eDocument, function(\structure\Structure $eStructure, \Collection $cFile, string $deposited, bool $single, \Closure $catalog, \Closure $gap) use(&$gaps): array {

			$reading = self::TOTALS + ['type' => 'facture', 'articles' => $this->getArticlesIncluding()] + self::HEADER;
			$gaps[] = $gap($reading);

			return $reading;

		});

		$this->assertEquals([0.0], $gaps);

	}

	public function testExcludingVatLinesReadAsIncluding(): void {

		$eDocument = $this->readInvoice([
			'base' => 'ttc',
			'total' => 43.65,
			'tva' => 3.65,
			'tva_par_taux' => [
				['taux' => 5.5, 'base' => 30.00, 'tva' => 1.65],
				['taux' => 20, 'base' => 10.00, 'tva' => 2.00],
			],
		], [
			$this->getArticle('Carottes', 12.00, 5.5, 5.5),
			$this->getArticle('Poireaux', 18.00, 5.5, 5.5),
			$this->getArticle('Confiture', 10.00, 20.0, 20.0),
		]);

		$this->assertEquals(Document::EXCLUDING, $eDocument['taxes']);

		$this->assertLines([
			'Carottes' => [12.66, 0.66, 5.5, TRUE],
			'Poireaux' => [18.99, 0.99, 5.5, TRUE],
			'Confiture' => [12.00, 2.00, 20.0, TRUE],
		], $eDocument);

	}

	/**
	 * Sans ventilation, le hors taxes est le total moins la TVA, et la TVA imprimée de chaque ligne est
	 * gardée : rien d'autre ne la donne.
	 */
	public function testWithoutBreakdown(): void {

		$eDocument = $this->readInvoice(['tva_par_taux' => [], 'total' => 31.65, 'tva' => 1.65] + self::TOTALS, [
			$this->getArticle('Carottes', 10.55, 5.5, 0.55),
			$this->getArticle('Poireaux', 21.10, 5.5, 1.10),
		]);

		$this->assertEquals(Document::INCLUDING, $eDocument['taxes']);

		$this->assertLines([
			'Carottes' => [10.55, 0.55, 5.5, FALSE],
			'Poireaux' => [21.10, 1.10, 5.5, FALSE],
		], $eDocument);

	}

	/** Une base non lue dans la ventilation : le hors taxes est le total moins la TVA. */
	public function testBreakdownWithoutBase(): void {

		$eDocument = $this->readInvoice(['tva_par_taux' => [
			['taux' => 5.5, 'base' => NULL, 'tva' => 5.50],
		]] + self::TOTALS, $this->getArticlesIncluding());

		$this->assertEquals(Document::INCLUDING, $eDocument['taxes']);
		$this->assertLines($this->getLinesIncluding(), $eDocument);

	}

	/** Une TVA totale que la facture n'imprime pas : le hors taxes est la somme des bases de la ventilation. */
	public function testVatOnlyInTheBreakdown(): void {

		$eDocument = $this->readInvoice(['tva' => NULL] + self::TOTALS, $this->getArticlesIncluding());

		$this->assertEquals(Document::INCLUDING, $eDocument['taxes']);
		$this->assertEquals(5.50, $eDocument['vat']);
		$this->assertLines($this->getLinesIncluding(), $eDocument);

	}

	/** Une TVA mal lue (8,50 pour 5,50) est réparée comme sur un document lu TTC d'emblée. */
	public function testBreakdownRepairedOnceIncluding(): void {

		$eDocument = $this->readInvoice(['tva' => 8.50, 'tva_par_taux' => [
			['taux' => 5.5, 'base' => 100.00, 'tva' => 8.50],
		]] + self::TOTALS, $this->getArticlesIncluding());

		$this->assertEquals(Document::INCLUDING, $eDocument['taxes']);
		$this->assertEquals(5.50, $eDocument['vat']);
		$this->assertEquals(5.50, $eDocument['vatRates'][0]['vat']);
		$this->assertLines($this->getLinesIncluding(), $eDocument);

	}

	/** Un centime d'écart par ligne est un arrondi, pas un de plus. */
	public function testTolerance(): void {

		foreach([
			'trois centimes pour trois lignes' => [105.53, Document::INCLUDING],
			'trois centimes de moins' => [105.47, Document::INCLUDING],
			'quatre centimes pour trois lignes' => [105.54, Document::EXCLUDING],
		] as $message => [$amount, $expected]) {

			$eDocument = $this->readInvoice(self::TOTALS, [
				$this->getArticle('Carottes', 40.00, 5.5),
				$this->getArticle('Poireaux', 25.00, 5.5),
				$this->getArticle('Navets', round($amount - 65.00, 2), 5.5),
			]);

			$this->assertEquals($expected, $eDocument['taxes'], $message);

		}

	}

	/** Les totaux ne tranchent pas : la base lue est gardée. */
	public function testKeepsTheBaseRead(): void {

		$articles = $this->getArticlesIncluding();
		$articlesExempt = [$this->getArticle('Carottes', 20.00, 0.0), $this->getArticle('Poireaux', 30.00, 0.0)];
		$totalsExempt = ['total' => 50.00, 'tva' => 0.00, 'tva_par_taux' => [['taux' => 0, 'base' => 50.00, 'tva' => 0.00]]];

		foreach([
			'le TTC et le hors taxes se confondent, lu hors taxes' => [['base' => 'ht'] + $totalsExempt, $articlesExempt, Document::EXCLUDING],
			'le TTC et le hors taxes se confondent, lu TTC' => [['base' => 'ttc'] + $totalsExempt, $articlesExempt, Document::INCLUDING],
			'une ligne manque, lu hors taxes' => [self::TOTALS, array_slice($articles, 1), Document::EXCLUDING],
			'une ligne manque, lu TTC' => [['base' => 'ttc'] + self::TOTALS, array_slice($articles, 1), Document::INCLUDING],
			'total inconnu' => [['base' => 'ttc', 'total' => NULL] + self::TOTALS, [$this->getArticle('Carottes', 100.00, 5.5)], Document::INCLUDING],
			'hors taxes inconnu' => [['tva' => NULL, 'tva_par_taux' => []] + self::TOTALS, $articles, Document::EXCLUDING],
			'une base de la ventilation et la TVA inconnues' => [['tva' => NULL, 'tva_par_taux' => [
				['taux' => 5.5, 'base' => 60.00, 'tva' => 3.30],
				['taux' => 20, 'base' => NULL, 'tva' => 2.20],
			]] + self::TOTALS, $articles, Document::EXCLUDING],
			'un montant de ligne inconnu' => [self::TOTALS, array_merge($articles, [['montant' => NULL] + $this->getArticle('Persil offert', 0.00, 5.5)]), Document::EXCLUDING],
		] as $message => [$header, $articlesRead, $expected]) {
			$this->assertEquals($expected, $this->readInvoice($header, $articlesRead)['taxes'], $message);
		}

	}

	/** Une ligne lue sur deux photos compte deux fois dans la lecture : la facture hors taxes le reste. */
	public function testOverlappingPhotosKeepTheBaseRead(): void {

		$eDocument = $this->readInvoice(['total' => 63.30, 'tva' => 3.30, 'tva_par_taux' => [
			['taux' => 5.5, 'base' => 60.00, 'tva' => 3.30],
		]] + self::TOTALS, [
			$this->getArticle('Carottes', 10.00, 5.5, photo: 1),
			$this->getArticle('Poireaux', 20.00, 5.5, photo: 1),
			$this->getArticle('Poireaux', 20.00, 5.5, photo: 2),
			$this->getArticle('Navets', 30.00, 5.5, photo: 2),
		]);

		$this->assertEquals(Document::EXCLUDING, $eDocument['taxes']);

		$this->assertLines([
			'Carottes' => [10.55, 0.55, 5.5, TRUE],
			'Poireaux' => [21.10, 1.10, 5.5, TRUE],
			'Navets' => [31.65, 1.65, 5.5, TRUE],
		], $eDocument);

	}

	/** Le montant d'un relevé de ventes, qui fait le prix de la vente, suit la même décision. */
	public function testOrder(): void {

		$eDocument = $this->readDocument(self::TOTALS + [
			'type' => 'commande',
			'releve_ventes' => TRUE,
			'date_livraison' => '2026-10-03',
		], $this->getArticlesIncluding(), pdf: TRUE);

		$this->assertEquals(Document::READ, $eDocument['status']);
		$this->assertEquals(Document::ORDER, $eDocument['type']);

		$this->assertLines($this->getLinesIncluding(), $eDocument);

	}

	private function readInvoice(array $header, array $articles): Document {
		return $this->readDocument($header + ['type' => 'facture'], $articles, pdf: TRUE);
	}

	/** Cinq lignes imprimées TTC, 105,50 €, le taux recopié dans la TVA. */
	private function getArticlesIncluding(): array {

		return [
			$this->getArticle('Carottes', 40.00, 5.5, 5.5),
			$this->getArticle('Poireaux', 25.00, 5.5, 5.5),
			$this->getArticle('Navets', 12.50, 5.5, 5.5),
			$this->getArticle('Persil', 8.50, 5.5, 5.5),
			$this->getArticle('Courges', 19.50, 5.5, 5.5),
		];

	}

	/** Les mêmes lignes en base : le montant imprimé, et 5,50 € de TVA répartis. */
	private function getLinesIncluding(): array {

		return [
			'Carottes' => [40.00, 2.09, 5.5, TRUE],
			'Poireaux' => [25.00, 1.30, 5.5, TRUE],
			'Navets' => [12.50, 0.65, 5.5, TRUE],
			'Persil' => [8.50, 0.44, 5.5, TRUE],
			'Courges' => [19.50, 1.02, 5.5, TRUE],
		];

	}

	/**
	 * @param array[] $expected par libellé, le TTC, la TVA, le taux de la ligne en base, et si sa TVA est déduite
	 */
	private function assertLines(array $expected, Document $eDocument): void {

		$lines = [];

		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			$lines[$eLine['label']] = [$eLine['amountIncludingVat'], $eLine['vatAmount'], $eLine['vatRate'], $eLine['vatDeduced']];
		}

		$this->assertEquals($expected, $lines, 'le TTC, la TVA et le taux de chaque ligne');

	}

}
?>
