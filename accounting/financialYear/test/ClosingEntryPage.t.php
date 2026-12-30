<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le bouton de l'écran de clôture qui passe une écriture (`financialYear/index:doWriteReconciliationEntry`), joué par sa
 * page aux quatre régimes, pour les deux points qui se cochent pièce par pièce : les dettes et créances de l'exercice,
 * et les charges et produits constatés d'avance.
 *
 * Chaque cas propose deux factures d'achat, n'en coche qu'une et ajoute une ligne saisie à la main. Le groupe ne porte que
 * ces deux-là, relu en base avec ses comptes et ses montants, ainsi que ce que la clôture en retient pour l'exercice
 * suivant. Une écriture ordinaire de l'exercice ne bouge pas. Renvoyer l'écran sans rien de coché retire le groupe et ce
 * qu'il retenait ; le renvoyer encore est refusé. Un livre des recettes n'a aucun des deux points.
 *
 * Les lignes proposées, leurs prorata et les refus d'une ligne saisie sont dans `ClosingAccrualEntry` et
 * `ClosingDeferralEntry`, qui appellent les Lib.
 *
 * Lancement : dev/test package=financialYear file=ClosingEntryPage
 */
class ClosingEntryPageTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;

	private FinancialYear $eFinancialYearClosing;

	public function testAccrual(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->openYear($accountingMode, $hasVat);

			// Reçues après la clôture pour des services de décembre
			$period = ['periodStartDate' => $this->dayAfterEnd(-30), 'periodEndDate' => $this->dayAfterEnd(-1)];

			$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => $this->dayAfterEnd(6)] + $period);
			$this->createInvoicingIn(240.00, 20.0, ['date' => $this->dayAfterEnd(7)] + $period);

			$expected = $hasVat ?
				[
					'60700000 debit 100 '.$eInvoicing['number'],
					'44586000 debit 20 '.$eInvoicing['number'],
					'40800000 credit 120 '.$eInvoicing['number'],
					'41810000 debit 60 Prestation de décembre',
					'70600000 credit 50 Prestation de décembre',
					'44587000 credit 10 Prestation de décembre',
				] :
				[
					'60700000 debit 120 '.$eInvoicing['number'],
					'40800000 credit 120 '.$eInvoicing['number'],
					'41810000 debit 50 Prestation de décembre',
					'70600000 credit 50 Prestation de décembre',
				];

			$this->assertWriteThenRemove(
				$label,
				'accrual',
				[
					'candidate' => ['fnp-invoicing-'.$eInvoicing['id']],
					'manual' => [4 => '1'],
					'family' => [4 => 'fae'],
					'thirdParty' => [4 => (string)$this->getThirdParty()['id']],
					'document' => [4 => 'Prestation de décembre'],
					'accountNumber' => [4 => '706'],
					'amount' => [4 => '50'],
					'vat' => [4 => '10'],
				],
				$expected,
				[$eInvoicing['id']],
				'Reconciliation::noAccrualToWrite'
			);

		});

	}

	public function testDeferral(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->openYear($accountingMode, $hasVat);

			// 30 jours, dont 20 après la clôture : 66,67 € sur 100 € HT, 80 € sur 120 € pour qui ne déduit pas la TVA
			$period = ['periodStartDate' => $this->dayAfterEnd(-9), 'periodEndDate' => $this->dayAfterEnd(20)];

			$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => $this->dayAfterEnd(-10)] + $period);
			$this->createInvoicingIn(240.00, 20.0, ['date' => $this->dayAfterEnd(-8)] + $period);

			$eOperation = $this->createOperation('706', \journal\Operation::CREDIT, 300.00, 'FA-TEST-PCA');

			$part = $hasVat ? '66.67' : '80';

			$this->assertWriteThenRemove(
				$label,
				'deferral',
				[
					'candidate' => ['cca-invoicing-'.$eInvoicing['id']],
					'manual' => [3 => '1'],
					'family' => [3 => 'pca'],
					'operation' => [3 => (string)$eOperation['id']],
					'startDate' => [3 => $this->dayAfterEnd(-9)],
					'endDate' => [3 => $this->dayAfterEnd(30)],
					'amount' => [3 => '125.5'],
				],
				[
					'48600000 debit '.$part.' '.$eInvoicing['number'],
					'60700000 credit '.$part.' '.$eInvoicing['number'],
					'70600000 debit 125.5 FA-TEST-PCA',
					'48700000 credit 125.5 FA-TEST-PCA',
				],
				[
					'charge '.$part.' '.$this->dayAfterEnd(-9).' '.$this->dayAfterEnd(20),
					'product 125.5 '.$this->dayAfterEnd(-9).' '.$this->dayAfterEnd(30),
				],
				'Reconciliation::noDeferralToWrite'
			);

		});

	}

	/**
	 * Poste l'écran avec sa sélection, puis sans rien de coché, puis encore une fois.
	 *
	 * @param string[] $expected Les écritures du groupe : compte, sens, montant et pièce
	 * @param array $keptExpected Ce que la clôture retient pour l'exercice suivant (`getKept()`)
	 */
	private function assertWriteThenRemove(string $label, string $checkKey, array $selection, array $expected, array $keptExpected, string $failNothing): void {

		$this->createOperation('607', \journal\Operation::DEBIT, 33.33, 'ORDINAIRE');

		$others = $this->getOperationsOutside(NULL);

		$this->assertTrue(in_array('60700000 debit 33.33 ORDINAIRE', $others, TRUE), $label.' : l\'écriture ordinaire est au journal');

		// L'exercice est terminé : avant, l'écran n'est qu'une simulation, que la page refuse d'écrire
		$this->setClock('2027-01-15 10:00:00');

		$thrown = $this->post($checkKey, $selection);

		if($this->eFinancialYearClosing['accountingMode'] === FinancialYear::CASH_RECEIPTS) {

			$this->assertTrue(($thrown instanceof \NotExpectedAction and str_contains((string)$this->getRefusedText($thrown), 'acceptCheck')), $label.' : un livre des recettes n\'a pas ce point ('.$this->describeThrown($thrown).')');
			$this->assertEquals($others, $this->getOperationsOutside(NULL), $label.' : rien n\'est écrit');

			return;

		}

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' : l\'écriture est passée ('.$this->describeThrown($thrown).')');

		$hash = $this->getHash($checkKey);

		$this->assertEquals($expected, $this->getOperations($hash), $label.' : la facture cochée et la ligne saisie, sans la facture décochée');
		$this->assertEquals($others, $this->getOperationsOutside($hash), $label.' : aucune autre écriture de l\'exercice n\'a bougé');
		$this->assertEquals($keptExpected, $this->getKept($checkKey), $label.' : la clôture retient ce qui est au journal, rien d\'autre');

		$thrown = $this->post($checkKey, []);

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' : tout décocher passe ('.$this->describeThrown($thrown).')');
		$this->assertEquals([], $this->getOperations($hash), $label.' : le groupe est retiré');
		$this->assertEquals(NULL, $this->getHash($checkKey), $label.' : le point ne porte plus d\'écriture');
		$this->assertEquals([], $this->getKept($checkKey), $label.' : la clôture ne retient plus rien');
		$this->assertEquals($others, $this->getOperationsOutside(NULL), $label.' : l\'exercice a retrouvé ses écritures d\'avant');

		$thrown = $this->post($checkKey, []);

		$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has($failNothing)), $label.' : sans groupe ni case cochée, rien à passer ('.$this->describeThrown($thrown).')');

	}

	private function post(string $checkKey, array $selection): \Throwable {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get();

		return $this->replayPage('financialYear/index', 'doWriteReconciliationEntry', 'POST', $eUser, [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$this->eFinancialYearClosing['id'],
			'checkKey' => $checkKey,
		] + $selection);

	}

	/** Le régime posé pendant l'exercice, où le décor date ses pièces, et l'exercice relu sous lui. */
	private function openYear(string $accountingMode, bool $hasVat): void {

		$this->setClock('2026-12-20 10:00:00');
		$this->setRegime($accountingMode);

		// Sans build() : il refuse une réponse vide et un changement daté non confirmé, que ce décor ne pose pas.
		// L'assujettissement est mémorisé par la structure connectée, il s'écrit donc en base et sur elle.
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		$this->eFinancialYearClosing = $this->getFinancialYear();

	}

	/** Une écriture de l'exercice, datée de son premier jour, sous une pièce qui l'isole. */
	private function createOperation(string $accountNumber, string $type, float $amount, string $document): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'financialYear' => $this->eFinancialYearClosing['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
			// La lettre d'une saisie : sans elle, un hash tiré au sort finit une fois sur seize par celle des constatés d'avance
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'date' => $this->eFinancialYearClosing['startDate'],
			'paymentDate' => NULL,
			'description' => 'TEST '.$document,
			'document' => $document,
			'amount' => $amount,
			'type' => $type,
			'vatRate' => 0,
		]);

	}

	/** Le groupe que porte le point en base, NULL quand il n'en porte pas. */
	private function getHash(string $checkKey): ?string {

		$cReconciliation = Reconciliation::model()
			->select(['hash'])
			->whereFinancialYear($this->eFinancialYearClosing)
			->whereCheckKey($checkKey)
			->getCollection();

		$this->assertEquals(1, $cReconciliation->count(), 'une seule ligne porte le point '.$checkKey);

		return $cReconciliation->first()['hash'];

	}

	private function getOperations(string $hash): array {
		return $this->describe(\journal\Operation::model()->whereHash($hash));
	}

	private function getOperationsOutside(?string $hash): array {
		return $this->describe(\journal\Operation::model()->whereHash('!=', $hash, if: $hash !== NULL));
	}

	/** Les écritures de l'exercice que la requête retient, relues en base : compte, sens, montant et pièce. */
	private function describe(\journal\OperationModel $mOperation): array {

		return $mOperation
			->select(['accountLabel', 'type', 'amount', 'document'])
			->whereFinancialYear($this->eFinancialYearClosing)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => $eOperation['accountLabel'].' '.$eOperation['type'].' '.$eOperation['amount'].' '.$eOperation['document']);

	}

	/**
	 * Ce que la clôture retient avec le groupe, relu en base : les factures constatées d'un côté, les reports avec leur
	 * période de l'autre.
	 */
	private function getKept(string $checkKey): array {

		return match($checkKey) {

			'accrual' => Accrual::model()
				->select(['invoicing'])
				->whereFinancialYear($this->eFinancialYearClosing)
				->getCollection()
				->makeArray(fn(Accrual $eAccrual) => $eAccrual['invoicing']['id']),

			'deferral' => \journal\Deferral::model()
				->select(['type', 'amount', 'startDate', 'endDate'])
				->whereFinancialYear($this->eFinancialYearClosing)
				->sort(['id' => SORT_ASC])
				->getCollection()
				->makeArray(fn(\journal\Deferral $eDeferral) => $eDeferral['type'].' '.$eDeferral['amount'].' '.$eDeferral['startDate'].' '.$eDeferral['endDate']),

		};

	}

	private function dayAfterEnd(int $days): string {
		return date('Y-m-d', strtotime($this->eFinancialYearClosing['endDate'].' +'.$days.' days'));
	}

}
?>
