<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Rapprocher une vente, une facture ou un achat dont le règlement est déjà au journal avec sa ligne de banque : à
 * l'engagement, l'import écrirait ce règlement une seconde fois (`WritingAlertLib::checkReconciliation()`). Avant que rien
 * ne soit rapproché :
 * - les deux panneaux, depuis l'opération et depuis le règlement, montrent l'écriture avec sa case, et une opération
 *   traitée entre-temps est refusée avant, sans case ;
 * - la proposition seule et la sélection, qui n'ont pas de case, sont refusées, la première avec le lien du panneau ;
 * - l'écriture se supprime quand elle ne contient que ce règlement et se modifie encore, et se rattache sinon ;
 * - la TVA d'une vente due à l'encaissement, ou de son avoir, reste au compte d'attente quand l'écriture est rattachée ;
 * - une opération déjà rapprochée en partie ne se cherche au journal que pour son reste, et l'écran le dit ;
 * - qui n'a que la lecture dans la structure ouverte est refusé sans voir l'écriture, même s'il gère la structure postée.
 * En trésorerie et au livre des recettes, le rapprochement passe comme avant.
 *
 * Lancement : dev/test package=bank file=ReconciliationBankLine
 */
class ReconciliationBankLineTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';
	const EMAIL_OBSERVER = 'decor.f1.observateur@example.org';

	private const AMOUNT = 4217.40;

	private const DAY = '2026-11-10';
	private const TODAY = '2026-12-20 10:00:00';

	private const REFUSAL = 'Cashflow::writingAlert.bankLine';

	protected function getMethod(): \payment\Method {
		return $this->getMethodTransfer();
	}

	public function testEachRegimePanel(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);
				$this->setDueOn(\structure\Configuration::CASH);

				foreach([Reconciliation::SALE, Reconciliation::INVOICE, Reconciliation::INVOICING] as $source) {

					$isSale = ($source !== Reconciliation::INVOICING);
					$label = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie').', '.$source.' : ';

					$eDocument = $this->createDocument($source, $hasVat);
					$eCashflow = $this->createOperation($isSale);
					$hash = $this->createWritten($isSale);

					if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
						$this->checkPanel($label, $source, $eDocument, $eCashflow, $hash, isVatPending: ($isSale and $hasVat));
					} else {
						$this->assertReconciliated($this->reconcile($eCashflow, $source, $eDocument), $eCashflow, $label.'le rapprochement passe sans question');
					}

					// Par le modèle, comme le groupe : la ligne libre du cas ferait douter les suivants
					\journal\Operation::model()->whereHash($hash)->delete();

				}

			}

		});

	}

	/** Le panneau ouvert depuis l'opération : l'écriture à supprimer, la case, puis le rapprochement. */
	private function checkPanel(string $label, string $source, \Element $eDocument, Cashflow $eCashflow, string $hash, bool $isVatPending): void {

		$key = $this->getKey($hash);

		$thrown = $this->replay('bank/reconciliation', 'create', ['cashflow' => (string)$eCashflow['id']], 'GET');

		$this->assertTrue($thrown instanceof \ViewAction and $this->getPath($thrown) !== ':doCreateAlert', $label.'le panneau s\'ouvre sans rien demander, '.$this->describeThrown($thrown));

		$thrown = $this->reconcile($eCashflow, $source, $eDocument);

		$alert = $this->assertDoubt($thrown, [$key], $label.'sans la case');
		$this->assertEquals([TRUE, $isVatPending, FALSE], [$alert['isRemovable'] ?? NULL, $alert['isVatPending'] ?? NULL, $alert['isGroup'] ?? NULL], $label.'l\'écriture se supprime, et la TVA d\'une vente attend l\'encaissement');
		$this->assertWaiting($eCashflow, $label.'sans la case');

		$this->assertReconciliated($this->reconcile($eCashflow, $source, $eDocument, [$key]), $eCashflow, $label.'la case cochée');

	}

	/** Une écriture se supprime si elle ne contient que le règlement et se modifie encore ; toute autre se rattache. */
	public function testRemovable(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();

		$freeze = function(string $hash) {

			$number = 900000;

			// Sans le verrouillage du journal, qui numéroterait tout ce qui précède : seul compte ici l'état figé
			foreach(\journal\Operation::model()->select('id')->whereHash($hash)->getCollection() as $eOperation) {
				\journal\Operation::model()->update($eOperation, ['number' => ++$number]);
			}

		};

		// Par le modèle, comme la validation : la déclaration qui prend l'écriture la fige sans la numéroter
		$declare = fn(string $hash) => \journal\Operation::model()->whereHash($hash)->update(['vatDeclaration' => 990001]);

		foreach([
			'411 et banque' => [TRUE, [['411', self::AMOUNT]], NULL, TRUE],
			'401 et banque' => [FALSE, [['401', self::AMOUNT]], NULL, TRUE],
			'404 et banque' => [FALSE, [['404', self::AMOUNT]], NULL, TRUE],
			'108 et banque' => [TRUE, [['108', self::AMOUNT]], NULL, FALSE],
			'produit et banque' => [TRUE, [[self::ACCOUNT_SALE, self::AMOUNT]], NULL, FALSE],
			'deux clients et banque' => [TRUE, [['411', 4000.0], ['411', 217.40]], NULL, FALSE],
			// La supprimer emporterait la vente avec son encaissement
			'vente et encaissement dans la même écriture' => [TRUE, [['411', -self::AMOUNT], [self::ACCOUNT_SALE, self::AMOUNT], ['411', self::AMOUNT]], NULL, FALSE],
			'411 et banque, validés' => [TRUE, [['411', self::AMOUNT]], $freeze, FALSE],
			'411 et banque, déclarés en TVA' => [TRUE, [['411', self::AMOUNT]], $declare, FALSE],
		] as $name => [$isSale, $lines, $change, $isRemovable]) {

			$eCashflow = $this->createOperation($isSale);
			$hash = $this->createWritten($isSale, $lines);

			if($change !== NULL) {
				$change($hash);
			}

			$fw = new \FailWatch();
			$alerts = WritingAlertLib::checkReconciliation($this->getStructureFull(), new \Collection([$eCashflow['id'] => $eCashflow]), $isSale, []);

			$this->assertEquals([[$this->getKey($hash)], [$isRemovable]], [array_column($alerts, 'key'), array_column($alerts, 'isRemovable')], $name);

			$text = $this->getText($alerts);

			$this->assertEquals([$isRemovable, $isRemovable === FALSE, $isRemovable === FALSE], [
				str_contains($text, 'supprimez-la depuis sa fiche avant de rapprocher'),
				str_contains($text, 'rattachez-la au lieu de rapprocher'),
				str_contains($text, 'Rattacher l\'opération bancaire à l\'écriture du'),
			], $name.' : l\'écran ne propose que la correction qui tient, '.$text);

			\journal\Operation::model()->whereHash($hash)->delete();

		}

	}

	/** L'écran ne parle que de la TVA d'une vente ou de son avoir, due à l'encaissement : dans l'autre sens de l'argent aussi. */
	public function testVatPending(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([
			'une vente, due à l\'encaissement' => [\structure\Configuration::CASH, TRUE, TRUE, TRUE, TRUE],
			'une vente, due à la facturation' => [\structure\Configuration::DEBIT, TRUE, TRUE, TRUE, FALSE],
			'une vente, non assujettie' => [\structure\Configuration::CASH, FALSE, TRUE, TRUE, FALSE],
			'un avoir de client remboursé, due à l\'encaissement' => [\structure\Configuration::CASH, TRUE, FALSE, TRUE, TRUE],
			'un avoir de client remboursé, due à la facturation' => [\structure\Configuration::DEBIT, TRUE, FALSE, TRUE, FALSE],
			'un achat' => [\structure\Configuration::CASH, TRUE, FALSE, FALSE, FALSE],
			'un avoir de fournisseur remboursé, due à l\'encaissement' => [\structure\Configuration::CASH, TRUE, TRUE, FALSE, FALSE],
			'un avoir de fournisseur remboursé, due à la facturation' => [\structure\Configuration::DEBIT, TRUE, TRUE, FALSE, FALSE],
		] as $name => [$vatChargeability, $hasVat, $isIncoming, $isSale, $isVatPending]) {

			$this->setAccrual($hasVat);
			$this->setDueOn($vatChargeability);

			$eCashflow = $this->createOperation($isIncoming);

			// Une ligne de plus : l'écriture se rattache, et la phrase sur la TVA ne vaut que là
			$hash = $this->createWritten($isIncoming, [[$isSale ? '411' : '401', 4000.0], [$isSale ? '411' : '401', 217.40]]);

			$fw = new \FailWatch();
			$alerts = WritingAlertLib::checkReconciliation($this->getStructureFull(), new \Collection([$eCashflow['id'] => $eCashflow]), $isSale, []);

			$this->assertEquals([$isVatPending], array_column($alerts, 'isVatPending'), $name);
			$this->assertEquals($isVatPending, str_contains($this->getText($alerts), 'Si la TVA de la vente ou de l\'avoir est au compte 44588, elle y restera.'), $name.' : la phrase');

			\journal\Operation::model()->whereHash($hash)->delete();

		}

	}

	/** La page reconnaît la vente à la pièce postée, quel que soit le sens de l'argent et même par un règlement déjà saisi. */
	public function testVatPendingOfEachPiece(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();
		$this->setDueOn(\structure\Configuration::CASH);

		foreach([
			'un avoir de client remboursé' => [FALSE, '411', fn() => $this->createDocument(Reconciliation::INVOICE, TRUE, -self::AMOUNT), TRUE],
			'un avoir de fournisseur remboursé' => [TRUE, '401', fn() => $this->createDocument(Reconciliation::INVOICING, TRUE, type: 381), FALSE],
			'un achat déjà payé, par son règlement' => [FALSE, '401', fn() => $this->createPurchasePayment(), FALSE],
			'une recharge de cagnotte, par son règlement' => [TRUE, '411', fn() => $this->createWalletPayment(), FALSE],
		] as $name => [$isIncoming, $class, $create, $isVatPending]) {

			$eElement = $create();
			$eCashflow = $this->createOperation($isIncoming);

			// Une ligne de plus : l'écriture se rattache, et la phrase sur la TVA ne vaut que là
			$hash = $this->createWritten($isIncoming, [[$class, 4000.0], [$class, 217.40]]);
			$key = $this->getKey($hash);

			$reconcile = fn(array $chosen = []) => $this->replay('bank/reconciliation', 'doCreate', [
				'cashflow' => (string)$eCashflow['id'],
				'documents' => [Reconciliation::getCheckboxValue($eElement)],
				'paymentMethod' => (string)$this->getMethodTransfer()['id'],
				'amount' => (string)self::AMOUNT,
				'writingAlert' => $chosen,
			]);

			$alert = $this->assertDoubt($reconcile(), [$key], $name);

			$this->assertEquals([FALSE, $isVatPending], [$alert['isRemovable'] ?? NULL, $alert['isVatPending'] ?? NULL], $name.' : la TVA de la vente');
			$this->assertWaiting($eCashflow, $name);

			$this->assertReconciliated($reconcile([$key]), $eCashflow, $name.', la case cochée');

			\journal\Operation::model()->whereHash($hash)->delete();

		}

	}

	/** Une opération déjà rapprochée en partie : seul son reste se cherche au journal, et l'écran dit de vérifier l'autre règlement. */
	public function testPartial(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();

		$partial = 'Seul le montant restant de cette opération a été recherché au journal. Vérifiez aussi les règlements déjà rapprochés.';

		$eCashflow = $this->createOperation(TRUE, 1000.0);

		$this->reconcile($eCashflow, Reconciliation::SALE, $this->createDocument(Reconciliation::SALE, TRUE, 600.0), amount: 600.0);
		$this->assertEquals([1, Cashflow::PARTIAL], $this->getState($eCashflow), 'contrôle du décor : 600 € sur 1 000 sont rapprochés');

		$eCashflowOther = $this->createOperation(TRUE, 400.0);
		$key = $this->getKey($this->createWritten(TRUE, [['411', 400.0]]));

		$eSale = $this->createDocument(Reconciliation::SALE, TRUE, 400.0);

		$alert = $this->assertDoubt($this->reconcile($eCashflow, Reconciliation::SALE, $eSale, amount: 400.0), [$key], 'le reste de l\'opération');
		$this->assertEquals([1, Cashflow::PARTIAL], $this->getState($eCashflow), 'le reste de l\'opération : le premier règlement seul est rapproché');

		$text = ($alert === []) ? '' : $this->getText([$alert]);
		$this->assertTrue(str_contains($text, $partial), 'l\'opération a déjà un règlement rapproché, '.$text);

		// La même écriture, vue d'une opération que rien ne rapproche
		$text = $this->getText($this->check([$eCashflowOther]));
		$this->assertTrue(str_contains($text, 'est déjà au journal') and str_contains($text, 'Seul le montant restant') === FALSE, 'l\'opération n\'a aucun règlement rapproché, '.$text);

		// Les deux ensemble : la case nomme l'opération par sa date
		$text = $this->getText($this->check([$eCashflow, $eCashflowOther]));
		$this->assertTrue(str_contains($text, 'Seul le montant restant de l\'opération du 10/11/2026 a été recherché au journal. Vérifiez aussi les règlements déjà rapprochés.'), 'dans un groupe, '.$text);

		$thrown = $this->reconcile($eCashflow, Reconciliation::SALE, $eSale, [$key], amount: 400.0);
		$this->assertEquals([2, Cashflow::TOTAL], $this->getState($eCashflow), 'la case cochée, le reste se rapproche, '.$this->describeThrown($thrown));

	}

	/** Le panneau ouvert depuis le règlement, qui le répartit sur plusieurs opérations. */
	public function testPaymentPanel(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();

		$this->setClock(self::DAY.' 10:00:00');
		$eSale = $this->createSaleWithItems([[self::AMOUNT, 20.0]]);
		$ePayment = \payment\PaymentTransactionLib::getAll($eSale)->first();
		$this->setClock(self::TODAY);

		$eCashflow = $this->createOperation(TRUE, 4000.0);
		$eCashflowOther = $this->createOperation(TRUE, 217.40);
		$key = $this->getKey($this->createWritten(TRUE, [['411', 217.40]]));

		$split = fn(array $chosen = []) => $this->replay('bank/reconciliation', 'doCreateForPayment', [
			'payment' => (string)$ePayment['id'],
			'cashflow' => [(string)$eCashflow['id'], (string)$eCashflowOther['id']],
			'writingAlert' => $chosen,
		]);

		// L'opération supprimée dans une autre fenêtre se refuse avant le doute : aucune case ne la rendrait rapprochable
		Cashflow::model()->update($eCashflowOther, ['status' => Cashflow::DELETED]);

		$thrown = $split();
		$this->assertEquals(['Reconciliation::cashflow.reconcilable'], $this->getFails($thrown), 'répartition, une opération supprimée, '.$this->describeThrown($thrown));
		$this->assertWaiting($eCashflow, 'répartition, une opération supprimée');

		Cashflow::model()->update($eCashflowOther, ['status' => Cashflow::WAITING]);

		$alert = $this->assertDoubt($split(), [$key], 'répartition, sans la case', ':doCreateForPaymentAlert');
		$this->assertEquals([TRUE, $eCashflowOther['id']], [$alert['isGroup'] ?? NULL, $alert['eCashflow']['id'] ?? NULL], 'répartition : l\'écran nomme l\'opération qui a une écriture');
		$this->assertWaiting($eCashflow, 'répartition, sans la case');
		$this->assertWaiting($eCashflowOther, 'répartition, sans la case, seconde opération');

		$thrown = $split([$key]);

		$this->assertReconciliated($thrown, $eCashflow, 'répartition, la case cochée');
		$this->assertReconciliated($thrown, $eCashflowOther, 'répartition, la case cochée, seconde opération');

	}

	/**
	 * La page juge le droit sur la structure postée, et lit le doute dans la structure ouverte, qu'un cookie peut nommer
	 * autrement. La structure postée est sans comptabilité : les réglages d'une autre ne se lisent que dans sa base, et la
	 * page s'arrête avant le doute (`\account\ConfigurationLib::readByStructure()`).
	 */
	public function testOtherStructure(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eUser = \user\UserLib::getByEmail(self::EMAIL_OBSERVER);
		$eStructurePosted = \structure\StructureLib::getById(\structure\FixtureLib::F3);

		if($this->assertDecorPresent($eUser->notEmpty() and $eStructurePosted->notEmpty() and $eStructurePosted->hasAccounting() === FALSE, 'l\'observateur de F1, et F3 sans comptabilité') === FALSE) {
			return;
		}

		$this->setAccrual();

		$eSale = $this->createDocument(Reconciliation::SALE, TRUE);
		$eCashflow = $this->createOperation(TRUE);
		$key = $this->getKey($this->createWritten(TRUE));

		$replay = function(string $accounting) use($eUser, $eStructurePosted, $eSale, $eCashflow): \Throwable {

			$this->setMembers($eUser, [
				$this->eStructure['id'] => $accounting,
				$eStructurePosted['id'] => \structure\Role::FULL,
			]);

			try {

				return $this->replayPage('bank/reconciliation', 'doCreate', 'POST', $eUser,
					[
						'structure' => (string)$eStructurePosted['id'],
						'cashflow' => (string)$eCashflow['id'],
						'source' => Reconciliation::SALE,
						Reconciliation::SALE => (string)$eSale['id'],
						'paymentMethod' => (string)$this->getMethodTransfer()['id'],
						'amount' => (string)self::AMOUNT,
					],
					['financialYear' => (string)$this->getFinancialYear()['id']],
					cookies: ['structure' => (string)$this->eStructure['id']]
				);

			} finally {
				\structure\MemberLib::clearCache();
			}

		};

		// Le témoin : la même requête arrive au doute quand la personne gère aussi la structure ouverte
		$this->assertDoubt($replay(\structure\Role::FULL), [$key], 'gestion des deux structures');

		$thrown = $replay(\structure\Role::LIMITED);

		$this->assertTrue($thrown instanceof \NotAllowedAction, 'lecture sur la structure ouverte : refusé, sans l\'écriture, '.$this->describeThrown($thrown));
		$this->assertWaiting($eCashflow, 'lecture sur la structure ouverte');

	}

	/** Le lien du refus ouvre le panneau sur la pièce proposée : le client, la facture d'achat ou le règlement déjà saisi. */
	public function testSuggestionLink(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();

		foreach([
			'une facture de vente' => ['customer', fn() => $this->createDocument(Reconciliation::INVOICE, TRUE)],
			'une facture d\'achat' => ['invoicing', fn() => $this->createDocument(Reconciliation::INVOICING, TRUE)],
			'le règlement d\'une facture d\'achat' => ['payment', fn() => $this->createPurchasePayment()],
		] as $name => [$property, $create]) {

			$isSale = ($property === 'customer');
			$eElement = $create();

			[$id, $eDocument] = match($property) {
				'customer' => [$eElement['customer']['id'], $eElement],
				'invoicing' => [$eElement['id'], \invoicing\InvoicingLib::getById($eElement['id'])],
				'payment' => [$eElement['id'], \invoicing\InvoicingLib::getById($eElement['invoicing']['id'])],
			};

			$eCashflow = $this->createOperation($isSale, memo: 'VIREMENT '.$eDocument['number']);
			$eSuggestion = $this->suggest($eCashflow, $eDocument);

			$hash = $this->createWritten($isSale);

			$thrown = $this->replay('preaccounting/suggestion', 'doReconciliate', ['id' => (string)$eSuggestion['id']]);

			$this->assertEquals(['Suggestion::bankLine'], $this->getFails($thrown), $name.' : la proposition est refusée, '.$this->describeThrown($thrown));
			$this->assertWaiting($eCashflow, $name);

			$message = html_entity_decode(strip_tags(implode('', $this->getMessages($thrown))));
			$this->assertTrue(str_contains($message, 'est déjà au journal, et sa ligne de banque n\'est rattachée à aucune opération du même compte bancaire. Rapprochez l\'opération vous-même pour rattacher ou supprimer cette écriture, ou pour indiquer qu\'elle correspond à une autre opération.'), $name.' : le refus dit les trois issues, '.$message);

			[$request, $page, $input] = $this->getLink($thrown);

			$this->assertEquals(
				['bank/reconciliation', 'create', (string)$eCashflow['id'], [$property => (string)$id]],
				[$request, $page, $input['cashflow'] ?? NULL, array_intersect_key($input, ['payment' => TRUE, 'invoicing' => TRUE, 'customer' => TRUE])],
				$name.' : le lien mène au panneau de l\'opération, sur cette pièce'
			);

			$opened = $this->replay($request, $page, $input, 'GET');

			if($this->assertTrue($opened instanceof \ViewAction, $name.' : le panneau s\'ouvre par ce lien, '.$this->describeThrown($opened))) {

				$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($opened);
				$checkbox = Reconciliation::getCheckboxValue($eElement);

				// Le lien d'une facture de vente nomme le client, dont le panneau liste les pièces ; les deux autres cochent la leur
				if($isSale) {
					$listed = $data->cElement->makeArray(fn(\Element $eElementListed) => Reconciliation::getCheckboxValue($eElementListed));
					$this->assertTrue(in_array($checkbox, $listed, TRUE), $name.' : le panneau la liste, '.json_encode($listed));
				} else {
					$this->assertEquals([$checkbox], $data->checked, $name.' : la pièce arrive cochée');
				}

			}

			\journal\Operation::model()->whereHash($hash)->delete();

			$this->assertReconciliated($this->replay('preaccounting/suggestion', 'doReconciliate', ['id' => (string)$eSuggestion['id']]), $eCashflow, $name.', une fois l\'écriture supprimée');

		}

	}

	/** La proposition de rapprochement, seule puis dans une sélection : aucune des deux n'a de case à cocher. */
	public function testSuggestion(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();

		[$eCashflow, $eSuggestion] = $this->createProposed();
		[$eCashflowOther, $eSuggestionOther] = $this->createProposed(356.80);

		$hash = $this->createWritten(TRUE);

		$thrown = $this->replay('preaccounting/suggestion', 'doReconciliate', ['id' => (string)$eSuggestion['id']]);

		$this->assertEquals(['Suggestion::bankLine'], $this->getFails($thrown), 'la proposition seule est refusée, '.$this->describeThrown($thrown));
		$this->assertWaiting($eCashflow, 'la proposition seule');

		$ids = [(string)$eSuggestion['id'], (string)$eSuggestionOther['id']];
		$thrown = $this->replay('preaccounting/suggestion', 'doReconciliateCollection', ['ids' => $ids]);

		$this->assertEquals(['Suggestion::suggestions.bankLine'], $this->getFails($thrown), 'la sélection est refusée, '.$this->describeThrown($thrown));

		$message = html_entity_decode(strip_tags(implode('', $this->getMessages($thrown))));
		$this->assertTrue(str_contains($message, '10/11/2026') and str_contains($message, '356') === FALSE, 'le refus ne nomme que l\'opération à décocher, '.$message);
		$this->assertTrue(str_contains($message, 'Une écriture de ce montant est déjà au journal, et sa ligne de banque n\'est rattachée à aucune opération du même compte bancaire.'), 'ce que dit le refus d\'une opération, '.$message);

		$hashOther = $this->createWritten(TRUE, [['411', 356.80]]);
		$message = html_entity_decode(strip_tags(implode('', $this->getMessages($this->replay('preaccounting/suggestion', 'doReconciliateCollection', ['ids' => $ids])))));
		$this->assertTrue(str_contains($message, 'Pour chacune, une écriture de ce montant est déjà au journal, et sa ligne de banque n\'est rattachée à aucune opération du même compte bancaire.'), 'ce que dit le refus de deux opérations, '.$message);

		\journal\Operation::model()->whereHash($hashOther)->delete();

		$this->assertWaiting($eCashflow, 'la sélection');
		$this->assertWaiting($eCashflowOther, 'la sélection, l\'opération sans écriture');

		$this->assertReconciliated($this->replay('preaccounting/suggestion', 'doReconciliateCollection', ['ids' => [(string)$eSuggestionOther['id']]]), $eCashflowOther, 'la sélection sans elle');

		\journal\Operation::model()->whereHash($hash)->delete();

		$this->assertReconciliated($this->replay('preaccounting/suggestion', 'doReconciliate', ['id' => (string)$eSuggestion['id']]), $eCashflow, 'la proposition, une fois l\'écriture supprimée');

	}

	/** Le refus d'une sélection donne le montant de l'écriture, et ne dit pas plusieurs écritures quand il n'y en a qu'une. */
	public function testSelectionRefusal(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccrual();

		$money = fn(float $amount) => html_entity_decode(\util\TextUi::money($amount));
		$refuse = fn(array $suggestions) => html_entity_decode(strip_tags(implode('', $this->getMessages($this->replay('preaccounting/suggestion', 'doReconciliateCollection', [
			'ids' => array_map(fn(\preaccounting\Suggestion $eSuggestion) => (string)$eSuggestion['id'], $suggestions),
		])))));

		// 600 € sur 1 000 sont rapprochés : la page et l'écriture sont au montant qui reste, sans le signe de la sortie d'argent
		$eInvoicing = $this->createDocument(Reconciliation::INVOICING, TRUE, 400.0);
		$eCashflow = $this->createOperation(FALSE, 1000.0, 'VIREMENT '.$eInvoicing['number']);

		$this->reconcile($eCashflow, Reconciliation::INVOICING, $this->createDocument(Reconciliation::INVOICING, TRUE, 600.0), amount: 600.0);
		$this->assertEquals([1, Cashflow::PARTIAL], $this->getState($eCashflow), 'contrôle du décor : 600 € sur 1 000 sont rapprochés');

		$eSuggestion = $this->suggest($eCashflow, $eInvoicing);
		$this->createWritten(FALSE, [['401', 400.0]]);

		$this->assertEquals(
			'Décochez l\'opération bancaire du 10/11/2026 ('.$money(400.0).'). Une écriture de ce montant est déjà au journal, et sa ligne de banque n\'est rattachée à aucune opération du même compte bancaire.',
			$refuse([$eSuggestion]),
			'un achat, l\'opération rapprochée en partie'
		);

		[$eCashflowFirst, $eSuggestionFirst] = $this->createProposed(356.80);
		[$eCashflowSecond, $eSuggestionSecond] = $this->createProposed(356.80);
		$this->createWritten(TRUE, [['411', 356.80]]);

		$operation = 'du 10/11/2026 ('.$money(356.80).')';

		$this->assertEquals(
			'Décochez les opérations bancaires '.$operation.', '.$operation.'. Pour chacune, une écriture de ce montant est déjà au journal, et sa ligne de banque n\'est rattachée à aucune opération du même compte bancaire.',
			$refuse([$eSuggestionFirst, $eSuggestionSecond]),
			'deux opérations devant une seule ligne libre'
		);

		$this->assertWaiting($eCashflowFirst, 'la première des deux opérations');
		$this->assertWaiting($eCashflowSecond, 'la seconde des deux opérations');

	}

	private function setAccrual(bool $hasVat = TRUE): void {
		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::ACCRUAL);
	}

	private function setDueOn(string $vatChargeability): void {

		$this->setVatChargeability($vatChargeability);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	private function replay(string $request, string $name, array $input, string $method = 'POST'): \Throwable {

		return $this->replayPage($request, $name, $method, \user\UserLib::getByEmail(self::EMAIL_ADMIN),
			['structure' => (string)$this->eStructure['id']] + $input,
			['financialYear' => (string)$this->getFinancialYear()['id']]
		);

	}

	private function reconcile(Cashflow $eCashflow, string $source, \Element $eDocument, array $chosen = [], float $amount = self::AMOUNT): \Throwable {

		return $this->replay('bank/reconciliation', 'doCreate', [
			'cashflow' => (string)$eCashflow['id'],
			'source' => $source,
			$source => (string)$eDocument['id'],
			'paymentMethod' => (string)$this->getMethodTransfer()['id'],
			'amount' => (string)$amount,
			'writingAlert' => $chosen,
		]);

	}

	/** Les doutes de ces opérations pour une vente, relues comme la page les lit. */
	private function check(array $cashflows): array {

		$cCashflow = new \Collection();

		foreach($cashflows as $eCashflow) {
			$cCashflow[$eCashflow['id']] = CashflowLib::getById($eCashflow['id']);
		}

		$fw = new \FailWatch();

		return WritingAlertLib::checkReconciliation($this->getStructureFull(), $cCashflow, TRUE, []);

	}

	/** L'adresse du lien d'un refus : la page, son action et ce qu'elle reçoit. */
	private function getLink(\Throwable $thrown): array {

		preg_match('/<a href="([^"]*)"/', implode('', $this->getMessages($thrown)), $match);

		[$request, $page] = explode(':', ltrim((string)parse_url($match[1] ?? ':', PHP_URL_PATH), '/')) + [1 => ''];
		parse_str((string)parse_url($match[1] ?? '', PHP_URL_QUERY), $input);

		return [$request, $page, $input];

	}

	/** Une vente, sa facture ou une facture d'achat, à payer du montant des opérations. Négatif, le montant d'une facture en fait un avoir. */
	private function createDocument(string $source, bool $hasVat, float $amount = self::AMOUNT, int $type = 380): \Element {

		$rate = $hasVat ? 20.0 : 0.0;

		$this->setClock(self::DAY.' 10:00:00');

		if($source === Reconciliation::INVOICING) {
			$eDocument = $this->createInvoicingIn($amount, $rate, ['type' => $type, 'paymentAmount' => 0.0]);
		} else {

			$eDocument = $this->createSaleWithItems([[$amount, $rate]], ['hasVat' => $hasVat], withPayment: FALSE);

			if($source === Reconciliation::INVOICE) {
				$eDocument = \selling\InvoiceLib::getById($this->setInvoiceGenerated($this->createInvoice($eDocument))['id']);
			}

		}

		$this->setClock(self::TODAY);

		return $eDocument;

	}

	/** Une facture d'achat soldée par un règlement saisi à la main, qui attend son opération. */
	private function createPurchasePayment(): \payment\Payment {

		$eInvoicing = $this->createInvoicingIn(self::AMOUNT, 20.0, ['date' => self::DAY, 'paymentStatus' => \invoicing\Invoicing::PAID]);

		// Par le modèle : seul compte ici le règlement que la page relit, et non sa saisie
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::INVOICING,
			'invoicing' => $eInvoicing,
			'structure' => $this->eStructure,
			'amountIncludingVat' => self::AMOUNT,
			'method' => $this->getMethodTransfer(),
			'methodName' => $this->getMethodTransfer()['name'],
			'status' => \payment\Payment::PAID,
			'paidAt' => self::DAY,
		]);

		\payment\Payment::model()->insert($ePayment);

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/** Le règlement d'une cagnotte créditée depuis la fiche du client, qui attend son opération. */
	private function createWalletPayment(): \payment\Payment {

		$eCustomer = \selling\CustomerLib::getById($this->createDocument(Reconciliation::SALE, TRUE)['customer']['id']);

		if($eCustomer['wallet'] === NULL) {
			\payment\WalletLib::enable($eCustomer, 0.0);
		}

		$eWallet = new \payment\Wallet([
			'structure' => $this->eStructure,
			'customer' => \selling\CustomerLib::getById($eCustomer['id']),
			'source' => \payment\Wallet::IN_PAYMENT,
			'amount' => self::AMOUNT,
			'payment' => new \payment\Payment([
				'method' => $this->getMethodTransfer(),
				'paidAt' => self::DAY,
			]),
		]);

		\payment\WalletLib::create($eWallet);

		return \payment\PaymentLib::getById($eWallet['payment']['id']);

	}

	private function createOperation(bool $isSale, float $amount = self::AMOUNT, string $memo = 'Virement du doublon'): Cashflow {
		return $this->createCashflowOnBankAccount($isSale ? Cashflow::CREDIT : Cashflow::DEBIT, $isSale ? $amount : -$amount, $memo, self::DAY);
	}

	/**
	 * Une facture, son opération et la proposition que le calcul en fait.
	 *
	 * @return array{Cashflow, \preaccounting\Suggestion}
	 */
	private function createProposed(float $amount = self::AMOUNT): array {

		$eInvoice = $this->createDocument(Reconciliation::INVOICE, TRUE, $amount);
		$eCashflow = $this->createOperation(TRUE, $amount, 'VIREMENT '.$eInvoice['number']);

		return [$eCashflow, $this->suggest($eCashflow, $eInvoice)];

	}

	/** La proposition que le calcul fait de cette facture pour cette opération, avec le règlement saisi qu'elle a déjà. */
	private function suggest(Cashflow $eCashflow, \Element $eDocument): \preaccounting\Suggestion {

		\preaccounting\SuggestionLib::calculateForElement($this->getStructureFull(), $eDocument);

		$eSuggestion = \preaccounting\Suggestion::model()
			->select(\preaccounting\Suggestion::getSelection())
			->whereCashflow($eCashflow)
			->whereInvoice($eDocument, if: $eDocument instanceof \selling\Invoice)
			->whereInvoicing($eDocument, if: $eDocument instanceof \invoicing\Invoicing)
			->get();

		if($eSuggestion->empty()) {
			throw new \Exception('Le calcul ne propose pas la facture '.$eDocument['number'].' pour l\'opération du décor');
		}

		return $eSuggestion;

	}

	/**
	 * Le règlement saisi au journal deux jours avant l'opération, avec sa ligne de banque : son groupe.
	 *
	 * @param list<array{string, float}>|null $lines Compte et montant de chaque contrepartie, négatif du côté de la banque, le tiers de la pièce par défaut
	 */
	private function createWritten(bool $isSale, ?array $lines = NULL): string {

		$lines ??= [[$isSale ? '411' : '401', self::AMOUNT]];
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		[$side, $sideBank] = $isSale ?
			[\journal\Operation::CREDIT, \journal\Operation::DEBIT] :
			[\journal\Operation::DEBIT, \journal\Operation::CREDIT];

		$entries = array_map(fn(array $line) => [$line[0], abs($line[1]), ($line[1] > 0.0) ? $side : $sideBank], $lines);
		$entries[] = [\account\AccountSetting::BANK_ACCOUNT_CLASS, round(array_sum(array_column($lines, 1)), 2), $sideBank];

		foreach($entries as [$class, $amount, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $this->getFinancialYear(),
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BANK),
				'hash' => $hash,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'thirdParty' => new \thirdParty\ThirdParty(),
				'date' => date('Y-m-d', strtotime(self::DAY.' - 2 days')),
				'occurredAt' => date('Y-m-d', strtotime(self::DAY.' - 2 days')),
				'description' => 'Règlement saisi à la main',
				'amount' => $amount,
				'type' => $type,
			]);

			// Sans OperationLib : la saisie valide les comptes contre le plan, quand seul compte un groupe d'écritures équilibrées
			\journal\Operation::model()->insert($eOperation);

		}

		return $hash;

	}

	private function getKey(string $hash): string {

		return WritingAlertLib::getKey(WritingAlertLib::BANK_LINE, \journal\Operation::model()
			->select('id')
			->whereHash($hash)
			->whereAccountLabel('LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
			->get());

	}

	/** Le texte des doutes tel que l'écran le montre, sur une ligne. */
	private function getText(array $alerts): string {

		$h = new CashflowUi()->getAllocateAlert($alerts);

		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $h)))));

	}

	private function getPath(\Throwable $thrown): ?string {
		return ($thrown instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown) : NULL;
	}

	private function getFails(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [];
	}

	private function getMessages(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->format(), 1) : [];
	}

	/** La réponse du doute, et le premier qu'elle montre. */
	private function assertDoubt(\Throwable $thrown, array $keys, string $label, string $path = ':doCreateAlert'): array {

		if($this->assertEquals($path, $this->getPath($thrown), $label.' : la page répond par la case du doute, '.$this->describeThrown($thrown)) === FALSE) {
			return [];
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		$this->assertEquals([$keys, [self::REFUSAL]], [array_column($data->writingAlerts, 'key'), array_column($data->fw->get(), 1)], $label.' : la ligne de banque, sous un seul refus');

		return $data->writingAlerts[0] ?? [];

	}

	/** @return array{int, ?string} Les rapprochements de l'opération et son état */
	private function getState(Cashflow $eCashflow): array {

		return [
			Reconciliation::model()->whereCashflow($eCashflow)->count(),
			CashflowLib::getById($eCashflow['id'])['reconciliationStatus'],
		];

	}

	private function assertWaiting(Cashflow $eCashflow, string $label): void {
		$this->assertEquals([0, NULL], $this->getState($eCashflow), $label.' : rien n\'est rapproché');
	}

	private function assertReconciliated(\Throwable $thrown, Cashflow $eCashflow, string $label): void {
		$this->assertEquals([1, Cashflow::TOTAL], $this->getState($eCashflow), $label.', '.$this->describeThrown($thrown));
	}

}
?>
