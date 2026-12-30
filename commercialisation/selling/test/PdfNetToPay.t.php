<?php
namespace selling;

/**
 * Le bas du PDF d'une facture dit le même déjà réglé et le même net à payer que son Factur-X (BT-113, BT-115,
 * `\invoicing\UblBuilderLib::getPaymentAmounts()`), acomptes et règlements reçus compris. Le texte se lit ici parce que
 * le PDF est remis au client. Ce qui est éprouvé, sur la facture d'exemple de la configuration :
 * - rien reçu, puis réglée en partie sans acompte, avec acompte, et par un acompte seul ;
 * - payée et trop-perçue, qui n'ont plus rien à payer ;
 * - réglée puis remboursée au-delà de ses règlements, qui doit encore tout son TTC ;
 * - un avoir remboursé ;
 * - la facture d'exemple telle que la configuration l'affiche, sans rien du client réel de la vente d'exemple ;
 * - les e-mails de relance, qui joignent ce PDF et réclament le même net, et celui qui envoie la facture, qui annonce son
 *   total ;
 * - la deuxième relance d'un particulier, qui réclame le règlement et rien de plus ;
 * - l'e-mail qui envoie une facture, dont l'objet et le texte nomment le document joint, avoir et acompte compris.
 *
 * Les états de paiement sont posés en mémoire sur la facture d'exemple, rien n'est écrit.
 *
 * Lancement : dev/test package=selling file=PdfNetToPay
 */
class PdfNetToPayTest extends \catalog\CatalogFixtureTest {

	const TOTAL = 165.50;

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	public function testNetToPay(): void {

		foreach([
			'rien reçu' => [[Invoice::NOT_PAID, NULL, NULL], NULL],
			'réglée en partie, sans acompte' => [[Invoice::PARTIAL_PAID, 40.0, NULL], [-40.0, 125.50]],
			'réglée en partie après un acompte' => [[Invoice::PARTIAL_PAID, 40.0, 50.0], [-90.0, 75.50]],
			'acompte seul' => [[Invoice::NOT_PAID, NULL, 50.0], [-50.0, 115.50]],
			'payée' => [[Invoice::PAID, self::TOTAL, NULL], [-self::TOTAL, 0.0]],
			'payée après un acompte' => [[Invoice::PAID, 115.50, 50.0], [-self::TOTAL, 0.0]],
			'trop-perçue' => [[Invoice::OVERPAID, 200.0, NULL], [-self::TOTAL, 0.0]],
			'remboursée au-delà de ses règlements' => [[Invoice::PARTIAL_PAID, -5.0, NULL], NULL],
		] as $case => [[$status, $paid, $deposit], $expected]) {

			$eInvoice = $this->getExample(self::TOTAL, $status, $paid, $deposit);

			$this->assertEquals($expected, $this->readPaid($eInvoice), $case);
			$this->assertEquals($eInvoice['paymentAmounts'][1], $expected[1] ?? self::TOTAL, $case.' : le net du PDF est celui du Factur-X');

		}

	}

	public function testCreditNote(): void {

		$this->assertEquals([self::TOTAL, 0.0], $this->readPaid($this->getExample(-self::TOTAL, Invoice::PAID, -self::TOTAL, NULL)), 'avoir remboursé : le remboursement déduit du total négatif');
		$this->assertEquals(NULL, $this->readPaid($this->getExample(-self::TOTAL, Invoice::NOT_PAID, NULL, NULL)), 'avoir à rembourser : son total seul');

	}

	public function testExample(): void {

		$eSaleExample = SaleLib::getExample($this->eStructure, Customer::PRO);

		$this->assertEquals([NULL, $eSaleExample['invoice']['priceIncludingVat']], $eSaleExample['invoice']['paymentAmounts'], 'l\'exemple n\'a rien reçu');
		$this->assertEquals(NULL, $this->readPaid($eSaleExample['invoice']), 'son total seul');

	}

