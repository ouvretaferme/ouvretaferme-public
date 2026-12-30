<?php
namespace pass;

/**
 * La carte et la facture d'un abonnement s'excluent dans les deux sens. Le débit d'une échéance s'écrit sur la vente, que la
 * facture ne compte plus une fois créée :
 *
 * - la facture est refusée, à l'écran, à l'envoi et par l'API, tant que la carte du client a une échéance à prendre ou qu'un
 *   débit est parti, sauf à la résiliation, qui retire la carte ;
 * - facturé, l'abonnement ne reçoit plus de carte, et rien n'y invite, ni le producteur ni son client ;
 * - une carte qui n'a plus rien à prendre s'arrête avec la facture.
 *
 * Le débit d'une carte restée sur un abonnement facturé est dans `CardDebit` et `OwedCard`.
 *
 * Lancement : dev/test package=pass file=InvoiceCard
 */
class InvoiceCardTest extends InvoiceRefusedFixtureTest {

	const REFUSED = [\FailAction::class, ['Pass::card.refused']];

	/**
	 * La carte débiterait encore les échéances d'une vente facturée : à retirer d'abord. Retirée pendant un débit, il faut
	 * encore attendre l'issue de celui-ci, que la fiche dit à confirmer dès le lendemain.
	 */
	public function testCard(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
			$dueAt = PaymentLib::getByPass($ePass)->first()['dueAt'];

			// La veille, pour que la carte prenne la première échéance
			$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');
			$this->saveCard($ePass);
			$this->setClock($dueAt.' 07:00:00');

			$this->assertClosed($ePass, 'passCard', s("Carte du client à retirer d'abord"));

			CardProviderFixture::$outcome = PassCardLib::WAITING;
			$this->runOpen(fn() => PaymentLib::debitCards());

			$this->assertDecorPresent(PaymentLib::getByPass($ePass)->first()['card'] === Payment::PROCESSING, 'le débit de la première échéance en cours');
			$this->assertTrue(PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection())), 'décor : la carte retirée pendant son débit');

			$this->assertClosed($ePass, 'passCardProcessing', s("Débit en cours"));

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 00:05:00');
			$this->assertClosed($ePass, 'passCardProcessing', s("Débit à confirmer"));

			CardProviderFixture::$outcome = PassCardLib::PAID;

			$this->setClock($dueAt.' 08:05:00');
			$this->runOpen(fn() => PaymentLib::resumeCards(Payment::PROCESSING));

			$this->assertInvoiceOpened($ePass, 'le débit conclu, la carte retirée');

		});

	}

	/**
	 * Le client enregistre sa carte alors que la facture est acceptée et pas encore écrite : elle est refusée sous le verrou de
	 * l'abonnement, sans défaire la transaction de l'appelant.
	 */
	public function testCardSavedMeanwhile(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

			$eInvoice = self::buildInvoiceAt($this->getSale($ePass), \Clock::date());

			$this->saveCard($ePass);

			$fw = new \FailWatch();

			\selling\Invoice::model()->beginTransaction();

			\selling\InvoiceLib::create($eInvoice);

			$this->assertEquals(['Invoice::sales.passCard'], array_column($fw->get(), 1), 'la facture est refusée');
			$this->assertTrue(\selling\Invoice::model()->inCallerTransaction(), 'la transaction de l\'appelant tient');

			\selling\Invoice::model()->commit();

			$this->assertFalse(\selling\Invoice::model()->inCallerTransaction(), 'le refus a refermé son étage');
			$this->assertTrue($this->getSale($ePass)['invoice']->empty(), 'rien n\'est écrit');
			$this->assertTrue(PassLib::getById($ePass['id'])->hasCard(), 'la carte reste');

		});

	}

	/**
	 * Résilié en gardant sa première livraison, l'abonnement dont un acompte est facturé reçoit sa facture de la résiliation,
	 * qui retire la carte ensuite : elle ne la ferme pas.
	 */
	public function testCardAtCancel(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()), invoiced: FALSE);
			self::createDeposits($this->getSale($ePass));
			$this->saveCard($ePass);

			$this->assertInvoiceRefused($ePass, 'passCard', 'témoin : le producteur doit d\'abord retirer la carte');

			$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass([
				'id' => $ePass['id'],
				'canceledReason' => NULL,
				'cancelEnd' => $this->getDeliveries($ePass)->first()['id'],
			]))), 'résilié après sa première livraison');

			$this->assertTrue($this->getSale($ePass)['invoice']->notEmpty(), 'la résiliation a créé la facture');
			$this->assertEquals([30.0, 10.0], array_values(\selling\InvoiceLib::getById($this->getSale($ePass)['invoice']['id'])->extracts(['priceIncludingVat', 'paymentDepositAmount'])), 'au prix de l\'abonnement, l\'acompte déduit');
			$this->assertFalse(PassLib::getById($ePass['id'])->hasCard(), 'la carte ne débite plus rien');

		});

	}

	/**
	 * Facturé, l'abonnement en trois fois ne reçoit plus de carte : la fiche, la commande du client, la page de la carte et les
	 * e-mails n'y invitent plus, et les envois forgés sont refusés.
	 */
	public function testInvoiced(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

			$this->assertEquals(['fiche' => TRUE, 'commande' => TRUE, 'page de la carte' => TRUE, 'e-mail du second refus' => TRUE], $this->readInvitations($ePass), 'témoin : sans facture, chacun y invite');
			$this->assertEquals([\JsonAction::class], $this->describeAction($this->postCard($ePass, ':doCreateSetup')), 'témoin : l\'enregistrement s\'ouvre');

			$this->assertInvoiced($ePass['sale'], 'la facture créée');

			$this->assertEquals(['fiche' => FALSE, 'commande' => FALSE, 'page de la carte' => FALSE, 'e-mail du second refus' => FALSE], $this->readInvitations($ePass), 'facturé, rien n\'y invite');

			$this->assertEquals(self::REFUSED, $this->describeAction($this->postCard($ePass, ':doCreateSetup')), 'l\'enregistrement ne s\'ouvre pas');
			$this->assertEquals(self::REFUSED, $this->describeAction($this->postCard($ePass, ':doSaveCard', self::SETUP)), 'l\'envoi d\'une carte est refusé');
			$this->assertEquals([\FailAction::class, ['Pass::cardRequested.refused']], $this->describeAction($this->runOpen(fn() => $this->runPage('pass/pass', 'doRequestCard', 'POST', ['id' => (string)$ePass['id']]))), 'l\'e-mail de demande ne part pas');
			$this->assertEquals(NULL, PassLib::getById($ePass['id'])['cardExternalId'], 'aucune carte n\'est enregistrée');

		});

	}

	/** Sans connexion qui débite une carte, la fiche demande de relier son compte, sauf quand l'abonnement est facturé. */
	public function testInvoicedUnlinked(): void {

		$this->runWithCards(function() {

			CardProviderFixture::$unlinked = TRUE;

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
			$unlinked = PassCardUi::getUnlinked($this->eStructure);

			$this->assertTrue($unlinked !== '' and str_contains($this->renderRecord($ePass), $unlinked), 'témoin : sans facture, la fiche le demande');

			$this->assertInvoiced($ePass['sale'], 'la facture créée');
			$this->assertFalse(str_contains($this->renderRecord($ePass), $unlinked), 'facturé, elle ne le demande plus');

		});

	}

	/**
	 * La facture se crée pendant que le client saisit sa carte chez le prestataire : au retour, elle est refusée et ne débitera
	 * rien, que l'abonnement soit relu avant la facture ou après.
	 */
	public function testInvoicedMeanwhile(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

			$this->assertEquals([\JsonAction::class], $this->describeAction($this->postCard($ePass, ':doCreateSetup')), 'décor : le client saisit sa carte');

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

			$this->assertInvoiced($ePass['sale'], 'la facture créée');

			$this->assertEquals(self::REFUSED, $this->describeAction($this->postCard($ePass, ':doSaveCard', self::SETUP)), 'au retour, la carte est refusée');

			$fw = new \FailWatch();
			$this->runOpen(fn() => PassLib::saveCard($ePassRead, self::SETUP['setupIntent']));

			$this->assertEquals(['Pass::card.refused'], array_column($fw->get(), 1), 'la page déjà passée, elle est refusée sous le verrou');
			$this->assertEquals([NULL, NULL], array_values(PassLib::getById($ePass['id'])->extracts(['cardExternalId', 'cardConsentAt'])), 'aucune carte n\'est enregistrée');

		});

	}

	/**
	 * Soldé, l'abonnement garde sa carte jusqu'à la passe de nuit. La facture la retire, sans quoi un règlement supprimé
	 * ensuite lui rendrait une échéance à prendre.
	 */
	public function testStopped(): void {

		$this->runWithCards(function() {

			foreach([
				'l\'écran' => fn(Pass $ePass) => $this->assertInvoiced($ePass['sale'], 'la facture créée par l\'écran'),
				'l\'API' => fn(Pass $ePass) => $this->assertEquals([201, []], $this->postInvoiceByApi($ePass['sale']), 'la facture créée par l\'API'),
			] as $case => $invoice) {

				$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
				$this->saveCard($ePass);
				$this->addPayment($this->getSale($ePass), 30.0);

				$this->assertDecorPresent(PassLib::getById($ePass['id'])->hasCard(), 'une carte sur un abonnement soldé');

				$invoice($ePass);

				$this->assertFalse(PassLib::getById($ePass['id'])->hasCard(), $case.' : la carte est retirée');

			}

		});

	}

	// Éteint sur la fiche avec sa cause, sans lien, et refusé pour la même raison
	private function assertClosed(Pass $ePass, string $refusal, string $cause): void {

		$this->assertEquals([[s("Facturer").' '.$cause => FALSE], 0], [$this->readInvoiceDisc($ePass), $this->countInvoiceLinks($ePass)], $refusal.', éteint avec sa cause, sans lien');
		$this->assertInvoiceRefused($ePass, $refusal, $cause);

	}

}
?>
