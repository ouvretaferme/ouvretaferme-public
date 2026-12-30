<?php
namespace proof;

/**
 * À l'engagement, une opération bancaire attribuée alors qu'une écriture du journal porte déjà sa ligne de banque se
 * compte deux fois en banque (`\bank\WritingAlertLib::getBankLines()`). L'enregistrement le demande, depuis une opération
 * comme depuis un groupe :
 * - quelle que soit la grille, y compris sans charge ou avec une ligne au compte du fournisseur, où les autres doutes se
 *   taisent ;
 * - pour une ligne de 60 jours avant à 5 jours après l'opération, au même compte, montant et sens, que rien ne relie ;
 * - une case par ligne, trois au plus par opération, et une ligne que deux opérations voient n'en donne qu'une ;
 * - pour une écriture de l'exercice d'avant, ouvert ou clos ; un virement entre deux banques porte une ligne pour chacune ;
 * - à côté des doutes d'achat, sans en effacer aucun, sous un seul refus.
 * En trésorerie et au livre des recettes, rien ne change.
 *
 * La règle se juge sur des grilles posées en mémoire, puis la page se rejoue : refusée, elle ne laisse aucune écriture.
 *
 * Lancement : dev/test package=proof file=WritingAlertBankLine
 */
class WritingAlertBankLineTest extends WritingOpenInvoiceFixtureTest {

	private const DAY = '2026-09-20';

	private const BANK = \account\AccountSetting::BANK_ACCOUNT_CLASS;
	private const BANK_OTHER = '5121';
	private const CUSTOMER = '411';
	private const PARTNER = '108';

	private const REFUSAL = 'Cashflow::writingAlert.bankLine';

