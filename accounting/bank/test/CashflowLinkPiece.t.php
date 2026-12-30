<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../framework/util/test/AjaxNodeFixture.php';

/**
 * À l'engagement, rattacher une opération bancaire à une écriture qui porte déjà sa ligne de banque pose le lien et rien
 * d'autre : aucune ligne ne naît ni ne part, le lettrage reste, et une écriture validée, déclarée en TVA ou d'un exercice
 * clos ne change pas d'une colonne. Tout le reste est refusé avec sa raison, sans rien écrire.
 *
 * Les gestes passent par les deux pages qui les portent (`PageReplayFixture`), celle de l'opération bancaire et celle de
 * l'écriture. Un refus joué se compare au même envoi accepté une fois sa cause retirée.
 *
 * Décor : F5, deux exercices contigus posés à des années lointaines, à l'engagement, l'assujettissement posé tour à tour.
 * La trésorerie et le livre des recettes s'éprouvent sur le premier des deux, tenu autrement.
 *
 * La course de deux opérations sur la même ligne se joue ici sur une seule connexion, la seconde requête ayant jugé avant
 * la première écriture : l'attente du verrou elle-même demande deux connexions réelles.
 *
 * Ce que voit le navigateur après l'envoi se joue sous node, dans `ajax.js`, avec les réponses des deux pages.
 *
 * Lancement : dev/test package=bank file=CashflowLinkPiece
 */
class CashflowLinkPieceTest extends BankFixtureTest {

	use \structure\PageReplayFixture;
	use \util\AjaxNodeFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Ce qui suit la raison, avant un rattachement définitif, sans quoi l'erreur ne se voit qu'une fois faite. */
	private const FROZEN = 'Vérifiez que c\'est la bonne, vous ne pourrez pas défaire ce rattachement.';

	private const MATCHING = 'La ligne de banque de cette écriture correspond à l\'opération.';

	private const ROUTES = ['bank/cashflow', 'journal/operations'];

	private const YEAR = 1970;

	private const OTHER_BANK = '5121';

	/** Le montant du décor : rien d'autre ne le porte, une ligne proposée est donc la sienne. */
	private const AMOUNT = 137.45;

	public function testThePieceIsLinkedAsItIs(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			[$eFinancialYear] = $this->createYears($hasVat);

			foreach(self::ROUTES as $route) {

				foreach([\journal\JournalSetting::HASH_LETTER_WRITE, \journal\JournalSetting::HASH_LETTER_FEC_IMPORT] as $letter) {

					$label = ($hasVat ? 'assujettie' : 'non assujettie').', '.$route.', lettre '.$letter.' : ';

					$cOperation = $this->createPayment($eFinancialYear, '03-10', letter: $letter);
					$hash = $cOperation->first()['hash'];

					// Sans build() : le lettrage du décor n'a pas de facture en face, le geste ne doit que le laisser
					\journal\Operation::model()
						->whereId($this->getLine($cOperation, '401'))
						->update(['lettering' => 'ZZA', 'letteredAt' => self::YEAR.'-03-11', 'paymentDate' => self::YEAR.'-03-08']);

					$cOperationOther = $this->createPayment($eFinancialYear, '03-10');
					$eCashflow = $this->createDebit('03-14');

					$before = $this->readRows($hash);
					$beforeOther = $this->readRows($cOperationOther->first()['hash']);
					$count = \journal\Operation::model()->count();

					$hashes = [$hash, $cOperationOther->first()['hash']];
					sort($hashes);

					$this->assertEquals($hashes, $this->search($eCashflow), $label.'la recherche propose les deux écritures du montant');
					$this->assertTrue(\journal\OperationLib::getByHash($hash)->first()->acceptLinkWithoutEntry(), $label.'le journal propose le rattachement');
					$this->assertTrue(CashflowLib::getForLink(\journal\OperationLib::getByHash($hash))->offsetExists($eCashflow['id']), $label.'et l\'opération qui lui répond');

					$thrown = $this->attach($route, $eCashflow, $cOperation);

					$this->assertTrue($thrown instanceof \ReloadAction, $label.'accepté, '.$this->describeThrown($thrown));
					$this->assertEquals($count, \journal\Operation::model()->count(), $label.'aucune ligne créée ni supprimée');

					$after = $this->readRows($hash);

					$bankId = $this->getLine($cOperation, '512')['id'];
					$supplierId = $this->getLine($cOperation, '401')['id'];

					$this->assertEquals(self::YEAR.'-03-10', $after[$bankId]['paymentDate'], $label.'la date de règlement vide prend celle de la ligne de banque, pas celle du débit');
					$this->assertEquals(self::YEAR.'-03-08', $after[$supplierId]['paymentDate'], $label.'une date de règlement déjà posée ne change pas');
					$this->assertEquals('ZZA', $after[$supplierId]['lettering'], $label.'le lettrage reste');
					$this->assertEquals($this->without($before, ['paymentDate', 'updatedAt']), $this->without($after, ['paymentDate', 'updatedAt']), $label.'aucune autre colonne ne change');
					$this->assertEquals($beforeOther, $this->readRows($cOperationOther->first()['hash']), $label.'l\'écriture voisine ne change pas');

					$this->assertEquals($cOperation->getIds(), $this->getLinkedIds($eCashflow), $label.'les deux lignes sont liées à l\'opération');
					$this->assertEquals(Cashflow::ALLOCATED, CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération est traitée');
					$this->assertEquals(0.0, CashflowLib::getById($eCashflow['id'])->getReconciliationMissing(), $label.'et il ne lui manque rien');

					$this->assertFalse(\journal\OperationLib::getByHash($hash)->first()->acceptLinkWithoutEntry(), $label.'le journal ne propose plus le rattachement');
					$this->assertEquals([$cOperationOther->first()['hash']], $this->search($this->createDebit('03-15')), $label.'une autre opération ne trouve que l\'écriture restée libre');

					$this->removePieces();

				}

			}

		}

	}

