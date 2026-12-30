<?php
namespace pass;

/**
 * Un chèque revenu impayé se retire d'un abonnement dont un avoir a déjà rendu de l'argent au client, sur sa vente comme sur
 * sa facture, au panneau et par l'API :
 *
 * - résilié, 80 € reçus et 50 € rendus : le chèque retiré, la fiche réclame 80 €, les 30 € dus et les 50 € rendus à tort ;
 * - le client règle de nouveau, en une fois ou par une part, notée ou venue de la banque ;
 * - en cours, le seul règlement reçu se retire aussi, à côté d'un règlement négatif de la vente comme sans lui. Une
 *   échéance réglée en partie se refuse toujours, avec son message ;
 * - un remboursement qui dépasse ce que le client a payé se refuse au panneau, par l'API, par la caisse et par la banque,
 *   payé comme prévu. Le panneau, l'API et la banque le disent (`Payment::passRefundTooHigh`).
 *
 * La facture électronique n'est pas couverte ici. Soldée, son panneau de règlement reste fermé
 * (`\invoicing\FinalSettledInvoicingTest`), et un règlement retiré s'y déclare à la plateforme en encaissement négatif.
 * Celle dont l'avoir n'est rendu qu'en partie garde son panneau ouvert, et y refuse ce retrait (`BouncedInvoicing.t.php`).
 * Le chèque déjà entré en comptabilité, qui se reprend par un règlement négatif, reste refusé après un remboursement, et
 * n'est pas joué.
 *
 * L'offre : 240 € pour vingt-quatre livraisons de 10 €, en trois échéances de 80 €.
 *
 * Lancement : dev/test package=pass file=BouncedAfterRefund
 */
class BouncedAfterRefundTest extends CreditNoteFixtureTest {

	const REFUSAL = [['Payment::passRefundTooHigh', 'Ce remboursement dépasse ce que le client a payé pour cet abonnement.']];
	const PARTIAL = [['Payment::passPartial', 'Un abonnement est réglé pour son montant entier, ou par échéances entières s\'il est réglé en plusieurs fois.']];

	// La pièce qui porte les règlements de l'abonnement, et s'il est facturé
	const PIECES = ['la vente' => FALSE, 'la facture' => TRUE];

