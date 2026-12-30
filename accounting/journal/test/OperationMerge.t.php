<?php
namespace journal;

/**
 * Regrouper deux groupes d'écritures déséquilibrés qui correspondent à la même opération : un seul groupe reste, équilibré,
 * et aucune ligne ne change de compte, de montant, de pièce, de libellé ni de tiers. Le solde de chaque compte et la TVA
 * à déclarer sont les mêmes avant et après, le groupe prend un seul numéro à la validation, et son écriture est
 * équilibrée dans le FEC. Les refus sont dans `OperationMergeRefused.t.php`.
 *
 * Les gestes passent par la page, ouverte puis envoyée.
 *
 * Décor : F5, un exercice posé à une année lointaine, en trésorerie puis à l'engagement, assujetti ou non.
 *
 * Lancement : dev/test package=journal file=OperationMerge
 */
class OperationMergeTest extends OperationMergeFixtureTest {

	public function testTwoGroupsBecomeOneEntry(): void {

		$this->eachAccounting(function(string $label, bool $isCash) {

			$eThirdPartyPurchase = $this->createThirdPartyByName('Fournisseur du regroupement '.uniqid());
			$eThirdPartyPayment = $this->createThirdPartyByName('Payeur du regroupement '.uniqid());
			$eMethod = $this->getMethod();
			$eMethodKept = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH);

			$purchase = $this->createGroup([
				['601', 100.0, ['document' => 'FA-1', 'documentDate' => self::YEAR.'-03-02', 'description' => 'Facture de filets', 'thirdParty' => $eThirdPartyPurchase['id'], 'vatRate' => 20.0]],
				['44566', 20.0, ['document' => 'FA-1', 'paymentDate' => self::YEAR.'-03-09', 'paymentMethod' => $eMethodKept['id']]],
			]);

			$payment = $this->createGroup([
				['512', -120.0, ['document' => 'CHQ-7', 'description' => 'Règlement des filets', 'thirdParty' => $eThirdPartyPayment['id'], 'paymentDate' => self::YEAR.'-03-12', 'paymentMethod' => $eMethod['id']]],
			]);

			$neighbour = $this->createGroup([['601', 33.0], ['512', -33.0]]);
			$undated = [$this->createGroup([['601', 34.0]]), $this->createGroup([['512', -34.0]])];

			[$first, $second] = [$this->readRows($purchase), $this->readRows($payment)];
			$neighbourBefore = $this->readRows($neighbour);

			$hash = $this->mergeOk($label, [$purchase, $payment]);

			$this->assertEquals('w', substr($hash, -1), $label.'sans opération bancaire, une saisie');
			$this->assertEquals($neighbourBefore, $this->readRows($neighbour), $label.'l\'écriture voisine ne change pas');

			$after = array_values($this->readRows($hash));

			$this->assertEquals($isCash ? self::YEAR.'-03-12' : NULL, $after[0]['paymentDate'], $label.'la date de règlement manquante vient de la banque, en trésorerie seulement');
			$this->assertEquals(self::YEAR.'-03-09', $after[1]['paymentDate'], $label.'une date de règlement déjà posée ne change pas');
			$this->assertEquals([$isCash ? $eMethod['id'] : NULL, $eMethodKept['id'], $eMethod['id']], array_column($after, 'paymentMethod'), $label.'et le moyen de paiement de même');

			$eLog = \securing\Log::model()
				->select(['id', 'data'])
				->whereEvent(\securing\LogSetting::EVENT_OPERATION_MERGE)
				->sort(['id' => SORT_DESC])
				->get();

			$this->assertEquals($hash, $eLog['data']['hash'], $label.'le journal des événements nomme le groupe réuni');
			$this->assertEquals([$purchase => array_keys($first), $payment => array_keys($second)], array_column($eLog['data']['operations'], 'ids', 'hash'), $label.'et garde les deux groupes d\'avant');

			// Une ligne de banque sans date de règlement : la sienne, celle de l'écriture
			$this->setRows($undated[1], ['paymentDate' => NULL]);

			$paymentDates = array_column($this->readRows($this->mergeOk($label.'banque sans date de règlement, ', $undated)), 'paymentDate');

			$this->assertEquals($isCash ? [self::DATE, self::DATE] : [NULL, NULL], $paymentDates, $label.'la date de l\'écriture de banque sert de date de règlement, en trésorerie seulement');

			$this->assertNumbered($label);

		});

	}

	/** Un à-nouveau saisi à la main en deux fois, tout entier au journal de bilan. */
	public function testAnOpeningEnteredInTwoParts(): void {

		$this->eachAccounting(function(string $label) {

			$bank = $this->createGroup([['512', 12148.08]], journal: JournalSetting::JOURNAL_CODE_OD_BILAN, date: self::YEAR.'-01-01');
			$owner = $this->createGroup([['108', -12148.08]], journal: JournalSetting::JOURNAL_CODE_OD_BILAN, date: self::YEAR.'-01-01');

			$this->setRows($bank, ['isOpening' => TRUE]);
			$this->setRows($owner, ['isOpening' => TRUE]);

			$hash = $this->mergeOk($label, [$bank, $owner]);

			$this->assertEquals([TRUE, TRUE], array_column($this->readRows($hash), 'isOpening'), $label.'le groupe reste un à-nouveau');

			$this->assertNumbered($label);

		});

	}

	public function testTheBankOperationKeepsItsEntry(): void {

		$this->eachAccounting(function(string $label, bool $isCash) {

			foreach($isCash ? ['dissociate', 'delete'] : ['delete'] as $action) {

				$eCashflow = $this->createLinkedCashflow(-171.0);
				$bank = $this->createGroup([['512', -171.0]], JournalSetting::HASH_LETTER_CASHFLOW);
				$this->linkCashflow($eCashflow, $bank);

				$purchase = $this->createGroup([['601', 171.0]]);
				$purchaseId = array_key_first($this->readRows($purchase));

				$hash = $this->mergeOk($label.$action.', ', [$purchase, $bank]);

				$this->assertEquals('a', substr($hash, -1), $label.'la lettre d\'un groupe rattaché à la banque');

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

				$this->assertEquals([$hash, $hash], $eCashflow['cOperationCashflow']->getColumn('hash'), $label.'les deux lignes sont liées à l\'opération');
				$this->assertEquals(0.0, $eCashflow->getReconciliationMissing(), $label.'il ne manque toujours rien à l\'opération');
				$this->assertEquals(2, OperationLib::getOperationsForUnlink($eCashflow)->count(), $label.'l\'écran de l\'opération annonce les deux écritures');

				OperationLib::unlinkCashflow($eCashflow, $action);

				$this->assertEquals(0, Operation::model()->whereHash($hash)->count(), $label.$action.' : le groupe est défait');
				$this->assertEquals($action === 'dissociate', Operation::model()->whereId($purchaseId)->exists(), $label.$action.' : l\'achat reste s\'il est dissocié, et part avec l\'écriture supprimée');
				$this->assertEquals(0, Operation::model()->whereFinancialYear($this->eFinancialYear)->whereAccountLabel('LIKE', '512%')->count(), $label.$action.' : la ligne de banque est partie');
				$this->assertEquals(\bank\Cashflow::WAITING, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.$action.' : l\'opération attend de nouveau');

				$this->removePieces();

			}

			// L'opération d'une autre banque a sa ligne dans l'autre groupe : elle ne passe pas à celle-ci
			$eCashflow = $this->createLinkedCashflow(-100.0);
			$bank = $this->createGroup([['512', -100.0], ['601', 90.0]], JournalSetting::HASH_LETTER_CASHFLOW);
			$this->linkCashflow($eCashflow, $bank);
			$other = $this->createGroup([['601', 60.0], ['512', -50.0]]);

			$this->mergeOk($label.'deux lignes de banque, ', [$bank, $other]);

			$this->assertEquals(0.0, \bank\CashflowLib::getById($eCashflow['id'])->getReconciliationMissing(), $label.'une seconde ligne de banque ne compte pas dans l\'opération');

			$this->assertNumbered($label);

		});

	}

	/**
	 * Un virement entre deux banques saisi en deux groupes, à l'engagement : chaque opération bancaire prend sa ligne,
	 * que le regroupement passe avant les deux liens, entre les deux ou dans l'autre sens. L'écran dit ensuite que
	 * l'écriture est rattachée, et non saisie depuis l'opération.
	 */
	public function testATransferBetweenTwoBanks(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createYear($hasVat, \financialYear\FinancialYear::ACCRUAL);

			foreach([['émis', NULL, 'reçu'], ['reçu', NULL, 'émis'], [NULL, 'émis', 'reçu']] as $steps) {

				$label = implode(', ', array_map(fn(?string $step) => $step ?? 'regrouper', $steps)).($hasVat ? ', assujettie' : ', non assujettie').' : ';

				$groups = [
					'émis' => $this->createGroup([['512', -171.0]]),
					'reçu' => $this->createGroup([['512', 171.0, ['accountLabel' => \account\AccountLabelLib::pad('5121')]]]),
				];

				$cashflows = [
					'émis' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -171.0, 'Virement émis', self::DATE),
					'reçu' => $this->createBankCashflow(\bank\Cashflow::CREDIT, 171.0, 'Virement reçu', self::DATE),
				];

				// Sans l'import, qui pose le compte du relevé
				\bank\Cashflow::model()->whereId($cashflows['reçu'])->update(['account' => $this->getSecondBankAccount()]);

				$hash = NULL;

				foreach($steps as $step) {

					if($step === NULL) {
						$hash = $this->mergeOk($label, array_values($groups));
					} else {
						\bank\CashflowLib::link(\bank\CashflowLib::getById($cashflows[$step]['id']), OperationLib::getByHash($hash ?? $groups[$step])->first(), 'operation');
					}

				}

				$this->assertEquals('w', substr($hash, -1), $label.'le groupe garde la lettre d\'une saisie');
				$this->assertEquals(2, Operation::model()->whereHash($hash)->count(), $label.'aucune ligne de banque de plus');

				foreach($cashflows as $name => $eCashflow) {

					$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

					$this->assertEquals([\bank\Cashflow::ALLOCATED, [$hash]], [$eCashflow['status'], $eCashflow['cOperationCashflow']->getColumn('hash')], $label.$name.' : l\'opération a sa ligne');

					$screen = $this->readCashflowScreen($eCashflow);

					$this->assertTrue(str_contains($screen, 'Écriture rattachée'), $label.$name.' : l\'écran dit que l\'écriture est rattachée');
					$this->assertFalse(str_contains($screen, 'Saisies sur l\'opération bancaire'), $label.$name.' : et non saisie depuis l\'opération');

				}

				$this->removePieces();

			}

		}

	}

	/** L'opération bancaire et les écritures ont été lues avant un regroupement : le geste ne s'écrit pas sur l'ancien groupe. */
	public function testAReadingFromBeforeTheMergeIsRefused(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createYear($hasVat, \financialYear\FinancialYear::CASH);

			foreach(['dissociate', 'delete', 'attach'] as $gesture) {

				$label = $gesture.($hasVat ? ', assujettie' : ', non assujettie').' : ';

				$eCashflow = ($gesture === 'attach') ? $this->createBankCashflow(\bank\Cashflow::DEBIT, -171.0, 'Débit du décor', self::DATE) : $this->createLinkedCashflow(-171.0);
				$groups = [$this->createGroup([['601', 171.0]]), $this->createGroup([['512', -171.0]], ($gesture === 'attach') ? JournalSetting::HASH_LETTER_WRITE : JournalSetting::HASH_LETTER_CASHFLOW)];

				if($gesture !== 'attach') {
					$this->linkCashflow($eCashflow, $groups[1]);
				}

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);
				$cOperation = OperationLib::getByHash($groups[0]);

				$hash = $this->mergeOk($label, $groups);

				$before = [$this->readRows($hash), \bank\CashflowLib::getById($eCashflow['id'])['cOperationCashflow']->getColumn('hash')];

				$fails = [];

				try {

					if($gesture === 'attach') {
						\bank\CashflowLib::attach($eCashflow, $cOperation, new \thirdParty\ThirdParty());
					} else {
						OperationLib::unlinkCashflow($eCashflow, $gesture);
					}

				} catch(\FailAction $action) {
					$fails = array_column($action->getFailWatch()->get(), 1);
				}

				$this->assertEquals(['Operation::changed'], $fails, $label.'le geste est refusé');
				$this->assertEquals($before, [$this->readRows($hash), \bank\CashflowLib::getById($eCashflow['id'])['cOperationCashflow']->getColumn('hash')], $label.'le groupe et ses liens ne changent pas');
				$this->assertEquals($eCashflow['status'], \bank\Cashflow::model()->whereId($eCashflow)->getValue('status'), $label.'ni l\'état de l\'opération');
				$this->checkTransaction();

				$this->removePieces();

			}

		}

	}

	/** Un groupe réglé par deux opérations bancaires, lues ensemble : la seconde n'a plus rien à dissocier, et n'est pas refusée. */
	public function testTwoBankOperationsOfTheSameEntry(): void {

		$this->createYear(TRUE, \financialYear\FinancialYear::CASH);

		foreach(['dissociate', 'delete'] as $gesture) {

			$cashflows = [$this->createLinkedCashflow(-100.0), $this->createLinkedCashflow(-71.0)];
			$hash = $this->createGroup([['601', 171.0], ['512', -100.0], ['512', -71.0]], JournalSetting::HASH_LETTER_CASHFLOW);
			$cOperation = OperationLib::getByHash($hash);

			foreach($cashflows as $eCashflow) {
				$this->linkCashflow($eCashflow, $hash);
			}

			$read = array_map(fn(\bank\Cashflow $eCashflow) => \bank\CashflowLib::getById($eCashflow['id']), $cashflows);

			foreach($read as $eCashflow) {
				OperationLib::unlinkCashflow($eCashflow, $gesture);
			}

			$this->assertEquals([\bank\Cashflow::WAITING], array_unique(array_map(fn(\bank\Cashflow $eCashflow) => \bank\Cashflow::model()->whereId($eCashflow)->getValue('status'), $cashflows)), $gesture.' : les deux opérations attendent leur écriture');
			$this->assertEquals(($gesture === 'delete') ? 0 : 1, Operation::model()->whereId('IN', $cOperation->getIds())->count(), $gesture.' : les lignes de banque sont retirées');

			$this->checkTransaction();
			$this->removePieces();

		}

	}

	/** Le justificatif, sa proposition et la marque « justificatif manquant » n'existent qu'une fois par groupe. */
	public function testProofsFollowTheEntry(): void {

		$this->eachAccounting(function(string $label) {

			$eProofBoth = $this->depositOk(name: 'commun.pdf');
			$eProofFirst = $this->depositOk(name: 'premier.pdf');
			$eProofSuggested = $this->depositOk(name: 'propose.pdf');
			$eProofRejected = $this->depositOk(name: 'ecarte.pdf');

			// Le même justificatif, la même proposition et le même rejet des deux côtés
			$first = $this->createGroup([['601', 171.0]]);
			$second = $this->createGroup([['512', -171.0]]);

			foreach([$first, $second] as $hash) {
				$this->attachOk($eProofBoth, $hash);
			}

			$this->attachOk($eProofFirst, $first);

			foreach([$first, $second] as $hash) {
				$this->suggest($eProofSuggested, $hash, \proof\Suggestion::PROPOSED);
			}

			$this->suggest($eProofBoth, $first, \proof\Suggestion::PROPOSED);
			$this->suggest($eProofBoth, $second, \proof\Suggestion::ACCEPTED);
			$this->suggest($eProofRejected, $first, \proof\Suggestion::PROPOSED);
			$this->suggest($eProofRejected, $second, \proof\Suggestion::REJECTED);

			$hash = $this->mergeOk($label.'justificatif commun, ', [$first, $second]);

			$this->assertEquals([$eProofBoth['id'], $eProofFirst['id']], $this->getProofIds($hash), $label.'chaque justificatif une fois');
			$this->assertEquals([], $this->getProofIds($first, $second), $label.'aucun sur les anciens groupes');
			$this->assertEquals([\proof\Suggestion::ACCEPTED, \proof\Suggestion::REJECTED], $this->getSuggestions($hash), $label.'l\'accord et le rejet restent, la proposition part avec le justificatif');

			$this->removePieces();

			// La même proposition des deux côtés, sans justificatif
			$first = $this->createGroup([['601', 171.5]]);
			$second = $this->createGroup([['512', -171.5]]);

			$this->suggest($eProofSuggested, $first, \proof\Suggestion::PROPOSED);
			$this->suggest($eProofSuggested, $second, \proof\Suggestion::PROPOSED);

			$this->assertEquals([\proof\Suggestion::PROPOSED], $this->getSuggestions($this->mergeOk($label.'proposition commune, ', [$first, $second])), $label.'la proposition reste, une fois');

			$this->removePieces();

			// Un justificatif d'un côté, « justificatif manquant » de l'autre
			$first = $this->createGroup([['601', 172.0]]);
			$second = $this->createGroup([['512', -172.0]]);

			$this->markMissingGroup($first, \proof\OperationMissing::NOT_RECEIVED);
			$this->assertEquals([TRUE], array_column($this->readRows($first), 'isWithoutProof'), $label.'témoin : la charge est comptée sans justificatif');
			$this->attachOk($eProofFirst, $second);

			$hash = $this->mergeOk($label.'justificatif et marque, ', [$first, $second], ['isWithoutProof']);

			$this->assertEquals([$eProofFirst['id']], $this->getProofIds($hash), $label.'le justificatif suit');
			$this->assertEquals([], $this->getReasons($hash, $first, $second), $label.'la marque part');
			$this->assertEquals([FALSE, FALSE], array_column($this->readRows($hash), 'isWithoutProof'), $label.'et la charge n\'est plus comptée sans justificatif');

			$this->removePieces();

			// La marque des deux côtés
			$first = $this->createGroup([['601', 173.0]]);
			$second = $this->createGroup([['512', -173.0]]);

			$this->markMissingGroup($first, \proof\OperationMissing::LOST);
			$this->markMissingGroup($second, \proof\OperationMissing::NOT_RECEIVED);

			$hash = $this->mergeOk($label.'deux marques, ', [$first, $second], ['isWithoutProof']);

			$this->assertEquals([\proof\OperationMissing::NOT_RECEIVED], $this->getReasons($hash, $first, $second), $label.'le justificatif encore attendu reste attendu');
			$this->assertEquals([TRUE, FALSE], array_column($this->readRows($hash), 'isWithoutProof'), $label.'et la charge reste comptée sans justificatif');

			$this->removePieces();

			// La marque passe à l'opération bancaire, comme à un rattachement
			$eCashflow = $this->createLinkedCashflow(-174.0);
			$first = $this->createGroup([['601', 174.0]]);
			$second = $this->createGroup([['512', -174.0]], JournalSetting::HASH_LETTER_CASHFLOW);

			$this->markMissingGroup($first, \proof\OperationMissing::NOT_RECEIVED);
			$this->linkCashflow($eCashflow, $second);
			$this->suggest($eProofSuggested, $first, \proof\Suggestion::PROPOSED);

			$hash = $this->mergeOk($label.'marque et opération bancaire, ', [$first, $second], ['isWithoutProof']);

			$this->assertEquals([], $this->getSuggestions($hash), $label.'la proposition part, le justificatif est désormais demandé sur l\'opération');

			$this->assertEquals([], $this->getReasons($hash, $first, $second), $label.'le groupe n\'a plus de marque');
			$this->assertEquals(\bank\Cashflow::MISSING, \bank\CashflowLib::getById($eCashflow['id'])['proofStatus'], $label.'l\'opération l\'a reprise');

			$this->removePieces();

			// L'opération bancaire attend un justificatif que l'autre groupe apporte
			$eCashflow = $this->createLinkedCashflow(-175.0);
			$first = $this->createGroup([['601', 175.0]]);
			$second = $this->createGroup([['512', -175.0]], JournalSetting::HASH_LETTER_CASHFLOW);

			$this->attachOk($eProofFirst, $first);
			$this->linkCashflow($eCashflow, $second);
			\bank\Cashflow::model()->whereId($eCashflow)->update(['proofStatus' => \bank\Cashflow::MISSING, 'proofReason' => \bank\Cashflow::NOT_RECEIVED]);

			$hash = $this->mergeOk($label.'justificatif apporté à l\'opération, ', [$first, $second]);

			$this->assertEquals([$eProofFirst['id']], $this->getProofIds($hash), $label.'le justificatif suit');
			$this->assertEquals(NULL, \bank\CashflowLib::getById($eCashflow['id'])['proofStatus'], $label.'l\'opération n\'en attend plus');

		});

	}

	/** Une facture électronique reçue est la pièce de son groupe : le groupe réuni ne réclame plus de justificatif. */
	public function testTheReceivedInvoiceIsTheProof(): void {

		$this->eachAccounting(function(string $label) {

			$purchase = $this->createGroup([['601', 176.0]]);
			$payment = $this->createGroup([['512', -176.0]]);

			$this->createInvoicingReceived($payment, 176.0);
			$this->markMissingGroup($purchase, \proof\OperationMissing::NOT_RECEIVED);

			$this->assertEquals([TRUE], $this->getRequests($purchase), $label.'témoin : l\'écran réclame le justificatif de l\'achat');

			$hash = $this->mergeOk($label.'marque et facture reçue, ', [$purchase, $payment], ['isWithoutProof']);

			$this->assertEquals([], $this->getReasons($hash, $purchase, $payment), $label.'la marque part');
			$this->assertEquals([FALSE, FALSE], $this->getRequests($hash), $label.'l\'écran ne réclame plus rien');
			$this->assertEquals([FALSE, FALSE], array_column($this->readRows($hash), 'isWithoutProof'), $label.'et la charge n\'est plus comptée sans justificatif');

			$this->removePieces();

			// L'opération bancaire attend un justificatif, l'achat a sa facture électronique
			foreach([TRUE, FALSE] as $hasInvoicing) {

				$eCashflow = $this->createLinkedCashflow(-184.0);
				$purchase = $this->createGroup([['601', 177.0]]);
				$payment = $this->createGroup([['601', 7.0], ['512', -184.0]], JournalSetting::HASH_LETTER_CASHFLOW);

				if($hasInvoicing) {
					$this->createInvoicingReceived($purchase, 177.0);
				}

				$this->linkCashflow($eCashflow, $payment);
				\bank\Cashflow::model()->whereId($eCashflow)->update(['proofStatus' => \bank\Cashflow::MISSING, 'proofReason' => \bank\Cashflow::NOT_RECEIVED]);

				// La marque de l'opération compte sa charge sans justificatif
				$this->setRows($payment, ['isWithoutProof' => TRUE]);

				$this->assertEquals([TRUE, TRUE], $this->getRequests($payment), $label.'témoin : l\'écran réclame le justificatif du règlement');

				$name = $label.($hasInvoicing ? 'avec' : 'sans').' facture reçue, ';
				$hash = $this->mergeOk($name, [$purchase, $payment], ['isWithoutProof']);

				$this->assertEquals($hasInvoicing ? NULL : \bank\Cashflow::MISSING, \bank\CashflowLib::getById($eCashflow['id'])['proofStatus'], $name.'l\'opération n\'attend plus que le justificatif qui manque');
				$this->assertEquals(array_fill(0, 3, $hasInvoicing === FALSE), $this->getRequests($hash), $name.'et l\'écran ne réclame que celui-là');
				$this->assertEquals($hasInvoicing === FALSE, in_array(TRUE, array_column($this->readRows($hash), 'isWithoutProof'), TRUE), $name.'comme le compte des charges sans justificatif');

				$this->removePieces();

			}

			// Une opération bancaire qui règle deux groupes attend la pièce de chacun
			foreach([FALSE, TRUE] as $hasOtherInvoicing) {

				$eCashflow = $this->createLinkedCashflow(-300.0);
				$purchase = $this->createGroup([['601', 171.0]]);
				$payment = $this->createGroup([['512', -171.0]], JournalSetting::HASH_LETTER_CASHFLOW);
				$other = $this->createGroup([['601', 129.0], ['512', -129.0]], JournalSetting::HASH_LETTER_CASHFLOW);

				$this->createInvoicingReceived($purchase, 171.0);

				if($hasOtherInvoicing) {
					$this->createInvoicingReceived($other, 129.0);
				}

				$this->linkCashflow($eCashflow, $payment);
				$this->linkCashflow($eCashflow, $other);
				\bank\Cashflow::model()->whereId($eCashflow)->update(['proofStatus' => \bank\Cashflow::MISSING, 'proofReason' => \bank\Cashflow::NOT_RECEIVED]);

				$this->setRows($purchase, ['isWithoutProof' => TRUE]);
				$this->setRows($other, ['isWithoutProof' => TRUE]);
				$otherBefore = $this->readRows($other);

				$name = $label.'opération de deux groupes, l\'autre '.($hasOtherInvoicing ? 'avec' : 'sans').' pièce, ';
				$hash = $this->mergeOk($name, [$purchase, $payment], ['isWithoutProof']);

				$this->assertEquals($hasOtherInvoicing ? NULL : \bank\Cashflow::MISSING, \bank\CashflowLib::getById($eCashflow['id'])['proofStatus'], $name.'la marque part quand les deux groupes ont leur pièce');
				$this->assertEquals([$hasOtherInvoicing === FALSE, $hasOtherInvoicing === FALSE], $this->getRequests($other), $name.'l\'écran réclame encore celle qui manque');
				$this->assertEquals([FALSE, FALSE], array_column($this->readRows($hash), 'isWithoutProof'), $name.'la charge du groupe réuni a la sienne');
				$this->assertEquals($otherBefore, $this->readRows($other), $name.'l\'autre groupe ne change pas');

				$this->removePieces();

			}

			// « Sans justificatif requis » est un choix de la structure : la pièce de l'autre groupe ne l'efface pas
			$eCashflow = $this->createLinkedCashflow(-178.0);
			$purchase = $this->createGroup([['601', 178.0]]);
			$payment = $this->createGroup([['512', -178.0]], JournalSetting::HASH_LETTER_CASHFLOW);

			$this->createInvoicingReceived($purchase, 178.0);
			$this->linkCashflow($eCashflow, $payment);
			\bank\Cashflow::model()->whereId($eCashflow)->update(['proofStatus' => \bank\Cashflow::NOT_REQUIRED]);

			$this->mergeOk($label.'sans justificatif requis, ', [$purchase, $payment]);

			$this->assertEquals(\bank\Cashflow::NOT_REQUIRED, \bank\CashflowLib::getById($eCashflow['id'])['proofStatus'], $label.'l\'opération reste sans justificatif requis');

			$this->removePieces();

		});

	}

	/** Un hash n'est unique que dans sa structure : les pièces de vente d'une autre n'empêchent rien et ne changent pas. */
	public function testAnotherStructureIsNotRead(): void {

		$this->eachAccounting(function(string $label) {

			$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

			$models = [
				'une vente' => \selling\Sale::model(...),
				'une facture émise' => \selling\Invoice::model(...),
				'un paiement' => \payment\Payment::model(...),
				'une cagnotte' => \payment\Wallet::model(...),
			];

			foreach($this->getSellingPieces($eStructureOther) as $name => $create) {

				$purchase = $this->createGroup([['601', 179.0]]);
				$payment = $this->createGroup([['512', -179.0]]);

				$create($purchase);

				$this->mergeOk($label.$name.' d\'une autre structure, ', [$purchase, $payment]);

				$this->assertEquals(1, $models[$name]()->whereStructure($eStructureOther)->whereAccountingHash($purchase)->count(), $label.$name.' d\'une autre structure garde son écriture');

				$this->removePieces();

			}

		});

	}

	/** Un groupe n'a qu'un journal : celui de la ligne de banque, sinon celui que la structure choisit. */
	public function testTheEntryHasOneJournal(): void {

		$this->eachAccounting(function(string $label) {

			$purchase = $this->createGroup([['601', 171.0]], journal: JournalSetting::JOURNAL_CODE_BUY);
			$payment = $this->createGroup([['512', -171.0]], journal: JournalSetting::JOURNAL_CODE_SELL);

			$hash = $this->mergeOk($label.'une ligne de banque, ', [$purchase, $payment]);

			$this->assertEquals([JournalSetting::JOURNAL_CODE_SELL], $this->getJournals($hash), $label.'le journal de la ligne de banque');

			$this->removePieces();

			$purchase = $this->createGroup([['601', 171.0]], journal: JournalSetting::JOURNAL_CODE_BUY);
			$owner = $this->createGroup([['108', -171.0]], journal: JournalSetting::JOURNAL_CODE_OD);

			$hash = $this->mergeOk($label.'aucune ligne de banque, ', [$purchase, $owner], journal: JournalSetting::JOURNAL_CODE_BUY);

			$this->assertEquals([JournalSetting::JOURNAL_CODE_BUY], $this->getJournals($hash), $label.'le journal choisi');

			$this->assertNumbered($label);

		});

	}

	/** La question donne le journal actuel de chaque écriture, sans lien qui la fermerait, et une case vide à celle qui n'en a pas. */
	public function testTheQuestionGivesEachJournal(): void {

		$this->eachAccounting(function(string $label) {

			$purchase = $this->createGroup([['601', 171.0]], journal: JournalSetting::JOURNAL_CODE_BUY);
			$without = $this->createGroup([['601', 29.0]]);
			$payment = $this->createGroup([['512', -171.0]]);
			$paymentWithout = $this->createGroup([['512', -29.0]]);
			$this->setRows($without, ['journalCode' => NULL]);

			$buy = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_BUY)['name'];
			$od = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD)['name'];

			$this->assertEquals([[$buy, 0], [$od, 0]], $this->readJournalCells([$purchase, $payment]), $label.'le journal de chaque écriture, sans lien');
			$this->assertEquals([['', 0], [$od, 0]], $this->readJournalCells([$without, $paymentWithout]), $label.'une écriture sans journal');

			$list = new JournalUi()->list($this->eStructure, NULL, OperationLib::getByHash($purchase), $this->eFinancialYear, readonly: TRUE, columnsSelected: ['document']);

			$this->assertFalse(str_contains($list, 'journal-list-journal'), $label.'aucune colonne sur une liste qui ne la demande pas');

		});

	}

	/** Le journal du groupe réuni se change ensuite au livre-journal, sur toutes ses écritures, tant qu'elles ne sont pas validées. */
	public function testTheJournalIsChangedAfterwards(): void {

		$this->eachAccounting(function(string $label) {

			// Une opération bancaire donne au groupe une autre lettre
			foreach(['saisi, ' => FALSE, 'rattaché à la banque, ' => TRUE] as $case => $isLinked) {

				$purchase = $this->createGroup([['601', 171.0]], journal: JournalSetting::JOURNAL_CODE_SELL);
				$payment = $this->createGroup([['512', -171.0]], $isLinked ? JournalSetting::HASH_LETTER_CASHFLOW : JournalSetting::HASH_LETTER_WRITE);

				if($isLinked) {
					$this->linkCashflow($this->createLinkedCashflow(-171.0), $payment);
				}

				$hash = $this->mergeOk($label.$case, [$purchase, $payment]);
				$rows = $this->without($this->readRows($hash), ['journalCode', 'updatedAt']);

				$this->assertEquals([JournalSetting::JOURNAL_CODE_OD], $this->getJournals($hash), $label.$case.'le journal donné par le regroupement');

				$action = $this->updateJournal($hash, JournalSetting::JOURNAL_CODE_BUY);

				$this->assertTrue($action instanceof \ReloadAction, $label.$case.'le journal se change ('.$this->describe($action).')');
				$this->assertEquals([JournalSetting::JOURNAL_CODE_BUY], $this->getJournals($hash), $label.$case.'sur toutes les écritures');
				$this->assertEquals($rows, $this->without($this->readRows($hash), ['journalCode', 'updatedAt']), $label.$case.'le groupe reste entier, rien d\'autre ne change');
				$this->assertEquals(0.0, OperationLib::getByHash($hash)->first()->hashBalance(), $label.$case.'et équilibré');

				$this->assertNumbered($label.$case);

				$this->assertFalse($this->updateJournal($hash, JournalSetting::JOURNAL_CODE_OD) instanceof \ReloadAction, $label.$case.'validé, son journal ne se change plus');
				$this->assertEquals([JournalSetting::JOURNAL_CODE_BUY], $this->getJournals($hash), $label.$case.'et reste le sien');

				$this->removePieces();

			}

		});

	}

	/** La sélection du livre-journal envoie une écriture de chaque groupe, et ouvre la même question que le bouton. */
	public function testTheSelectionOpensTheSameQuestion(): void {

		$this->eachAccounting(function(string $label) {

			$purchase = $this->createGroup([['601', 100.0], ['44566', 20.0]]);
			$payment = $this->createGroup([['512', -120.0]]);

			$ids = array_keys($this->readRows($purchase) + $this->readRows($payment));

			$action = $this->runPage('merge', 'GET', ['ids' => [$ids[1], $ids[2]]], 'journal/operations');

			$this->assertTrue($action instanceof \ViewAction, $label.'la question s\'ouvre ('.$this->describe($action).')');

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

			$this->assertEquals($ids, array_values($data->cOperation->getIds()), $label.'avec toutes les écritures des deux groupes');

		});

	}

	/** La liste lit d'un coup ce qui empêche de regrouper : vingt paires ne demandent pas plus de requêtes qu'une. */
	public function testTheListReadsAllPairsAtOnce(): void {

		$this->eachAccounting(function(string $label) {

			$search = new \Search(['financialYear' => $this->eFinancialYear]);

			$read = function(int $pairs) use($label, $search): array {

				[$cOperation, , $gaps] = OperationLib::getUnbalanced($search);

				$states = [];

				$number = $this->countQueries(function() use($cOperation, $gaps, &$states) {
					$states = array_column(OperationLib::getUnbalancedPairs($cOperation, $gaps), 'state');
				});

				$this->assertEquals(array_fill(0, $pairs * 2, 'writable'), $states, $label.$pairs.' : la liste propose chaque regroupement');

				return [$this->countQueries(fn() => OperationLib::getUnbalanced($search)), $number];

			};

			$create = fn(int $position) => [$this->createGroup([['601', 200.0 + $position]]), $this->createGroup([['512', -200.0 - $position]])];

			$this->assertEquals(0, $this->countQueries(fn() => OperationLib::getUnbalancedPairs(new \Collection(), [])), $label.'aucune paire, aucune requête');

			$pairs = [1 => $create(1)];
			$numbers = $read(1);

			for($position = 2; $position <= 20; $position++) {
				$pairs[$position] = $create($position);
			}

			$this->assertEquals($numbers, $read(20), $label.'autant de requêtes pour vingt paires que pour une');
			$this->assertEquals(6, $numbers[1], $label.'une par table qui désigne un groupe');

			// Ce qui désigne les groupes d'une paire ne compte que pour elle
			foreach([$pairs[2][0], $pairs[2][1], $pairs[3][0], $pairs[4][0]] as $hash) {
				$this->createInvoicingReceived($hash, 200.0);
			}

			$eReconciliation = new \bank\Reconciliation([
				'cashflow' => $this->createLinkedCashflow(-205.0),
				'source' => \bank\Reconciliation::CASH,
				'amount' => -205.0,
				'paidAt' => self::DATE,
				'accountingHash' => $pairs[5][1],
			]);

			// Sans ReconciliationLib : le cas ne lit que le groupe que le rapprochement désigne
			\bank\Reconciliation::model()->insert($eReconciliation);

			$states = array_map(fn(int $position) => $this->getPairState($pairs[$position][0]), [2, 3, 4, 5, 6]);

			$this->assertEquals([NULL, 'writable', 'writable', NULL, 'writable'], $states, $label.'deux factures reçues ou un rapprochement n\'écartent que leur paire');

		});

	}

	/** En trésorerie, aucune taxe n'attend de règlement : ces comptes n'empêchent rien. */
	public function testPendingVatAccountsOnCash(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createYear($hasVat, \financialYear\FinancialYear::CASH);

			foreach(['44586', '44587', '44588', '44589'] as $class) {

				$purchase = $this->createGroup([['601', 100.0], [$class, 20.0]]);
				$payment = $this->createGroup([['512', -120.0]]);

				$this->assertEquals('writable', $this->getPairState($purchase), $class.' : la liste propose le regroupement');
				$this->mergeOk($class.', ', [$purchase, $payment]);

				$this->removePieces();

			}

		}

		$this->checkTransaction();

	}

	/** Une facture électronique reçue désigne son écriture par son groupe : elle le suit. */
	public function testTheReceivedInvoiceFollowsTheEntry(): void {

		$this->eachAccounting(function(string $label) {

			$purchase = $this->createGroup([['601', 171.0]]);
			$payment = $this->createGroup([['512', -171.0]]);

			$eInvoicing = $this->createInvoicingReceived($purchase, 171.0);

			$hash = $this->mergeOk($label, [$purchase, $payment]);

			$this->assertEquals($hash, \invoicing\Invoicing::model()->whereId($eInvoicing)->getValue('accountingHash'), $label.'la facture reçue suit le groupe');

		});

	}

	/** Trésorerie et engagement, redevable de la TVA ou non : la page ne lit rien d'autre du régime. */
	private function eachAccounting(\Closure $scenario): void {

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			foreach([TRUE, FALSE] as $hasVat) {

				$this->createYear($hasVat, $accountingType);

				$scenario($accountingType.($hasVat ? ', assujettie' : ', non assujettie').' : ', $accountingType === \financialYear\FinancialYear::CASH);

				$this->removePieces();
				$this->checkTransaction();

			}

		}

	}

	/** Ouvre la question puis la valide, et vérifie ce qu'aucun regroupement ne change. Rend le hash du groupe réuni. */
	private function mergeOk(string $label, array $hashes, array $propertiesChanged = [], ?string $journal = NULL): string {

		$properties = [...['hash', 'journalCode', 'paymentDate', 'paymentMethod', 'updatedAt'], ...$propertiesChanged];

		$rows = [];

		foreach($hashes as $hash) {
			$rows += $this->without($this->readRows($hash), $properties);
		}

		ksort($rows);

		$balances = $this->getBalances();
		$declaration = $this->getDeclaration();
		$count = Operation::model()->count();

		$opened = $this->runPage('merge', 'GET', ['hashes' => $hashes], 'journal/operations');

		$this->assertTrue($opened instanceof \ViewAction, $label.'la question s\'ouvre ('.$this->describe($opened).')');

		$action = $this->post($hashes, $journal);

		if($this->assertTrue($action instanceof \ReloadAction, $label.'regroupées ('.$this->describe($action).')') === FALSE) {
			throw new \Exception($label.'le regroupement est refusé, '.$this->describe($action));
		}

		$hashesNew = array_values(array_unique(Operation::model()->select('hash')->whereId('IN', array_keys($rows))->getColumn('hash')));

		$this->assertEquals(1, count($hashesNew), $label.'un seul groupe');
		$this->assertFalse(in_array($hashesNew[0], $hashes, TRUE), $label.'sous un hash neuf');
		$this->assertEquals($rows, $this->without($this->readRows($hashesNew[0]), $properties), $label.'aucune autre colonne ne change');
		$this->assertEquals(0.0, OperationLib::getByHash($hashesNew[0])->first()->hashBalance(), $label.'le groupe est équilibré');
		$this->assertEquals($count, Operation::model()->count(), $label.'aucune ligne créée ni supprimée');
		$this->assertEquals($balances, $this->getBalances(), $label.'le solde de chaque compte ne change pas');
		$this->assertEquals($declaration, $this->getDeclaration(), $label.'la TVA à déclarer ne change pas');

		return $hashesNew[0];

	}

	/** Le texte de la page de l'opération bancaire. */
	private function readCashflowScreen(\bank\Cashflow $eCashflow): string {

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.\user\ConnectionLib::getOnline()['id'] => ['viewAccountingYear' => $this->eFinancialYear['id']]] + $viewsCachedInitial);

		try {
			$action = $this->runPage('/@/banque/operation/{id}', 'GET', ['id' => (string)$eCashflow['id']], 'bank/cashflow');
		} finally {
			$viewsCached->setValue(NULL, $viewsCachedInitial);
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return html_entity_decode(strip_tags(new \bank\CashflowUi()->getRead($data->eStructure, $data->e)));

	}

	private function getSecondBankAccount(): \bank\BankAccount {

		return $this->once('secondBankAccount', function() {

			$eBankAccount = new \bank\BankAccount(['description' => 'Seconde banque du décor '.uniqid(), 'accountNumber' => '5121']);
			\bank\BankAccountLib::create($eBankAccount);

			return $eBankAccount;

		});

	}

	private function getDeclaration(): string {

		return json_encode(\vat\VatLib::getForCheck($this->eStructure, new \Search([
			'minDate' => self::YEAR.'-01-01',
			'maxDate' => self::YEAR.'-12-31',
			'financialYear' => $this->eFinancialYear,
		])), JSON_THROW_ON_ERROR);

	}

	private function attachOk(\proof\Proof $eProof, string $hash): void {

		$fw = $this->attachOperation($eProof, $hash);

		if($fw->ko()) {
			throw new \Exception('Rattachement refusé : '.json_encode($fw->get()));
		}

	}

	private function suggest(\proof\Proof $eProof, string $hash, string $status): void {

		$eSuggestion = new \proof\Suggestion([
			'proof' => $eProof,
			'source' => \proof\Suggestion::OPERATION,
			'hash' => $hash,
			'status' => $status,
		]);

		// Sans le calcul des propositions, qui demanderait un justificatif lu
		\proof\Suggestion::model()->insert($eSuggestion);

	}

	private function markMissingGroup(string $hash, string $reason): void {

		// Sans build(), qui refuse la marque d'un groupe sans charge
		\proof\OperationMissingLib::create(new \proof\OperationMissing(['hash' => $hash, 'reason' => $reason, 'reasonText' => NULL]));

	}

	private function getProofIds(string ...$hashes): array {
		return array_values(\proof\Operation::model()->select('proof')->whereHash('IN', $hashes)->sort(['proof' => SORT_ASC])->getCollection()->getColumnCollection('proof')->getIds());
	}

	private function getSuggestions(string $hash): array {

		$statuses = \proof\Suggestion::model()->select('status')->whereHash($hash)->getCollection()->getColumn('status');

		sort($statuses);

		return $statuses;

	}

	private function getReasons(string ...$hashes): array {
		return array_values(\proof\OperationMissing::model()->select('reason')->whereHash('IN', $hashes)->getCollection()->getColumn('reason'));
	}

	/** Pour chaque ligne du groupe, si l'écran montre un justificatif manquant, sur le groupe ou sur son opération bancaire. */
	private function getRequests(string $hash): array {

		$cOperation = OperationLib::getByHash($hash);

		\proof\OperationLib::fillOperations($cOperation, onEveryLine: TRUE);

		return array_values($cOperation->makeArray(fn(Operation $eOperation) => $eOperation['eOperationMissing']->notEmpty() or $eOperation['eCashflowMissing']->notEmpty()));

	}

	/** Dans la question, le texte de chaque case « Journal » et le nombre de ses liens. */
	private function readJournalCells(array $hashes): array {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$this->openQuestion($hashes), LIBXML_NOERROR);

		$path = new \DOMXPath($document);
		$cells = [];

		foreach($path->query('//*[contains(@class, "util-table-row")]/*[@class="journal-list-journal"]') as $cell) {
			$cells[] = [trim($cell->textContent), $path->query('.//a', $cell)->length];
		}

		return $cells;

	}

	/** Ce que le livre-journal envoie quand le journal du groupe est changé : une de ses écritures. */
	private function updateJournal(string $hash, string $journal): \Action {

		$this->checkTransaction();

		return $this->runPage('doUpdateProperty', 'POST', [
			'ids' => [(string)array_key_first($this->readRows($hash))],
			'property' => ['journalCode'],
			'journalCode' => (string)JournalCodeLib::askByCode($journal)['id'],
		], 'journal/operation');

	}

	private function getJournals(string $hash): array {
		return array_values(array_unique(OperationLib::getByHash($hash)->makeArray(fn(Operation $eOperation) => $eOperation['journalCode']['code'])));
	}

	/** Les écritures du cas et ce qui les désigne, pour que le suivant ne trouve que les siennes. */
	private function removePieces(): void {

		$cOperation = Operation::model()
			->select(['id', 'hash'])
			->whereFinancialYear($this->eFinancialYear)
			->getCollection();

		if($cOperation->empty()) {
			return;
		}

		$hashes = array_unique($cOperation->getColumn('hash'));

		\proof\Operation::model()->whereHash('IN', $hashes)->delete();
		\proof\Suggestion::model()->whereHash('IN', $hashes)->delete();
		\proof\OperationMissing::model()->whereHash('IN', $hashes)->delete();
		OperationCashflow::model()->whereOperation('IN', $cOperation)->delete();
		Operation::model()->whereId('IN', $cOperation)->delete();

	}

}
?>
