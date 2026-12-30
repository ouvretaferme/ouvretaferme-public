<?php
namespace vat;

/**
 * La reprise des acomptes d'une finale dont le mois est déclaré garde la date de la finale : la déclaration suivante prend
 * la pièce et déplace la base entre les taux, sans la donner pour une recette omise. La vente a 165,50 TTC à 5,5 %
 * à l'acompte, et 60,00 y passent à 20 % à la finale (`\preaccounting\TakeoverFixtureTest::playRateChanged()`).
 *
 * L'acompte de 99,30 se partage au prorata de la finale, 63,30 et 36,00, et sa taxe de 5,18 reste à 5,5 % : le produit
 * est de 58,12 à 5,5 % et de 36,00 à 20 %, quand la base déclarée à l'encaissement était de 94,12 à 5,5 %. La pièce
 * déplace donc 36,00 d'un taux à l'autre.
 *
 * Lancement : dev/test package=vat file=DepositTakeoverCaughtUp
 */
class DepositTakeoverCaughtUpTest extends \preaccounting\TakeoverFixtureTest {

	private const array KEEPINGS = [
		'trésorerie, TVA à l\'encaissement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
		'trésorerie, TVA sur les débits' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::DEBIT, TRUE],
		'livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE],
	];

	/** La pièce est comptée sans être mentionnée ; une vente oubliée le même mois est mentionnée, et elle seule. */
	public function testOnlyAnOmittedSaleIsMentioned(): void {

		foreach(self::KEEPINGS as $name => $keeping) {

			$label = $name.' / CA3';
			$this->playDeclared($keeping, 99.30);

			$before = $this->read('2027-01-01', '2027-01-31');
			$this->import('2026-12-01');

			$this->assertEquals(['0207-base' => 36.0], $this->getMoved($before, $this->read('2027-01-01', '2027-01-31')), $label.' : la pièce déplace la base');
			$this->assertEquals([], array_filter($this->getCaughtUp('2027-01-01', '2027-01-31')), $label.' : aucune recette omise');

			$this->insertSale('2026-12-15', 100.0);

			$row = ['from' => '2026-12-01', 'to' => '2026-12-31', 'vatRate' => 20.0, 'base' => 100.0, 'tax' => 20.0, 'field' => '0207'];
			$this->assertEquals(['collected' => [$row]], array_filter($this->getCaughtUp('2027-01-01', '2027-01-31')), $label.' : la vente oubliée, sans la pièce');
			$this->assertEquals(['0207-base' => 136.0, '0207' => 20.0], $this->getMoved($before, $this->read('2027-01-01', '2027-01-31')), $label.' : les deux sont comptées');

			$eDeclaration = $this->declare('2027-01-01', '2027-01-31');

			$this->assertEquals([$eDeclaration['id']], $this->getTakeoverDeclarations(), $label.' : le dépôt prend la pièce');
			$this->assertEquals(['collected' => [$row]], array_filter($this->getCaughtUp('2027-01-01', '2027-01-31')), $label.' : déposée, elle ne mentionne que la vente oubliée');

		}

	}

	/**
	 * La déclaration annuelle agricole calcule la taxe sur la base de chaque taux : elle demande 7,20 et rend 1,98 à la pièce,
	 * puis le reste réglé porte le tout à 10,32, la taxe de la finale, 15,50, moins celle de l'acompte.
	 */
	public function testTheAnnualFormReachesTheInvoicedTax(): void {

		foreach(self::KEEPINGS as $name => $keeping) {

			$label = $name.' / 3517-AGR';
			$eDocumentFinal = $this->playDeclared($keeping, 99.30, cerfa: Declaration::CA12A);

			$before = $this->read('2027-01-01', '2027-12-31', Declaration::CA12A);
			$this->import('2026-12-01');

			$this->assertEquals(['0207-base' => 36.0, '0207' => 7.2, '0059' => 1.98], $this->getMoved($before, $this->read('2027-01-01', '2027-12-31', Declaration::CA12A)), $label.' : la pièce');
			$this->assertEquals([], array_filter($this->getCaughtUp('2027-01-01', '2027-12-31', Declaration::CA12A)), $label.' : aucune recette omise');

			$this->payPaperFinal($eDocumentFinal, 66.20);
			$this->import('2027-01-01');

			$this->assertEquals(['0207-base' => 50.0, '0207' => 10.0, '0105-base' => 5.88, '0105' => 0.32], $this->getMoved($before, $this->read('2027-01-01', '2027-12-31', Declaration::CA12A)), $label.' : la pièce et le reste réglé');

		}

	}

	/**
	 * Au-delà de 4 000 € de taxe omise sur un exercice antérieur, les ventes omises attendent une rectificative. Une pièce qui
	 * déplace 36 000,00 à 20 % n'y compte pas : ni elle ni une vente oubliée de 3 900,00 de taxe n'y vont.
	 */
	public function testTheTakeoverStaysOutOfTheThreshold(): void {

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach([[0.0, FALSE], [19500.0, FALSE], [25000.0, TRUE]] as [$omitted, $isRectification]) {

				$label = $name.' / vente oubliée de '.$omitted;
				$this->playDeclared($keeping, 99.30, 1000.0);

				$before = $this->read('2027-01-01', '2027-01-31');
				$this->import('2026-12-01');

				if($omitted !== 0.0) {
					$this->insertSale('2026-12-15', $omitted);
				}

				$caughtUp = $this->getCaughtUp('2027-01-01', '2027-01-31');

				$this->assertEquals($isRectification ? [$omitted] : [], array_column($caughtUp['rectification'], 'base'), $label.' : à déclarer par une rectificative');
				$this->assertEquals(($isRectification or $omitted === 0.0) ? [] : [$omitted], array_column($caughtUp['collected'], 'base'), $label.' : mentionnée');
				$this->assertEquals(36000.0 + ($isRectification ? 0.0 : $omitted), $this->getMoved($before, $this->read('2027-01-01', '2027-01-31'))['0207-base'], $label.' : la pièce reste comptée');

			}
		}

	}

	/**
	 * L'acompte solde la finale : la pièce porte la taxe qui manque, 10,00 à 20 % moins 3,13 à 5,5 %. Les deux formulaires la
	 * demandent, dans la période de la finale ouverte ou dans la suivante, qui la donne pour une recette omise.
	 */
	public function testTheVatLeftIsDeclared(): void {

		$periods = [Declaration::CA3 => ['2026-12-01', '2027-01-31'], Declaration::CA12A => ['2026-01-01', '2027-12-31']];

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach($periods as $cerfa => [$fromFinal, $toNext]) {

				$label = $name.' / '.$cerfa;

				$this->playDeclared($keeping, 165.50, cerfa: $cerfa);
				$before = $this->read('2027-01-01', $toNext, $cerfa);
				$this->import('2026-12-01');

				$this->assertEquals(6.87, $this->getTax($this->getMoved($before, $this->read('2027-01-01', $toNext, $cerfa))), $label.' : la période suivante');
				$this->assertEquals([
					['vatRate' => 5.5, 'base' => -56.87, 'tax' => -3.13],
					['vatRate' => 20.0, 'base' => 50.0, 'tax' => 10.0],
				], array_map(fn(array $row) => array_intersect_key($row, ['vatRate' => TRUE, 'base' => TRUE, 'tax' => TRUE]), $this->getCaughtUp('2027-01-01', $toNext, $cerfa)['collected']), $label.' : la recette omise');

				$this->playDeclared($keeping, 165.50, cerfa: $cerfa, isDeclared: FALSE);
				$this->import('2026-12-01');

				$this->assertEquals($cerfa === Declaration::CA3 ? 6.87 : 15.50, $this->getTax($this->read($fromFinal, '2026-12-31', $cerfa)), $label.' : la période ouverte de la finale');

			}
		}

	}

	/**
	 * L'acompte de 120,00 à 5,5 % solde une finale tout entière à 20 %. Aucune autre vente n'est à 5,5 % : la base de ce taux
	 * est négative, et sa taxe va en déduction, sans case négative que l'envoi refuserait.
	 */
	public function testTheRateOfTheDepositIsGone(): void {

		$periods = [Declaration::CA3 => ['2026-12-01', '2027-01-31'], Declaration::CA12A => ['2026-01-01', '2027-12-31']];

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach($periods as $cerfa => [$fromFinal, $toNext]) {

				$label = $name.' / '.$cerfa;

				$this->startDeclared($keeping);
				$this->playRateGone([120.00]);
				$this->setClock('2027-01-05 12:00:00');
				$this->declare($fromFinal, '2026-12-31', $cerfa);
				$this->import('2026-12-01');

				$after = $this->read('2027-01-01', $toNext, $cerfa);

				$this->assertEquals([100.0, 20.0, 6.26], [$after['0207-base'] ?? 0.0, $after['0207'] ?? 0.0, $after['0059'] ?? 0.0], $label.' : la base à 20 %, et la taxe de 5,5 % en déduction');
				// Les repères « -accounted » disent la taxe de la comptabilité, et ne partent pas avec la déclaration
				$sent = array_filter($after, fn(mixed $value, string|int $field) => is_numeric($value) and str_ends_with((string)$field, '-accounted') === FALSE, ARRAY_FILTER_USE_BOTH);
				$this->assertEquals([], array_filter($sent, fn(int|float|string $value) => (float)$value < 0.0), $label.' : aucune case négative');

			}
		}

	}

	/**
	 * Deux acomptes de 60,00 à 5,5 % pour la même finale, un virement et un chèque, donc deux lignes au 4191, et une autre vente à
	 * 5,5 % de 200,00 dans sa période. La pièce rend la base des deux avec leur taxe, 113,74 et 6,26 : il reste 86,26 et 4,74 à
	 * 5,5 % en décembre, et 200,00 et 11,00 sur l'année, qui compte aussi les acomptes de mai.
	 */
	public function testTheRateOfTwoDepositsIsGoneBesideAnotherSale(): void {

		$periods = [Declaration::CA3 => ['2026-12-01', 86.26, 4.74], Declaration::CA12A => ['2026-01-01', 200.0, 11.0]];

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach($periods as $cerfa => [$from, $base, $tax]) {

				$this->startDeclared($keeping);
				$before = $this->read($from, '2026-12-31', $cerfa);

				$this->setClock('2026-05-10 12:00:00');
				$eSale = $this->createSaleWithItems([[120.00, 5.5]], ['hasVat' => TRUE], withPayment: FALSE);
				$this->createDeposit($eSale, 60.00, FALSE);
				$ePaymentCheck = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 60.00, $this->getMethodCheck());
				$this->reconcilePayment($this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentCheck)), $ePaymentCheck, 60.00);
				$this->import('2026-05-01');
				$this->replaceItems($eSale, [[120.00, 20.0]]);
				$this->createFinal($eSale, FALSE);

				$this->setClock('2027-01-05 12:00:00');
				$this->import('2026-12-01');
				$this->insertSale('2026-12-15', 200.0, 5.5);

				$this->assertEquals(['0207-base' => 100.0, '0207' => 20.0, '0105-base' => $base, '0105' => $tax], $this->getMoved($before, $this->read($from, '2026-12-31', $cerfa)), $name.' / '.$cerfa.' : la base du taux disparu suit sa taxe');

			}
		}

	}

	/** La taxe que la pièce porte compte dans les 4 000 € : 3 435,00 vont à la déclaration, 6 870,00 à une rectificative. */
	public function testTheVatLeftCountsInTheThreshold(): void {

		foreach(self::KEEPINGS as $name => $keeping) {
			foreach([[500.0, 'collected', [25000.0]], [1000.0, 'rectification', [50000.0]]] as [$factor, $nature, $bases]) {

				$this->playDeclared($keeping, 165.50, $factor);
				$this->import('2026-12-01');

				$rows = $this->getCaughtUp('2027-01-01', '2027-01-31');
				$getBases = fn(string $key) => array_values(array_column(array_filter($rows[$key], fn(array $row) => $row['vatRate'] === 20.0), 'base'));

				$this->assertEquals($bases, $getBases($nature), $name.' / '.$factor.' : '.$nature);
				$this->assertEquals([], $getBases($nature === 'collected' ? 'rectification' : 'collected'), $name.' / '.$factor.' : nulle part ailleurs');

			}
		}

	}

	/** Un remboursement de crédit obtenu depuis renvoie la vente oubliée à une rectificative, pas la pièce. */
	public function testARefundDoesNotSendTheTakeoverToARectification(): void {

		foreach(self::KEEPINGS as $name => $keeping) {

			$this->playDeclared($keeping, 99.30);

			$refundField = CerfaLib::resolve(Declaration::CA3, 2027)::REFUND_REQUESTED_FIELD;
			$this->declare('2027-01-01', '2027-01-31', values: ['data' => ['0010' => 0, $refundField => 500], 'refundReceived' => TRUE]);
			$this->setClock('2027-02-05 12:00:00');

			$before = $this->read('2027-02-01', '2027-02-28');
			$this->import('2026-12-01');
			$this->insertSale('2026-12-15', 100.0);

			$caughtUp = $this->getCaughtUp('2027-02-01', '2027-02-28');

			$this->assertEquals([['refund', 100.0]], array_map(fn(array $row) => [$row['reason'], $row['base']], $caughtUp['rectification']), $name.' : seule la vente oubliée part en rectificative');
			$this->assertEquals([], $caughtUp['collected'], $name.' : aucune recette omise');
			$this->assertEquals(['0207-base' => 36.0], $this->getMoved($before, $this->read('2027-02-01', '2027-02-28')), $name.' : la pièce reste comptée');

		}

	}

	/** La finale au taux changé, et la période de décembre, ou l'année pour l'annuelle, déposée avant l'import de la reprise. */
	private function playDeclared(array $keeping, float $deposit, float $factor = 1.0, string $cerfa = Declaration::CA3, bool $isDeclared = TRUE): \selling\Invoice {

		$this->startDeclared($keeping);

		$eDocumentFinal = $this->playRateChanged($deposit, $factor);
		$this->setClock('2027-01-05 12:00:00');

		if($isDeclared) {
			$this->declare($cerfa === Declaration::CA12A ? '2026-01-01' : '2026-12-01', '2026-12-31', $cerfa);
		}

		return $eDocumentFinal;

	}

	private function startDeclared(array $keeping): void {

		$this->keeping = $keeping;
		$this->restart();
		Declaration::model()->whereId('!=', NULL)->delete();

	}

	/** Une vente saisie après coup au journal : la banque, le produit et la taxe. */
	private function insertSale(string $date, float $amount, float $vatRate = 20.0): void {

		$values = [
			'financialYear' => \financialYear\FinancialYearLib::getByDate($date),
			'date' => $date,
			'occurredAt' => $date,
			'documentDate' => $date,
			'description' => 'Vente de légumes',
			'document' => 'VENTE-1512',
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'vatRate' => $vatRate,
			'vatRule' => \journal\Operation::VAT_STD_COLLECTED,
		];

		$eOperationSale = new \journal\Operation();

		// Hors build() : prepareOperations() lit un formulaire indexé, quand le cas pose une vente datée
		foreach([
			['512', round($amount * (1 + $vatRate / 100), 2), \journal\Operation::DEBIT],
			['701', $amount, \journal\Operation::CREDIT],
			[\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, round($amount * $vatRate / 100, 2), \journal\Operation::CREDIT],
		] as [$accountNumber, $total, $type]) {

			$isBank = ($accountNumber === '512');

			$eOperation = new \journal\Operation(($isBank ? ['vatRate' => 0.0, 'vatRule' => \journal\Operation::VAT_STD] : []) + $values + [
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'amount' => $total,
				'type' => $type,
				'operation' => $eOperationSale,
			]);

			\journal\Operation::model()->insert($eOperation);

			if($accountNumber === '701') {
				$eOperationSale = $eOperation;
			}

		}

	}

	/** Les déclarations que la pièce porte. */
	private function getTakeoverDeclarations(): array {

		return array_values(array_unique(\journal\Operation::model()
			->select(['vatDeclaration'])
			->whereId('>', $this->operationLast)
			->whereDocument('LIKE', '%'.\preaccounting\FecTakeoverLib::DOCUMENT_SUFFIX)
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => $eOperation['vatDeclaration']['id'] ?? NULL)));

	}

	private function getCaughtUp(string $from, string $to, string $cerfa = Declaration::CA3): array {
		return VatLib::getCaughtUp($this->structure(), VatLib::getSearchForPeriod($from, $to), CerfaLib::resolve($cerfa, 2027));
	}

	/** Les cases de la déclaration de la période, au centime. */
	private function read(string $from, string $to, string $cerfa = Declaration::CA3): array {

		$eDeclaration = new Declaration(['cerfa' => $cerfa, 'cerfaYear' => 2027, 'from' => $from, 'to' => $to, 'data' => ['0010' => 0], 'refundEvent' => NULL]);

		return VatLib::getVatDataDeclaration($this->structure(), \financialYear\FinancialYearLib::getByDate($from), VatLib::getSearchForPeriod($from, $to), precision: 2, eDeclaration: $eDeclaration);

	}

	/** La taxe due d'une lecture : les deux taux de la vente, moins la déduction. */
	private function getTax(array $data): float {
		return round((float)($data['0207'] ?? 0.0) + (float)($data['0105'] ?? 0.0) - (float)($data['0059'] ?? 0.0), 2);
	}

	/** Les bases et la taxe de chaque taux, et la déduction, qui ont bougé d'une lecture à l'autre. */
	private function getMoved(array $before, array $after): array {

		$moved = [];

		foreach(['0207-base', '0207', '0105-base', '0105', '0059'] as $field) {

			$difference = round((float)($after[$field] ?? 0.0) - (float)($before[$field] ?? 0.0), 2);

			if($difference !== 0.0) {
				$moved[$field] = $difference;
			}

		}

		return $moved;

	}

}
?>