	/** Le chèque retiré, la fiche réclame 80 €. Un appelant qui ne connait que le total reçu juge encore un remboursement. */
	public function testWithdrawn(): void {

		foreach(self::PIECES as $piece => $invoiced) {

			foreach(['au panneau', 'par l\'API'] as $way) {

				$case = $piece.', '.$way;
				$ePass = $this->createRefunded($invoiced);

				if($way === 'au panneau') {
					$this->assertSaved($this->withdraw($ePass, [0]), $case.' : le chèque retiré');
				} else {
					$this->assertEquals([200, []], $this->patchPiece($this->getPiece($ePass['sale']), []), $case.' : le chèque retiré');
				}

				$this->assertEquals([[[], [-50.0]], [30.0, 80.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : seul le remboursement reste, et 80 € sont à régler');
				$this->assertEquals([s("Règlement"), s("{value} à régler", \util\TextUi::money(80.0))], array_slice($this->renderRecordHead($ePass)[0], 0, 2), $case.' : la fiche les réclame');

				$this->assertFalse($this->getSale($ePass)->acceptPaidAmount(0.0), $case.' : sans le signe des règlements, la garde refuse le même montant reçu');

			}

		}

	}

	/** Le client règle de nouveau les 80 € : l'abonnement est soldé. 81 € dépasseraient ce qu'il doit. */
	public function testRepaid(): void {

		foreach(self::PIECES as $case => $invoiced) {

			$ePass = $this->createBounced($invoiced);

			$this->assertEquals([\FailAction::class, ['Payment::passTooHigh']], $this->describeAction($this->note($ePass, 81.0)), $case.' : 81 € se refusent');
			$this->assertEquals([[], [-50.0]], $this->readAmounts($ePass), $case.' : rien n\'est écrit');

			$this->assertSaved($this->note($ePass, 80.0), $case.' : 80 € au panneau');
			$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : plus rien n\'est dû');

			$this->assertSaved($this->withdraw($ePass, [0]), $case.' : décor, retirés de nouveau');

			$this->assertEquals([200, []], $this->patchPiece($this->getPiece($ePass['sale']), [$this->getApiPayment(80.0)]), $case.' : 80 € par l\'API');
			$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : plus rien n\'est dû');

		}

	}

	/**
	 * Le client règle 40 € sur les 80 €, ce qui laisse encore moins de reçu que de rendu : au panneau, par l'API, et par un
	 * virement que la banque note elle-même. Le lien de paiement et le TPE lisent la même garde.
	 */
	public function testRepaidInPart(): void {

		foreach(self::PIECES as $piece => $invoiced) {

			$ePass = $this->createBounced($invoiced);
			$ePiece = $this->getPiece($ePass['sale']);

			$this->assertEquals(
				[TRUE, FALSE],
				[\payment\PaymentTransactionLib::acceptAmountAdded($ePiece, 40.0), \payment\PaymentTransactionLib::acceptAmountAdded($ePiece, 81.0)],
				$piece.' : la garde du lien et du TPE, pour 40 €, puis pour 81 €'
			);

			foreach([
				'au panneau' => fn() => $this->assertSaved($this->note($ePass, 40.0), $piece.' : 40 € au panneau'),
				'par l\'API' => fn() => $this->assertEquals([200, []], $this->patchPiece($this->getPiece($ePass['sale']), [$this->getApiPayment(40.0)]), $piece.' : 40 € par l\'API'),
				'par la banque' => fn() => $this->assertEquals([], $this->getRefusal(fn() => $this->reconcile($ePass, 40.0)), $piece.' : 40 € par la banque'),
			] as $way => $gesture) {

				$case = $piece.', '.$way;

				$gesture();
				$this->assertEquals([[[40.0], [-50.0]], [30.0, 40.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : 40 € reçus, 40 € encore à régler');

				// Un règlement venu de la banque ne se retire pas du panneau, et finit la boucle
				if($way !== 'par la banque') {
					$this->assertSaved($this->withdraw($ePass, [0]), $case.' : décor, retirés de nouveau');
				}

			}

		}

	}

	/**
	 * Un virement de 40 € rapproché d'un règlement déjà sur la pièce, le reçu restant sous le rendu : celui qu'on a noté au
	 * panneau après avoir retiré le chèque, puis une ligne attendue de 40 €, que le rapprochement passe payée. Un
	 * remboursement prévu de 10 € n'y passe pas.
	 */
	public function testReconciled(): void {

		foreach(self::PIECES as $case => $invoiced) {

			$ePass = $this->createBounced($invoiced);
			$this->assertSaved($this->note($ePass, 40.0), $case.' : décor, 40 € notés');

			$eCashflow = $this->reconcile($ePass, 40.0);

			$ePayment = \payment\PaymentTransactionLib::getAll($this->getPiece($ePass['sale']))->first();

			$this->assertEquals([$eCashflow['id'], 40.0], [$ePayment['cashflow']['id'] ?? NULL, $ePayment['amountIncludingVat']], $case.' : le règlement noté prend le virement');
			$this->assertEquals([[40.0], [-50.0]], $this->readAmounts($ePass), $case.' : aucun autre ne s\'ajoute');

			$ePass = $this->createBounced($invoiced);
			$ePiece = $this->getPiece($ePass['sale']);

			$ePayment = $this->createNotPaid($ePiece, 40.0);
			$ePayment->setElement($ePiece);

			$this->assertEquals([], $this->getRefusal(fn() => \payment\PaymentTransactionLib::updateCashflow($ePayment, $this->createCashflow(40.0))), $case.' : la ligne attendue, rapprochée');

			$this->assertEquals([[\payment\Payment::PAID, 40.0]], $this->readElementPayments($ePiece), $case.' : elle passe payée');
			$this->assertEquals([30.0, 40.0, 0.0], $this->readRecord($ePass), $case.' : 40 € encore à régler');

			$ePayment = $this->createNotPaid($ePiece, -10.0);
			$ePayment->setElement($ePiece);

			$this->assertEquals(self::REFUSAL, $this->getRefusal(fn() => \payment\PaymentTransactionLib::updateCashflow($ePayment, $this->createCashflow(-10.0))), $case.' : un remboursement prévu, rapproché d\'un virement sortant');
			$this->assertEquals([[\payment\Payment::PAID, 40.0], [\payment\Payment::NOT_PAID, -10.0]], $this->readElementPayments($ePiece), $case.' : il reste prévu');

		}

	}

	/**
	 * Le chèque retiré, 1 € puis 40 € reçus pour 50 € rendus : 10 € de plus rendus au client se refusent, au panneau, par
	 * l'API, notés comme prévus, à la caisse et par un virement sortant. Rien n'est écrit.
	 */
	public function testRefundRefused(): void {

		foreach(self::PIECES as $piece => $invoiced) {

			$ePass = $this->createBounced($invoiced);

			foreach([1.0, 40.0] as $received) {

				$case = $piece.', '.$received.' € reçus';

				$this->assertSaved($this->note($ePass, $received), $case.' : décor, le règlement noté');

				$ePiece = $this->getPiece($ePass['sale']);
				$input = $this->readPanelForm($this->renderPiecePanel($ePiece));

				$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPiecePanel($ePiece, $this->addLine($input, -10.0))), $case.' : le panneau');
				$this->assertEquals([400, self::REFUSAL], $this->patchPiece($ePiece, [...$this->getApiPayments($ePiece), $this->getApiPayment(-10.0)]), $case.' : l\'API');

				// Ni le panneau ni l'API ne gardent le montant d'une ligne non payée : l'appelant la pose lui-même
				$fw = new \FailWatch();

				\payment\PaymentTransactionLib::replaceCollection($ePiece, new \Collection([
					$this->getPayment($received, \payment\Payment::PAID),
					$this->getPayment(-10.0, \payment\Payment::NOT_PAID),
				]));

				$this->assertEquals(self::REFUSAL, array_map(fn(array $fail) => [$fail[0], $fail[1]], $fw->format()), $case.' : un remboursement prévu, que la banque ou la caisse passerait payé');

				$this->assertEquals(self::REFUSAL, $this->getRefusal(fn() => $this->reconcile($ePass, -10.0)), $case.' : la banque');

				// Le refus précède toute écriture de la caisse, qui n'a lu que ces propriétés de la transaction
				$eTransaction = new \cash\Transaction([
					'register' => new \cash\Register(['paymentMethod' => new \payment\Method()]),
					'type' => \cash\Transaction::DEBIT,
					'amount' => 10.0,
				]);

				// La caisse ne lit que l'abonnement, sans les montants : elle garde le refus général d'un résilié
				$this->assertEquals(
					['Payment::passTooHigh'],
					array_column($this->getRefusal(fn() => \cash\TransactionLib::reconciliateWithElement($eTransaction, $invoiced ? \cash\Cash::SELL_INVOICE : \cash\Cash::SELL_SALE, $ePiece)), 0),
					$case.' : la caisse'
				);

				$this->assertEquals([[$received], [-50.0]], $this->readAmounts($ePass), $case.' : rien n\'est écrit');

			}

		}

	}

	/**
	 * En cours, 240 € reçus, une livraison annulée et ses 10 € rendus : le chèque de 240 € se retire, au panneau puis par
	 * l'API. Ensuite 5 € ne font pas une échéance, 5 € rendus de plus dépassent ce que le client a payé, et 80 € règlent la
	 * première échéance.
	 */
	public function testRunning(): void {

		foreach(self::PIECES as $case => $invoiced) {

			$ePass = $this->subscribeThree();

			$this->addPayment($this->getSale($ePass), self::PRICE);
			$this->done($ePass, 1);

			if($invoiced) {
				self::createInvoices($ePass['sale']);
			}

			$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), $case.' : décor, une livraison annulée');
			$this->assertRefunded($ePass, 10.0, $case);

			$this->assertEquals([Pass::ACTIVE, [[240.0], [-10.0]], [230.0, 0.0, 0.0]], [PassLib::getById($ePass['id'])['status'], $this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : témoin, en cours, 240 € reçus et 10 € rendus');

			$this->assertSaved($this->withdraw($ePass, [0]), $case.' : le chèque retiré au panneau');
			$this->assertEquals([[[], [-10.0]], [230.0, 240.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : 240 € à régler');

			foreach([[5.0, self::PARTIAL], [-5.0, self::REFUSAL]] as [$amount, $refusal]) {
				$this->assertEquals($refusal, $this->readPanelRefusal($this->note($ePass, $amount)), $case.' : '.$amount.' € au panneau');
				$this->assertEquals([400, $refusal], $this->patchPiece($this->getPiece($ePass['sale']), [$this->getApiPayment($amount)]), $case.' : '.$amount.' € par l\'API');
			}

			$this->assertEquals([[], [-10.0]], $this->readAmounts($ePass), $case.' : rien n\'est écrit');

			$this->assertSaved($this->note($ePass, 80.0), $case.' : 80 €, une échéance entière');
			$this->assertEquals([[[80.0], [-10.0]], [230.0, 160.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], $case.' : 160 € à régler');

			$this->assertEquals([200, []], $this->patchPiece($this->getPiece($ePass['sale']), []), $case.' : ce chèque retiré par l\'API');
			$this->assertEquals([[], [-10.0]], $this->readAmounts($ePass), $case.' : seul le remboursement reste');

		}

	}

	/**
	 * En cours, 100 € et 50 € reçus, puis 50 € rendus sur la vente : les deux règlements reçus se retirent, et le règlement
	 * négatif déjà noté n'en fait pas un remboursement. Porté à -60 €, il en est un.
	 */
	public function testRefundAlreadyOnSale(): void {

		$ePass = $this->subscribeCount(100.0, 5, 1);
		$this->addPayment($this->getSale($ePass), 100.0);

		foreach([50.0, -50.0] as $amount) {
			$this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), $amount)), 'décor : '.$amount.' €');
		}

		$this->assertSaved($this->withdraw($ePass, [0, 1]), 'les 100 € et les 50 € reçus retirés');
		$this->assertEquals([[[-50.0], []], 150.0], [$this->readAmounts($ePass), $this->readRecord($ePass)[1]], 'il reste le règlement négatif, et 150 € à régler');

		$input = $this->readPanelForm($this->renderSalePanel($ePass['sale']));
		$input['amountIncludingVat'][0] = '-60';

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postSalePanel($input)), '-50 € corrigés en -60 €');
		$this->assertEquals([[-50.0], []], $this->readAmounts($ePass), 'rien n\'est écrit');

	}

