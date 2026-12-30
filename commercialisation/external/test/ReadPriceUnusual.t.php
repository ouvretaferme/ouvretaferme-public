<?php
namespace external;

/**
 * Un ticket de balance photographié dont la lecture décale la quantité et le montant d'un article sous le
 * numéro et le libellé de son voisin, total juste, se relit entier une fois (`ReadLib::treatByTask()`,
 * `ReaderLib::readWhole()`), et la lecture qui porte le moins de prix inhabituels reste
 * (`LineLib::countPricesUnusual()`). Une ligne encore loin du prix habituel de son article porte un doute
 * qui dit les deux prix, et que la quantité et le montant corrigés font tomber. Les rapports importés sont
 * ceux d'une balance dont le numéro n'est pas lu, comme sur les tickets qui ont fait le cas.
 *
 * Lancement : dev/test package=external file=ReadPriceUnusual
 */
class ReadPriceUnusualTest extends ImportFixtureTest {

	/** Haricot Vert, 5,605 kg pour 54,93 €, soit 9,80 € le kg */
	const HARICOT = 19;

	/** Navet Vrac, 11,515 kg pour 40,32 €, soit 3,50 € le kg */
	const NAVET = 20;

	/** Salade Piece, 67 pièces pour 86,97 €, soit 1,30 € la pièce */
	const SALADE = 27;

	/** Tomate Ancienne, 44,775 kg pour 170,16 €, soit 3,80 € le kg */
	const TOMATE = 28;

	/** Les appels du décor : `first` la lecture, `whole` la relecture entière. */
	private array $calls = [];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		$this->calls = ['first' => 0, 'whole' => 0];