	/** La vente d'exemple est celle d'un client réel : ni ses numéros ni son adresse de livraison ne se lisent sur l'exemple. */
	public function testExampleHidesTheRealCustomer(): void {

		$real = ['siret' => '12345678900012', 'vatNumber' => 'FR98765432100', 'deliveryStreet1' => '7 chemin du client réel', 'deliveryPostcode' => '63000', 'deliveryCity' => 'Clermont'];

		$eCustomer = Sale::model()
			->select('customer')
			->whereId(SellingSetting::EXAMPLE_SALE_PRO)
			->get()['customer'];

		$this->assertDecorPresent($eCustomer->notEmpty(), 'la vente d\'exemple '.SellingSetting::EXAMPLE_SALE_PRO.' et son client');

		// Hors du Lib : la fiche est celle d'une autre structure, la transaction du test l'annule
		Customer::model()->update($eCustomer, $real);

		$eSaleExample = SaleLib::getExample($this->eStructure, Customer::PRO);
		$html = new PdfUi()->getInvoiceFromSale($eSaleExample['invoice'], $eSaleExample, $this->eStructure, $eSaleExample['cItem']);

		$this->assertTrue(str_contains($html, '00000000000000'), 'témoin : la facture d\'exemple montre un SIRET');

		foreach($real as $property => $value) {
			$this->assertFalse(str_contains($html, $value), 'la facture d\'exemple montre '.$property.' du client réel');
		}

	}

	/**
	 * Les quatre relances réclament le net du PDF qu'elles joignent, et disent l'acompte qui en est déduit. Sans acompte, ou
	 * quand son avoir l'annule, elles réclament le total sans un mot de plus. L'e-mail qui envoie la facture annonce son
	 * total, acompte ou non.
	 */
	public function testMails(): void {

		foreach([
			'sans acompte' => [NULL, [], TRUE, '165,50 € TTC', '165,50 € TTC', self::TOTAL],
			'un acompte' => [50.0, [1], TRUE, '115,50 € TTC (acompte déduit)', '165,50 € TTC', 115.50],
			'deux acomptes' => [65.5, [1, 2], TRUE, '100,00 € TTC (acomptes déduits)', '165,50 € TTC', 100.0],
			'un acompte annulé par son avoir' => [0.0, [1, 2], TRUE, '165,50 € TTC', '165,50 € TTC', self::TOTAL],
			'un acompte, structure sans TVA' => [50.0, [1], FALSE, '115,50 € (acompte déduit)', '165,50 €', 115.50],
		] as $case => [$deposit, $deposits, $hasVat, $reminded, $sent, $net]) {

			$eInvoice = $this->getExample(self::TOTAL, Invoice::NOT_PAID, NULL, $deposit);
			$eInvoice['deposits'] = $deposits;
			$eInvoice['hasVat'] = $hasVat;

			$this->assertEquals($net, $eInvoice['paymentAmounts'][1], $case.' : témoin, le net du PDF');

			// La suite de la phrase par défaut, qui prouve que rien ne s'ajoute au montant
			foreach([
				\mail\Customize::SALE_REMINDER_PRIVATE => '.',
				\mail\Customize::SALE_REMINDER_PRO => '.',
				\mail\Customize::SALE_REMINDER_SECOND_PRIVATE => ', et nous',
				\mail\Customize::SALE_REMINDER_SECOND_PRO => ' reste impayée',
			] as $type => $after) {

				[, $text] = new PdfUi()->getReminderMail($this->eStructure, $eInvoice, $eInvoice['cSale'], $type, NULL);

				$this->assertTrue(str_contains($this->getSpaced($text), "d'un montant de ".$reminded.$after), $case.', '.$type.' : '.$this->getSpaced($text));

			}

			foreach([\mail\Customize::SALE_INVOICE_PRIVATE, \mail\Customize::SALE_INVOICE_PRO] as $type) {

				[, $text] = new PdfUi()->getInvoiceMail($this->eStructure, $eInvoice, $eInvoice['cSale'], $type, NULL);

				$this->assertTrue(str_contains($this->getSpaced($text), "d'un montant de ".$sent.'.'), $case.', '.$type.' : '.$this->getSpaced($text));

			}

		}

	}

	/** Un texte personnalisé garde sa variable, qui prend le net et ce qui en est déduit. */
	public function testCustomizedReminder(): void {

		$eInvoice = $this->getExample(self::TOTAL, Invoice::NOT_PAID, NULL, 50.0);
		$eInvoice['deposits'] = [1];
		$eInvoice['hasVat'] = TRUE;

		[, $text] = new PdfUi()->getReminderMail($this->eStructure, $eInvoice, $eInvoice['cSale'], \mail\Customize::SALE_REMINDER_PRO, 'Il vous reste @amount à payer.');

		$this->assertTrue(str_contains($this->getSpaced($text), 'Il vous reste 115,50 € TTC (acompte déduit) à payer.'), $this->getSpaced($text));

	}