	// Résilié, 80 € reçus et 50 € rendus sur l'avoir : 30 € réglés pour 30 € dus
	private function createRefunded(bool $invoiced): Pass {

		[$ePass] = $this->createRefundable($invoiced);

		$this->assertRefunded($ePass, 50.0, 'décor');
		$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'témoin : 80 € reçus, 50 € rendus, l\'abonnement est soldé');

		return $ePass;

	}

	// Le même, son chèque de 80 € retiré
	private function createBounced(bool $invoiced): Pass {

		$ePass = $this->createRefunded($invoiced);

		$this->assertSaved($this->withdraw($ePass, [0]), 'décor : le chèque retiré');
		$this->assertEquals([[], [-50.0]], $this->readAmounts($ePass), 'témoin : seul le remboursement reste');

		return $ePass;

	}

	// « Supprimer » sur les lignes `$positions` du panneau de la pièce, puis « Enregistrer »
	private function withdraw(Pass $ePass, array $positions): \Action {

		$ePiece = $this->getPiece($ePass['sale']);
		$input = $this->readPanelForm($this->renderPiecePanel($ePiece));

		foreach(self::FIELDS as $property) {
			$input[$property] = array_diff_key($input[$property], array_flip($positions));
		}

		return $this->postPiecePanel($ePiece, $input);

	}

	// La première ligne du panneau de la pièce, le règlement noté ou une ligne neuve, payée de `$amount`
	private function note(Pass $ePass, float $amount): \Action {

		$ePiece = $this->getPiece($ePass['sale']);

		return $this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), $amount));

	}

	private function getPayment(float $amount, string $status): \payment\Payment {

		return new \payment\Payment([
			'method' => $this->getTransfer(),
			'amountIncludingVat' => $amount,
			'status' => $status,
			'paidAt' => ($status === \payment\Payment::PAID) ? \Clock::date() : NULL,
		]);

	}

	// Une ligne non payée d'un montant, sur la vente ou sur sa facture
	private function createNotPaid(\Element $ePiece, float $amount): \payment\Payment {

		$isInvoice = ($ePiece instanceof \selling\Invoice);
		$eMethod = $this->getTransfer();

		$ePayment = new \payment\Payment([
			'source' => $isInvoice ? \payment\Payment::INVOICE : \payment\Payment::SALE,
			'invoice' => $isInvoice ? $ePiece : new \selling\Invoice(),
			'sale' => $isInvoice ? new \selling\Sale(['id' => first($ePiece['sales'])]) : $ePiece,
			'customer' => $ePiece['customer'],
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::NOT_PAID,
			'amountIncludingVat' => $amount,
		]);

		// Sans build(), qui ne pose pas de montant sur une ligne non payée : le décor reprend celle d'un paiement en ligne en attente
		\payment\Payment::model()->insert($ePayment);

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	// Un mouvement de banque du jour, reçu ou sorti selon son signe, relu avec ce que son rapprochement lit
	private function createCashflow(float $amount): \bank\Cashflow {

		$type = ($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT;

		return \bank\CashflowLib::getById(\cash\RegisterFixtureTest::createCashflow($type, $amount, 'Virement de l\'abonnement')['id']);

	}

	// Un mouvement de `$amount` rapproché de la pièce de l'abonnement
	private function reconcile(Pass $ePass, float $amount): \bank\Cashflow {

		$ePiece = $this->getPiece($ePass['sale']);
		$isInvoice = ($ePiece instanceof \selling\Invoice);
		$eCashflow = $this->createCashflow($amount);

		try {

			// Sans build(), qui n'offre pas une souscription à un virement sortant : l'écriture doit le refuser d'elle-même
			\bank\ReconciliationLib::create(new \bank\Reconciliation([
				'cashflow' => $eCashflow,
				'source' => $isInvoice ? \bank\Reconciliation::INVOICE : \bank\Reconciliation::SALE,
				'invoice' => $isInvoice ? $ePiece : new \selling\Invoice(),
				'sale' => $isInvoice ? new \selling\Sale() : $ePiece,
				'paymentMethod' => $this->getTransfer(),
				'amount' => $amount,
			]));

		} catch(\FailAction $action) {

			// Le refus laisse ouverte la transaction du rapprochement, que la fin d'une page annule (`Route.php`)
			\ModuleModel::rollBackEverything();

			throw $action;

		}

		return $eCashflow;

	}

	// Les refus d'un geste, aucun s'il passe
	private function getRefusal(\Closure $gesture): array {

		try {
			$gesture();
		} catch(\FailAction $action) {
			return $this->readPanelRefusal($action);
		}

		return [];

	}

}
?>
