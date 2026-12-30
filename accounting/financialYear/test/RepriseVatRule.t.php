<?php
namespace financialYear;

/**
 * `importFec step=vatRules` pose la règle de TVA des écritures qu'un FEC a déposées sans elle, dans un exercice ouvert
 * jamais déclaré : les ventes et les achats de ces écritures reviennent dans la déclaration.
 *
 * Le décor reprend une écriture réelle : une vente au 7011 à 5,5 % et les frais de l'intermédiaire à 20 % dans la même
 * écriture, dont la TVA avait été donnée à la vente.
 *
 * Lancement : dev/test package=financialYear file=RepriseVatRule
 */
class RepriseVatRuleTest extends \account\AccountingTest {

	private FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		$this->eFinancialYear = $this->financialYearByYear('2026');

		\vat\Declaration::model()
			->whereFinancialYear($this->eFinancialYear)
			->delete();

		\journal\Operation::model()
			->whereFinancialYear($this->eFinancialYear)
			->delete();

		// Sans build() : l'exercice du décor doit être ouvert et déclarer sa TVA, quel que soit ce qu'un autre test y a laissé
		FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['status' => FinancialYear::OPEN, 'closeDate' => NULL, 'vatSystem' => FinancialYear::SIMPLIFIE_AGRICOLE, 'vatFrequency' => FinancialYear::ANNUALLY]);

		$this->eFinancialYear->merge(['status' => FinancialYear::OPEN, 'vatSystem' => FinancialYear::SIMPLIFIE_AGRICOLE, 'vatFrequency' => FinancialYear::ANNUALLY]);

	}

	/**
	 * @param array<array{0: string, 1: string, 2: float}> $lines compte, sens, montant
	 * @return array les id, dans l'ordre
	 */
	private function createEntry(array $lines, string $date = '2026-02-04', ?string $vatRule = NULL, bool $isOpening = FALSE): array {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT);
		$ids = [];

		foreach($lines as [$account, $type, $amount]) {

			$eOperation = new \journal\Operation([
				'hash' => $hash,
				'financialYear' => $this->eFinancialYear,
				'date' => $date,
				'occurredAt' => $date,
				'description' => 'Ligne du décor',
				'type' => $type,
				'accountNumber' => $account,
				'accountLabel' => \account\AccountLabelLib::pad($account),
				'amount' => $amount,
				'vatRule' => $vatRule,
				'isOpening' => $isOpening,
			]);

			\journal\Operation::model()->insert($eOperation);
			$ids[] = $eOperation['id'];

		}

		return $ids;

	}

	/** L'écriture réelle : la TVA des frais et celle de la vente sont toutes deux rattachées à la vente. */
	private function createSaleWithFees(): array {

		$ids = $this->createEntry([
			['44566', \journal\Operation::DEBIT, 113.01],
			['44571', \journal\Operation::CREDIT, 103.59],
			['512', \journal\Operation::DEBIT, 1309.06],
			['607', \journal\Operation::DEBIT, 565.06],
			['7011', \journal\Operation::CREDIT, 1883.54],
		]);

		\journal\Operation::model()
			->whereId('IN', [$ids[0], $ids[1]])
			->update(['operation' => new \journal\Operation(['id' => $ids[4]])]);

		return $ids;

	}

	private function play(bool $write = TRUE): array {

		$lines = [];

		try {
			RepriseLib::vatRules($this->eStructure, ['year' => '2026'], $write, function(string $line) use(&$lines) {
				$lines[] = $line;
			});
		} catch(\Exception $e) {
			$lines[] = 'REFUS '.$e->getMessage();
		}

		return $lines;

	}

	private function read(array $ids): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'vatRule', 'vatRate', 'vatAccountNumber', 'operation', 'amount', 'number', 'validatedAt'])
			->whereId('IN', $ids)
			->getCollection(index: 'id');

		$this->assertEquals(count($ids), $cOperation->count(), 'les lignes du décor sont relues');

		return array_map(fn(int $id) => $cOperation[$id], $ids);

	}

	private function readLog(): array {

		return \securing\Log::model()
			->select('data')
			->whereEvent(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_VAT_RULE)
			->sort(['id' => SORT_DESC])
			->get()['data'];

	}

	private function getTurnover(): float {
		return (float)($this->getDeclaration()['0105-base'] ?? 0);
	}

	/** Les cases chiffrées et non nulles de la déclaration annuelle. */
	private function getDeclaration(): array {

		$search = \vat\VatLib::getSearchForPeriod('2026-01-01', '2026-12-31');
		$data = (array)\vat\VatLib::getVatDataDeclaration($this->eStructure, $this->eFinancialYear, $search, precision: 2);

		return array_filter($data, fn($value) => is_numeric($value) and (float)$value !== 0.0);

	}

	public function testTheSaleComesBackIntoTheDeclaration(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$this->createSaleWithFees();

		$this->assertEquals(0.0, $this->getTurnover(), 'sans règle, la vente est absente de la déclaration');

		$this->play();

		$this->assertEquals(1883.54, $this->getTurnover());

	}

	public function testEachVatLineFindsItsOwnCounterpart(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createSaleWithFees();

		$this->play();

		[$eOperationVatFees, $eOperationVatSale, $eOperationBank, $eOperationFees, $eOperationSale] = $this->read($ids);

		$this->assertEquals($ids[3], $eOperationVatFees['operation']['id'], 'la TVA des frais quitte la vente');
		$this->assertEquals($ids[4], $eOperationVatSale['operation']['id']);
		$this->assertEquals(\journal\Operation::VAT_STD_DEDUCTIBLE, $eOperationFees['vatRule']);
		$this->assertEquals(20.0, (float)$eOperationFees['vatRate']);
		$this->assertEquals(\journal\Operation::VAT_STD_COLLECTED, $eOperationSale['vatRule']);
		$this->assertEquals(5.5, (float)$eOperationSale['vatRate']);
		$this->assertEquals(['44566', '44571'], [$eOperationFees['vatAccountNumber'], $eOperationSale['vatAccountNumber']]);
		$this->assertEquals(NULL, $eOperationBank['vatRule'], 'la banque n\'a pas de règle à l\'import non plus');
		$this->assertEquals([113.01, 103.59, 1309.06, 565.06, 1883.54], array_map(fn($e) => (float)$e['amount'], [$eOperationVatFees, $eOperationVatSale, $eOperationBank, $eOperationFees, $eOperationSale]), 'aucun montant ne change');

	}

	public function testTheFecStaysTheSame(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$this->createSaleWithFees();

		$read = fn() => FecLib::formatFecData(FecLib::generate(FinancialYearLib::getById($this->eFinancialYear['id'])));

		$fec = $read();

		$this->assertTrue(str_contains($fec, '1883,54'), 'le FEC porte la vente');

		$this->play();

		$this->assertEquals($fec, $read());

	}

	public function testTheLogKeepsEachChangedLink(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createSaleWithFees();

		$this->play();

		$data = $this->readLog();

		$this->assertEquals([1, 5, 1], [$data['nPiece'], $data['nOperation'], count($data['links'])]);
		// Le JSON de la base ne garde pas l'ordre des clés : chaque champ se compare seul
		$this->assertEquals([$ids[0], $ids[4], $ids[3]], [$data['links'][0]['id'], $data['links'][0]['before'], $data['links'][0]['after']]);

	}

	/** Les achats n'entrent pas sans les ventes : une vente dont la taxe attend arrête l'exercice entier, et l'étape la nomme. */
	public function testASaleWithPendingVatHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		foreach(['44575', '44587', '44588', '4458'] as $account) {

			$ids = [
				...$this->createEntry([['411', \journal\Operation::DEBIT, 740.85], ['7011', \journal\Operation::CREDIT, 673.5], [$account, \journal\Operation::CREDIT, 67.35]]),
				...$this->createEntry([['607', \journal\Operation::DEBIT, 100.0], ['44566', \journal\Operation::DEBIT, 20.0], ['512', \journal\Operation::CREDIT, 120.0]]),
			];

			$lines = $this->play();

			$this->assertTrue(array_any($lines, fn(string $line) => str_contains($line, \account\AccountLabelLib::pad($account).' credit 67.35')), $account.' est nommé');
			$this->assertTrue(str_contains(array_last($lines), 'compte d\'attente, absente du plan ou autoliquidée : 1.'), $account.' : '.array_last($lines));
			$this->assertEquals(array_fill(0, 6, NULL), array_map(fn($e) => $e['vatRule'], $this->read($ids)), $account);

			\journal\Operation::model()->whereId('IN', $ids)->delete();

		}

	}

	/** L'encaissement d'une vente d'avant rend sa taxe exigible : elle est nommée, et l'exercice attend. */
	public function testThePaymentOfAnEarlierSaleHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$idsKnown = $this->createSaleWithFees();

		foreach(['44575', '44587', '44588', '4458'] as $account) {

			$ids = $this->createEntry([
				['512', \journal\Operation::DEBIT, 1100.0], ['411', \journal\Operation::CREDIT, 1100.0],
				[$account, \journal\Operation::DEBIT, 100.0], ['44571', \journal\Operation::CREDIT, 100.0],
			]);

			$lines = $this->play();

			$this->assertTrue(str_contains(array_last($lines), 'compte d\'attente, absente du plan ou autoliquidée : 1.'), $account.' : '.array_last($lines));
			$this->assertTrue(array_any($lines, fn(string $line) => str_contains($line, \account\AccountLabelLib::pad($account).' debit 100.00')), $account.' est nommé');
			$this->assertEquals(array_fill(0, 9, NULL), array_map(fn($e) => $e['vatRule'], $this->read([...$idsKnown, ...$ids])), $account);

			\journal\Operation::model()->whereId('IN', $ids)->delete();

		}

	}

	/** Une taxe de vente mise au 44551 ou au 445 nu n'est pas lue par la déclaration : l'exercice attend. */
	public function testASaleWithItsTaxOnAnotherVatAccountHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		// Au débit, celle d'un avoir sur vente
		$idsCreditNote = $this->createEntry([['7011', \journal\Operation::DEBIT, 100.0], ['44551', \journal\Operation::DEBIT, 5.5], ['411', \journal\Operation::CREDIT, 105.5]]);
		$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'), 'avoir');
		\journal\Operation::model()->whereId('IN', $idsCreditNote)->delete();

		// Sans vente au 70
		$idsProduct = $this->createEntry([['758', \journal\Operation::CREDIT, 1000.0], ['44551', \journal\Operation::CREDIT, 200.0], ['512', \journal\Operation::DEBIT, 1200.0]]);
		$this->assertTrue(str_contains(array_last($this->play()), 'absente du plan ou autoliquidée : 1.'), '758');
		\journal\Operation::model()->whereId('IN', $idsProduct)->delete();

		foreach(['44551', '445', '44584'] as $account) {

			$ids = $this->createEntry([['7011', \journal\Operation::CREDIT, 1000.0], [$account, \journal\Operation::CREDIT, 55.0], ['411', \journal\Operation::DEBIT, 1055.0]]);

			$this->assertTrue(str_contains(array_last($this->play()), 'rien n\'est écrit'), $account);
			$this->assertEquals([NULL, NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read($ids)), $account);

			\journal\Operation::model()->whereId('IN', $ids)->delete();

		}

	}

	/** Des frais refacturés avec leur taxe, à un seul taux, sont déclarés. */
	public function testARebilledChargeIsDeclared(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['606', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 20.0], ['512', \journal\Operation::DEBIT, 120.0]]);

		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '));
		$this->assertEquals([\journal\Operation::VAT_STD_COLLECTED, 20.0], [$this->read($ids)[0]['vatRule'], (float)$this->read($ids)[0]['vatRate']]);
		$this->assertEquals([100.0, 20.0], [(float)$this->getDeclaration()['0207-base'], (float)$this->getDeclaration()['0207']]);

	}

	/** Un 758 taxé payé net de frais taxés n'est pas une autoliquidation. */
	public function testAProductPaidNetOfFeesIsTaken(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([
			['758', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 20.0],
			['6222', \journal\Operation::DEBIT, 10.0], ['44566', \journal\Operation::DEBIT, 2.0], ['512', \journal\Operation::DEBIT, 108.0],
		]);

		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '));
		$this->assertEquals([20.0, '44571'], [(float)$this->read($ids)[0]['vatRate'], $this->read($ids)[0]['vatAccountNumber']]);

	}

	/** Un achat autoliquidé n'entre pas par sa seule déduction : l'exercice attend. */
	public function testAReverseChargeHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		foreach(['44571' => '44566', '4452' => '445662'] as $due => $deducted) {

			$ids = $this->createEntry([
				['607', \journal\Operation::DEBIT, 1000.0], [$deducted, \journal\Operation::DEBIT, 200.0],
				[(string)$due, \journal\Operation::CREDIT, 200.0], ['401', \journal\Operation::CREDIT, 1000.0],
			]);

			$lines = $this->play();

			$this->assertTrue(str_contains(array_last($lines), 'autoliquidée : 1.'), $due.' : '.array_last($lines));
			$this->assertEquals(array_fill(0, 4, NULL), array_map(fn($e) => $e['vatRule'], $this->read($ids)), (string)$due);

			\journal\Operation::model()->whereId('IN', $ids)->delete();

		}

		// L'avoir : sa déduction rendue entrerait sans la taxe due rendue avec elle
		$this->createEntry([
			['607', \journal\Operation::CREDIT, 100.0], ['445662', \journal\Operation::CREDIT, 20.0],
			['4452', \journal\Operation::DEBIT, 20.0], ['401', \journal\Operation::DEBIT, 100.0],
		]);

		$this->assertTrue(str_contains(array_last($this->play()), 'autoliquidée : 1.'), 'avoir');

	}

	/** Une déclaration rattachée à l'exercice voisin couvre aussi ces dates ; celle de l'année d'avant ne ferme rien. */
	public function testADeclarationOfAnotherYearCoveringTheseDatesIsRefused(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);
		$this->createSaleWithFees();

		$eFinancialYearOther = $this->financialYearByYear('2025');

		\vat\Declaration::model()->whereFrom('<=', '2026-12-31')->whereTo('>=', '2025-01-01')->delete();

		$eDeclaration = new \vat\Declaration([
			'financialYear' => $eFinancialYearOther, 'cerfa' => \vat\Declaration::CA12A, 'status' => \vat\Declaration::DRAFT,
			'from' => '2025-01-01', 'to' => '2025-12-31', 'limit' => '2026-05-05', 'data' => [],
			'createdBy' => new \user\User(['id' => 1]), 'updatedBy' => new \user\User(['id' => 1]),
		]);
		\vat\Declaration::model()->insert($eDeclaration);

		$this->assertTrue(str_starts_with(array_last($this->play(FALSE)), 'DRY-RUN'), 'l\'année d\'avant');

		\vat\Declaration::model()->whereId($eDeclaration['id'])->update(['from' => '2025-07-01', 'to' => '2026-06-30']);

		$this->assertTrue(str_contains(array_last($this->play()), 'vatDeclarationDraft'), 'à cheval');

	}

	/** La taxe d'un 758 est reliée à lui et déclarée : 33,25 et 6,65, un seul produit et un seul taux possible. */
	public function testTheTaxOfTheOnlyProductIsDeclared(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		foreach(['758', '74'] as $position => $account) {

			$ids = $this->createEntry([[$account, \journal\Operation::CREDIT, 33.25], ['44571', \journal\Operation::CREDIT, 6.65], ['512', \journal\Operation::DEBIT, 39.9]]);

			$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '), $account);

			[$eOperationProduct, $eOperationTax] = $this->read($ids);

			$this->assertEquals([\journal\Operation::VAT_STD_COLLECTED, 20.0, '44571'], [$eOperationProduct['vatRule'], (float)$eOperationProduct['vatRate'], $eOperationProduct['vatAccountNumber']], $account);
			$this->assertEquals($ids[0], $eOperationTax['operation']['id'], $account);
			$this->assertEquals([33.25 * ($position + 1), 6.65 * ($position + 1)], [(float)$this->getDeclaration()['0207-base'], (float)$this->getDeclaration()['0207']], $account);

		}

	}

	/** Une taxe dont la base ne se trouve pas n'entrerait pas dans la déclaration : l'exercice attend. */
	public function testACollectedTaxWithoutItsBaseHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$idsKnown = $this->createSaleWithFees();

		$entries = [
			'dans une autre écriture que ses ventes' => [['44571', \journal\Operation::CREDIT, 8.93], ['512', \journal\Operation::DEBIT, 8.93]],
			'deux produits' => [['758', \journal\Operation::CREDIT, 33.25], ['757', \journal\Operation::CREDIT, 10.0], ['44571', \journal\Operation::CREDIT, 6.65], ['512', \journal\Operation::DEBIT, 49.9]],
			'deux taxes' => [['758', \journal\Operation::CREDIT, 33.25], ['44571', \journal\Operation::CREDIT, 6.65], ['44571', \journal\Operation::CREDIT, 1.0], ['512', \journal\Operation::DEBIT, 40.9]],
			'frais refacturés à deux taux mêlés' => [['606', \journal\Operation::CREDIT, 300.0], ['44571', \journal\Operation::CREDIT, 21.0], ['411', \journal\Operation::DEBIT, 321.0]],
			'prise par un avoir de frais sans taxe' => [
				['758', \journal\Operation::CREDIT, 50.0], ['44571', \journal\Operation::CREDIT, 10.0],
				['607', \journal\Operation::CREDIT, 100.0], ['512', \journal\Operation::DEBIT, 160.0],
			],
			'aucun taux légal' => [['758', \journal\Operation::CREDIT, 33.25], ['44571', \journal\Operation::CREDIT, 5.0], ['512', \journal\Operation::DEBIT, 38.25]],
			'deux taux possibles' => [['758', \journal\Operation::CREDIT, 1.0], ['44571', \journal\Operation::CREDIT, 0.06], ['512', \journal\Operation::DEBIT, 1.06]],
			'sens contraire' => [['758', \journal\Operation::DEBIT, 33.25], ['44571', \journal\Operation::CREDIT, 6.65], ['512', \journal\Operation::DEBIT, 26.6]],
		];

		foreach($entries as $name => $entry) {

			$ids = $this->createEntry($entry);
			$lines = $this->play();

			$this->assertTrue(str_contains(array_last($lines), 'la taxe collectée ne se retrouve pas : 1.'), $name.' : '.array_last($lines));
			$this->assertTrue(array_any($lines, fn(string $line) => str_contains($line, '44571000 credit ')), $name.' est nommée');
			$this->assertEquals(array_fill(0, 5, NULL), array_map(fn($e) => $e['vatRule'], $this->read($idsKnown)), $name);

			\journal\Operation::model()->whereId('IN', $ids)->delete();

		}

	}

	/** Deux ventes dont la taxe dépasse le taux maximum : leurs liens et leurs taux d'avant ne valent pas une base trouvée. */
	public function testAnOldLinkOfASaleIsNotKept(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([
			['7011', \journal\Operation::CREDIT, 0.5], ['44571', \journal\Operation::CREDIT, 0.12],
			['7012', \journal\Operation::CREDIT, 0.5], ['44571', \journal\Operation::CREDIT, 0.12], ['53', \journal\Operation::DEBIT, 1.24],
		]);

		$this->link([$ids[1]], $ids[0]);
		$this->link([$ids[3]], $ids[2]);

		\journal\Operation::model()
			->whereId('IN', [$ids[0], $ids[2]])
			->update(['vatRate' => 20.0, 'vatAccountNumber' => '44571']);

		$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'));
		$this->assertEquals([NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read([$ids[0], $ids[2]])));

	}

	/** Une vente et un avoir de frais aux taxes égales : la vente prendrait celle de l'avoir, 100,00 à 20 % pour 200,00 à 10 %. */
	public function testASaleDoesNotTakeTheTaxOfACreditNote(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([
			['7011', \journal\Operation::CREDIT, 200.0], ['607', \journal\Operation::CREDIT, 100.0],
			['44571', \journal\Operation::CREDIT, 20.0], ['44566', \journal\Operation::CREDIT, 20.0], ['411', \journal\Operation::DEBIT, 340.0],
		]);

		$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'));
		$this->assertEquals(array_fill(0, 5, NULL), array_map(fn($e) => $e['vatRule'], $this->read($ids)));

	}

	/** Un compte de TVA collectée que le plan n'a pas est rattaché au 445, que la déclaration ne lit pas : l'exercice attend. */
	public function testACollectedTaxOutsideThePlanHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$idsKnown = $this->createSaleWithFees();
		$ids = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44573', \journal\Operation::CREDIT, 5.5], ['53', \journal\Operation::DEBIT, 105.5]]);

		\journal\Operation::model()
			->whereId($ids[1])
			->update(['accountNumber' => '445']);

		$lines = $this->play();

		$this->assertTrue(str_contains(array_last($lines), 'compte d\'attente, absente du plan ou autoliquidée : 1.'), array_last($lines));
		$this->assertTrue(array_any($lines, fn(string $line) => str_contains($line, '44573000 credit 5.50')), 'la vente est nommée');
		$this->assertEquals(array_fill(0, 8, NULL), array_map(fn($e) => $e['vatRule'], $this->read([...$idsKnown, ...$ids])));

		\journal\Operation::model()
			->whereId($ids[1])
			->update(['accountNumber' => '44571']);

		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 2 '), 'rattachée au 44571, elle est reprise');
		$this->assertEquals(1983.54, $this->getTurnover());

	}

	/** Une vente sans taxe chez une structure redevable n'est pas déclarée non imposable : elle est laissée à part et nommée. */
	public function testASaleWithoutVatIsLeftAside(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$this->createSaleWithFees();
		$this->play();
		$declaration = $this->getDeclaration();

		$this->assertEquals(1883.54, $declaration['0105-base'], 'la déclaration sait compter une vente');

		$idsAlone = $this->createEntry([['7011', \journal\Operation::CREDIT, 162.3], ['53', \journal\Operation::DEBIT, 162.3]]);
		$idsUnknown = $this->createEntry([['7011', \journal\Operation::CREDIT, 80.0], ['53', \journal\Operation::DEBIT, 80.0]]);
		\journal\Operation::model()->whereId($idsUnknown[0])->update(['accountNumber' => '70119999']);

		$idsDiscount = $this->createEntry([['512', \journal\Operation::DEBIT, 98.0], ['665', \journal\Operation::DEBIT, 2.0], ['411', \journal\Operation::CREDIT, 100.0]]);
		$idsSubsidy = $this->createEntry([['74', \journal\Operation::CREDIT, 900.0], ['512', \journal\Operation::DEBIT, 900.0]]);

		$lines = $this->play();

		$this->assertTrue(in_array('écritures laissées à part, vente sans taxe ou taxe collectée qui ne se retrouve pas  3', $lines, TRUE), implode("\n", $lines));
		$this->assertTrue(array_any($lines, fn(string $line) => str_contains($line, '70110000 credit 162.30')));
		$this->assertEquals(array_fill(0, 7, NULL), array_map(fn($e) => $e['vatRule'], $this->read([...$idsAlone, ...$idsUnknown, ...$idsDiscount])));
		$this->assertTrue($this->read($idsSubsidy)[0]['vatRule'] !== NULL, 'la subvention est reprise');

		$this->assertEquals($declaration['0105-base'], $this->getDeclaration()['0105-base']);
		$this->assertEquals($declaration['0033-base'] ?? 0, $this->getDeclaration()['0033-base'] ?? 0);

		// Hors champ ou taxée selon le plan, une redevance sans taxe n'entre jamais dans la déclaration à un taux nul
		$idsRoyalty = $this->createEntry([['751', \journal\Operation::CREDIT, 300.0], ['512', \journal\Operation::DEBIT, 300.0]]);
		$this->play();

		$this->assertTrue(in_array($this->read($idsRoyalty)[0]['vatRule'], [NULL, \journal\Operation::VAT_HC], TRUE), 'redevance');
		$this->assertEquals($declaration['0033-base'] ?? 0, $this->getDeclaration()['0033-base'] ?? 0);


	}

	/** L'import lit la redevabilité à la date de chaque ligne : la vente d'avant l'assujettissement est à 0. */
	public function testAStructureBecomingLiableDuringTheYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		foreach(['2026-01-01' => FALSE, '2026-07-01' => TRUE] as $date => $hasVat) {

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $hasVat],
				'effectiveAt' => $date,
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

		[$idBefore] = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['512', \journal\Operation::DEBIT, 100.0]], '2026-06-30');
		[$idAfter] = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.5], ['512', \journal\Operation::DEBIT, 105.5]], '2026-07-01');

		$this->play();

		$this->assertEquals([\journal\Operation::VAT_0, \journal\Operation::VAT_STD_COLLECTED], array_map(fn($e) => $e['vatRule'], $this->read([$idBefore, $idAfter])));

		$ids = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.5], ['512', \journal\Operation::DEBIT, 105.5]], '2026-06-30');

		$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'), 'une taxe facturée avant l\'assujettissement');
		$this->assertEquals([NULL, NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read($ids)));

		\journal\Operation::model()->whereId('IN', $ids)->delete();

		$idsFees = $this->createEntry([['606', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 20.0], ['512', \journal\Operation::DEBIT, 120.0]], '2026-06-30');

		$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'), 'frais refacturés avant l\'assujettissement');
		$this->assertEquals([NULL, NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read($idsFees)));

	}

	public function testEntriesAlreadyRuledAndOpeningAreLeft(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ruled = $this->createEntry([['7011', \journal\Operation::CREDIT, 50.0], ['512', \journal\Operation::DEBIT, 50.0]], vatRule: \journal\Operation::VAT_HC);
		$opening = $this->createEntry([['44566', \journal\Operation::DEBIT, 20.0], ['2154', \journal\Operation::DEBIT, 100.0]], '2026-01-01', isOpening: TRUE);
		$bare = $this->createEntry([['7011', \journal\Operation::CREDIT, 80.0], ['44571', \journal\Operation::CREDIT, 16.0], ['512', \journal\Operation::DEBIT, 96.0]]);

		\journal\Operation::model()
			->whereId($ruled[1])
			->update(['vatRule' => NULL]);

		$this->play();

		$this->assertEquals([\journal\Operation::VAT_HC, NULL], array_map(fn($e) => $e['vatRule'], $this->read($ruled)), 'une écriture dont une ligne a sa règle reste telle quelle');
		$this->assertEquals([NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read($opening)), 'les à-nouveaux ne bougent pas');
		$this->assertEquals(\journal\Operation::VAT_STD_COLLECTED, $this->read($bare)[0]['vatRule'], 'la vente sans règle en reçoit une');

	}

	public function testASecondRunWritesNothing(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$this->createSaleWithFees();

		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '));
		$this->assertEquals('Aucune écriture importée sans règle de TVA à reprendre : rien à faire.', array_last($this->play()));

	}

	public function testEachRegime(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->applyRegime($this->eFinancialYear, $accountingMode, $hasVat);

			// Une structure non assujettie ne facture pas de taxe : une vente qui en a une arrête l'exercice au lieu de passer à 0
			$tax = $hasVat ? [['44571', \journal\Operation::CREDIT, 5.5]] : [];
			$idsSale = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ...$tax, ['512', \journal\Operation::DEBIT, $hasVat ? 105.5 : 100.0]]);

			$this->play();

			$this->assertEquals($hasVat ? \journal\Operation::VAT_STD_COLLECTED : \journal\Operation::VAT_0, $this->read($idsSale)[0]['vatRule'], $accountingMode.' '.(int)$hasVat);

			if($hasVat === FALSE) {

				$idsTaxed = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.5], ['512', \journal\Operation::DEBIT, 105.5]]);

				$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'), $accountingMode);
				$this->assertEquals(NULL, $this->read($idsTaxed)[0]['vatRule'], $accountingMode);

			}

		});

	}

	public function testADeclaredYearIsRefused(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createSaleWithFees();

		// Sans build() : seul compte le rattachement d'une ligne à une déclaration
		\journal\Operation::model()
			->whereId($ids[1])
			->update(['vatDeclaration' => new \vat\Declaration(['id' => 990001])]);

		$this->assertTrue(str_contains(array_last($this->play()), '(vatAttached) : rien n\'est écrit'));

	}

	public function testARecordedDeclarationIsRefused(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createSaleWithFees();

		$eDeclaration = new \vat\Declaration([
			'from' => '2026-01-01',
			'to' => '2026-12-31',
			'limit' => '2027-05-04',
			'status' => \vat\Declaration::DRAFT,
			'cerfa' => \vat\Declaration::CA12,
			'cerfaYear' => 2026,
			'financialYear' => $this->eFinancialYear,
			'data' => [],
			'createdBy' => new \user\User(['id' => 1]),
			'updatedBy' => new \user\User(['id' => 1]),
		]);

		\vat\Declaration::model()->insert($eDeclaration);

		foreach([\vat\Declaration::DRAFT => 'vatDeclarationDraft', \vat\Declaration::DECLARED => 'vatDeclaration'] as $status => $reason) {

			\vat\Declaration::model()->update($eDeclaration, ['status' => $status]);

			$this->assertTrue(str_contains(array_last($this->play()), '('.$reason.') : rien n\'est écrit'), $status);
			$this->assertEquals(NULL, $this->read($ids)[4]['vatRule'], $status);

		}

	}

	public function testADryRunWritesNothing(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createSaleWithFees();

		$this->assertTrue(str_starts_with(array_last($this->play(FALSE)), 'DRY-RUN : '));

		$this->assertEquals([NULL, NULL, NULL, NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read($ids)));
		$this->assertEquals($ids[4], $this->read($ids)[0]['operation']['id'], 'l\'ancien lien est toujours là');

	}

	/** Un exercice rouvert garde sa date de clôture le temps d'être refermé. */
	public function testAYearWithAClosingDateIsRefused(): void {

		$this->createSaleWithFees();

		FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['closeDate' => '2026-12-31']);

		$this->assertTrue(str_contains(array_last($this->play()), '(closed) : rien n\'est écrit'));

	}

	public function testAClosedYearIsRefused(): void {

		$this->createSaleWithFees();

		FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['status' => FinancialYear::CLOSE]);

		$this->assertTrue(str_contains(array_last($this->play()), '(closed) : rien n\'est écrit'));

	}

	/** Deux taxes sur un même achat : l'appariement du jour n'en garde qu'une, l'autre sortirait de la déclaration. */
	public function testTwoTaxesOnOnePurchaseBothKeepTheirCounterpart(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['607', \journal\Operation::DEBIT, 100.0], ['44566', \journal\Operation::DEBIT, 5.5], ['44566', \journal\Operation::DEBIT, 20.0], ['512', \journal\Operation::CREDIT, 125.5]]);
		$this->link([$ids[1], $ids[2]], $ids[0]);

		$this->play();

		[, $eOperationVatFirst, $eOperationVatSecond] = $this->read($ids);

		$this->assertEquals([$ids[0], $ids[0]], [$eOperationVatFirst['operation']['id'], $eOperationVatSecond['operation']['id']]);

	}

	/** Une taxe trop forte pour un taux légal ne s'apparie plus : l'achat garde son lien et son taux d'avant. */
	public function testAPurchaseAboveTheLegalRateKeepsItsLinkAndRate(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['607', \journal\Operation::DEBIT, 42.81], ['44566', \journal\Operation::DEBIT, 12.34], ['512', \journal\Operation::CREDIT, 55.15]]);
		$this->link([$ids[1]], $ids[0]);

		\journal\Operation::model()
			->whereId($ids[0])
			->update(['vatRate' => 20.0, 'vatAccountNumber' => '44566']);

		$this->play();

		[$eOperationPurchase, $eOperationVat] = $this->read($ids);

		$this->assertEquals($ids[0], $eOperationVat['operation']['id']);
		$this->assertEquals([20.0, '44566'], [(float)$eOperationPurchase['vatRate'], $eOperationPurchase['vatAccountNumber']]);

	}

	/**
	 * La déclaration ne retrouverait pas la taxe de ces ventes. Laissées à part, elles la tairaient quand les achats entrent :
	 * l'exercice entier attend.
	 */
	public function testASaleWhoseTaxCannotBeTakenHoldsTheWholeYear(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$entries = [
			'taxe sans sa base' => [['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 35.0], ['512', \journal\Operation::DEBIT, 135.0]],
			'une ligne sans taxe' => [
				['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.5],
				['7011', \journal\Operation::CREDIT, 27.49], ['53', \journal\Operation::DEBIT, 132.99],
			],
			'deux taxes pour une ligne' => [
				['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.5],
				['44571', \journal\Operation::CREDIT, 10.0], ['411', \journal\Operation::DEBIT, 115.5],
			],
			'deux écarts de trois centimes' => [
				['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.53],
				['7012', \journal\Operation::CREDIT, 200.0], ['44571', \journal\Operation::CREDIT, 11.03], ['53', \journal\Operation::DEBIT, 316.56],
			],
			'deux taux possibles' => [['7011', \journal\Operation::CREDIT, 1.0], ['44571', \journal\Operation::CREDIT, 0.06], ['53', \journal\Operation::DEBIT, 1.06]],
			'deux taux dans une ligne' => [['7011', \journal\Operation::CREDIT, 300.0], ['44571', \journal\Operation::CREDIT, 21.0], ['411', \journal\Operation::DEBIT, 321.0]],
		];

		$idsPurchase = $this->createEntry([['607', \journal\Operation::DEBIT, 100.0], ['44566', \journal\Operation::DEBIT, 20.0], ['512', \journal\Operation::CREDIT, 120.0]]);

		foreach($entries as $name => $entry) {

			$ids = $this->createEntry($entry);
			$this->link([$ids[1]], $ids[0]);

			// Un lien et un compte de TVA d'avant ne valent pas une taxe juste
			\journal\Operation::model()
				->whereId($ids[0])
				->update(['vatRate' => 20.0, 'vatAccountNumber' => '44571']);

			$lines = $this->play();

			$this->assertTrue(str_contains(array_last($lines), 'la taxe collectée ne se retrouve pas : 1.'), $name.' : '.array_last($lines));
			$this->assertTrue(array_any($lines, fn(string $line) => str_contains($line, '44571000 credit '.number_format($entry[1][2], 2, '.', ''))), $name.' est nommée');

			[$eOperationSale, $eOperationVat] = $this->read($ids);

			$this->assertEquals([NULL, 20.0, $ids[0]], [$eOperationSale['vatRule'], (float)$eOperationSale['vatRate'], $eOperationVat['operation']['id']], $name);
			$this->assertEquals([NULL, NULL, NULL], array_map(fn($e) => $e['vatRule'], $this->read($idsPurchase)), $name.', achat');

			\journal\Operation::model()->whereId('IN', $ids)->delete();

		}

		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '), 'sans elles, l\'achat est repris');

	}

	/** Les ventes d'une journée réunies en une ligne : leurs arrondis s'ajoutent, 10,08 au fichier pour 10,105 calculés. */
	public function testTheRoundingOfADayOfSalesIsAccepted(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['7012', \journal\Operation::CREDIT, 183.73], ['44571', \journal\Operation::CREDIT, 10.08], ['53', \journal\Operation::DEBIT, 193.81]]);

		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '));
		$this->assertEquals(5.5, (float)$this->read($ids)[0]['vatRate']);
		$this->assertEquals(183.73, $this->getTurnover());

		$idsBeyond = $this->createEntry([['7012', \journal\Operation::CREDIT, 183.73], ['44571', \journal\Operation::CREDIT, 10.17], ['53', \journal\Operation::DEBIT, 193.9]]);

		$this->assertTrue(str_contains(array_last($this->play()), 'la taxe collectée ne se retrouve pas : 1.'), 'six centimes et demi de trop');
		$this->assertEquals(NULL, $this->read($idsBeyond)[0]['vatRule']);

	}

	/** Des journées à 4 centimes d'écart passent une à une ; au-delà d'un euro ensemble, l'exercice attend. */
	public function testTheRoundingOfTheWholeYearIsBounded(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		for($day = 1; $day <= 25; $day++) {
			$this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.54], ['53', \journal\Operation::DEBIT, 105.54]]);
		}

		$lines = $this->play(FALSE);

		$this->assertTrue(in_array('écarts d\'arrondi entre la taxe du fichier et celle de la déclaration  1.00', $lines, TRUE), implode("\n", $lines));
		$this->assertTrue(str_starts_with(array_last($lines), 'DRY-RUN'), 'un euro est admis');

		$ids = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44571', \journal\Operation::CREDIT, 5.54], ['53', \journal\Operation::DEBIT, 105.54]]);

		$this->assertTrue(str_contains(array_last($this->play()), 'font 1.04 : rien n\'est écrit'), 'au-delà, l\'exercice attend');
		$this->assertEquals(NULL, $this->read($ids)[0]['vatRule']);

	}

	/** Acompte, remboursement et taxe d'achat en attente suivent la règle de l'import sans rien changer à la déclaration. */
	public function testTheOtherPendingAccountsChangeNothingInTheDeclaration(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$entries = [
			'44581' => [['44581', \journal\Operation::DEBIT, 300.0], ['512', \journal\Operation::CREDIT, 300.0]],
			'44583' => [['512', \journal\Operation::DEBIT, 300.0], ['44583', \journal\Operation::CREDIT, 300.0]],
			'44586' => [['607', \journal\Operation::DEBIT, 100.0], ['44586', \journal\Operation::DEBIT, 20.0], ['408', \journal\Operation::CREDIT, 120.0]],
			'44589' => [['607', \journal\Operation::DEBIT, 100.0], ['44589', \journal\Operation::DEBIT, 20.0], ['401', \journal\Operation::CREDIT, 120.0]],
		];

		$this->createSaleWithFees();
		$this->play();

		$declaration = $this->getDeclaration();

		$this->assertEquals(1883.54, $declaration['0105-base'], 'la déclaration sait compter une vente');

		foreach($entries as $account => $lines) {

			$this->createEntry($lines);

			$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '), $account.' est repris');
			$this->assertEquals($declaration, $this->getDeclaration(), (string)$account);

		}

	}

	/**
	 * Un FEC porte aussi la pièce qui solde la TVA d'une période : 4457 au débit, 4456 au crédit. Sa taxe est
	 * déjà comptée : elle reste sans règle, et la déclaration est la même avec et sans elle.
	 */
	public function testTheVatSettlementOfTheFecChangesNothingInTheDeclaration(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$this->createSaleWithFees();
		$this->play();

		$declaration = $this->getDeclaration();

		$this->assertEquals(1883.54, $declaration['0105-base'], 'la déclaration sait compter une vente');

		$entries = [
			'crédit remboursé' => [
				['44562', \journal\Operation::CREDIT, 50.0], ['44566', \journal\Operation::CREDIT, 113.01],
				['44571', \journal\Operation::DEBIT, 103.59], ['44583', \journal\Operation::DEBIT, 59.11], ['658', \journal\Operation::DEBIT, 0.31],
			],
			'crédit reporté et taxe à payer' => [
				['44566', \journal\Operation::CREDIT, 112.18], ['44571', \journal\Operation::DEBIT, 103.59], ['44567', \journal\Operation::DEBIT, 9.0],
				['6358', \journal\Operation::DEBIT, 117.0], ['44551', \journal\Operation::CREDIT, 117.0], ['758', \journal\Operation::CREDIT, 0.41],
			],
			'période sans vente' => [['44566', \journal\Operation::CREDIT, 40.0], ['44567', \journal\Operation::DEBIT, 40.0]],
			'période sans achat' => [['44571', \journal\Operation::DEBIT, 40.0], ['44551', \journal\Operation::CREDIT, 40.0]],
			'solde sur un autre compte' => [['44566', \journal\Operation::CREDIT, 60.0], ['44571', \journal\Operation::DEBIT, 40.0], ['445', \journal\Operation::DEBIT, 20.0]],
		];

		foreach($entries as $name => $lines) {

			$ids = $this->createEntry($lines, '2026-12-31');

			$this->assertTrue(str_ends_with(array_last($this->play()), 'rien à faire.'), $name.' est laissée');
			$this->assertEquals(array_fill(0, count($ids), NULL), array_map(fn($e) => $e['vatRule'], $this->read($ids)), $name);

			$this->assertEquals($declaration, $this->getDeclaration(), $name);

		}

		// Un avoir de fournisseur a sa charge en face : ce n'est pas une liquidation
		$this->createEntry([['44566', \journal\Operation::CREDIT, 20.0], ['607', \journal\Operation::CREDIT, 100.0], ['401', \journal\Operation::DEBIT, 120.0]]);
		$this->assertTrue(str_starts_with(array_last($this->play()), 'Règle de TVA posée sur 1 '), 'un avoir est repris');

	}

	/** Une taxe d'achat rattachée à une vente n'est pas un lien à garder : elle reste seule, et l'étape la nomme. */
	public function testAWrongLinkIsNotKept(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['7011', \journal\Operation::CREDIT, 100.0], ['44566', \journal\Operation::DEBIT, 20.0], ['44571', \journal\Operation::CREDIT, 5.5], ['512', \journal\Operation::DEBIT, 85.5]]);
		$this->link([$ids[1]], $ids[0]);

		$lines = $this->play();

		$this->assertTrue($this->read($ids)[1]['operation']->empty());
		$this->assertTrue(in_array('  #'.$ids[1].' 44566000 20.00', $lines, TRUE));

	}

	/** Le compte 634 ne porte pas de TVA dans le plan : l'import d'aujourd'hui laisse aussi cette taxe seule. */
	public function testATaxOnAnAccountWithoutVatIsNotKept(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['634', \journal\Operation::DEBIT, 100.0], ['44566', \journal\Operation::DEBIT, 20.0], ['512', \journal\Operation::CREDIT, 120.0]]);
		$this->link([$ids[1]], $ids[0]);

		$this->play();

		$this->assertTrue($this->read($ids)[1]['operation']->empty());

	}

	/** Une ligne validée garde son numéro et sa date, et le taux qu'elle perd reste au journal. */
	public function testAValidatedLineKeepsItsNumberAndItsOldRateIsLogged(): void {

		$this->applyRegime($this->eFinancialYear, FinancialYear::ACCOUNTING, TRUE);

		$ids = $this->createEntry([['607', \journal\Operation::DEBIT, 53.12], ['512', \journal\Operation::CREDIT, 53.12]]);

		\journal\Operation::model()
			->whereId('IN', $ids)
			->update(['number' => 12, 'validatedAt' => '2026-02-04 00:00:00', 'vatRate' => 9.85, 'vatAccountNumber' => '44566']);

		$this->play();

		[$eOperationPurchase] = $this->read($ids);

		$this->assertEquals([12, '2026-02-04 00:00:00'], [$eOperationPurchase['number'], $eOperationPurchase['validatedAt']]);
		$this->assertEquals([0.0, NULL], [(float)$eOperationPurchase['vatRate'], $eOperationPurchase['vatAccountNumber']]);

		$rates = array_column($this->readLog()['rates'], NULL, 'id');

		$this->assertEquals([9.85, '44566'], [$rates[$ids[0]]['vatRate'], $rates[$ids[0]]['vatAccountNumber']]);

	}

	private function link(array $idsVat, int $idOrigin): void {

		\journal\Operation::model()
			->whereId('IN', $idsVat)
			->update(['operation' => new \journal\Operation(['id' => $idOrigin])]);

	}

}
?>