	public function testEachRegime(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->setRegime($accountingMode, $accountingType, $hasVat);

				$regime = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie');

				if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
					$this->checkGrids($regime);
					$this->checkWindow($regime);
					$this->checkOtherLines($regime);
					$this->checkSeveral($regime);
					$this->checkWithOpenInvoice($regime);
					$this->checkGroup($regime);
				} else {
					$this->checkSilent($regime);
				}

			}

		});

	}

	/** Le doute ne dépend pas de la grille : ni de la charge, ni du compte du fournisseur, qui font taire les autres. */
	private function checkGrids(string $regime): void {

		foreach([
			'401/512' => [\bank\Cashflow::DEBIT, self::SUPPLIER],
			'411/512' => [\bank\Cashflow::CREDIT, self::CUSTOMER],
			'108/512' => [\bank\Cashflow::DEBIT, self::PARTNER],
		] as $name => [$type, $class]) {

			foreach([\journal\JournalSetting::HASH_LETTER_WRITE, \journal\JournalSetting::HASH_LETTER_FEC_IMPORT] as $letter) {

				$side = $this->getSide($type);
				$amount = $this->getAmount();
				$eCashflow = $this->createOperation($type, $amount);
				$key = $this->createLine($type, $amount, '2026-09-10', $class, $letter);

				$nobody = new \thirdParty\ThirdParty();

				foreach([
					'une charge sans tiers' => [[self::ACCOUNT_PURCHASE, $side, $nobody]],
					'le compte du fournisseur' => [[self::SUPPLIER, $side, $this->createThirdPartyByName('Fournisseur '.uniqid())]],
					'ni charge ni fournisseur' => [[self::PARTNER, $side, $nobody]],
				] as $grid => $lines) {

					$label = $regime.', écriture '.$name.', lettre '.$letter.', '.$grid.' : ';

					$this->assertEquals([[self::REFUSAL], [$key]], $this->judge($eCashflow, $lines), $label.'le doute nomme la ligne de banque');
					$this->assertEquals([[], []], $this->judge($eCashflow, $lines, [$key]), $label.'sa case le lève');
					$this->assertEquals([[self::REFUSAL], [$key]], $this->judge($eCashflow, $lines, ['bankLine-1', \bank\WritingAlertLib::OPEN_INVOICE.substr($key, strlen('bankLine'))]), $label.'une autre case ne le lève pas');

				}

			}

		}

	}

	/**
	 * Ce que lit la structure, seule ou en groupe, à la saisie et aux deux cas du rapprochement, puis depuis un
	 * justificatif. L'écran appelle aussi « écriture » celle qu'on saisit : l'autre se reconnaît à sa date, qui n'est pas
	 * ici celle de l'opération, et au lien vers sa fiche.
	 */
	public function testSentences(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

		$amount = $this->getAmount();
		$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount, '2026-09-12');
		$eCashflowOther = $this->createOperation(\bank\Cashflow::DEBIT, $this->getAmount(), '2026-09-14');
		$eOperation = $this->getBankLine($this->createHash(\bank\Cashflow::DEBIT, $amount, '2026-09-10'));

		$written = 'Une écriture de '.html_entity_decode(\util\TextUi::money($amount)).' du 10/09/2026, « Règlement saisi à la main », est déjà au journal, et sa ligne de banque n\'est rattachée à aucune opération du même compte bancaire. ';
		$attach = ' Rattacher l\'opération bancaire à l\'écriture du 10/09/2026';
		$unpaid = ' La vente ou la facture ne sera pas marquée comme réglée.';

		foreach([
			'seule' => [[$eCashflow], 'Si cette écriture correspond à l\'opération bancaire, ', ' L\'écriture du 10/09/2026 ne correspond pas à l\'opération bancaire du 12/09/2026'],
			'groupe' => [[$eCashflow, $eCashflowOther], 'Si cette écriture correspond à l\'opération du 12/09/2026, ', ' L\'écriture du 10/09/2026 ne correspond à aucune de ces opérations bancaires'],
		] as $name => [$cashflows, $condition, $box]) {

			$alerts = \bank\WritingAlertLib::getBankLines(new \Collection($cashflows));

			foreach([
				'saisie' => [NULL, 'rattachez-la. En enregistrer une seconde compterait l\'opération deux fois.'.$attach],
				'rapprochement, à supprimer' => [TRUE, 'supprimez-la depuis sa fiche avant de rapprocher, pour ne pas compter l\'opération deux fois.'],
				'rapprochement, à rattacher' => [FALSE, 'rattachez-la au lieu de rapprocher, pour ne pas compter l\'opération deux fois.'.$unpaid.$attach],
			] as $screen => [$isRemovable, $advice]) {

				$h = new \bank\CashflowUi()->getAllocateAlert([['isRemovable' => $isRemovable, 'isVatPending' => FALSE, 'isChosen' => FALSE] + $alerts[0]]);

				$this->assertEquals($this->getText($written.$condition.$advice.$box), $this->getText(str_replace('<', ' <', $h)), $name.', '.$screen.' : ce que lit la structure');
				$this->assertTrue(str_contains($h, '<a href="'.\journal\OperationUi::url($eOperation).'" target="_blank">Règlement saisi à la main</a>'), $name.', '.$screen.' : le libellé ouvre la fiche de l\'écriture');
				$this->assertEquals(($isRemovable === TRUE) ? 0 : 1, preg_match('/<a href="[^"]*cashflow:attach[^"]*" class="[^"]*\bbtn-wrap\b/', $h), $name.', '.$screen.' : le bouton, plus long qu\'un écran de téléphone, passe à la ligne');

			}

		}

		foreach([
			\bank\Cashflow::DEBIT => ['ne déduit aucune TVA.', 'déduite'],
			\bank\Cashflow::CREDIT => ['ne reprend aucune TVA.', 'reprise'],
		] as $type => [$vatMissing, $vatTwice]) {

			$amount = $this->getAmount();
			$eCashflow = $this->createOperation($type, $amount, '2026-09-12');
			$this->createLine($type, $amount, '2026-09-10');

			$alerts = \bank\WritingAlertLib::getBankLines(new \Collection([$eCashflow]));

			foreach([
				[['piece' => \bank\WritingAlertLib::PIECE_SETTLEMENT_LETTERED], 'L\'écriture du 10/09/2026 est déjà lettrée au compte du fournisseur.'],
				[['piece' => \bank\WritingAlertLib::PIECE_PURCHASE, 'isVatMissing' => TRUE], 'L\'écriture du 10/09/2026 '.$vatMissing],
				[['piece' => \bank\WritingAlertLib::PIECE_INSTALLMENT], 'Si c\'est le règlement de cette échéance, supprimez l\'écriture du 10/09/2026 depuis sa fiche avant d\'enregistrer l\'échéance.'],
				[['piece' => \bank\WritingAlertLib::PIECE_UNKNOWN, 'isDue' => TRUE, 'isVatDeducted' => TRUE], 'Vérifiez alors que la TVA de l\'écriture du 10/09/2026 n\'est pas '.$vatTwice.' une seconde fois'],
			] as [$change, $expected]) {

				$text = $this->getText(new \bank\CashflowUi()->getAllocateAlert([$change + ['isChosen' => FALSE] + $alerts[0]]));

				$this->assertTrue(str_contains($text, $expected), 'justificatif, '.$type.', '.$change['piece'].' : l\'écriture du journal est nommée par sa date, '.$text);

			}

		}

	}

	/** L'écriture précède l'opération de deux mois au plus, ou la suit de quelques jours. */
	private function checkWindow(string $regime): void {

		foreach([
			'2026-07-21' => FALSE, // 61 jours avant
			'2026-07-22' => TRUE, // 60 jours avant
			'2026-09-20' => TRUE,
			'2026-09-25' => TRUE, // 5 jours après
			'2026-09-26' => FALSE, // 6 jours après
		] as $date => $isDoubted) {

			$amount = $this->getAmount();
			$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
			$key = $this->createLine(\bank\Cashflow::DEBIT, $amount, $date);

			$this->assertEquals($isDoubted ? [[self::REFUSAL], [$key]] : [[], []], $this->judgeCharge($eCashflow), $regime.', écriture du '.$date);

		}

	}

	/** Une ligne que le rattachement ne prendrait pas n'est pas un doublon. */
	private function checkOtherLines(string $regime): void {

		foreach([
			'un autre montant' => fn(float $amount) => $this->createLine(\bank\Cashflow::DEBIT, round($amount + 0.01, 2), '2026-09-10'),
			'l\'autre sens' => fn(float $amount) => $this->createLine(\bank\Cashflow::CREDIT, $amount, '2026-09-10'),
			'un autre compte de banque' => function(float $amount) {

				$hash = $this->createHash(\bank\Cashflow::DEBIT, $amount, '2026-09-10');

				// Par le modèle, comme le groupe : la ligne d'une seconde banque se distingue par son compte détaillé
				\journal\Operation::model()->update($this->getBankLine($hash), ['accountLabel' => \account\AccountLabelLib::pad('5129')]);

			},
			'une ligne déjà rattachée' => function(float $amount) {
				$hash = $this->createHash(\bank\Cashflow::DEBIT, $amount, '2026-09-10');
				$this->linkCashflow($this->createOperation(\bank\Cashflow::DEBIT, $amount), $hash);
			},
		] as $name => $create) {

			$amount = $this->getAmount();
			$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
			$create($amount);

			$this->assertEquals([[], []], $this->judgeCharge($eCashflow), $regime.', '.$name.' ne fait pas douter');

			// La même opération doute dès qu'une ligne lui répond : le silence d'avant venait bien de la ligne
			$key = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-11');
			$this->assertEquals([[self::REFUSAL], [$key]], $this->judgeCharge($eCashflow), $regime.', '.$name.', puis une ligne qui répond');

		}

	}

	/** Des échéances du même montant : une case chacune, les trois plus proches, et la case de l'une ne vaut pas pour une autre. */
	private function checkSeveral(string $regime): void {

		$amount = $this->getAmount();
		$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);

		$keyFar = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-25');

		$this->assertEquals([[], []], $this->judgeCharge($eCashflow, [$keyFar]), $regime.' : une échéance vue et levée');

		$keyNear = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-19');

		$this->assertEquals([[self::REFUSAL], [$keyNear, $keyFar]], $this->judgeCharge($eCashflow, [$keyFar], [$keyFar]), $regime.' : une seconde apparue redemande, la plus proche en tête, et la première reste cochée');
		$this->assertEquals([[], []], $this->judgeCharge($eCashflow, [$keyFar, $keyNear]), $regime.' : les deux levées');

		$keyFourth = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-17');
		$keyThird = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-18');

		// La plus récente des quatre est aussi la plus éloignée
		$this->assertEquals([[self::REFUSAL], [$keyNear, $keyThird, $keyFourth]], $this->judgeCharge($eCashflow), $regime.' : de quatre échéances, les trois plus proches');

		// Une charge sans tiers : seul le doute de la ligne de banque peut parler
		$cOperation = $this->getLine(self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $amount, new \thirdParty\ThirdParty());

		foreach(['aucune case cochée' => [], 'une seule case encore à cocher' => [$keyNear, $keyThird]] as $name => $chosen) {

			$fw = new \FailWatch();
			\bank\WritingAlertLib::check($this->getFinancialYear(), new \Collection([$eCashflow['id'] => $eCashflow]), $cOperation, $amount, $chosen);

			$this->assertEquals(['Cochez la case de chaque écriture déjà au journal qui ne correspond pas à l\'opération bancaire.'], array_column($fw->format(), 1), $regime.' : trois cases à l\'écran, '.$name.', ce que dit le refus');

		}

	}

	/**
	 * Une facture ouverte du même montant et l'écriture de son règlement : deux doutes, un seul message, aucun n'efface
	 * l'autre. Changer le compte ne lève pas celui de la ligne de banque : le message n'y renvoie que s'il ne reste que
	 * l'autre.
	 */
	private function checkWithOpenInvoice(string $regime): void {

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();

		$keyOpen = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($this->createInvoice($eThirdParty, $amount)));
		$keyBank = $this->createLine(\bank\Cashflow::DEBIT, $amount, $eCashflow['date']);

		$lines = [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty]];

		$this->assertEquals([['Cashflow::writingAlert.all'], [$keyBank, $keyOpen]], $this->judge($eCashflow, $lines), $regime.' : les deux doutes sous un seul refus, qui vaut pour les deux cases');
		$this->assertEquals([[self::REFUSAL], [$keyBank, $keyOpen]], $this->judge($eCashflow, $lines, [$keyOpen], [$keyOpen]), $regime.' : la facture levée, le message ne parle plus que de l\'écriture');
		$this->assertEquals([['Cashflow::writingAlert.check'], [$keyBank, $keyOpen]], $this->judge($eCashflow, $lines, [$keyBank], [$keyBank]), $regime.' : l\'écriture levée, la facture reste à dire');
		$this->assertEquals([[], []], $this->judge($eCashflow, $lines, [$keyBank, $keyOpen]), $regime.' : les deux levés');
		$this->assertEquals('Cochez toutes les cases pour enregistrer quand même.', \bank\AlertUi::getError('Cashflow::writingAlert.all'), $regime.' : ce que dit le refus des deux doutes');

		$cOperation = new \Collection([new \journal\Operation([
			'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE),
			'type' => \journal\Operation::DEBIT,
			'thirdParty' => $eThirdParty,
			'document' => NULL,
			'amount' => $amount,
		])]);

		foreach(['l\'écriture' => $keyBank, 'la facture' => $keyOpen] as $name => $keyChosen) {

			$alerts = \bank\WritingAlertLib::check($this->getFinancialYear(), new \Collection([$eCashflow['id'] => $eCashflow]), $cOperation, $amount, [$keyChosen]);

			$this->assertEquals([$keyBank => ($keyChosen === $keyBank), $keyOpen => ($keyChosen === $keyOpen)], $this->getBoxes($alerts), $regime.' : '.$name.' levée, l\'écran rend sa case cochée et l\'autre décochée');

		}

		$fw = new \FailWatch();
		\bank\WritingAlertLib::check($this->getFinancialYear(), new \Collection([$eCashflow['id'] => $eCashflow]), $cOperation, $amount, [$keyOpen]);

		$this->assertEquals(['Cochez la case si l\'écriture déjà au journal ne correspond pas à l\'opération bancaire.'], array_column($fw->format(), 1), $regime.' : la facture levée, le refus ne compte que la ligne de banque');

		// Le refus de la même pièce ne laisse aucune case à cocher à côté de lui
		$document = 'FA-'.uniqid();
		$this->createInvoice($eThirdParty, $amount, document: $document);

		$this->assertEquals([['Cashflow::writingAlert.openInvoiceDocument'], []], $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $eThirdParty, $document]]), $regime.' : le refus de la même pièce reste seul');

	}

	/** Deux opérations du même montant voient la même ligne : une seule case, qui nomme la plus proche. */
	private function checkGroup(string $regime): void {

		$amount = $this->getAmount();
		$eCashflowFar = $this->createOperation(\bank\Cashflow::DEBIT, $amount, '2026-09-28');
		$eCashflowNear = $this->createOperation(\bank\Cashflow::DEBIT, $amount, '2026-09-12');

		$key = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-10');
		$cCashflow = new \Collection([$eCashflowFar['id'] => $eCashflowFar, $eCashflowNear['id'] => $eCashflowNear]);

		// Une charge sans tiers : seul le doute de la ligne de banque peut parler
		$cOperation = $this->getLine(self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, round(2 * $amount, 2), new \thirdParty\ThirdParty());
		$check = fn(array $chosen) => \bank\WritingAlertLib::check($this->getFinancialYear(), $cCashflow, $cOperation, round(2 * $amount, 2), $chosen);

		$fw = new \FailWatch();
		$alerts = $check([]);

		$this->assertEquals([[self::REFUSAL], [$key]], [$this->getFailNames($fw), array_column($alerts, 'key')], $regime.', groupe : une case pour la ligne');
		$this->assertEquals(['Cochez la case si l\'écriture déjà au journal ne correspond à aucune de ces opérations bancaires.'], array_column($fw->format(), 1), $regime.', groupe : ce que dit le refus d\'une case');
		$this->assertTrue($alerts[0]['eCashflow']->is($eCashflowNear), $regime.', groupe : sur l\'opération la plus proche');

		$h = $this->getText(new \bank\CashflowUi()->getAllocateAlert($alerts));

		$this->assertTrue(str_contains($h, '12/09/2026'), $regime.', groupe : l\'opération est nommée par sa date, '.$h);

		$fw = new \FailWatch();
		$this->assertEquals([], $check([$key]), $regime.', groupe : la case levée');
		$this->assertEquals([], $this->getFailNames($fw), $regime.', groupe : sans refus');

		// L'import lit la même ligne pour chacune des deux : les deux restent à attribuer
		$this->assertEquals([$eCashflowNear['id'], $eCashflowFar['id']], array_map(fn(array $alert) => $alert['eCashflow']['id'], \bank\WritingAlertLib::getBankLines($cCashflow)), $regime.', groupe : la lecture rend la ligne pour chaque opération');

		$keySecond = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-11');

		$fw = new \FailWatch();

		$this->assertEquals([$keySecond, $key], array_column($check([]), 'key'), $regime.', groupe : une seconde écriture, une seconde case');
		$this->assertEquals(['Cochez la case de chaque écriture déjà au journal qui ne correspond à aucune de ces opérations bancaires.'], array_column($fw->format(), 1), $regime.', groupe : ce que dit le refus de deux cases');

	}

	/** En trésorerie et au livre, l'opération écrit sa charge comme avant, une ligne de banque saisie à côté. */
	private function checkSilent(string $regime): void {

		$amount = $this->getAmount();
		$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
		$this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-10', self::ACCOUNT_PURCHASE);

		$this->assertEquals([[], []], $this->judgeCharge($eCashflow), $regime.' : rien à demander');
		$this->assertEquals([], \bank\WritingAlertLib::getBankLines(new \Collection([$eCashflow])), $regime.' : aucune ligne lue');

	}

	/** L'opération d'un exercice en trésorerie ne se rattache pas à une écriture de l'exercice d'avant, tenu à l'engagement. */
	public function testCashAfterAccrual(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$eFinancialYearPrevious = $this->openPrevious();
		$startDate = $this->getFinancialYear()['startDate'];

		$amount = $this->getAmount();
		$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount, date('Y-m-d', strtotime($startDate.' + 5 days')));
		$hash = $this->createHash(\bank\Cashflow::DEBIT, $amount, date('Y-m-d', strtotime($startDate.' - 5 days')));

		// Par le modèle, comme le groupe : l'écriture est de l'exercice d'avant
		\journal\Operation::model()->whereHash($hash)->update(['financialYear' => $eFinancialYearPrevious]);

		$getKeys = fn() => array_column(\bank\WritingAlertLib::getBankLines(new \Collection([$eCashflow])), 'key');

		foreach([\financialYear\FinancialYear::OPEN, \financialYear\FinancialYear::CLOSE] as $status) {

			// Par le modèle : la clôture écrirait ses propres écritures, et seul compte ici l'exercice que la page relit
			\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['status' => $status]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals([$this->getKey($hash)], $getKeys(), 'à l\'engagement, le chèque de décembre débité en janvier fait douter, exercice d\'avant '.$status);

		}

		\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['status' => \financialYear\FinancialYear::OPEN]);

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, TRUE);

		$this->assertEquals([], $getKeys(), 'en trésorerie, le rattachement est refusé : rien à proposer');

	}

	/** Un virement entre deux banques porte une ligne par banque : chaque opération ne doute que de la sienne, jusqu'à ce qu'elle soit rattachée. */
	public function testTransferBetweenBanks(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

		$amount = $this->getAmount();

		$eBankAccountOther = new \bank\BankAccount([
			'description' => 'Seconde banque du décor '.uniqid(),
			'accountNumber' => self::BANK_OTHER,
		]);

		\bank\BankAccountLib::create($eBankAccountOther);

		$eCashflowOut = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
		$eCashflowIn = $this->createOperation(\bank\Cashflow::CREDIT, $amount);

		// Aucun geste du produit n'écrit le compte d'une opération : il vient de l'import
		\bank\Cashflow::model()->update($eCashflowIn, ['account' => $eBankAccountOther]);
		$eCashflowIn = \bank\CashflowLib::getById($eCashflowIn['id']);

		$hash = $this->createOperationGroup($amount, 'Virement entre banques', '2026-09-18', [
			[self::BANK, \journal\Operation::CREDIT],
			[self::BANK_OTHER, \journal\Operation::DEBIT],
		]);

		$getLine = fn(string $class) => \journal\Operation::model()
			->select('id')
			->whereHash($hash)
			->whereAccountLabel(\account\AccountLabelLib::pad($class))
			->get();

		$getIds = fn(\bank\Cashflow $eCashflow) => array_map(
			fn(array $alert) => $alert['eOperation']['id'],
			\bank\WritingAlertLib::getBankLines(new \Collection([\bank\CashflowLib::getById($eCashflow['id'])]))
		);

		$this->assertEquals([$getLine(self::BANK)['id']], $getIds($eCashflowOut), 'la banque débitée ne doute que de sa ligne');
		$this->assertEquals([$getLine(self::BANK_OTHER)['id']], $getIds($eCashflowIn), 'la banque créditée ne doute que de la sienne');

		$action = $this->runPage('doAttach', 'POST', ['id' => (string)$eCashflowOut['id'], 'operations' => [(string)$getLine(self::BANK)['id']]], 'bank/cashflow');

		$this->assertTrue($action instanceof \ReloadAction, 'la banque débitée se rattache, '.get_class($action).' '.json_encode($this->getFails($action)));
		$this->assertEquals(\bank\Cashflow::ALLOCATED, $this->getState($eCashflowOut)[0], 'son opération est traitée');

		$this->assertEquals([$getLine(self::BANK_OTHER)['id']], $getIds($eCashflowIn), 'la banque créditée doute encore : sa ligne reste libre');
		$this->assertEquals([], $getIds($this->createOperation(\bank\Cashflow::DEBIT, $amount)), 'un second débit du même montant ne doute plus : la ligne est prise');

	}

	/** La page d'une opération : refusée, elle n'écrit rien et montre la case ; cochée, elle enregistre. */
	public function testAllocate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $hasVat);
			$regime = $hasVat ? 'assujettie' : 'non assujettie';

			$amount = $this->getAmount();
			$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
			$key = $this->createLine(\bank\Cashflow::DEBIT, $amount, '2026-09-10');
			$cOperation = $this->getLine(self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $amount, $this->createThirdPartyByName('Fournisseur '.uniqid()));

			$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation), 'bank/cashflow'), [$key], $regime);
			$this->assertEquals([\bank\Cashflow::WAITING, 0], $this->getState($eCashflow), $regime.' : l\'opération attend toujours, sans écriture');

			$this->assertEquals([], $this->post($eCashflow, $cOperation, [$key]), $regime.' : la case cochée, la page enregistre');
			$this->assertEquals(\bank\Cashflow::ALLOCATED, $this->getState($eCashflow)[0], $regime.' : l\'opération est traitée');

		}

	}

	/** La page d'un groupe, dont les écritures naissent avant le doute. */
	public function testAllocateGroup(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

		$amount = $this->getAmount();
		$amountOther = $this->getAmount();
		$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
		$eCashflowOther = $this->createOperation(\bank\Cashflow::DEBIT, $amountOther);
		$key = $this->createLine(\bank\Cashflow::DEBIT, $amountOther, '2026-09-12');

		$input = $this->getInput($eCashflow, $this->getLine(self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, round($amount + $amountOther, 2), $this->createThirdPartyByName('Fournisseur '.uniqid())));
		$input['group'] = [(string)$eCashflow['id'], (string)$eCashflowOther['id']];

		$this->assertDoubt($this->runPageRolledBack('doAllocateGroup', 'POST', $input, 'bank/cashflow'), [$key], 'groupe', 'Cochez la case si l\'écriture déjà au journal ne correspond à aucune de ces opérations bancaires.');
		$this->assertEquals([[\bank\Cashflow::WAITING, 0], [\bank\Cashflow::WAITING, 0]], [$this->getState($eCashflow), $this->getState($eCashflowOther)], 'groupe : aucune écriture ne survit au refus');

		$action = $this->runPage('doAllocateGroup', 'POST', ['writingAlert' => [$key]] + $input, 'bank/cashflow');

		$this->assertTrue($action instanceof \ReloadAction, 'groupe : la case cochée, la page enregistre, '.get_class($action).' '.json_encode($this->getFails($action)));
		$this->assertEquals([\bank\Cashflow::ALLOCATED, \bank\Cashflow::ALLOCATED], [$this->getState($eCashflow)[0], $this->getState($eCashflowOther)[0]], 'groupe : les deux opérations sont traitées');

	}

	/** Le lien de l'écriture ouvre le rattachement sur elle, et sur elle seule. */
	public function testLinkOpensOnTheLine(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

		$amount = $this->getAmount();
		$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
		$hash = $this->createHash(\bank\Cashflow::DEBIT, $amount, '2026-09-10');
		$hashOther = $this->createHash(\bank\Cashflow::DEBIT, round($amount + 1, 2), '2026-09-10');

		// Le libellé vient de la saisie ou d'un FEC : il se rend sans son balisage
		\journal\Operation::model()->whereHash($hash)->update(['description' => 'Loyer <b>septembre</b>']);

		$alerts = \bank\WritingAlertLib::getBankLines(new \Collection([$eCashflow]));
		$alerts[0]['isChosen'] = FALSE;

		$h = new \bank\CashflowUi()->getAllocateAlert($alerts);

		$this->assertTrue(str_contains($h, 'Loyer &lt;b&gt;septembre&lt;/b&gt;'), 'le libellé est encodé');

		preg_match('/<a href="([^"]*cashflow:attach[^"]*)"/', $h, $match);
		parse_str((string)parse_url(html_entity_decode($match[1] ?? ''), PHP_URL_QUERY), $input);

		$this->assertEquals([(string)$eCashflow['id'], [(string)$this->getBankLine($hash)['id']]], [$input['id'] ?? NULL, $input['operations'] ?? NULL], 'le lien nomme l\'opération et la ligne');

		foreach([
			'la ligne du lien' => [$input['operations'] ?? [], $hash],
			'une ligne d\'un autre montant' => [[(string)$this->getBankLine($hashOther)['id']], NULL],
			'une ligne inconnue' => [['999999999'], NULL],
			'un envoi forgé' => [[['1']], NULL],
			'sans ligne' => [[], NULL],
		] as $name => [$operations, $expected]) {

			$action = $this->runPage('attach', 'GET', ['id' => (string)$eCashflow['id'], 'operations' => $operations], 'bank/cashflow');

			if($this->assertTrue($action instanceof \ViewAction, $name.' : le panneau s\'ouvre') === FALSE) {
				continue;
			}

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

			$this->assertEquals(($expected === NULL) ? [] : [$expected], $data->cOperationSelected->getColumn('hash'), $name.' : l\'écriture choisie');

			$body = new \bank\CashflowUi()->getAttach($data->eStructure, $data->e, $data->eThirdParty, $data->isLink, $data->cOperationSelected)->body;

			$this->assertEquals(($expected === NULL) ? 0 : 1, substr_count($body, 'name="operations[]"'), $name.' : le formulaire l\'envoie une fois');

		}

	}

	/**
	 * Du lien de l'alerte au rattachement : le total se demande à l'adresse que donne le panneau, et l'origine du lien choisit
	 * l'écran d'arrivée. Sans page sous le panneau de l'alerte, c'est la page de l'opération, avec le message de réussite.
	 */
	public function testAttachedFromTheAlert(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, FALSE);

		foreach(['panel', ''] as $origin) {

			$label = ($origin === '') ? 'une page dessous' : 'sans page dessous';

			$amount = $this->getAmount();
			$eCashflow = $this->createOperation(\bank\Cashflow::DEBIT, $amount);
			$operations = [(string)$this->getBankLine($this->createHash(\bank\Cashflow::DEBIT, $amount, '2026-09-10'))['id']];

			$_GET['origin'] = $origin;

			try {
				$data = $this->getViewed($this->runPage('attach', 'GET', ['id' => (string)$eCashflow['id'], 'operations' => $operations], 'bank/cashflow'));
				$body = new \bank\CashflowUi()->getAttach($data->eStructure, $data->e, $data->eThirdParty, $data->isLink, $data->cOperationSelected)->body;
			} finally {
				unset($_GET['origin']);
			}

			preg_match('/data-url-calculate="([^"]*)"/', $body, $match);
			$url = parse_url(html_entity_decode($match[1] ?? ''));
			parse_str($url['query'] ?? '', $input);

			$this->assertEquals('/bank/cashflow:calculateAttach', $url['path'] ?? NULL, $label.' : l\'adresse du total');

			$data = $this->getViewed($this->runPage('calculateAttach', 'GET', $input + ['operations' => $operations], 'bank/cashflow'));
			$this->assertEquals([$eCashflow['id'], TRUE], [$data->e['id'], $data->isLinkAccepted], $label.' : le total est celui de l\'opération, et l\'écriture lui correspond');

			preg_match_all('/<input[^>]* name="(id|structure|origin)"[^>]*>/', $body, $fields);
			$post = ['operations' => $operations];
			foreach($fields[0] as $position => $field) {
				preg_match('/ value="([^"]*)"/', $field, $match);
				$post[$fields[1][$position]] = $match[1] ?? '';
			}

			$action = $this->runPage('doAttach', 'POST', $post, 'bank/cashflow');

			$this->assertEquals(\bank\Cashflow::ALLOCATED, $this->getState($eCashflow)[0], $label.' : l\'opération est rattachée, '.json_encode($this->getFails($action)));

			if($origin === '') {
				$this->assertEquals([\ReloadAction::class, 'Cashflow::attached'], [$action::class, ($action instanceof \ReloadAction) ? new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action) : NULL], $label.' : elle se recharge');
				continue;
			}

			$this->assertEquals(\bank\CashflowUi::url($eCashflow).'?success=bank\\Cashflow::attached', ($action instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action) : $action::class, $label.' : la page de l\'opération');
			$this->assertEquals('L\'opération bancaire a bien été rattachée !', \bank\AlertUi::getSuccess('Cashflow::attached'), $label.' : ce qu\'elle dit');
			$this->assertEquals($eCashflow['id'], $this->getViewed($this->runPage('/@/banque/operation/{id}', 'GET', ['id' => (string)$eCashflow['id'], 'structure' => (string)$this->eStructure['id']], 'bank/cashflow'))->e['id'], $label.' : elle s\'ouvre sur l\'opération rattachée');

		}

	}

	private function getViewed(\Action $action): \stdClass {

		$this->assertDecorPresent($action instanceof \ViewAction, 'la page s\'ouvre, '.$action::class.' '.json_encode($this->getFails($action)));

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	private function assertDoubt(\Action $action, array $keys, string $label, string $message = 'Cochez la case si l\'écriture déjà au journal ne correspond pas à l\'opération bancaire.'): void {

		if($this->assertTrue($action instanceof \ViewAction, $label.' : la page répond par la case du doute, '.get_class($action).' '.json_encode($this->getFails($action))) === FALSE) {
			return;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->assertEquals(':doAllocateAlert', new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action), $label.' : la vue des doutes');
		$this->assertEquals($keys, array_column($data->writingAlerts, 'key'), $label.' : la case nomme la ligne de banque');
		$this->assertEquals([self::REFUSAL], $this->getFailNames($data->fw), $label.' : un seul refus');
		$this->assertEquals([$message], array_column($data->fw->format(), 1), $label.' : ce que dit le refus');

	}

	/** @return array{string, int} Le statut de l'opération et le nombre de lignes qui lui sont liées */
	private function getState(\bank\Cashflow $eCashflow): array {

		return [
			\bank\CashflowLib::getById($eCashflow['id'])['status'],
			\journal\OperationCashflow::model()->whereCashflow($eCashflow)->count(),
		];

	}

	/** Une charge sans tiers : seul le doute de la ligne de banque peut parler. */
	private function judgeCharge(\bank\Cashflow $eCashflow, array $chosen = [], array $chosenShown = []): array {
		return $this->judge($eCashflow, [[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, new \thirdParty\ThirdParty()]], $chosen, $chosenShown);
	}

	/** @return array<string, bool> Les cases que l'écran rend, par la valeur qu'elles postent, cochées ou non */
	private function getBoxes(array $alerts): array {

		preg_match_all('/<input [^>]*type="checkbox"[^>]*>/', new \bank\CashflowUi()->getAllocateAlert($alerts), $matches);

		$boxes = [];

		foreach($matches[0] as $input) {
			preg_match('/ value="([^"]*)"/', $input, $match);
			$boxes[$match[1] ?? ''] = str_contains($input, 'checked="checked"');
		}

		return $boxes;

	}

	private function getText(string $h): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h))));
	}

	private function getSide(string $type): string {

		return match($type) {
			\bank\Cashflow::DEBIT => \journal\Operation::DEBIT,
			\bank\Cashflow::CREDIT => \journal\Operation::CREDIT,
		};

	}

	/** Un montant que rien d'autre ne porte dans la structure. */
	private function getAmount(): float {
		return round(20000 + mt_rand(1, 9999999) / 100, 2);
	}

	private function createOperation(string $type, float $amount, string $date = self::DAY): \bank\Cashflow {
		return $this->createBankCashflow($type, ($type === \bank\Cashflow::DEBIT) ? -$amount : $amount, 'Opération du doublon', $date);
	}

	/** Une pièce saisie au journal ou reprise, avec sa ligne de banque : son groupe. */
	private function createHash(string $type, float $amount, string $date, string $class = self::SUPPLIER, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE): string {

		$sideBank = match($type) {
			\bank\Cashflow::DEBIT => \journal\Operation::CREDIT,
			\bank\Cashflow::CREDIT => \journal\Operation::DEBIT,
		};

		return $this->createOperationGroup($amount, 'Règlement saisi à la main', $date, [
			[$class, $this->getSide($type)],
			[self::BANK, $sideBank],
		], letter: $letter);

	}

	/** La même pièce : la clé de sa ligne de banque. */
	private function createLine(string $type, float $amount, string $date, string $class = self::SUPPLIER, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE): string {
		return $this->getKey($this->createHash($type, $amount, $date, $class, $letter));
	}

	private function getBankLine(string $hash): \journal\Operation {

		return \journal\Operation::model()
			->select('id')
			->whereHash($hash)
			->whereAccountLabel('LIKE', self::BANK.'%')
			->get();

	}

	private function getKey(string $hash): string {
		return 'bankLine-'.$this->getBankLine($hash)['id'];
	}

}
?>
