<?php
namespace preaccounting;

/**
 * La source bancaire à l'engagement (chantier ecritures-justificatifs, lot 3). Une dépense y passe par sa
 * facture avant son règlement : l'opération règle la seule facture fournisseur ouverte (401 ou 404) de son
 * tiers au même montant, s'écrit au compte et au tiers de cette ligne contre la banque, puis se lettre avec
 * elle. Sans facture ouverte, l'historique ne propose qu'une charge, et seulement pour un tiers qui n'a
 * jamais eu de facture.
 *
 * Décor : F1, celui de `BankFixtureTest`, monté par `BankSourceFixtureTest`, l'exercice du jour passé à
 * l'engagement le temps de la transaction. Chaque cas prend un montant tiré au hasard, qu'aucune facture ni
 * aucune opération de la dev ne porte déjà, et des tiers neufs.
 *
 * Lancement : dev/test package=preaccounting file=BankAccrual
 */
class BankAccrualTest extends BankSourceFixtureTest {

	private const ACCOUNT_SUPPLIER = '401';
	private const ACCOUNT_SUPPLIER_FIXED = '404';
	private const ACCOUNT_PRODUCT = '706';

	public function testEachRegimeAPaymentSettlesItsOpenInvoice(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$eOperationInvoice = $this->createInvoice($eThirdParty, $amount);
			$eCashflow = $this->createPayment($eThirdParty, $amount);

			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : le règlement de la seule facture ouverte du tiers est proposé');
			$this->assertEquals($eOperationInvoice['id'], $eCashflowCandidate['proposal']['eOperationInvoice']['id'], $regime.' : la proposition porte la facture réglée');
			$this->assertEquals(self::ACCOUNT_SUPPLIER, $eCashflowCandidate['proposal']['accountNumber'], $regime.' : au compte de la facture');

			BankLib::prepareList($this->eStructure, new \Collection([$eCashflowCandidate['id'] => $eCashflowCandidate]), TRUE);

			$this->assertEquals(
				[
					[\account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER), $amount, 0.0],
					[\account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS), 0.0, $amount],
				],
				$this->getEntries($eCashflowCandidate),
				$regime.' : la liste montre le fournisseur au débit puis la banque, sans TVA'
			);

			$this->assertTrue(
				BankLib::getAllocateOperations($this->eStructure, \bank\CashflowLib::getById($eCashflow['id']), $amount, $this->getFinancialYear())->empty(),
				$regime.' : le panneau d\'attribution ne présente pas le règlement'
			);

			[$from, $to] = $this->getPeriod();

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit le règlement');

			$cOperation = $this->getWritten($eCashflow);

			$this->assertEquals(
				[[\account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER), \journal\Operation::DEBIT, $amount, $eThirdParty['id'], $eOperationInvoice['document']]],
				$this->describe($cOperation->find(fn($eOperation) => $eOperation['accountLabel'] === \account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER))),
				$regime.' : le règlement débite le fournisseur, avec le tiers et la pièce de la facture'
			);

			$this->assertTrue(str_ends_with($cOperation->first()['hash'], \journal\JournalSetting::HASH_LETTER_BANK_HISTORY), $regime.' : sous la lettre de l\'historique de la banque');
			$this->assertEquals(0, $cOperation->find(fn($eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::VAT_CLASS))->count(), $regime.' : sans ligne de TVA');

			$this->assertEquals([\journal\JournalCodeLib::getBank()['id']], array_values(array_unique($cOperation->getColumnCollection('journalCode')->getIds())), $regime.' : au journal de banque, créé s\'il manquait');

			$eOperationPayment = $cOperation->find(fn($eOperation) => $eOperation['accountLabel'] === \account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER))->first();

			$this->assertSettled([$eOperationInvoice, $eOperationPayment], $regime.' : la facture et son règlement');

			$this->assertFalse($this->getCandidates($from, $to)->offsetExists($eCashflow['id']), $regime.' : l\'opération écrite sort de la source');

		});

	}

	public function testEachRegimeARefundSettlesItsOpenCreditNote(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$eOperationCreditNote = $this->createInvoice($eThirdParty, $amount, type: \journal\Operation::DEBIT);
			$eCashflow = $this->createPayment($eThirdParty, $amount, \bank\Cashflow::CREDIT);

			// Une facture du même montant ne se rembourse pas : seul l'avoir attend un crédit
			$this->createInvoice($eThirdParty, $amount);

			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : le remboursement de l\'avoir ouvert est proposé');
			$this->assertEquals($eOperationCreditNote['id'], $eCashflowCandidate['proposal']['eOperationInvoice']['id'], $regime.' : il règle l\'avoir, pas la facture');

			[$from, $to] = $this->getPeriod();

			$this->assertEquals(1, $this->importOnly($eCashflow, $from, $to), $regime.' : l\'import écrit le remboursement');

			$eOperationRefund = $this->getWritten($eCashflow)->find(fn($eOperation) => $eOperation['accountLabel'] === \account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER))->first();

			$this->assertEquals(\journal\Operation::CREDIT, $eOperationRefund['type'], $regime.' : le remboursement crédite le fournisseur');
			$this->assertSettled([$eOperationCreditNote, $eOperationRefund], $regime.' : l\'avoir et son remboursement');

		});

	}

	public function testEachRegimeAFixedAssetSupplierIsSettledToo(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount(self::ACCOUNT_SUPPLIER_FIXED) === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$eOperationInvoice = $this->createInvoice($eThirdParty, $amount, self::ACCOUNT_SUPPLIER_FIXED);
			$eCashflow = $this->createPayment($eThirdParty, $amount);

			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : la facture d\'un fournisseur d\'immobilisation se règle comme une autre');
			$this->assertEquals(self::ACCOUNT_SUPPLIER_FIXED, $eCashflowCandidate['proposal']['accountNumber'], $regime.' : au 404');

			[$from, $to] = $this->getPeriod();

			$this->importOnly($eCashflow, $from, $to);

			$eOperationPayment = $this->getWritten($eCashflow)->find(fn($eOperation) => $eOperation['accountLabel'] === \account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER_FIXED))->first();

			$this->assertSettled([$eOperationInvoice, $eOperationPayment], $regime.' : la facture et son règlement au 404');

		});

	}

	/** Deux prélèvements du même montant pour une facture : aucun n'est proposé, l'utilisateur choisit. */
	public function testEachRegimeTwoPaymentsForOneInvoiceAreBothKept(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$eOperationInvoice = $this->createInvoice($eThirdParty, $amount);
			$eCashflowFirst = $this->createPayment($eThirdParty, $amount);
			$eCashflowSecond = $this->createPayment($eThirdParty, $amount);

			$this->assertEquals(BankLib::REASON_INVOICE_PAYMENTS, $this->getCandidate($eCashflowFirst)['reason'], $regime.' : le premier prélèvement reste à attribuer');
			$this->assertEquals(BankLib::REASON_INVOICE_PAYMENTS, $this->getCandidate($eCashflowSecond)['reason'], $regime.' : le second aussi');

			[$from, $to] = $this->getPeriod();

			$this->assertEquals(0, $this->importOnly($eCashflowFirst, $from, $to), $regime.' : l\'import n\'écrit rien');
			$this->assertEquals([NULL, NULL], $this->getLettering($eOperationInvoice), $regime.' : la facture reste ouverte');

		});

	}

	public function testEachRegimeTwoInvoicesOfTheSameAmountKeepThePayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$this->createInvoice($eThirdParty, $amount);
			$this->createInvoice($eThirdParty, $amount);
			$eCashflow = $this->createPayment($eThirdParty, $amount);

			$this->assertEquals(BankLib::REASON_INVOICE_SEVERAL, $this->getCandidate($eCashflow)['reason'], $regime.' : deux factures du montant, aucune n\'est choisie');

		});

	}

	/**
	 * Ce qui n'est pas une facture ouverte à régler d'ici laisse le tiers connu pour avoir été facturé : une
	 * facture datée après le règlement, une ligne d'un groupe partiel, une facture électronique reçue, que la
	 * source des factures reçues règle et lettre elle-même.
	 */
	public function testEachRegimeAnInvoiceThatCannotBeSettledHereKeepsThePayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$cases = [
				'facture datée après le règlement' => fn(\thirdParty\ThirdParty $eThirdParty, float $amount) => $this->createInvoice($eThirdParty, $amount, date: date('Y-m-d', strtotime(\Clock::date().' + 1 day'))),
				'ligne d\'un groupe partiel' => fn(\thirdParty\ThirdParty $eThirdParty, float $amount) => $this->setPartial($this->createInvoice($eThirdParty, $amount)),
				'facture électronique reçue' => fn(\thirdParty\ThirdParty $eThirdParty, float $amount) => $this->createInvoice($eThirdParty, $amount, hashLetter: \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING),
			];

			foreach($cases as $case => $create) {

				$eThirdParty = $this->createSupplier();
				$amount = $this->getAmount();

				$create($eThirdParty, $amount);
				$eCashflow = $this->createPayment($eThirdParty, $amount);

				$this->assertEquals(BankLib::REASON_THIRD_PARTY_INVOICE, $this->getCandidate($eCashflow)['reason'], $regime.', '.$case.' : le tiers a déjà eu une facture');

			}

		});

	}

	/** Sans tiers certain, une facture électronique reçue ne retient pas l'opération : elle suit la règle de la charge. */
	public function testEachRegimeAnElectronicInvoiceWithoutThirdPartyLeavesTheHistoryRule(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$amount = $this->getAmount();

			$this->createInvoice($this->createSupplier(), $amount, hashLetter: \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);
			$eCashflow = $this->createPayment(new \thirdParty\ThirdParty(), $amount);

			$this->assertEquals(BankLib::REASON_HISTORY, $this->getCandidate($eCashflow)['reason'], $regime.' : sans historique du libellé, la raison est celle de la charge directe');

		});

	}

	public function testEachRegimeAnUncertainThirdPartyKeepsThePayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$amount = $this->getAmount();
			$eThirdParty = $this->createSupplier();

			$this->createInvoice($eThirdParty, $amount);

			$eCashflowWithout = $this->createPayment(new \thirdParty\ThirdParty(), $amount);
			$this->assertEquals(BankLib::REASON_THIRD_PARTY_UNCERTAIN, $this->getCandidate($eCashflowWithout)['reason'], $regime.' : sans tiers, une facture du montant ne se règle pas');

			// Un autre tiers a une facture du même montant : le tiers suggéré par la banque n'est plus le seul
			$eThirdPartyOther = $this->createSupplier();
			$this->createInvoice($eThirdPartyOther, $amount);

			$eCashflow = $this->createPayment($eThirdParty, $amount);
			$this->assertEquals(BankLib::REASON_THIRD_PARTY_UNCERTAIN, $this->getCandidate($eCashflow)['reason'], $regime.' : deux tiers ont une facture du montant');

		});

	}

	/** Un justificatif dont le SIREN est celui de son tiers rend ce tiers certain ; un tiers reconnu par son seul nom, non. */
	public function testEachRegimeOnlyAReadIdentifierMakesTheProofThirdPartyCertain(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			foreach(['SIREN lu' => TRUE, 'nom seul' => FALSE] as $case => $isCertain) {

				$siren = (string)mt_rand(100000000, 999999999);
				$eThirdParty = $this->createSupplier($siren);
				$amount = $this->getAmount();

				$eOperationInvoice = $this->createInvoice($eThirdParty, $amount);
				$eCashflow = $this->createPayment(new \thirdParty\ThirdParty(), $amount);

				$this->attachProof($this->createProof([
					'thirdParty' => $eThirdParty,
					'siren' => $isCertain ? $siren : NULL,
					'amount' => $amount,
					'vatByRate' => NULL,
				]), $eCashflow);

				$eCashflowCandidate = $this->getCandidate($eCashflow);

				if($isCertain) {
					$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.', '.$case.' : le tiers du justificatif est certain');
					$this->assertEquals($eOperationInvoice['id'], $eCashflowCandidate['proposal']['eOperationInvoice']['id'], $regime.', '.$case.' : sa facture est réglée');
				} else {
					$this->assertEquals(BankLib::REASON_THIRD_PARTY_UNCERTAIN, $eCashflowCandidate['reason'], $regime.', '.$case.' : un nom ne suffit pas');
				}

			}

		});

	}

	/**
	 * Un à-nouveau se règle par le groupe de sa ligne d'origine, jamais par celui de l'ouverture : un autre
	 * fournisseur qui a une facture et un avoir en à-nouveaux n'est pas lettré avec lui.
	 */
	public function testEachRegimeAnOpeningIsLetteredThroughItsOrigin(): void {

		if($this->requireDecor() === FALSE or $this->requirePrevious() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$hashOpening = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED);

			[, $eOperationOpening] = $this->createOpening($eThirdParty, $amount, \journal\Operation::CREDIT, $hashOpening);

			$eThirdPartyOther = $this->createSupplier();
			$amountOther = $this->getAmount();

			[, $eOperationOpeningInvoice] = $this->createOpening($eThirdPartyOther, $amountOther, \journal\Operation::CREDIT, $hashOpening);
			[, $eOperationOpeningCreditNote] = $this->createOpening($eThirdPartyOther, $amountOther, \journal\Operation::DEBIT, $hashOpening);

			$eCashflow = $this->createPayment($eThirdParty, $amount);

			$eCashflowCandidate = $this->getCandidate($eCashflow);

			$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.' : la facture reportée en à-nouveau se règle');
			$this->assertEquals($eOperationOpening['id'], $eCashflowCandidate['proposal']['eOperationInvoice']['id'], $regime.' : par sa ligne d\'à-nouveau');

			[$from, $to] = $this->getPeriod();

			$this->importOnly($eCashflow, $from, $to);

			$eOperationPayment = $this->getWritten($eCashflow)->find(fn($eOperation) => $eOperation['accountLabel'] === \account\AccountLabelLib::pad(self::ACCOUNT_SUPPLIER))->first();

			$this->assertSettled([$eOperationOpening, $eOperationPayment], $regime.' : l\'à-nouveau et son règlement');

			$this->assertEquals([NULL, NULL], $this->getLettering($eOperationOpeningInvoice), $regime.' : la facture reportée de l\'autre fournisseur reste sans lettre');
			$this->assertEquals([NULL, NULL], $this->getLettering($eOperationOpeningCreditNote), $regime.' : son avoir reporté aussi');

		});

	}

	/**
	 * Un à-nouveau ne se règle pas d'ici quand sa ligne d'origine ne le permet pas : une ligne d'un groupe
	 * partiel, reportée sans sa lettre et pour son montant entier, ou une facture électronique reçue.
	 */
	public function testEachRegimeAnOpeningWhoseOriginCannotBeSettledKeepsThePayment(): void {

		if($this->requireDecor() === FALSE or $this->requirePrevious() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$cases = [
				'origine d\'un groupe partiel' => [\journal\JournalSetting::HASH_LETTER_WRITE, TRUE],
				'origine en facture électronique reçue' => [\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING, FALSE],
			];

			foreach($cases as $case => [$hashLetter, $isPartial]) {

				$eThirdParty = $this->createSupplier();
				$amount = $this->getAmount();

				[$eOperationOrigin, $eOperationOpening] = $this->createOpening($eThirdParty, $amount, \journal\Operation::CREDIT, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED), $hashLetter);

				if($isPartial) {
					$this->setPartial($eOperationOrigin);
				}

				$eCashflow = $this->createPayment($eThirdParty, $amount);

				$this->assertEquals(BankLib::REASON_THIRD_PARTY_INVOICE, $this->getCandidate($eCashflow)['reason'], $regime.', '.$case.' : l\'à-nouveau ne se règle pas d\'ici');
				$this->assertEquals([NULL, NULL], $this->getLettering($eOperationOpening), $regime.', '.$case.' : il reste ouvert');

			}

		});

	}

	/** Sans facture ouverte, la charge de l'historique n'est proposée qu'à un tiers qui n'a jamais eu de facture. */
	public function testEachRegimeTheHistoryProposesAChargeOnlyToAThirdPartyNeverInvoiced(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			foreach(['jamais facturé' => FALSE, 'déjà facturé' => TRUE] as $case => $isInvoiced) {

				$memo = $this->getMemo();

				for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
					$this->createHistory($memo, self::ACCOUNT_PURCHASE);
				}

				$eThirdParty = $this->createSupplier();

				if($isInvoiced) {
					// Une facture réglée et lettrée : plus rien n'est ouvert, mais le tiers a été facturé
					$this->setLettered($this->createInvoice($eThirdParty, $this->getAmount()));
				}

				$eCashflow = $this->createCandidate($memo);
				$this->setSuggestedThirdParty($eCashflow, $eThirdParty);

				$eCashflowCandidate = $this->getCandidate($eCashflow);

				if($isInvoiced) {
					$this->assertEquals(BankLib::REASON_THIRD_PARTY_INVOICE, $eCashflowCandidate['reason'], $regime.', '.$case.' : la charge directe ferait doublon avec une facture');
				} else {
					$this->assertEquals(NULL, $eCashflowCandidate['reason'], $regime.', '.$case.' : la charge de l\'historique est proposée');
					$this->assertEquals(self::ACCOUNT_PURCHASE, $eCashflowCandidate['proposal']['accountNumber'], $regime.', '.$case.' : au compte de l\'historique');
				}

			}

		});

	}

	/** Une facture rattachée sans facture ouverte, ou un compte qui n'est pas de charge, gardent l'opération. */
	public function testEachRegimeAnAccrualDoubtKeepsTheHistoryCharge(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount(self::ACCOUNT_PRODUCT) === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			}

			$eCashflow = $this->createCandidate($memo);
			$this->attachProof($this->createProof(['vatByRate' => NULL]), $eCashflow);

			$this->assertEquals(BankLib::REASON_PROOF_INVOICE, $this->getCandidate($eCashflow)['reason'], $regime.' : une facture rattachée attend d\'être saisie, pas une charge directe');

			$this->assertTrue(
				BankLib::getAllocateOperations($this->eStructure, \bank\CashflowLib::getById($eCashflow['id']), self::AMOUNT, $this->getFinancialYear())->empty(),
				$regime.' : le panneau d\'attribution ne préremplit pas la charge que la liste refuse'
			);

			$memoProduct = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memoProduct, self::ACCOUNT_PRODUCT);
			}

			$eCashflowProduct = $this->createCandidate($memoProduct);

			$this->assertEquals(BankLib::REASON_ACCRUAL_ACCOUNT, $this->getCandidate($eCashflowProduct)['reason'], $regime.' : un compte de produit passe par sa facture');

		});

	}

	/**
	 * Le panneau ne reprend pas le compte de l'historique quand la facture vient d'abord : une vente ou une immobilisation
	 * naît de sa facture, et une charge d'un fournisseur déjà facturé ferait doublon. Il reste vide et dit pourquoi, que
	 * l'opération soit décochée ou non.
	 */
	public function testEachRegimeTheHistoryAccountIsRefusedWhenItsInvoiceComesFirst(): void {

		if(
			$this->requireDecor() === FALSE or
			$this->requireAccount(self::ACCOUNT_PRODUCT) === FALSE or
			$this->requireAccount('2154') === FALSE or
			$this->requireAccount('768') === FALSE
		) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$eThirdParty = $this->createSupplier();
			$this->setLettered($this->createInvoice($eThirdParty, $this->getAmount()));

			foreach([
				'une charge' => [self::ACCOUNT_PURCHASE, FALSE, FALSE, NULL],
				'un produit financier' => ['768', FALSE, FALSE, NULL],
				'une vente' => [self::ACCOUNT_PRODUCT, FALSE, FALSE, BankLib::REASON_ACCRUAL_ACCOUNT],
				'une immobilisation' => ['2154', FALSE, FALSE, BankLib::REASON_ACCRUAL_ACCOUNT],
				'un fournisseur déjà facturé' => [self::ACCOUNT_PURCHASE, TRUE, FALSE, BankLib::REASON_THIRD_PARTY_INVOICE],
				'un fournisseur déjà facturé, opération décochée' => [self::ACCOUNT_PURCHASE, TRUE, TRUE, BankLib::REASON_THIRD_PARTY_INVOICE],
			] as $case => [$accountNumber, $isInvoiced, $declined, $refusal]) {

				$eCashflow = $this->createCandidate($this->createMemoOf($accountNumber));

				if($isInvoiced) {
					$this->setSuggestedThirdParty($eCashflow, $eThirdParty);
				}

				if($declined) {
					$eCashflow['declined'] = TRUE;
					\bank\CashflowLib::update($eCashflow, ['declined']);
				}

				$this->assertAllocate($regime.', '.$case, $eCashflow, $accountNumber, $refusal);

			}

			$amount = $this->getAmount();
			$eThirdPartyOpen = $this->createSupplier();
			$this->createInvoice($eThirdPartyOpen, $amount);

			$this->assertAllocate($regime.', une facture ouverte du même montant', $this->createPayment($eThirdPartyOpen, $amount), self::ACCOUNT_PURCHASE, BankLib::REASON_SETTLEMENT);

		});

	}

	/**
	 * Un produit déjà constaté avant son encaissement ne se passe pas une seconde fois au panneau : la cession, que la
	 * banque règle au 462, et la subvention tant que le 441 la porte à la date de l'opération. Un autre produit passe.
	 */
	public function testEachRegimeAProductAlreadyRecordedIsNotWrittenAgain(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(['131', '441', '741', '757', '758', '768'] as $class) {
			if($this->requireAccount($class) === FALSE) {
				return;
			}
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$check = function(string $case, string $accountNumber, ?string $refusal, string $type = \bank\Cashflow::CREDIT) use($regime): void {

				$eCashflow = $this->createBankCashflow($type, self::AMOUNT, $this->createMemoOf($accountNumber).' '.mt_rand(10000, 99999));

				$this->assertAllocate($regime.', '.$case, $eCashflow, $accountNumber, $refusal);

			};

			$eThirdParty = $this->createSupplier();

			$check('une cession', '757', BankLib::REASON_ACCRUAL_DISPOSAL);
			$check('un autre produit de gestion', '758', NULL);
			$check('un produit financier', '768', NULL);

			$this->assertEquals(0.0, \journal\ThirdPartyBalanceLib::getGrantReceivable(\Clock::date()), $regime.' : le décor n\'a aucune subvention à recevoir');
			$check('une subvention que rien n\'annonce', '741', NULL);

			$this->createInvoice($eThirdParty, 3000.0, '441', \journal\Operation::DEBIT, date: date('Y-m-d', strtotime(\Clock::date().' + 1 day')));
			$check('une subvention constatée après l\'opération', '741', NULL);

			$this->createInvoice($eThirdParty, 3000.0, '441', \journal\Operation::DEBIT);
			$check('une subvention à recevoir', '741', BankLib::REASON_ACCRUAL_GRANT);
			$check('une subvention rendue', '741', NULL, \bank\Cashflow::DEBIT);
			$check('un autre produit, une subvention étant à recevoir', '768', NULL);

			$this->createInvoice($eThirdParty, 3000.0, '441');
			$check('une subvention déjà versée', '741', NULL);

		});

	}

	/** La fenêtre des opérations bancaires n'accepte qu'une charge, et ne parle de facture que pour ce qui en a une. */
	public function testEachRegimeTheWindowOnlyTakesACharge(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$accounts = [
			self::ACCOUNT_PURCHASE => NULL,
			self::ACCOUNT_PRODUCT => 'accrual',
			'2154' => 'accrual',
			'768' => 'check',
			'741' => 'check',
		];

		foreach(array_keys($accounts) as $class) {
			if($this->requireAccount((string)$class) === FALSE) {
				return;
			}
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) use($accounts) {

			$regime = $this->setAccrual($accountingMode, $hasVat);
			[$from] = $this->getPeriod();

			foreach($accounts as $accountNumber => $refusal) {

				$eCashflow = $this->createCandidate($this->getMemo());

				$this->assertEquals(($refusal === NULL) ? \ReloadLayerAction::class : \FailAction::class, $this->runSaveAccounts([$eCashflow], $from, [$eCashflow['id'] => (string)$accountNumber]), $regime.', '.$accountNumber);
				$this->assertEquals(($refusal === NULL) ? NULL : 'preaccounting\Cashflow::importAccountNumber.'.$refusal.' importAccountNumber['.$eCashflow['id'].']', $this->refusal, $regime.', '.$accountNumber.' : la raison');
				$this->assertEquals(($refusal === NULL) ? (string)$accountNumber : NULL, \bank\CashflowLib::getById($eCashflow['id'])['importAccountNumber'], $regime.', '.$accountNumber.' : ce qui est gardé');

			}

		});

	}

	/** Un libellé que ses opérations passées ont toujours mis à ce compte. */
	private function createMemoOf(string $accountNumber, float $vatRate = 0.0): string {

		$memo = $this->getMemo();

		for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
			$this->createHistory($memo, $accountNumber, $vatRate);
		}

		return $memo;

	}

	private function assertAllocate(string $case, \bank\Cashflow $eCashflow, string $accountNumber, ?string $refusal): void {

		$data = $this->openAllocate($eCashflow);

		$this->assertEquals($refusal, $data->chargeRefusal, $case.' : la raison');
		$this->assertEquals(($refusal === NULL) ? [$accountNumber] : [], $data->cPatternOperation->getColumn('accountNumber'), $case.' : le compte');

	}

	/** L'à-nouveau du 441 compte une seule fois, que l'exercice qu'il reporte soit clos ou rouvert. */
	public function testAGrantReceivableIsCountedOnceAcrossYears(): void {

		if($this->requireDecor() === FALSE or $this->requirePrevious() === FALSE or $this->requireAccount('441') === FALSE) {
			return;
		}

		$this->setAccrual(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$this->createOpening($this->createSupplier(), 3000.0, \journal\Operation::DEBIT, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED), accountNumber: '441');

		foreach([\financialYear\FinancialYear::CLOSE, \financialYear\FinancialYear::OPEN] as $status) {

			// Par le modèle : aucun geste ne rouvre un exercice clos sans effacer l'ouverture du suivant
			\financialYear\FinancialYear::model()->update($this->getFinancialYearPrevious(), ['status' => $status]);
			new \ReflectionProperty(\financialYear\FinancialYearLib::class, 'cOpenFinancialYearByStructure')->setValue(NULL, []);

			$this->assertEquals($status === \financialYear\FinancialYear::OPEN, \financialYear\FinancialYearLib::getOpenFinancialYears()->find(fn(\financialYear\FinancialYear $e) => $e->is($this->getFinancialYearPrevious()))->notEmpty(), 'l\'exercice précédent est '.$status);
			$this->assertEquals(3000.0, \journal\ThirdPartyBalanceLib::getGrantReceivable(\Clock::date()), 'exercice précédent '.$status);

		}

	}

	/**
	 * Un ticket rattaché garde ses montants quand une opération passée du même libellé est allée en vente ou en
	 * immobilisation : ce compte n'entre pas dans son écriture. Il l'arrête quand l'historique est assez long pour s'y poser,
	 * et l'historique seul ne se préremplit pas à sa place.
	 */
	public function testEachRegimeAnAttachedReceiptIsNotRefusedByAnUncertainHistory(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount(self::ACCOUNT_PRODUCT) === FALSE or $this->requireAccount('2154') === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);
			$eStructure = \structure\Structure::getConnected();

			foreach([self::ACCOUNT_PRODUCT, '2154'] as $class) {

				$memo = $this->getMemo();
				$vatRate = $hasVat ? self::VAT_RATE_HISTORY : 0.0;
				$this->createHistory($memo, $class, $vatRate);

				$eCashflow = $this->createCandidate($memo);
				$this->attachProof($this->createProof(['nature' => \proof\Proof::RECEIPT]), $eCashflow);

				$data = $this->openAllocate($eCashflow);

				$this->assertTrue($data->proofWriting['used'], $regime.', '.$class.' : le ticket est repris');
				$this->assertEquals(self::AMOUNT, round($data->cPatternOperation->sum('amountIncludingVAT'), 2), $regime.', '.$class.' : son montant');
				$this->assertEquals([], BankLib::getAllocateOperations($eStructure, \bank\CashflowLib::getById($eCashflow['id']), self::AMOUNT, $this->getFinancialYear())->getColumn('accountNumber'), $regime.', '.$class.' : sans le ticket, le compte de l\'historique reste refusé');

				for($count = 1; $count < BankLib::HISTORY_MIN; $count++) {
					$this->createHistory($memo, $class, $vatRate);
				}

				$this->assertEquals(BankLib::REASON_ACCRUAL_ACCOUNT, $this->openAllocate($eCashflow)->proofWriting['refusal'] ?? NULL, $regime.', '.$class.' : un historique établi arrête le ticket');

			}

		});

	}

	/** Avec un justificatif, c'est son champ qui dit pourquoi le panneau reste vide. */
	public function testAProofExplainsTheProductRefusal(): void {

		if($this->requireDecor() === FALSE or $this->requireAccount('757') === FALSE) {
			return;
		}

		$this->setAccrual(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eCashflow = $this->createCandidate($this->createMemoOf('757', self::VAT_RATE_HISTORY));
		$this->attachProof($this->createProof(['nature' => \proof\Proof::RECEIPT]), $eCashflow);

		$data = $this->openAllocate($eCashflow);

		$this->assertEquals(BankLib::REASON_ACCRUAL_DISPOSAL, $data->proofWriting['refusal'], 'la raison va au champ du justificatif');
		$this->assertEquals([], $data->cPatternOperation->getColumn('accountNumber'), 'rien n\'est repris');

		foreach([BankLib::REASON_ACCRUAL_DISPOSAL => '462', BankLib::REASON_ACCRUAL_GRANT => '441'] as $refusal => $accountNumber) {
			$this->assertTrue(str_contains(new \proof\ProofUi()->getWritingWarning(['refusal' => $refusal] + $data->proofWriting), $accountNumber), $refusal.' mène au '.$accountNumber);
		}

	}

	/** Chaque raison qui laisse le panneau vide a sa phrase, au débit comme au crédit. */
	public function testEveryChargeRefusalIsExplained(): void {

		$method = new \ReflectionMethod(\bank\CashflowUi::class, 'getChargeRefusal');

		foreach([BankLib::REASON_SETTLEMENT, BankLib::REASON_ACCRUAL_DISPOSAL, BankLib::REASON_ACCRUAL_GRANT, ...BankLib::ACCRUAL] as $refusal) {
			foreach([\bank\Cashflow::DEBIT, \bank\Cashflow::CREDIT] as $type) {
				$this->assertTrue($method->invoke(new \bank\CashflowUi(), new \bank\Cashflow(['type' => $type]), $refusal) !== '', $refusal.', '.$type);
			}
		}

	}

	/**
	 * À l'engagement, l'opération qui prélève une échéance d'un échéancier rattaché attend sa saisie depuis la
	 * fiche, au 401 du fournisseur ; une opération qui ne règle aucune échéance reste une charge directe, jugée
	 * comme avant le lot (décidé le 2026-11-27).
	 */
	public function testEachRegimeAScheduleInstallmentWaitsForItsEntry(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$installments = [
				['date' => \Clock::date(), 'amount' => self::AMOUNT],
				['date' => date('Y-m-d', strtotime(\Clock::date().' +1 month')), 'amount' => self::AMOUNT],
			];

			$eCashflow = $this->createCandidate($this->getMemo());
			$this->attachProof($this->createProof(['nature' => \proof\Proof::PAYMENT_SCHEDULE, 'vatByRate' => NULL, 'amount' => 2 * self::AMOUNT, 'installments' => $installments]), $eCashflow);

			$this->assertEquals(BankLib::REASON_PROOF_SCHEDULE, $this->getCandidate($eCashflow)['reason'], $regime.' : l\'échéance prélevée attend sa saisie depuis l\'échéancier');

			$eCashflowOther = $this->createCandidate($this->getMemo());
			$this->attachProof($this->createProof(['nature' => \proof\Proof::PAYMENT_SCHEDULE, 'vatByRate' => NULL, 'amount' => 2 * (self::AMOUNT + 1), 'installments' => array_map(fn(array $installment) => ['amount' => self::AMOUNT + 1] + $installment, $installments)]), $eCashflowOther);

			$this->assertTrue($this->getCandidate($eCashflowOther)['reason'] !== BankLib::REASON_PROOF_SCHEDULE, $regime.' : une opération qui ne règle aucune échéance reste une charge directe');

		});

	}

	/** Une facture réglée ou modifiée entre la lecture de la liste et l'import ne reçoit pas le règlement. */
	public function testEachRegimeAnInvoiceChangedAfterTheReadingIsNotSettled(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			$changes = [
				'réglée entre-temps' => fn(\journal\Operation $eOperation) => $this->setLettered($eOperation),
				'd\'un autre montant' => fn(\journal\Operation $eOperation) => \journal\Operation::model()->update($eOperation, ['amount' => $eOperation['amount'] + 1]),
				'd\'un autre tiers' => fn(\journal\Operation $eOperation) => \journal\Operation::model()->update($eOperation, ['thirdParty' => $this->createSupplier()]),
				'à un autre compte' => fn(\journal\Operation $eOperation) => \journal\Operation::model()->update($eOperation, ['accountLabel' => \account\AccountLabelLib::pad('404')]),
				'd\'un autre sens' => fn(\journal\Operation $eOperation) => \journal\Operation::model()->update($eOperation, ['type' => \journal\Operation::DEBIT]),
			];

			foreach($changes as $change => $apply) {

				$eThirdParty = $this->createSupplier();
				$amount = $this->getAmount();

				$eOperationInvoice = $this->createInvoice($eThirdParty, $amount);
				$eCashflow = $this->createPayment($eThirdParty, $amount);

				$eCashflowCandidate = $this->getCandidate($eCashflow);

				$this->assertEquals($eOperationInvoice['id'], $eCashflowCandidate['proposal']['eOperationInvoice']['id'], $regime.', facture '.$change.' : le règlement est d\'abord proposé');

				// Par le modèle : le cas pose ce qu'un autre geste écrirait entre la lecture et l'import, sans le rejouer
				$apply($eOperationInvoice);

				$written = new \ReflectionMethod(BankLib::class, 'importOne')->invoke(NULL, $this->eStructure, $eCashflowCandidate);

				$this->assertFalse($written, $regime.', facture '.$change.' : l\'import parti de la première lecture n\'écrit pas le règlement');
				$this->assertEquals(0, $this->getWritten($eCashflow)->count(), $regime.', facture '.$change.' : aucune ligne écrite');

			}

		});

	}

	/** La synthèse du mois compte le règlement prêt, puis l'import du mois l'écrit. */
	public function testEachRegimeTheMonthCountsAndImportsTheSettlement(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			[$from, $to] = $this->getPeriod();

			$countBefore = $this->getCount($from, $to);

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$this->createInvoice($eThirdParty, $amount);
			$eCashflow = $this->createPayment($eThirdParty, $amount);

			$this->assertEquals($this->addCount($countBefore, ready: 1), $this->getCount($from, $to), $regime.' : le mois compte le règlement prêt');

			$countImport = $this->getCount($from, $to);

			$this->importOnly($eCashflow, $from, $to);

			$countAfter = $this->getCount($from, $to);

			$this->assertEquals($countImport['imported'] + 1, $countAfter['imported'], $regime.' : et le compte comme écrit');

		});

	}

	/**
	 * Une écriture du journal porte déjà la ligne de banque de l'opération, sans que rien ne les relie. L'import n'a pas de
	 * case à cocher : ni le règlement de la facture ni la charge de l'historique ne s'écrivent, et l'opération reste à
	 * attribuer. Une opération décochée le reste, et l'opération redevient prête sans l'écriture.
	 */
	public function testEachRegimeABankLineAlreadyWrittenKeepsThePayment(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			[$from, $to] = $this->getPeriod();

			$eThirdParty = $this->createSupplier();
			$amount = $this->getAmount();

			$eOperationInvoice = $this->createInvoice($eThirdParty, $amount);
			$eCashflowSettlement = $this->createPayment($eThirdParty, $amount);

			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			}

			$eCashflowCharge = $this->createCandidate($memo);
			$this->setSuggestedThirdParty($eCashflowCharge, $this->createSupplier());

			$countBefore = $this->getCount($from, $to);

			$this->assertEquals([NULL, NULL], [$this->getCandidate($eCashflowSettlement)['reason'], $this->getCandidate($eCashflowCharge)['reason']], $regime.' : le règlement et la charge sont prêts');

			$hashes = [$this->createWritten($amount), $this->createWritten(self::AMOUNT)];

			$this->assertEquals([BankLib::REASON_BANK_LINE, BankLib::REASON_BANK_LINE], [$this->getCandidate($eCashflowSettlement)['reason'], $this->getCandidate($eCashflowCharge)['reason']], $regime.' : une écriture à leur montant les garde à attribuer');
			$this->assertEquals($this->addCount($countBefore, ready: -2, unproposed: 2), $this->getCount($from, $to), $regime.' : le mois ne les compte plus prêtes');

			$this->assertEquals(0, $this->importOnly($eCashflowSettlement, $from, $to), $regime.' : l\'import n\'écrit rien');
			$this->assertEquals([[NULL, NULL], 0], [$this->getLettering($eOperationInvoice), $this->getWritten($eCashflowSettlement)->count()], $regime.' : la facture reste ouverte et l\'opération sans écriture');

			$eCashflowCharge['declined'] = TRUE;
			\bank\CashflowLib::update($eCashflowCharge, ['declined']);

			$this->assertEquals(BankLib::REASON_DECLINED, $this->getCandidate($eCashflowCharge)['reason'], $regime.' : décochée, la charge reste décochée');

			// Par le modèle, comme le groupe : supprimer une écriture par la page n'est pas l'objet du cas
			\journal\Operation::model()->whereHash('IN', $hashes)->delete();

			$this->assertEquals(NULL, $this->getCandidate($eCashflowSettlement)['reason'], $regime.' : sans l\'écriture, le règlement est de nouveau prêt');

		});

	}

	/**
	 * Une opération peut-être déjà au journal n'a pas de champ dans la fenêtre : un compte n'en ferait rien importer. Sans
	 * l'écriture, elle est prête.
	 */
	public function testEachRegimeABankLineAlreadyWrittenHasNoField(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->eachAccrualRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setAccrual($accountingMode, $hasVat);

			[$from, $to] = $this->getPeriod();
			$memo = $this->getMemo();

			for($i = 0; $i < BankLib::HISTORY_MIN; $i++) {
				$this->createHistory($memo, self::ACCOUNT_PURCHASE);
			}

			$eCashflow = $this->createCandidate($memo);
			$this->setSuggestedThirdParty($eCashflow, $this->createSupplier());

			$hash = $this->createWritten(self::AMOUNT);

			$cCashflow = BankLib::getUnproposed(\structure\Structure::getConnected(), $from, $to);
			$this->assertEquals([FALSE, NULL], [$cCashflow[$eCashflow['id']]['isAccountChoosable'], $cCashflow[$eCashflow['id']]['proposal']], $regime.' : l\'opération est dans la fenêtre, sans champ ni compte proposé');

			// Par le modèle, comme le groupe : supprimer une écriture par la page n'est pas l'objet du cas
			\journal\Operation::model()->whereHash($hash)->delete();

			$this->assertFalse(BankLib::getUnproposed(\structure\Structure::getConnected(), $from, $to)->offsetExists($eCashflow['id']), $regime.' : sans l\'écriture, elle est prête et n\'y est plus');

		});

	}

	private function requireDecor(): bool {

		return (
			$this->requireAllocationDecor(-1 * self::AMOUNT, self::ACCOUNT_PURCHASE) and
			$this->requireAccount(self::ACCOUNT_SUPPLIER)
		);

	}

	/** L'exercice précédent, qui porte les lignes d'origine des à-nouveaux. */
	private function requirePrevious(): bool {

		return $this->assertTrue($this->getFinancialYearPrevious()->notEmpty(), 'la structure '.static::STRUCTURE.' a un exercice avant celui du jour');

	}

	private function getFinancialYearPrevious(): \financialYear\FinancialYear {

		return $this->once('financialYearPrevious', fn() => \financialYear\FinancialYearLib::getPreviousFinancialYear($this->getFinancialYear()));

	}

	/**
	 * Les régimes de eachRegime() qui admettent l'engagement : le livre des recettes impose la trésorerie au
	 * premier build() de l'exercice (`FinancialYear::properties()`, étape cashReceipts), et un cas qui l'y poserait
	 * éprouverait un exercice que le produit ne laisse pas naître.
	 */
	private function eachAccrualRegime(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				$scenario($accountingMode, $hasVat);
			}

		});

	}

	private function setAccrual(string $accountingMode, bool $hasVat): string {

		$this->setRegime($accountingMode, $hasVat, \financialYear\FinancialYear::ACCRUAL);

		$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

		$this->assertTrue(\financialYear\FinancialYearLib::getCurrentOpenFinancialYear()->isAccrualEnabled(), $regime.' : l\'exercice du décor est à l\'engagement');

		return $regime;

	}

	/** Un montant au centime qu'aucune facture ni opération de la dev ne porte déjà. */
	private function getAmount(): float {

		return round(mt_rand(1000000, 9999999) / 100, 2);

	}

	private function createSupplier(?string $siren = NULL): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Fournisseur engagement '.uniqid(), 'siren' => $siren]);
		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, que uniqid() rend unique, et le SIREN que le cas tire lui-même

		return $eThirdParty;

	}

	/** Une ligne fournisseur seule dans son groupe, telle qu'une facture saisie ou importée la pose. */
	private function createInvoice(\thirdParty\ThirdParty $eThirdParty, float $amount, string $accountNumber = self::ACCOUNT_SUPPLIER, string $type = \journal\Operation::CREDIT, string $hashLetter = \journal\JournalSetting::HASH_LETTER_WRITE, string $date = ''): \journal\Operation {

		$date = ($date === '') ? \Clock::date() : $date;

		$eOperation = \journal\OperationLib::createFromValues([
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BUY)['id'],
			'hash' => \journal\OperationLib::generateHash($hashLetter),
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'thirdParty' => $eThirdParty['id'],
			'date' => $date,
			'paymentDate' => NULL,
			'description' => 'Facture du décor',
			'document' => 'FA-'.uniqid(),
			'documentDate' => $date,
			'amount' => $amount,
			'type' => $type,
			'vatRate' => 0,
		]);

		return \journal\OperationLib::getById($eOperation['id']);

	}

	/**
	 * Une ligne fournisseur de l'exercice précédent et son à-nouveau, tels que l'ouverture les pose : même
	 * compte, même tiers, même pièce, l'à-nouveau sous le groupe commun de l'ouverture.
	 *
	 * @return \journal\Operation[] la ligne d'origine, puis l'à-nouveau
	 */
	private function createOpening(\thirdParty\ThirdParty $eThirdParty, float $amount, string $type, string $hashOpening, string $hashLetter = \journal\JournalSetting::HASH_LETTER_WRITE, string $accountNumber = self::ACCOUNT_SUPPLIER): array {

		$eFinancialYearPrevious = $this->getFinancialYearPrevious();
		$eFinancialYear = $this->getFinancialYear();

		$document = 'FA-'.uniqid();
		$documentDate = date('Y-m-d', strtotime($eFinancialYearPrevious['endDate'].' - 10 days'));

		$values = [
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'thirdParty' => $eThirdParty,
			'description' => 'Facture reportée du décor',
			'document' => $document,
			'documentDate' => $documentDate,
			'amount' => $amount,
			'type' => $type,
			'vatRate' => 0.0,
		];

		$eOperationOrigin = new \journal\Operation($values + [
			'financialYear' => $eFinancialYearPrevious,
			'hash' => \journal\OperationLib::generateHash($hashLetter),
			'date' => $documentDate,
			'isOpening' => FALSE,
		]);

		$eOperationOpening = new \journal\Operation($values + [
			'financialYear' => $eFinancialYear,
			'hash' => $hashOpening,
			'date' => $eFinancialYear['startDate'],
			'isOpening' => TRUE,
		]);

		// Par createCollection(), le chemin des générateurs : l'exercice précédent est clos, `create()` le refuserait,
		// et build() ne construit pas `isOpening`, que seule l'ouverture pose
		\journal\OperationLib::createCollection(new \Collection([$eOperationOrigin, $eOperationOpening]));

		// L'insertion d'une collection ne rend pas les identifiants : les deux lignes se relisent par leur groupe
		foreach([$eOperationOrigin, $eOperationOpening] as $eOperation) {

			$eOperation['id'] = \journal\Operation::model()
				->whereFinancialYear($eOperation['financialYear'])
				->whereHash($eOperation['hash'])
				->whereDocument($document)
				->getValue('id');

		}

		return [$eOperationOrigin, $eOperationOpening];

	}

	/** L'opération du mois que la banque attribue au tiers, avec un moyen de paiement reconnu. */
	private function createPayment(\thirdParty\ThirdParty $eThirdParty, float $amount, string $type = \bank\Cashflow::DEBIT): \bank\Cashflow {

		$amountSigned = match($type) {
			\bank\Cashflow::DEBIT => -1 * $amount,
			\bank\Cashflow::CREDIT => $amount,
		};

		$eCashflow = $this->createBankCashflow($type, $amountSigned, $this->getMemo());

		$eCashflow['suggestedMethod'] = $this->getMethod();

		// Par le modèle : le moyen se déduit à l'import du relevé, qu'aucun geste ne rejoue sur une opération posée
		\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

		if($eThirdParty->notEmpty()) {
			$this->setSuggestedThirdParty($eCashflow, $eThirdParty);
		}

		return $eCashflow;

	}

	/** Une lettre partielle sur la ligne, comme un règlement partiel la pose (`LetteringLib`, lettre en minuscules sans date). */
	private function setPartial(\journal\Operation $eOperation): \journal\Operation {

		// Par le modèle : seul `LetteringLib` écrit la lettre, et il lui faudrait un règlement partiel que le cas n'éprouve pas
		\journal\Operation::model()->update($eOperation, ['lettering' => 'zz', 'letteredAt' => NULL]);

		return $eOperation;

	}

	/** Une lettre soldée sur la ligne, comme un règlement complet la pose. */
	private function setLettered(\journal\Operation $eOperation): void {

		// Par le modèle, pour la même raison que setPartial()
		\journal\Operation::model()->update($eOperation, ['lettering' => 'ZZ', 'letteredAt' => \Clock::date()]);

	}

	/** Le règlement saisi au journal avec sa ligne de banque, que rien ne relie à une opération : son groupe. */
	private function createWritten(float $amount): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[self::ACCOUNT_SUPPLIER, \journal\Operation::DEBIT], [\account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::CREDIT]] as [$class, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $this->getFinancialYear(),
				'journalCode' => $this->getJournalCode(-1 * $amount),
				'hash' => $hash,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'thirdParty' => new \thirdParty\ThirdParty(),
				'date' => \Clock::date(),
				'occurredAt' => \Clock::date(),
				'description' => 'Règlement saisi à la main',
				'amount' => $amount,
				'type' => $type,
			]);

			// Sans OperationLib : la saisie valide le compte contre le plan, qui n'est pas l'objet du cas
			\journal\Operation::model()->insert($eOperation);

		}

		return $hash;

	}

	/** Les lignes que l'import a écrites pour l'opération. */
	private function getWritten(\bank\Cashflow $eCashflow): \Collection {

		$operations = \journal\OperationCashflow::model()
			->whereCashflow($eCashflow)
			->getColumn('operation');

		$hashes = \journal\Operation::model()
			->whereId('IN', $operations)
			->getColumn('hash');

		return \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'type', 'amount', 'thirdParty', 'document', 'journalCode', 'lettering', 'letteredAt'])
			->whereHash('IN', array_values(array_unique($hashes)))
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function describe(\Collection $cOperation): array {

		$lines = [];

		foreach($cOperation as $eOperation) {
			$lines[] = [$eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount'], $eOperation['thirdParty']['id'], $eOperation['document']];
		}

		return $lines;

	}

	/** @return array{0: ?string, 1: ?string} la lettre et sa date, relues en base */
	private function getLettering(\journal\Operation $eOperation): array {

		$eOperationRead = \journal\Operation::model()
			->select(['lettering', 'letteredAt'])
			->whereId($eOperation['id'])
			->get();

		return [$eOperationRead['lettering'], $eOperationRead['letteredAt']];

	}

	/** Les lignes portent la même lettre soldée, en majuscules et datée. */
	private function assertSettled(array $operations, string $message): void {

		$letterings = array_map(fn(\journal\Operation $eOperation) => $this->getLettering($eOperation), $operations);

		$this->assertEquals(1, count(array_unique(array_column($letterings, 0))), $message.' portent la même lettre');
		$this->assertTrue($letterings[0][0] !== NULL and \journal\LetteringLib::isPartial($letterings[0][0]) === FALSE, $message.' : une lettre soldée');
		$this->assertTrue($letterings[0][1] !== NULL, $message.' : datée');

	}

	/** Les lignes de la liste, réduites au compte, au débit et au crédit. */
	private function getEntries(\bank\Cashflow $eCashflow): array {

		return array_map(fn(array $entry) => [
			$entry[FecLib::FEC_COLUMN_ACCOUNT_LABEL],
			$entry[FecLib::FEC_COLUMN_DEBIT],
			$entry[FecLib::FEC_COLUMN_CREDIT],
		], $eCashflow['operations']);

	}

}
?>