	/**
	 * La deuxième relance d'un particulier lui demande de régler, sans l'inviter à répondre s'il ne peut pas : le producteur et
	 * son client règlent cela entre eux (décidé le 2026-12-24). Le texte qu'un producteur a personnalisé part comme il l'a
	 * écrit, cette invitation comprise.
	 */
	public function testSecondReminderOnlyAsksForThePayment(): void {

		$eInvoice = $this->getExample(self::TOTAL, Invoice::NOT_PAID, NULL, NULL);
		$eInvoice['deposits'] = [];
		$eInvoice['hasVat'] = TRUE;

		$getMail = fn(?string $template) => new PdfUi()->getReminderMail($this->eStructure, $eInvoice, $eInvoice['cSale'], \mail\Customize::SALE_REMINDER_SECOND_PRIVATE, $template);

		[, $text, $html] = $getMail(NULL);

		$this->assertEquals("Nous vous demandons de régler cette facture sans attendre.\nSi vous avez réglé cette facture entre-temps, vous pouvez ignorer cette relance.", explode("\n\n", $text)[2] ?? NULL, 'ce que la relance demande, en texte');
		$this->assertTrue(str_contains($html, 'Nous vous demandons de régler cette facture sans attendre.'), 'témoin : la relance mise en page porte le même texte');
		$this->assertFalse(str_contains($html, 'répondez à ce message'), 'la relance mise en page invite à répondre');

		$template = "Réglez la facture @number.\nSi un problème vous en empêche, répondez à ce message pour que nous trouvions une solution ensemble.";

		$this->assertEquals(str_replace('@number', $eInvoice['number'], $template), $getMail($template)[1], 'le texte personnalisé part tel quel');

	}

	/** L'e-mail nomme le document qu'il joint : un avoir ne se présente ni comme une facture, ni comme une livraison. */
	public function testMailNamesTheDocument(): void {

		foreach([
			'facture' => [Invoice::FINAL, 1, 'Facture', "notre facture d'un montant de 165,50 € TTC.", 'Cette facture correspond à la livraison du 03/02/2026.'],
			'facture d\'acompte' => [Invoice::DEPOSIT, 1, 'Facture d\'acompte', "notre facture d'un montant de 165,50 € TTC.", 'Cette facture correspond à un acompte.'],
			'avoir' => [Invoice::FINAL, -1, 'Facture d\'avoir', "notre facture d'avoir d'un montant de -165,50 € TTC.", 'Cet avoir est daté du 03/02/2026.'],
			'avoir d\'acompte' => [Invoice::DEPOSIT, -1, 'Facture d\'avoir d\'acompte', "notre facture d'avoir d'un montant de -165,50 € TTC.", 'Cet avoir correspond à un acompte.'],
		] as $case => [$profile, $sign, $name, $sentence, $sales]) {

			$eInvoice = $this->getSent($profile, $sign);

			foreach([\mail\Customize::SALE_INVOICE_PRIVATE, \mail\Customize::SALE_INVOICE_PRO] as $type) {

				[$title, $text] = new PdfUi()->getInvoiceMail($this->eStructure, $eInvoice, $eInvoice['cSale'], $type, NULL);

				$this->assertEquals($name.' FA12 - [Nom du client]', $title, $case.', '.$type.' : l\'objet');
				$this->assertTrue(str_contains($this->getSpaced($text), $sentence."\n".$sales."\n"), $case.', '.$type.' : '.$this->getSpaced($text));

			}

			// Le texte qu'un producteur a personnalisé reste le sien, seule la phrase des ventes suit le document
			[$title, $text] = new PdfUi()->getInvoiceMail($this->eStructure, $eInvoice, $eInvoice['cSale'], \mail\Customize::SALE_INVOICE_PRO, 'Voici le document @number. @sales');

			$this->assertEquals($name.' FA12 - [Nom du client]', $title, $case.' : l\'objet d\'un texte personnalisé');
			$this->assertEquals('Voici le document FA12. '.$sales, $text, $case.' : le texte personnalisé');

		}

	}

