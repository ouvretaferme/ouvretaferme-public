<?php
namespace selling;

/**
 * La facture d'une vente enregistrée avec TVA, sans aucun montant de TVA (`Sale::hasVat` à TRUE, `Sale::vat` à 0), quand sa
 * structure est sortie de la TVA : elle a la mention « TVA non applicable, art. 293 B du CGI » si la structure l'a cochée
 * (`InvoiceLib::fillVatMentions()`). La vente vient d'avant la sortie, et le taux de ses articles a été remis à 0 %.
 *
 * Sont lus sur chaque facture la base, l'API, le PDF, l'UBL et le CII, qui doivent dire la même chose. L'UBL et le CII disent
 * la franchise que la mention soit cochée ou non.
 *
 * Le régime est celui de la livraison, et non celui du jour où la vente est facturée (`VatRegimeLib`) : un changement au
 * 01/01 est joué dans les deux sens, avec l'acompte, la finale, l'avoir, l'abonnement et l'XML refait après lui.
 *
 * L'absence des mentions d'exigibilité sur cette facture est éprouvée dans `InvoiceCashChargeability`, l'avoir d'une vente
 * taxée ou sans TVA dans `CreditNoteVatRegime`.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(), et la configuration relue en base ensuite.
 *
 * Lancement : dev/test package=selling file=InvoiceArticle293
 */
class InvoiceArticle293Test extends \pass\InvoiceContentFixtureTest {

	private const MENTION = 'TVA non applicable, art. 293 B du CGI.';

	/** Ce que la facture enregistre de son régime, rendu aussi par l'API. */
	private const PROPERTIES = ['hasVat', 'priceIncludingVat', 'vat', 'mentionArticle293'];

	/** Les catégories de TVA du document électronique, puis le code de leur motif d'exonération. */
	private const EXEMPT = ['E 0', 'VATEX-FR-FRANCHISE'];

	/** Un redevable qui vend à 0 % : le document n'a pas de motif. */
	private const LIABLE = ['E 0', NULL];

	/** Le changement de régime, un jour d'avant et un jour d'après, un mercredi l'un et l'autre (`setToday()`). */
	private const CHANGE = '2027-01-01';
	private const BEFORE = '2026-12-16';
	private const AFTER = '2027-01-20';