		// Trois rapports importés, sans numéro de balance lu, donnent le prix habituel de chaque article
		for($index = 0; $index < 3; $index++) {

			$eDocument = $this->createDocument(header: $this->getHeader('2026092'.$index));

			// Le statut s'écrit en direct : l'import passe par la vente entière (client, date, produits), dont
			// ce test n'éprouve rien, et seul le statut fait d'un rapport un repère de prix
			$eDocument['status'] = Document::IMPORTED;
			Document::model()->select(['status'])->update($eDocument);

		}

	}

	public function testShiftedThenRead(): void {

		$eDocument = $this->deposit($this->getShifted(), $this->getArticlesRead());

		$this->assertEquals(['first' => 1, 'whole' => 1], $this->calls, 'deux lignes loin de leur prix habituel relisent le ticket entier');
		$this->assertEquals(Document::READ, $eDocument['status']);
		$this->assertEquals([], $this->getFiguresPrice($eDocument), 'la relecture juste est gardée');
		$this->assertEquals(40.32, $this->getLine($eDocument, 'Navet Vrac')['amountIncludingVat']);

	}

	public function testShiftedTwice(): void {

		$eDocument = $this->deposit($this->getShifted(), $this->getShifted(), reportWhole: '20261004002');

		$this->assertEquals(['first' => 1, 'whole' => 1], $this->calls, 'une seule relecture');
		$this->assertEquals('20261004001', $eDocument['report'], 'à égalité, la première lecture reste');

		$this->assertEquals([
			'Haricot Vert' => ['doubt' => 'price', 'price' => 3.5, 'usual' => 9.8, 'by' => 'number'],
			'Navet Vrac' => ['doubt' => 'price', 'price' => 9.8, 'usual' => 3.5, 'by' => 'number'],
		], $this->getFiguresPrice($eDocument), 'chaque ligne décalée dit le prix lu et le prix habituel');

		// Chaque ligne réglée en « sans produit », comme l'utilisateur le ferait sur l'écran de vérification
		foreach(LineLib::getByDocument($eDocument) as $eLine) {
			$eLine['free'] = TRUE;
			LineLib::update($eLine, ['free']);
		}

		$this->assertTrue(DocumentLib::getControl($eDocument, LineLib::getByDocument($eDocument), $this->eStructure)['ready'], 'le total reste juste et le doute ne retient pas l\'import');

	}

	public function testShiftedThenAsBad(): void {

		$articles = $this->getShifted();
		$articles[self::HARICOT][2] = 0.5;

		$eDocument = $this->deposit($this->getShifted(), $articles);

		$this->assertEquals(['first' => 1, 'whole' => 1], $this->calls);
		$this->assertEquals(2, count($this->getFiguresPrice($eDocument)));
		$this->assertEquals(11.515, $this->getLine($eDocument, 'Haricot Vert')['quantity'], 'une relecture aussi décalée, deux prix inhabituels chacune, laisse la première');

	}

	public function testShiftedThenWorse(): void {

		// Le haricot et le navet décalés, puis aussi la salade et la tomate ancienne
		$articles = $this->getShifted();

		foreach([2, 3, 4, 5] as $column) {
			[$articles[self::SALADE][$column], $articles[self::TOMATE][$column]] = [self::ARTICLES[self::TOMATE][$column], self::ARTICLES[self::SALADE][$column]];
		}

		$eDocument = $this->deposit($this->getShifted(), $articles);

		$this->assertEquals(['first' => 1, 'whole' => 1], $this->calls);
		$this->assertEquals(['Haricot Vert', 'Navet Vrac'], array_keys($this->getFiguresPrice($eDocument)), 'la relecture qui porte quatre prix inhabituels ne remplace pas la première, qui en porte deux');
		$this->assertEquals(67.0, $this->getLine($eDocument, 'Salade Piece')['quantity']);

	}

	public function testAbandonedNotReread(): void {

		$eDocument = new Document(['customer' => $this->getCustomer()]);

		DocumentLib::create($eDocument, new \Collection([FileLib::build(base64_decode(self::PNG), 0)]));

		$reading = $this->getReading($this->getShifted(), '20261004001');

		// Le document abandonné pendant la première lecture : écrit en direct, `DocumentLib` n'offrant
		// l'abandon qu'au geste de l'écran, dont le test n'éprouve pas les droits
		$this->setReader(function() use($eDocument, $reading): array {
			$this->calls['first']++;
			Document::model()->update($eDocument, ['status' => Document::ABANDONED]);
			return $reading;
		}, function(): ?array {
			$this->calls['whole']++;
			return NULL;
		});

		ReadLib::treatByTask(new \queue\Task([
			'reference' => $this->eStructure['id'],
			'element' => $eDocument['id'],
			'tries' => 0,
		]), fn() => NULL);

		$this->assertEquals(['first' => 1, 'whole' => 0], $this->calls, 'un document abandonné pendant la lecture ne se relit pas');
		$this->assertEquals(Document::ABANDONED, $this->getDocument($eDocument)['status']);
		$this->assertTrue(LineLib::getByDocument($eDocument)->empty(), 'ni la lecture ne s\'écrit');

	}

	public function testShiftedThenUnreadable(): void {

		$eDocument = $this->deposit($this->getShifted(), NULL);

		$this->assertEquals(['first' => 1, 'whole' => 1], $this->calls);
		$this->assertEquals(Document::READ, $eDocument['status'], 'une relecture illisible laisse la première lecture');
		$this->assertEquals(2, count($this->getFiguresPrice($eDocument)));

	}

	public function testReadAtOnce(): void {

		$eDocument = $this->deposit($this->getArticlesRead(), $this->getShifted());

		$this->assertEquals(['first' => 1, 'whole' => 0], $this->calls, 'un ticket aux prix habituels ne se relit pas');
		$this->assertEquals([], $this->getFiguresPrice($eDocument));

	}

	public function testPdfNotReread(): void {

		$eDocument = $this->deposit($this->getShifted(), $this->getArticlesRead(), pdf: TRUE);

		$this->assertEquals(['first' => 1, 'whole' => 0], $this->calls, 'un PDF ne se relit pas');
		$this->assertEquals(2, count($this->getFiguresPrice($eDocument)), 'le doute vaut aussi pour un PDF');

	}

	public function testCorrectionDropsTheDoubt(): void {

		$eDocument = $this->deposit($this->getShifted(), NULL);

		$eLine = $this->getLine($eDocument, 'Navet Vrac');
		$eLine['quantity'] = 11.515;
		$eLine['amountIncludingVat'] = 40.32;

		LineLib::update($eLine, ['quantity', 'amountIncludingVat']);

		$this->assertEquals(['Haricot Vert'], array_keys($this->getFiguresPrice($eDocument)), 'la quantité et le montant corrigés font tomber le doute de leur ligne');

	}

	private function getHeader(string $report): array {
		return ['balance' => NULL, 'rapport' => $report] + self::HEADER;
	}

	/** Les articles d'exemple, chacun à sa place. */
	private function getArticlesRead(): array {
		return self::ARTICLES;
	}

	/**
	 * Les articles d'exemple, la quantité, l'unité, le montant et la TVA du haricot et du navet échangés
	 * sous leurs numéros et leurs libellés : le total ne change pas.
	 */
	private function getShifted(): array {

		$articles = self::ARTICLES;

		foreach([2, 3, 4, 5] as $column) {
			[$articles[self::HARICOT][$column], $articles[self::NAVET][$column]] = [self::ARTICLES[self::NAVET][$column], self::ARTICLES[self::HARICOT][$column]];
		}

		return $articles;

	}

	/**
	 * Dépose un ticket de trois photos, ou un PDF sans Factur-X, et le fait lire : la lecture rend les
	 * articles de `$first`, la relecture entière ceux de `$whole`, ou rien, sous le numéro de rapport
	 * `$reportWhole`, qui distingue les deux lectures d'un même ticket.
	 */
	private function deposit(array $first, ?array $whole, bool $pdf = FALSE, string $reportWhole = '20261004001'): Document {

		$cFile = new \Collection();

		for($position = 0; $position < ($pdf ? 1 : 3); $position++) {
			$cFile[] = FileLib::build($pdf ? self::PDF : base64_decode(self::PNG), $position);
		}

		$eDocument = new Document(['customer' => $this->getCustomer()]);

		DocumentLib::create($eDocument, $cFile);

		$readingFirst = $this->getReading($first, '20261004001');
		$readingWhole = ($whole === NULL) ? NULL : $this->getReading($whole, $reportWhole);

		$this->setReader(function() use($readingFirst): array {
			$this->calls['first']++;
			return $readingFirst;
		}, function() use($readingWhole): ?array {
			$this->calls['whole']++;
			return $readingWhole;
		});

		ReadLib::treatByTask(new \queue\Task([
			'reference' => $this->eStructure['id'],
			'element' => $eDocument['id'],
			'tries' => 0,
		]), fn() => NULL);

		return $this->getDocument($eDocument);

	}

	/**
	 * Le relevé que rend la lecture simulée, chaque article rendu une fois par photo où il se lit, comme
	 * `createDocument()`.
	 */
	private function getReading(array $articles, string $report): array {

		$reading = $this->getHeader($report) + ['articles' => []];

		foreach($articles as [$number, $label, $quantity, $unit, $amount, $vat, $onPhotos]) {
			foreach($onPhotos as $photo) {
				$reading['articles'][] = [
					'numero' => $number,
					'libelle' => $label,
					'quantite' => $quantity,
					'unite' => $unit,
					'pieces' => NULL,
					'passages' => NULL,
					'montant' => $amount,
					'montant_ht' => NULL,
					'tva' => $vat,
					'taux' => NULL,
					'conditionnement' => NULL,
					'contenu' => NULL,
					'photo' => $photo,
				];
			}
		}

		return $reading;

	}

	/**
	 * Le doute de prix de chaque ligne du document, par libellé, tel que la fiche le calcule.
	 *
	 * @return array<string, array>
	 */
	private function getFiguresPrice(Document $eDocument): array {

		$cLine = LineLib::getByDocument($eDocument);
		$control = DocumentLib::getControl($eDocument, $cLine, $this->eStructure);

		LineLib::fillStates($cLine, $control, $control['suggestions'], LineLib::getPricesUsualByDocument($eDocument, $cLine));

		$figures = [];

		foreach($cLine as $eLine) {
			if(($eLine['figures']['quantity']['doubt'] ?? NULL) === 'price') {
				$figures[$eLine['label']] = $eLine['figures']['quantity'];
			}
		}

		return $figures;

	}

	private function getLine(Document $eDocument, string $label): Line {
		return LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === $label)->first();
	}

}