	/** Une facture de plusieurs ventes nomme chacune, un avoir pouvant s'y déduire d'une livraison. */
	public function testMailNamesEachSale(): void {

		foreach([
			'facture qui déduit un avoir' => [1, 'Cette facture inclut :'],
			'avoir au-delà des livraisons' => [-1, 'Cette facture d\'avoir inclut :'],
		] as $case => [$sign, $start]) {

			$eInvoice = $this->getSent(Invoice::FINAL, $sign);

			$eSaleCreditNote = clone $eInvoice['cSale']->first();
			$eSaleCreditNote->merge(['deliveredAt' => '2026-02-10', 'priceExcludingVat' => -10.0, 'priceIncludingVat' => -10.55]);

			$eSaleDelivered = clone $eInvoice['cSale']->first();
			$eSaleDelivered->merge(['deliveredAt' => '2026-02-03', 'priceExcludingVat' => 20.0, 'priceIncludingVat' => 21.10]);

			[, $text] = new PdfUi()->getInvoiceMail($this->eStructure, $eInvoice, new \Collection([$eSaleDelivered, $eSaleCreditNote]), \mail\Customize::SALE_INVOICE_PRO, '@sales');

			$this->assertEquals($start."\n\n- Livraison du 03/02/2026 (21,10 €)\n- Avoir du 10/02/2026 (-10,55 €)", trim($this->getSpaced($text)), $case);

		}

	}

	private function getSent(string $profile, int $sign): Invoice {

		$eInvoice = $this->getExample($sign * self::TOTAL, Invoice::NOT_PAID, NULL, NULL);

		$eInvoice->merge([
			'profile' => $profile,
			'number' => 'FA12',
			'hasVat' => TRUE,
			'priceExcludingVat' => $sign * 156.87,
		]);

		$eInvoice['cSale']->first()['deliveredAt'] = '2026-02-03';

		// L'envoi lit les ventes par `SaleLib::getByInvoice()`, qui n'en rend aucune pour un acompte
		if($profile === Invoice::DEPOSIT) {
			$eInvoice['cSale'] = new \Collection();
		}

		return $eInvoice;

	}

	private function getExample(float $total, string $status, ?float $paid, ?float $deposit): Invoice {

		$eInvoice = SaleLib::getExample($this->eStructure, Customer::PRO)['invoice'];

		$eInvoice->merge([
			'priceIncludingVat' => $total,
			'netPriceIncludingVat' => round($total - ($deposit ?? 0.0), 2),
			'paymentStatus' => $status,
			'paymentAmount' => $paid,
			'paymentDepositAmount' => $deposit,
		]);

		// Comme `SaleLib::fillForInvoice()` le pose avant le rendu
		$eInvoice['paymentAmounts'] = \invoicing\UblBuilderLib::getPaymentAmounts($eInvoice);

		return $eInvoice;

	}

	/**
	 * Les deux montants que le PDF imprime sous le total, « Déjà réglé » et « Net à payer », ou NULL quand il n'imprime
	 * que le total.
	 */
	private function readPaid(Invoice $eInvoice): ?array {

		$eSale = $eInvoice['cSale']->first();

		$html = new PdfUi()->getInvoiceFromSale($eInvoice, $eSale, $this->eStructure, $eSale['cItem']);

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

		$totals = [];

		foreach(new \DOMXPath($document)->query('//div[contains(@class, "pdf-document-total-label")]') as $label) {
			$totals[trim($label->textContent)] = $this->toFloat($label->nextSibling->textContent);
		}

		if(isset($totals['Net à payer']) === FALSE) {
			return NULL;
		}

		return [$totals['Déjà réglé'] ?? NULL, $totals['Net à payer']];

	}

	// Les espaces insécables qu'un montant porte, en espaces ordinaires
	private function getSpaced(string $text): string {
		return strtr($text, ["\u{00A0}" => ' ', "\u{202F}" => ' ']);
	}

	// « −1 234,56 € » en nombre
	private function toFloat(string $text): float {
		return (float)str_replace([',', "\u{2212}"], ['.', '-'], preg_replace('/[^0-9,.\-\x{2212}]/u', '', $text));
	}

}
?>
