<?php
namespace pass;

/**
 * L'e-mail qui envoie la facture d'un abonnement à son client, ou la facture d'avoir d'une livraison annulée. Il nomme
 * l'abonnement et jamais une livraison, garde le montant de la facture jointe, et dit ce qui reste à régler quand un avoir
 * est facturé à part. La relance, qui réclame la part en retard, est dans `InvoiceRemind`.
 *
 * L'abonnement du décor : 210 € pour dix livraisons de 21 € à la demande.
 *
 * Lancement : dev/test package=pass file=InvoiceMail
 */
class InvoiceMailTest extends CreditNoteFixtureTest {

	/** Le montant de l'e-mail, l'abonnement facturé après l'annulation de livraisons dont la facture d'avoir reste à créer. */
	public function testAmount(): void {

		// Les gestes dans leur ordre, un règlement, un remboursement ou, à NULL, une livraison annulée ; puis ce que dit
		// l'e-mail après le montant
		$cases = [
			'aucun avoir' => [[], ''],
			'un avoir' => [[NULL], ' (reste à régler 189,00 €, avoir déduit)'],
			'deux avoirs' => [[NULL, NULL], ' (reste à régler 168,00 €, avoirs déduits)'],
			'un tiers réglé, un avoir' => [[70.0, NULL], ' (reste à régler 119,00 €, avoir déduit)'],
			'un tiers réglé, un avoir, puis le reste' => [[70.0, NULL, 119.0], ' (rien à régler, avoir déduit)'],
			'un tiers réglé, deux avoirs, puis le reste' => [[70.0, NULL, NULL, 98.0], ' (rien à régler, avoirs déduits)'],
			'réglé en entier, un avoir à rendre' => [[210.0, NULL], ' (rien à régler)'],
			'deux tiers réglés, 14 € à rendre sur quatre avoirs' => [[140.0, NULL, NULL, NULL, NULL], ' (rien à régler)'],
			'réglé en entier, un avoir rendu, un autre à rendre' => [[210.0, NULL, -21.0, NULL], ' (rien à régler)'],
			'réglé en entier, un avoir rendu' => [[210.0, NULL, -21.0], ''],
		];

		foreach($cases as $case => [$gestures, $expected]) {

			$ePass = $this->subscribeCount(210.0, 10, 3);
			$position = 10;

			foreach($gestures as $amount) {

				if($amount === NULL) {
					$this->assertTrue($this->cancelDelivery($ePass, $position--), $case.' : décor, une livraison annulée');
				} else if($amount > 0.0) {
					$this->addPayment($this->getSale($ePass), $amount);
				} else {
					$this->assertRefunded($ePass, -$amount, $case);
				}

			}

			$eInvoice = $this->assertInvoiced($ePass['sale'], $case.' : décor, la facture');

			$this->assertEquals(
				[$this->getMail('210,00 € TTC'.$expected, 'Cette facture correspond à votre abonnement '.$ePass['offer']['name'].'.')],
				$this->send($eInvoice, $case),
				$case.' : l\'e-mail'
			);

		}

	}

	/** Un avoir déduit, puis « Ne sera pas payée » : l'e-mail ne réclame pas les 189 € qui restent, que la page tait aussi. */
	public function testNeverPaid(): void {

		$ePass = $this->subscribeCount(210.0, 10, 3);
		$this->assertTrue($this->cancelDelivery($ePass, 10), 'décor : une livraison annulée');

		$eInvoice = $this->assertInvoiced($ePass['sale'], 'décor : la facture');
		$this->assertSaved($this->runOpen(fn() => $this->runPage('selling/invoice', 'doUpdateNeverPaid', 'POST', ['id' => (string)$eInvoice['id']])), 'décor : « Ne sera pas payée »');

		$this->assertEquals(
			[$this->getMail('210,00 € TTC', 'Cette facture correspond à votre abonnement '.$ePass['offer']['name'].'.')],
			$this->send($eInvoice, 'une facture qui ne sera pas payée'),
			'l\'e-mail ne dit que le montant'
		);

	}

