<?php
namespace financialYear;

/**
 * Une facture de décembre 2026 payée en janvier 2027 par un associé, 2026 et 2027 tenus en trésorerie. La saisie depuis le
 * justificatif est datée du paiement (`proof\WritingLib::applyPaidAt()`), et la facture était due au 31 décembre
 * (`ClosingAccrualLib::getUnsettledProofs()`) :
 * - enregistrée avant la clôture de 2026, elle y est constatée une fois, l'ouverture de 2027 contre-passe la constatation,
 *   et le paiement laisse une seule charge, une seule TVA déduite et le compte courant de l'associé ;
 * - enregistrée après l'ouverture de 2027, de même, depuis le journal comme depuis le justificatif ;
 * - laissée de côté par la clôture et enregistrée après l'ouverture, elle n'est une charge qu'en 2027 ;
 * - payée en décembre, elle n'est pas proposée à la clôture.
 *
 * Chaque cas est joué avec et sans TVA, sur un bien (TVA au 44586) et sur une prestation (44589). Le chemin est celui de
 * l'écran : `journal/operation:doCreate`, `financialYear/index:doWriteReconciliationEntry`, `doClose` et `doOpen`. Le
 * paiement par la banque est éprouvé par `OpeningSettledWarned::testNextAtCash()`.
 *
 * Lancement : dev/test package=financialYear file=ClosingInvoicePaidNextYear
 */
class ClosingInvoicePaidNextYearTest extends \proof\WritingOpenInvoiceFixtureTest {

	const DATE_INVOICE = '2026-12-20';
	const DATE_JANUARY = '2027-01-05';

	const GOODS = '602';
	const SERVICE = '6226';

	private \thirdParty\ThirdParty $eThirdParty;
	private \thirdParty\ThirdParty $eThirdPartyAssociate;

	public function testWrittenBeforeClosingGoodsWithVat(): void {
		$this->playBeforeClosing(TRUE, self::GOODS, '44586');
	}

	public function testWrittenBeforeClosingServiceWithVat(): void {
		$this->playBeforeClosing(TRUE, self::SERVICE, '44589');
	}

	public function testWrittenBeforeClosingWithoutVat(): void {
		$this->playBeforeClosing(FALSE, self::GOODS, NULL);
	}

	public function testWrittenAfterOpeningGoodsWithVat(): void {
		$this->playAfterOpening(TRUE, self::GOODS, '44586', isFromProof: FALSE);
	}

	public function testWrittenAfterOpeningServiceWithVat(): void {
		$this->playAfterOpening(TRUE, self::SERVICE, '44589', isFromProof: FALSE);
	}

	public function testWrittenAfterOpeningWithoutVat(): void {
		$this->playAfterOpening(FALSE, self::GOODS, NULL, isFromProof: FALSE);
	}

	/** Le même geste depuis le justificatif, que la constatation a rattaché à son groupe. */
	public function testWrittenAfterOpeningFromTheProof(): void {
		$this->playAfterOpening(TRUE, self::GOODS, '44586', isFromProof: TRUE);
	}

	/** Proposée et non retenue par la clôture : la charge est celle du paiement. */
	public function testLeftOutThenWrittenAfterOpening(): void {

		$this->start(TRUE);
		$eProof = $this->depositInvoice(TRUE);

		$this->setClock('2027-02-15 10:00:00');
		$this->assertEquals([$eProof['id']], array_values(array_column($this->getCandidates(), 'id')), 'la facture est proposée');

		$this->close([]);
		$this->open();

		$this->assertEquals([], $this->write($eProof, TRUE, self::GOODS, self::DATE_JANUARY), 'la saisie passe');

		$this->assertJournal(2026, [], 'rien dans 2026');
		$this->assertJournal(2027, [
			'2027-01-05 44566 debit 20.00',
			'2027-01-05 455 credit 120.00',
			'2027-01-05 602 debit 100.00',
		], 'le paiement seul');

	}

	/** Témoin : payée en décembre, la facture n'est pas due au 31 décembre. */
	public function testPaidInDecember(): void {

		$this->start(TRUE);
		$eProof = $this->depositInvoice(TRUE);
		$eProofDue = $this->depositInvoice(TRUE);

		$this->assertEquals([], $this->write($eProof, TRUE, self::GOODS, '2026-12-28'), 'la saisie passe');
		$this->setClock('2027-02-15 10:00:00');

		$this->assertEquals([$eProofDue['id']], array_values(array_column($this->getCandidates(), 'id')), 'seule la facture encore due est proposée');

		$this->close([]);
		$this->open();

		$this->assertJournal(2026, [
			'2026-12-28 44566 debit 20.00',
			'2026-12-28 455 credit 120.00',
			'2026-12-28 602 debit 100.00',
		], 'la facture est dans 2026, sans dette');
		$this->assertEquals([0.0, 0.0, -120.0], [$this->getBalance(2027, '6'), $this->getBalance(2027, '401'), $this->getBalance(2027, '455')], 'rien n\'est compté en 2027, et l\'associé reste créancier');

	}

