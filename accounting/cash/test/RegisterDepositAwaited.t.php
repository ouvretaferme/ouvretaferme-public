<?php
namespace cash;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../commercialisation/selling/test/DecorLockFixture.php';

/**
 * Le reste d'une finale électronique reçu par un cahier relié à Stripe ou à SumUp, quand l'acompte de cette finale a été
 * rejeté sans son contenu et n'est pas payé. La transaction est rapprochée sans ligne jusqu'au règlement de l'acompte : le
 * compte a cet argent, et le cahier ne le donne ni en écart ni à saisir à la main, la recette y serait deux fois une fois
 * l'acompte réglé. Aucune validation ne passe sa date d'ici là. L'acompte réglé, une validation et une saisie à la main
 * écrivent d'abord la ligne, sans attendre l'import suivant.
 *
 * Lancement : dev/test package=cash file=RegisterDepositAwaited
 */
class RegisterDepositAwaitedTest extends \preaccounting\PaperDepositFixtureTest {

	use \structure\PageReplayFixture;
	use \structure\StructureConnectionFixture;
	use \selling\DecorLockFixture;

	/** Une structure qui n'existe pas en dev, pour la base du cas qui écrit pour de bon. */
	private const STRUCTURE_OWN = 99999107;

	const RECEIVED = 19.56;
	const RECEIVED_AT = '2026-06-10';

	/** Le mode, la colonne qui relie le cahier et les frais retenus sur la transaction : SumUp les retient sur le versement. */
	private const PARTNERS = [
		Import::STRIPE => [\payment\MethodLib::ONLINE_CARD, 'stripe', 0.49],
		Import::SUMUP => [\payment\MethodLib::SUMUP_CARD, 'sumup', NULL],
	];

	/** Le reste de 19,56 entre par taux, 14,04 à 5,5 % et 5,52 à 20 %. */
	private const RECEIPT = [[Cash::CREDIT, 14.04], [Cash::CREDIT, 5.52]];