	/** La facture d'avoir nomme l'abonnement qu'elle corrige, et n'a rien à dire de ce qui reste à régler. */
	public function testCreditNote(): void {

		$ePass = $this->subscribeCount(210.0, 10, 1);
		$this->assertTrue($this->cancelDelivery($ePass, 10), 'décor : une livraison annulée');
		$this->assertInvoiced($ePass['sale'], 'décor : la facture');

		$texts = $this->send($this->assertInvoiced($this->getCreditNotes($ePass)->first(), 'décor : la facture d\'avoir'), 'la facture d\'avoir');

		$this->assertEquals([1, TRUE, FALSE, FALSE], [
			count($texts),
			str_contains($texts[0], 'Cet avoir correspond à votre abonnement '.$ePass['offer']['name'].'.'),
			str_contains($texts[0], 'livraison du'),
			str_contains($texts[0], 'régler'),
		], 'l\'e-mail de la facture d\'avoir : '.json_encode($texts, JSON_UNESCAPED_UNICODE));

	}

	/** Hors abonnement, l'e-mail garde sa phrase et son montant. */
	public function testOrdinary(): void {

		$eSale = $this->createOrdinarySale();

		$this->assertEquals(
			[$this->getMail('12,00 € TTC', $this->getOrdinaryPhrase($eSale))],
			$this->send($this->assertInvoiced($eSale, 'décor : la facture d\'une vente'), 'une vente'),
			'l\'e-mail d\'une vente'
		);

	}

	/**
	 * La phrase que chaque gabarit de facture met à la place de `@sales`, à l'envoi comme dans les relances. Les gabarits
	 * destinés aux professionnels la composent au même endroit, mais un abonnement, toujours celui d'un particulier
	 * (`Pass::customer.private`), ne les emploie pas.
	 */
	public function testPhrase(): void {

		$ePass = $this->subscribeCount(210.0, 10, 1);
		$eSale = $this->createOrdinarySale();

		$expected = [
			'Cette facture correspond à votre abonnement '.$ePass['offer']['name'].'.' => $this->assertInvoiced($ePass['sale'], 'décor : la facture de l\'abonnement'),
			$this->getOrdinaryPhrase($eSale) => $this->assertInvoiced($eSale, 'décor : la facture d\'une vente'),
		];

		foreach($expected as $phrase => $eInvoice) {

			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection());
			\selling\InvoiceLib::fillPassLate(new \Collection([$eInvoice]));

			// La 2e relance dit la date de la 1re
			$eInvoice['remindedAt'] = \Clock::date();

			// Aucun avoir ne se déduit de ces factures
			$eInvoice['owedShown'] = NULL;

			foreach([
				\mail\Customize::SALE_INVOICE_PRIVATE, \mail\Customize::SALE_INVOICE_PRO,
				\mail\Customize::SALE_REMINDER_PRIVATE, \mail\Customize::SALE_REMINDER_PRO,
				\mail\Customize::SALE_REMINDER_SECOND_PRIVATE, \mail\Customize::SALE_REMINDER_SECOND_PRO,
			] as $type) {

				$variables = \mail\CustomizeUi::getSaleVariables($type, $this->eStructure, $eInvoice, \selling\SaleLib::getByInvoice($eInvoice));

				$this->assertEquals($phrase, self::readRendered($variables['sales']), $type);

			}

		}

	}

	private function getOrdinaryPhrase(\selling\Sale $eSale): string {
		return 'Cette facture correspond à la livraison du '.\util\DateUi::numeric($eSale['deliveredAt']).'.';
	}

	// Le texte par défaut de l'envoi d'une facture, sur une ligne
	private function getMail(string $amount, string $sales): string {
		return 'Bonjour, Vous trouverez en pièce jointe notre facture d\'un montant de '.$amount.'. '.$sales.' Cordialement, '.$this->eStructure['name'];
	}

	/** @return list<string> Le texte, sur une ligne, de chaque e-mail que l'envoi depuis la liste des factures adresse au client */
	private function send(\selling\Invoice $eInvoice, string $case): array {

		$email = $eInvoice['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, fn() => $this->assertEquals(
			[\ReloadAction::class, 'Invoice::emailed'],
			$this->describeAction($this->runOpen(fn() => $this->runPage('selling/invoice', 'doSendEmailCollection', 'POST', ['ids' => [(string)$eInvoice['id']]]))),
			$case.' : la facture part'
		));

		return array_values(\mail\Email::model()
			->select(['id', 'text'])
			->whereId('>', $eEmailLast['id'])
			->whereTo($email)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\mail\Email $eEmail) => self::readRendered($eEmail['text'])));

	}

}
?>