	/** Les documents écrits dans le stockage par le cas, que l'annulation de la transaction ne retire pas. */
	private array $hashes = [];

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	public function setUp(): void {

		parent::setUp();

		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$this->setToday();

	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

		ConfigurationLib::forget($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** La sortie, puis les articles remis à 0 % : la facture a la mention. La vente laissée telle quelle garde sa TVA, sans elle. */
	public function testASaleSetToZeroAfterTheExitHasTheMention(): void {

		$this->setRegime(TRUE, FALSE);

		$eSale = $this->createSaleWithItem();
		$eSaleTaxed = $this->createSaleWithItem();

		$this->setRegime(FALSE, TRUE);
		$this->setRateToZero($eSale);

		$this->assertInvoice([TRUE, 20.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($eSale), 'articles remis à 0 %');
		$this->assertInvoice([TRUE, 20.0, 1.04, FALSE], ['S 5.5', NULL], $this->createInvoice($eSaleTaxed), 'vente laissée à 5,5 %');

	}

	/**
	 * Décochée, la mention n'est jamais ajoutée : un exploitant agricole hors TVA n'est pas dans la franchise de l'article 293 B,
	 * et sa facture à zéro ne doit pas la citer.
	 */
	public function testTheSettingDecidesOfTheMention(): void {

		$this->setRegime(TRUE, FALSE);

		$eSale = $this->createSaleWithItem();

		$this->setRegime(FALSE, FALSE);
		$this->setRateToZero($eSale);

		$this->assertInvoice([TRUE, 20.0, 0.0, FALSE], self::EXEMPT, $this->createInvoice($eSale), 'mention décochée');

	}

	/** Un redevable qui vend à 0 % n'est pas en franchise, même s'il a laissé la mention cochée. */
	public function testALiableStructureHasNoMention(): void {

		$this->setRegime(TRUE, TRUE);

		$eSale = $this->createSaleWithItem();
		$this->setRateToZero($eSale);

		$this->assertInvoice([TRUE, 20.0, 0.0, FALSE], ['E 0', NULL], $this->createInvoice($eSale), 'redevable');

	}

	/** Une vente taxée et une vente à zéro sur la même facture : elle a de la TVA, donc pas la mention. Deux ventes à zéro l'ont. */
	public function testGroupedSales(): void {

		$this->setRegime(TRUE, FALSE);

		[$eSaleTaxed, $eSaleZero, $eSaleZeroFirst, $eSaleZeroSecond] = [$this->createSaleWithItem(), $this->createSaleWithItem(), $this->createSaleWithItem(), $this->createSaleWithItem()];

		$this->setRegime(FALSE, TRUE);

		foreach([$eSaleZero, $eSaleZeroFirst, $eSaleZeroSecond] as $eSale) {
			$this->setRateToZero($eSale);
		}

		$this->assertInvoice([TRUE, 40.0, 1.04, FALSE], ['S 5.5, E 0', NULL], $this->createInvoice($eSaleTaxed, $eSaleZero), 'une vente taxée et une vente à zéro');
		$this->assertInvoice([TRUE, 40.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($eSaleZeroFirst, $eSaleZeroSecond), 'deux ventes à zéro');

	}

	/** La facture d'acompte et la facture finale ont chacune la mention, et l'avoir de l'acompte reprend la sienne. */
	public function testADepositAndItsFinal(): void {

		$this->setRegime(TRUE, FALSE);

		[$eSale, $eSaleCanceled] = [$this->createSaleWithItem(Sale::CONFIRMED), $this->createSaleWithItem(Sale::CONFIRMED)];

		$this->setRegime(FALSE, TRUE);

		$this->setRateToZero($eSale);
		$this->setRateToZero($eSaleCanceled);

		$eInvoiceDeposit = $this->createInvoiceDeposit($eSale, 5.0);

		$this->assertInvoice([TRUE, 5.0, 0.0, TRUE], self::EXEMPT, $eInvoiceDeposit, 'l\'acompte');

		self::setGenerated($eInvoiceDeposit);
		$this->assertTrue(SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::DELIVERED), 'la vente est livrée');

		$eInvoice = $this->createInvoice($eSale);

		$this->assertEquals([$eInvoiceDeposit['id']], $eInvoice['deposits'], 'prémisse : la facture finale déduit l\'acompte');
		$this->assertInvoice([TRUE, 20.0, 0.0, TRUE], self::EXEMPT, $eInvoice, 'la facture finale');

		$eInvoiceDeposit = $this->createInvoiceDeposit($eSaleCanceled, 5.0);
		self::setGenerated($eInvoiceDeposit);

		$eInvoiceCredit = InvoiceLib::createDepositCreditNote(InvoiceLib::getById($eInvoiceDeposit['id']), new \payment\Payment([
			'method' => $this->getMethod(),
			'paidAt' => \Clock::date(),
		]), \Clock::date());

		$this->assertInvoice([TRUE, -5.0, 0.0, TRUE], self::EXEMPT, $eInvoiceCredit, 'l\'avoir de l\'acompte');

	}

	/** L'avoir a la mention cochée ce jour-là, et celle de la facture qu'il corrige quand la case est décochée depuis. */
	public function testACreditNote(): void {

		$this->setRegime(TRUE, FALSE);

		[$eSaleChecked, $eSaleUnchecked] = [$this->createSaleWithItem(), $this->createSaleWithItem()];

		$this->setRegime(FALSE, TRUE);

		$this->setRateToZero($eSaleChecked);
		self::setGenerated($this->createInvoice($eSaleChecked));

		$this->assertInvoice([TRUE, -10.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSaleChecked['id']))), 'mention cochée');

		$this->setRegime(FALSE, FALSE);

		$this->setRateToZero($eSaleUnchecked);
		self::setGenerated($this->createInvoice($eSaleUnchecked));

		$this->assertInvoice([TRUE, -10.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSaleChecked['id']))), 'mention décochée depuis la facture');
		$this->assertInvoice([TRUE, -10.0, 0.0, FALSE], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSaleUnchecked['id']))), 'la facture corrigée ne l\'avait pas');

	}

	/**
	 * « Modifier la facture » refait le PDF d'une facture émise, que son client a déjà reçu : elle garde la mention qu'elle avait,
	 * ou son absence, quand le réglage a changé depuis.
	 */
	public function testAnIssuedInvoiceKeepsItsMention(): void {

		// Le rendu du PDF passe par une adresse de www.dev, qui ne voit pas la transaction du test
		\main\PdfLib::setBlank(TRUE);

		foreach([TRUE, FALSE] as $isChecked) {

			$this->setRegime(TRUE, FALSE);

			$eSale = $this->createSaleWithItem();

			$this->setRegime(FALSE, $isChecked);
			$this->setRateToZero($eSale);

			$eInvoice = $this->createInvoice($eSale);

			$this->assertEquals(200, $this->callApi('PATCH', 'invoice/{id}/confirm', get: ['id' => $eInvoice['id']])['status'], 'prémisse : le PDF est demandé');

			InvoiceLib::generate($this->readWithSales($eInvoice));

			$contentId = $this->readContentId($eInvoice);

			$this->setRegime(FALSE, $isChecked === FALSE);

			InvoiceLib::regenerate($this->readWithSales($eInvoice));

			$label = 'mention cochée le jour de la facture : '.json_encode($isChecked);

			$this->assertDiffer($contentId, $this->readContentId($eInvoice), 'témoin : le PDF est refait, '.$label);
			$this->assertInvoice([TRUE, 20.0, 0.0, $isChecked], self::EXEMPT, $eInvoice, $label);

		}

	}

	/**
	 * Facturée après le changement, une vente à 0 % livrée avant lui a le régime d'avant, et une vente livrée après a le
	 * nouveau. Décochée, comme chez une structure au régime agricole, la mention n'est ajoutée d'aucun côté.
	 */
	public function testTheRegimeIsTheOneOfTheDelivery(): void {

		foreach([TRUE, FALSE] as $hasVatBefore) {

			foreach([TRUE, FALSE] as $isChecked) {

				$sales = [
					[$this->createSaleZero('2026-12-20'), $hasVatBefore],
					[$this->createSaleZero('2027-01-10'), $hasVatBefore === FALSE],
				];

				$this->setDay(self::AFTER, $hasVatBefore, $isChecked);

				foreach($sales as [$eSale, $isLiable]) {
					$this->assertInvoice(
						[TRUE, 20.0, 0.0, ($isLiable === FALSE and $isChecked)],
						$isLiable ? self::LIABLE : self::EXEMPT,
						$this->createInvoice($eSale),
						'livrée le '.$eSale['deliveredAt'].', redevable avant : '.json_encode($hasVatBefore).', mention cochée : '.json_encode($isChecked)
					);
				}

			}

		}

	}

	/** L'acompte et son avoir ont le régime de la date de l'acompte. La finale a celui de la livraison. */
	public function testTheFinalFollowsTheDeliveryAndNotTheDeposit(): void {

		$scenarios = [];

		foreach([TRUE, FALSE] as $hasVatBefore) {

			$scenario = ['hasVatBefore' => $hasVatBefore, 'sales' => [], 'invoicesDeposit' => []];

			foreach(['2026-12-20', '2027-01-10', '2027-01-11'] as $deliveredAt) {

				$eSale = $this->createSaleZero($deliveredAt, Sale::CONFIRMED);

				$this->setDay(self::BEFORE, $hasVatBefore);

				$eInvoiceDeposit = $this->createInvoiceDeposit($eSale, 5.0);
				$this->assertInvoice([TRUE, 5.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $eInvoiceDeposit, 'l\'acompte, redevable avant : '.json_encode($hasVatBefore));
				self::setGenerated($eInvoiceDeposit);

				$scenario['sales'][] = $eSale;
				$scenario['invoicesDeposit'][] = $eInvoiceDeposit;

			}

			$scenarios[] = $scenario;

		}

		// Les acomptes des deux sens d'abord : une facture ne se date pas d'avant la dernière
		foreach($scenarios as ['hasVatBefore' => $hasVatBefore, 'sales' => [$eSaleBefore, $eSaleAfter], 'invoicesDeposit' => [2 => $eInvoiceDeposit]]) {

			$this->setDay(self::AFTER, $hasVatBefore);

			$label = ', redevable avant : '.json_encode($hasVatBefore);

			foreach([[$eSaleBefore, $hasVatBefore], [$eSaleAfter, $hasVatBefore === FALSE]] as [$eSale, $isLiable]) {

				$this->assertTrue(SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::DELIVERED), 'la vente est livrée');

				$eInvoice = $this->createInvoice($eSale);

				$this->assertEquals(1, count($eInvoice['deposits']), 'prémisse : la finale déduit l\'acompte');
				$this->assertInvoice([TRUE, 20.0, 0.0, $isLiable === FALSE], $isLiable ? self::LIABLE : self::EXEMPT, $eInvoice, 'la finale, livrée le '.$eSale['deliveredAt'].$label);

			}

			$eInvoiceCredit = InvoiceLib::createDepositCreditNote(InvoiceLib::getById($eInvoiceDeposit['id']), new \payment\Payment([
				'method' => $this->getMethod(),
				'paidAt' => \Clock::date(),
			]), \Clock::date());

			$this->assertInvoice([TRUE, -5.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $eInvoiceCredit, 'l\'avoir de l\'acompte'.$label);

		}

	}

	/**
	 * Une vente enregistrée en franchise, dont l'acompte a la mention, et facturée après l'entrée dans la TVA : livrée avant,
	 * sa finale a la mention. Livrée après, elle n'est plus en franchise, et sa finale ne l'a pas.
	 */
	public function testASaleRecordedInExemptionAndDeliveredAfterTheEntry(): void {

		$this->setDay(self::BEFORE, FALSE);

		$sales = [];

		foreach(['2026-12-20', '2027-01-10'] as $deliveredAt) {

			$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED, 'deliveredAt' => $deliveredAt]);
			$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

			$eInvoiceDeposit = $this->createInvoiceDeposit($eSale, 5.0);

			$this->assertInvoice([FALSE, 5.0, 0.0, TRUE], self::EXEMPT, $eInvoiceDeposit, 'l\'acompte');
			self::setGenerated($eInvoiceDeposit);

			$sales[$deliveredAt] = $eSale;

		}

		$this->setDay(self::AFTER, FALSE);

		$mentions = [];

		foreach($sales as $deliveredAt => $eSale) {

			$this->assertTrue(SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::DELIVERED), 'la vente est livrée');

			$eInvoice = $this->createInvoice($eSale);

			$this->assertEquals([FALSE, 0.0], [$eInvoice['hasVat'], $eInvoice['vat']], 'prémisse : la finale est sans TVA');

			$mentions[$deliveredAt] = $eInvoice['mentionArticle293'];

		}

		$this->assertEquals(['2026-12-20' => TRUE, '2027-01-10' => FALSE], $mentions, 'la mention de la finale, selon la livraison');

	}

	/**
	 * Une vente enregistrée en franchise et facturée sans la mention, que la structure coche ensuite : livrée avant l'entrée dans
	 * la TVA, son avoir l'a. Livrée après, elle n'est plus en franchise, et son avoir ne l'a pas.
	 */
	public function testTheCreditNoteDoesNotCopyAnOmittedMention(): void {

		$this->setDay(self::BEFORE, FALSE, FALSE);

		$sales = [];

		foreach(['2026-12-20', '2027-01-10'] as $deliveredAt) {

			$sales[$deliveredAt] = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED, 'deliveredAt' => $deliveredAt]);
			$this->createItem($sales[$deliveredAt], number: 2.0, unitPrice: 10.0);

		}

		$this->setDay(self::AFTER, FALSE, FALSE);

		foreach($sales as $deliveredAt => $eSale) {

			$this->assertTrue(SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::DELIVERED), 'la vente est livrée');

			$eInvoice = $this->createInvoice($eSale);

			$this->assertInvoice([FALSE, 20.0, 0.0, FALSE], self::EXEMPT, $eInvoice, 'la facture d\'une vente livrée le '.$deliveredAt);
			self::setGenerated($eInvoice);

		}

		$this->setDay(self::AFTER, FALSE, TRUE);

		foreach(['2026-12-20' => TRUE, '2027-01-10' => FALSE] as $deliveredAt => $hasMention) {
			$this->assertInvoice([FALSE, -10.0, 0.0, $hasMention], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($sales[$deliveredAt]['id']))), 'l\'avoir d\'une vente livrée le '.$deliveredAt);
		}

	}

	/**
	 * Une vente enregistrée avec TVA, à 0 % : son avoir de janvier a la mention de la facture de décembre qu'il corrige, ou n'en
	 * a pas comme elle, que la structure l'ait cochée ou décochée depuis. Celui d'une vente de janvier fait témoin.
	 */
	public function testTheCreditNoteFollowsTheInvoiceItCorrects(): void {

		$scenarios = [];

		foreach([[TRUE, TRUE], [TRUE, FALSE], [FALSE, TRUE], [FALSE, FALSE]] as [$hasVatBefore, $isChecked]) {

			[$eSaleBefore, $eSaleAfter] = [$this->createSaleZero(self::BEFORE), $this->createSaleZero('2027-01-10')];

			$this->setDay(self::BEFORE, $hasVatBefore);

			$eInvoice = $this->createInvoice($eSaleBefore);
			$this->assertInvoice([TRUE, 20.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $eInvoice, 'la facture de décembre, redevable avant : '.json_encode($hasVatBefore));
			self::setGenerated($eInvoice);

			$scenarios[] = [$hasVatBefore, $isChecked, $eSaleBefore, $eSaleAfter];

		}

		foreach($scenarios as [$hasVatBefore, $isChecked, $eSaleBefore, $eSaleAfter]) {

			$label = ', redevable avant : '.json_encode($hasVatBefore).', mention cochée depuis : '.json_encode($isChecked);

			$this->setDay(self::AFTER, $hasVatBefore, $isChecked);
			self::setGenerated($this->createInvoice($eSaleAfter));

			$this->assertInvoice([TRUE, -10.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSaleBefore['id']))), 'son avoir'.$label);
			$this->assertInvoice([TRUE, -10.0, 0.0, ($hasVatBefore and $isChecked)], $hasVatBefore ? self::EXEMPT : self::LIABLE, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSaleAfter['id']))), 'témoin : l\'avoir d\'une vente de janvier'.$label);

		}

	}

	/** L'entrée dans la TVA sans historique, puis la mention décochée : l'avoir a encore celle de la facture qu'il corrige. */
	public function testTheCreditNoteKeepsTheMentionWithoutHistory(): void {

		$eSale = $this->createSaleZero(self::BEFORE);

		$this->setRegime(FALSE, TRUE);

		$eInvoice = $this->createInvoice($eSale);
		$this->assertInvoice([TRUE, 20.0, 0.0, TRUE], self::EXEMPT, $eInvoice, 'la facture');
		self::setGenerated($eInvoice);

		$this->setRegime(TRUE, FALSE);

		$this->assertInvoice([TRUE, -10.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id']))), 'son avoir');

	}

	/**
	 * Une vente à 0 % enregistrée avec TVA et facturée sans la mention, que la structure coche ensuite : son avoir l'a si
	 * l'historique du réglage dit la franchise à la date de la vente.
	 */
	public function testTheHistoryTellsAnOmittedMention(): void {

		$sales = [];

		foreach([FALSE, TRUE] as $hasVatBefore) {

			$eSale = $this->createSaleZero(self::BEFORE);

			$this->setDay(self::BEFORE, $hasVatBefore, FALSE);

			$eInvoice = $this->createInvoice($eSale);
			$this->assertInvoice([TRUE, 20.0, 0.0, FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $eInvoice, 'la facture, redevable avant : '.json_encode($hasVatBefore));
			self::setGenerated($eInvoice);

			$sales[] = [$hasVatBefore, $eSale];

		}

		foreach($sales as [$hasVatBefore, $eSale]) {

			$this->setDay(self::AFTER, $hasVatBefore, TRUE);

			$this->assertInvoice([TRUE, -10.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id']))), 'son avoir, redevable avant : '.json_encode($hasVatBefore));

		}

	}

	/** Un redevable a facturé une vente à 0 % sans mention, puis sort de la TVA sans historique : cochée depuis, elle n'est pas sur l'avoir. */
	public function testTheCreditNoteOfALiableStructureHasNoMentionWithoutHistory(): void {

		$eSale = $this->createSaleZero(self::BEFORE);

		$this->setRegime(TRUE, FALSE);

		$eInvoice = $this->createInvoice($eSale);
		$this->assertInvoice([TRUE, 20.0, 0.0, FALSE], self::LIABLE, $eInvoice, 'la facture');
		self::setGenerated($eInvoice);

		$this->setRegime(FALSE, TRUE);

		$this->assertInvoice([TRUE, -10.0, 0.0, FALSE], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id']))), 'son avoir');

	}

	/**
	 * Un acompte facturé sans la mention, que la structure coche ensuite : son avoir l'a quand l'acompte était en franchise, ce
	 * que dit sa vente ou l'historique du réglage, et ne l'a pas quand il était le 0 % d'un redevable.
	 */
	public function testTheCreditNoteOfADepositDoesNotCopyAnOmittedMention(): void {

		$cases = [
			'une vente en franchise' => [FALSE, [], TRUE],
			'le 0 % d\'un redevable' => [TRUE, [], FALSE],
			'un 0 % que l\'historique dit en franchise' => [TRUE, ['2026-01-01' => FALSE], TRUE],
		];

		foreach($cases as $label => [$hasVat, $history, $hasMention]) {

			$this->setRegime($hasVat, FALSE);

			if($hasVat) {
				$eSale = $this->createSaleWithItem(Sale::CONFIRMED);
				$this->setRateToZero($eSale);
			} else {
				$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED, 'deliveredAt' => \Clock::date()]);
				$this->createItem($eSale, number: 2.0, unitPrice: 10.0);
			}

			$this->setHistory($history);

			$eInvoiceDeposit = $this->createInvoiceDeposit($eSale, 5.0);
			$this->assertInvoice([$hasVat, 5.0, 0.0, FALSE], ($hasVat and $history === []) ? self::LIABLE : self::EXEMPT, $eInvoiceDeposit, 'l\'acompte, '.$label);
			self::setGenerated($eInvoiceDeposit);

			$this->setRegime(FALSE, TRUE);
			$this->setHistory($history);

			$eInvoiceCredit = InvoiceLib::createDepositCreditNote(InvoiceLib::getById($eInvoiceDeposit['id']), new \payment\Payment([
				'method' => $this->getMethod(),
				'paidAt' => \Clock::date(),
			]), \Clock::date());

			$this->assertInvoice([$hasVat, -5.0, 0.0, $hasMention], self::EXEMPT, $eInvoiceCredit, 'l\'avoir de l\'acompte, '.$label);

		}

	}

	/**
	 * Un acompte facturé avec de la TVA, une sortie enregistrée ensuite avec un effet antérieur, et la vente remise à 0 % :
	 * l'avoir rend la TVA de l'acompte, et n'a donc pas la mention.
	 */
	public function testTheCreditNoteOfATaxedDepositHasNoMention(): void {

		$this->setRegime(TRUE, FALSE);

		$eSale = $this->createSaleWithItem(Sale::CONFIRMED);

		$eInvoiceDeposit = $this->createInvoiceDeposit($eSale, 5.0);
		$this->assertEquals([TRUE, 5.0, 0.26, FALSE], $this->readMention($eInvoiceDeposit), 'l\'acompte');
		self::setGenerated($eInvoiceDeposit);

		$this->setRateToZero($eSale);
		$this->setRegime(FALSE, TRUE);
		$this->setHistory(['2026-01-01' => FALSE]);

		$eInvoiceCredit = InvoiceLib::createDepositCreditNote(InvoiceLib::getById($eInvoiceDeposit['id']), new \payment\Payment([
			'method' => $this->getMethod(),
			'paidAt' => \Clock::date(),
		]), \Clock::date());

		$this->assertEquals([TRUE, -5.0, -0.26, FALSE], $this->readMention($eInvoiceCredit), 'l\'avoir de l\'acompte');

	}

	/** Facturée en décembre, une vente livrée en janvier a le régime de décembre, et son avoir de janvier aussi. */
	public function testTheCreditNoteOfASaleInvoicedBeforeItsDelivery(): void {

		$sales = [];

		foreach([TRUE, FALSE] as $hasVatBefore) {

			$eSale = $this->createSaleZero('2027-01-10');

			$this->setDay(self::BEFORE, $hasVatBefore, FALSE);

			$eInvoice = $this->createInvoice($eSale);
			$this->assertInvoice([TRUE, 20.0, 0.0, FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $eInvoice, 'la facture, redevable avant : '.json_encode($hasVatBefore));
			self::setGenerated($eInvoice);

			$sales[] = [$eSale, $hasVatBefore];

		}

		foreach($sales as [$eSale, $hasVatBefore]) {

			$this->setDay(self::AFTER, $hasVatBefore, FALSE);

			$this->assertInvoice([TRUE, -10.0, 0.0, FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id']))), 'son avoir, redevable avant : '.json_encode($hasVatBefore));

		}

	}

	/** La copie d'une vente de décembre, faite et livrée en janvier, est une vente de janvier : elle ne corrige rien. */
	public function testACopyIsNotACorrection(): void {

		$eSale = $this->createSaleZero(self::BEFORE);

		$this->setDay(self::AFTER, TRUE);

		$eSaleCopy = $this->duplicate($eSale);

		$this->assertTrue($eSaleCopy['duplicateOf']->is($eSale), 'prémisse : la copie désigne la vente dont elle vient');
		$this->assertInvoice([FALSE, 10.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($eSaleCopy), 'la copie');

		$eSale = $this->createSaleZero(self::BEFORE);

		$this->setDay(self::AFTER, FALSE);

		$sales = [$this->duplicate($eSale), $this->duplicate($eSale), $this->createCreditNoteOf(SaleLib::getById($eSale['id']))];

		$this->assertInvoice([TRUE, 10.0, 0.0, FALSE], self::LIABLE, $this->createInvoice(...$sales), 'deux copies facturées avec l\'avoir de leur vente');

	}

	/** Un proforma n'est pas une facture corrigée : l'avoir de sa vente suit le réglage du jour, coché depuis. */
	public function testTheCreditNoteOfAProforma(): void {

		$eSale = $this->createSaleZero(self::BEFORE);

		$this->setDay(self::BEFORE, FALSE, FALSE);
		$this->assertInvoice([TRUE, 20.0, 0.0, FALSE], self::EXEMPT, $this->createInvoice($eSale), 'le proforma');

		$this->setDay(self::BEFORE, FALSE);
		$this->assertInvoice([TRUE, -10.0, 0.0, TRUE], self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id']))), 'l\'avoir');

	}

	/** Sans facture à corriger, l'avoir de janvier a le régime de la livraison de sa vente, en décembre. */
	public function testTheCreditNoteOfASaleWithoutInvoice(): void {

		foreach([TRUE, FALSE] as $hasVatBefore) {

			$eSale = $this->createSaleZero(self::BEFORE);

			$this->setDay(self::AFTER, $hasVatBefore);

			$this->assertInvoice([TRUE, -10.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id']))), 'redevable avant : '.json_encode($hasVatBefore));

		}

	}

	/**
	 * L'XML d'une facture de décembre, refait en janvier, est celui de décembre au caractère près : dans les deux sens, avec la
	 * mention ou sans elle, chez une structure qui a un numéro de TVA. L'historique de décembre date déjà le réglage, ou la
	 * structure n'a encore fait aucun choix et son premier, au 01/01, pose aussi l'origine.
	 *
	 * Limite connue : une facture sans la mention, d'une date où l'historique ne dit rien, suit le réglage du jour, et son XML
	 * change avec lui. C'est le cas quand le premier choix n'a pas posé d'origine (`ConfigurationHistoryLib::putOrigin()`).
	 */
	public function testTheXmlOfDecemberIsTheSameInJanuary(): void {

		$build = fn(Invoice $eInvoice): array => [$this->buildUbl(...$this->getElectronic($eInvoice)), $this->buildCii(...$this->getElectronic($eInvoice))];
		$hasVatNumber = fn(array $documents): array => array_map(fn(string $xml) => str_contains($xml, 'FR11123456789'), $documents);

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'vatNumber', 'FR11123456789');

		foreach([TRUE, FALSE] as $hasVatBefore) {

			$hasVatAfter = ($hasVatBefore === FALSE);

			foreach([TRUE, FALSE] as $isChecked) {

				foreach(['historique complet', 'premier choix avec son origine', 'premier choix sans origine', 'aucun choix'] as $case) {

					$label = $case.', redevable avant : '.json_encode($hasVatBefore).', mention cochée en décembre : '.json_encode($isChecked);

					$eSale = $this->createSaleZero(self::BEFORE);

					if($case === 'historique complet') {
						$this->setDay(self::BEFORE, $hasVatBefore, $isChecked);
					} else {
						$this->setRegime($hasVatBefore, $isChecked);
					}

					$eInvoice = $this->createInvoice($eSale);
					self::setGenerated($eInvoice);

					$documents = $build($eInvoice);

					$this->assertEquals([$hasVatBefore, $hasVatBefore], $hasVatNumber($documents), 'témoin : seul un redevable donne son numéro de TVA, '.$label);

					$this->setDay(self::AFTER, $hasVatBefore, $isChecked === FALSE);

					switch($case) {

						case 'premier choix avec son origine' :
							$this->setHistory([]);
							$this->setClock(self::BEFORE);
							\structure\ConfigurationHistoryLib::putOrigin(new \structure\Configuration(['structure' => $this->eStructure, 'hasVat' => $hasVatBefore]), ['hasVat'], self::CHANGE);
							\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVatAfter, self::CHANGE);
							$this->setClock(self::AFTER);
							break;

						case 'premier choix sans origine' :
							$this->setHistory([self::CHANGE => $hasVatAfter]);
							break;

						case 'aucun choix' :
							$this->setHistory([]);
							break;

					}

					if(
						in_array($case, ['historique complet', 'premier choix avec son origine']) or
						$eInvoice['mentionArticle293']
					) {
						$this->assertEquals($documents, $build($eInvoice), $label);
					} else {
						$this->assertEquals([$hasVatAfter, $hasVatAfter], $hasVatNumber($build($eInvoice)), 'limite connue, '.$label);
					}

				}

			}

		}

	}

	/**
	 * Un abonnement souscrit en décembre, dont aucun produit n'a de TVA, et facturé en janvier. Sa vente est livrée le jour de
	 * la souscription, et la facture a le régime de ce jour-là, même quand la première livraison est en janvier.
	 */
	public function testASubscription(): void {

		$eProduct = $this->createProduct('Panier du décor à 0 %', ['vat' => $this->getVat(0.0)]);

		foreach([TRUE, FALSE] as $hasVatBefore) {

			$label = 'redevable avant : '.json_encode($hasVatBefore);

			$this->setClock(self::BEFORE);
			$this->setRegime(TRUE, FALSE);

			$eOffer = $this->createOffer([], [$eProduct['id'] => 1]);
			$starts = array_values(array_filter(\pass\OfferLib::getStarts($eOffer), fn(string $date) => $date >= self::CHANGE));

			$ePass = $this->subscribe($eOffer, ['startAt' => $starts[0]] + $this->getPaid(\Clock::date()), invoiced: FALSE);
			$eSale = SaleLib::getById($ePass['sale']['id']);

			$this->assertEquals($starts[0], $ePass['startAt'], 'prémisse : la première livraison est en janvier');
			$this->assertEquals([TRUE, 0.0, TRUE, self::BEFORE], [$eSale['hasVat'], $eSale['vat'], $eSale['invoice']->empty(), $eSale['deliveredAt']], 'prémisse : la souscription est enregistrée avec TVA, sans montant de TVA ni facture');

			$this->setDay(self::AFTER, $hasVatBefore);

			// Un abonnement n'a pas de proforma, que `createInvoice()` créerait
			$this->assertEquals([201, []], $this->postInvoiceByApi($eSale), 'la souscription est facturée');

			$eInvoice = InvoiceLib::getById(SaleLib::getById($eSale['id'])['invoice']['id']);

			$this->assertEquals(self::AFTER, $eInvoice['date'], 'prémisse : la facture est de janvier');
			$this->assertInvoice([TRUE, 30.0, 0.0, $hasVatBefore === FALSE], $hasVatBefore ? self::LIABLE : self::EXEMPT, $eInvoice, $label);

		}

	}

	/**
	 * L'historique ne dit rien d'avant son premier choix. Une structure en franchise depuis toujours, dont le premier choix est
	 * au 01/01, a la mention sur la facture d'une vente de décembre, et un redevable dans le même cas ne l'a pas.
	 */
	public function testASaleOlderThanTheFirstChoice(): void {

		foreach([FALSE, TRUE] as $hasVat) {

			$eSale = $this->createSaleZero('2026-12-20');

			$this->setClock(self::AFTER);
			$this->setRegime($hasVat, TRUE);
			$this->setHistory([self::CHANGE => $hasVat]);

			$this->assertInvoice([TRUE, 20.0, 0.0, $hasVat === FALSE], $hasVat ? self::LIABLE : self::EXEMPT, $this->createInvoice($eSale), 'redevable : '.json_encode($hasVat));

		}

	}

	/** L'historique se lit une fois par facture, quel que soit le nombre de ses ventes, et jamais pour rien. */
	public function testTheHistoryIsReadOncePerInvoice(): void {

		[$eSale, $eSaleExempt, $eSaleFirst, $eSaleSecond, $eSaleThird] = array_map(fn(string $deliveredAt) => $this->createSaleZero($deliveredAt), ['2026-12-20', '2027-01-10', '2027-01-11', '2027-01-12', '2027-01-13']);

		$this->setDay(self::BEFORE, TRUE);
		$eSaleTaxed = $this->createSaleWithItem();

		$this->setDay(self::AFTER, TRUE);
		$eInvoiceExempt = $this->createInvoice($eSaleExempt);

		// Sans la mention, la facture de ventes en franchise lit le régime de chacune
		$this->setDay(self::AFTER, TRUE, FALSE);

		$eInvoice = $this->createInvoice($eSale);
		self::setGenerated($eInvoice);

		$invoices = [
			'une vente à 0 %' => [1, $eInvoice],
			'trois ventes à 0 %' => [1, $this->createInvoice($eSaleFirst, $eSaleSecond, $eSaleThird)],
			'une vente taxée' => [0, $this->createInvoice($eSaleTaxed)],
			'une facture qui a la mention' => [0, $eInvoiceExempt],
			'un avoir, avec sa vente et la facture qu\'il corrige' => [3, $this->createInvoice($this->createCreditNoteOf(SaleLib::getById($eSale['id'])))],
		];

		foreach($invoices as $label => [$expected, $eInvoice]) {
			[, $eInvoice] = $this->getElectronic($eInvoice);
			$this->assertEquals($expected, $this->countQueries(fn() => $eInvoice->isVatLiable()), 'requêtes, '.$label);
		}

	}

	/**
	 * Ce que la facture dit de son régime.
	 *
	 * @param array{bool, float, float, bool} $expected avec TVA ou non, montant TTC, TVA, mention de l'article 293 B
	 * @param array{string, ?string} $taxes les catégories de TVA de l'UBL et du CII, et le motif de leur exonération
	 */
	private function assertInvoice(array $expected, array $taxes, Invoice $eInvoice, string $label): void {

		$this->assertEquals($expected, $this->readMention($eInvoice), $label.' : en base');

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$body = $this->callApi('GET', 'invoice/{id}', get: ['id' => $eInvoice['id']])['body'];

		$this->assertEquals($expected, array_map(fn(string $property) => $body[$property] ?? NULL, self::PROPERTIES), $label.' : par l\'API');

		// Le texte imprimé se lit : c'est le document que le client reçoit
		$this->assertEquals($expected[3], str_contains($this->render($eInvoice), self::MENTION), $label.' : au PDF');

		$this->assertEquals($taxes, $this->readTaxes($this->getUblXpath($this->buildUbl(...$this->getElectronic($eInvoice))), '/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory', 'cbc:ID', 'cbc:Percent', 'cbc:TaxExemptionReasonCode'), $label.' : dans l\'UBL');
		$this->assertEquals($taxes, $this->readTaxes($this->getCiiXpath($this->buildCii(...$this->getElectronic($eInvoice))), '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax', 'ram:CategoryCode', 'ram:RateApplicablePercent', 'ram:ExemptionReasonCode'), $label.' : dans le CII');

	}

	/** @return array{bool, float, float, bool} les valeurs de `PROPERTIES`, relues en base */
	private function readMention(Invoice $eInvoice): array {
		return array_values(InvoiceLib::getById($eInvoice['id'])->extracts(self::PROPERTIES));
	}

	/** @return array{string, ?string} */
	private function readTaxes(\DOMXPath $xpath, string $tax, string $code, string $rate, string $reason): array {

		$categories = [];

		foreach($xpath->query($tax) as $node) {
			$categories[] = $xpath->evaluate('string('.$code.')', $node).' '.(float)$xpath->evaluate('string('.$rate.')', $node);
		}

		return [implode(', ', $categories), $xpath->query($tax.'/'.$reason)->item(0)?->textContent];

	}

	/**
	 * Le réglage de la structure : redevable de la TVA ou non, et la mention de la franchise cochée ou non. Aucun historique
	 * ne le date, et il vaut pour toutes les ventes. Sans build() : il demanderait la date d'effet du changement.
	 */
	private function setRegime(bool $hasVat, bool $invoiceVatArticle293): void {

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVat);
		$this->setHistory([]);

		ConfigurationLib::updateProperty($this->eStructure, 'invoiceVatArticle293', $invoiceVatArticle293);

	}

	/** Le jour donné, chez une structure dont le régime change au 01/01 et dont l'historique dit les deux. */
	private function setDay(string $date, bool $hasVatBefore, bool $isChecked = TRUE): void {

		$this->setClock($date);

		$this->setRegime(($date < self::CHANGE) ? $hasVatBefore : ($hasVatBefore === FALSE), $isChecked);
		$this->setHistory(['2026-01-01' => $hasVatBefore, self::CHANGE => ($hasVatBefore === FALSE)]);

	}

	/** @param array<string, bool> $history le régime, par date d'effet */
	private function setHistory(array $history): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		foreach($history as $effectiveAt => $hasVat) {
			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, $effectiveAt);
		}

	}

	/**
	 * Une vente enregistrée avec TVA, dont l'article est à 0 %, livrée le jour donné. Une structure en franchise en a aussi,
	 * enregistrées quand son réglage disait la TVA : le cas pose le régime après elle.
	 */
	private function createSaleZero(string $deliveredAt, string $preparationStatus = Sale::DELIVERED): Sale {

		$this->setClock(self::BEFORE);
		$this->setRegime(TRUE, FALSE);

		$eSale = $this->createSaleWithItem($preparationStatus, $deliveredAt);
		$this->setRateToZero($eSale);

		return SaleLib::getById($eSale['id']);

	}

	/** Deux unités à 10 € TTC, à 5,5 %. */
	private function createSaleWithItem(string $preparationStatus = Sale::DELIVERED, ?string $deliveredAt = NULL): Sale {

		$eSale = $this->createSale(properties: ['preparationStatus' => $preparationStatus, 'deliveredAt' => $deliveredAt ?? \Clock::date()]);
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

		$eSale = SaleLib::getById($eSale['id']);

		$this->assertEquals([TRUE, 1.04], [$eSale['hasVat'], $eSale['vat']], 'prémisse : la vente est enregistrée avec sa TVA');

		return $eSale;

	}

	/**
	 * Le taux de chaque article remis à 0 % depuis la fiche de la vente. Livrée, la vente revient d'abord à l'état confirmé : un
	 * article d'une vente livrée garde son taux.
	 */
	private function setRateToZero(Sale $eSale): void {

		$isDelivered = ($eSale['preparationStatus'] === Sale::DELIVERED);

		if($isDelivered) {
			SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::CONFIRMED);
		}

		$fw = new \FailWatch();

		foreach(ItemLib::getBySale($eSale) as $eItem) {

			$eItem = ItemLib::getById($eItem['id']);
			$eItem->build(['vatRate'], ['vatRate' => '0'], new \PropertyList('update'));

			ItemLib::updateUnderLock($eItem, ['vatRate']);

		}

		$this->assertTrue($fw->ok(), 'le taux est modifié : '.json_encode($fw->get()));

		if($isDelivered) {
			SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::DELIVERED);
		}

		$eSaleZero = SaleLib::getById($eSale['id']);

		$this->assertEquals([$eSale['preparationStatus'], TRUE, 0.0, 20.0], [$eSaleZero['preparationStatus'], $eSaleZero['hasVat'], $eSaleZero['vat'], $eSaleZero['priceIncludingVat']], 'prémisse : la vente reste enregistrée avec TVA, sans aucun montant de TVA');

	}

	/** La copie d'une unité à 10 € que fait le panneau « Dupliquer », le jour même. */
	private function duplicate(Sale $eSale): Sale {

		$eSale['cItem'] = ItemLib::getBySaleForDuplicate($eSale);
		$eItem = $eSale['cItem']->first();

		$input = array_map(fn(mixed $value): array => [$eItem['id'] => $value], [
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		]);

		$fw = new \FailWatch();

		$eSaleCopy = SaleLib::buildDuplicate($eSale, ['deliveredAt' => \Clock::date(), 'preparationStatus' => Sale::DELIVERED, 'source' => 'sale-direct'] + $input);
		SaleLib::duplicate($eSaleCopy);

		$this->assertTrue($fw->ok(), 'la vente se copie : '.json_encode($fw->get()));

		return SaleLib::getById($eSaleCopy['id']);

	}

	/** La facture de ces ventes, créée par l'API, au brouillon : son PDF n'est pas demandé. */
	private function createInvoice(Sale ...$sales): Invoice {

		return $this->createInvoiceByApi('invoice', [
			'customer' => $sales[0]['customer']['id'],
			'sales' => array_map(fn(Sale $eSale) => $eSale['id'], $sales),
			'dueDate' => \Clock::date(),
			'paymentCondition' => NULL,
		]);

	}

	private function createInvoiceDeposit(Sale $eSale, float $amount): Invoice {

		\payment\PaymentTransactionLib::addCollection(SaleLib::getById($eSale['id']), new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $this->getMethod(),
			'methodName' => $this->getMethod()['name'],
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'updatable' => FALSE,
			'paidAt' => \Clock::date(),
		])]));

		return $this->createInvoiceByApi('invoice/deposit', [
			'payment' => \payment\Payment::model()
				->select('id')
				->whereSale($eSale)
				->get()['id'],
		]);

	}

	private function createInvoiceByApi(string $route, array $body): Invoice {

		$response = $this->callApi('POST', $route, body: $body + [
			'date' => \Clock::date(),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT,
		]);

		$this->assertEquals(201, $response['status'], 'la facture est créée : '.json_encode($response['body']));

		return InvoiceLib::getById($response['body']['id']);

	}

	private function getMethod(): \payment\Method {
		return \payment\MethodLib::getForManualPayment($this->eStructure, new Customer())->first();
	}

	private function readWithSales(Invoice $eInvoice): Invoice {

		$eInvoice = InvoiceLib::getById($eInvoice['id']);
		$eInvoice['cSale'] = SaleLib::getByIds($eInvoice['sales']);

		return $eInvoice;

	}

	/** Le document de la facture générée, dont le fichier est retiré du stockage à la fin du cas. */
	private function readContentId(Invoice $eInvoice): int {

		$contentId = InvoiceLib::getById($eInvoice['id'])['content']['id'];

		$this->hashes[] = PdfContent::model()
			->whereId($contentId)
			->getValue('hash');

		return $contentId;

	}

}
?>
