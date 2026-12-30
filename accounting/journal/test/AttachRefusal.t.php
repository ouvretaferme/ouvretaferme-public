<?php
namespace journal;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * En trésorerie et au livre des recettes, une écriture ne se rattache qu'à une opération bancaire de son exercice, que
 * rien n'a encore traitée, et le compte d'un cahier de caisse ne reçoit que ce que le cahier écrit. Le journal et la banque
 * posent le même geste, ils répondent donc par le même refus (`OperationLib::validateAttach()`).
 *
 * Défaut relevé le 2026-12-22 : la banque refusait, le journal finissait en erreur sur une opération de janvier ou déjà
 * traitée, et passait quand les écritures choisies étaient de deux exercices ou sur le compte d'un cahier.
 *
 * Les pages sont rejouées pour de vrai (`PageReplayFixture`), sur l'exercice choisi en mémoire : le passer dans
 * l'adresse l'enregistrerait dans Redis comme l'exercice affiché du compte du décor, que la transaction ne remet pas.
 *
 * À l'engagement, le rattachement pose un lien sans rien écrire (`OperationLib::getLinkRefusal()`, éprouvé par
 * `bank/test/CashflowLinkPiece.t.php`) : un chèque de décembre y reçoit son débit de janvier, et les refus ci-dessus ne
 * doivent pas l'atteindre.
 *
 * Le panneau du journal ne propose que ce que l'envoi accepte. La recherche par mots n'est pas jouée : MySQL n'indexe le
 * libellé d'une opération qu'une fois la transaction validée. Les opérations déjà cochées, que le panneau relit à chaque
 * recherche, passent par le même filtre (`CashflowLib::getAttachableModel()`), et c'est par elles qu'il est éprouvé.
 *
 * Décor : F5, trois exercices qui se suivent, posés dans la transaction à des années lointaines, leur régime et
 * l'assujettissement tour à tour. Les écritures sont de celui du milieu.
 *
 * Lancement : dev/test package=journal file=AttachRefusal
 */
