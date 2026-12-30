<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';

/**
 * Le tiers changé pour une écriture entière et le lettrage. Toutes les lettres de l'écriture partent, même quand le tiers
 * choisi est celui qu'elle a déjà, et le panneau annonce les écritures qui les perdent, celles que la sélection n'emporte pas
 * comprises.
 *
 * Le refus d'une facture dont la TVA est déjà déduite est éprouvé par `proof\AssociatePayerTest`.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=ThirdPartyLettering
 */
class ThirdPartyLetteringTest extends \account\AccountingTest {

	use JournalListFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const CUSTOMER = '411';
	const SUPPLIER = '401';

	/** Le rattachement seul fige la ligne : le refus ne lit pas la déclaration. */
	const DECLARATION = 999999999;

	public function testAnotherThirdPartyRemovesTheLetter(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

			$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
			$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
			$this->letter('AA', [$invoice, $payment]);

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';

			$this->assertEquals([], $this->changeThirdParty([$invoice], $eThirdPartyOther), $label.'le tiers se change');
			$this->assertEquals([NULL, NULL], $this->readLetters([$invoice, $payment]), $label.'la lettre part des deux côtés');
			$this->assertEquals([$eThirdPartyOther['id'], $eThirdParty['id']], $this->readThirdParties([$invoice, $payment]), $label.'le règlement garde son tiers');

		});

	}

	public function testTheSameThirdPartyRemovesTheLetter(): void {

		[$eThirdParty] = $this->createThirdParties();

		$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
		$this->letter('AA', [$invoice, $payment]);

		$this->assertEquals([], $this->changeThirdParty([$invoice], $eThirdParty), 'le même tiers se réenregistre');
		$this->assertEquals([NULL, NULL], $this->readLetters([$invoice, $payment]), 'la lettre part');

	}

	public function testTheThirdPartyRemovedRemovesTheLetter(): void {

		[$eThirdParty] = $this->createThirdParties();

		$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
		$this->letter('AA', [$invoice, $payment]);

		$this->assertEquals([], $this->changeThirdParty([$invoice], new \thirdParty\ThirdParty()), 'le tiers se retire');
		$this->assertEquals([NULL, NULL], $this->readLetters([$invoice, $payment]), 'la lettre part');

	}

	/** Les deux sont choisies : le panneau les compte, et ne nomme aucune écriture hors de la sélection. */
	public function testInvoiceAndPaymentMovedTogetherLoseTheLetter(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
		$this->letter('AA', [$invoice, $payment]);

		$this->assertEquals(2, $this->readAnnounced([$invoice, $payment]), 'les deux sont annoncées');
		$this->assertFalse(str_contains($this->body, 'pas sélectionné'), 'aucune hors de la sélection');
		$this->assertEquals([], $this->changeThirdParty([$invoice, $payment], $eThirdPartyOther), 'les deux passent au nouveau tiers');
		$this->assertEquals([NULL, NULL], $this->readLetters([$invoice, $payment]), 'la lettre part');

	}

	/** L'écriture porte une lettre au client choisi, et une autre au fournisseur. */
	public function testEveryLetterOfTheEntryLeaves(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		$offset = $this->createGroup([
			[self::CUSTOMER, -80.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]],
			[self::SUPPLIER, 80.0, NULL, NULL, ['thirdParty' => $eThirdPartyOther['id']]],
		]);
		$invoice = $this->createEntry(self::CUSTOMER, 80.0, $eThirdParty);
		$bill = $this->createEntry(self::SUPPLIER, -80.0, $eThirdPartyOther);

		$this->letter('AA', [$offset, $invoice], self::CUSTOMER);
		$this->letter('AB', [$offset, $bill], self::SUPPLIER);

		$this->assertEquals(3, $this->readAnnounced([$offset]), 'les écritures des deux lettres sont comptées, chacune une fois');
		$this->assertEquals([], $this->changeThirdParty([$offset], $eThirdParty), 'le tiers se change');
		$this->assertEquals([NULL, NULL], $this->readLetters([$invoice, $bill]), 'les deux lettres partent');

		$this->assertEquals(0, Operation::model()->whereHash($offset)->whereLettering('!=', NULL)->count(), 'et l\'écriture n\'en porte plus');

	}

	/** Le même numéro de lettre dans un autre exercice est une autre lettre. */
	public function testTheSameLetterOfAnotherYearStays(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
		$this->letter('AA', [$invoice, $payment]);

		$elsewhere = $this->createEntry(self::CUSTOMER, 10.0, $eThirdParty);
		$this->letter('AA', [$elsewhere]);

		// Sans le Lib, qui n'écrit pas dans un exercice clos : seul compte ici le numéro de lettre qu'il partage
		Operation::model()
			->whereHash($elsewhere)
			->update(['financialYear' => $this->financialYearByYear('2025')]);

		$this->assertEquals(2, $this->readAnnounced([$invoice]), 'l\'autre exercice n\'est pas compté');
		$this->assertEquals([], $this->changeThirdParty([$invoice], $eThirdPartyOther), 'le tiers se change');
		$this->assertEquals([NULL, NULL, 'AA'], $this->readLetters([$invoice, $payment, $elsewhere]), 'la lettre de l\'autre exercice reste');

	}

	/** Une lettre réunit une facture et deux règlements, et la sélection n'emporte que la facture. */
	public function testThePanelAnnouncesWhatLeaves(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$payments = [$this->createEntry(self::CUSTOMER, -50.0, $eThirdParty), $this->createEntry(self::CUSTOMER, -70.0, $eThirdParty)];
		$free = $this->createEntry(self::CUSTOMER, 30.0, $eThirdParty);
		$this->letter('AA', [$invoice, ...$payments]);

		$this->assertEquals(0, $this->readAnnounced([$free]), 'une écriture sans lettre n\'annonce rien');
		$this->assertEquals(0, $this->readAnnounced([$invoice], 'description'), 'un libellé non plus');
		$this->assertEquals(3, $this->readAnnounced([$invoice, $free]), 'les deux règlements hors de la sélection sont comptés');
		$this->assertTrue(str_contains($this->body, '2 écritures que vous n\'avez pas sélectionnées peuvent perdre leur lettrage.'), 'et nommés à part');

		$this->assertEquals([], $this->changeThirdParty([$invoice, $free], $eThirdPartyOther), 'le tiers se change');
		$this->assertEquals([NULL, NULL, NULL], $this->readLetters([$invoice, ...$payments]), 'les trois écritures annoncées perdent leur lettre');

	}

	/** Un règlement de 200 € paie deux factures, une lettre par facture. Son tiers se corrige avec celui de la première. */
	public function testTheSecondInvoiceOfASettlementIsAnnounced(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		$first = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$second = $this->createEntry(self::CUSTOMER, 80.0, $eThirdParty);
		$settlement = $this->createGroup([
			[self::CUSTOMER, -120.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]],
			[self::CUSTOMER, -80.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]],
			['512', 200.0],
		]);

		foreach(['AA' => [$first, 120.0], 'AB' => [$second, 80.0]] as $lettering => [$invoice, $amount]) {
			Operation::model()
				->whereHash('IN', [$invoice, $settlement])
				->whereAccountLabel('LIKE', self::CUSTOMER.'%')
				->whereAmount($amount)
				->update(['lettering' => $lettering, 'letteredAt' => self::DATE]);
		}

		$this->assertEquals(3, $this->readAnnounced([$first, $settlement]), 'les trois écritures perdent une lettre');
		$this->assertTrue(str_contains($this->body, 'Une écriture que vous n\'avez pas sélectionnée peut perdre son lettrage.'), 'le panneau nomme à part la seconde facture');

		$this->assertEquals([], $this->changeThirdParty([$first, $settlement], $eThirdPartyOther), 'le tiers se change');
		$this->assertEquals([NULL, NULL], $this->readLetters([$first, $second]), 'les deux factures perdent leur lettre');
		$this->assertEquals(0, Operation::model()->whereHash($settlement)->whereLettering('!=', NULL)->count(), 'le règlement les deux');

	}

	/** Une lettre posée entre l'ouverture du panneau et l'envoi part aussi. */
	public function testALetterPutAfterThePanelLeavesToo(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
		$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);

		$this->assertEquals(0, $this->readAnnounced([$invoice]), 'le panneau s\'ouvre sur une écriture sans lettre');

		$this->letter('AA', [$invoice, $payment]);

		$this->assertEquals([], $this->changeThirdParty([$invoice], $eThirdPartyOther), 'le tiers se change');
		$this->assertEquals([NULL, NULL], $this->readLetters([$invoice, $payment]), 'la lettre part');

	}

	/**
	 * L'écriture lue par la page est figée avant l'écriture du tiers : par une validation, par une déclaration de TVA ou par la
	 * clôture. L'attente du verrou par une seconde connexion ne se voit pas ici, seul le jugement qui la suit est éprouvé.
	 */
	public function testAnEntryFrozenAfterThePageReadIsNotChanged(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		foreach([
			'validée' => fn(string $hash) => Operation::model()->whereHash($hash)->update(['number' => 1]),
			'déclarée en TVA' => fn(string $hash) => Operation::model()->whereHash($hash)->update(['vatDeclaration' => self::DECLARATION]),
			'supprimée' => fn(string $hash) => Operation::model()->whereHash($hash)->delete(),
			'd\'un exercice clos' => fn(string $hash) => $this->setStatus(\financialYear\FinancialYear::CLOSE),
		] as $label => $freeze) {

			foreach(['thirdParty' => (string)$eThirdPartyOther['id'], 'description' => 'Libellé changé'] as $property => $value) {

				$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
				$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
				$this->letter('AA', [$invoice, $payment]);

				$cOperation = OperationLib::getByHashes([$invoice]);

				// Sans le Lib : la validation, la suppression et la clôture d'une autre session, réduites à ce qu'elles laissent en base
				$freeze($invoice);

				$fails = [];

				try {
					OperationLib::updateByHash($cOperation, [$property], [$property => $value]);
				} catch(\FailAction $e) {
					$fails = array_column($e->getFailWatch()->get(), 1);
				}

				$this->assertEquals(['Operation::changed'], $fails, $label.', '.$property.' : la modification est refusée');
				$this->assertEquals(['AA'], $this->readLetters([$payment]), $label.', '.$property.' : la lettre reste');
				$this->assertEquals(0, Operation::model()->whereHash($invoice)->where('thirdParty = '.$eThirdPartyOther['id'].' OR description = "Libellé changé"')->count(), $label.', '.$property.' : l\'écriture n\'a pas changé');

				$this->setStatus(\financialYear\FinancialYear::OPEN);
				Operation::model()->whereHash('IN', [$invoice, $payment])->delete();

			}

		}

	}

	/** Une ligne remplacée par un autre geste depuis la lecture de la page : l'écriture n'est pas figée, et la modification est refusée. */
	public function testAnEntryWhoseLinesWereReplacedIsNotChanged(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		foreach([
			'modifiée depuis sa fiche' => fn(string $hash) => $this->replaceVatLine($hash),
			'dissociée de l\'opération bancaire' => fn(string $hash) => OperationLib::unlinkCashflow($this->linkCashflow($hash), 'dissociate'),
			'regroupée avec sa contrepartie' => fn(string $hash) => $this->merge($hash),
		] as $label => $replace) {

			$hash = $this->createGroup([['607', 100.0, NULL, NULL, ['vatRule' => Operation::VAT_STD_DEDUCTIBLE, 'vatRate' => 20.0]], ['44566', 20.0], ['512', -120.0]]);

			$eOperationTaxed = Operation::model()->select('id')->whereHash($hash)->whereAccountNumber('607')->get();
			Operation::model()->whereHash($hash)->whereAccountNumber('44566')->update(['operation' => $eOperationTaxed]);

			if($label === 'dissociée de l\'opération bancaire') {
				$this->linkCashflow($hash);
			}

			// Le regroupement réunit les deux moitiés d'une écriture, dont aucune n'est équilibrée
			if($label === 'regroupée avec sa contrepartie') {
				Operation::model()->whereHash($hash)->whereAccountNumber('512')->delete();
			}

			$cOperation = OperationLib::getByHashes([$hash]);

			$replace($hash);

			$after = $this->readYear();
			$fails = [];

			try {
				OperationLib::updateByHash($cOperation, ['description'], ['description' => 'Libellé changé']);
			} catch(\FailAction $e) {
				$fails = array_column($e->getFailWatch()->get(), 1);
			}

			$this->assertEquals(['Operation::changed'], $fails, $label.' : la modification est refusée');
			$this->assertEquals($after, $this->readYear(), $label.' : rien n\'est écrit');

			Operation::model()->whereFinancialYear($this->eFinancialYear)->delete();

		}

	}

	/** Le panneau et son envoi, sous chaque niveau de droit de la comptabilité. */
	public function testThePanelUnderEachRole(): void {

		[$eThirdParty, $eThirdPartyOther] = $this->createThirdParties();

		foreach([\structure\Role::DENIED => FALSE, \structure\Role::LIMITED => FALSE, \structure\Role::FULL => TRUE] as $role => $isWritten) {

			$invoice = $this->createEntry(self::CUSTOMER, 120.0, $eThirdParty);
			$payment = $this->createEntry(self::CUSTOMER, -120.0, $eThirdParty);
			$this->letter('AA', [$invoice, $payment]);

			$this->setMembers($this->getUser(), [self::STRUCTURE => $role]);

			try {

				$thrown = $this->replayPage('journal/operation', 'updatePropertyCollection', 'GET', $this->getUser(), [
					'structure' => (string)self::STRUCTURE,
					'financialYear' => (string)$this->eFinancialYear['id'],
					'ids' => $this->readIds([$invoice]),
					'property' => ['thirdParty'],
				]);

				$this->assertEquals($isWritten, $thrown instanceof \ViewAction, $role.' : le panneau');
				$this->assertEquals($isWritten, $this->changeThirdParty([$invoice], $eThirdPartyOther) === [], $role.' : l\'envoi');

			} finally {
				\structure\MemberLib::clearCache();
			}

			$this->assertEquals($isWritten ? [NULL, NULL] : ['AA', 'AA'], $this->readLetters([$invoice, $payment]), $role.' : les lettres');
			$this->assertEquals([$isWritten ? $eThirdPartyOther['id'] : $eThirdParty['id']], $this->readThirdParties([$invoice]), $role.' : le tiers');

			Operation::model()->whereHash('IN', [$invoice, $payment])->delete();

		}

	}

	/** Toutes les lignes de l'exercice, dans l'ordre. */
	private function readYear(): array {

		return Operation::model()
			->select(['id', 'hash', 'accountNumber', 'amount', 'description', 'lettering'])
			->whereFinancialYear($this->eFinancialYear)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Operation $eOperation) => [$eOperation['id'], $eOperation['hash'], $eOperation['accountNumber'], $eOperation['amount'], $eOperation['description'], $eOperation['lettering']]);

	}

	/** Ce que « Modifier » laisse : la ligne de TVA retirée puis recréée. */
	private function replaceVatLine(string $hash): void {

		$input = ['structure' => (string)self::STRUCTURE, 'financialYear' => (string)$this->eFinancialYear['id'], 'hash' => $hash];

		foreach(OperationLib::getByHash($hash) as $eOperation) {

			if($eOperation['accountNumber'] === '44566') {
				continue;
			}

			$isTaxed = ($eOperation['accountNumber'] === '607');

			$input['journalCode'] = (string)$eOperation['journalCode']['id'];
			$input['vatRule'][] = $isTaxed ? Operation::VAT_STD : Operation::VAT_HC;
			$input['vatRate'][] = $isTaxed ? '20' : '0';
			$input['vatValue'][] = $isTaxed ? '20' : '0';
			$input['thirdParty'][] = '';

			foreach(['id', 'date', 'accountNumber', 'accountLabel', 'description', 'document', 'type', 'amount'] as $property) {
				$input[$property][] = (string)$eOperation[$property];
			}

		}

		$thrown = $this->replayPage('journal/operation', 'doUpdate', 'POST', $this->getUser(), $input);

		$this->assertFalse($thrown instanceof \FailAction, 'l\'autre personne modifie l\'écriture ('.$this->describeThrown($thrown).')');

	}

	/** L'opération bancaire de la ligne de banque, posée au premier appel. */
	private function linkCashflow(string $hash): \bank\Cashflow {

		$eOperationCashflow = OperationCashflow::model()->select('cashflow')->whereHash($hash)->get();

		if($eOperationCashflow->notEmpty()) {
			return \bank\CashflowLib::getById($eOperationCashflow['cashflow']['id']);
		}

		$eBankAccount = \bank\BankFixtureTest::createBankAccount();

		$eCashflow = new \bank\Cashflow([
			'date' => self::DATE,
			'type' => \bank\Cashflow::DEBIT,
			'amount' => -120.0,
			'memo' => 'PRELEVEMENT',
			'account' => $eBankAccount,
			'import' => \bank\BankFixtureTest::createImport($eBankAccount),
			'status' => \bank\Cashflow::ALLOCATED,
		]);

		\bank\CashflowLib::create($eCashflow);

		foreach(Operation::model()->select(['id', 'hash'])->whereHash($hash)->getCollection() as $eOperation) {
			OperationCashflowLib::create(new OperationCashflow(['operation' => $eOperation, 'cashflow' => $eCashflow, 'hash' => $hash]));
		}

		return $eCashflow;

	}

	private function merge(string $hash): void {

		$cOperation = OperationLib::getByHashes([$hash, $this->createGroup([['512', -120.0]])]);

		OperationMergeLib::merge($cOperation, new JournalCode(), OperationMergeLib::getFingerprint($cOperation, OperationMergeDateLib::getChange($cOperation)));

	}

	/** @return \thirdParty\ThirdParty[] */
	private function createThirdParties(): array {
		return [HistoryFixtureTest::thirdParty('Premier tiers '.uniqid()), HistoryFixtureTest::thirdParty('Second tiers '.uniqid())];
	}

	private function createEntry(string $class, float $amount, \thirdParty\ThirdParty $eThirdParty): string {
		return $this->createGroup([[$class, $amount, NULL, NULL, ['thirdParty' => $eThirdParty['id']]]]);
	}

	/** Sans le Lib, qui refuse de lettrer deux comptes : c'est ce que pose l'import d'un FEC. */
	private function letter(string $lettering, array $hashes, string $class = self::CUSTOMER): void {

		Operation::model()
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', $class.'%')
			->update(['lettering' => $lettering, 'letteredAt' => self::DATE]);

	}

	/** La lettre de la première ligne de chaque écriture. */
	private function readLetters(array $hashes): array {
		return array_map(fn(string $hash) => $this->readFirst($hash)['lettering'], $hashes);
	}

	private function readThirdParties(array $hashes): array {
		return array_map(fn(string $hash) => $this->readFirst($hash)['thirdParty']['id'], $hashes);
	}

	private function readFirst(string $hash): Operation {

		return Operation::model()
			->select(['id', 'document', 'lettering', 'thirdParty'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->get();

	}

	private function readIds(array $hashes): array {
		return array_map(fn(string $hash) => (string)$this->readFirst($hash)['id'], $hashes);
	}

	/** Les refus de l'enregistrement par la page, qui reçoit une ligne par écriture. */
	private function changeThirdParty(array $hashes, \thirdParty\ThirdParty $eThirdParty): array {

		$thrown = $this->replayPage('journal/operation', 'doUpdateProperty', 'POST', $this->getUser(), [
			'structure' => (string)self::STRUCTURE,
			'financialYear' => (string)$this->eFinancialYear['id'],
			'ids' => $this->readIds($hashes),
			'property' => ['thirdParty'],
			'thirdParty' => $eThirdParty->empty() ? '' : (string)$eThirdParty['id'],
		]);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		return ($thrown instanceof \ReloadAction) ? [] : [$this->describeThrown($thrown)];

	}

	/** Le dernier panneau ouvert. */
	private string $body = '';

	/** Le nombre d'écritures que le panneau annonce, 0 quand il n'annonce rien. */
	private function readAnnounced(array $hashes, string $property = 'thirdParty'): int {

		$thrown = $this->replayPage('journal/operation', 'updatePropertyCollection', 'GET', $this->getUser(), [
			'structure' => (string)self::STRUCTURE,
			'financialYear' => (string)$this->eFinancialYear['id'],
			'ids' => $this->readIds($hashes),
			'property' => [$property],
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau s\'ouvre ('.$this->describeThrown($thrown).')') === FALSE) {
			return -1;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		// Par la vue, qui doit passer le compte à l'écran
		$view = $this->getView('journal/operation', 'updatePropertyCollection');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		$this->assertEquals($data->unlettered['nHash'] > 0, str_contains($panel->body, 'jusqu\'à '.$data->unlettered['nHash'].' écritures ne seront plus lettrées'), 'le panneau dit le nombre que la page a compté');

		$this->body = $panel->body;

		return $data->unlettered['nHash'];

	}

}