	/** Validée, déclarée en TVA ou d'un exercice clos : liens et statut de l'opération, pas une colonne des lignes. */
	public function testAFrozenPieceDoesNotChange(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			[$eFinancialYear] = $this->createYears($hasVat);

			foreach(['validée' => ['number' => 990001], 'déclarée en TVA' => ['vatDeclaration' => 990001], 'd\'un exercice clos' => []] as $name => $properties) {

				foreach(self::ROUTES as $route) {

					$label = ($hasVat ? 'assujettie' : 'non assujettie').', écriture '.$name.', '.$route.' : ';

					$cOperation = $this->createPayment($eFinancialYear, '03-10');
					$hash = $cOperation->first()['hash'];

					$this->markWithoutProof($cOperation);

					// Sans build() : l'état que laissent la validation, la déclaration et la clôture, sans leurs écrans
					if($properties !== []) {
						\journal\Operation::model()->whereHash($hash)->update($properties);
					} else {
						$this->setStatus($eFinancialYear, \financialYear\FinancialYear::CLOSE);
					}

					$eCashflow = $this->createDebit('03-14');

					$before = $this->readRows($hash);
					$fec = \financialYear\FecLib::formatFecData(\financialYear\FecLib::generate(\financialYear\FinancialYearLib::getById($eFinancialYear['id'])));

					$this->assertTrue(str_contains($fec, '137,45'), $label.'contrôle du contrôle : le FEC porte l\'écriture');
					$this->assertTrue(\journal\OperationLib::getByHash($hash)->first()->acceptLinkWithoutEntry(), $label.'le journal propose le rattachement');
					$this->assertEquals([$hash], $this->search($eCashflow), $label.'la banque aussi');

					// Une ligne réécrite à l'identique se verrait à son `updatedAt`
					$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+1 hour')));

					$thrown = $this->attach($route, $eCashflow, $cOperation);

					$this->assertTrue($thrown instanceof \ReloadAction, $label.'accepté, '.$this->describeThrown($thrown));
					$this->assertEquals($before, $this->readRows($hash), $label.'aucune colonne ne change');
					$this->assertEquals($fec, \financialYear\FecLib::formatFecData(\financialYear\FecLib::generate(\financialYear\FinancialYearLib::getById($eFinancialYear['id']))), $label.'le FEC est le même');
					$this->assertTrue(\proof\OperationMissingLib::getByHash($hash)->notEmpty(), $label.'l\'écriture garde sa marque de justificatif manquant');

					$eCashflowAfter = CashflowLib::getById($eCashflow['id']);

					$this->assertEquals(NULL, $eCashflowAfter['proofStatus'], $label.'que l\'opération ne prend pas');
					$this->assertEquals(Cashflow::ALLOCATED, $eCashflowAfter['status'], $label.'l\'opération est traitée');
					$this->assertEquals($cOperation->getIds(), $this->getLinkedIds($eCashflow), $label.'et liée aux deux lignes');

					$this->setStatus($eFinancialYear, \financialYear\FinancialYear::OPEN);
					$this->removePieces();

				}

			}

		}

	}

	/** Avant « Rattacher », les deux panneaux disent qu'une écriture figée ne pourra pas être détachée, et elle seule. */
	public function testAFrozenPieceSaysItCannotBeUndone(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			[$eFinancialYear] = $this->createYears($hasVat);

			foreach([
				'modifiable' => [[], NULL],
				'validée' => [['number' => 990001], 'Cette écriture est validée.'],
				'déclarée en TVA' => [['vatDeclaration' => 990001], 'Cette écriture est dans une déclaration de TVA.'],
				'd\'un exercice clos' => [[], 'Cette écriture est dans l\'exercice '.self::YEAR.', qui est clos.'],
				'validée et déclarée en TVA' => [['number' => 990001, 'vatDeclaration' => 990001], 'Cette écriture est validée.'],
				'validée d\'un exercice clos' => [['number' => 990001], 'Cette écriture est dans l\'exercice '.self::YEAR.', qui est clos.'],
				'validée et déclarée en TVA d\'un exercice clos' => [['number' => 990001, 'vatDeclaration' => 990001], 'Cette écriture est dans l\'exercice '.self::YEAR.', qui est clos.'],
			] as $name => [$properties, $reason]) {

				$label = ($hasVat ? 'assujettie' : 'non assujettie').', écriture '.$name.', ';

				$cOperation = $this->createPayment($eFinancialYear, '03-10');

				// Sans build() : l'état que laissent la validation, la déclaration et la clôture, sans leurs écrans
				if($properties !== []) {
					\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update($properties);
				}

				if(str_contains($name, 'exercice clos')) {
					$this->setStatus($eFinancialYear, \financialYear\FinancialYear::CLOSE);
				}

				$this->assertFalse(str_contains($this->readPanel('journal/operations', new Cashflow(), $cOperation), self::FROZEN), $label.'journal : rien à dire sans opération à rattacher');

				$eCashflow = $this->createDebit('03-14');

				foreach(self::ROUTES as $route) {

					$panel = $this->readPanel($route, $eCashflow, $cOperation);

					$this->assertTrue(str_contains($panel, match($route) {
						'bank/cashflow' => 'Règlement',
						'journal/operations' => 'Débit du décor',
					}), $label.$route.' : le panneau propose le rattachement');
					$this->assertEquals(($reason === NULL) ? 0 : 1, substr_count($panel, self::FROZEN), $label.$route.' : la phrase');

					if($reason !== NULL) {
						$this->assertEquals(1, substr_count($panel, $reason.' '.self::FROZEN), $label.$route.' : et sa raison');
					}

					$this->assertEquals($route === 'bank/cashflow' and $reason === NULL, str_contains($panel, self::MATCHING), $label.$route.' : un seul des deux messages');

				}

				// Le débit d'un autre montant est refusé : rien n'est à défaire
				$eCashflowOther = $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT - 1, 'Débit d\'un autre montant', self::YEAR.'-03-14');
				$panel = $this->readPanel('bank/cashflow', $eCashflowOther, $cOperation);

				$this->assertTrue(str_contains($panel, 'Cette écriture ne correspond pas à l\'opération bancaire. Choisissez-en une autre.'), $label.'un autre montant ne correspond pas');
				$this->assertFalse(str_contains($panel, self::FROZEN), $label.'et n\'appelle pas la phrase');

				$this->setStatus($eFinancialYear, \financialYear\FinancialYear::OPEN);
				$this->removePieces();

			}

		}

	}

	/** Une écriture modifiable passe sa marque de justificatif manquant à l'opération, comme tout rattachement. */
	public function testTheMissingProofMarkFollowsAnOpenPiece(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');
		$this->markWithoutProof($cOperation);

		$eCashflow = $this->createDebit('03-14');

		$this->assertTrue($this->attach('bank/cashflow', $eCashflow, $cOperation) instanceof \ReloadAction, 'accepté');
		$this->assertTrue(\proof\OperationMissingLib::getByHash($cOperation->first()['hash'])->empty(), 'l\'écriture n\'a plus la marque');
		$this->assertEquals(Cashflow::MISSING, CashflowLib::getById($eCashflow['id'])['proofStatus'], 'l\'opération la porte');

	}

	/** Chaque refus dit sa raison, une seule, et n'écrit rien : R1b, R2, R3 et R4. */
	public function testRefusalsAreNamedAndWriteNothing(): void {

		$bank = '512';
		$charge = '627';
		$amount = self::AMOUNT;
		$debit = \journal\Operation::DEBIT;
		$credit = \journal\Operation::CREDIT;

		$letterWrite = \journal\JournalSetting::HASH_LETTER_WRITE;

		$paid = [['401', $debit, $amount], [$bank, $credit, $amount]];

		$cases = [
			'R1b, autre compte de banque' => ['attach.bankLine', $letterWrite, [['401', $debit, $amount], [self::OTHER_BANK, $credit, $amount]]],
			'R1b, autre montant' => ['attach.bankLine', $letterWrite, [['401', $debit, $amount + 1], [$bank, $credit, $amount + 1]]],
			'R1b, autre sens' => ['attach.bankLine', $letterWrite, [[$bank, $debit, $amount], ['411', $credit, $amount]]],
			'R1b, deux lignes au même compte' => ['attach.bankLine', $letterWrite, [['401', $debit, $amount + 20], [$bank, $credit, $amount], [$bank, $credit, 20.0]]],
			'R2, sans banque et déséquilibrée' => ['attach.bankLineMissing', $letterWrite, [[$charge, $debit, $amount]]],
			'R3, facture d\'un fournisseur' => ['attach.payment', $letterWrite, [[$charge, $debit, $amount], ['401', $credit, $amount]]],
			'R3, facture à un client' => ['attach.payment', $letterWrite, [['411', $debit, $amount], ['7011', $credit, $amount]]],
			'sans banque ni facture' => ['attach.payment', $letterWrite, [[$charge, $debit, $amount], ['108', $credit, $amount]]],
			'R4, import des ventes' => ['attach.origin', \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING, $paid],
			'R4, historique de banque' => ['attach.origin', \journal\JournalSetting::HASH_LETTER_BANK_HISTORY, $paid],
			'R4, cahier de caisse' => ['attach.origin', \journal\JournalSetting::HASH_LETTER_CASH_LEDGER, $paid],
			'R4, clôture' => ['attach.origin', \journal\JournalSetting::HASH_LETTER_ACCRUAL, $paid],
			'R4, à-nouveau calculé' => ['attach.opening', \journal\JournalSetting::HASH_LETTER_RETAINED, $paid],
			'R4, à-nouveau d\'un FEC' => ['attach.opening', \journal\JournalSetting::HASH_LETTER_FEC_IMPORT, $paid, 'isOpening' => TRUE],
			'R4, à-nouveau saisi' => ['attach.opening', $letterWrite, $paid, 'date' => '01-01', 'journal' => \journal\JournalSetting::JOURNAL_CODE_OD_BILAN],
		];

		$bankLine = 'Cette écriture ne correspond pas à l\'opération bancaire. Choisissez une écriture avec une seule ligne au compte 51200000, de 137,45 € au crédit.';
		$origin = 'Seule une écriture saisie au journal ou reprise d\'un FEC peut être rattachée à une opération bancaire. Choisissez-en une autre ou créez de nouvelles écritures.';
		$opening = 'Cette écriture reprend le bilan de l\'exercice précédent, vous ne pouvez pas la rattacher à une opération bancaire. Enregistrez le règlement depuis l\'opération bancaire.';
		$invoice = 'Cette facture n\'a pas de ligne de banque. Créez de nouvelles écritures pour son règlement, ou rapprochez l\'opération bancaire.';

		// Ce que lit l'utilisateur, et les pages où mènent les liens du message
		$allocate = 'bank/cashflow:allocate';
		$messages = [
			'R1b, autre compte de banque' => [$bankLine],
			'R1b, autre montant' => [$bankLine],
			'R1b, autre sens' => [$bankLine],
			'R1b, deux lignes au même compte' => [$bankLine],
			'R2, sans banque et déséquilibrée' => ['Cette écriture est déséquilibrée et n\'a pas de ligne de banque. Ajoutez la ligne de banque avant de rattacher l\'écriture.'],
			'R3, facture d\'un fournisseur' => [$invoice, $allocate, 'bank/reconciliation:create'],
			'R3, facture à un client' => [$invoice, $allocate, 'bank/reconciliation:create'],
			'sans banque ni facture' => ['Cette écriture n\'a pas de ligne de banque. Créez de nouvelles écritures pour son règlement.', $allocate],
			'R4, import des ventes' => [$origin, $allocate],
			'R4, historique de banque' => [$origin, $allocate],
			'R4, cahier de caisse' => [$origin, $allocate],
			'R4, clôture' => [$origin, $allocate],
			'R4, à-nouveau calculé' => [$opening],
			'R4, à-nouveau d\'un FEC' => [$opening],
			'R4, à-nouveau saisi' => [$opening],
		];

		$this->assertEquals(array_keys($cases), array_keys($messages), 'chaque refus a son message attendu');

		[$eFinancialYear] = $this->createYears(TRUE);

		foreach($cases as $name => $case) {

			[$fail, $letter, $lines] = $case;

			$cOperation = $this->createPiece($eFinancialYear, $case['date'] ?? '03-10', $lines, $letter, $case['journal'] ?? \journal\JournalSetting::JOURNAL_CODE_BUY);
			$hash = $cOperation->first()['hash'];

			if($case['isOpening'] ?? FALSE) {
				// Sans build() : seule la reprise d'un FEC pose cette marque
				\journal\Operation::model()->whereHash($hash)->update(['isOpening' => TRUE]);
			}

			foreach(self::ROUTES as $route) {
				$this->checkRefused($name.', '.$route.' : ', $route, $fail, $this->createDebit('03-14'), $cOperation, $messages[$name][0], array_slice($messages[$name], 1));
			}

		}

		// Le même envoi, une fois la ligne de banque ajoutée : R2 devient R1
		$cOperation = $this->createPiece($eFinancialYear, '03-10', [[$charge, $debit, $amount]]);
		$this->createPiece($eFinancialYear, '03-10', [[$bank, $credit, $amount]], hash: $cOperation->first()['hash']);

		$thrown = $this->attach('bank/cashflow', $this->createDebit('03-14'), $cOperation);

		$this->assertTrue($thrown instanceof \ReloadAction, 'complétée de sa ligne de banque, l\'écriture se rattache, '.$this->describeThrown($thrown));

	}

	/** Une banque sans numéro de compte ne peut répondre à aucune ligne : le journal dit où l'indiquer. */
	public function testABankWithoutAccountNumberIsRefused(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');
		$eCashflow = $this->createOnOtherBank($this->createDebit('03-14'));

		// Sans build() : l'écran ne vide plus le numéro d'une banque, un relevé importé avant qu'il soit choisi n'en a pas
		BankAccount::model()->whereId($eCashflow['account'])->update(['accountNumber' => NULL]);

		$this->checkRefused('banque sans numéro : ', 'journal/operations', 'attach.accountNumberMissing', CashflowLib::getById($eCashflow['id']), $cOperation, 'Indiquez le numéro de compte comptable de cette banque dans ses paramètres avant de rattacher l\'écriture.');

	}

	/** Le journal resté ouvert, ou envoyé deux fois : l'opération déjà traitée le dit, sans parler de l'écriture. */
	public function testAnOperationAlreadyTreatedSaysSo(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');
		$cOperationOther = $this->createPayment($eFinancialYear, '03-10');
		$eCashflow = $this->createDebit('03-14');

		$this->assertTrue($this->attach('journal/operations', $eCashflow, $cOperation) instanceof \ReloadAction, 'contrôle du contrôle : le premier envoi passe');

		$linked = 'Cette opération bancaire est déjà rattachée à une écriture. Choisissez une autre opération.';

		foreach(['le même envoi' => $cOperation, 'une autre écriture' => $cOperationOther] as $name => $cOperationSent) {

			$before = $this->readRows($cOperationSent->first()['hash']);

			$thrown = $this->attach('journal/operations', $eCashflow, $cOperationSent);

			$this->assertEquals(['Operation::attach.cashflowLinked'], $this->getFails($thrown), $name.' : le refus et lui seul, '.$this->describeThrown($thrown));
			$this->assertEquals([$linked], $this->getMessages($thrown), $name.' : son message');
			$this->assertEquals($before, $this->readRows($cOperationSent->first()['hash']), $name.' : aucune ligne ne change');
			$this->assertEquals($cOperation->getIds(), $this->getLinkedIds($eCashflow), $name.' : les liens du premier envoi restent seuls');

		}

		$eCashflowDeleted = $this->createDebit('03-14');

		// Sans CashflowLib : l'état que laisse la suppression à l'écran
		Cashflow::model()->whereId($eCashflowDeleted)->update(['status' => Cashflow::DELETED]);

		$thrown = $this->attach('journal/operations', $eCashflowDeleted, $cOperationOther);

		$this->assertEquals(['Vous ne pouvez plus rattacher d\'écriture à cette opération bancaire. Choisissez une autre opération.'], $this->getMessages($thrown), 'supprimée : son message, '.$this->describeThrown($thrown));
		$this->assertEquals([], $this->getLinkedIds($eCashflowDeleted), 'supprimée : aucun lien');

	}

	/** L'écriture supprimée pendant que le panneau est ouvert, ou un identifiant inconnu : le panneau n'a pas de tiers à réclamer. */
	public function testAnEntryGoneIsRefusedByItsName(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		foreach(self::ROUTES as $route) {

			foreach(['avec un tiers' => [], 'sans tiers' => ['thirdParty' => '']] as $name => $overrides) {

				$label = $route.', '.$name.' : ';

				$cOperation = $this->createPayment($eFinancialYear, '03-10');
				$eCashflow = $this->createDebit('03-14');

				\journal\Operation::model()->whereHash($cOperation->first()['hash'])->delete();

				$count = \journal\Operation::model()->count();

				$thrown = $this->attach($route, $eCashflow, $cOperation, $overrides);

				$this->assertEquals(['Operation::attach.entryDeleted'], $this->getFails($thrown), $label.'le refus et lui seul, '.$this->describeThrown($thrown));
				$this->assertEquals(['Cette écriture est introuvable, elle a peut-être été supprimée. Choisissez-en une autre.'], $this->getMessages($thrown), $label.'son message');
				$this->assertEquals($count, \journal\Operation::model()->count(), $label.'aucune écriture créée');
				$this->assertEquals([], $this->getLinkedIds($eCashflow), $label.'aucun lien');
				$this->assertEquals(Cashflow::WAITING, CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération attend toujours');

			}

		}

		// Rien de choisi : le panneau réclame l'écriture, et elle seule
		$thrown = $this->attach('bank/cashflow', $this->createDebit('03-14'), $this->createPayment($eFinancialYear, '03-10'), ['operations' => NULL, 'thirdParty' => '']);
		$this->assertEquals(['Cashflow::operationsRequiredForAttach'], $this->getFails($thrown), 'aucune écriture choisie, '.$this->describeThrown($thrown));

	}

	/** Qui consulte la comptabilité sans la tenir ne rattache rien, par aucune des deux pages. */
	public function testAnObserverIsRefused(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		// Le membre du planning de F5, à qui le cas ouvre la comptabilité en lecture. Son rôle se pose dans le cache de
		// `MemberLib` et non en base : écrit, il passerait par le cache Redis des rôles, que la transaction ne défait pas
		$eUser = \user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::DECOR[\structure\FixtureLib::F4]['owner'])->get();

		$eMember = \structure\Member::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereUser($eUser)
			->get();

		if($this->assertDecorPresent($eMember->notEmpty(), 'le compte '.$eUser['email'].' de F5') === FALSE) {
			return;
		}

		$cache = new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');

		foreach([\structure\Role::LIMITED, \structure\Role::FULL] as $accounting) {

			$cache->setValue(NULL, [$eUser['id'] => new \Collection([static::STRUCTURE => new \structure\Member([
				'id' => $eMember['id'],
				'structure' => static::STRUCTURE,
				'visitedAt' => \Clock::datetime(),
				'role' => new \structure\Role([
					'admin' => FALSE,
					'accounting' => $accounting,
					'accountingAnalyze' => FALSE,
					'selling' => FALSE,
					'planning' => \structure\Role::DENIED,
					'productionAnalyze' => FALSE,
					'productionObserve' => FALSE,
					'commercialisationAnalyze' => FALSE,
				]),
			])])] + $cache->getValue());

			foreach(self::ROUTES as $route) {

				$cOperation = $this->createPayment($eFinancialYear, '03-10');
				$eCashflow = $this->createDebit('03-14');

				$thrown = $this->attach($route, $eCashflow, $cOperation, eUser: $eUser);

				if($accounting === \structure\Role::LIMITED) {
					$this->assertTrue($thrown instanceof \NotAllowedAction, $route.', en lecture : refusé, '.$this->describeThrown($thrown));
					$this->assertEquals([], $this->getLinkedIds($eCashflow), $route.', en lecture : aucun lien');
				} else {
					$this->assertTrue($thrown instanceof \ReloadAction, $route.', le même compte qui tient la comptabilité : accepté, '.$this->describeThrown($thrown));
				}

			}

		}

		\structure\MemberLib::clearCache();

	}

	/** Une ligne d'un cahier de caisse le dit, avant tout le reste. */
	public function testALineOfACashRegisterIsRefused(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');
		$cOperationGroup = \journal\OperationLib::getByHash($cOperation->first()['hash']);

		$eCash = new \cash\Cash(['id' => 990001, 'position' => 1, 'register' => new \cash\Register(['id' => 1])]);

		foreach($cOperationGroup as $eOperation) {
			$eOperation['cash'] = $eCash;
		}

		$eCashflow = $this->createDebit('03-14');

		$this->assertEquals('attach.cash', \journal\OperationLib::getLinkRefusal($eCashflow, $cOperationGroup)[0], 'une écriture du cahier est refusée');
		$this->assertFalse($cOperationGroup->first()->acceptLinkWithoutEntry(), 'et le journal ne propose rien');
		$this->assertEquals(NULL, \journal\OperationLib::getLinkRefusal($eCashflow, \journal\OperationLib::getByHash($cOperation->first()['hash'])), 'la même, hors du cahier, passe');

	}

	/** Une opération prend une écriture, une écriture prend une opération : le lot est refusé entier. */
	public function testSeveralAtOnceAreRefused(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');
		$cOperationOther = $this->createPayment($eFinancialYear, '03-10');
		$eCashflow = $this->createDebit('03-14');
		$eCashflowOther = $this->createDebit('03-14');

		$thrown = $this->attach('bank/cashflow', $eCashflow, $cOperation, ['operations' => [(string)$cOperation->first()['id'], (string)$cOperationOther->first()['id']]]);
		$this->assertEquals(['Operation::attach.severalEntries'], $this->getFails($thrown), 'deux écritures pour une opération');
		$this->assertEquals(['Rattachez une seule écriture à cette opération bancaire.'], $this->getMessages($thrown), 'deux écritures : le message');

		$thrown = $this->attach('journal/operations', $eCashflow, $cOperation, ['cashflow' => [(string)$eCashflow['id'], (string)$eCashflowOther['id']]]);
		$this->assertEquals(['Operation::attach.severalCashflows'], $this->getFails($thrown), 'deux opérations pour une écriture');
		$this->assertEquals(['Choisissez une seule opération bancaire.'], $this->getMessages($thrown), 'deux opérations : le message');

		$this->assertEquals([], $this->getLinkedIds($eCashflow), 'rien n\'est lié à la première opération');
		$this->assertEquals([], $this->getLinkedIds($eCashflowOther), 'ni à la seconde');

	}

	/** Un virement entre deux banques porte une ligne par banque : chacune attend sa propre opération. */
	public function testEachBankOfATransferTakesItsOwnLine(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPiece($eFinancialYear, '03-10', [
			['512', \journal\Operation::CREDIT, self::AMOUNT],
			[self::OTHER_BANK, \journal\Operation::DEBIT, self::AMOUNT],
		]);
		$hash = $cOperation->first()['hash'];

		$eCashflowOut = $this->createDebit('03-10');
		$eCashflowIn = $this->createOnOtherBank($this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement reçu', self::YEAR.'-03-12'));

		$this->assertEquals([$hash], $this->search($eCashflowOut), 'la banque débitée trouve le virement');
		$this->assertTrue($this->attach('bank/cashflow', $eCashflowOut, $cOperation) instanceof \ReloadAction, 'et le prend');
		$this->assertEquals([$this->getLine($cOperation, '512')['id']], $this->getLinkedIds($eCashflowOut), 'pour sa seule ligne');
		$this->assertEquals(0.0, CashflowLib::getById($eCashflowOut['id'])->getReconciliationMissing(), 'il ne manque rien à l\'opération débitée');

		$this->assertTrue(\journal\OperationLib::getByHash($hash)->first()->acceptLinkWithoutEntry(), 'le journal propose encore l\'autre ligne');
		$this->assertEquals([$hash], $this->search($eCashflowIn), 'que la banque créditée trouve libre');

		$thrown = $this->attach('journal/operations', $eCashflowIn, $cOperation);

		$this->assertTrue($thrown instanceof \ReloadAction, 'et prend à son tour, '.$this->describeThrown($thrown));
		$this->assertEquals([$this->getLine($cOperation, self::OTHER_BANK)['id']], $this->getLinkedIds($eCashflowIn), 'pour sa seule ligne');
		$this->assertEquals(0.0, CashflowLib::getById($eCashflowIn['id'])->getReconciliationMissing(), 'il ne manque rien à l\'opération créditée');
		$this->assertFalse(\journal\OperationLib::getByHash($hash)->first()->acceptLinkWithoutEntry(), 'le virement n\'a plus de ligne libre');

	}

	/**
	 * Le tableau du panneau montre l'écriture entière, chaque ligne du côté où elle est enregistrée, virement vu de chaque
	 * banque compris, et la recherche dit ce que la banque voit de l'écriture.
	 */
	public function testTheChosenPieceShowsEachOfItsLines(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$debit = \journal\Operation::DEBIT;
		$credit = \journal\Operation::CREDIT;
		$amount = self::AMOUNT;

		// Sens de l'opération, sur la seconde banque ou non, puis les lignes de l'écriture dans leur ordre
		foreach([
			'fournisseur réglé' => [-1, FALSE, [['401', $debit, $amount], ['512', $credit, $amount]]],
			'client encaissé' => [1, FALSE, [['411', $credit, $amount], ['512', $debit, $amount]]],
			'charge et TVA' => [-1, FALSE, [['627', $debit, 100.0], ['44566', $debit, 37.45], ['512', $credit, $amount]]],
			'escompte saisi en premier' => [-1, FALSE, [['765', $credit, 12.55], ['401', $debit, 150.0], ['512', $credit, $amount]]],
			'virement émis, sa banque en premier' => [-1, FALSE, [['512', $credit, $amount], [self::OTHER_BANK, $debit, $amount]]],
			'virement émis, l\'autre banque en premier' => [-1, FALSE, [[self::OTHER_BANK, $debit, $amount], ['512', $credit, $amount]]],
			'virement reçu, sa banque en premier' => [1, TRUE, [[self::OTHER_BANK, $debit, $amount], ['512', $credit, $amount]]],
			'virement reçu, l\'autre banque en premier' => [1, TRUE, [['512', $credit, $amount], [self::OTHER_BANK, $debit, $amount]]],
		] as $name => [$sign, $isOtherBank, $lines]) {

			$cOperation = $this->createPiece($eFinancialYear, '03-10', $lines);

			$eCashflow = $this->createBankCashflow($sign > 0 ? Cashflow::CREDIT : Cashflow::DEBIT, $sign * $amount, 'Opération du décor', self::YEAR.'-03-12');

			if($isOtherBank) {
				$eCashflow = $this->createOnOtherBank($eCashflow);
			}

			$cOperationFound = $this->query($eCashflow);
			\journal\CashReceiptsBookLib::fillAttachNature($cOperationFound, FALSE);

			$this->assertEquals([$cOperation->first()['hash']], array_values($cOperationFound->getColumn('hash')), $name.' : la recherche trouve l\'écriture');

			$eOperation = $cOperationFound->first();
			$item = \journal\OperationWriteUi::getAutocomplete($eCashflow, $eOperation, isLink: TRUE);
			$panel = $this->renderPanel('bank/cashflow', $eCashflow, new \Collection([$eOperation]));

			$itemText = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($item['itemHtml'])));

			$bankLine = '137,45 € au '.($sign > 0 ? 'débit' : 'crédit').' du compte '.\account\AccountLabelLib::pad($isOtherBank ? self::OTHER_BANK : '512');

			$this->assertTrue(str_contains($itemText, $bankLine), $name.' : la proposition dit le montant, le sens et le compte de la ligne de banque, « '.$itemText.' »');
			$this->assertEquals(0, preg_match('/[-−–]\s*(<[^>]*>\s*)*137,45/u', html_entity_decode($item['itemHtml'])), $name.' : le montant ne se lit pas négatif');
			$this->assertFalse(str_contains($itemText, 'HT') or str_contains($itemText, 'TTC'), $name.' : sans HT ni TTC');

			$expected = array_map(fn(array $line) => [
				\account\AccountLabelLib::pad($line[0]),
				$line[1] === $debit ? number_format($line[2], 2, ',', '') : '',
				$line[1] === $credit ? number_format($line[2], 2, ',', '') : '',
			], $lines);

			// Ce que la recherche ajoute au tableau, puis ce que le tableau rend une fois l'écriture choisie
			foreach(['au choix' => $item['tableRow'], 'une fois choisie' => $panel] as $moment => $html) {

				[$rows, $operationsPosted, $amountsPosted] = $this->readAttachLines($html);

				$this->assertEquals($expected, $rows, $name.', '.$moment.' : chaque ligne, son compte et son côté');
				$this->assertEquals([(float)$eOperation['id']], $operationsPosted, $name.', '.$moment.' : l\'écriture part une seule fois');
				$this->assertEquals([$sign * $amount], $amountsPosted, $name.', '.$moment.' : au signe de l\'opération bancaire');

			}

			$this->assertEquals(1, preg_match('/<table id="cashflow-operations"[^>]* data-single/', $panel), $name.' : une autre écriture choisie remplacera celle-ci');
			$this->assertTrue(str_contains(html_entity_decode($panel), self::MATCHING), $name.' : l\'écriture répond à l\'opération');
			$this->assertEquals(1, preg_match('/data-field="totalAmount"\]\D*([\d,]+)/', $panel, $matches), $name.' : le total sélectionné est rendu');
			$this->assertEquals('137,45', $matches[1] ?? NULL, $name.' : et vaut le montant de l\'opération');

			$this->removePieces();

		}

	}

	/** Sans opération au montant de l'écriture, le panneau du journal mène aux opérations en attente et ne demande rien. */
	public function testAPieceWithoutOperationLeadsToTheWaitingOnes(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');

		foreach([FALSE, TRUE] as $hasCashflow) {

			$eCashflow = $hasCashflow ? $this->createDebit('03-14') : new Cashflow();
			$panel = $this->renderPanel('journal/operations', $eCashflow, $cOperation);
			$label = ($hasCashflow ? 'avec' : 'sans').' opération : ';

			$this->assertEquals($hasCashflow === FALSE, str_contains($panel, '?status=waiting"'), $label.'le lien vers les opérations en attente');
			$this->assertEquals($hasCashflow, str_contains($panel, \util\FormUi::asterisk()), $label.'le champ obligatoire');
			$this->assertFalse(str_contains(html_entity_decode($panel), 'Groupe d\'écritures'), $label.'une seule écriture est annoncée');

		}

	}

	/**
	 * La page de l'opération ne dit pas créée une écriture qui était au journal. Celle qui est passée depuis l'opération,
	 * et tout rattachement en trésorerie, gardent leurs mots.
	 */
	public function testTheOperationPageSaysWhatWasOnlyLinked(): void {

		foreach([\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH] as $accountingType) {

			$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

			[$eFinancialYear] = $this->createYears(TRUE, accountingType: $accountingType);

			$cOperation = $isAccrual ?
				$this->createPayment($eFinancialYear, '03-10') :
				$this->createPiece($eFinancialYear, '03-10', [['627', \journal\Operation::DEBIT, self::AMOUNT]]);

			$eCashflow = $this->createDebit('03-14');

			$this->assertTrue($this->attach('bank/cashflow', $eCashflow, $cOperation) instanceof \ReloadAction, $accountingType.' : accepté');
			$this->checkReadPage($accountingType.', rattachée : ', $eCashflow, $cOperation, isOnlyLinked: $isAccrual);

			if($isAccrual) {

				// Sans le parcours de saisie : la lettre qu'il donne aux écritures passées depuis l'opération
				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_CASHFLOW);
				\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['hash' => $hash]);

				$this->checkReadPage('passée depuis l\'opération : ', $eCashflow, $cOperation, isOnlyLinked: FALSE);

			}

			$this->removePieces();
			$this->removeYears();

		}

	}

	private function checkReadPage(string $label, Cashflow $eCashflow, \Collection $cOperation, bool $isOnlyLinked): void {

		$thrown = $this->replayAsOwner('bank/cashflow', '/@/banque/operation/{id}', 'GET', $cOperation, ['id' => (string)$eCashflow['id'], 'structure' => (string)static::STRUCTURE]);

		if(($thrown instanceof \ViewAction) === FALSE) {
			throw new \Exception('La page de l\'opération ne s\'ouvre pas, '.$this->describeThrown($thrown));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$page = html_entity_decode(strip_tags(new CashflowUi()->getRead($data->eStructure, $data->e)));

		$this->assertEquals($isOnlyLinked ? 2 : 0, substr_count($page, 'Écriture rattachée'), $label.'le titre des lignes et l\'historique');
		$this->assertEquals($isOnlyLinked ? 0 : 1, substr_count($page, 'Saisies sur l\'opération bancaire'), $label.'saisies depuis l\'opération');
		$this->assertEquals($isOnlyLinked ? 0 : 1, substr_count($page, 'Écritures comptables créées'), $label.'créées');

		$types = array_column($data->e['history'], 'date', 'type');

		if($isOnlyLinked) {
			$this->assertEquals('link', array_key_first($types), $label.'le rattachement en tête, avant l\'import');
			$this->assertEquals(NULL, $types['link'], $label.'sans la date de saisie de l\'écriture');
		} else {
			$this->assertTrue($types['operations'] !== NULL, $label.'à la date de saisie de l\'écriture');
		}

	}

	/**
	 * Un chèque enregistré en décembre et débité en janvier : l'écriture de l'exercice précédent, ouvert ou clos, reçoit
	 * l'opération, et le paiement compte toujours dans l'année où il a été enregistré.
	 */
	public function testADecemberChequeDebitedInJanuaryStaysPaidInDecember(): void {

		foreach([\financialYear\FinancialYear::OPEN, \financialYear\FinancialYear::CLOSE] as $status) {

			foreach([TRUE, FALSE] as $hasYearNext) {

				$label = 'exercice de l\'écriture '.$status.', '.($hasYearNext ? 'suivant créé' : 'suivant à créer').' : ';

				[$eFinancialYear, $eFinancialYearNext] = $this->createYears(TRUE);

				// Payée en partie à la réception : le règlement se lit sur la date de règlement de la ligne au 401, non lettrée
				$cOperation = $this->createPiece($eFinancialYear, '12-28', [
					['622', \journal\Operation::DEBIT, self::AMOUNT + 50],
					['401', \journal\Operation::CREDIT, 50.0],
					['512', \journal\Operation::CREDIT, self::AMOUNT],
				]);

				if($hasYearNext === FALSE) {
					\financialYear\FinancialYear::model()->whereId($eFinancialYearNext)->delete();
				}

				$this->setStatus($eFinancialYear, $status);

				$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT, 'Chèque débité', (self::YEAR + 1).'-01-06');

				$this->assertEquals([$cOperation->first()['hash']], $this->search($eCashflow), $label.'la banque trouve l\'écriture de décembre');
				$this->assertTrue(CashflowLib::getForLink(\journal\OperationLib::getByHash($cOperation->first()['hash']))->offsetExists($eCashflow['id']), $label.'le journal trouve l\'opération de janvier');

				$thrown = $this->attach('bank/cashflow', $eCashflow, $cOperation);

				$this->assertTrue($thrown instanceof \ReloadAction, $label.'accepté, '.$this->describeThrown($thrown));

				$dates = array_unique(array_column($this->readRows($cOperation->first()['hash']), 'paymentDate'));

				$this->assertEquals([$status === \financialYear\FinancialYear::OPEN ? self::YEAR.'-12-28' : NULL], array_values($dates), $label.'la date de règlement');

				if($status === \financialYear\FinancialYear::OPEN) {

					$hash = $cOperation->first()['hash'];
					$pieces = [$hash => ['date' => self::YEAR.'-12-28', 'paymentDate' => self::YEAR.'-12-28']];

					$this->assertEquals([$hash => 1.0], \fees\PaymentLib::getPaidByHash($eFinancialYear, $pieces, self::YEAR.'-01-01', self::YEAR.'-12-31'), $label.'les honoraires sont payés en décembre');
					$this->assertEquals([$hash => 0.0], \fees\PaymentLib::getPaidByHash($eFinancialYear, $pieces, (self::YEAR + 1).'-01-01', (self::YEAR + 1).'-12-31'), $label.'et pas en janvier');

				}

				$this->removePieces();
				$this->removeYears();

			}

		}

	}

	/** L'opération qui précède l'exercice de l'écriture, ou qui le suit de deux, ne lui répond pas. */
	public function testAnOperationOutOfTheTwoYearsIsRefused(): void {

		[, $eFinancialYearNext] = $this->createYears(TRUE);

		$cOperation = $this->createPiece($eFinancialYearNext, '01-05', [['401', \journal\Operation::DEBIT, self::AMOUNT], ['512', \journal\Operation::CREDIT, self::AMOUNT]], year: self::YEAR + 1);

		$message = 'Choisissez une écriture de l\'exercice de l\'opération bancaire ou de l\'exercice précédent.';

		foreach(self::ROUTES as $route) {
			$this->checkRefused($route.', opération de l\'exercice d\'avant : ', $route, 'attach.financialYear', $this->createDebit('12-30'), $cOperation, $message);
		}

		$eCashflowLate = $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT, 'Débit tardif', (self::YEAR + 3).'-01-06');

		$this->checkRefused('deux ans après : ', 'journal/operations', 'attach.financialYear', $eCashflowLate, $cOperation, $message);

	}

	/** Deux opérations jugées avant que la première n'écrive : la seconde est refusée et rien ne bouge. */
	public function testASecondOperationDoesNotTakeTheSameLine(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$cOperation = $this->createPayment($eFinancialYear, '03-10');
		$eCashflowFirst = $this->createDebit('03-14');
		$eCashflowSecond = $this->createDebit('03-15');

		$cOperationGroup = \journal\OperationLib::getByHash($cOperation->first()['hash']);

		$this->assertEquals(NULL, \journal\OperationLib::getLinkRefusal($eCashflowSecond, $cOperationGroup), 'contrôle du contrôle : la seconde est jugée bonne avant l\'écriture de la première');

		CashflowLib::link($eCashflowFirst, $cOperationGroup->first(), 'operation');

		$before = $this->readRows($cOperation->first()['hash']);
		$depth = array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));

		try {
			CashflowLib::link($eCashflowSecond, $cOperationGroup->first(), 'operation');
			$refused = FALSE;
		} catch(\NotExpectedAction) {
			$refused = TRUE;
		}

		while(array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')) > $depth) {
			Cashflow::model()->commit();
		}

		$this->assertTrue($refused, 'la seconde est refusée sous le verrou');
		$this->assertEquals([], $this->getLinkedIds($eCashflowSecond), 'sans lien');
		$this->assertEquals(Cashflow::WAITING, CashflowLib::getById($eCashflowSecond['id'])['status'], 'elle attend toujours');
		$this->assertEquals($before, $this->readRows($cOperation->first()['hash']), 'et l\'écriture ne change pas');

		$this->checkRefused('envoyée après coup : ', 'bank/cashflow', 'attach.bankLineLinked', $eCashflowSecond, $cOperation, 'La ligne de banque de cette écriture est déjà rattachée à une autre opération bancaire. Choisissez une autre écriture.');

	}

	/**
	 * Un rapprochement apparu après l'affichage : l'opération attend toujours, mais son reste n'est plus celui de la ligne
	 * de banque. La page le lit à l'envoi ; validé entre son jugement et le verrou, seul `link()` peut le voir.
	 */
	public function testAReconciliationMeanwhileIsSeen(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$partial = ['attach.bankLine', 'Cette écriture ne correspond pas à l\'opération bancaire. Choisissez une écriture avec une seule ligne au compte 51200000, de 97,45 € au crédit.'];
		$whole = ['attach.cashflowClosed', 'Vous ne pouvez plus rattacher d\'écriture à cette opération bancaire. Choisissez une autre opération.'];

		foreach([\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, \journal\JournalSetting::HASH_LETTER_WRITE] as $letter) {

			foreach([Cashflow::PARTIAL => [40.0, $partial], Cashflow::TOTAL => [self::AMOUNT, $whole]] as $status => [$amount, [$fail, $message]]) {

				foreach(self::ROUTES as $route) {

					$label = $letter.', '.$status.', '.$route.' : ';

					$cOperation = $this->createPayment($eFinancialYear, '03-10', $letter);
					$before = $this->readRows($cOperation->first()['hash']);

					// Lue avant le rapprochement, comme la page l'a jugée
					$eCashflow = $this->createDebit('03-14');
					$cOperationGroup = \journal\OperationLib::getByHash($cOperation->first()['hash']);

					$this->assertEquals(NULL, \journal\OperationLib::getLinkRefusal($eCashflow, $cOperationGroup), $label.'contrôle du contrôle : jugée bonne avant le rapprochement');

					$this->reconciliate($eCashflow, $status, $amount);

					$depth = array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));

					try {
						CashflowLib::link($eCashflow, $cOperationGroup->first(), 'operation');
						$thrown = new \Exception('Lien posé');
					} catch(\Throwable $e) {
						$thrown = $e;
					}

					$this->assertEquals(['Operation::'.$fail], $this->getFails($thrown), $label.'sous le verrou, '.$this->describeThrown($thrown));
					$this->assertEquals([$message], $this->getMessages($thrown), $label.'sous le verrou, son message');

					$thrown = $this->attach($route, $eCashflow, $cOperation);

					// La page de la banque lit l'opération avant l'envoi : entièrement rapprochée, elle le dit elle-même
					if($status === Cashflow::TOTAL and $route === 'bank/cashflow') {
						$this->assertEquals(['Cashflow::allocate.reconciliated'], $this->getFails($thrown), $label.'à l\'envoi, '.$this->describeThrown($thrown));
						$this->assertEquals(['Cette opération bancaire est déjà rapprochée. Rechargez la page pour la voir à jour.'], $this->getMessages($thrown), $label.'à l\'envoi, son message');
					} else {
						$this->assertEquals(['Operation::'.$fail], $this->getFails($thrown), $label.'à l\'envoi, '.$this->describeThrown($thrown));
						$this->assertEquals([$message], $this->getMessages($thrown), $label.'à l\'envoi, son message');
					}

					$this->assertEquals($depth, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')), $label.'la transaction du refus est refermée');
					$this->assertEquals([], $this->getLinkedIds($eCashflow), $label.'aucun lien');
					$this->assertEquals(Cashflow::WAITING, CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération attend toujours');
					$this->assertEquals($before, $this->readRows($cOperation->first()['hash']), $label.'l\'écriture ne change pas');

				}

			}

		}

	}

	/** La trésorerie et le livre rattachent comme avant : une contrepartie, à la date du débit, sous une lettre neuve. */
	public function testCashAndBookAreUnchanged(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ', assujettie : ' : ', non assujettie : ');

			[$eFinancialYear] = $this->createYears($hasVat, $accountingMode, \financialYear\FinancialYear::CASH);

			$cOperationPaid = $this->createPayment($eFinancialYear, '03-10');

			$this->assertFalse(\journal\OperationLib::getByHash($cOperationPaid->first()['hash'])->first()->acceptLinkWithoutEntry(), $label.'aucun lien sans écriture');
			$this->assertEquals([], \journal\OperationLib::getFreeBankLines(new \Collection([$this->createDebit('03-14')])), $label.'aucune ligne de banque libre');

			foreach(self::ROUTES as $route) {

				$thrown = $this->attach($route, $this->createDebit('03-14'), $cOperationPaid);

				$this->assertTrue($thrown instanceof \FailAction and str_starts_with($this->getFails($thrown)[0], 'Operation::attach.bankAccount'), $label.$route.', une écriture qui porte sa banque reste refusée, '.$this->describeThrown($thrown));

				$cOperation = $this->createPiece($eFinancialYear, '03-10', [['627', \journal\Operation::DEBIT, self::AMOUNT]]);
				$eCashflow = $this->createDebit('03-14');

				$this->assertEquals([$cOperation->first()['hash']], array_values($this->query($eCashflow)->getColumn('hash')), $label.$route.', la recherche propose la charge sans contrepartie, et elle seule');

				$panel = $this->readPanel($route, $eCashflow, $cOperation);

				$this->assertTrue(str_contains($panel, match($route) {
					'bank/cashflow' => 'Vos écritures sont équilibrées.',
					'journal/operations' => 'Recherchez une opération bancaire par son libellé',
				}), $label.$route.', le panneau s\'ouvre');
				$this->assertFalse(str_contains($panel, self::FROZEN), $label.$route.', et ne dit rien de définitif');

				if($route === 'bank/cashflow') {

					$html = $this->renderPanel($route, $eCashflow, $cOperation);
					[$rows, , $amountsPosted] = $this->readAttachLines($html);

					$this->assertEquals([['', '137,45']], array_map(fn(array $row) => array_slice($row, 1), $rows), $label.'le montant se lit du côté de la contrepartie de banque à écrire');
					$this->assertEquals([-self::AMOUNT], $amountsPosted, $label.'et part au signe de l\'opération');
					$this->assertFalse(str_contains($html, 'data-single'), $label.'plusieurs écritures peuvent être choisies');

				}

				\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['number' => 990001]);
				$this->assertFalse(str_contains($this->readPanel($route, $eCashflow, $cOperation), self::FROZEN), $label.$route.', même sur une écriture validée');
				\journal\Operation::model()->whereHash($cOperation->first()['hash'])->update(['number' => NULL]);

				$thrown = $this->attach($route, $eCashflow, $cOperation);

				$this->assertTrue($thrown instanceof \ReloadAction, $label.$route.', une charge sans contrepartie se rattache, '.$this->describeThrown($thrown));

				$cOperationAttached = \journal\OperationLib::getByHash(\journal\OperationLib::getById($cOperation->first()['id'])['hash']);

				$this->assertEquals(2, $cOperationAttached->count(), $label.$route.', avec sa ligne de banque');
				$this->assertEquals([self::YEAR.'-03-14'], array_values(array_unique($cOperationAttached->getColumn('paymentDate'))), $label.$route.', à la date du débit');
				$this->assertEquals(\journal\JournalSetting::HASH_LETTER_ATTACH, mb_substr($cOperationAttached->first()['hash'], -1), $label.$route.', sous la lettre du rattachement');

			}

			$this->removePieces();
			$this->removeYears();

		});

	}

	/**
	 * Un panneau ouvert par son adresse, sans page dessous, se redemande lui-même après l'envoi (`ajaxReload`, ajax.js), sur une
	 * opération qui ne l'accepte plus. Rattachement, enregistrement ou enregistrement d'un groupe, il mène à la liste des
	 * opérations, où le message du geste se lit encore.
	 */
	public function testAPanelOpenedAloneLeadsToTheOperations(): void {

		foreach([
			'à l\'engagement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
			'en trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
			'au livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
		] as $name => [$accountingMode, $accountingType]) {

			foreach([TRUE, FALSE] as $hasVat) {

				$label = $name.($hasVat ? ', assujettie, ' : ', non assujettie, ');

				[$eFinancialYear] = $this->createYears($hasVat, $accountingMode, $accountingType);

				$cOperation = match($accountingType) {
					\financialYear\FinancialYear::ACCRUAL => $this->createPayment($eFinancialYear, '03-10'),
					\financialYear\FinancialYear::CASH => $this->createPiece($eFinancialYear, '03-10', [['627', \journal\Operation::DEBIT, self::AMOUNT]]),
				};
				$eCashflow = $this->createDebit('03-14');

				$this->checkPanelAlone($label.'rattachement : ', 'attach', [$eCashflow], $eFinancialYear, fn() => $this->attach('bank/cashflow', $eCashflow, $cOperation), 'L\'opération bancaire a bien été rattachée !');
				$this->removePieces();

				foreach([
					'enregistrement : ' => [[$this->createDebit('03-14')], 'Les écritures ont bien été attribuées.'],
					'enregistrement d\'un groupe : ' => [[$this->createDebit('04-14'), $this->createDebit('04-14')], 'Les écritures ont bien été créées et rattachées à toutes les opérations bancaires sélectionnées.'],
				] as $gesture => [$cashflows, $message]) {
					$this->checkPanelAlone($label.$gesture, 'allocate', $cashflows, $eFinancialYear, fn() => $this->allocate($cashflows, $eFinancialYear), $message);
				}

				$rules = \journal\Operation::model()
					->whereFinancialYear($eFinancialYear)
					->whereDescription('Frais du décor')
					->whereAccountLabel('LIKE', '627%')
					->getColumn('vatRule');

				$this->assertEquals([$hasVat ? \journal\Operation::VAT_HC : \journal\Operation::VAT_0], array_values(array_unique($rules)), $label.'les charges enregistrées ont la règle de TVA de la structure');

				$this->removePieces();
				$this->removeYears();

			}

		}

	}

	/** Le panneau `$name` ouvert par son adresse, son envoi `$send`, ce que le navigateur en fait, puis la même adresse rouverte. */
	private function checkPanelAlone(string $label, string $name, array $cashflows, \financialYear\FinancialYear $eFinancialYear, \Closure $send, string $message): void {

		$url = '/'.static::STRUCTURE.'/banque/operations';

		$opened = $this->openPanel('http', $name, $cashflows, $eFinancialYear);
		$this->assertTrue($opened instanceof \ViewAction and new \ReflectionProperty(\ViewAction::class, 'path')->getValue($opened) === NULL, $label.'le panneau s\'ouvre par son adresse, '.$this->describeThrown($opened));

		$sent = $send();
		$this->assertTrue($sent instanceof \ReloadAction, $label.'accepté, '.$this->describeThrown($sent));

		$reloaded = $this->openPanel('ajax', $name, $cashflows, $eFinancialYear);
		$address = '/bank/cashflow:'.$name.'?'.http_build_query($this->getPanelInput($cashflows));

		$this->assertEquals([
			'asked' => ['GET '.$address, 'GET '.$url],
			'left' => [],
			'said' => [$message],
		], $this->playPanelAlone($address, $this->getAnswer($sent), $this->getAnswer($reloaded)), $label.'la liste arrive sans quitter la page, et le message se lit encore, '.$this->describeThrown($reloaded));

		$reopened = $this->openPanel('http', $name, $cashflows, $eFinancialYear);
		$this->assertEquals($url, ($reopened instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($reopened) : $reopened::class, $label.'rouvert par son adresse, il mène à la même liste');

	}

	/** Le panneau d'une opération, ou d'un groupe, demandé par la page (`ajax`) ou par son adresse (`http`). */
	private function openPanel(string $requestedWith, string $name, array $cashflows, \financialYear\FinancialYear $eFinancialYear): \Throwable {

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose
		\session\SessionLib::set('userDeletedAt', NULL);

		return $this->requestWith($requestedWith, fn() => $this->replayAsOwner('bank/cashflow', $name, 'GET', $this->getViewed($eFinancialYear), $this->getPanelInput($cashflows) + ['structure' => (string)static::STRUCTURE]));

	}

	/** Une opération seule ne poste pas de groupe, comme la liste la demande (`CashflowList`, cashflow.js). */
	private function getPanelInput(array $cashflows): array {

		$ids = array_map(fn(Cashflow $eCashflow) => (string)$eCashflow['id'], $cashflows);

		return ['id' => $ids[0]] + (count($ids) > 1 ? ['group' => $ids] : []);

	}

	/** L'exercice que la page affiche, lu par `replayAsOwner()` sur une écriture. */
	private function getViewed(\financialYear\FinancialYear $eFinancialYear): \Collection {
		return new \Collection([new \journal\Operation(['financialYear' => $eFinancialYear])]);
	}

	/** « Créer de nouvelles écritures », envoyé avec une charge qui couvre les opérations. */
	private function allocate(array $cashflows, \financialYear\FinancialYear $eFinancialYear): \Throwable {

		$date = $cashflows[0]['date'];

		return $this->replayAsOwner('bank/cashflow', (count($cashflows) > 1) ? 'doAllocateGroup' : 'doAllocate', 'POST', $this->getViewed($eFinancialYear), $this->getPanelInput($cashflows) + [
			'structure' => (string)static::STRUCTURE,
			'financialYear' => (string)$eFinancialYear['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'paymentDate' => $date,
			'date' => [$date],
			'accountNumber' => ['627'],
			'accountLabel' => [\account\AccountLabelLib::pad('627')],
			'description' => ['Frais du décor'],
			'document' => [''],
			'thirdParty' => [''],
			'type' => [\journal\Operation::DEBIT],
			'amount' => [(string)(count($cashflows) * self::AMOUNT)],
			'vatRate' => ['0'],
			'vatRule' => [\journal\Operation::VAT_HC],
			'vatValue' => ['0'],
		]);

	}

	private function requestWith(string $requestedWith, \Closure $request): mixed {

		$property = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $property->getValue();
		$property->setValue(NULL, $requestedWith);

		try {
			return $request();
		} finally {
			$property->setValue(NULL, $requestedWithInitial);
		}

	}

	/** La réponse que reçoit une requête ajax, vide quand la page rend son panneau. */
	private function getAnswer(\Throwable $thrown): array {

		if($thrown instanceof \ViewAction) {

			$path = new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown);

			if($path === NULL) {
				return [];
			}

			$view = $this->getView('bank/cashflow', ltrim($path, ':'));
			$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown), $template);

			return $template->pushInstructions()->getOutput();

		}

		if(($thrown instanceof \Action) === FALSE) {
			throw $thrown;
		}

		return $this->requestWith('ajax', function() use($thrown) {

			ob_start();

			try {
				$thrown->run();
			} finally {
				$output = ob_get_clean();
			}

			return json_decode($output, TRUE);

		});

	}

	/**
	 * L'envoi du seul panneau ouvert, à l'adresse `$address` : ce que la page redemande ensuite, l'adresse où le navigateur la
	 * quitte, et les messages qui se lisent à l'arrivée, une navigation effaçant ceux d'avant (`navigationStart`, lime.js).
	 */
	private function playPanelAlone(string $address, array $sent, array $reloaded): array {

		return $this->play('
			const page = load();
			const {qs} = page;
			const said = [];

			page.location.href = "https://www.dev" + '.json_encode($address).';
			page.qsa = selector => (selector === ".panel.open") ? [panel] : [];
			page.qs = (selector, found) => (selector === `.panel.open[data-context="new"]`) ? panel : qs(selector, found);
			page.document.dispatchEvent = ({type}) => {
				if(type === "navigationStart") {
					said.length = 0;
				}
			};
			page.Lime.Alert.showStaticSuccess = message => said.push(message);

			new page.Ajax.Query(form).url("/bank/cashflow:doSend").body({id: 1}).fetch();

			requests[0].answer('.json_encode($sent).');
			await wait(80);
			requests[1]?.answer('.json_encode($reloaded).');
			await wait(80);
			requests[2]?.answer({__instructions: []});
			await wait(80);

			return {
				asked: requests.slice(1).map(({method, url}) => method + " " + url.replace("https://www.dev", "")),
				left: left,
				said: said
			};
		');

	}

	/** Le menu de l'opération propose le rattachement quand une écriture lui répond, et lui seul. */
	public function testTheListKnowsWhichOperationHasAPiece(): void {

		[$eFinancialYear] = $this->createYears(TRUE);

		$this->createPayment($eFinancialYear, '03-10');

		$eCashflowMatched = $this->createDebit('03-14');
		$eCashflowNextYear = $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT, 'Débit de l\'année suivante', (self::YEAR + 1).'-01-06');
		$eCashflowOther = $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT - 1, 'Débit sans écriture', self::YEAR.'-03-14');

		// Une écriture sur le compte de la seconde banque, d'un autre montant, et l'opération de cette banque au montant de la première
		$this->createPiece($eFinancialYear, '03-10', [['401', \journal\Operation::DEBIT, self::AMOUNT + 5], [self::OTHER_BANK, \journal\Operation::CREDIT, self::AMOUNT + 5]]);
		$eCashflowOtherBank = $this->createOnOtherBank($this->createDebit('03-14'));

		$cCashflow = new \Collection([$eCashflowMatched['id'] => $eCashflowMatched, $eCashflowNextYear['id'] => $eCashflowNextYear, $eCashflowOther['id'] => $eCashflowOther, $eCashflowOtherBank['id'] => $eCashflowOtherBank]);

		\journal\OperationLib::fillFreeBankLine($cCashflow);

		$this->assertTrue($cCashflow[$eCashflowMatched['id']]['hasFreeBankLine'], 'proposé à l\'opération du montant');
		$this->assertTrue($cCashflow[$eCashflowNextYear['id']]['hasFreeBankLine'], 'et à celle de l\'exercice suivant');
		$this->assertFalse($cCashflow[$eCashflowOther['id']]['hasFreeBankLine'], 'pas à une opération d\'un autre montant');
		$this->assertFalse($cCashflow[$eCashflowOtherBank['id']]['hasFreeBankLine'], 'ni à celle d\'une autre banque');

	}

	/**
	 * Le message se lit rendu par le `FailWatch` du refus, comme la page le montre, et chaque lien s'ouvre comme on le
	 * suivrait.
	 *
	 * @param string[] $links Les pages où mènent les liens du message, dans leur ordre
	 */
	private function checkRefused(string $label, string $route, string $fail, Cashflow $eCashflow, \Collection $cOperation, string $message, array $links = []): void {

		$hash = $cOperation->first()['hash'];

		$before = $this->readRows($hash);
		$count = \journal\Operation::model()->count();

		$thrown = $this->attach($route, $eCashflow, $cOperation);

		$this->assertEquals(['Operation::'.$fail], $this->getFails($thrown), $label.'le refus et lui seul, '.$this->describeThrown($thrown));
		$this->assertEquals([$message], $this->getMessages($thrown), $label.'son message');
		$this->checkLinks($label, $thrown, $eCashflow, $cOperation, $links);
		$this->assertEquals($before, $this->readRows($hash), $label.'aucune ligne ne change');
		$this->assertEquals($count, \journal\Operation::model()->count(), $label.'aucune n\'est créée');
		$this->assertEquals([], $this->getLinkedIds($eCashflow), $label.'aucun lien');
		$this->assertEquals(Cashflow::WAITING, CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération attend toujours');
		$this->assertFalse(in_array($hash, $this->search($eCashflow), TRUE), $label.'la recherche ne propose pas l\'écriture');

	}

	/** @return \financialYear\FinancialYear[] deux exercices contigus, ouverts */
	private function createYears(bool $hasVat, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, string $accountingType = \financialYear\FinancialYear::ACCRUAL): array {

		$this->removeYears();

		$financialYears = [];

		foreach([self::YEAR, self::YEAR + 1] as $year) {

			$eFinancialYear = \financialYear\FinancialYearLib::initializeFirst($this->eStructure, [
				'startDate' => $year.'-01-01',
				'endDate' => $year.'-12-31',
				'taxSystem' => ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? \financialYear\FinancialYear::MICRO_BA : \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
				'accountingMode' => $accountingMode,
				'accountingType' => $accountingType,
				'plan' => \financialYear\FinancialYear::AGRICULTURAL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
			], origin: 'onboarding');

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat, $accountingType);

			$financialYears[] = $eFinancialYear;

		}

		$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], 'le produit lit l\'assujettissement annoncé');

		return array_map(fn(\financialYear\FinancialYear $eFinancialYear) => \financialYear\FinancialYearLib::getById($eFinancialYear['id']), $financialYears);

	}

	/** Les exercices du décor, posés par la transaction : aucune structure n'en tient à ces années. */
	private function removeYears(): void {

		\financialYear\FinancialYear::model()
			->whereStartDate('IN', [self::YEAR.'-01-01', (self::YEAR + 1).'-01-01'])
			->delete();

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Les écritures et les opérations du cas, pour que le suivant ne trouve que les siennes. */
	private function removePieces(): void {

		$operationIds = \journal\Operation::model()
			->whereDate('<=', (self::YEAR + 1).'-12-31')
			->getColumn('id');

		\journal\OperationCashflow::model()->whereOperation('IN', $operationIds)->delete();
		\journal\Operation::model()->whereId('IN', $operationIds)->delete();
		Cashflow::model()->whereDate('<=', (self::YEAR + 1).'-12-31')->delete();

	}

	/** Sans FinancialYearLib : la clôture passe par son écran, dont le cas n'a pas besoin. */
	private function setStatus(\financialYear\FinancialYear $eFinancialYear, string $status): void {

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear)
			->update(['status' => $status, 'closeDate' => ($status === \financialYear\FinancialYear::CLOSE) ? \Clock::date() : NULL]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Le règlement d'un fournisseur, saisi au journal avec sa ligne de banque. */
	private function createPayment(\financialYear\FinancialYear $eFinancialYear, string $day, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE): \Collection {

		return $this->createPiece($eFinancialYear, $day, [
			['401', \journal\Operation::DEBIT, self::AMOUNT],
			['512', \journal\Operation::CREDIT, self::AMOUNT],
		], $letter);

	}

	private function createPiece(\financialYear\FinancialYear $eFinancialYear, string $day, array $lines, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE, string $journal = \journal\JournalSetting::JOURNAL_CODE_BUY, ?string $hash = NULL, int $year = self::YEAR): \Collection {

		$hash ??= \journal\OperationLib::generateHash($letter);

		foreach($lines as [$class, $type, $amount]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $eFinancialYear['id'],
				'date' => $year.'-'.$day,
				// Le plan du décor ne porte que 512 : la seconde banque s'y distingue par son compte détaillé
				'accountNumber' => ($class === self::OTHER_BANK) ? '512' : $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'journalCode' => \journal\JournalCodeLib::askByCode($journal)['id'],
				'hash' => $hash,
				'description' => 'Règlement du décor',
				'type' => $type,
				'amount' => $amount,
			]);

		}

		return \journal\OperationLib::getByHash($hash);

	}

	private function getLine(\Collection $cOperation, string $class): \journal\Operation {
		return $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['accountLabel'] === \account\AccountLabelLib::pad($class))->first();
	}

	private function markWithoutProof(\Collection $cOperation): void {

		// Sans build() : la marque du décor se pose aussi sur une écriture qui n'est pas une charge
		$eOperationMissing = new \proof\OperationMissing([
			'hash' => $cOperation->first()['hash'],
			'reason' => \proof\OperationMissing::LOST,
		]);

		\proof\OperationMissing::model()->insert($eOperationMissing);

		\journal\Operation::model()
			->whereHash($cOperation->first()['hash'])
			->update(['isWithoutProof' => TRUE]);

	}

	private function createDebit(string $day): Cashflow {
		return $this->createBankCashflow(Cashflow::DEBIT, -self::AMOUNT, 'Débit du décor', self::YEAR.'-'.$day);
	}

	/** Sans ReconciliationLib : le cas n'a besoin que de ce que le rapprochement laisse sur l'opération, pas d'une facture. */
	private function reconciliate(Cashflow $eCashflow, string $status, float $amount): void {

		$eReconciliation = new Reconciliation([
			'cashflow' => $eCashflow,
			'source' => Reconciliation::CASH,
			'amount' => -$amount,
			'paidAt' => $eCashflow['date'],
		]);

		Reconciliation::model()->insert($eReconciliation);

		Cashflow::model()->whereId($eCashflow)->update(['reconciliationStatus' => $status]);

	}

	private function createOnOtherBank(Cashflow $eCashflow): Cashflow {

		$eBankAccount = $this->once('otherBankAccount', function() {

			$eBankAccount = new BankAccount([
				'description' => 'Seconde banque du décor '.uniqid(),
				'accountNumber' => self::OTHER_BANK,
			]);

			BankAccountLib::create($eBankAccount);

			return $eBankAccount;

		});

		// Aucun geste du produit n'écrit le compte d'une opération : il vient de l'import
		$eCashflow['account'] = $eBankAccount;
		Cashflow::model()->select('account')->update($eCashflow);

		return CashflowLib::getById($eCashflow['id']);

	}

	/** Les écritures que la recherche du panneau propose, par leur groupe. */
	private function search(Cashflow $eCashflow): array {

		$cOperation = $this->query($eCashflow);

		\journal\CashReceiptsBookLib::fillAttachNature($cOperation, FALSE);

		// Ce que lit la vue de la recherche : le groupe où ranger la ligne, et de quoi la rendre
		foreach($cOperation as $eOperation) {
			$this->assertFalse($eOperation['isThirdParty'], 'une écriture proposée n\'est mise en avant par aucun tiers');
			$this->assertEquals($eOperation['id'], \journal\OperationWriteUi::getAutocomplete($eCashflow, $eOperation, isLink: TRUE)['value'], 'et se rend dans la liste');
			$this->assertTrue(str_contains(CashflowUi::getOperationLineForAttachment($eCashflow, $eOperation, isCashReceipts: FALSE, isLink: TRUE), \util\TextUi::money(self::AMOUNT)), 'puis dans le tableau, au montant de l\'opération, virement compris');
		}

		$hashes = $cOperation->getColumn('hash');

		sort($hashes);

		return $hashes;

	}

	/** La recherche telle que le panneau la demande, sans mot. */
	private function query(Cashflow $eCashflow): \Collection {

		return \journal\OperationLib::getForAttachQuery($eCashflow, new \Search([
			'query' => '',
			'thirdParty' => new \thirdParty\ThirdParty(),
			'excludedOperationIds' => [''],
			'excludedPrefix' => ['512'],
		]));

	}

	private function getLinkedIds(Cashflow $eCashflow): array {

		$ids = \journal\OperationCashflow::model()
			->select('operation')
			->whereCashflow($eCashflow)
			->getCollection()
			->getColumnCollection('operation')
			->getIds();

		sort($ids);

		return $ids;

	}

	/** Toutes les colonnes de chaque ligne de l'écriture. */
	private function readRows(string $hash): array {

		$properties = \journal\Operation::model()->getProperties();

		$rows = [];

		foreach(\journal\Operation::model()->select($properties)->whereHash($hash)->sort('id')->getCollection() as $eOperation) {

			foreach($properties as $property) {
				$value = $eOperation[$property];
				$rows[$eOperation['id']][$property] = ($value instanceof \Element) ? ($value->empty() ? NULL : $value['id']) : $value;
			}

		}

		return $rows;

	}

	private function without(array $rows, array $properties): array {
		return array_map(fn(array $row) => array_diff_key($row, array_flip($properties)), $rows);
	}

	private function getFails(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [];
	}

	/** Le texte des refus tel que la page le montre, balises retirées. */
	private function getMessages(\Throwable $thrown): array {

		if(($thrown instanceof \FailAction) === FALSE) {
			return [];
		}

		return array_map(
			fn(string $message) => str_replace(["\u{00A0}", "\u{202F}"], ' ', html_entity_decode(strip_tags($message))),
			array_column($thrown->getFailWatch()->format(), 1)
		);

	}

	/** Les liens du message, chacun ouvert à son adresse, sans autre paramètre que les siens. */
	private function checkLinks(string $label, \Throwable $thrown, Cashflow $eCashflow, \Collection $cOperation, array $links): void {

		preg_match_all('/<a href="([^"]*)"/', implode('', array_column(($thrown instanceof \FailAction) ? $thrown->getFailWatch()->format() : [], 1)), $matches);

		$this->assertEquals($links, array_map(fn(string $url) => ltrim((string)parse_url($url, PHP_URL_PATH), '/'), $matches[1]), $label.'les pages de ses liens');

		foreach($matches[1] as $url) {

			[$request, $name] = explode(':', ltrim(parse_url($url, PHP_URL_PATH), '/'));
			parse_str(parse_url($url, PHP_URL_QUERY), $input);

			$this->assertEquals((string)$eCashflow['id'], $input['id'] ?? $input['cashflow'] ?? NULL, $label.$name.', pour cette opération bancaire');

			$opened = $this->replayAsOwner($request, $name, 'GET', $cOperation, $input);

			$this->assertTrue($opened instanceof \ViewAction, $label.$name.', la page s\'ouvre, '.$this->describeThrown($opened));

		}

	}

	/** Rejoue le rattachement par le propriétaire du décor, sur l'exercice de l'écriture, choisi en mémoire seulement. */
	private function attach(string $route, Cashflow $eCashflow, \Collection $cOperation, array $overrides = [], \user\User $eUser = new \user\User()): \Throwable {

		$input = $overrides + ['operations' => [(string)$cOperation->first()['id']]] + match($route) {
			'bank/cashflow' => ['id' => (string)$eCashflow['id']],
			'journal/operations' => ['cashflow' => [(string)$eCashflow['id']]],
		};

		// La trésorerie et le livre demandent un tiers, l'engagement n'en lit pas
		$input += ['thirdParty' => (string)$this->getAttachThirdParty()['id']];

		// Un champ à NULL n'est pas envoyé
		$input = array_filter($input, fn(mixed $value) => $value !== NULL);

		return $this->replayAsOwner($route, 'doAttach', 'POST', $cOperation, $input + ['structure' => (string)static::STRUCTURE], $eUser);

	}

	/** Le texte du panneau, balises retirées : celui de la banque après le choix de l'écriture, celui du journal à son ouverture. */
	private function readPanel(string $route, Cashflow $eCashflow, \Collection $cOperation): string {
		return html_entity_decode(strip_tags($this->renderPanel($route, $eCashflow, $cOperation)));
	}

	/**
	 * Les lignes du tableau du panneau, chacune par son compte et ses montants au débit et au crédit, puis les écritures et
	 * les montants que le formulaire envoie.
	 */
	private function readAttachLines(string $html): array {

		$getAmount = fn(string $cell) => preg_replace('/[^\d,]/u', '', html_entity_decode(strip_tags($cell)));

		$rows = [];
		$posted = ['operations' => [], 'amounts' => []];

		preg_match_all('/<tr data-operation="\d+">(.*?)<\/tr>/s', $html, $lines);

		foreach($lines[1] as $line) {

			preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $line, $cells);
			$rows[] = [$cells[1][1], $getAmount($cells[1][5]), $getAmount($cells[1][6])];

			foreach(array_keys($posted) as $name) {

				preg_match_all('/<input[^>]*name="'.$name.'\[\]"[^>]*>/', $line, $inputs);

				foreach($inputs[0] as $input) {
					preg_match('/value="([^"]*)"/', $input, $value);
					$posted[$name][] = round((float)$value[1], 2);
				}

			}

		}

		return [$rows, $posted['operations'], $posted['amounts']];

	}

	/** Le panneau tel que la page le rend. */
	private function renderPanel(string $route, Cashflow $eCashflow, \Collection $cOperation): string {

		[$name, $input] = match($route) {
			'bank/cashflow' => ['calculateAttach', ['id' => (string)$eCashflow['id'], 'operations' => [(string)$cOperation->first()['id']]]],
			'journal/operations' => ['attach', ['ids' => [(string)$cOperation->first()['id']]]],
		};

		$thrown = $this->replayAsOwner($route, $name, 'GET', $cOperation, $input + ['structure' => (string)static::STRUCTURE]);

		if(($thrown instanceof \ViewAction) === FALSE) {
			throw new \Exception($route.':'.$name.' ne rend pas son panneau, '.$this->describeThrown($thrown));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$view = $this->getView($route, $name);
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$eStructureInitial = \structure\Structure::getConnected();

		\structure\Structure::setConnected($data->eStructure);

		try {

			$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
			$instructions = $template->formatInstructions();
			$html = ($panel instanceof \Panel) ? $panel->body : '';

			array_walk_recursive($instructions, function(mixed $value) use(&$html) {
				$html .= is_string($value) ? $value.' ' : '';
			});

		} finally {
			\structure\Structure::setConnected($eStructureInitial);
		}

		return $html;

	}

	/** Le propriétaire du décor, ou `$eUser`, sur l'exercice de l'écriture. */
	private function replayAsOwner(string $route, string $name, string $method, \Collection $cOperation, array $input, \user\User $eUser = new \user\User()): \Throwable {

		if($eUser->empty()) {

			$eUser = \user\User::model()
				->select(\user\User::getSelection())
				->whereEmail(\structure\FixtureLib::DECOR[static::STRUCTURE]['owner'])
				->get();

		}

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $cOperation->first()['financialYear']['id']]] + $viewsCachedInitial);

		try {
			return $this->replayPage($route, $name, $method, $eUser, $input);
		} finally {
			$viewsCached->setValue(NULL, $viewsCachedInitial);
		}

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