class AttachRefusalTest extends \bank\BankFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	private const ROUTES = ['bank/cashflow', 'journal/operations'];

	private const ACCOUNT_CHARGE = '627';

	private const ACCOUNT_RECEIPT = '701';

	/** Chaque refus, et le champ du formulaire sous lequel son message s'affiche. */
	private const FINANCIAL_YEAR = ['bank', 'Cashflow::operationsFinancialYearForAttach', 'operation'];
	private const REGISTER = ['bank', 'Cashflow::operationsRegisterForAttach', 'operation'];
	private const CASHFLOW_LINKED = ['journal', 'Operation::attach.cashflowLinked', 'cashflow'];
	private const CASHFLOW_CLOSED = ['journal', 'Operation::attach.cashflowClosed', 'cashflow'];

	/** Le produit garde en mémoire l'assujettissement de setRegime(), que la transaction ne remet pas. */
	public function tearDown(): void {

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	public function testACashflowOutsideTheYearIsRefused(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			foreach(self::ROUTES as $route) {

				foreach(['janvier suivant' => '1971-01-05', 'veille de l\'ouverture' => '1969-12-31'] as $name => $date) {

					$labelCase = $label.', '.$route.', dépense, '.$name.' : ';

					$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 120.0);

					$this->assertRefused($labelCase, self::FINANCIAL_YEAR, $route, $financialYears, [$eOperation], [$this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Hors exercice', $date)]);
					$this->assertAttached($labelCase.'la même écriture, une opération de l\'exercice, ', $route, $financialYears, [$eOperation], [$this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Dans l\'exercice', '1970-12-31')]);

					$labelCase = $label.', '.$route.', recette, '.$name.' : ';

					$eOperationReceipt = $this->createEntry($financialYears[1], '1970-11-30', 340.0, self::ACCOUNT_RECEIPT, Operation::CREDIT);

					$this->assertRefused($labelCase, self::FINANCIAL_YEAR, $route, $financialYears, [$eOperationReceipt], [$this->createBankCashflow(\bank\Cashflow::CREDIT, 340.0, 'Encaissée hors exercice', $date)]);
					$this->assertAttached($labelCase.'la même écriture, une opération de l\'exercice, ', $route, $financialYears, [$eOperationReceipt], [$this->createBankCashflow(\bank\Cashflow::CREDIT, 340.0, 'Encaissée dans l\'exercice', '1970-12-31')]);

				}

			}

		});

	}

	/** L'exercice, et non l'année civile : de juillet à juin, une opération de janvier règle une écriture de l'automne. */
	public function testAYearThatDoesNotEndInDecember(): void {

		$financialYears = $this->createFinancialYears('07-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			foreach(self::ROUTES as $route) {

				foreach([
					'1970-06-30' => FALSE,
					'1970-07-01' => TRUE,
					'1971-01-05' => TRUE,
					'1971-06-30' => TRUE,
					'1971-07-01' => FALSE,
				] as $date => $isInside) {

					$labelCase = $label.', '.$route.', '.$date.' : ';

					$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 120.0);
					$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Exercice décalé', $date);

					if($isInside) {
						$this->assertAttached($labelCase, $route, $financialYears, [$eOperation], [$eCashflow]);
					} else {
						$this->assertRefused($labelCase, self::FINANCIAL_YEAR, $route, $financialYears, [$eOperation], [$eCashflow]);
					}

				}

			}

		});

	}

	/** Le journal rattache plusieurs opérations d'un coup : une seule hors de l'exercice les retient toutes. */
	public function testOneCashflowOutsideTheYearHoldsTheOthers(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			foreach(['en dernier' => '1971-01-05', 'en premier' => '1969-12-31'] as $name => $date) {

				$labelCase = $label.', '.$name.' : ';

				$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 200.0);
				$eCashflowInside = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Premier paiement', '1970-12-20');
				$eCashflowOutside = $this->createBankCashflow(\bank\Cashflow::DEBIT, -80.0, 'Second paiement', $date);

				$cashflows = match($name) {
					'en dernier' => [$eCashflowInside, $eCashflowOutside],
					'en premier' => [$eCashflowOutside, $eCashflowInside],
				};

				$this->assertRefused($labelCase, self::FINANCIAL_YEAR, 'journal/operations', $financialYears, [$eOperation], $cashflows);
				$this->assertAttached($labelCase.'toutes deux dans l\'exercice, ', 'journal/operations', $financialYears, [$eOperation], [$eCashflowInside, $this->createBankCashflow(\bank\Cashflow::DEBIT, -80.0, 'Second paiement', '1970-12-28')]);

			}

		});

	}

	/** Une seule opération ne règle pas deux exercices : chaque écriture répond du sien, quel que soit l'ordre des écritures. */
	public function testEntriesOfTwoYearsAreRefused(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			foreach(self::ROUTES as $route) {

				foreach(['1970-12-31', '1971-01-05'] as $date) {

					foreach(['la plus ancienne d\'abord' => [0, 1], 'la plus récente d\'abord' => [1, 0]] as $name => $order) {

						$labelCase = $label.', '.$route.', opération du '.$date.', '.$name.' : ';

						$operations = [];

						foreach($order as $position) {
							$operations[] = $this->createEntry($financialYears[1 + $position], ['1970-11-30', '1971-01-04'][$position], 60.0);
						}

						$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Deux exercices', $date);

						$this->assertRefused($labelCase, self::FINANCIAL_YEAR, $route, $financialYears, $operations, [$eCashflow]);

					}

				}

			}

		});

	}

	/**
	 * Une écriture passée sur le compte avant l'ouverture du cahier : le retrait s'écrit au cahier, que la banque
	 * compterait sinon une seconde fois. Un cahier désactivé ne tient plus son compte.
	 */
	public function testAnEntryOnARegisterAccountIsRefused(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$accountNumber = \cash\RegisterLib::getAccountNumberFree('531', new \cash\Register());
		$eRegister = $this->createRegisterOn($accountNumber);

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears, $accountNumber, $eRegister) {

			foreach(self::ROUTES as $route) {

				$labelCase = $label.', '.$route.' : ';

				$eOperationCharge = $this->createEntry($financialYears[1], '1970-11-30', 20.0);
				$eOperationRegister = $this->createEntry($financialYears[1], '1970-11-30', 100.0, $accountNumber);
				$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Retrait d\'espèces', '1970-12-02');

				$thrown = $this->assertRefused($labelCase, self::REGISTER, $route, $financialYears, [$eOperationCharge, $eOperationRegister], [$eCashflow]);

				$named = ($thrown instanceof \FailAction) ? array_map(fn(\Element $e) => $e['id'], $thrown->getFailWatch()->get()[0][2]) : [];
				$this->assertEquals([$eRegister['id'], $eOperationRegister['id']], $named, $labelCase.'le message nomme le cahier et l\'écriture en cause, pas sa voisine');

				$this->setRegisterStatus($eRegister, \cash\Register::INACTIVE);
				$this->assertAttached($labelCase.'cahier désactivé, ', $route, $financialYears, [$eOperationCharge, $eOperationRegister], [$eCashflow]);
				$this->setRegisterStatus($eRegister, \cash\Register::ACTIVE);

			}

		});

	}

	/** Les deux refus sont dits ensemble : la personne qui corrige la date découvrirait sinon le cahier à l'envoi suivant. */
	public function testAnEntryOutsideTheYearAndOnARegisterGetsBothRefusals(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$accountNumber = \cash\RegisterLib::getAccountNumberFree('531', new \cash\Register());
		$eRegister = $this->createRegisterOn($accountNumber);

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears, $accountNumber, $eRegister) {

			foreach(self::ROUTES as $route) {

				$labelCase = $label.', '.$route.' : ';

				$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 100.0, $accountNumber);
				$eCashflowOutside = $this->createBankCashflow(\bank\Cashflow::DEBIT, -100.0, 'Retrait de janvier', '1971-01-05');
				$eCashflowInside = $this->createBankCashflow(\bank\Cashflow::DEBIT, -100.0, 'Retrait de décembre', '1970-12-02');

				$this->assertRefusedByAll($labelCase, [self::FINANCIAL_YEAR, self::REGISTER], $route, $financialYears, [$eOperation], [$eCashflowOutside]);
				$this->assertRefused($labelCase.'opération de l\'exercice, ', self::REGISTER, $route, $financialYears, [$eOperation], [$eCashflowInside]);

				$this->setRegisterStatus($eRegister, \cash\Register::INACTIVE);
				$this->assertRefused($labelCase.'cahier désactivé, ', self::FINANCIAL_YEAR, $route, $financialYears, [$eOperation], [$eCashflowOutside]);
				$this->assertAttached($labelCase.'cahier désactivé et opération de l\'exercice, ', $route, $financialYears, [$eOperation], [$eCashflowInside]);
				$this->setRegisterStatus($eRegister, \cash\Register::ACTIVE);

			}

		});

	}

	/**
	 * Le livre des recettes se tient par année, les autres tenues par exercice comptable. Le refus parle des écritures
	 * choisies, quelle que soit la tenue de l'exercice affiché.
	 */
	public function testTheRefusalNamesThePeriodOfTheEntries(): void {

		$financialYears = $this->createFinancialYears('01-01');
		$year = 'Choisissez une opération bancaire et des écritures de la même année.';
		$financialYear = 'Choisissez une opération bancaire et des écritures du même exercice comptable.';

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($financialYears, $year, $financialYear) {

			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
			$other = $isCashReceipts ? \financialYear\FinancialYear::ACCOUNTING : \financialYear\FinancialYear::CASH_RECEIPTS;

			foreach(['de la même tenue' => $accountingMode, 'd\'une autre tenue' => $other] as $name => $modeAround) {

				$this->setRegime($financialYears, $modeAround, \financialYear\FinancialYear::CASH, $hasVat);
				$this->setRegime([$financialYears[1]], $accountingMode, \financialYear\FinancialYear::CASH, $hasVat);

				foreach(self::ROUTES as $route) {

					$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$route.', exercice affiché '.$name.' : ';

					$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 120.0);
					$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Janvier', '1971-01-05');

					$thrown = $this->attach($route, $financialYears, [$eOperation], [$eCashflow], $financialYears[2]);

					$this->assertEquals([$isCashReceipts ? $year : $financialYear], $this->getMessages($thrown), $label.'le refus de la date, '.$this->describeThrown($thrown));

				}

			}

			// L'année ne vaut que si toutes les écritures choisies sont au livre
			foreach(self::ROUTES as $route) {

				$operations = [$this->createEntry($financialYears[1], '1970-11-30', 60.0), $this->createEntry($financialYears[2], '1971-01-04', 60.0)];
				$thrown = $this->attach($route, $financialYears, $operations, [$this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Deux tenues', '1971-01-05')]);

				$this->assertEquals([$financialYear], $this->getMessages($thrown), $accountingMode.', '.$route.', des écritures de deux tenues : le refus de la date, '.$this->describeThrown($thrown));

			}

		});

	}

	/** Le refus d'une écriture d'un exercice clos nomme la période comme celui de la date. */
	public function testTheClosedRefusalNamesThePeriodOfTheEntries(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($financialYears) {

			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->setRegime($financialYears, $isCashReceipts ? \financialYear\FinancialYear::ACCOUNTING : \financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH, $hasVat);
			$this->setRegime([$financialYears[1]], $accountingMode, \financialYear\FinancialYear::CASH, $hasVat);

			$operations = [];

			foreach(self::ROUTES as $route) {
				$operations[$route] = $this->createEntry($financialYears[1], '1970-11-30', 120.0);
			}

			$this->setFinancialYearStatus($financialYears[1], \financialYear\FinancialYear::CLOSE);

			foreach($operations as $route => $eOperation) {

				$thrown = $this->attach($route, $financialYears, [$eOperation], [$this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Exercice clos', '1971-01-05')], $financialYears[2]);

				$this->assertEquals([
					$isCashReceipts ?
						'Ces écritures appartiennent à une année clôturée et ne peuvent plus être rattachées à une opération bancaire.' :
						'Ces écritures appartiennent à un exercice comptable clôturé et ne peuvent plus être rattachées à une opération bancaire.',
					$isCashReceipts ?
						'Choisissez une opération bancaire et des écritures de la même année.' :
						'Choisissez une opération bancaire et des écritures du même exercice comptable.',
				], $this->getMessages($thrown), $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$route.' : les deux refus, '.$this->describeThrown($thrown));

			}

			$this->setFinancialYearStatus($financialYears[1], \financialYear\FinancialYear::OPEN);

		});

	}

	/**
	 * L'explication en tête de chaque panneau ne dit que ce que le rattachement fait : le livre des recettes ne montre pas la
	 * contrepartie de banque, l'engagement ne l'écrit pas. Elle ne dépend de personne : qui avait masqué l'ancienne astuce
	 * la voit aussi.
	 */
	public function testTheExplanationIsTrueForEachBookkeeping(): void {

		$financialYears = $this->createFinancialYears('01-01');

		foreach(['accounting-operation-attach', 'accounting-cashflow-attach'] as $tip) {
			\structure\TipLib::changeStatus($this->getOwner(), $tip, 'closed');
		}

		$severalTitle = '<div class="util-block-info"><h4>Rattacher à plusieurs opérations bancaires</h4>';
		$several = 'Vous pouvez rattacher une écriture à plusieurs opérations, des frais du mois réglés en plusieurs prélèvements par exemple.';
		$counterpart = 'Chaque opération choisie reçoit sa contrepartie en compte <b>512</b>.';
		$existingTitle = '<div class="util-block-info"><h4>Rattacher à des écritures déjà saisies</h4>';
		$existing = 'Seule cette contrepartie sera créée.';

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears, $severalTitle, $several, $counterpart, $existingTitle, $existing) {

			$isCashReceipts = str_starts_with($label, \financialYear\FinancialYear::CASH_RECEIPTS);

			$journal = $this->getPanelBody('journal/operations', $financialYears[1], ['ids' => [(string)$this->createEntry($financialYears[1], '1970-11-30', 120.0)['id']]]);

			$this->assertEquals([1, 1, $isCashReceipts ? 0 : 1], [substr_count($journal, $severalTitle), substr_count($journal, $several), substr_count($journal, $counterpart)], $label.' : au journal, plusieurs opérations, et leur contrepartie hors du livre');

			$bank = $this->getPanelBody('bank/cashflow', $financialYears[1], ['id' => (string)$this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Explication', '1970-12-02')['id']]);

			$this->assertEquals($isCashReceipts ? [0, 0] : [1, 1], [substr_count($bank, $existingTitle), substr_count($bank, $existing)], $label.' : à la banque, la contrepartie hors du livre');

			$this->assertFalse(str_contains($journal.$bank, '/structure/tip:'), $label.' : sans aide ni « Masquer »');

		});

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($financialYears, $severalTitle, $existingTitle) {

			// Le livre des recettes ne se tient pas à l'engagement
			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$this->setRegime($financialYears, $accountingMode, \financialYear\FinancialYear::ACCRUAL, $hasVat);

			$label = 'engagement'.($hasVat ? ', assujettie' : ', non assujettie');

			$journal = $this->getPanelBody('journal/operations', $financialYears[1], ['ids' => [(string)$this->createPieceWithBank($financialYears[1], '1970-12-28', 120.0)['id']]]);
			$bank = $this->getPanelBody('bank/cashflow', $financialYears[1], ['id' => (string)$this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Explication', '1970-12-30')['id']]);

			$this->assertFalse(str_contains($journal, $severalTitle) or str_contains($bank, $existingTitle), $label.' : aucune explication d\'une contrepartie');
			$this->assertTrue(str_contains($journal, 'Écriture à rattacher') and str_contains($bank, 'Explication'), $label.' : les deux panneaux sont affichés');

		});

	}

	/**
	 * L'opération traitée ailleurs pendant que le panneau du journal est ouvert, ou l'envoi fait deux fois. La banque ne
	 * rouvre pas une opération traitée, son panneau ne se joue donc pas ici.
	 */
	public function testACashflowAlreadyTreatedIsRefused(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			$route = 'journal/operations';

			$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 120.0);
			$eOperationOther = $this->createEntry($financialYears[1], '1970-11-30', 120.0);
			$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Déjà traitée', '1970-12-02');

			$this->assertAttached($label.', depuis la banque : ', 'bank/cashflow', $financialYears, [$eOperationOther], [$eCashflow]);

			$this->assertRefused($label.', une autre écriture : ', self::CASHFLOW_LINKED, $route, $financialYears, [$eOperation], [$eCashflow]);
			$this->assertRefused($label.', le même envoi : ', self::CASHFLOW_LINKED, $route, $financialYears, [$eOperationOther], [$eCashflow]);

			// La page range les opérations par date : la traitée est jugée où qu'elle tombe
			foreach(['1970-12-01', '1970-12-03'] as $date) {

				$eCashflowFree = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Encore libre', $date);

				$this->assertRefused($label.', cochée avec une opération libre du '.$date.' : ', self::CASHFLOW_LINKED, $route, $financialYears, [$eOperation], [$eCashflowFree, $eCashflow]);

			}

			$this->assertAttached($label.', l\'opération libre seule : ', $route, $financialYears, [$eOperation], [$eCashflowFree]);

			$eOperationClosed = $this->createEntry($financialYears[1], '1970-11-30', 120.0);

			// Le seul message est celui qui dit de choisir une autre opération : sa date ne se corrige plus
			$eCashflowOutside = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Traitée en janvier', '1971-01-05');
			$this->assertAttached($label.', en janvier, depuis la banque : ', 'bank/cashflow', $financialYears, [$this->createEntry($financialYears[2], '1971-01-04', 120.0)], [$eCashflowOutside]);
			$this->assertRefused($label.', traitée et hors de l\'exercice : ', self::CASHFLOW_LINKED, $route, $financialYears, [$eOperationClosed], [$eCashflowOutside]);

			$eCashflowReconciled = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Rapprochée en entier', '1970-12-04');
			$eReconciliation = $this->reconciliate($eCashflowReconciled, \bank\Cashflow::TOTAL, 120.0);

			$this->assertRefused($label.', rapprochée d\'une facture en entier : ', self::CASHFLOW_CLOSED, $route, $financialYears, [$eOperationClosed], [$eCashflowReconciled]);

			\bank\ReconciliationLib::delete($eReconciliation);

			$this->assertAttached($label.', son rapprochement annulé : ', $route, $financialYears, [$eOperationClosed], [$eCashflowReconciled]);

			$eCashflowDeleted = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Supprimée', '1970-12-04');

			// Sans CashflowLib : l'état que laisse la suppression à l'écran
			\bank\Cashflow::model()->whereId($eCashflowDeleted)->update(['status' => \bank\Cashflow::DELETED]);

			$this->assertRefused($label.', supprimée : ', self::CASHFLOW_CLOSED, $route, $financialYears, [$this->createEntry($financialYears[1], '1970-11-30', 120.0)], [$eCashflowDeleted]);

		});

	}

	/** Une opération qui règle une facture et autre chose : le rapprochement de la facture laisse le reste à rattacher. */
	public function testACashflowReconciledInPartIsAttachedForItsRest(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			foreach(self::ROUTES as $route) {

				$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 75.0);
				$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Rapprochée en partie', '1970-12-04');
				$this->reconciliate($eCashflow, \bank\Cashflow::PARTIAL, 45.0);

				$this->assertAttached($label.', '.$route.', 45 € rapprochés sur 120 : ', $route, $financialYears, [$eOperation], [$eCashflow], amountBank: 75.0);

			}

		});

	}

	/**
	 * Le panneau du journal propose une opération si et seulement si l'envoi la prend. Rapprochée en entier, elle restait
	 * proposée, et « Rattacher » répondait d'en choisir une autre.
	 */
	public function testThePanelOffersOnlyWhatTheSubmitTakes(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachWritingBookkeeping($financialYears, function(string $label) use($financialYears) {

			$eOperation = $this->createEntry($financialYears[1], '1970-11-30', 75.0);

			$cashflows = [
				'libre' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -75.0, 'Libre', '1970-12-04'),
				'rapprochée en partie' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'En partie', '1970-12-04'),
				'rapprochée en entier' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -75.0, 'En entier', '1970-12-04'),
				'rapprochement annulé' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -75.0, 'Annulé', '1970-12-04'),
				'déjà rattachée' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -75.0, 'Rattachée', '1970-12-04'),
				'supprimée' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -75.0, 'Supprimée', '1970-12-04'),
			];

			$this->reconciliate($cashflows['rapprochée en partie'], \bank\Cashflow::PARTIAL, 45.0);
			$this->reconciliate($cashflows['rapprochée en entier'], \bank\Cashflow::TOTAL, 75.0);
			\bank\ReconciliationLib::delete($this->reconciliate($cashflows['rapprochement annulé'], \bank\Cashflow::TOTAL, 75.0));
			$this->attach('journal/operations', $financialYears, [$this->createEntry($financialYears[1], '1970-11-30', 75.0)], [$cashflows['déjà rattachée']]);

			// Sans CashflowLib : l'état que laisse la suppression à l'écran
			\bank\Cashflow::model()->whereId($cashflows['supprimée'])->update(['status' => \bank\Cashflow::DELETED]);

			$cCashflow = $this->readPanel('queryCashflowForAttach', 'POST', $financialYears[1], [
				'operations' => [(string)$eOperation['id']],
				'cashflow' => array_values(array_map(fn(\bank\Cashflow $eCashflow) => (string)$eCashflow['id'], $cashflows)),
				'query' => '',
			]);

			$this->assertEquals(['libre', 'rapprochée en partie', 'rapprochement annulé'], $this->getOffered($cCashflow, $cashflows), $label.' : le panneau propose ce qui a un reste');
			$this->assertShownForItsRest($label.' : ', $cCashflow, $cashflows['rapprochée en partie'], -75.0, isLink: FALSE);

			foreach($cashflows as $name => $eCashflow) {
				$this->assertEquals($cCashflow->offsetExists($eCashflow['id']), $this->acceptAttach([$eOperation], [$eCashflow]), $label.', '.$name.' : l\'envoi répond comme le panneau');
			}

		});

	}

	/** À l'engagement, le panneau cherche par la ligne de banque de l'écriture : elle répond au reste d'une partielle, à rien d'une entière. */
	public function testTheAccrualPanelOffersOnlyWhatTheLinkTakes(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($financialYears) {

			// Le livre des recettes ne se tient pas à l'engagement
			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$this->setRegime($financialYears, $accountingMode, \financialYear\FinancialYear::ACCRUAL, $hasVat);

			$label = 'engagement'.($hasVat ? ', assujettie' : ', non assujettie');

			// Un montant par tenue : les opérations de la précédente sont encore là
			$rest = $hasVat ? 75.0 : 76.0;

			$eOperation = $this->createPieceWithBank($financialYears[1], '1970-12-28', $rest);

			$cashflows = [
				'libre' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -$rest, 'Libre', '1970-12-30'),
				'rapprochée en partie' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -$rest - 45.0, 'En partie', '1970-12-30'),
				'rapprochée en entier' => $this->createBankCashflow(\bank\Cashflow::DEBIT, -$rest, 'En entier', '1970-12-30'),
			];

			$this->reconciliate($cashflows['rapprochée en partie'], \bank\Cashflow::PARTIAL, 45.0);
			$this->reconciliate($cashflows['rapprochée en entier'], \bank\Cashflow::TOTAL, $rest);

			$cCashflow = $this->readPanel('attach', 'GET', $financialYears[1], ['ids' => [(string)$eOperation['id']]]);

			$this->assertEquals(['libre', 'rapprochée en partie'], $this->getOffered($cCashflow, $cashflows), $label.' : le panneau propose ce qui a ce reste');
			$this->assertShownForItsRest($label.' : ', $cCashflow, $cashflows['rapprochée en partie'], -$rest, isLink: TRUE);

			$this->assertLinkRefused($label.', rapprochée en entier : ', 'Operation::attach.cashflowClosed', 'journal/operations', $financialYears, $eOperation, $cashflows['rapprochée en entier']);

			$thrown = $this->attach('journal/operations', $financialYears, [$eOperation], [$cashflows['rapprochée en partie']]);

			$this->assertTrue($thrown instanceof \ReloadAction, $label.', rapprochée en partie : l\'envoi la prend, '.$this->describeThrown($thrown));

		});

	}

	/** Les opérations que le panneau du journal propose, lues par sa page. */
	private function readPanel(string $name, string $method, \financialYear\FinancialYear $eFinancialYear, array $input): \Collection {
		return $this->readPage('journal/operations', $name, $method, $eFinancialYear, $input)?->cCashflow ?? new \Collection();
	}

	/** Ce que la page du panneau remet à sa vue. */
	private function readPage(string $route, string $name, string $method, \financialYear\FinancialYear $eFinancialYear, array $input): ?\stdClass {

		$thrown = $this->replay($route, $eFinancialYear, $input, $name, $method);

		$this->assertTrue($thrown instanceof \ViewAction, 'le panneau s\'ouvre, '.$this->describeThrown($thrown));

		return ($thrown instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown) : NULL;

	}

	/** Le corps du panneau de rattachement, rendu sur ce que sa page a lu. */
	private function getPanelBody(string $route, \financialYear\FinancialYear $eFinancialYear, array $input): string {

		$data = $this->readPage($route, 'attach', 'GET', $eFinancialYear, $input);

		if($data === NULL) {
			return '';
		}

		$panel = match($route) {
			'journal/operations' => new OperationWriteUi()->getAttach($data->eStructure, $data->cOperation, $data->cOperationHash, $data->cCashflow, $data->amountLeft, $data->query, $data->isLink, $data->isCashReceipts),
			'bank/cashflow' => new \bank\CashflowUi()->getAttach($data->eStructure, $data->e, $data->eThirdParty, $data->isLink, $data->cOperationSelected),
		};

		return $panel->body;

	}

	/** La liste du panneau montre ce qui reste à rattacher, et le total sélectionné l'additionne. */
	private function assertShownForItsRest(string $label, \Collection $cCashflow, \bank\Cashflow $eCashflow, float $rest, bool $isLink): void {

		$html = OperationWriteUi::getAttachCashflowList($this->getStructureFull(), $cCashflow->find(fn(\bank\Cashflow $e) => $e->is($eCashflow)), [], '', isLink: $isLink);

		$this->assertTrue(str_contains($html, \util\TextUi::money($rest)), $label.'la partielle est montrée pour son reste');
		$this->assertFalse(str_contains($html, \util\TextUi::money($eCashflow['amount'])), $label.'et pas pour le montant de l\'opération');

		if($isLink === FALSE) {
			$this->assertTrue(str_contains($html, 'data-amount="'.$rest.'"'), $label.'le total sélectionné prend son reste');
		}

	}

	/** @return string[] les noms des opérations du cas que le panneau propose, dans l'ordre où le cas les pose */
	private function getOffered(\Collection $cCashflow, array $cashflows): array {
		return array_keys(array_filter($cashflows, fn(\bank\Cashflow $eCashflow) => $cCashflow->offsetExists($eCashflow['id'])));
	}

	/**
	 * À l'engagement, l'écriture porte déjà sa ligne de banque : un débit de janvier rejoint son chèque de décembre depuis
	 * les deux pages, sans qu'une ligne s'écrive, et les refus sont ceux du lien.
	 */
	public function testAccrualLinksWithoutTheseRefusals(): void {

		$financialYears = $this->createFinancialYears('01-01');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($financialYears) {

			// Le livre des recettes ne se tient pas à l'engagement
			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$this->setRegime($financialYears, $accountingMode, \financialYear\FinancialYear::ACCRUAL, $hasVat);

			foreach(self::ROUTES as $route) {

				$label = 'engagement'.($hasVat ? ', assujettie' : ', non assujettie').', '.$route.', ';

				$eOperation = $this->createPieceWithBank($financialYears[1], '1970-12-28', 120.0);
				$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Chèque débité', '1971-01-05');

				$count = Operation::model()->count();
				$thrown = $this->attach($route, $financialYears, [$eOperation], [$eCashflow]);

				$this->assertTrue($thrown instanceof \ReloadAction, $label.'janvier suivant : accepté, '.$this->describeThrown($thrown));
				$this->assertEquals([\bank\Cashflow::ALLOCATED, 2], [\bank\CashflowLib::getById($eCashflow['id'])['status'], OperationLib::countByCashflow($eCashflow)], $label.'janvier suivant : l\'opération est liée aux deux lignes de l\'écriture');
				$this->assertEquals([$count, $eOperation['hash']], [Operation::model()->count(), OperationLib::getById($eOperation['id'])['hash']], $label.'janvier suivant : aucune écriture ne s\'ajoute, aucune ne change de groupe');

				$eOperationEve = $this->createPieceWithBank($financialYears[1], '1970-01-02', 120.0);
				$eOperationAlone = $this->createEntry($financialYears[1], '1970-11-30', 120.0);

				$this->assertLinkRefused($label.'veille de l\'ouverture : ', 'Operation::attach.financialYear', $route, $financialYears, $eOperationEve, $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Avant l\'ouverture', '1969-12-31'));
				$this->assertLinkRefused($label.'écriture sans ligne de banque : ', 'Operation::attach.bankLineMissing', $route, $financialYears, $eOperationAlone, $this->createBankCashflow(\bank\Cashflow::DEBIT, -120.0, 'Sans ligne de banque', '1970-12-02'));

			}

		});

	}

	private function assertLinkRefused(string $label, string $fail, string $route, array $financialYears, Operation $eOperation, \bank\Cashflow $eCashflow): void {

		$before = $this->readState([$eOperation], [$eCashflow]);
		$thrown = $this->attach($route, $financialYears, [$eOperation], [$eCashflow]);

		$wrapper = match($route) {
			'bank/cashflow' => 'operation',
			'journal/operations' => 'cashflow',
		};

		$this->assertEquals([['journal', $fail, $wrapper]], $this->getFails($thrown), $label.'refusé par le refus du lien, '.$this->describeThrown($thrown));
		$this->assertEquals($before, $this->readState([$eOperation], [$eCashflow]), $label.'rien ne s\'écrit');

	}

	/** Refusé par ce seul refus : voir `assertRefusedByAll()`. */
	private function assertRefused(string $label, array $fail, string $route, array $financialYears, array $operations, array $cashflows): \Throwable {
		return $this->assertRefusedByAll($label, [$fail], $route, $financialYears, $operations, $cashflows);
	}

	/**
	 * Refusé par ces seuls refus, chacun sous son champ, et rien ne change : ni les écritures, ni les opérations bancaires,
	 * ni leurs liens. Le panneau de la banque, qui calcule avant l'envoi, ne promet rien non plus.
	 */
	private function assertRefusedByAll(string $label, array $fails, string $route, array $financialYears, array $operations, array $cashflows): \Throwable {

		$before = $this->readState($operations, $cashflows);

		$this->assertFalse($this->acceptAttach($operations, $cashflows), $label.'le panneau ne promet pas que l\'envoi passera');

		$thrown = $this->attach($route, $financialYears, $operations, $cashflows);

		$this->assertEquals($fails, $this->getFails($thrown), $label.'refusé par ses messages, '.$this->describeThrown($thrown));
		$this->assertEquals($before, $this->readState($operations, $cashflows), $label.'rien ne s\'écrit');

		return $thrown;

	}

	/** Le témoin du refus : la contrepartie de banque s'écrit, au montant de l'opération ou à celui qui lui reste. */
	private function assertAttached(string $label, string $route, array $financialYears, array $operations, array $cashflows, ?float $amountBank = NULL): void {

		$this->assertTrue($this->acceptAttach($operations, $cashflows), $label.'le panneau promet que l\'envoi passera');

		$thrown = $this->attach($route, $financialYears, $operations, $cashflows);

		$this->assertTrue($thrown instanceof \ReloadAction, $label.'accepté, '.$this->describeThrown($thrown));

		$eOperation = OperationLib::getById($operations[0]['id']);

		foreach($cashflows as $eCashflow) {

			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération bancaire est traitée');

			$cOperationBank = Operation::model()
				->select(['id', 'financialYear', 'amount'])
				->whereHash($eOperation['hash'])
				->whereAccountLabel(\account\AccountLabelLib::pad($eCashflow['account']['accountNumber']))
				->whereDate($eCashflow['date'])
				->getCollection();

			$this->assertEquals(
				[[$eOperation['financialYear']['id'], $amountBank ?? abs($eCashflow['amount'])]],
				$cOperationBank->makeArray(fn(Operation $eOperationBank) => [$eOperationBank['financialYear']['id'], $eOperationBank['amount']]),
				$label.'la banque est écrite au jour de l\'opération, dans l\'exercice de l\'écriture'
			);

		}

	}

	/** Comme `calculateAttach`, qui lit les groupes un par un. */
	private function acceptAttach(array $operations, array $cashflows): bool {

		$cOperationGroup = new \Collection();

		foreach($operations as $eOperation) {
			$cOperationGroup->mergeCollection(OperationLib::getByHash(OperationLib::getById($eOperation['id'])['hash']));
		}

		$cCashflow = new \Collection(array_map(fn(\bank\Cashflow $eCashflow) => \bank\CashflowLib::getById($eCashflow['id']), $cashflows));

		return OperationLib::acceptAttach($cCashflow, $cOperationGroup);

	}

	/** Les écritures choisies, le nombre d'écritures de la structure, puis le statut et les liens de chaque opération bancaire. */
	private function readState(array $operations, array $cashflows): array {

		$state = [Operation::model()->count()];

		foreach($operations as $eOperation) {
			$state[] = OperationLib::getById($eOperation['id'])->extracts(['id', 'hash', 'date', 'paymentDate', 'amount']);
		}

		foreach($cashflows as $eCashflow) {
			$state[] = [\bank\CashflowLib::getById($eCashflow['id'])['status'], OperationLib::countByCashflow($eCashflow)];
		}

		return $state;

	}

	private function getFails(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_map(fn(array $fail) => [$fail[0], $fail[1], $fail[3]], $thrown->getFailWatch()->get()) : [];
	}

	/** @return string[] les phrases des refus, telles que l'écran les affiche */
	private function getMessages(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_map(fn(array $fail) => $thrown->getFailWatch()->getMessage($fail[0], $fail[1], $fail[2]), $thrown->getFailWatch()->get()) : [];
	}

	/**
	 * L'exercice affiché est celui de l'opération sur la banque, qui n'ouvre pas les autres, et celui de l'écriture au
	 * journal, sauf quand le cas en choisit un autre.
	 */
	private function attach(string $route, array $financialYears, array $operations, array $cashflows, \financialYear\FinancialYear $eFinancialYearShown = new \financialYear\FinancialYear()): \Throwable {

		$input = [
			'thirdParty' => (string)$this->getAttachThirdParty()['id'],
			'operations' => array_map(fn(Operation $eOperation) => (string)$eOperation['id'], $operations),
		];

		$input += match($route) {
			'bank/cashflow' => ['id' => (string)$cashflows[0]['id']],
			'journal/operations' => ['cashflow' => array_map(fn(\bank\Cashflow $eCashflow) => (string)$eCashflow['id'], $cashflows)],
		};

		$date = match($route) {
			'bank/cashflow' => $cashflows[0]['date'],
			'journal/operations' => $operations[0]['date'],
		};

		$eFinancialYear = $eFinancialYearShown->notEmpty() ? $eFinancialYearShown : array_find($financialYears, fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear['startDate'] <= $date and $date <= $eFinancialYear['endDate']);

		return $this->replay($route, $eFinancialYear, $input);

	}

	/** Rejoue la page, `doAttach` par défaut, par le propriétaire du décor, sur l'exercice donné, choisi en mémoire seulement. */
	private function replay(string $request, \financialYear\FinancialYear $eFinancialYear, array $input, string $name = 'doAttach', string $method = 'POST'): \Throwable {

		$eUser = $this->getOwner();

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $eFinancialYear['id']]] + $viewsCachedInitial);

		$depth = $this->getTransactionDepth();

		try {
			return $this->replayPage($request, $name, $method, $eUser, $input + ['structure' => (string)static::STRUCTURE]);
		} finally {

			$viewsCached->setValue(NULL, $viewsCachedInitial);

			// Une erreur levée au milieu de `CashflowLib::attachOperations()` laisse sa transaction ouverte, que la fin de la
			// requête annule : le test referme ce niveau sans toucher à la sienne
			while($this->getTransactionDepth() > $depth) {
				Operation::model()->commit();
			}

		}

	}

	private function getOwner(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::DECOR[static::STRUCTURE]['owner'])
			->get();

	}

	private function getTransactionDepth(): int {
		return array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
	}

	/** Les quatre tenues dont le rattachement écrit la contrepartie de banque, posées sur les trois exercices. */
	private function eachWritingBookkeeping(array $financialYears, \Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($financialYears, $scenario) {

			$this->setRegime($financialYears, $accountingMode, \financialYear\FinancialYear::CASH, $hasVat);

			$scenario($accountingMode.($hasVat ? ', assujettie' : ', non assujettie'));

		});

	}

	private function setRegime(array $financialYears, string $accountingMode, string $accountingType, bool $hasVat): void {

		// Sans build() : le cas pose l'assujettissement, que le formulaire de la configuration n'a pas à valider ici
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

		foreach($financialYears as $eFinancialYear) {

			// Sans build() : le cas pose le régime d'un exercice qui a déjà des écritures, ce que l'écran refuserait
			\financialYear\FinancialYear::model()
				->whereId($eFinancialYear['id'])
				->update(['accountingMode' => $accountingMode, 'accountingType' => $accountingType]);

			\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		// L'exercice du milieu, posé avec les deux autres ou seul
		$eFinancialYear = $financialYears[1] ?? $financialYears[0];

		$this->assertDecorPresent(
			\financialYear\FinancialYearLib::getHasVatByFinancialYear($this->eStructure, $eFinancialYear) === $hasVat,
			$accountingMode.', '.$accountingType.', la structure '.($hasVat ? 'assujettie' : 'non assujettie')
		);

	}

	private function setFinancialYearStatus(\financialYear\FinancialYear $eFinancialYear, string $status): void {

		// Sans la clôture : le cas n'a besoin que de l'état qu'elle laisse
		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear['id'])
			->update(['status' => $status]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** @return \financialYear\FinancialYear[] trois exercices ouverts d'un an, celui du milieu ouvert en 1970 au jour donné */
	private function createFinancialYears(string $startDay): array {

		$financialYears = [];

		foreach([1969, 1970, 1971] as $year) {

			$startDate = $year.'-'.$startDay;
			$endDate = date('Y-m-d', strtotime(($year + 1).'-'.$startDay.' -1 day'));

			$financialYears[] = \financialYear\FinancialYearLib::initializeFirst($this->eStructure, [
				'startDate' => $startDate,
				'endDate' => $endDate,
				'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::CASH,
				'plan' => \financialYear\FinancialYear::AGRICULTURAL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
			], origin: 'onboarding');

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return $financialYears;

	}

	/** Une dépense ou une recette sans contrepartie, comme la saisie la laisse avant son rattachement. */
	private function createEntry(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, string $accountNumber = self::ACCOUNT_CHARGE, string $type = Operation::DEBIT): Operation {

		return OperationLib::createFromValues([
			'financialYear' => $eFinancialYear['id'],
			'date' => $date,
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'journalCode' => $this->getJournalCode(($type === Operation::DEBIT) ? -1.0 : 1.0)['id'],
			'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
			'description' => 'Écriture à rattacher (test)',
			'type' => $type,
			'amount' => $amount,
		]);

	}

	/** Le règlement d'une dépense, saisi au journal avec sa ligne de banque : rend la ligne de charge. */
	private function createPieceWithBank(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount): Operation {

		$eOperation = $this->createEntry($eFinancialYear, $date, $amount);

		$accountNumber = $this->getBankAccount()['accountNumber'];

		OperationLib::createFromValues([
			'financialYear' => $eFinancialYear['id'],
			'date' => $date,
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'journalCode' => $this->getJournalCode(-1.0)['id'],
			'hash' => $eOperation['hash'],
			'description' => 'Banque de la dépense (test)',
			'type' => Operation::CREDIT,
			'amount' => $amount,
		]);

		return $eOperation;

	}

	/** Sans ReconciliationLib : le cas n'a besoin que de ce que le rapprochement laisse sur l'opération, pas d'une facture. */
	private function reconciliate(\bank\Cashflow $eCashflow, string $status, float $amount): \bank\Reconciliation {

		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::CASH,
			'amount' => -$amount,
			'paidAt' => $eCashflow['date'],
		]);

		\bank\Reconciliation::model()->insert($eReconciliation);

		\bank\Cashflow::model()->whereId($eCashflow)->update(['reconciliationStatus' => $status]);

		return $this->getReconciliation($eReconciliation['id']);

	}

	private function createRegisterOn(string $accountNumber): \cash\Register {

		$eRegister = new \cash\Register([
			'paymentMethod' => $this->createMethod(),
			'hasAccounts' => TRUE,
			'accountNumber' => $accountNumber,
			'bankAccountNumber' => self::ACCOUNT_REGISTER_BANK,
		]);

		// Le compte du cahier se crée au plan au nom de qui crée le cahier
		$this->setAdminOnline();

		// Sans build() : le décor veut un cahier sur ce compte, dont le formulaire contrôlerait qu'il est libre
		\cash\RegisterLib::create($eRegister);

		return \cash\RegisterLib::getById($eRegister['id']);

	}

	/** Sans build() : le cas ouvre et ferme le cahier autour du même geste, ce que l'écran n'enchaîne pas. */
	private function setRegisterStatus(\cash\Register $eRegister, string $status): void {

		\cash\Register::model()
			->whereId($eRegister['id'])
			->update(['status' => $status]);

	}

	private function getAttachThirdParty(): \thirdParty\ThirdParty {

		return $this->once('attachThirdParty', function() {

			$eThirdParty = new \thirdParty\ThirdParty([
				'name' => 'Tiers du rattachement '.uniqid(),
			]);

			\thirdParty\ThirdPartyLib::create($eThirdParty);

			return \thirdParty\ThirdPartyLib::getById($eThirdParty['id']);

		});

	}

}
?>