	private function playBeforeClosing(bool $hasVat, string $charge, ?string $vatWaiting): void {

		$this->start($hasVat);
		$eProof = $this->depositInvoice($hasVat);

		$this->assertEquals([], $this->write($eProof, $hasVat, $charge, self::DATE_JANUARY), 'la saisie passe');
		$this->assertJournal(2026, [], 'rien dans 2026 avant la clôture');

		$this->setClock('2027-02-15 10:00:00');
		$this->close([$eProof], $charge);
		$this->assertAccrued($hasVat, $charge, $vatWaiting);

		$this->open();
		$this->assertOnce($hasVat, $charge, $vatWaiting);

	}

	private function playAfterOpening(bool $hasVat, string $charge, ?string $vatWaiting, bool $isFromProof): void {

		$this->start($hasVat);
		$eProof = $this->depositInvoice($hasVat);

		$this->setClock('2027-02-15 10:00:00');
		$this->close([$eProof], $charge);
		$this->assertAccrued($hasVat, $charge, $vatWaiting);

		$this->open();
		$this->assertJournal(2027, $this->getReversal($hasVat, $charge, $vatWaiting), 'l\'extourne seule, avant la saisie du paiement');
		$this->setClock('2027-02-16 10:00:00');

		$this->assertEquals([], $this->write($eProof, $hasVat, $charge, self::DATE_JANUARY, $isFromProof), 'la saisie passe');
		$this->assertOnce($hasVat, $charge, $vatWaiting);

	}

	/** Une seule dette au 31 décembre, du montant de la facture, et rien d'autre dans 2026. */
	private function assertAccrued(bool $hasVat, string $charge, ?string $vatWaiting): void {

		$this->assertJournal(2026, array_filter([
			'2026-12-31 401 credit 120.00',
			$hasVat ? '2026-12-31 '.$vatWaiting.' debit 20.00' : NULL,
			'2026-12-31 '.$charge.' debit '.($hasVat ? '100.00' : '120.00'),
		]), 'la clôture constate la facture une fois');

	}

	/** 2026 garde la charge, et 2027 la contre-passe puis enregistre le paiement. */
	private function assertOnce(bool $hasVat, string $charge, ?string $vatWaiting): void {

		$amount = $hasVat ? '100.00' : '120.00';

		$this->assertAccrued($hasVat, $charge, $vatWaiting);
		$this->assertJournal(2027, array_filter([
			...$this->getReversal($hasVat, $charge, $vatWaiting),
			$hasVat ? '2027-01-05 44566 debit 20.00' : NULL,
			'2027-01-05 455 credit 120.00',
			'2027-01-05 '.$charge.' debit '.$amount,
		]), 'l\'extourne, puis le paiement');

		$this->assertEquals([(float)$amount, 0.0], [$this->getBalance(2026, '6'), $this->getBalance(2027, '6')], 'la charge, en 2026 puis en 2027');
		$this->assertEquals([-120.0, 0.0], [$this->getBalance(2026, '401'), $this->getBalance(2027, '401')], 'la dette, au 31 décembre 2026 puis soldée');
		$this->assertEquals([0.0, -120.0], [$this->getBalance(2026, '455'), $this->getBalance(2027, '455')], 'le compte courant de l\'associé');
		$this->assertEquals([0.0, $hasVat ? 20.0 : 0.0], [$this->getBalance(2026, '44566'), $this->getBalance(2027, '44566')], 'la TVA déduite une fois, en 2027');
		$this->assertEquals([0.0, 0.0], [$this->getBalance(2027, '44586'), $this->getBalance(2027, '44589')], 'aucune TVA ne reste en attente');

		if($hasVat) {
			$this->assertEquals([20.0, 0.0, 0.0], $this->getCells(), 'la déclaration de janvier : déductible, omise et à reverser');
		}

	}

	private function getReversal(bool $hasVat, string $charge, ?string $vatWaiting): array {

		return array_filter([
			'2027-01-01 401 debit 120.00',
			$hasVat ? '2027-01-01 '.$vatWaiting.' credit 20.00' : NULL,
			'2027-01-01 '.$charge.' credit '.($hasVat ? '100.00' : '120.00'),
		]);

	}

