<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les ventes à corriger après une entrée dans la TVA ou une sortie (`VatChangeLib`). Une vente garde le régime du jour où elle a
 * été enregistrée : livrée sous l'autre, elle est comptée, listée par le lien qui l'annonce et expliquée, jamais réécrite.
 *
 * Chaque cas lit les deux ensemble : le nombre de chaque type et les ventes que la liste rend sous son filtre. La marche à
 * suivre se lit sous le filtre, puis chacun de ses gestes se poste à la page que son bouton appelle (`play()`).
 *
 * Isolation : une transaction par méthode sur la F2 du décor, dont l'historique et les exercices sont posés par le cas.
 *
 * Lancement : dev/test package=selling file=VatChange
 */
class VatChangeTest extends \pass\RefundCashedFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	/** Le jour du changement, et celui où la structure le regarde. */
	private const CHANGE = '2026-10-01';
	private const TODAY = '2026-11-16';

	/** Les deux derniers gestes d'une vente facturée, et ce que chaque sens dit du premier. */
	private const PAYMENT = 'Si un règlement est noté sur la première facture, supprimez-le et notez-le sur la nouvelle, avec le même mode, le même montant et la même date.';
	private const CREDIT = 'Depuis la vente d\'origine, créez un avoir à l\'état Livré, facturez-le, puis envoyez l\'avoir et la nouvelle facture à votre client.';

	/** Le message d'un écran dont les ventes ne sont plus celles qu'il a montrées. */
	private const CHANGED = \FailAction::class.' Votre choix n\'est pas enregistré, parce que les ventes à corriger ont changé depuis l\'affichage de la page. Rechargez la page pour voir les ventes encore signalées.';

	private const INVOICED_DIRECTIONS = [
		[FALSE, VatChangeLib::EXCESS, 'Dupliquez la vente à la même date, à l\'état Livré. La copie n\'aura pas de TVA.'],
		[TRUE, VatChangeLib::MISSING, 'Dupliquez la vente à la même date, à l\'état Livré. La copie aura de la TVA.'],
	];

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function setUp(): void {

		parent::setUp();

		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		// En direct : une livraison et une facture veulent l'identité de la structure, dont le formulaire jugerait un SIRET réel
		\structure\Structure::model()->update(\structure\StructureLib::getById(self::STRUCTURE), [
			'legalName' => 'Structure du banc',
			'legalCity' => 'Clermont-Ferrand',
			'siret' => '00000005000017',
		]);

		$this->setClock(self::TODAY.' 10:00:00');
		$this->setVatSystem(\financialYear\FinancialYear::REEL_SIMPLIFIE);

	}

	public function tearDown(): void {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** La veille du changement garde l'ancien régime, le jour même suit le nouveau. */
	public function testTheDayOfTheChange(): void {

		foreach([[FALSE, VatChangeLib::EXCESS, 'sortie'], [TRUE, VatChangeLib::MISSING, 'entrée']] as [$hasVat, $direction, $case]) {

			$this->setHistory([self::CHANGE => $hasVat]);

			$this->createSaleAt('2026-09-30', $hasVat === FALSE);
			$eSaleDay = $this->createSaleAt(self::CHANGE, $hasVat === FALSE);
			$eSaleAfter = $this->createSaleAt('2026-10-02', $hasVat === FALSE);
			$this->createSaleAt('2026-10-02', $hasVat);

			$this->assertToCorrect([$direction => [VatChangeLib::FREE => [$eSaleDay, $eSaleAfter]]], $case);

			$this->cancelSales();

		}

	}

	/**
	 * Entrée puis sortie : chaque vente se lit sur le régime de sa date, et la liste ne montre qu'un sens à la fois. La copie
	 * d'une vente à laquelle il manque la TVA n'en prendrait plus : elle se corrige en comptabilité.
	 */
	public function testSuccessiveChanges(): void {

		$this->setHistory(['2026-03-01' => TRUE, '2026-09-01' => FALSE]);

		$this->createSaleAt('2026-02-10', FALSE);
		$this->createSaleAt('2026-02-10', TRUE);
		$eSaleMissing = $this->createSaleAt('2026-04-10', FALSE);
		$eSaleMissingInvoiced = $this->createSaleAt('2026-04-10', FALSE);
		$this->createOrdinaryInvoice($eSaleMissingInvoiced);
		$this->createSaleAt('2026-04-10', TRUE);
		$this->createSaleAt('2026-09-10', FALSE);
		$eSaleExcess = $this->createSaleAt('2026-09-10', TRUE);

		$this->assertToCorrect([
			VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSaleExcess]],
			VatChangeLib::MISSING => [VatChangeLib::ACCOUNTED => [$eSaleMissing, $eSaleMissingInvoiced]],
		], 'entrée puis sortie');

	}

	/** Le même choix redit à l'exercice suivant n'est pas un changement : le règlement se compare au premier. */
	public function testARepeatedChoiceIsOneChange(): void {

		$this->setHistory(['2026-05-01' => FALSE, self::CHANGE => FALSE]);

		$eSale = $this->createSaleAt('2026-10-10', TRUE);
		$this->pay($eSale, 20.0, '2026-06-15');

		$eSaleBefore = $this->createSaleAt('2026-10-10', TRUE);
		$this->pay($eSaleBefore, 20.0, '2026-04-15');

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'choix répété');

	}

	/** Une période sans régime renseigné ne compte rien, sans reprendre celui d'avant. */
	public function testAnUnknownRegimeCountsNothing(): void {

		$this->setHistory(['2026-02-01' => FALSE, '2026-06-01' => NULL]);

		$eSale = $this->createSaleAt('2026-05-31', TRUE);
		$this->createSaleAt('2026-06-01', TRUE);

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'régime non renseigné');

		$this->setHistory([]);
		$this->assertToCorrect([], 'aucun historique');

	}

	/** Un changement à venir n'annonce rien avant sa date : une copie faite ce jour-là garderait le régime d'avant. */
	public function testAChangeToComeWaitsForItsDate(): void {

		$this->setHistory(['2026-12-01' => FALSE]);

		$eSale = $this->createSaleAt('2026-12-10', TRUE, ['preparationStatus' => Sale::CONFIRMED]);

		$this->setClock('2026-11-30 10:00:00');
		$this->assertToCorrect([], 'la veille');

		$this->setClock('2026-12-01 10:00:00');
		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'le jour');

	}

	/** Un changement plus ancien que l'année précédente ne réclame aucune vente d'avant elle. */
	public function testTheYearBeforeTheLastIsClosed(): void {

		$this->setHistory(['2024-06-01' => FALSE]);

		$this->createSaleAt('2024-12-31', TRUE);
		$eSale = $this->createSaleAt('2025-01-01', TRUE);

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'changement de 2024 lu en 2026');

		// La marche dit la date du changement, et non celle depuis laquelle ses ventes sont comptées
		$eSalePaid = $this->createSaleAt('2025-01-02', TRUE);
		$this->pay($eSalePaid, 10.0, '2024-05-31');

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale], VatChangeLib::ACCOUNTED => [$eSalePaid]]], 'réglée en partie avant le changement de 2024');
		$this->assertTrue(in_array('Pour une vente réglée en partie avant le 01/06/2024, la TVA de ce que vous aviez déjà encaissé reste due.', $this->getShown('excess-accounted')), 'la date du changement de 2024');

	}

	public function testWhatIsNotToCorrect(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		$eSale = $this->createSaleAt('2026-10-05', TRUE);

		foreach([Sale::BASKET, Sale::EXPIRED, Sale::CANCELED] as $preparationStatus) {
			$this->set($this->createSaleAt('2026-10-05', TRUE), ['preparationStatus' => $preparationStatus]);
		}

		$this->set($this->createSaleAt('2026-10-05', TRUE), ['vatApplication' => Sale::EXTRACOM]);

		// Un redevable qui vend à 0 % n'a pas de TVA à retirer
		$this->set($this->createSaleAt('2026-10-05', TRUE), ['vat' => 0.0]);

		// La vente d'une autre structure
		$this->set($this->createSaleAt('2026-10-05', TRUE), ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F3])]);

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'sortie');

		// Chaque état où la vente se livrera ou l'est déjà
		foreach([Sale::DRAFT, Sale::CONFIRMED, Sale::SELLING, Sale::PREPARED, Sale::DELIVERED] as $preparationStatus) {
			$this->set($eSale, ['preparationStatus' => $preparationStatus]);
			$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'état '.$preparationStatus);
		}

	}

	/** Un avoir de tout le montant défait la vente. Celui d'une part garde l'ancienne TVA, et le reste passe par une écriture. */
	public function testACreditedSaleIsCorrected(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		foreach([Sale::INCLUDING, Sale::EXCLUDING] as $taxes) {

			$eSale = $this->createSaleAt('2026-10-05', TRUE, ['taxes' => $taxes], number: 2.0);

			$eSaleCredit = $this->createCreditNoteOf(SaleLib::getById($eSale['id']));
			$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::ACCOUNTED => [$eSale]]], 'avoir de la moitié, prix '.$taxes);

			$eSaleCreditOther = $this->createCreditNoteOf(SaleLib::getById($eSale['id']));
			$this->assertToCorrect([], 'avoir de tout, prix '.$taxes);

			foreach([$eSaleCredit, $eSaleCreditOther] as $e) {
				$this->set($e, ['preparationStatus' => Sale::CANCELED]);
			}

			$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'avoirs annulés, prix '.$taxes);

			$this->set($eSale, ['preparationStatus' => Sale::CANCELED]);

		}

	}

	/** Chaque sorte de vente a sa marche : sur la vente, par la facture ou en comptabilité. */
	public function testEachTypeOfSale(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		$eSaleFree = $this->createSaleAt('2026-10-05', TRUE);
		$this->pay($eSaleFree, 20.0, '2026-10-05');

		$eSaleInvoiced = $this->createSaleAt('2026-10-05', TRUE);
		$this->createOrdinaryInvoice($eSaleInvoiced);

		$eSaleDeposit = $this->createSaleAt('2026-10-05', TRUE);
		$eInvoiceDeposit = $this->createOrdinaryInvoice($this->createSaleAt('2026-09-05', TRUE));
		$this->setInvoice($eInvoiceDeposit, ['profile' => Invoice::DEPOSIT, 'depositSale' => $eSaleDeposit]);

		$accounted = [];

		// Une vente de caisse est dans son marché, que la liste d'habitude montre seul
		foreach([
			['profile' => Sale::SALE_MARKET],
			['profile' => Sale::PASS],
			['closed' => TRUE],
			['accountingHash' => 'vat-change-sale'],
		] as $properties) {

			$eSale = $this->createSaleAt('2026-10-05', TRUE);
			$this->set($eSale, $properties);

			$accounted[] = $eSale;

		}

		foreach([
			['cashStatus' => \payment\Payment::VALID],
			['accountingHash' => 'vat-change-pay'],
		] as $properties) {

			$eSale = $this->createSaleAt('2026-10-05', TRUE);
			$this->pay($eSale, 20.0, '2026-10-05');
			$this->setPayment($eSale, $properties);

			$accounted[] = $eSale;

		}

		$this->assertToCorrect([VatChangeLib::EXCESS => [
			VatChangeLib::FREE => [$eSaleFree],
			VatChangeLib::INVOICED => [$eSaleInvoiced],
			VatChangeLib::ACCOUNTED => array_merge([$eSaleDeposit], $accounted),
		]], 'sortie');

		// Une facture d'acompte annulée laisse la vente se corriger seule
		$this->setInvoice($eInvoiceDeposit, ['status' => Invoice::CANCELED]);

		$this->assertToCorrect([VatChangeLib::EXCESS => [
			VatChangeLib::FREE => [$eSaleFree, $eSaleDeposit],
			VatChangeLib::INVOICED => [$eSaleInvoiced],
			VatChangeLib::ACCOUNTED => $accounted,
		]], 'acompte annulé');

	}

	/**
	 * Le règlement passe de l'origine à la vente ou à la facture qui la remplace : celui que rien ne supprime envoie la vente en
	 * comptabilité. Le taux d'une vente sans facture se change sans toucher au règlement.
	 */
	public function testAPaymentThatCannotMove(): void {

		$method = fn(string $fqn) => \payment\Method::model()->select('id')->whereFqn($fqn)->whereStructure($this->eStructure)->get();

		$eMethodOnline = $method(\payment\MethodLib::ONLINE_CARD);
		$eMethodCard = $method(\payment\MethodLib::CARD);

		foreach([
			'à la main' => [[], TRUE],
			'encore modifiable' => [['updatable' => TRUE], TRUE],
			'verrouillé par la caisse' => [['locked' => TRUE], FALSE],
			'remboursé en ligne' => [['onlineRefunded' => TRUE], FALSE],
			'clos' => [['closed' => TRUE], FALSE],
			'encaissé par Stripe' => [['method' => $eMethodOnline, 'externalId' => 'pi_decor_'], FALSE],
			'encaissé par la page de Stripe' => [['method' => $eMethodOnline, 'onlineCheckoutId' => 'cs_decor_'], FALSE],
			'carte pointée par SumUp' => [['method' => $eMethodCard, 'externalId' => 'sumup-decor-'], FALSE],
			'carte après un refus en ligne' => [['method' => $eMethodCard, 'externalId' => 'pi_decor_', 'onlineCheckoutId' => 'cs_decor_'], TRUE],
		] as $case => [$properties, $isMovable]) {

			foreach([[FALSE, VatChangeLib::EXCESS], [TRUE, VatChangeLib::MISSING]] as [$hasVat, $direction]) {

				$this->setHistory([self::CHANGE => $hasVat]);

				$eSaleFree = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
				$eSaleInvoiced = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
				$eInvoice = $this->createOrdinaryInvoice($eSaleInvoiced);

				foreach([$eSaleFree, $eInvoice] as $e) {

					$this->pay($e, 20.0, '2026-10-05');

					// Un encaissement n'a qu'un règlement par identifiant
					if($properties !== []) {
						$this->setPayment($e, array_map(fn(mixed $value) => is_string($value) ? $value.uniqid() : $value, $properties));
					}

				}

				$ePayment = \payment\Payment::model()->select(\payment\Payment::getSelection())->whereInvoice($eInvoice)->get();
				$this->assertEquals($isMovable, $ePayment->acceptDelete(), 'décor : le panneau supprime un règlement '.$case);

				if($isMovable) {
					$expected = [VatChangeLib::FREE => [$eSaleFree], VatChangeLib::INVOICED => [$eSaleInvoiced]];
				} else if($direction === VatChangeLib::EXCESS) {
					$expected = [VatChangeLib::FREE => [$eSaleFree], VatChangeLib::ACCOUNTED => [$eSaleInvoiced]];
				} else {
					$expected = [VatChangeLib::ACCOUNTED => [$eSaleFree, $eSaleInvoiced]];
				}

				$this->assertToCorrect([$direction => $expected], $direction.', règlement '.$case);

				$this->cancelSales();

			}

		}

	}

	/**
	 * Un règlement par la cagnotte est clos dès qu'il est payé, son débit écrit (`\payment\PaymentLib::writeWallet()`) : il reste
	 * sur l'origine. Un marché garde ouvert le total de ses ventes réglées ainsi, et n'est pas compté, ses ventes l'étant une à une.
	 */
	public function testAPaymentByWallet(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET);

		foreach([[FALSE, VatChangeLib::EXCESS], [TRUE, VatChangeLib::MISSING]] as [$hasVat, $direction]) {

			$this->setHistory([self::CHANGE => $hasVat]);

			$eSaleFree = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
			$eSaleInvoiced = $this->createSaleAt('2026-10-05', $hasVat === FALSE);

			foreach([$eSaleFree, $eSaleInvoiced] as $eSale) {
				\payment\WalletLib::enable(CustomerLib::getById($eSale['customer']['id']), 50.0);
			}

			foreach([$eSaleFree, $this->createOrdinaryInvoice($eSaleInvoiced)] as $e) {

				$this->pay($e, 20.0, '2026-10-05', updatable: TRUE, eMethod: $eMethod);

				$this->assertEquals([TRUE, FALSE], \payment\PaymentTransactionLib::getAll($e)->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['closed'], $ePayment->acceptDelete()])[0], $direction.' : le règlement est clos et ne se supprime pas');

			}

			$this->set($this->createSaleAt('2026-10-05', $hasVat === FALSE), ['profile' => Sale::MARKET]);

			$this->assertToCorrect([$direction => ($direction === VatChangeLib::EXCESS) ?
				[VatChangeLib::FREE => [$eSaleFree], VatChangeLib::ACCOUNTED => [$eSaleInvoiced]] :
				[VatChangeLib::ACCOUNTED => [$eSaleFree, $eSaleInvoiced]]], $direction.', réglées par la cagnotte');

			$this->cancelSales();

		}

	}

	/**
	 * Les règlements d'une facture électronique payée ne s'ouvrent plus : celui de l'origine ne passe pas sur la nouvelle.
	 */
	public function testAPaidElectronicInvoice(): void {

		foreach([[FALSE, VatChangeLib::EXCESS], [TRUE, VatChangeLib::MISSING]] as [$hasVat, $direction]) {

			$this->setHistory([self::CHANGE => $hasVat]);

			$eSale = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
			$eInvoicing = $this->send($this->createOrdinaryInvoice($eSale));

			$this->assertTrue($eInvoicing->acceptUpdatePayment(), 'décor : le règlement d\'une facture électronique à payer se note');
			$this->assertToCorrect([$direction => [VatChangeLib::INVOICED => [$eSale]]], $direction.', électronique à payer');

			$this->playPayment($eInvoicing, $direction.', électronique');

			$this->assertFalse(\invoicing\InvoicingLib::getById($eInvoicing['id'])->acceptUpdatePayment(), 'décor : celui d\'une facture électronique payée ne s\'ouvre plus');
			$this->assertToCorrect([$direction => [VatChangeLib::ACCOUNTED => [$eSale]]], $direction.', électronique payée');

			$this->cancelSales();

		}

	}

	/**
	 * Une facture dont une vente ne se corrige pas avec les autres : les règlements et les copies suivent la facture entière,
	 * qui se corrige en comptabilité.
	 */
	public function testAnInvoiceThatMixesSales(): void {

		foreach([[FALSE, VatChangeLib::EXCESS], [TRUE, VatChangeLib::MISSING]] as [$hasVat, $direction]) {

			$this->setHistory(['2026-10-15' => $hasVat]);

			$eSaleBefore = $this->createSaleAt('2026-10-10', $hasVat === FALSE);
			$eSale = $this->createSaleAt('2026-10-20', $hasVat === FALSE);
			$this->playInvoice([$eSaleBefore, $eSale], $direction);

			$this->assertToCorrect([$direction => [VatChangeLib::ACCOUNTED => [$eSale]]], $direction.', une vente d\'avant le changement sur la même facture');

			$this->cancelSales();

		}

	}

	/** La copie et l'avoir gardent la ligne d'un produit supprimé depuis : la vente suit la marche des autres. */
	public function testADeletedProduct(): void {

		foreach(self::INVOICED_DIRECTIONS as [$hasVat, $direction]) {

			$this->setHistory([self::CHANGE => $hasVat]);

			$eProduct = $this->createProduct('Mâche du banc');

			$eSale = $this->createSaleAt('2026-10-05', $hasVat === FALSE, eProduct: $eProduct);
			$this->createItem($eSale, unitPrice: 4.5);
			$this->createOrdinaryInvoice(SaleLib::getById($eSale['id']));

			$this->assertEquals(1, \product\Product::model()->whereId($eProduct['id'])->update(['status' => \product\Product::DELETED]), 'décor : le produit est supprimé');
			$this->assertToCorrect([$direction => [VatChangeLib::INVOICED => [$eSale]]], $direction.', produit supprimé');

			$eInvoiceNew = $this->playInvoice([$this->playDuplicate($eSale, $direction)], $direction.', la copie');
			$eInvoiceCredit = $this->playInvoice([$this->playCreditNote($eSale, $direction)], $direction.', l\'avoir');

			$this->assertEquals([24.5, -24.5], [$eInvoiceNew['priceIncludingVat'], $eInvoiceCredit['priceIncludingVat']], $direction.', produit supprimé : la copie et l\'avoir ont toute la vente');
			$this->assertToCorrect([], $direction.', produit supprimé : corrigée');

			$this->cancelSales();

		}

	}

	/**
	 * La facture importée sans son règlement se corrige par un avoir et une copie, que la comptabilité importe ensuite. Son
	 * règlement importé, lui, y garde l'ancienne TVA : la vente se corrige par une écriture.
	 */
	public function testAnInvoicedSaleAlreadyImported(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		$eSale = $this->createSaleAt('2026-10-05', TRUE);
		$eSaleImported = $this->createSaleAt('2026-10-05', TRUE);

		$this->createOrdinaryInvoice($eSale);
		$eInvoiceImported = $this->createOrdinaryInvoice($eSaleImported);
		$this->pay($eInvoiceImported, 20.0, '2026-10-05');

		$sentence = 'Si la vente est déjà intégrée en comptabilité, vérifiez ensuite la TVA des écritures de la vente, de l\'avoir et de la nouvelle facture.';

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::INVOICED => [$eSale, $eSaleImported]]], 'aucune importée');
		$this->assertFalse(in_array($sentence, $this->getShown('excess-invoiced')), 'aucune importée : la phrase est absente');

		$this->setInvoice($eInvoiceImported, ['accountingHash' => 'vat-change-invoice']);

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::INVOICED => [$eSale, $eSaleImported]]], 'une facture importée');
		$this->assertTrue(in_array($sentence, $this->getShown('excess-invoiced')), 'une facture importée : la phrase est affichée');

		$this->setPayment($eInvoiceImported, ['accountingHash' => 'vat-change-payment']);

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::INVOICED => [$eSale], VatChangeLib::ACCOUNTED => [$eSaleImported]]], 'le règlement importé');
		$this->assertFalse(str_contains($this->renderPaymentPanel($eInvoiceImported), 'payment-update-delete'), 'le règlement importé n\'a pas de bouton « Supprimer »');

	}

	/**
	 * Ce qui a été réglé avant le changement garde l'ancien régime à la sortie, et à l'entrée au seul régime simplifié agricole.
	 * Depuis la franchise en base, la vente livrée après l'entrée est taxée en entier, acomptes compris. Quand le régime n'est
	 * pas connu, la vente est comptée et la phrase du régime agricole l'accompagne.
	 */
	public function testWhatWasPaidBefore(): void {

		$sentences = [
			'sortie' => 'Pour une vente réglée en partie avant le 01/10/2026, la TVA de ce que vous aviez déjà encaissé reste due.',
			'entrée agricole' => 'Pour une vente réglée en partie avant le 01/10/2026, la TVA n\'est pas due sur ce que vous aviez déjà encaissé.',
			'régime inconnu' => 'Si vous êtes au régime simplifié de l\'agriculture, la TVA n\'est pas due sur ce que vous avez encaissé avant le 01/10/2026. Dans ce cas, ne corrigez pas une vente réglée en entier avant cette date.',
			'régime inconnu, en partie' => 'Si vous êtes au régime simplifié de l\'agriculture, la TVA n\'est pas due sur ce que vous avez encaissé avant le 01/10/2026.',
		];

		foreach([
			'sortie, réel normal' => [FALSE, \financialYear\FinancialYear::REEL_NORMAL, 'sortie'],
			'sortie, régime agricole' => [FALSE, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 'sortie'],
			'sortie, sans exercice' => [FALSE, NULL, 'sortie'],
			'entrée, régime agricole' => [TRUE, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 'entrée agricole'],
			'entrée, réel normal' => [TRUE, \financialYear\FinancialYear::REEL_NORMAL, NULL],
			'entrée, sans exercice' => [TRUE, NULL, 'régime inconnu'],
		] as $case => [$hasVat, $vatSystem, $sentence]) {

			$this->setHistory([self::CHANGE => $hasVat]);
			$this->setVatSystem($vatSystem);

			$direction = $hasVat ? VatChangeLib::MISSING : VatChangeLib::EXCESS;
			$sales = [];

			foreach(['jamais réglée' => [], 'réglée le jour' => [[60.0, self::CHANGE]]] as $name => $payments) {
				$sales[$name] = $this->createSalePaid($hasVat === FALSE, $payments);
			}

			if($hasVat === FALSE) {
				$this->assertEquals(3.13, $sales['jamais réglée']['vat'], 'décor : la TVA de 60 € à 5,5 %');
			}

			$this->assertToCorrect([$direction => [VatChangeLib::FREE => array_values($sales)]], $case.', rien avant');
			$this->assertEquals([], array_intersect($sentences, $this->getShown($direction.'-'.VatChangeLib::FREE)), $case.' : aucune phrase sans règlement d\'avant');

			foreach(['réglée la veille' => [[60.0, '2026-09-30']], 'en partie la veille' => [[20.0, '2026-09-30']], 'en deux fois' => [[20.0, '2026-09-30'], [40.0, '2026-10-05']]] as $name => $payments) {
				$sales[$name] = $this->createSalePaid($hasVat === FALSE, $payments);
			}

			foreach(['facture réglée la veille' => 60.0, 'facture réglée en partie la veille' => 20.0] as $name => $amount) {
				$sales[$name] = $this->createSalePaid($hasVat === FALSE, []);
				$this->pay($this->createOrdinaryInvoice($sales[$name]), $amount, '2026-09-30');
			}

			$expected = match($sentence) {
				'sortie', 'entrée agricole' => [
					VatChangeLib::FREE => [$sales['jamais réglée'], $sales['réglée le jour']],
					VatChangeLib::ACCOUNTED => [$sales['en partie la veille'], $sales['en deux fois'], $sales['facture réglée en partie la veille']],
				],
				'régime inconnu' => [
					VatChangeLib::FREE => [$sales['jamais réglée'], $sales['réglée la veille'], $sales['réglée le jour']],
					VatChangeLib::INVOICED => [$sales['facture réglée la veille']],
					VatChangeLib::ACCOUNTED => [$sales['en partie la veille'], $sales['en deux fois'], $sales['facture réglée en partie la veille']],
				],
				NULL => [
					VatChangeLib::FREE => [$sales['jamais réglée'], $sales['réglée la veille'], $sales['réglée le jour'], $sales['en partie la veille'], $sales['en deux fois']],
					VatChangeLib::INVOICED => [$sales['facture réglée la veille'], $sales['facture réglée en partie la veille']],
				],
			};

			$this->assertToCorrect([$direction => $expected], $case);

			foreach(array_keys($expected) as $type) {

				if($sentence === 'régime inconnu') {
					// Une vente à corriger en comptabilité n'a reçu qu'une partie de son prix avant le changement
					$shown = [($type === VatChangeLib::ACCOUNTED) ? 'régime inconnu, en partie' : 'régime inconnu'];
				} else {
					// À la sortie et au régime agricole, une vente sans écriture à passer n'a rien reçu avant le changement
					$shown = ($sentence !== NULL and $type === VatChangeLib::ACCOUNTED) ? [$sentence] : [];
				}

				$this->assertEquals($shown, array_keys(array_intersect($sentences, $this->getShown($direction.'-'.$type))), $case.' : la phrase, '.$type);

			}

			$this->cancelSales();

		}

	}

	/**
	 * Deux sorties : chacune a son bloc, ses nombres et ses liens, et la phrase d'une vente réglée en partie avant l'une dit la
	 * date de celle-là.
	 */
	public function testTwoChangesOfTheSameDirection(): void {

		$getSentences = fn(string $correction) => array_values(array_filter($this->getShown($correction), fn(string $text) => str_contains($text, 'réglée en partie')));
		$getSentence = fn(string $date) => 'Pour une vente réglée en partie avant le '.$date.', la TVA de ce que vous aviez déjà encaissé reste due.';

		$this->setHistory(['2025-03-01' => FALSE, '2025-10-01' => TRUE, '2026-03-01' => FALSE]);

		$eSaleOlder = $this->createSaleAt('2025-04-05', TRUE);
		$this->pay($eSaleOlder, 10.0, '2025-02-10');

		$eSaleClosed = $this->createSaleAt('2026-04-05', TRUE);
		$this->set($eSaleClosed, ['closed' => TRUE]);

		$this->assertCorrections(['excess-accounted-2025-03-01' => [$eSaleOlder], 'excess-accounted-2026-03-01' => [$eSaleClosed]], 'une vente chacune');
		$this->assertEquals([$getSentence('01/03/2025')], $getSentences('excess-accounted-2025-03-01'), 'réglée en partie avant la première sortie');
		$this->assertEquals([], $getSentences('excess-accounted-2026-03-01'), 'rien de réglé avant la seconde');

		$eSaleRecent = $this->createSaleAt('2026-04-06', TRUE);
		$this->pay($eSaleRecent, 10.0, '2026-02-10');
		$eSaleFree = $this->createSaleAt('2025-04-06', TRUE);

		$this->assertCorrections([
			'excess-free-2025-03-01' => [$eSaleFree],
			'excess-accounted-2025-03-01' => [$eSaleOlder],
			'excess-accounted-2026-03-01' => [$eSaleClosed, $eSaleRecent],
		], 'deux ventes chacune');

		$this->assertEquals([$getSentence('01/03/2025')], $getSentences('excess-accounted-2025-03-01'), 'la première sortie dit toujours sa date');
		$this->assertEquals([$getSentence('01/03/2026')], $getSentences('excess-accounted-2026-03-01'), 'la seconde dit la sienne');

		$this->assertEquals([
			'Vous n\'êtes plus redevable de la TVA depuis le 01/03/2026',
			'2 ventes datées du 01/03/2026 ou après ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable. Corrigez la TVA de ces ventes pour être en accord avec votre situation à la date de chaque vente.',
			'2 ventes à corriger en comptabilité Voir ces ventes',
			'Vous n\'étiez pas redevable de la TVA du 01/03/2025 au 30/09/2025',
			'2 ventes de cette période ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable. Corrigez la TVA de ces ventes pour être en accord avec votre situation à la date de chaque vente.',
			'1 vente sans facture Voir cette vente',
			'1 vente à corriger en comptabilité Voir cette vente',
		], $this->readBlocks(), 'un bloc par sortie, la plus récente d\'abord');

	}

	/**
	 * Les ventes d'un changement cessent d'être signalées sur les deux écrans, celles de l'autre restent, et aucune vente ne
	 * change. Une vente créée après la demande est signalée, seule, dans le nombre, dans le bloc et dans la liste.
	 */
	public function testIgnoringTheSalesOfAChange(): void {

		$this->setHistory(['2026-03-01' => FALSE, self::CHANGE => TRUE]);

		$eSaleExcess = $this->createSaleAt('2026-04-05', TRUE);
		$eSaleExcessClosed = $this->createSaleAt('2026-04-06', TRUE);
		$this->set($eSaleExcessClosed, ['closed' => TRUE]);
		$eSaleMissing = $this->createSaleAt('2026-10-05', FALSE);

		$sales = $this->readSales();

		$this->assertEquals([
			[self::CHANGE, 'Ne plus signaler cette vente', 'Ne plus signaler cette vente ? Sa TVA ne change pas. Ce choix vaut pour tous les membres de votre structure, et vous ne pourrez pas l\'annuler.'],
			['2026-03-01', 'Ne plus signaler ces ventes', 'Ne plus signaler ces ventes ? Leur TVA ne change pas. Ce choix vaut pour tous les membres de votre structure, et vous ne pourrez pas l\'annuler.'],
		], $this->getIgnoreButtons(), 'un bouton par bloc');

		$input = $this->getIgnoreInput('2026-03-01');
		$this->assertEquals('Ces ventes ne vous seront plus signalées.', $this->ignore($input, 'les deux ventes de mars'));

		$this->assertCorrections(['missing-free-'.self::CHANGE => [$eSaleMissing]], 'deux ventes ignorées');
		$this->assertEquals([[self::CHANGE], [self::CHANGE]], $this->getShownChanges(), 'les deux écrans n\'ont plus que l\'autre changement');
		$this->assertEquals($sales, $this->readSales(), 'aucune vente n\'a changé');

		$ignoredAt = $this->getIgnoredAt()['2026-03-01'];

		$this->assertEquals(['2026-03-01' => $ignoredAt, self::CHANGE => NULL], $this->getIgnoredAt(), 'seul ce changement est marqué');

		// Le même envoi d'un écran resté ouvert
		$this->assertEquals('Ces ventes ne vous seront plus signalées.', $this->ignore($input, 'un second envoi'));
		$this->assertEquals($ignoredAt, $this->getIgnoredAt()['2026-03-01'], 'un second envoi n\'écrit rien quand il ne reste aucune vente à signaler');

		$this->assertEquals('Cette vente ne vous sera plus signalée.', $this->ignore($this->getIgnoreInput(self::CHANGE), 'la vente d\'octobre'));
		$this->assertCorrections([], 'tout est ignoré');
		$this->assertEquals([[], []], $this->getShownChanges(), 'plus aucun bloc');

		$eSaleNew = $this->createSaleAt('2026-05-05', TRUE);
		$this->set($eSaleNew, ['createdAt' => $this->getAfter($ignoredAt)]);
		$this->assertCorrections(['excess-free-2026-03-01' => [$eSaleNew]], 'une vente créée après');
		$this->assertEquals(['2026-03-01', '2026-03-01'], array_merge(...$this->getShownChanges()), 'elle revient sur les deux écrans');
		$this->assertEquals('1 vente sans facture Voir cette vente', $this->readBlocks()[2], 'le bloc ne compte qu\'elle');
		$this->assertEquals(self::CHANGED, $this->ignore($input, 'le premier écran, une vente de plus tard'));
		$this->assertEquals($ignoredAt, $this->getIgnoredAt()['2026-03-01'], 'la vente que cet écran n\'a pas montrée reste signalée');

		// Un changement qu'on s'apprête à faire annonce toutes ses ventes, celles que la structure a ignorées comprises
		$this->assertTrue(str_contains($this->weigh(['value' => '0', 'effectiveAt' => '2026-04-01']), '3 ventes datées du 01/04/2026 ou après auront de la TVA en trop.'), 'le même changement refait les compte toutes');

		$this->set($eSaleNew, ['createdAt' => $ignoredAt]);
		$this->assertCorrections([], 'une vente créée à la seconde de la demande');

	}

	/** Une vente ignorée n'envoie pas en comptabilité celle qui partage sa facture et qui a été créée après. */
	public function testAnIgnoredSaleOnTheInvoiceOfANewOne(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		$eSale = $this->createSaleAt('2026-10-05', TRUE);
		$this->ignore($this->getIgnoreInput(self::CHANGE), 'la vente ignorée');

		$eSaleNew = $this->createSaleAt('2026-10-06', TRUE);
		$this->set($eSaleNew, ['createdAt' => $this->getAfter($this->getIgnoredAt()[self::CHANGE])]);

		$this->playInvoice([$eSale, $eSaleNew], 'les deux ventes');

		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::INVOICED => [$eSaleNew]]], 'une facture, une vente ignorée et une neuve');

	}

	/**
	 * Annuler le changement suivant allonge la période : ses ventes, que la structure n'avait pas sous les yeux, sont signalées,
	 * et avec elles celles qu'elle avait ignorées.
	 */
	public function testALongerPeriodSignalsItsSales(): void {

		$this->setHistory(['2026-01-01' => TRUE, '2026-03-01' => FALSE, self::CHANGE => TRUE]);

		$eSale = $this->createSaleAt('2026-04-05', TRUE);
		$eSaleAfter = $this->createSaleAt('2026-10-05', TRUE);

		$this->ignore($this->getIgnoreInput('2026-03-01'), 'la vente d\'avril');
		$this->assertCorrections([], 'la vente d\'avril est ignorée, celle d\'octobre est juste');

		$this->play('structure/configuration', 'doDeleteVatHistory', ['id' => (string)$this->eStructure['id'], 'field' => 'hasVat', 'date' => self::CHANGE], 'retour à la redevabilité annulé');

		$this->assertCorrections(['excess-free-2026-03-01' => [$eSale, $eSaleAfter]], 'la période va jusqu\'à aujourd\'hui');

	}

	/** Un écran resté ouvert ne marque rien quand le sens ou le nombre de ses ventes a changé depuis, et le dit. */
	public function testIgnoringFromAnOutdatedScreen(): void {

		foreach([
			'une vente créée' => fn() => $this->createSaleAt('2026-05-05', TRUE),
			'une vente annulée' => fn(Sale $eSale) => $this->set($eSale, ['preparationStatus' => Sale::CANCELED]),
			'la période allongée jusqu\'à la vente d\'octobre' => fn() => $this->play('structure/configuration', 'doDeleteVatHistory', ['id' => (string)$this->eStructure['id'], 'field' => 'hasVat', 'date' => self::CHANGE], 'retour à la redevabilité annulé'),
			'le changement déplacé d\'un jour' => fn() => \structure\ConfigurationHistoryLib::move($this->eStructure, 'hasVat', '2026-03-01', '2026-03-02'),
			// Autant de ventes sans TVA que de ventes qui en avaient en trop : seul le sens les distingue
			'le sens inversé à la même date' => fn() => \structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, '2026-03-01'),
			'le sens inversé, et ces ventes ignorées' => function(): void {
				\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, '2026-03-01');
				\structure\ConfigurationLib::forget($this->eStructure);
				$this->ignore($this->getIgnoreInput('2026-03-01'), 'les ventes sans TVA');
			},
		] as $case => $change) {

			$this->setHistory(['2026-03-01' => FALSE, self::CHANGE => TRUE]);

			$eSale = $this->createSaleAt('2026-04-05', TRUE);
			$this->createSaleAt('2026-04-06', TRUE);
			$this->createSaleAt('2026-04-05', FALSE);
			$this->createSaleAt('2026-04-06', FALSE);
			$this->createSaleAt('2026-10-05', TRUE);

			$input = $this->getIgnoreInput('2026-03-01');

			$change($eSale);
			\structure\ConfigurationLib::forget($this->eStructure);

			$ignoredAt = $this->getIgnoredAt();
			$blocks = $this->readBlocks();

			$this->assertEquals(self::CHANGED, $this->ignore($input, $case), $case.' : le message');
			$this->assertEquals($ignoredAt, $this->getIgnoredAt(), $case.' : rien n\'est écrit');
			$this->assertEquals($blocks, $this->readBlocks(), $case.' : les mêmes ventes restent signalées');

			$this->cancelSales();

		}

	}

	/** Un changement déplacé, quand un autre du même sens est déjà ignoré : l'écran d'avant n'annonce pas que c'est fait. */
	public function testIgnoringAMovedChangeNextToAnIgnoredOne(): void {

		$this->setHistory(['2025-03-01' => FALSE, '2025-10-01' => TRUE, '2026-03-01' => FALSE]);
		$this->createSaleAt('2025-04-05', TRUE);
		$eSale = $this->createSaleAt('2026-04-05', TRUE);

		$input = $this->getIgnoreInput('2026-03-01');
		$this->ignore($this->getIgnoreInput('2025-03-01'), 'la vente de 2025');

		\structure\ConfigurationHistoryLib::move($this->eStructure, 'hasVat', '2026-03-01', '2026-03-02');
		\structure\ConfigurationLib::forget($this->eStructure);

		$this->assertEquals(self::CHANGED, $this->ignore($input, 'l\'écran d\'avant le déplacement'), 'le message');
		$this->assertCorrections(['excess-free-2026-03-02' => [$eSale]], 'la vente reste signalée');

	}

	/**
	 * Un premier changement pose dans l'historique la situation d'avant lui (`ConfigurationHistoryLib::putOrigin()`) : le
	 * changement compte les ventes qu'il compterait sans elle, et le bloc dit ce que la structure était avant.
	 */
	public function testAFirstChangeWithTheSituationBefore(): void {

		foreach([
			'sortie' => [FALSE, 'excess-free-'],
			'entrée' => [TRUE, 'missing-free-'],
		] as $case => [$hasVat, $correction]) {

			$this->setHistory(['2026-03-01' => $hasVat]);

			// Avant la date, selon la situation d'avant ; après, une vente à corriger et une juste
			$this->createSaleAt('2026-02-28', $hasVat === FALSE);
			$eSale = $this->createSaleAt('2026-04-05', $hasVat === FALSE);
			$this->createSaleAt('2026-04-06', $hasVat);

			$this->assertCorrections([$correction.'2026-03-01' => [$eSale]], $case.', le changement seul');

			$this->setHistory([]);
			\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVat === FALSE);
			\structure\ConfigurationLib::forget($this->eStructure);

			$_POST = ['hasVat' => $hasVat ? '1' : '0', 'hasVatEffectiveAt' => '2026-03-01'];
			$eConfiguration = \structure\ConfigurationLib::readByStructure($this->eStructure);
			$eConfiguration->build(['hasVat'], $_POST);
			\structure\ConfigurationLib::update($eConfiguration, ['hasVat']);
			\structure\ConfigurationLib::forget($this->eStructure);

			$dates = array_keys($this->getIgnoredAt());
			$this->assertEquals([2, '2026-03-01'], [count($dates), $dates[1] ?? NULL], $case.' : la situation d\'avant est posée');

			$this->assertCorrections([$correction.'2026-03-01' => [$eSale]], $case.', la situation d\'avant posée');
			$this->assertEquals($hasVat === FALSE, VatChangeLib::getToCorrect($this->eStructure)['2026-03-01']['hasVatBefore'], $case.' : ce que la structure était avant');

			$this->ignore($this->getIgnoreInput('2026-03-01'), $case);
			$this->assertEquals([TRUE, FALSE], array_map(is_null(...), array_values($this->getIgnoredAt())), $case.' : seul le changement est marqué');
			$this->assertCorrections([], $case.', ignorée');

			// Le changement refait à la même date signale de nouveau la vente, sans poser une autre situation d'avant
			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, '2026-03-01');
			\structure\ConfigurationLib::forget($this->eStructure);

			$this->assertEquals(array_fill_keys($dates, NULL), $this->getIgnoredAt(), $case.' : la marque est retirée');
			$this->assertCorrections([$correction.'2026-03-01' => [$eSale]], $case.', refaite');

			$this->cancelSales();

		}

	}

	/** Le premier et le dernier jour de périodes qui se suivent : chaque vente est comptée dans la sienne. */
	public function testTheEdgesOfPeriods(): void {

		$this->setHistory(['2025-06-01' => FALSE, '2025-10-01' => TRUE, '2026-03-01' => FALSE, self::CHANGE => TRUE]);

		$expected = [];

		foreach([
			'excess-free-2025-06-01' => ['2025-06-01', '2025-09-30', TRUE],
			'missing-free-2025-10-01' => ['2025-10-01', '2026-02-28', FALSE],
			'excess-free-2026-03-01' => ['2026-03-01', '2026-09-30', TRUE],
			'missing-free-'.self::CHANGE => [self::CHANGE, '2026-11-16', FALSE],
		] as $correction => [$first, $last, $hasVat]) {

			$expected[$correction] = [$this->createSaleAt($first, $hasVat), $this->createSaleAt($last, $hasVat)];

			// Les mêmes jours, avec la TVA de la période : justes
			$this->createSaleAt($first, $hasVat === FALSE);
			$this->createSaleAt($last, $hasVat === FALSE);

		}

		$this->assertCorrections($expected, 'premier et dernier jour');

	}

	/** Deux entrées, chacune au régime de TVA de son exercice : la vente réglée avant n'est écartée qu'au régime agricole. */
	public function testTwoEntriesUnderTwoSystems(): void {

		foreach([
			'agricole puis réel' => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::REEL_SIMPLIFIE, '2026'],
			'réel puis agricole' => [\financialYear\FinancialYear::REEL_SIMPLIFIE, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, '2025'],
			'inconnu puis agricole' => [NULL, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, '2025'],
		] as $case => [$vatSystem2025, $vatSystem2026, $yearCounted]) {

			$this->setVatSystem($vatSystem2026, $vatSystem2025);
			$this->setHistory(['2025-03-01' => TRUE, '2025-10-01' => FALSE, '2026-03-01' => TRUE]);

			$sales = [];

			foreach(['2025', '2026'] as $year) {
				$sales[$year] = $this->createSaleAt($year.'-04-05', FALSE);
				$this->pay($sales[$year], 20.0, $year.'-02-10');
			}

			$this->assertCorrections(['missing-free-'.$yearCounted.'-03-01' => [$sales[$yearCounted]]], $case);

			$this->cancelSales();

		}

	}

	/** Une date qui n'ouvre aucun changement signalé ne marque rien, qu'elle soit fausse, à venir ou celle d'un choix répété. */
	public function testIgnoringAnUnknownChange(): void {

		$this->setHistory(['2026-03-01' => FALSE, '2026-06-01' => FALSE, '2027-01-01' => TRUE]);
		$eSale = $this->createSaleAt('2026-07-05', TRUE);

		$input = $this->getIgnoreInput('2026-03-01');

		foreach([
			'sans date' => ['date' => NULL],
			'date illisible' => ['date' => 'demain'],
			'tableau' => ['date' => ['2026-03-01']],
			'sans sens' => ['direction' => NULL],
			'sens inconnu' => ['direction' => 'autre'],
		] as $case => $changed) {
			$thrown = $this->replayPage('structure/configuration', 'doIgnoreVatSales', 'POST', \user\ConnectionLib::getOnline(), array_filter($changed + $input, fn(mixed $value) => $value !== NULL));
			$this->assertTrue($thrown instanceof \NotExistsAction, $case.' : '.$this->describeThrown($thrown));
		}

		foreach([
			'sans nombre' => ['number' => ''],
			'date sans changement' => ['date' => '2026-03-02'],
			'choix répété' => ['date' => '2026-06-01'],
			'changement à venir' => ['date' => '2027-01-01', 'direction' => VatChangeLib::MISSING],
		] as $case => $changed) {
			$this->assertEquals(self::CHANGED, $this->ignore($changed + $input, $case), $case);
		}

		$this->assertEquals(['2026-03-01' => NULL, '2026-06-01' => NULL, '2027-01-01' => NULL], $this->getIgnoredAt(), 'rien n\'est marqué');
		$this->assertCorrections(['excess-free-2026-03-01' => [$eSale]], 'la vente reste signalée');

		// L'entrée qui ouvre la période, et non le choix qui la répète
		$this->ignore($input, 'le changement que le choix de juin répète');
		$this->assertCorrections([], 'le choix répété n\'empêche pas la demande');

	}

	/** Qui vend sans gérer la structure lit le bloc sur la liste, sans le bouton, et son envoi est refusé. */
	public function testOnlyWhoManagesIgnores(): void {

		$this->setHistory([self::CHANGE => FALSE]);
		$eSale = $this->createSaleAt('2026-10-05', TRUE);

		$eUserAdmin = \user\ConnectionLib::getOnline();
		$this->assertEquals([self::CHANGE], array_column($this->getIgnoreButtons('selling/index', '/ferme/{id}/ventes'), 0), 'un administrateur a le bouton sur la liste');
		$input = $this->getIgnoreInput(self::CHANGE);

		\user\ConnectionLib::setOnline($this->createSeller());

		try {

			$this->assertEquals([self::CHANGE], array_keys($this->open('selling/index', '/ferme/{id}/ventes', [])->vatToCorrect), 'un vendeur lit le bloc');
			$this->assertEquals([], $this->getIgnoreButtons('selling/index', '/ferme/{id}/ventes'), 'un vendeur n\'a pas le bouton');

			$thrown = $this->replayPage('structure/configuration', 'doIgnoreVatSales', 'POST', \user\ConnectionLib::getOnline(), $input);
			$this->assertTrue($thrown instanceof \NotAllowedAction, 'son envoi : '.$this->describeThrown($thrown));

		} finally {
			\user\ConnectionLib::setOnline($eUserAdmin);
			\structure\MemberLib::clearCache();
		}

		$this->assertEquals([self::CHANGE => NULL], $this->getIgnoredAt(), 'rien n\'est marqué');
		$this->assertCorrections(['excess-free-'.self::CHANGE => [$eSale]], 'la vente reste signalée');

	}

	/**
	 * Le bloc dit ce qui a changé, depuis quand et pourquoi ces ventes sont à corriger. Sans redevabilité connue avant lui, le
	 * titre ne date aucun changement. Un régime terminé se dit au passé.
	 */
	public function testWhatABlockSays(): void {

		$correctOne = ' Corrigez la TVA de cette vente pour être en accord avec votre situation à la date de la vente.';
		$correctAll = ' Corrigez la TVA de ces ventes pour être en accord avec votre situation à la date de chaque vente.';

		foreach([
			'sortie' => [
				['2026-01-01' => TRUE, self::CHANGE => FALSE], '2026-10-05',
				'Vous n\'êtes plus redevable de la TVA depuis le 01/10/2026',
				'1 vente datée du 01/10/2026 ou après a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes datées du 01/10/2026 ou après ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			'entrée' => [
				['2026-01-01' => FALSE, self::CHANGE => TRUE], '2026-10-05',
				'Vous êtes redevable de la TVA depuis le 01/10/2026',
				'La TVA manque sur 1 vente datée du 01/10/2026 ou après, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable.',
				'La TVA manque sur 2 ventes datées du 01/10/2026 ou après, parce que ces ventes ont été enregistrées comme si vous n\'étiez pas redevable.',
			],
			'non redevable, période finie' => [
				['2026-01-01' => TRUE, '2026-03-01' => FALSE, '2026-06-01' => TRUE], '2026-04-05',
				'Vous n\'étiez pas redevable de la TVA du 01/03/2026 au 31/05/2026',
				'1 vente de cette période a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes de cette période ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			'redevable, période finie' => [
				['2026-01-01' => FALSE, '2026-03-01' => TRUE, '2026-06-01' => FALSE], '2026-04-05',
				'Vous étiez redevable de la TVA du 01/03/2026 au 31/05/2026',
				'La TVA manque sur 1 vente de cette période, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable.',
				'La TVA manque sur 2 ventes de cette période, parce que ces ventes ont été enregistrées comme si vous n\'étiez pas redevable.',
			],
			'non redevable, rien avant' => [
				[self::CHANGE => FALSE], '2026-10-05',
				'Vous n\'êtes pas redevable de la TVA',
				'1 vente datée du 01/10/2026 ou après a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes datées du 01/10/2026 ou après ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			'redevable, rien avant' => [
				[self::CHANGE => TRUE], '2026-10-05',
				'Vous êtes redevable de la TVA',
				'La TVA manque sur 1 vente datée du 01/10/2026 ou après, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable.',
				'La TVA manque sur 2 ventes datées du 01/10/2026 ou après, parce que ces ventes ont été enregistrées comme si vous n\'étiez pas redevable.',
			],
			'non redevable, non renseigné avant' => [
				['2026-01-01' => TRUE, '2026-06-01' => NULL, self::CHANGE => FALSE], '2026-10-05',
				'Vous n\'êtes pas redevable de la TVA',
				'1 vente datée du 01/10/2026 ou après a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes datées du 01/10/2026 ou après ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			// Un changement est déjà prévu : le régime vaut encore aujourd'hui, et son dernier jour compris
			'sortie, entrée à venir' => [
				['2026-01-01' => TRUE, self::CHANGE => FALSE, '2027-01-01' => TRUE], '2026-10-05',
				'Vous n\'êtes plus redevable de la TVA depuis le 01/10/2026',
				'1 vente datée du 01/10/2026 ou après a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes datées du 01/10/2026 ou après ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			'entrée, dernier jour' => [
				['2026-01-01' => FALSE, self::CHANGE => TRUE, '2026-11-17' => FALSE], '2026-10-05',
				'Vous êtes redevable de la TVA depuis le 01/10/2026',
				'La TVA manque sur 1 vente datée du 01/10/2026 ou après, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable.',
				'La TVA manque sur 2 ventes datées du 01/10/2026 ou après, parce que ces ventes ont été enregistrées comme si vous n\'étiez pas redevable.',
			],
			'entrée, lendemain du dernier jour' => [
				['2026-01-01' => FALSE, self::CHANGE => TRUE, '2026-11-16' => FALSE], '2026-10-05',
				'Vous étiez redevable de la TVA du 01/10/2026 au 15/11/2026',
				'La TVA manque sur 1 vente de cette période, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable.',
				'La TVA manque sur 2 ventes de cette période, parce que ces ventes ont été enregistrées comme si vous n\'étiez pas redevable.',
			],
			// Les ventes de 2024 ne sont pas comptées : la phrase ne parle que des suivantes
			'sortie de 2024' => [
				['2024-01-01' => TRUE, '2024-06-01' => FALSE], '2025-01-05',
				'Vous n\'êtes plus redevable de la TVA depuis le 01/06/2024',
				'1 vente datée du 01/01/2025 ou après a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes datées du 01/01/2025 ou après ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			'redevable de 2024 à 2025' => [
				['2024-01-01' => FALSE, '2024-06-01' => TRUE, '2025-06-01' => FALSE], '2025-01-05',
				'Vous étiez redevable de la TVA du 01/06/2024 au 31/05/2025',
				'La TVA manque sur 1 vente datée du 01/01/2025 au 31/05/2025, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable.',
				'La TVA manque sur 2 ventes datées du 01/01/2025 au 31/05/2025, parce que ces ventes ont été enregistrées comme si vous n\'étiez pas redevable.',
			],
			'non redevable de 2024 à 2025' => [
				['2024-01-01' => TRUE, '2024-06-01' => FALSE, '2025-06-01' => TRUE], '2025-01-05',
				'Vous n\'étiez pas redevable de la TVA du 01/06/2024 au 31/05/2025',
				'1 vente datée du 01/01/2025 au 31/05/2025 a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes datées du 01/01/2025 au 31/05/2025 ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
			// Le premier choix ne se date pas en titre : il a sa fin, et donc ses deux dates, une fois un autre choix venu
			'non redevable, période finie, rien avant' => [
				['2026-03-01' => FALSE, '2026-06-01' => TRUE], '2026-04-05',
				'Vous n\'étiez pas redevable de la TVA du 01/03/2026 au 31/05/2026',
				'1 vente de cette période a de la TVA en trop, parce qu\'elle a été enregistrée comme si vous étiez redevable.',
				'2 ventes de cette période ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable.',
			],
		] as $case => [$history, $deliveredAt, $title, $reasonOne, $reasonAll]) {

			$this->setHistory($history);

			// Le régime que ces ventes n'auraient pas dû avoir
			$hasVat = str_contains($reasonOne, 'en trop');

			// Une vente d'avant l'année précédente n'est comptée nulle part, et n'est donc pas dans la phrase
			$this->createSaleAt('2024-12-31', $hasVat);

			$this->createSaleAt($deliveredAt, $hasVat);
			$this->assertEquals([$title, $reasonOne.$correctOne], array_slice($this->readBlocks(), 0, 2), $case.', une vente');

			$this->createSaleAt($deliveredAt, $hasVat);
			$this->assertEquals([$title, $reasonAll.$correctAll], array_slice($this->readBlocks(), 0, 2), $case.', deux ventes');

			$this->cancelSales();

		}

	}

	/** Une vente de 60 € livrée après le changement, et ses règlements. */
	private function createSalePaid(bool $hasVat, array $payments): Sale {

		$eSale = $this->createSaleAt('2026-10-05', $hasVat, number: 3.0);

		foreach($payments as [$amount, $paidAt]) {
			$this->pay($eSale, $amount, $paidAt);
		}

		return $eSale;

	}

	/** Une vente sans facture à la TVA en trop : son taux passe à 0 %, dans la colonne ou dans le formulaire de l'article. */
	public function testTheStepsOfAnExcess(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		$rate = 'Mettez à 0 % le taux de TVA de chaque article.';

		// Pas encore livrée : le seul geste est le taux
		foreach([Sale::DRAFT, Sale::CONFIRMED, Sale::PREPARED] as $preparationStatus) {

			$eSale = $this->createSaleAt('2026-10-05', TRUE, ['preparationStatus' => $preparationStatus]);

			$this->assertSteps([$rate], 'excess-free', $preparationStatus);

			$this->playRate($eSale, $preparationStatus);
			$this->assertToCorrect([], $preparationStatus.' : taux à 0 %');

		}

		foreach(['colonne' => $this->playRate(...), 'formulaire' => $this->playRateForm(...)] as $case => $playRate) {

			$eSale = $this->createSaleAt('2026-10-05', TRUE);
			$this->pay($eSale, 20.0, '2026-10-05');

			$this->assertSteps([[
				'Si la vente est livrée, remettez-la à l\'état Confirmé.',
				$rate,
				'Si la vente était livrée, repassez-la à l\'état Livré.',
			]], 'excess-free', $case);

			$this->playStatus($eSale, Sale::CONFIRMED, $case);
			$playRate($eSale, $case);
			$this->playStatus($eSale, Sale::DELIVERED, $case);

			$this->assertToCorrect([], $case.' : taux à 0 %');
			$this->assertEquals([Item::E], array_values(ItemLib::getBySale($eSale)->getColumn('vatCode')), $case.' : le code suit le taux');
			$this->assertEquals([20.0, 20.0], $this->readAmounts(SaleLib::getById($eSale['id'])), $case.' : le total et le règlement ne changent pas');

		}

	}

	/**
	 * Les frais de livraison suivent la vente : sa copie les a, et leur taux fixé sur la vente se met à 0 % dans « Modifier la
	 * vente », seul formulaire où il est.
	 */
	public function testTheShippingOfAnExcess(): void {

		$this->setHistory([self::CHANGE => FALSE]);

		$rate = 'Mettez à 0 % le taux de TVA de chaque article.';
		$rateShipping = 'Mettez à 0 % le taux de TVA de chaque article, et celui des frais de livraison avec Modifier la vente.';

		// Sans taux propre, celui de la livraison suit les articles
		$eSale = $this->createSaleShipped('2026-10-05', TRUE, NULL, Sale::CONFIRMED);
		$this->assertSteps([$rate], 'excess-free', 'livraison sans taux propre');
		$this->playRate($eSale, 'livraison sans taux propre');
		$this->assertToCorrect([], 'livraison sans taux propre : corrigée');

		$eSale = $this->createSaleShipped('2026-10-05', TRUE, 20.0, Sale::CONFIRMED);
		$this->assertSteps([$rateShipping], 'excess-free', 'livraison à 20 %');
		$this->playRate($eSale, 'livraison à 20 %');
		$this->assertToCorrect([VatChangeLib::EXCESS => [VatChangeLib::FREE => [$eSale]]], 'livraison à 20 % : reste la sienne');
		$this->playRateShipping($eSale, 'livraison à 20 %');
		$this->assertToCorrect([], 'livraison à 20 % : corrigée');
		$this->assertEquals([26.0, 0.0], [SaleLib::getById($eSale['id'])['priceIncludingVat'], SaleLib::getById($eSale['id'])['vat']], 'le total ne change pas');

		// Facturée : la copie a les frais de livraison, sans TVA
		$eSale = $this->createSaleShipped('2026-10-05', TRUE, 20.0);
		$this->createOrdinaryInvoice($eSale);
		$this->assertSteps([['Dupliquez la vente à la même date, à l\'état Livré. La copie n\'aura pas de TVA.', 'Facturez la copie.', self::CREDIT]], 'excess-invoiced', 'livraison facturée');

		$eSaleNew = $this->playDuplicate($eSale, 'livraison facturée');
		$this->assertEquals([6.0, 26.0, 0.0], [$eSaleNew['shipping'], $eSaleNew['priceIncludingVat'], $eSaleNew['vat']], 'la copie a les frais de livraison, sans TVA');

		$this->playInvoice([$eSaleNew], 'livraison facturée, la copie');
		$this->playInvoice([$this->playCreditNote($eSale, 'livraison facturée')], 'livraison facturée, l\'avoir');
		$this->assertToCorrect([], 'livraison facturée : corrigée');

	}

	public function testTheShippingOfAMissing(): void {

		$this->setHistory([self::CHANGE => TRUE]);

		$eSale = $this->createSaleShipped('2026-10-05', FALSE, NULL);
		$this->assertToCorrect([VatChangeLib::MISSING => [VatChangeLib::FREE => [$eSale]]], 'livraison');

		$eSaleNew = $this->playDuplicate($eSale, 'livraison');
		$this->assertEquals([6.0, 26.0, TRUE], [$eSaleNew['shipping'], $eSaleNew['priceIncludingVat'], $eSaleNew['vat'] > 0.0], 'la copie a les frais de livraison, avec leur TVA');

		$this->playStatus($eSale, Sale::CANCELED, 'livraison');
		$this->assertToCorrect([], 'livraison : corrigée');

	}

	/**
	 * Une facture en trop ou manquante : une copie facturée la remplace, le règlement y passe, et un avoir la rend. Les ventes
	 * d'une même facture se copient toutes, leur règlement passe en entier, et leurs avoirs se facturent ensemble.
	 */
	public function testTheStepsOfAnInvoicedSale(): void {

		foreach(self::INVOICED_DIRECTIONS as [$hasVat, $direction, $duplicate]) {

			$this->setHistory([self::CHANGE => $hasVat]);

			foreach([1, 2] as $number) {

				$case = $direction.', '.$number.' sur la facture';

				$sales = [];
				for($i = 0; $i < $number; $i++) {
					$sales[] = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
				}

				$eInvoice = $this->playInvoice($sales, $case);
				$grouped = ($number > 1) ? ['Si la facture a plusieurs ventes, faites chaque étape pour toutes ses ventes. Facturez les copies ensemble, et les avoirs ensemble.'] : [];

				$this->assertSteps([...$grouped, [$duplicate, 'Facturez la copie.', self::CREDIT]], $direction.'-invoiced', $case.', rien de réglé');

				$this->pay($eInvoice, 20.0 * $number, '2026-10-05', updatable: $number > 1);

				$this->assertSteps([...$grouped, [$duplicate, 'Facturez la copie.', self::PAYMENT, self::CREDIT]], $direction.'-invoiced', $case);

				$eInvoiceNew = $this->playInvoice(array_map(fn(Sale $eSale) => $this->playDuplicate($eSale, $case), $sales), $case.', les copies');
				$this->playDeletePayment($eInvoice, $case);
				$this->playPayment($eInvoiceNew, $case, 20.0 * $number);

				$credits = [];

				// La marche reste affichée pour chaque vente jusqu'à son avoir
				foreach($sales as $i => $eSale) {
					$this->assertToCorrect([$direction => [VatChangeLib::INVOICED => array_slice($sales, $i)]], $case.', avant l\'avoir n°'.($i + 1));
					$credits[] = $this->playCreditNote($eSale, $case);
				}

				$this->assertInvoicedTogether($credits, $case.', les avoirs');

				$eInvoiceCredit = $this->playInvoice($credits, $case.', les avoirs');
				$this->assertEquals([[-20.0 * $number, 0.0], -$eInvoice['vat']], [$this->readAmounts($eInvoiceCredit), $eInvoiceCredit['vat']], $case.' : une facture d\'avoir rend la première, TVA comprise');

				$this->assertToCorrect([], $case.' : corrigée');
				$this->assertEquals([[20.0 * $number, 0.0], [20.0 * $number, 20.0 * $number]], array_map($this->readAmounts(...), [$eInvoice, $eInvoiceNew]), $case.' : les avoirs soldent la première facture, tout est réglé sur la nouvelle');
				$this->assertEquals($hasVat, $eInvoiceNew['vat'] > 0.0, $case.' : la TVA de la nouvelle facture');

				$this->cancelSales();

			}

		}

	}

	/** Un proforma se supprime : le règlement de sa vente lui revient, et elle se corrige comme une vente sans facture. */
	public function testTheStepsOfAProforma(): void {

		$sentence = 'Si la vente a un proforma, supprimez-le. La vente sera ensuite signalée parmi les ventes sans facture.';
		$sentenceLinked = 'Si la vente a un proforma, supprimez-le, puis corrigez la vente comme une vente sans facture.';

		foreach(self::INVOICED_DIRECTIONS as [$hasVat, $direction, $duplicate]) {

			$this->setHistory([self::CHANGE => $hasVat]);

			$eSale = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
			$this->pay($eSale, 20.0, '2026-10-05');
			$eInvoice = $this->playInvoice([$eSale], $direction.', proforma', Invoice::DRAFT);

			$this->assertToCorrect([$direction => [VatChangeLib::INVOICED => [$eSale]]], $direction.', proforma');
			$this->assertSteps([$sentence], $direction.'-invoiced', $direction.', proforma seul', isWhole: TRUE);
			$this->assertEquals([], $this->getLinks($this->render($direction.'-invoiced')), $direction.', aucune vente sans facture : la liste serait vide');

			$eSaleFree = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
			$this->assertSteps([$sentenceLinked], $direction.'-invoiced', $direction.', proforma et vente sans facture', isWhole: TRUE);
			$this->assertEquals([\structure\StructureUi::urlSellingSalesAll($this->eStructure).'?vat='.$direction.'-free-'.self::CHANGE], $this->getLinks($this->render($direction.'-invoiced')), $direction.', une vente sans facture : le lien vers sa liste');
			$this->set($eSaleFree, ['preparationStatus' => Sale::CANCELED]);

			// À côté d'une facture, la marche de celle-ci suit la phrase
			$eSaleInvoiced = $this->createSaleAt('2026-10-05', $hasVat === FALSE);
			$this->createOrdinaryInvoice($eSaleInvoiced);
			$this->assertSteps([$sentence, [$duplicate, 'Facturez la copie.', self::PAYMENT, self::CREDIT]], $direction.'-invoiced', $direction.', proforma et facture');
			$this->set($eSaleInvoiced, ['preparationStatus' => Sale::CANCELED]);

			$this->play('selling/invoice', 'doDelete', ['id' => (string)$eInvoice['id']], $direction.', supprimer le proforma');

			$this->assertToCorrect([$direction => [VatChangeLib::FREE => [$eSale]]], $direction.', proforma supprimé');
			$this->assertEquals([20.0, 20.0], $this->readAmounts($eSale), $direction.' : le règlement est revenu à la vente');

			if($direction === VatChangeLib::EXCESS) {

				$this->playStatus($eSale, Sale::CONFIRMED, 'proforma');
				$this->playRate($eSale, 'proforma');
				$this->playStatus($eSale, Sale::DELIVERED, 'proforma');

			} else {

				$eSaleNew = $this->playDuplicate($eSale, 'proforma');
				$this->playDeletePayment($eSale, 'proforma');
				$this->playPayment($eSaleNew, 'proforma');
				$this->playStatus($eSale, Sale::CANCELED, 'proforma');

				$this->assertEquals([[20.0, 0.0], [20.0, 20.0]], array_map($this->readAmounts(...), [$eSale, $eSaleNew]), 'proforma : un seul règlement, sur la copie');

			}

			$this->assertToCorrect([], $direction.', proforma : corrigée');

			$this->cancelSales();

		}

	}

	/** En prix hors taxes, la copie n'a pas le total de sa vente : le règlement reçu s'y note quand même en entier. */
	public function testThePaymentOfAPriceExcludingVatAtExit(): void {
		$this->playExcludingVat(hasVat: FALSE, priceBefore: 21.1, priceAfter: 20.0);
	}

	public function testThePaymentOfAPriceExcludingVatAtEntry(): void {
		$this->playExcludingVat(hasVat: TRUE, priceBefore: 20.0, priceAfter: 21.1);
	}

	private function playExcludingVat(bool $hasVat, float $priceBefore, float $priceAfter): void {

		$case = $hasVat ? 'entrée' : 'sortie';

		$this->setHistory([self::CHANGE => $hasVat]);

		$eSale = $this->createSaleAt('2026-10-05', $hasVat === FALSE, ['taxes' => Sale::EXCLUDING]);
		$eInvoice = $this->createOrdinaryInvoice($eSale);
		$this->pay($eInvoice, $priceBefore, '2026-10-05');

		$eInvoiceNew = $this->playInvoice([$this->playDuplicate($eSale, $case)], $case.', la copie');
		$this->playDeletePayment($eInvoice, $case);
		$this->playPayment($eInvoiceNew, $case, $priceBefore);
		$this->playInvoice([$this->playCreditNote($eSale, $case)], $case.', l\'avoir');

		$this->assertToCorrect([], $case.' : copie et avoir');
		$this->assertEquals([$priceAfter, $priceBefore], $this->readAmounts($eInvoiceNew), $case.' : le total de la copie, et tout ce qui a été reçu');

	}

	/** Sortie puis nouvelle entrée : la copie reprendrait la TVA, et la marche demande de mettre ses taux à 0 %. */
	public function testTheStepsAfterANewEntry(): void {

		$this->setHistory([self::CHANGE => FALSE, '2026-11-01' => TRUE]);

		foreach([
			'sans livraison' => [fn() => $this->createSaleAt('2026-10-05', TRUE), 'Mettez à 0 % le taux de TVA de chaque article de la copie.'],
			'avec livraison' => [fn() => $this->createSaleShipped('2026-10-05', TRUE, 20.0), 'Mettez à 0 % le taux de TVA de chaque article de la copie, et celui des frais de livraison avec Modifier la vente.'],
		] as $case => [$create, $rate]) {

			$eSale = $create();
			$this->createOrdinaryInvoice($eSale);

			$this->assertSteps([[
				'Dupliquez la vente à la même date, à l\'état Confirmé.',
				$rate,
				'Passez la copie à l\'état Livré, puis facturez-la.',
				self::CREDIT,
			]], 'excess-invoiced', $case);

			$eSaleNew = $this->playDuplicate($eSale, $case, Sale::CONFIRMED);
			$this->assertTrue($eSaleNew['vat'] > 0.0, $case.' : la copie reprend la TVA');

			$this->playRate($eSaleNew, $case.', la copie');

			if($eSaleNew['shipping'] !== NULL) {
				$this->playRateShipping($eSaleNew, $case.', la copie');
			}

			$this->playStatus($eSaleNew, Sale::DELIVERED, $case.', la copie');

			$this->assertEquals(0.0, $this->playInvoice([$eSaleNew], $case.', la copie')['vat'], $case.' : la nouvelle facture n\'a plus de TVA');

			$this->playInvoice([$this->playCreditNote($eSale, $case)], $case.', l\'avoir');
			$this->assertToCorrect([], $case.' : copie à 0 % et avoir');

		}

	}

	/** Une vente sans facture à laquelle il manque la TVA : sa copie la prend, avec son règlement, et l'origine s'en va. */
	public function testTheStepsOfAMissing(): void {

		$this->setHistory([self::CHANGE => TRUE]);

		$copy = 'Dupliquez la vente avec la même date et le même état. La copie aura de la TVA.';

		foreach([Sale::CONFIRMED, Sale::PREPARED, Sale::DELIVERED] as $preparationStatus) {

			$eSale = $this->createSaleAt('2026-10-05', FALSE, ['preparationStatus' => $preparationStatus]);

			$this->assertSteps([$copy.' Annulez la vente d\'origine.'], 'missing-free', $preparationStatus);

			$eSaleNew = $this->playDuplicate($eSale, $preparationStatus);
			$this->playStatus($eSale, Sale::CANCELED, $preparationStatus);

			$this->assertEquals([TRUE, TRUE, '2026-10-05', $preparationStatus], [$eSaleNew['hasVat'], $eSaleNew['vat'] > 0.0, $eSaleNew['deliveredAt'], $eSaleNew['preparationStatus']], $preparationStatus.' : la copie a la TVA, à la même date et au même état');
			$this->assertToCorrect([], $preparationStatus.' : copie et annulation');

		}

		// Un brouillon se supprime
		$eSaleDraft = $this->createSaleAt('2026-10-05', FALSE, ['preparationStatus' => Sale::DRAFT]);

		$this->assertSteps([$copy.' Supprimez la vente d\'origine.'], 'missing-free', 'brouillon');

		$this->playDuplicate($eSaleDraft, 'brouillon');
		$this->play('selling/sale', 'doDelete', ['id' => (string)$eSaleDraft['id']], 'brouillon, supprimer la vente');

		$this->assertToCorrect([], 'brouillon : copie et suppression');

		// Un brouillon revenu de Confirmé ne se supprime plus : il y repasse, puis s'annule
		$eSaleSecured = $this->createSaleAt('2026-10-05', FALSE, ['preparationStatus' => Sale::DRAFT]);
		$this->set($eSaleSecured, ['secured' => TRUE, 'securedAt' => \Clock::datetime()]);
		$this->assertFalse(SaleLib::getById($eSaleSecured['id'])->acceptDelete(), 'décor : ce brouillon ne se supprime plus');

		$eSalePaid = $this->createSaleAt('2026-10-05', FALSE);
		$this->pay($eSalePaid, 20.0, '2026-10-05', updatable: TRUE);

		$this->assertSteps([[
			$copy,
			'Si un règlement est noté sur la vente d\'origine, supprimez-le avec Changer le règlement et notez-le sur la copie, avec le même mode, le même montant et la même date.',
			'Annulez la vente d\'origine, ou supprimez-la si elle est en brouillon. Si un brouillon ne peut pas être supprimé, passez-le à l\'état Confirmé, puis annulez-le.',
		]], 'missing-free', 'brouillon confirmé et vente réglée');

		$this->playDuplicate($eSaleSecured, 'brouillon confirmé');
		$this->playStatus($eSaleSecured, Sale::CONFIRMED, 'brouillon confirmé');
		$this->playStatus($eSaleSecured, Sale::CANCELED, 'brouillon confirmé');

		$eSaleNew = $this->playDuplicate($eSalePaid, 'réglée');
		$this->playDeletePayment($eSalePaid, 'réglée');
		$this->playPayment($eSaleNew, 'réglée');
		$this->playStatus($eSalePaid, Sale::CANCELED, 'réglée');

		$this->assertToCorrect([], 'brouillon confirmé et vente réglée : corrigés');
		$this->assertEquals([[20.0, 0.0], [20.0, 20.0]], array_map($this->readAmounts(...), [SaleLib::getById($eSalePaid['id']), SaleLib::getById($eSaleNew['id'])]), 'réglée : un seul règlement, sur la copie');

	}

	/** Le nombre d'un changement pas encore enregistré, à la date saisie. */
	public function testTheWeighOfAChange(): void {

		$this->setHistory(['2026-01-01' => TRUE]);

		$this->createSaleAt('2026-09-30', TRUE);
		$this->createSaleAt(self::CHANGE, TRUE);
		$this->createSaleAt('2026-12-10', TRUE, ['preparationStatus' => Sale::CONFIRMED]);

		// Déjà à corriger sous le choix en vigueur, que le redire ne change pas
		$this->createSaleAt(self::CHANGE, FALSE);

		$weigh = $this->weigh(['value' => '0', 'effectiveAt' => self::CHANGE]);

		$this->assertTrue(str_contains($weigh, '2 ventes datées du 01/10/2026 ou après auront de la TVA en trop.'), 'sortie passée : les deux ventes');
		$this->assertTrue(str_contains($weigh, 'Vous devrez les corriger après ce changement.'), 'sortie passée : quand les corriger');
		$this->assertFalse(str_contains($weigh, '<input'), 'aucun choix écrasé : aucune case');

		$weigh = $this->weigh(['value' => '0', 'effectiveAt' => '2026-12-01']);

		$this->assertTrue(str_contains($weigh, '1 vente datée du 01/12/2026 ou après aura de la TVA en trop. Vous devrez la corriger à partir de cette date.'), 'sortie à venir : une vente, à sa date');

		$this->assertEquals('', $this->weigh(['value' => '0', 'effectiveAt' => '2026-12-11']), 'aucune vente après la date : rien');
		$this->assertEquals('', $this->weigh(['value' => '1', 'effectiveAt' => self::CHANGE]), 'aucun changement : rien');
		$this->assertEquals('', $this->weigh(['value' => '0', 'effectiveAt' => 'demain']), 'date illisible : rien');
		$this->assertEquals('', $this->weigh(['field' => 'vatChargeability', 'value' => \structure\Configuration::DEBIT, 'effectiveAt' => self::CHANGE]), 'l\'exigibilité ne change la TVA d\'aucune vente');

		// Un choix d'après est remplacé : sa case reste, et la phrase est dans ses conséquences
		$this->setHistory(['2026-01-01' => TRUE, '2026-11-01' => FALSE]);
		$weigh = $this->weigh(['value' => '0', 'effectiveAt' => self::CHANGE]);

		$this->assertTrue(str_contains($weigh, '2 ventes datées du 01/10/2026 ou après auront de la TVA en trop.'), 'choix remplacé : la phrase');
		$this->assertTrue(str_contains($weigh, 'type="checkbox"'), 'choix remplacé : la case');
		$this->assertFalse(str_contains($weigh, 'La TVA des ventes déjà créées ne change pas.'), 'choix remplacé : la phrase générale laisse la place au nombre');

		$weigh = $this->weigh(['value' => '0', 'effectiveAt' => '2026-10-31']);

		$this->assertTrue(str_contains($weigh, '1 vente datée du 31/10/2026 ou après aura de la TVA en trop.'), 'une seule vente après la nouvelle date');

		Sale::model()->whereStructure($this->eStructure)->whereHasVat(TRUE)->update(['preparationStatus' => Sale::CANCELED]);

		$this->assertTrue(str_contains($this->weigh(['value' => '0', 'effectiveAt' => self::CHANGE]), 'La TVA des ventes déjà créées ne change pas.'), 'aucune vente à corriger : la phrase générale reste');

		// À l'entrée, la seule vente sans TVA
		$this->setHistory(['2026-01-01' => FALSE]);
		$weigh = $this->weigh(['value' => '1', 'effectiveAt' => self::CHANGE]);

		$this->assertTrue(str_contains($weigh, 'La TVA manquera sur 1 vente datée du 01/10/2026 ou après. Vous devrez la corriger après ce changement.'), 'entrée : la vente sans TVA');

		// Les ventes de 2024 ne sont pas comptées : la phrase ne parle que des suivantes
		$this->cancelSales();
		$this->setHistory(['2024-01-01' => TRUE]);

		$this->createSaleAt('2024-12-31', TRUE);
		$this->createSaleAt('2025-01-01', TRUE);

		$this->assertTrue(str_contains($this->weigh(['value' => '0', 'effectiveAt' => '2024-06-01']), '1 vente datée du 01/01/2025 ou après aura de la TVA en trop. Vous devrez la corriger après ce changement.'), 'changement de 2024 : la date des ventes comptées');

	}

	/** Les deux écrans annoncent les ventes par sens et par type, chaque lien ouvre les siennes, et rien une fois corrigées. */
	public function testTheScreens(): void {

		$this->setHistory(['2026-03-01' => FALSE, self::CHANGE => TRUE]);

		$eSale = $this->createSaleAt('2026-04-05', TRUE);
		$eSaleClosed = $this->createSaleAt('2026-04-05', TRUE);
		$this->set($eSaleClosed, ['closed' => TRUE]);
		$eSaleMissing = $this->createSaleAt('2026-10-05', FALSE);

		$url = \structure\StructureUi::urlSellingSalesAll($this->eStructure).'?vat=';

		foreach(['écran TVA' => ['structure/configuration', 'updateVat', []], 'liste des ventes' => ['selling/index', '/ferme/{id}/ventes', []]] as $case => [$page, $name, $input]) {

			$data = $this->open($page, $name, $input);
			$h = new VatChangeUi()->getToCorrect($this->eStructure, $data->vatToCorrect);

			$this->assertEquals([$url.'missing-free-2026-10-01', $url.'excess-free-2026-03-01', $url.'excess-accounted-2026-03-01'], $this->getLinks($h), $case.' : les liens');
			$this->assertEquals([
				'Vous êtes redevable de la TVA depuis le 01/10/2026',
				'La TVA manque sur 1 vente datée du 01/10/2026 ou après, parce que cette vente a été enregistrée comme si vous n\'étiez pas redevable. Corrigez la TVA de cette vente pour être en accord avec votre situation à la date de la vente.',
				'1 vente sans facture Voir cette vente',
				'Vous n\'étiez pas redevable de la TVA du 01/03/2026 au 30/09/2026',
				'2 ventes de cette période ont de la TVA en trop, parce qu\'elles ont été enregistrées comme si vous étiez redevable. Corrigez la TVA de ces ventes pour être en accord avec votre situation à la date de chaque vente.',
				'1 vente sans facture Voir cette vente', '1 vente à corriger en comptabilité Voir cette vente',
			], $this->readTexts($h), $case.' : le changement et les nombres, sans la marche');

		}

		// Le lien ouvre les ventes annoncées, et leur marche sans lien
		foreach(['missing-free-2026-10-01' => $eSaleMissing, 'excess-free-2026-03-01' => $eSale, 'excess-accounted-2026-03-01' => $eSaleClosed] as $correction => $eSaleExpected) {

			$data = $this->open('selling/index', '/ferme/{id}/ventes', ['vat' => $correction]);

			$this->assertEquals([$eSaleExpected['id']], $data->cSale->getIds(), $correction.' : le lien ouvre la vente annoncée');
			$this->assertEquals([], $this->getLinks(new VatChangeUi()->getToCorrect($this->eStructure, $data->vatToCorrect, $data->search->get('vat'))), $correction.' : aucun lien sous le filtre');

		}

		$this->assertEquals('À la date de cette vente, vous n\'étiez pas redevable de la TVA.', $this->getShown('excess-free')[1], 'la période finie se dit au passé sous le filtre');
		$this->assertEquals('À la date de cette vente, vous êtes redevable de la TVA.', $this->getShown('missing-free')[1], 'la période en cours se dit au présent');

		// Une correction que la liste filtre et qui n'a plus de vente n'affiche rien
		$this->assertEquals([], $this->getShown('missing-accounted'), 'aucune vente de cette correction : aucun bloc');

		// Une autre recherche, la page suivante et une valeur inconnue ne l'annoncent pas
		foreach([['customerName' => 'x'], ['page' => '1']] as $input) {
			$this->assertEquals([], $this->open('selling/index', '/ferme/{id}/ventes', $input)->vatToCorrect, json_encode($input).' : rien');
		}

		// Sans date, sans type, à une date sans changement, dans l'autre sens, ou à un changement encore à venir
		$this->setHistory(['2026-03-01' => FALSE, self::CHANGE => TRUE, '2027-01-01' => FALSE]);

		foreach(['autre', 'excess', 'excess-free', 'excess-2026-03-01', 'excess-free-2026-03-02', 'missing-free-2026-03-01', 'excess-autre-2026-03-01', 'excess-free-2027-01-01'] as $value) {

			$data = $this->open('selling/index', '/ferme/{id}/ventes', ['vat' => $value]);

			$this->assertEquals([NULL, FALSE], [$data->search->get('vat'), $data->searched], $value.' : une correction inconnue ne filtre rien');
			$this->assertEquals(2, count($data->vatToCorrect), $value.' : les blocs restent');

		}

		$this->cancelSales();

		$this->assertEquals([], $this->open('structure/configuration', 'updateVat', [])->vatToCorrect, 'écran TVA : plus rien à corriger');
		$this->assertEquals([], $this->open('selling/index', '/ferme/{id}/ventes', [])->vatToCorrect, 'liste : plus rien à corriger');
		$this->assertEquals('', new VatChangeUi()->getToCorrect($this->eStructure, []), 'rien à corriger : aucun bloc');

	}

	/** Une structure ne lit que ce qui la concerne, au nombre de ses ventes. */
	public function testTheTexts(): void {

		$cases = ['excluding', 'delivered', 'draft', 'draftSecured', 'shipping', 'paid', 'reconciled', 'paidBefore', 'paidBeforeUnknown', 'settledBeforeUnknown', 'proforma', 'grouped', 'invoicedPro', 'imported'];

		$render = function(string $correction, array $numbers, ?string $until = NULL) use($cases): array {

			[$direction, $type] = explode('-', $correction);

			$toCorrect = [self::CHANGE => [
				'direction' => $direction, 'since' => self::CHANGE, 'from' => self::CHANGE, 'until' => $until, 'hasVatBefore' => NULL,
				'numbers' => [$type => $numbers + ['number' => 1] + array_fill_keys($cases, 0)],
			]];

			return $this->readTexts(new VatChangeUi()->getToCorrect($this->eStructure, $toCorrect, $correction.'-'.self::CHANGE));

		};

		$this->setHistory([self::CHANGE => FALSE]);
		$this->createSaleAt('2026-10-05', TRUE);
		$this->assertEquals([], array_diff($cases, array_keys(VatChangeLib::getToCorrect($this->eStructure)[self::CHANGE]['numbers'][VatChangeLib::FREE])), 'les cas que la marche distingue sont ceux qui sont comptés');

		foreach([
			['excess-accounted', 1, ['1 vente à corriger en comptabilité', 'Corrigez la TVA en trop de cette vente par une écriture en comptabilité, pas sur la vente.']],
			['excess-accounted', 2, ['2 ventes à corriger en comptabilité', 'Corrigez la TVA en trop de ces ventes par des écritures en comptabilité, pas sur les ventes.']],
			['missing-accounted', 1, ['1 vente à corriger en comptabilité', 'Enregistrez la TVA manquante de cette vente en comptabilité, pas sur la vente, puis déclarez cette TVA.']],
			['missing-accounted', 2, ['2 ventes à corriger en comptabilité', 'Enregistrez la TVA manquante de ces ventes en comptabilité, pas sur les ventes, puis déclarez cette TVA.']],
		] as [$correction, $number, $expected]) {

			// Aucun geste n'y est dit, quels que soient le prix et le règlement de ces ventes
			$this->assertEquals($expected, $render($correction, ['number' => $number] + array_fill_keys(['excluding', 'delivered', 'shipping', 'paid', 'reconciled', 'proforma', 'grouped', 'imported'], $number)), $correction.', '.$number);

		}

		foreach([
			['excess-free', 1, 'TVA en trop sur 1 vente', 'À la date de cette vente, vous n\'êtes pas redevable de la TVA.', 'À la date de cette vente, vous n\'étiez pas redevable de la TVA.'],
			['excess-free', 2, 'TVA en trop sur 2 ventes', 'À la date de ces ventes, vous n\'êtes pas redevable de la TVA.', 'À la date de ces ventes, vous n\'étiez pas redevable de la TVA.'],
			['missing-invoiced', 1, 'TVA manquante sur 1 vente', 'À la date de cette vente, vous êtes redevable de la TVA.', 'À la date de cette vente, vous étiez redevable de la TVA.'],
			['missing-invoiced', 2, 'TVA manquante sur 2 ventes', 'À la date de ces ventes, vous êtes redevable de la TVA.', 'À la date de ces ventes, vous étiez redevable de la TVA.'],
		] as [$correction, $number, $title, $reason, $reasonOver]) {

			foreach([[NULL, $reason], [self::TODAY, $reason], ['2026-11-15', $reasonOver]] as [$until, $expected]) {
				$this->assertEquals([$title, $expected], array_slice($render($correction, ['number' => $number], $until), 0, 2), $correction.', '.$number.', jusqu\'au '.($until ?? 'suivant'));
			}

		}

		// Sans filtre, chaque type a son nombre et son lien
		foreach([
			1 => ['1 vente sans facture Voir cette vente', '1 vente avec facture Voir cette vente', '1 vente à corriger en comptabilité Voir cette vente'],
			2 => ['2 ventes sans facture Voir ces ventes', '2 ventes avec facture Voir ces ventes', '2 ventes à corriger en comptabilité Voir ces ventes'],
		] as $number => $expected) {

			$toCorrect = [self::CHANGE => [
				'direction' => VatChangeLib::EXCESS, 'since' => self::CHANGE, 'from' => self::CHANGE, 'until' => NULL, 'hasVatBefore' => TRUE,
				'numbers' => array_fill_keys(VatChangeLib::TYPES, ['number' => $number]),
			]];

			$this->assertEquals($expected, array_slice($this->readTexts(new VatChangeUi()->getToCorrect($this->eStructure, $toCorrect)), 2), 'la liste des types, '.$number);

		}

		$notes = [
			'excess' => 'Pour une vente en prix hors taxes, le total baisse du montant de la TVA. Si votre client a déjà payé cette TVA, remboursez-la ou convenez avec lui d\'un nouveau prix.',
			'missing' => 'Pour une vente en prix hors taxes, en général à un professionnel, la TVA est ajoutée au total. Si vous voulez garder le même total, baissez les prix en dupliquant la vente.',
			'steps' => self::CREDIT,
			'copy' => 'Annulez la vente d\'origine.',
			'reconciled' => 'Si le rapprochement bancaire du règlement a été supprimé, refaites-le.',
			'pro' => 'Vous devez quand même la TVA écrite sur la facture d\'un client professionnel, tant que vous ne lui avez pas envoyé de facture corrigée.',
			'imported' => 'Si la vente est déjà intégrée en comptabilité, vérifiez ensuite la TVA des écritures de la vente, de l\'avoir et de la nouvelle facture.',
		];

		// Le prix se lit avant les gestes, ce qui les suit après eux
		foreach([
			['excess-invoiced', [], ['steps']],
			['excess-invoiced', ['excluding' => 1], ['excess', 'steps']],
			['excess-invoiced', ['invoicedPro' => 1, 'imported' => 1], ['steps', 'pro', 'imported']],
			['excess-invoiced', ['paid' => 1, 'reconciled' => 1], ['steps', 'reconciled']],
			['excess-accounted', ['invoicedPro' => 1], ['pro']],
			['excess-free', ['excluding' => 1], ['excess']],
			// Le taux se change sans toucher au règlement
			['excess-free', ['paid' => 1, 'reconciled' => 1], []],
			['missing-invoiced', ['excluding' => 1, 'invoicedPro' => 1], ['missing', 'steps']],
			['missing-invoiced', ['imported' => 1], ['steps', 'imported']],
			['missing-accounted', ['invoicedPro' => 1], []],
			['missing-free', ['paid' => 1, 'reconciled' => 1], ['copy', 'reconciled']],
		] as [$correction, $numbers, $expected]) {

			$names = array_flip($notes);
			$shown = array_filter($render($correction, $numbers + ['number' => 3]), fn(string $text) => isset($names[$text]));

			$this->assertEquals($expected, array_values(array_map(fn(string $text) => $names[$text], $shown)), $correction.' '.json_encode($numbers));

		}

		// La recherche nomme la correction que son lien a posée
		foreach([
			'excess-free' => 'TVA en trop, sans facture',
			'excess-invoiced' => 'TVA en trop, avec facture',
			'excess-accounted' => 'TVA en trop, à corriger en comptabilité',
			'missing-free' => 'TVA manquante, sans facture',
			'missing-invoiced' => 'TVA manquante, avec facture',
			'missing-accounted' => 'TVA manquante, à corriger en comptabilité',
		] as $correction => $token) {

			$h = new SaleUi()->getSalesOmnibox($this->eStructure, new \Search(['vat' => $correction.'-'.self::CHANGE]), new \Collection(), FALSE, '/', 1);

			$this->assertTrue(str_contains(html_entity_decode(strip_tags($h)), $token), $correction.' : le jeton');

		}

	}

	/**
	 * La liste des ventes pose la question à chaque visite : une lecture pour une structure sans changement, deux quand il n'y
	 * a rien à corriger, l'exercice n'étant lu que pour une vente à laquelle il manque la TVA. Le compte se fait en une fois.
	 */
	public function testTheCostOfTheList(): void {

		$capture = function(): int {
			\structure\ConfigurationLib::forget($this->eStructure);
			$this->eStructure->conf();
			$this->eStructure->conf(Configuration::class);
			return count(\Database::capture(fn() => VatChangeLib::getToCorrect($this->eStructure)));
		};

		$this->setHistory([]);
		$this->assertEquals(1, $capture(), 'aucun changement');

		$this->setHistory(['2026-01-01' => FALSE, self::CHANGE => TRUE]);
		$this->createSaleAt('2026-10-05', TRUE);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$this->assertEquals(2, $capture(), 'rien à corriger');

		$this->createSaleAt('2026-05-05', TRUE);
		$this->assertEquals(3, $capture(), 'une vente en trop : un seul sens est compté');

		// Le régime de l'exercice est relu à chaque compte, comme par une page qui s'ouvre
		$captureFresh = function() use($capture): int {
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);
			return $capture();
		};

		$this->createSaleAt('2026-10-06', FALSE);
		$this->assertEquals(2, count(VatChangeLib::getToCorrect($this->eStructure)), 'décor : une vente de chaque sens');
		$number = $captureFresh();

		$this->setHistory(['2025-02-01' => TRUE, '2025-06-01' => FALSE, '2025-10-01' => TRUE, '2026-01-01' => FALSE, self::CHANGE => TRUE]);

		foreach(['2025-02-05' => FALSE, '2025-06-05' => TRUE, '2025-10-05' => FALSE] as $deliveredAt => $hasVat) {
			$this->createSaleAt($deliveredAt, $hasVat);
			$this->createSaleAt($deliveredAt, $hasVat);
		}

		$this->assertEquals([1, 1, 2, 2, 2], array_values(array_map(fn(array $change) => array_sum(array_column($change['numbers'], 'number')), VatChangeLib::getToCorrect($this->eStructure))), 'décor : cinq changements et leurs ventes');
		$this->assertEquals($number, $captureFresh(), 'ni les changements ni les ventes n\'ajoutent de requête');

	}

	/**
	 * Les ventes à corriger par sens et par type, quand l'historique n'a qu'un changement de chaque sens attendu.
	 *
	 * @param array<string, array<string, Sale[]>> $expected
	 */
	private function assertToCorrect(array $expected, string $case): void {

		$corrections = [];

		foreach($expected as $direction => $salesByType) {
			foreach($salesByType as $type => $sales) {
				$corrections[$this->getCorrection($direction.'-'.$type)] = $sales;
			}
		}

		$this->assertCorrections($corrections, $case);

	}

	/**
	 * Les ventes à corriger de chaque changement : leur nombre, puis celles que la liste rend sous le filtre de son lien.
	 *
	 * @param array<string, Sale[]> $expected Par correction (`VatChangeLib::getCorrections()`)
	 */
	private function assertCorrections(array $expected, string $case): void {

		// Le produit ne trie pas les types, que l'écran place lui-même
		$sort = function(array $values): array {
			ksort($values);
			return $values;
		};

		$numbers = [];

		foreach(VatChangeLib::getToCorrect($this->eStructure) as $since => $change) {
			foreach($change['numbers'] as $type => ['number' => $number]) {
				$numbers[$change['direction'].'-'.$type.'-'.$since] = $number;
			}
		}

		$this->assertEquals($sort(array_map(count(...), $expected)), $sort($numbers), $case.' : les nombres');

		$corrections = VatChangeLib::getCorrections($this->eStructure);
		$this->assertEquals([], array_diff(array_keys($expected), $corrections), $case.' : la liste connaît chaque correction');

		foreach($corrections as $correction) {

			$ids = array_map(fn(Sale $eSale) => $eSale['id'], $expected[$correction] ?? []);
			sort($ids);

			$idsListed = SaleLib::getSalesByStructure($this->eStructure, search: new \Search(['vat' => $correction]))->getIds();
			sort($idsListed);

			$this->assertEquals($ids, $idsListed, $case.' : la liste, '.$correction);

		}

	}

	/** La correction datée d'un sens et d'un type, l'historique n'ayant qu'un changement de ce sens. Une date déjà donnée reste. */
	private function getCorrection(string $correction): string {

		$corrections = array_values(array_filter(VatChangeLib::getCorrections($this->eStructure), fn(string $value) => str_starts_with($value, $correction)));

		$this->assertEquals(1, count($corrections), 'décor : un seul changement pour '.$correction);

		return $corrections[0] ?? $correction;

	}

	/** Les textes que l'écran TVA affiche, un par titre, paragraphe ou ligne. */
	private function readBlocks(): array {
		return $this->readTexts(new VatChangeUi()->getToCorrect($this->eStructure, $this->open('structure/configuration', 'updateVat', [])->vatToCorrect));
	}

	/** Ce que la liste affiche au-dessus de ces ventes. */
	private function render(string $correction): string {

		$data = $this->open('selling/index', '/ferme/{id}/ventes', ['vat' => $this->getCorrection($correction)]);

		return new VatChangeUi()->getToCorrect($this->eStructure, $data->vatToCorrect, $data->search->get('vat'));

	}

	/** Le même, un texte par titre, paragraphe ou ligne. */
	private function getShown(string $correction): array {
		return $this->readTexts($this->render($correction));
	}

	private function readTexts(string $h): array {
		return array_map($this->readText(...), iterator_to_array(self::parseRendered($h)->querySelectorAll('h4, p, li'), FALSE));
	}

	/** `readElement()` met une espace après chaque balise, donc devant le point qui suit un nom de bouton ou d'état. */
	private function readText(\Dom\Element $element): string {
		return preg_replace('/ (?=[.,])/', '', self::readElement($element));
	}

	/**
	 * La marche à suivre affichée au-dessus de ces ventes, après le titre et la raison : chaque paragraphe en texte, et la suite
	 * de gestes en tableau quand elle est numérotée. `$isWhole` dit qu'aucun autre texte ne suit.
	 */
	private function assertSteps(array $expected, string $correction, string $case, bool $isWhole = FALSE): void {

		$steps = [];

		foreach(self::parseRendered($this->render($correction))->querySelectorAll('p, ol') as $element) {
			$steps[] = ($element->tagName === 'OL') ? array_map($this->readText(...), iterator_to_array($element->querySelectorAll('li'), FALSE)) : $this->readText($element);
		}

		$this->assertEquals($expected, array_slice($steps, 1, $isWhole ? NULL : count($expected)), $case.' : la marche de '.$correction);

	}

	/** Un geste que la marche annonce, posté à la page que son bouton appelle : elle l'accepte. */
	private function play(string $page, ?string $name, array $input, string $case): void {

		$thrown = $this->replayPage($page, $name, 'POST', \user\ConnectionLib::getOnline(), $input);

		$this->assertTrue(($thrown instanceof \ReloadAction or $thrown instanceof \RedirectAction), $case.' : '.$this->describeThrown($thrown));

	}

	private function playStatus(Sale $eSale, string $preparationStatus, string $case): void {

		$name = match($preparationStatus) {
			Sale::CONFIRMED => 'doUpdateConfirmedCollection',
			Sale::DELIVERED => 'doUpdateDeliveredCollection',
			Sale::CANCELED => 'doUpdateCanceledCollection',
		};

		$this->play('selling/sale', $name, ['ids' => [(string)$eSale['id']]], $case.', vers '.$preparationStatus);

		$this->assertEquals($preparationStatus, SaleLib::getById($eSale['id'])['preparationStatus'], $case.' : la vente est à l\'état '.$preparationStatus);

	}

	/** Le taux à 0 % dans la colonne « TVA » des articles, où la livraison n'est pas modifiable. */
	private function playRate(Sale $eSale, string $case): void {

		foreach(ItemLib::getBySale($eSale)->filter(fn(Item $eItem) => $eItem['product']->empty() or $eItem['product']['profile'] !== \product\Product::SHIPPING) as $eItem) {
			$this->play('@module/selling/Item/doQuick', NULL, ['id' => (string)$eItem['id'], 'property' => 'vatRate', 'vatRate' => '0'], $case.', le taux dans la colonne');
		}

	}

	/** Le taux à 0 % dans « Modifier l'article », le code de TVA laissé tel que le formulaire le propose. */
	private function playRateForm(Sale $eSale, string $case): void {

		foreach(ItemLib::getBySale($eSale) as $eItem) {

			$eItem = ItemLib::getById($eItem['id']);

			$this->assertEquals(Item::S, $eItem['vatCode'], 'décor : le code du taux de 5,5 %');

			$this->play('selling/item', 'doUpdate', [
				'id' => (string)$eItem['id'],
				'name' => $eItem['name'],
				'additional' => '',
				'vatRate' => '0',
				'vatCode' => $eItem['vatCode'],
				'locked' => Item::PRICE,
				'origin' => '',
				'organic' => \product\Product::NO,
				'packaging' => '',
				'number' => (string)$eItem['number'],
				'unitPrice' => (string)$eItem['unitPrice'],
				'unitPriceDiscount' => '',
				'price' => '',
			], $case.', le taux dans le formulaire');

		}

	}

	/** Le taux de la livraison à 0 %, choisi parmi ceux que propose le formulaire « Modifier la vente », envoyé comme il s'affiche. */
	private function playRateShipping(Sale $eSale, string $case): void {

		$panel = $this->parsePanel('update', $eSale);

		$rates = array_map(fn(\Dom\Element $option) => $option->getAttribute('value'), iterator_to_array($panel->querySelectorAll('select[name="shippingVatRate"] option'), FALSE));
		$this->assertEquals(['', '0', '2.1', '5.5', '10', '20'], $rates, $case.' : le formulaire propose chaque taux');

		$this->play('selling/sale', 'doUpdate', ['shippingVatRate' => '0'] + self::readFields($panel), $case.', le taux de la livraison');

	}

	/** Un panneau de la vente, tel que son bouton l'ouvre. */
	private function parsePanel(string $name, Sale $eSale): \Dom\HTMLDocument {
		return self::parseRendered($this->renderPanel('selling/sale', $name, ['id' => (string)$eSale['id']]));
	}

	/** Ce que le navigateur envoie d'un panneau laissé tel qu'il s'affiche. */
	private static function readFields(\Dom\HTMLDocument $panel): array {

		$fields = [];

		foreach($panel->querySelectorAll('input[name], select[name], textarea[name]') as $field) {

			if(
				$field->hasAttribute('disabled') or
				(in_array($field->getAttribute('type'), ['radio', 'checkbox']) and $field->hasAttribute('checked') === FALSE)
			) {
				continue;
			}

			$value = match($field->localName) {
				'select' => ($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value'),
				'textarea' => $field->textContent,
				'input' => $field->getAttribute('value'),
			};

			$fields[] = urlencode($field->getAttribute('name')).'='.urlencode($value ?? '');

		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

	/** « Dupliquer la vente » à la même date, au même état sauf autre choix, le reste du panneau envoyé comme il s'affiche. */
	private function playDuplicate(Sale $eSale, string $case, ?string $preparationStatus = NULL): Sale {

		$eSale = SaleLib::getById($eSale['id']);

		$this->play('selling/sale', 'doDuplicate', [
			'deliveredAt' => $eSale['deliveredAt'],
			'preparationStatus' => $preparationStatus ?? $eSale['preparationStatus'],
		] + self::readFields($this->parsePanel('duplicate', $eSale)), $case.', dupliquer');

		return $this->getLastCopy($eSale);

	}

	/** « Créer un avoir », le panneau envoyé comme il s'affiche, à l'état Livré : il rend toute la vente, sa livraison comprise. */
	private function playCreditNote(Sale $eSale, string $case): Sale {

		$this->play('selling/sale', 'doCreditNote', [
			'preparationStatus' => Sale::DELIVERED,
		] + self::readFields($this->parsePanel('creditNote', $eSale)), $case.', créer un avoir');

		return $this->getLastCopy($eSale);

	}

	private function getLastCopy(Sale $eSale): Sale {

		return SaleLib::getById(Sale::model()
			->select('id')
			->whereDuplicateOf($eSale)
			->sort(['id' => SORT_DESC])
			->get()['id']);

	}

	/**
	 * « Ajouter d'autres ventes », ouvert depuis la première : il propose les autres, que rien ne grise à l'écran
	 * (`Invoice.updateSales()`, invoice.js).
	 */
	private function assertInvoicedTogether(array $sales, string $case): void {

		$panel = self::parseRendered($this->renderPanel('selling/invoice', 'createCollection', [
			'customer' => (string)$sales[0]['customer']['id'],
			'sale' => (string)$sales[0]['id'],
		]));

		$rows = array_map(function(Sale $eSale) use($panel): ?array {

			$row = $panel->querySelector('input[name="sales[]"][value="'.$eSale['id'].'"]')?->closest('tr');

			return ($row === NULL) ? NULL : array_map(fn(string $name) => $row->getAttribute('data-'.$name), ['preparation-status', 'payment-status', 'vat', 'profile', 'month', 'taxes']);

		}, $sales);

		$expected = [Sale::DELIVERED, '', (string)(int)$sales[0]['hasVat'], Sale::SALE, substr($sales[0]['deliveredAt'], 0, 7), $sales[0]['taxes']];

		$this->assertEquals(array_fill(0, count($sales), $expected), $rows, $case.' : le panneau propose de les facturer ensemble');

	}

	/** « Facturer » ces ventes ensemble, puis le PDF que la file de tâches aurait généré. */
	private function playInvoice(array $sales, string $case, string $status = Invoice::CONFIRMED): Invoice {

		$this->play('selling/invoice', 'doCreate', [
			'customer' => (string)$sales[0]['customer']['id'],
			'sales' => array_map(fn(Sale $eSale) => (string)$eSale['id'], $sales),
			'date' => \Clock::date(),
			'status' => $status,
			'dueDate' => '2026-12-16',
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
		], $case.', facturer');

		$ids = array_unique(array_map(fn(Sale $eSale) => SaleLib::getById($eSale['id'])['invoice']['id'] ?? NULL, $sales));
		$this->assertTrue(count($ids) === 1 and $ids[0] !== NULL, $case.' : une seule facture pour ces ventes');

		if($status === Invoice::CONFIRMED) {
			self::setGenerated(InvoiceLib::getById($ids[0], Invoice::getSelection()));
		}

		return InvoiceLib::getById($ids[0]);

	}

	/**
	 * Le règlement s'enlève dans le panneau « Changer le règlement » : par « Supprimer » quand il est figé, comme après un
	 * rapprochement, sinon par la croix de sa ligne puis « Enregistrer ».
	 */
	private function playDeletePayment(Sale|Invoice $e, string $case): void {

		$buttons = iterator_to_array(self::parseRendered($this->renderPaymentPanel($e))->querySelectorAll('.payment-update-delete'), FALSE);

		if($buttons === []) {
			$this->savePayments($e, [], $case.', enlever le règlement');
			return;
		}

		$this->assertEquals(['/payment/payment:doDelete'], array_map(fn(\Dom\Element $button) => $button->getAttribute('data-ajax'), $buttons), $case.' : le bouton du seul règlement');

		$this->play('payment/payment', 'doDelete', ['id' => $buttons[0]->getAttribute('post-id')], $case.', supprimer le règlement');

	}

	private function renderPaymentPanel(Sale|Invoice $e): string {
		return $this->renderPanel(($e instanceof Sale) ? 'selling/sale' : 'selling/invoice', 'updatePayment', ['id' => (string)$e['id']]);
	}

	/** Le règlement noté dans le même panneau, à la date de celui qui a été supprimé. */
	private function playPayment(Sale|Invoice|\invoicing\Invoicing $e, string $case, float $amount = 20.0): void {
		$this->savePayments($e, [$amount], $case.', noter le règlement');
	}

	/** « Enregistrer » le panneau avec ces seuls règlements neufs, suivis de la ligne vide du formulaire. */
	private function savePayments(Sale|Invoice|\invoicing\Invoicing $e, array $amounts, string $case): void {

		[$e, $page, $action] = match($e::class) {
			Sale::class => [SaleLib::getById($e['id']), 'selling/sale', 'doUpdatePaymentCollection'],
			Invoice::class => [InvoiceLib::getById($e['id']), 'selling/invoice', 'doUpdatePaymentCollection'],
			\invoicing\Invoicing::class => [\invoicing\InvoicingLib::getById($e['id']), 'invoicing/invoicing', '/@/invoicing/invoicing:doUpdatePaymentCollection'],
		};

		$fill = fn(string $value) => [...array_fill(0, count($amounts), $value), ''];

		$this->play($page, $action, [
			'id' => (string)$e['id'],
			'structure' => (string)$this->eStructure['id'],
			'paymentState' => \payment\PaymentTransactionLib::getState($e),
			'payment' => $fill(''),
			'method' => $fill((string)\payment\MethodLib::getForManualPayment($this->eStructure, new Customer())->first()['id']),
			'status' => $fill(\payment\Payment::PAID),
			'amountIncludingVat' => [...array_map(strval(...), $amounts), ''],
			'paidAt' => $fill('2026-10-05'),
		], $case);

	}

	/** Le total TTC d'une vente ou d'une facture, puis ce qui y est noté comme réglé. */
	private function readAmounts(Sale|Invoice $e): array {

		$e = ($e instanceof Sale) ? SaleLib::getById($e['id']) : InvoiceLib::getById($e['id']);

		return [
			$e['priceIncludingVat'],
			\payment\PaymentTransactionLib::getAll($e)
				->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::PAID)
				->reduce(fn(\payment\Payment $ePayment, float $amount) => $amount + $ePayment['amountIncludingVat'], 0.0),
		];

	}

	/** L'historique de la redevabilité, sans build() : il refuserait les choix que l'écran ne propose plus. Le réglage du jour suit. */
	private function setHistory(array $choices): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		$current = NULL;

		foreach($choices as $effectiveAt => $hasVat) {

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $hasVat],
				'effectiveAt' => $effectiveAt,
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

			if($effectiveAt <= \Clock::date()) {
				$current = $hasVat;
			}

		}

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $current);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Le régime de TVA de l'exercice en cours et du précédent, posés dans la mémoire que lit le produit. NULL pour une année sans exercice. */
	private function setVatSystem(?string $vatSystem, ?string $vatSystemBefore = NULL): void {

		$cFinancialYear = new \Collection();

		foreach([[2, '2026', $vatSystem], [1, '2025', $vatSystemBefore]] as [$id, $year, $vatSystemYear]) {
			if($vatSystemYear !== NULL) {
				$cFinancialYear[$id] = new \financialYear\FinancialYear(['id' => $id, 'startDate' => $year.'-01-01', 'endDate' => $year.'-12-31', 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE, 'vatSystem' => $vatSystemYear, 'vatFrequency' => \financialYear\FinancialYear::ANNUALLY]);
			}
		}

		new \ReflectionProperty(\financialYear\FinancialYearLib::class, 'cAllByStructure')->setValue(NULL, [$this->eStructure['id'] => $cFinancialYear]);

	}

	/** Une vente livrée ce jour-là, d'articles à 20 € au taux de 5,5 %, enregistrée quand la structure était redevable ou non. */
	private function createSaleAt(string $deliveredAt, bool $hasVat, array $properties = [], float $number = 1.0, \product\Product $eProduct = new \product\Product()): Sale {

		$hasVatCurrent = $this->eStructure->conf()['hasVat'];

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVat);

		$eSale = $this->createSale(properties: $properties + ['deliveredAt' => $deliveredAt]);
		$this->createItem($eSale, $eProduct, $number, 20.0);

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVatCurrent);

		$eSale = SaleLib::getById($eSale['id']);

		$this->assertEquals([$hasVat, $hasVat], [$eSale['hasVat'], $eSale['vat'] > 0.0], 'décor : la vente du '.$deliveredAt);

		return $eSale;

	}

	/** La même avec 6 € de livraison, au taux donné ou à celui que la vente lui calcule. */
	private function createSaleShipped(string $deliveredAt, bool $hasVat, ?float $shippingVatRate, string $preparationStatus = Sale::DELIVERED): Sale {

		$eSale = $this->createSaleAt($deliveredAt, $hasVat, ['preparationStatus' => $preparationStatus]);

		SaleLib::update($eSale->merge(['shipping' => 6.0, 'shippingVatRate' => $shippingVatRate]), ['shipping', 'shippingVatRate']);

		$eSale = SaleLib::getById($eSale['id']);

		$this->assertEquals([6.0, 26.0], [$eSale['shipping'], $eSale['priceIncludingVat']], 'décor : la vente avec livraison');

		return $eSale;

	}

	private function set(Sale $eSale, array $properties): void {
		$this->assertEquals(1, Sale::model()->whereId($eSale['id'])->update($properties), 'décor : la vente reçoit '.implode(', ', array_keys($properties)));
	}

	/** Entre deux cas d'un même test : aucune vente du précédent n'est plus à corriger. */
	private function cancelSales(): void {
		Sale::model()->whereStructure($this->eStructure)->update(['preparationStatus' => Sale::CANCELED]);
	}

	private function setInvoice(Invoice $eInvoice, array $properties): void {
		$this->assertEquals(1, Invoice::model()->whereId($eInvoice['id'])->update($properties), 'décor : la facture reçoit '.implode(', ', array_keys($properties)));
	}

	private function pay(Sale|Invoice $e, float $amount, string $paidAt, bool $updatable = FALSE, \payment\Method $eMethod = new \payment\Method()): void {

		if($eMethod->empty()) {
			$eMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new Customer())->first();
		}

		\payment\PaymentTransactionLib::addCollection(($e instanceof Sale) ? SaleLib::getById($e['id']) : InvoiceLib::getById($e['id']), new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'updatable' => $updatable,
			'paidAt' => $paidAt,
		])]));

	}

	private function setPayment(Sale|Invoice $e, array $properties): void {

		$this->assertEquals(1, \payment\Payment::model()->where(($e instanceof Sale) ? 'sale' : 'invoice', $e)->update($properties), 'décor : le règlement reçoit '.implode(', ', array_keys($properties)));

	}

	/** Ce que la page prépare pour l'administrateur de la structure. */
	private function open(string $page, string $name, array $input): \stdClass {

		$thrown = $this->replayPage($page, $name, 'GET', \user\ConnectionLib::getOnline(), $input + ['id' => (string)$this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, $page.' '.$name.' : '.$this->describeThrown($thrown));

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	/** Ce que le formulaire affiche sous la date saisie, avant l'enregistrement. */
	private function weigh(array $input): string {

		$data = $this->open('structure/configuration', 'vatWeigh', $input + ['field' => 'hasVat']);

		$salesToCorrect = ($data->salesToCorrect > 0) ? new VatChangeUi()->getAfter($data->salesToCorrect, $data->value, $data->salesFrom, $data->effectiveAt) : '';

		return new \structure\ConfigurationUi()->getVatWeigh($data->field, $data->cConfigurationHistory, $data->cDeclaration, $salesToCorrect);

	}

	private function getLinks(string $h): array {
		return array_map(fn(\Dom\Element $a) => $a->getAttribute('href'), iterator_to_array(self::parseRendered($h)->querySelectorAll('a[href]'), FALSE));
	}

	/** Ce que le bouton de ce changement envoie, lu sur l'écran TVA : ses attributs `post-*`, comme le fait le navigateur. */
	private function getIgnoreInput(string $date): array {

		$h = new VatChangeUi()->getToCorrect($this->eStructure, $this->open('structure/configuration', 'updateVat', [])->vatToCorrect);
		$button = self::parseRendered($h)->querySelector('a[data-ajax="/structure/configuration:doIgnoreVatSales"][post-date="'.$date.'"]');

		$this->assertTrue($button !== NULL, 'décor : le bouton du '.$date);

		$input = [];

		foreach($button?->attributes ?? [] as $attribute) {
			if(str_starts_with($attribute->name, 'post-')) {
				$input[substr($attribute->name, 5)] = $attribute->value;
			}
		}

		return $input;

	}

	/** La demande de ne plus signaler ces ventes, et le message que lit l'utilisateur. */
	private function ignore(array $input, string $case): ?string {

		$thrown = $this->replayPage('structure/configuration', 'doIgnoreVatSales', 'POST', \user\ConnectionLib::getOnline(), $input);

		if($thrown instanceof \FailAction) {
			return \FailAction::class.' '.\structure\AlertUi::getError(preg_replace('/^structure\\\\/', '', $thrown->getMessage()), []);
		}

		$this->assertTrue($thrown instanceof \ReloadAction, $case.' : '.$this->describeThrown($thrown));

		return \structure\AlertUi::getSuccess(new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown));

	}

	/** Par changement en vigueur, l'heure de la demande de ne plus signaler ses ventes, relue en base. */
	private function getIgnoredAt(): array {

		return array_column(\structure\ConfigurationHistory::model()
			->select(['effectiveAt', 'salesIgnoredAt'])
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->whereOverwrittenBy(NULL)
			->sort(['effectiveAt' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\structure\ConfigurationHistory $e) => $e->extracts(['effectiveAt', 'salesIgnoredAt'])), 'salesIgnoredAt', 'effectiveAt');

	}

	/** Une heure après la demande : à la seconde près, la vente pourrait déjà porter la valeur, et `set()` ne changerait rien. */
	private function getAfter(string $ignoredAt): string {
		return date('Y-m-d H:i:s', strtotime($ignoredAt.' + 1 hour'));
	}

	/** Les changements que l'écran TVA puis la liste des ventes signalent. */
	private function getShownChanges(): array {

		return [
			array_keys($this->open('structure/configuration', 'updateVat', [])->vatToCorrect),
			array_keys($this->open('selling/index', '/ferme/{id}/ventes', [])->vatToCorrect),
		];

	}

	/** Par bloc, la date que le bouton envoie, son texte et la question posée avant l'envoi. */
	private function getIgnoreButtons(string $page = 'structure/configuration', string $name = 'updateVat'): array {

		$h = new VatChangeUi()->getToCorrect($this->eStructure, $this->open($page, $name, [])->vatToCorrect);

		return array_map(
			fn(\Dom\Element $a) => [$a->getAttribute('post-date'), $this->readText($a), $a->getAttribute('data-confirm')],
			iterator_to_array(self::parseRendered($h)->querySelectorAll('a[data-ajax="/structure/configuration:doIgnoreVatSales"][post-id="'.$this->eStructure['id'].'"]'), FALSE)
		);

	}

	/** Ce que la TVA d'une vente laisse en base, pour montrer qu'aucune n'a bougé. */
	private function readSales(): array {

		return Sale::model()
			->select(['id', 'hasVat', 'vat', 'vatByRate', 'priceIncludingVat', 'priceExcludingVat', 'preparationStatus', 'invoice'])
			->whereStructure($this->eStructure)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Sale $eSale) => json_encode($eSale));

	}

	/** Un membre qui vend sans gérer la structure. */
	private function createSeller(): \user\User {

		// Vingt caractères au plus (`structure.yml`), uniques dans la structure
		$eRole = new \structure\Role([
			'structure' => $this->eStructure,
			'name' => 'Vente '.substr(uniqid(), -8),
			'fqn' => NULL,
			'admin' => FALSE,
			'selling' => TRUE,
			'accounting' => \structure\Role::DENIED,
		]);

		// Sans build() : il jugerait le nom et les droits que saisit le gérant ; le test pose le seul droit qu'il éprouve
		\structure\RoleLib::create($eRole);

		$eUser = $this->getUser();

		// Sans build() : un membre vient d'une invitation acceptée, dont le test n'éprouve rien
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructure,
			'role' => $eRole,
			'status' => \structure\Member::IN,
		]));

		\structure\MemberLib::clearCache();

		return \user\UserLib::getById($eUser['id']);

	}

}
?>