	public function testTheRegisterWaitsForTheDeposit(): void {

		foreach(self::PARTNERS as $partner => [, , $fee]) {

			[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited($partner);

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('cash/transaction:doReconciliateManually', ['id' => $eTransaction['id'], 'payment' => $ePayment['id']], eUser: \user\ConnectionLib::getOnline()), $partner.' : le rapprochement à la main dit son succès');
			$this->assertEquals([Transaction::RECONCILED, []], [TransactionLib::getById($eTransaction['id'])['status'], $this->getLines($eRegister)], $partner.' : la transaction est rapprochée sans ligne');

			$this->assertConform($eRegister, $partner, $partner.', l\'acompte impayé');
			$this->assertEquals('is fed by a partner and requires a transaction', $this->enter($eRegister, self::RECEIVED), $partner.' : la recette ne se saisit pas à la main');
			$this->assertEquals([], $this->getLines($eRegister), $partner.' : et rien n\'est écrit');
			$this->assertEquals([NULL, 'Register::closeDepositUnpaid', 'Register::closeDepositUnpaid'], $this->getCloseRefusals($eRegister, ['2026-06-09', self::RECEIVED_AT, '2026-06-30']), $partner.' : la validation passe la veille de la transaction, et pas à sa date');

			$ePaymentDeposit = $this->payDeposit($eRegister, $eInvoicingDeposit);

			$this->assertEquals([0, round($this->getAccountBalance($partner) - 1000.0, 2)], [
				TransactionLib::getDepositAwaited($eRegister)->count(),
				RegisterLib::getPartnerGap($eRegister, ImportLib::getLastAttempt($eRegister, $partner))['gap'],
			], $partner.' : l\'acompte réglé, la transaction n\'attend plus, et sa ligne manque jusqu\'à l\'import');

			$this->assertEquals([1, 0], [TransactionLib::importReconciledInCash($eRegister), TransactionLib::importReconciledInCash($eRegister)], $partner.' : l\'acompte réglé, l\'import écrit la finale une fois');

			$this->assertEquals($this->getReceipt($partner), $this->getLines($eRegister), $partner.' : la recette une seule fois, et les frais');
			$this->assertConform($eRegister, $partner, $partner.', l\'acompte réglé');
			$this->assertEquals([NULL], $this->getCloseRefusals($eRegister, ['2026-06-30']), $partner.' : la validation passe');

			\payment\PaymentLib::unpay($ePaymentDeposit);
			\payment\PaymentTransactionLib::recalculate(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']));

			$this->assertConform($eRegister, $partner, $partner.', le règlement de l\'acompte annulé, sa finale déjà au cahier');
			$this->assertEquals([NULL], $this->getCloseRefusals($eRegister, ['2026-06-30']), $partner.' : la ligne écrite ne retient plus rien');

		}

	}

	/**
	 * L'acompte réglé, la validation écrit d'abord la ligne sans rien valider : la personne n'a pas vu cette opération, et une
	 * ligne validée ne se modifie plus. Le second envoi valide.
	 */
	public function testAValidationWritesTheLineFirst(): void {

		foreach(array_keys(self::PARTNERS) as $partner) {

			[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited($partner);
			TransactionLib::reconciliate($eTransaction, $ePayment);
			$closedAt = RegisterLib::getById($eRegister['id'])['closedAt'];

			$this->assertEquals('Register::closeDepositUnpaid', $this->close($eRegister), $partner.' : l\'acompte impayé, l\'envoi est refusé');
			$this->assertEquals([], $this->getLines($eRegister), $partner.' : et n\'écrit rien');

			$this->payDeposit($eRegister, $eInvoicingDeposit);

			$this->assertEquals('Register::closeImported', $this->close($eRegister), $partner.' : l\'acompte réglé, le premier envoi dit l\'import');
			$this->assertEquals([$this->getReceipt($partner), [Cash::DRAFT], $closedAt], [$this->getLines($eRegister), $this->getStatuses($eRegister), RegisterLib::getById($eRegister['id'])['closedAt']], $partner.' : la ligne est écrite, et rien n\'est validé');
			$this->assertConform($eRegister, $partner, $partner.', la ligne écrite par la validation');

			$this->assertEquals('Register::updatedClosed', $this->close($eRegister), $partner.' : le second envoi valide');
			$this->assertEquals([$this->getReceipt($partner), [Cash::VALID], '2026-06-30'], [$this->getLines($eRegister), $this->getStatuses($eRegister), RegisterLib::getById($eRegister['id'])['closedAt']], $partner.' : juin est validé, la recette une seule fois');

		}

		$this->assertEquals([
			'Une opération vient d\'être importée dans ce cahier. Vérifiez-la avant de valider.',
			'2 opérations viennent d\'être importées dans ce cahier. Vérifiez-les avant de valider.',
		], array_map(fn($imported) => AlertUi::getSuccess('Register::closeImported', [$imported]), [1, 2]), 'le message dit quoi vérifier');

	}

	/**
	 * L'acompte réglé, une saisie à la main que la page ne propose plus est refusée, et la ligne est écrite à sa place.
	 * L'écart avait une part sans explication : elle seule se saisit ensuite, quel que soit le montant de l'envoi refusé.
	 */
	public function testAnEntryGivesWayToTheLine(): void {

		foreach([0.0, 5.0] as $unexplained) {

			[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::STRIPE);
			TransactionLib::reconciliate($eTransaction, $ePayment);
			$this->createPartnerImport($eRegister, Import::STRIPE, $this->getAccountBalance(Import::STRIPE) + $unexplained);
			$this->payDeposit($eRegister, $eInvoicingDeposit);

			$label = 'écart sans explication de '.$unexplained;
			$gap = round(19.07 + $unexplained, 2);

			$this->assertEquals($gap, $this->getRegularized($eRegister), $label.' : le serveur lit tout l\'écart');
			$this->assertEquals('Cash::regularizationStale', $this->enter($eRegister, $gap), $label.' : l\'envoi est refusé');
			$this->assertEquals($this->getReceipt(Import::STRIPE), $this->getLines($eRegister), $label.' : la recette est écrite, une seule fois');
			$this->assertEquals(($unexplained === 0.0) ? NULL : $unexplained, $this->getRegularized($eRegister), $label.' : il ne reste que la part sans explication');

			if($unexplained === 0.0) {
				$this->assertEquals('is fed by a partner and requires a transaction', $this->enter($eRegister, $gap), $label.' : plus rien ne se saisit');
				continue;
			}

			$this->assertEquals(NULL, $this->enter($eRegister, $unexplained), $label.' : le reste est accepté');
			$this->assertEquals([...$this->getReceipt(Import::STRIPE), [Cash::CREDIT, $unexplained]], $this->getLines($eRegister), $label.' : la recette n\'est pas comptée deux fois');
			$this->assertEquals([NULL, 'Register::updatedClosed'], [$this->getRegularized($eRegister), $this->close($eRegister)], $label.' : l\'écart est nul, et juin est validé');

		}

		$this->assertEquals('Une opération vient d\'être importée dans ce cahier. Rechargez la page pour voir ce qui reste à enregistrer.', AlertUi::getError('Cash::regularizationStale'), 'le refus dit pourquoi');

	}

	/**
	 * Une ligne que l'import n'écrit pas, l'acompte réglé, revient en écart : la validation la refuse pour lui, et la saisie à
	 * la main reste ouverte. Une facture ramenée à zéro par la plateforme en est le cas : l'import la laisse sans rien dire.
	 */
	public function testALineTheImportLeavesIsAGap(): void {

		[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::STRIPE);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		// Sans build() : ce que la synchronisation écrit
		\invoicing\Invoicing::model()->update(\invoicing\InvoicingLib::getById($ePayment['invoicing']['id']), ['priceIncludingVat' => 0.0]);

		$this->assertEquals('Register::closeDepositUnpaid', $this->close($eRegister), 'l\'acompte impayé, la transaction attend');

		$this->payDeposit($eRegister, $eInvoicingDeposit);

		$this->assertEquals([0, 19.07, 'Register::closeStripeGap'], [TransactionLib::importReconciledInCash($eRegister), $this->getRegularized($eRegister), $this->close($eRegister)], 'l\'import n\'écrit rien, l\'écart le dit');
		$this->assertEquals([NULL, [[Cash::CREDIT, 19.07]]], [$this->enter($eRegister, 19.07), $this->getLines($eRegister)], 'la saisie à la main est acceptée');
		$this->assertEquals('Register::updatedClosed', $this->close($eRegister), 'et juin est validé');

	}

	/**
	 * Une ligne qui échoue compte de même pour zéro : ici celle d'un litige dont le règlement a disparu. La saisie est
	 * enregistrée, l'échec de la ligne n'étant pas le sien.
	 *
	 * Hors de la transaction du test, sous laquelle `TransactionLib::runIsolated()` rendrait l'erreur au lieu de la signaler.
	 * Ce que le cas écrit y reste, d'où une base à lui : dans celle de la structure, la clôture qu'un autre test joue au même
	 * moment serait refusée par ce cahier ouvert.
	 */
	public function testALineThatFailsDoesNotRefuseTheEntry(): void {

		$this->outsideTestTransaction(fn() => $this->inOwnBase(function() {

			$this->setClock('2026-07-01 12:00:00');
			$this->setAdminOnline();

			$warnings = [];

			set_error_handler(function(int $errno, string $message) use(&$warnings) {
				$warnings[] = $message;
				return TRUE;
			});

			try {

				$eRegister = $this->createRegister('2026-05-01', 1000.0, \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::ONLINE_CARD));

				// Sans build() : relier un cahier demande la connexion du prestataire, qu'aucun test n'appelle
				Register::model()->update($eRegister, ['stripe' => 1]);
				$this->createPartnerImport($eRegister, Import::STRIPE, 1000.0 + self::RECEIVED);

				// Sans build() : l'état que laisse un règlement effacé après le rapprochement du litige
				$eTransaction = $this->createPartnerTransaction($eRegister, Import::STRIPE, self::RECEIVED, self::RECEIVED_AT.' 12:00:00');
				Transaction::model()->update($eTransaction, ['status' => Transaction::RECONCILED, 'source' => Transaction::DISPUTE]);

				$this->assertEquals(self::RECEIVED, $this->getRegularized($eRegister), 'l\'écart est celui de la ligne absente');

				// La page ouvre le sien avant l'enregistrement et le relit après : un fail y refuserait une saisie déjà écrite
				$fw = new \FailWatch();

				$this->assertEquals([NULL, []], [$this->enter($eRegister, self::RECEIVED), $fw->get()], 'la saisie passe, et rien ne la refuse après coup');
				$this->assertEquals([[Cash::CREDIT, self::RECEIVED]], $this->getLines($eRegister), 'elle est au cahier, une seule fois');
				$this->assertEquals(1, count(array_filter($warnings, fn($warning) => str_contains($warning, 'importReconciledInCash failed'))), 'l\'échec de la ligne est signalé à l\'équipe, lu : '.json_encode($warnings));

				\Fail::log('cash\Cash::date.past');
				$this->assertTrue($fw->ko(), 'un refus qui suit la saisie est de nouveau lu');

			} finally {
				restore_error_handler();
			}

		}));

	}

	/** Une transaction dont la finale n'entre plus en comptabilité, ou dont l'acompte n'est plus la cause, n'attend pas. */
	public function testATransactionThatNoDepositHoldsIsAGap(): void {

		[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::STRIPE);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		$eInvoicingFinal = \invoicing\InvoicingLib::getById($ePayment['invoicing']['id']);

		$this->assertEquals(NULL, $this->getRegularized($eRegister), 'la finale vivante d\'un acompte rejeté : rien n\'est à saisir');

		// Sans build() : ce que la synchronisation écrit d'une facture annulée, et d'un acompte rejeté qu'elle finit par rendre
		\invoicing\Invoicing::model()->update($eInvoicingFinal, ['pdpStatus' => \invoicing\InvoicingSetting::STATUS_CANCELED]);
		$this->assertOpen($eRegister, 'la finale annulée');
		\invoicing\Invoicing::model()->update($eInvoicingFinal, ['pdpStatus' => $eInvoicingFinal['pdpStatus']]);

		\invoicing\Invoicing::model()->update($eInvoicingDeposit, ['date' => '2026-05-10']);
		$this->assertOpen($eRegister, 'l\'acompte rendu avec son contenu');
		\invoicing\Invoicing::model()->update($eInvoicingDeposit, ['date' => NULL]);

		$this->assertEquals(NULL, $this->getRegularized($eRegister), 'la finale rendue à son premier état attend de nouveau');

		// Sans build() : ce que l'écran du cahier écrit d'une suggestion ignorée (`SuggestionLib::ignore()`)
		\payment\Payment::model()->update($ePayment, ['cashStatus' => \payment\Payment::IGNORED]);
		$this->assertOpen($eRegister, 'le règlement de la finale ignoré au cahier');
		\payment\Payment::model()->update($ePayment, ['cashStatus' => \payment\Payment::WAITING]);

		\payment\PaymentLib::unpay($ePayment);
		$this->assertOpen($eRegister, 'le règlement de la finale annulé');

	}

	/** L'écart est là pour la somme reçue, la saisie à la main la propose, et la validation est refusée pour lui. */
	private function assertOpen(Register $eRegister, string $label): void {
		$this->assertEquals([19.07, ['Register::closeStripeGap']], [$this->getRegularized($eRegister), $this->getCloseRefusals($eRegister, ['2026-06-30'])], $label.' : la saisie à la main reste ouverte');
	}

	/**
	 * L'avoir de toute la vente n'annule pas l'acompte, que la personne doit encore : la transaction attend toujours. Un
	 * acompte qui ne sera jamais payé retient donc la validation du cahier.
	 */
	public function testACreditNoteDoesNotReleaseTheTransaction(): void {

		[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::STRIPE);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		$eInvoice = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereInvoicing($ePayment['invoicing'])
			->get();

		$this->assertEquals(-49.56, round($this->creditSale(\selling\SaleLib::getById(first($eInvoice['sales'])))['priceIncludingVat'], 2), 'l\'avoir reprend toute la vente');
		$this->assertConform($eRegister, Import::STRIPE, 'la vente reprise par un avoir');
		$this->assertEquals('Register::closeDepositUnpaid', $this->close($eRegister), 'la validation attend encore l\'acompte');

	}

	/** L'avoir de toute la vente, comme son panneau le poste, facturé. */
	private function creditSale(\selling\Sale $eSale): \selling\Invoice {

		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);

		$input = ['deliveredAt' => $eSale['deliveredAt'], 'preparationStatus' => \selling\Sale::DELIVERED];

		foreach($eSale['cItem'] as $eItem) {
			foreach([
				'product' => '',
				'nature' => $eItem['nature'],
				'organic' => \product\Product::NO,
				'qualities' => [],
				'name' => $eItem['name'],
				'packaging' => '',
				'locked' => \selling\Item::PRICE,
				'unit' => '',
				'unitPrice' => $eItem['unitPrice'],
				'unitPriceDiscount' => '',
				'number' => 1.0,
				'price' => '',
				'vatRate' => $eItem['vatRate'],
			] as $property => $value) {
				$input[$property][$eItem['id']] = $value;
			}
		}

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		return $this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSaleCredit['id'])));

	}

	/**
	 * Un cahier délié n'attend pas l'acompte, et l'envoi ne cherche rien à importer, l'acompte réglé non plus. Le cahier SumUp
	 * redevient un cahier tenu à la main : il propose le règlement à l'import, et « Ignorer » le laisse de côté.
	 */
	public function testAnUnlinkedRegisterDoesNotWait(): void {

		foreach(array_keys(self::PARTNERS) as $partner) {
			foreach(['l\'acompte impayé' => FALSE, 'l\'acompte réglé' => TRUE] as $deposit => $isPaid) {

				$label = $partner.', '.$deposit;

				[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited($partner);
				TransactionLib::reconciliate($eTransaction, $ePayment);

				$this->assertEquals('Register::closeDepositUnpaid', $this->close($eRegister), $label.' : relié, le cahier attend l\'acompte');

				RegisterLib::unlink(RegisterLib::getById($eRegister['id']), $partner);

				if($isPaid) {
					$this->payDeposit($eRegister, $eInvoicingDeposit);
				}

				if($partner === Import::SUMUP) {
					$this->assertEquals('Register::closeImportPending', $this->close($eRegister), $label.' : délié, le règlement est à importer');
					SuggestionLib::ignore(Cash::INVOICING, $ePayment['id']);
				}

				$this->assertEquals(['Register::updatedClosed', '2026-06-30', []], [$this->close($eRegister), RegisterLib::getById($eRegister['id'])['closedAt'], $this->getLines($eRegister)], $label.' : délié, juin est validé');

			}
		}

	}

	/**
	 * Un cahier SumUp validé sans la ligne, du temps où rien ne la retenait : la somme reste en écart, le mois suivant n'attend
	 * pas, et la ligne entre au premier jour ouvert une fois l'acompte réglé.
	 */
	public function testAPeriodValidatedWithoutTheLine(): void {

		[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::SUMUP);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		// Sans RegisterLib::close(), dont les appelants refusent désormais cette validation
		Register::model()->update($eRegister, ['closedAt' => '2026-06-30']);
		$eRegister = RegisterLib::getById($eRegister['id']);

		$this->setClock('2026-08-02 12:00:00');
		$eImport = $this->createPartnerImport($eRegister, Import::SUMUP, $this->getAccountBalance(Import::SUMUP), '2026-08-02');

		$this->assertEquals([self::RECEIVED, [NULL]], [RegisterLib::getPartnerGap($eRegister, $eImport)['gap'], $this->getCloseRefusals($eRegister, ['2026-07-31'])], 'la somme de juin est en écart, et juillet n\'attend pas');

		$this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);

		$this->assertEquals('Register::closeImported', $this->close($eRegister, '2026-07-31'), 'l\'acompte réglé, la validation de juillet écrit la ligne');
		$this->assertEquals([self::RECEIPT, ['2026-07-01']], [$this->getLines($eRegister), $this->getDates($eRegister)], 'au premier jour ouvert');
		$this->assertConform($eRegister, Import::SUMUP, 'la ligne entrée');
		$this->assertEquals('Register::updatedClosed', $this->close($eRegister, '2026-07-31'), 'et juillet est validé');

	}

	/** L'argent que rien n'explique reste en écart, pour son seul montant, à côté de la transaction qui attend. */
	public function testAnotherGapStaysOpen(): void {

		[$eRegister, $eTransaction, $ePayment] = $this->createAwaited(Import::STRIPE);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		$eImport = $this->createPartnerImport($eRegister, Import::STRIPE, $this->getAccountBalance(Import::STRIPE) + 5.0);

		$this->assertEquals([5.0, TRUE], [RegisterLib::getPartnerGap($eRegister, $eImport)['gap'], RegisterLib::hasStripeGap($eRegister)], 'l\'écart ne compte que la somme sans explication');
		$this->assertEquals([5.0, Cash::CREDIT], [$this->getRegularized($eRegister), RegisterLib::loadRegularization($eRegister)['type'] ?? NULL], 'la saisie à la main la propose, et elle seule');

	}

	/** Le mois de la transaction n'a aucune opération : la page le propose à la validation, et y dit l'acompte à régler. */
	public function testThePageSaysTheDepositToPay(): void {

		foreach(array_keys(self::PARTNERS) as $partner) {

			[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited($partner);
			TransactionLib::reconciliate($eTransaction, $ePayment);

			$text = 'Enregistrez <a href="'.\invoicing\InvoicingUi::url($eInvoicingDeposit).'">le règlement complet de l\'acompte du 10/05/2026</a> avant de valider.';

			[$closing, $action] = $this->getMonth($eRegister);

			$this->assertEquals(['2026-06-30', $text, FALSE], [$closing['closeDate'] ?? NULL, $closing['blocked'] ?? NULL, $closing['waiting'] ?? NULL], $partner.' : le panneau de validation');
			$this->assertEquals([TRUE, FALSE], [str_contains($action, $text), str_contains($action, 'panel=validate')], $partner.' : le titre du mois le dit à la place de « Valider »');

			$ePaymentDeposit = $this->payDeposit($eRegister, $eInvoicingDeposit);

			[$closing, $action] = $this->getMonth($eRegister);

			$this->assertEquals([FALSE, FALSE], [str_contains($closing['blocked'] ?? '', 'acompte'), str_contains($action, 'acompte')], $partner.' : l\'acompte réglé, la page ne le demande plus');

			\payment\PaymentLib::unpay($ePaymentDeposit);
			\payment\PaymentTransactionLib::recalculate(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']));

			// Une transaction que la file attend encore dans le même mois se traite d'abord
			$this->createPartnerTransaction($eRegister, $partner, 12.30, '2026-06-12 10:00:00');

			[$closing, $action] = $this->getMonth($eRegister);

			$this->assertEquals([TRUE, TRUE, FALSE], [$closing['waiting'] ?? NULL, str_contains($closing['blocked'] ?? '', 'une validation au 30 juin'), str_contains($closing['blocked'] ?? '', 'acompte')], $partner.' : avec une transaction à traiter, le panneau la dit seule');
			$this->assertEquals([TRUE, TRUE, FALSE], [str_contains($action, 'panel=todo'), str_contains($action, 'avant de valider juin'), str_contains($action, 'acompte')], $partner.' : le titre du mois aussi, avec son geste');
			$this->assertEquals(['Register::closeDepositUnpaid', 'Register::closeTransactionWaiting'], $this->getCloseRefusals($eRegister, [self::RECEIVED_AT, '2026-06-30']), $partner.' : le refus au clic suit le même ordre');

		}

	}

	/**
	 * Un cahier relié dont aucune transaction n'attend d'acompte : juin est validé. La page le propose quand le mois a une
	 * opération, et ne propose pas de valider un mois vide.
	 */
	public function testARegisterWithoutDepositIsValidated(): void {

		foreach(array_keys(self::PARTNERS) as $partner) {

			[$eRegister, $eTransaction] = $this->createAwaited($partner);
			$isStripe = ($partner === Import::STRIPE);

			// Sans build() : le prestataire n'a rien reçu de cette finale
			Transaction::model()->delete($eTransaction);
			$this->createPartnerImport($eRegister, $partner, $isStripe ? 1005.0 : 1000.0);

			if($isStripe) {
				$this->assertEquals([NULL, [[Cash::CREDIT, 5.0]]], [$this->enter($eRegister, 5.0), $this->getLines($eRegister)], $partner.' : une opération de juin');
			}

			if($isStripe) {

				$this->createPartnerImport($eRegister, $partner, 1010.0);
				[$closing, $action] = $this->getMonth($eRegister);

				$this->assertTrue(($closing['blocked'] ?? NULL) !== NULL, $partner.' : un écart avec le compte retient la validation');
				$this->assertFalse(str_contains($action, $closing['blocked'] ?? ''), $partner.' : le titre du mois ne le dit que pour un acompte');

				$this->createPartnerImport($eRegister, $partner, 1005.0);

			}

			$this->assertTrue(TransactionLib::getDepositAwaitedUntil(TransactionLib::getDepositAwaited($eRegister), '2026-06-30')->empty(), $partner.' : aucun acompte attendu');

			[$closing, $action] = $this->getMonth($eRegister);

			$this->assertEquals(NULL, $closing['blocked'] ?? NULL, $partner.' : rien ne retient la validation');
			$this->assertEquals($isStripe, str_contains($action, 'panel=validate'), $partner.' : le titre du mois propose « Valider » s\'il y a une opération');
			$this->assertFalse(str_contains($action, 'acompte'), $partner.' : et ne parle pas d\'acompte');

			$this->assertEquals([NULL], $this->getCloseRefusals($eRegister, ['2026-06-30']), $partner.' : la validation n\'est pas refusée');
			$this->assertEquals(['Register::updatedClosed', '2026-06-30'], [$this->close($eRegister), RegisterLib::getById($eRegister['id'])['closedAt']], $partner.' : juin est validé');

		}

	}

	/**
	 * @return array{?array, string, ?float, ?float} La validation que la page de juin propose, le geste du titre du mois, l'écart
	 *   avec le compte et le montant à saisir à la main
	 */
	private function getMonth(Register $eRegister): array {

		$data = new \stdClass();
		$this->executePageAction('@/cahier-de-caisse', ['register' => $eRegister['id'], 'month' => '2026-06'], 'GET', $data, \user\ConnectionLib::getOnline());

		$closing = CashUi::getClosingState($data->eRegisterCurrent, $data->ccCash, $data->monthData, $data->search);

		return [
			$closing,
			new CashUi()->getMonthAction($data->eRegisterCurrent, $closing, '2026-06'),
			($data->eRegisterCurrent['stripeGap'] ?? $data->eRegisterCurrent['sumupGap'])['gap'] ?? NULL,
			$data->eRegisterCurrent['stripeRegularization']['amount'] ?? NULL,
		];

	}

	/**
	 * L'acompte vient d'être réglé, et l'import suivant n'est pas passé : la page ne fait pas saisir une opération que cet
	 * import va écrire. Le règlement supprimé, l'acompte est de nouveau réclamé. « Valider » écrit la ligne : la page le propose
	 * chez Stripe, où juin a déjà une opération, et non chez SumUp, où cette ligne sera sa première.
	 */
	public function testThePageWaitsForTheNextImport(): void {

		foreach(array_keys(self::PARTNERS) as $partner) {

			[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited($partner);
			TransactionLib::reconciliate($eTransaction, $ePayment);

			$lines = [];

			if($partner === Import::STRIPE) {
				$this->createPartnerImport($eRegister, $partner, round($this->getAccountBalance($partner) + 5.0, 2));
				$lines = [[Cash::CREDIT, 5.0]];
				$this->assertEquals([NULL, $lines], [$this->enter($eRegister, 5.0), $this->getLines($eRegister)], $partner.' : une autre opération de juin');
			}

			$this->assertPage($eRegister, 0.0, NULL, '10/05/2026', $partner.', l\'acompte impayé');

			$ePaymentDeposit = $this->payDeposit($eRegister, $eInvoicingDeposit);
			$this->assertPage($eRegister, 0.0, NULL, NULL, $partner.', l\'acompte réglé');

			\payment\PaymentLib::delete($ePaymentDeposit);
			$this->assertPage($eRegister, 0.0, NULL, '10/05/2026', $partner.', le règlement de l\'acompte supprimé');

			$this->payDeposit($eRegister, $eInvoicingDeposit);
			$this->assertPage($eRegister, 0.0, NULL, NULL, $partner.', l\'acompte réglé de nouveau');

			$this->assertEquals(['Register::closeImported', array_merge($lines, $this->getReceipt($partner))], [$this->close($eRegister), $this->getLines($eRegister)], $partner.' : la validation écrit la ligne');
			$this->assertPage($eRegister, 0.0, NULL, NULL, $partner.', la ligne écrite');
			$this->assertEquals('Register::updatedClosed', $this->close($eRegister), $partner.' : et le suivant valide juin');

		}

	}

	/** L'import passé après le règlement de l'acompte sans écrire la ligne : elle manque pour de bon, et la page le dit. */
	public function testTheGapComesBackOnceTheImportHasPassed(): void {

		foreach(self::PARTNERS as $partner => [, , $fee]) {

			[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited($partner);
			TransactionLib::reconciliate($eTransaction, $ePayment);

			// Sans build() : ce que la synchronisation écrit d'une facture ramenée à zéro, que l'import laisse sans rien dire
			\invoicing\Invoicing::model()->update(\invoicing\InvoicingLib::getById($ePayment['invoicing']['id']), ['priceIncludingVat' => 0.0]);

			$this->payDeposit($eRegister, $eInvoicingDeposit);
			$this->assertPage($eRegister, 0.0, NULL, NULL, $partner.', avant l\'import');

			$this->setClock('2026-07-02 06:00:00');
			$this->createPartnerImport($eRegister, $partner, $this->getAccountBalance($partner));
			$this->assertEquals(0, TransactionLib::importReconciledInCash($eRegister), $partner.' : l\'import n\'écrit pas la ligne');

			$gap = round(self::RECEIVED - ($fee ?? 0.0), 2);

			// La saisie à la main d'un écart n'est ouverte que dans un cahier Stripe, un cahier SumUp étant validé avec le sien
			$this->assertPage($eRegister, $gap, ($partner === Import::STRIPE) ? $gap : NULL, NULL, $partner.', après l\'import');

			if($partner === Import::STRIPE) {
				$this->assertEquals([NULL, [[Cash::CREDIT, $gap]]], [$this->enter($eRegister, $gap), $this->getLines($eRegister)], $partner.' : la saisie est acceptée');
				$this->assertPage($eRegister, 0.0, NULL, NULL, $partner.', la somme saisie');
			}

			$this->assertEquals('Register::updatedClosed', $this->close($eRegister), $partner.' : juin est validé');

		}

	}

	/** Deux finales attendent leur acompte : le premier réglé, la page réclame l'autre, et la seconde n'ajoute aucune requête. */
	public function testThePageStillAsksForTheOtherDeposit(): void {

		[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::STRIPE);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		$getQueries = fn() => $this->countQueries(fn() => TransactionLib::getDepositAwaited($eRegister, ImportLib::getLastAttempt($eRegister, Import::STRIPE)));
		$queries = $getQueries();

		$this->setClock('2026-06-10 10:00:00');
		[, $eInvoicingFinalOther] = $this->createFinalOfRejectedDeposit(TRUE);
		$ePaymentOther = $this->createPaymentOnInvoicing($eInvoicingFinalOther, self::RECEIVED, new \bank\Cashflow(), ['method' => $ePayment['method'], 'methodName' => $ePayment['methodName']]);

		$this->createPartnerImport($eRegister, Import::STRIPE, round($this->getAccountBalance(Import::STRIPE) + 19.07, 2));
		$eTransactionOther = $this->createPartnerTransaction($eRegister, Import::STRIPE, self::RECEIVED, '2026-06-20 12:00:00', 0.49);

		$this->setClock('2026-07-01 12:00:00');
		$this->setAdminOnline();
		TransactionLib::reconciliate($eTransactionOther, \payment\PaymentLib::getById($ePaymentOther['id']));

		$this->assertPage($eRegister, 0.0, NULL, '10/05/2026', 'deux acomptes impayés, le plus ancien d\'abord');
		$this->assertEquals($queries, $getQueries(), 'autant de requêtes pour deux transactions que pour une');

		$this->payDeposit($eRegister, $eInvoicingDeposit);
		$this->assertPage($eRegister, 0.0, NULL, '10/06/2026', 'le premier réglé');

	}

	/** L'écart, le montant à saisir et l'acompte que la page de juin réclame, à la place de « Valider ». */
	private function assertPage(Register $eRegister, float $gap, ?float $entry, ?string $depositDate, string $label): void {

		[$closing, $action, $gapShown, $entryShown] = $this->getMonth($eRegister);

		$this->assertEquals([$gap, $entry], [$gapShown, $entryShown], $label.' : l\'écart et le montant à saisir');

		if($depositDate !== NULL) {
			$this->assertEquals([TRUE, FALSE], [str_contains($action, 'l\'acompte du '.$depositDate.'</a> avant de valider'), str_contains($action, 'panel=validate')], $label.' : la page réclame l\'acompte, lu : '.$action);
		} else {
			$this->assertEquals(FALSE, str_contains($action.($closing['blocked'] ?? ''), 'acompte'), $label.' : la page ne réclame aucun acompte');
		}

		// Un mois sans opération n'est pas proposé à la validation (`CashLib::isClosingEmpty()`)
		if($depositDate === NULL and $entry === NULL) {
			$this->assertEquals([NULL, $this->getLines($eRegister) !== []], [$closing['blocked'] ?? NULL, str_contains($action, 'panel=validate')], $label.' : la page propose de valider un mois qui a une opération, et lui seul, lu : '.$action);
		}

	}

	/** La page ne lit d'acompte que pour une transaction sans ligne, et rien de ce que la validation a figé. */
	public function testThePageReadsOnlyWhatStillWaits(): void {

		[$eRegister, $eTransaction, $ePayment, $eInvoicingDeposit] = $this->createAwaited(Import::STRIPE);
		TransactionLib::reconciliate($eTransaction, $ePayment);

		$awaiting = $this->countQueries(fn() => TransactionLib::getDepositAwaited($eRegister));

		$this->payDeposit($eRegister, $eInvoicingDeposit);
		TransactionLib::importReconciledInCash($eRegister);

		$written = $this->countQueries(fn() => $this->assertEquals(0, TransactionLib::getDepositAwaited($eRegister, new Import(['id' => 1, 'createdAt' => '2026-06-01 00:00:00']))->count(), 'plus rien n\'attend'));

		RegisterLib::close(RegisterLib::getById($eRegister['id']), '2026-06-30');
		$eRegister = RegisterLib::getById($eRegister['id']);

		$closed = $this->countQueries(fn() => TransactionLib::getDepositAwaited($eRegister));

		$this->assertEquals([TRUE, 2, 1], [$awaiting > 2, $written, $closed], 'les transactions et leurs règlements, sans les factures ni leurs acomptes, puis la seule recherche des transactions');

	}

	/**
	 * Le cahier relié, la transaction qui attend d'être rapprochée, son règlement et l'acompte rejeté.
	 *
	 * @return array{Register, Transaction, \payment\Payment, \invoicing\Invoicing}
	 */
	private function createAwaited(string $partner): array {

		$this->keeping = [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, TRUE];
		$this->restart();
		$this->setClock('2026-05-10 12:00:00');

		[$fqn, $column, $fee] = self::PARTNERS[$partner];

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $fqn);

		if($eMethod->empty()) {
			$eMethod = new \payment\Method(['structure' => $this->eStructure, 'fqn' => $fqn, 'name' => 'Carte bancaire en ligne', 'online' => TRUE, 'status' => \payment\Method::ACTIVE]);
			\payment\MethodLib::create($eMethod);
		}

		$eRegister = $this->createRegister('2026-05-01', 1000.0, $eMethod, TRUE);

		// Sans build() : relier un cahier demande la connexion du prestataire, qu'aucun test n'appelle, et un compte n'alimente
		// qu'un cahier
		Register::model()->where($column, '!=', NULL)->update([$column => NULL]);
		Register::model()->update($eRegister, [$column => 1]);
		$eRegister = RegisterLib::getById($eRegister['id']);

		[$eInvoicingDeposit, $eInvoicingFinal] = $this->createFinalOfRejectedDeposit(TRUE);
		$ePayment = $this->createPaymentOnInvoicing($eInvoicingFinal, self::RECEIVED, new \bank\Cashflow(), ['method' => $eMethod, 'methodName' => $eMethod['name']]);

		$this->createPartnerImport($eRegister, $partner, $this->getAccountBalance($partner));
		$eTransaction = $this->createPartnerTransaction($eRegister, $partner, self::RECEIVED, self::RECEIVED_AT.' 12:00:00', $fee);

		$this->ignoreCashflows($eRegister);

		$this->setClock('2026-07-01 12:00:00');
		$this->setAdminOnline();

		return [$eRegister, $eTransaction, \payment\PaymentLib::getById($ePayment['id']), $eInvoicingDeposit];

	}

	/** Un versement en banque sans ligne au cahier fermerait la saisie à la main à la place de ce qui est éprouvé. */
	private function ignoreCashflows(Register $eRegister): void {
		foreach(SuggestionLib::getForCashflowWithoutCash($eRegister, CashLib::getInitialByRegister($eRegister)['date']) as $eCashflow) {
			SuggestionLib::ignore(Cash::BANK_CASHFLOW, $eCashflow['id']);
		}
	}

	/** L'acompte réglé en entier par un virement, une heure après la réception du reste au cahier. */
	private function payDeposit(Register $eRegister, \invoicing\Invoicing $eInvoicingDeposit): \payment\Payment {

		$this->setClock('2026-07-01 13:00:00');
		$ePayment = $this->payFinal(\invoicing\InvoicingLib::getById($eInvoicingDeposit['id']), 30.00);
		$this->ignoreCashflows($eRegister);

		return $ePayment;

	}

	/** Le solde d'ouverture et ce que le partenaire a reçu, net de ses frais. */
	private function getAccountBalance(string $partner): float {
		return round(1000.0 + self::RECEIVED - (self::PARTNERS[$partner][2] ?? 0.0), 2);
	}

	/** Sans build() : un import et ses transactions viennent du prestataire, qu'aucun test n'appelle. */
	private function createPartnerImport(Register $eRegister, string $partner, float $balance, string $endDate = '2026-07-01'): Import {

		$eImport = new Import([
			'register' => $eRegister,
			'partner' => $partner,
			'startDate' => '2026-06-01 00:00:00',
			'endDate' => $endDate.' 00:00:00',
			'result' => ['balance' => $balance],
			'status' => Import::FULL,
		]);
		ImportLib::create($eImport);

		return ImportLib::getLastAttempt($eRegister, $partner);

	}

	private function createPartnerTransaction(Register $eRegister, string $partner, float $amount, string $date, ?float $fee = NULL): Transaction {

		$eTransaction = new Transaction([
			'register' => $eRegister,
			'partner' => ($partner === Import::STRIPE) ? Transaction::STRIPE : Transaction::SUMUP,
			'import' => ImportLib::getLastAttempt($eRegister, $partner),
			'externalId' => 'register_deposit_awaited_ai_'.uniqid(),
			'date' => $date,
			'amount' => $amount,
			'fee' => $fee,
			'type' => Transaction::CREDIT,
			'status' => Transaction::WAITING,
		]);
		TransactionLib::create($eTransaction);

		return TransactionLib::getById($eTransaction['id']);

	}

	/**
	 * Le geste dans une base créée pour lui et effacée après, sous une structure que rien d'autre ne lit : les tables de la
	 * structure du test, vides, sauf son plan comptable, ses exercices et ses journaux. Une base laissée par un lancement tué
	 * est effacée par le suivant, sous le verrou des décors validés.
	 */
	private function inOwnBase(\Closure $gesture): void {

		$this->lockDecor(function() use($gesture) {

			$eStructure = new \structure\Structure(['id' => self::STRUCTURE_OWN] + $this->eStructure->getArrayCopy());

			$pdo = \structure\Structure::model()->pdo();
			$name = \structure\StructureSetting::getDatabaseName($eStructure);
			$base = $pdo->api->field($name);
			$baseFixture = $pdo->api->field(\structure\StructureSetting::getDatabaseName($this->eStructure));

			try {

				$pdo->exec('DROP DATABASE IF EXISTS '.$base);
				$pdo->exec('CREATE DATABASE '.$base);

				foreach($pdo->query('SHOW TABLES FROM '.$baseFixture)->fetchAll(\PDO::FETCH_COLUMN) as $table) {
					$pdo->exec('CREATE TABLE '.$base.'.'.$pdo->api->field($table).' LIKE '.$baseFixture.'.'.$pdo->api->field($table));
				}

				foreach([\account\Account::model(), \financialYear\FinancialYear::model(), \journal\JournalCode::model()] as $mElement) {
					$table = $pdo->api->field($mElement->getTable());
					$pdo->exec('INSERT INTO '.$base.'.'.$table.' SELECT * FROM '.$baseFixture.'.'.$table);
				}

				// Ses modes de paiement se liraient dans la base commune, où elle n'est pas : ceux de la structure du test, en mémoire
				$cMethodByStructure = new \ReflectionProperty(\payment\MethodLib::class, 'cMethodByStructure');
				$cMethodByStructure->setValue(NULL, [self::STRUCTURE_OWN => \payment\MethodLib::deferred($this->eStructure)] + $cMethodByStructure->getValue());

				$this->inStructure($eStructure, function() use($gesture, $name) {

					if(Register::model()->getDatabase() !== $name) {
						throw new \Exception('La base ouverte n\'est pas celle du cas');
					}

					$gesture();

				});

			} finally {
				$pdo->exec('DROP DATABASE IF EXISTS '.$base);
			}

		});

	}

	/** Aucun écart avec le compte, et donc aucune saisie à la main proposée. */
	private function assertConform(Register $eRegister, string $partner, string $label): void {

		$gap = RegisterLib::getPartnerGap($eRegister, ImportLib::getLastAttempt($eRegister, $partner));

		$this->assertEquals([$this->getAccountBalance($partner), 0.0, NULL], [round($gap['journal'] + $gap['waiting'], 2), $gap['gap'], RegisterLib::loadRegularization($eRegister)], $label.' : le cahier vaut le compte, rien n\'est à saisir');

	}

	/** Le montant que le serveur accepte à la main, NULL quand il refuse la saisie. */
	private function getRegularized(Register $eRegister): ?float {

		$regularization = RegisterLib::loadRegularization(RegisterLib::getById($eRegister['id']));

		return ($regularization === NULL) ? NULL : round($regularization['amount'], 2);

	}

	/**
	 * La saisie à la main d'une recette de ce montant, NULL si elle passe, le motif du refus sinon : le serveur relit l'écart,
	 * sans rien recevoir de la page.
	 */
	private function enter(Register $eRegister, float $amount): ?string {

		// Sans build() : la ligne telle qu'un envoi la donnerait, d'une page ouverte avant le règlement de l'acompte
		$eCash = new Cash([
			'register' => RegisterLib::getById($eRegister['id']),
			'date' => self::RECEIVED_AT,
			'type' => Cash::CREDIT,
			'source' => Cash::OTHER,
			'accountNumber' => '758',
			'description' => 'Encaissement par carte',
			'amountIncludingVat' => $amount,
			'amountExcludingVat' => $amount,
			'vat' => 0.0,
			'vatRate' => 0.0,
		]);

		try {
			CashLib::create($eCash);
		} catch(\FailAction $action) {
			return $this->getFail($action);
		} catch(\Exception $e) {
			return preg_replace('/^Register \d+ for structure \d+ /', '', $e->getMessage());
		}

		return NULL;

	}

	/** « Valider » envoyé pour ce mois : la clé du message que la page annonce, ou celle du refus. */
	private function close(Register $eRegister, string $date = '2026-06-30'): string {

		$thrown = $this->replayPage('cash/register', 'doClose', 'POST', \user\ConnectionLib::getOnline(), [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$eRegister['id'],
			'date' => $date,
		], ['financialYear' => (string)$this->getFinancialYear()['id']]);

		if($thrown instanceof \ReloadAction) {
			return new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown);
		}

		return ($thrown instanceof \FailAction) ? $this->getFail($thrown) : $this->describeThrown($thrown);

	}

	private function getFail(\FailAction $action): string {
		return str_replace('cash\\', '', (string)$action->getFailWatch()->getLast());
	}

	/** Le refus de la validation à chacune de ces dates, NULL si elle passe. */
	private function getCloseRefusals(Register $eRegister, array $dates): array {

		$refusals = [];

		foreach($dates as $date) {

			try {
				RegisterLib::checkClose(RegisterLib::getById($eRegister['id']), $date);
				$refusals[] = NULL;
			} catch(\FailAction $action) {
				$refusals[] = $this->getFail($action);
			}

		}

		return $refusals;

	}

	/** Les lignes que l'import écrit de la transaction : la recette par taux, et les frais que Stripe retient. */
	private function getReceipt(string $partner): array {

		$fee = self::PARTNERS[$partner][2];

		return [...self::RECEIPT, ...(($fee === NULL) ? [] : [[Cash::DEBIT, $fee]])];

	}

	/** @return string[] Les états distincts des lignes, après l'ouverture. */
	private function getStatuses(Register $eRegister): array {
		return $this->getDistinct($eRegister, 'status');
	}

	/** @return string[] Les dates distinctes des lignes, après l'ouverture. */
	private function getDates(Register $eRegister): array {
		return $this->getDistinct($eRegister, 'date');
	}

	private function getDistinct(Register $eRegister, string $property): array {

		return array_values(array_unique(Cash::model()
			->select([$property])
			->whereRegister($eRegister)
			->whereSource('!=', Cash::INITIAL)
			->whereStatus('!=', Cash::DELETED)
			->getCollection()
			->getColumn($property)));

	}

	/** @return array<int, array{string, float}> Le sens et le montant de chaque ligne, après l'ouverture. */
	private function getLines(Register $eRegister): array {

		return Cash::model()
			->select(['type', 'amountIncludingVat'])
			->whereRegister($eRegister)
			->whereSource('!=', Cash::INITIAL)
			->whereStatus('!=', Cash::DELETED)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn($eCash) => [$eCash['type'], $eCash['amountIncludingVat']]);

	}

}
?>