	private function start(bool $hasVat): void {

		$this->setClock('2027-01-15 10:00:00');
		$this->connectAuthor();

		if($this->assertDecorPresent(\journal\Operation::model()->count() === 0, 'le journal du décor est vide') === FALSE) {
			throw new \Exception('le journal de F1 porte des écritures');
		}

		// Sans FinancialYearLib : le cas ne porte pas sur le changement de tenue
		foreach([2026, 2027] as $year) {
			FinancialYear::model()->whereId($this->getYear($year)['id'])->update(['accountingType' => FinancialYear::CASH, 'accountingMode' => FinancialYear::ACCOUNTING]);
		}

		FinancialYearLib::deleteCache($this->eStructure);
		$this->setStructureHasVat($hasVat);

		$this->eThirdParty = $this->createThirdPartyByName('Fournisseur '.uniqid());
		$this->eThirdPartyAssociate = $this->createThirdPartyByName('Associé '.uniqid());

	}

	private function getYear(int $year): FinancialYear {
		return FinancialYear::model()->select(FinancialYear::getSelection())->whereStartDate($year.'-01-01')->get();
	}

	/** Une facture de 120 € TTC à 20 %, ou sans taxe, déposée et lue. */
	private function depositInvoice(bool $hasVat): \proof\Proof {

		$eProof = $this->depositOk();
		$eProof['reading'] = \proof\Proof::READ;
		$eProof['nature'] = \proof\Proof::INVOICE;
		$eProof['direction'] = \proof\Proof::IN;
		$eProof['number'] = 'F-'.uniqid();
		$eProof['date'] = self::DATE_INVOICE;
		$eProof['amount'] = 120.0;
		$eProof['vatByRate'] = $hasVat ? [['rate' => 20, 'base' => 100.0, 'amount' => 20.0]] : [];
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $this->eThirdParty;

		// Sans build() : ce que la lecture écrit
		\proof\ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'date', 'amount', 'vatByRate', 'currency', 'thirdParty']);

		return $eProof;

	}

	/** La saisie par la page, payée par un associé : depuis le justificatif, ou au journal à son compte courant. */
	private function write(\proof\Proof $eProof, bool $hasVat, string $charge, string $paidAt, bool $isFromProof = TRUE): array {

		$eFinancialYear = \proof\WritingLib::getFinancialYearForJournal(\proof\WritingLib::getProof($eProof['id']), $this->getFinancialYear());

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => \proof\WritingLib::ASSOCIATE,
			'paidAt' => $paidAt,
			'associate' => [0 => (string)$this->eThirdPartyAssociate['id']],
			'financialYear' => (string)$eFinancialYear['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'date' => [0 => $paidAt, 1 => $paidAt],
			// La ligne du payeur est désactivée à l'écran : l'enregistrement crée son compte
			'accountNumber' => [1 => $charge],
			'accountLabel' => [1 => \account\AccountLabelLib::pad($charge)],
			'description' => [0 => 'Facture', 1 => 'Facture'],
			'document' => [0 => $eProof['number'], 1 => $eProof['number']],
			'thirdParty' => [1 => (string)$this->eThirdParty['id']],
			'type' => [0 => \journal\Operation::CREDIT, 1 => \journal\Operation::DEBIT],
			'amount' => [0 => '120', 1 => $hasVat ? '100' : '120'],
			'vatRate' => [0 => '0', 1 => $hasVat ? '20' : '0'],
			'vatValue' => [0 => '0', 1 => $hasVat ? '20' : '0'],
			'vatRule' => [0 => NULL, 1 => \journal\Operation::VAT_STD],
		];

		if($isFromProof === FALSE) {

			$eAccount = \account\AccountLib::getOrCreateAssociate($this->eThirdPartyAssociate, $eFinancialYear);

			unset($input['proof'], $input['paidBy'], $input['paidAt'], $input['associate']);

			$input['accountNumber'][0] = $eAccount['class'];
			$input['accountLabel'][0] = \account\AccountLabelLib::pad($eAccount['class']);
			$input['thirdParty'][0] = (string)$this->eThirdPartyAssociate['id'];

		}

		return $this->run('journal/operation', 'doCreate', $input);

	}

	/** Les justificatifs que la clôture de 2026 propose de constater. */
	private function getCandidates(): array {

		$eFinancialYear = $this->getYear(2026);
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		return array_filter(
			ClosingAccrualLib::getCandidates($eStructure, $eFinancialYear, \account\AccountLib::deferred($eStructure, $eFinancialYear)),
			fn(array $candidate) => $candidate['source'] === ClosingAccrualLib::SOURCE_PROOF
		);

	}

	/** Les factures retenues par la clôture de 2026, à ce compte de charge, puis la clôture. */
	private function close(array $proofs, string $charge = self::GOODS): void {

		$eFinancialYear = $this->getYear(2026);

		if($proofs !== []) {

			$candidates = $this->getCandidates();

			$this->assertEquals(array_map(fn(\proof\Proof $eProof) => [$eProof['id'], 120.0], $proofs), array_values(array_map(fn(array $candidate) => [$candidate['id'], $candidate['amountIncludingVat']], $candidates)), 'la facture est proposée une fois, pour son montant');

			$keys = array_column($candidates, 'key');

			$this->assertEquals([], $this->run('financialYear/index', 'doWriteReconciliationEntry', [
				'id' => (string)$eFinancialYear['id'],
				'checkKey' => ReconciliationLib::CHECK_ACCRUAL,
				'reference' => '',
				'candidate' => $keys,
				'accountNumber' => array_fill_keys($keys, $charge),
			]), 'la constatation est enregistrée');

		}

		$this->assertEquals([], $this->run('financialYear/index', 'doClose', ['id' => (string)$eFinancialYear['id']]), 'la clôture de 2026 passe');
		$this->assertTrue($this->getYear(2026)->isClosed(), '2026 est clos');

	}

	private function open(): void {

		$this->assertEquals([], $this->run('financialYear/index', 'doOpen', [
			'id' => (string)$this->getYear(2027)['id'],
			'journalCode' => [(string)\journal\JournalCodeLib::askReversable()['id']],
		]), 'l\'ouverture de 2027 passe');
		$this->assertTrue($this->getYear(2027)['openDate'] !== NULL, '2027 est ouvert');

	}

	/** Un geste de la page, et les refus qu'il lève. */
	private function run(string $page, string $action, array $input): array {

		$result = $this->runPage($action, 'POST', $input, $page);
		FinancialYearLib::deleteCache($this->eStructure);

		if($result instanceof \RedirectAction or $result instanceof \ReloadAction) {
			return [];
		}

		return $this->getFails($result) ?: [get_class($result)];

	}

	/** Les écritures de l'exercice hors à-nouveaux : date, compte, sens et montant. */
	private function assertJournal(int $year, array $expected, string $message): void {

		$lines = [];
		$isNamed = TRUE;

		foreach(\journal\Operation::model()
			->select(['date', 'accountLabel', 'type', 'amount', 'hash', 'thirdParty'])
			->whereFinancialYear($this->getYear($year))
			->getCollection() as $eOperation) {

			// Les à-nouveaux et l'extourne ont la même date : seule l'extourne porte la lettre des constatations
			if($this->isCarried($eOperation)) {
				continue;
			}

			if(str_starts_with($eOperation['accountLabel'], '401')) {
				$account = '401';
				$isNamed = ($isNamed and $eOperation['thirdParty']->is($this->eThirdParty));
			} else if(str_starts_with($eOperation['accountLabel'], '455')) {
				$account = '455';
				$isNamed = ($isNamed and $eOperation['thirdParty']->is($this->eThirdPartyAssociate));
			} else {
				$account = rtrim($eOperation['accountLabel'], '0');
			}

			$lines[] = $eOperation['date'].' '.$account.' '.$eOperation['type'].' '.number_format($eOperation['amount'], 2, '.', '');

		}

		sort($lines);
		sort($expected);

		$this->assertEquals($expected, $lines, $year.' : '.$message);
		$this->assertTrue($isNamed, $year.' : le 401 est au nom du fournisseur et le 455 au nom de l\'associé');

	}

	/** Les lignes 20, 21 et 15 de la déclaration de TVA de janvier 2027, au réel normal. */
	private function getCells(): array {

		// Par le modèle : le régime de TVA du décor, que la déclaration relit
		FinancialYear::model()->whereId($this->getYear(2027)['id'])->update(['vatSystem' => FinancialYear::REEL_NORMAL, 'vatFrequency' => FinancialYear::MONTHLY]);
		FinancialYearLib::deleteCache($this->eStructure);

		$fields = \vat\VatLib::getVatDataDeclaration(\structure\StructureLib::getById($this->eStructure['id']), $this->getYear(2027), \vat\VatLib::getSearchForPeriod('2027-01-01', '2027-01-31'));

		return array_map(fn(string $field) => (float)($fields[$field] ?? 0.0), ['0702', '0059', '0600']);

	}

	private function isCarried(\journal\Operation $eOperation): bool {

		$letters = \journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED;

		return (str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_RETAINED) and str_ends_with($eOperation['hash'], $letters) === FALSE);

	}

	/** Le solde des comptes de l'exercice, à-nouveaux compris, débit positif. */
	private function getBalance(int $year, string $class): float {

		$balance = 0.0;

		foreach(\journal\Operation::model()->select(['type', 'amount'])->whereFinancialYear($this->getYear($year))->whereAccountLabel('LIKE', $class.'%')->getCollection() as $eOperation) {
			$balance += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
		}

		return round($balance, 2);

	}

}
?>
