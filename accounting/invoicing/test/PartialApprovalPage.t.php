<?php
namespace invoicing;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le panneau de l'approbation partielle montre, avant l'envoi, les montants que l'envoi déclare : les mêmes articles cochés
 * donnent les mêmes montants par `computePartialApproval` et par `doAddEvent`. Le partage lui-même est éprouvé dans
 * `PartialApprovalTest`.
 *
 * Les pages sont rejouées comme une requête, sur une facture relue de la base et une plateforme que le test déclare : aucun
 * appel à Super PDP. Le script qui relance le calcul à chaque case (`Invoicing.refreshPartialApproval()`) n'est pas joué ici.
 *
 * Lancement : dev/test package=invoicing file=PartialApprovalPage
 */
class PartialApprovalPageTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_ADMIN = 'decor.f2.admin@example.org';

	/** La connexion de la plateforme du cas : les factures de ce partenaire sont les siennes. */
	const PARTNER = 990000003;

	/** Ce que la plateforme du cas a reçu, dans l'ordre. */
	private array $sent = [];

	public function setUp(): void {

		parent::setUp();

		$this->setPlatform();

	}

	public function tearDown(): void {

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

	}

	/** Le panneau s'ouvre avec tous les articles cochés : tout est approuvé, remise comprise, et rien n'est envoyé. */
	public function testThePanelOpensWithEveryArticleApproved(): void {

		$eInvoicing = $this->createReceived();

		$amounts = $this->readAmounts('changeStatus', $eInvoicing, ['status' => InvoicingSetting::STATUS_APPROVED_PARTIALLY]);

		$this->assertEquals([108.0, 0.0, 108.0], $this->getTotals($amounts), 'approuvé, refusé et facture');
		$this->assertEquals([], $this->sent, 'rien n\'est envoyé');

		$this->assertEquals([], $this->readAmounts('changeStatus', $eInvoicing, ['status' => InvoicingSetting::STATUS_DISPUTE]), 'un litige ne déclare aucun montant');

	}

	/** Les montants calculés pour les articles cochés sont ceux que l'envoi des mêmes articles déclare. */
	public function testTheAmountsShownAreTheAmountsSent(): void {

		$cases = [
			'la première ligne approuvée' => [[0], [64.8, 43.2, 108.0]],
			'la seconde ligne approuvée' => [[1], [43.2, 64.8, 108.0]],
			'aucune ligne approuvée' => [[], [0.0, 108.0, 108.0]],
		];

		foreach($cases as $label => [$positions, $expected]) {

			$eInvoicing = $this->createReceived();
			$lineIds = Line::model()->select(['id'])->whereInvoicing($eInvoicing)->sort(['id' => SORT_ASC])->getCollection()->getIds();

			$this->assertEquals(2, count($lineIds), $label.', décor : la facture a deux lignes');

			$input = ['lines' => array_map(fn(int $position) => (string)$lineIds[$position], $positions)];

			$this->sent = [];

			$this->assertEquals($expected, $this->getTotals($this->readAmounts('computePartialApproval', $eInvoicing, $input)), $label.', l\'écran');
			$this->assertEquals([], $this->sent, $label.', le calcul n\'envoie rien');

			$thrown = $this->play('doAddEvent', 'POST', $eInvoicing, $input + ['statusCode' => InvoicingSetting::STATUS_APPROVED_PARTIALLY, 'reason' => EventSetting::REASON_QUANTITY]);

			$this->assertTrue($thrown instanceof \ReloadAction, $label.', l\'approbation part, '.$this->describeThrown($thrown));
			$this->assertEquals([InvoicingSetting::STATUS_APPROVED_PARTIALLY], array_column($this->sent, 'status'), $label.', un seul statut envoyé');

			$amounts = array_column($this->sent[0]['reported_data'] ?? [], 'amount', 'type_code');

			$this->assertEquals(
				array_slice($expected, 0, 2),
				[
					(float)($amounts[InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT] ?? 0),
					(float)($amounts[InvoicingSetting::AMOUNT_NOT_APPROVED_INCLUDING_VAT] ?? 0),
				],
				$label.', l\'envoi'
			);

		}

	}

	/** Une facture déjà approuvée ne se calcule plus, comme elle ne s'approuve plus. */
	public function testAnApprovedInvoiceIsRefused(): void {

		$thrown = $this->play('computePartialApproval', 'GET', $this->createReceived(['pdpStatus' => InvoicingSetting::STATUS_APPROVED]), []);

		$this->assertTrue($thrown instanceof \NotExpectedAction, 'le calcul est refusé, '.$this->describeThrown($thrown));
		$this->assertTrue(str_contains((string)$this->getRefusedText($thrown), 'acceptPartialApprove'), 'par l\'état de la facture, '.$this->describeThrown($thrown));

	}

	/** La réponse ne remplace que le tableau des montants : les cases, elles, restent celles que la personne a cochées. */
	public function testTheAnswerReplacesTheAmountsOnly(): void {

		$eInvoicing = $this->createReceived();

		$data = $this->read('computePartialApproval', $eInvoicing, []);

		if($data === NULL) {
			return;
		}

		$t = new \AjaxTemplate();
		$view = $this->getView('invoicing/invoicing', 'computePartialApproval');

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $t);

		$instructions = json_decode(\JsonView::formatArray($t->pushInstructions()->getOutput()), TRUE, flags: JSON_THROW_ON_ERROR);
		$response = json_encode($instructions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		$this->assertTrue(str_contains($response, '#invoicing-partial-approval'), 'le tableau des montants est remplacé');
		$this->assertTrue(str_contains($response, 'id=\"invoicing-partial-approval\"'), 'par un tableau que la case suivante retrouve');
		$this->assertFalse(str_contains($response, 'lines[]'), 'sans les cases des articles');
		$this->assertTrue(str_contains($response, 'Aucun montant n\'est approuvé.'), 'et dit que rien n\'est approuvé quand aucune case n\'est cochée');

	}

	/**
	 * Le bouton nomme le fournisseur quand la réponse part chez lui : les quatre statuts d'une facture reçue. Le complément
	 * d'une facture émise part au client, comme la réponse à une facture que le client a émise au nom de la structure (389).
	 */
	public function testTheButtonTellsWhereTheAnswerGoes(): void {

		$received = [
			InvoicingSetting::STATUS_REFUSED,
			InvoicingSetting::STATUS_APPROVED_PARTIALLY,
			InvoicingSetting::STATUS_SUSPENDED,
			InvoicingSetting::STATUS_DISPUTE,
		];

		$cases = [
			'reçue' => [[], $received, 'Envoyer au fournisseur'],
			'reçue du client en autofacturation' => [['type' => 389], $received, 'Enregistrer'],
			'émise' => [['direction' => Invoicing::OUT, 'pdpStatus' => InvoicingSetting::STATUS_SUSPENDED], [InvoicingSetting::STATUS_COMPLETED], 'Enregistrer'],
		];

		foreach($cases as $label => [$values, $statuses, $expected]) {

			$eInvoicing = $this->createReceived($values);

			foreach($statuses as $status) {

				$buttons = $this->getPanel($eInvoicing, $status)?->querySelectorAll('button[type="submit"]') ?? [];

				$this->assertEquals([$expected], array_map(fn(\Dom\Element $button) => trim($button->textContent), [...$buttons]), $label.', '.$status);

			}

		}

	}

	/**
	 * Le calcul redit les montants de la facture : le résumé ne les montre plus, sauf quand une part est déjà réglée, que
	 * le calcul ne dit pas. Le détail de plusieurs remises ou frais, lui, reste à la fiche de la facture. Les autres
	 * réponses n'ont que le résumé pour les dire.
	 */
	public function testTheSummaryShowsAmountsOnlyWhenNothingElseDoes(): void {

		$cases = [
			'approbation partielle' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY, [], 0],
			'approbation partielle, 40 € déjà réglés' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY, ['paymentAmount' => 40.0], 1],
			'litige' => [InvoicingSetting::STATUS_DISPUTE, [], 1],
		];

		foreach($cases as $label => [$status, $values, $expected]) {

			$document = $this->getPanel($this->createReceived($values), $status);

			$summaries = array_filter([...($document?->querySelectorAll('table.invoice-summary') ?? [])], fn(\Dom\Element $table) => $table->closest('#invoicing-partial-approval') === NULL);

			$this->assertEquals($expected, count($summaries), $label);

			if(isset($values['paymentAmount'])) {
				$this->assertTrue(str_contains(implode('', array_map(fn(\Dom\Element $table) => $table->textContent, $summaries)), html_entity_decode(\util\TextUi::money(68.0))), $label.' : le reste à régler');
			}

		}

	}

	/**
	 * Chaque page qui montre l'avertissement de comptabilité charge les approbations de la file, sans quoi elle lèverait
	 * (`Invoicing::isApprovedPartially()`). Une approbation en attente se lit donc avant d'être envoyée.
	 */
	public function testEachPageReadsTheApprovalWaiting(): void {

		foreach(['/@/facturation-electronique/facture/{id}', 'updateStatus'] as $name) {

			$eInvoicing = $this->createReceived();
			$this->assertEquals(FALSE, $this->read($name, $eInvoicing, [])?->e->isApprovedPartially(), $name.' : aucune approbation');

			// Sans build() : la file s'écrit par l'envoi, que le cas ne joue pas
			$eOutgoingEvent = new OutgoingEvent([
				'invoicing' => $eInvoicing,
				'partner' => $eInvoicing['partner'],
				'invoicingPartnerId' => $eInvoicing['partnerId'],
				'statusCode' => InvoicingSetting::STATUS_APPROVED_PARTIALLY,
				'payment' => new \payment\Payment(),
				'options' => [],
				'status' => OutgoingEvent::WAITING,
				'attempts' => 0,
				'createdAt' => \Clock::datetime(),
			]);

			OutgoingEvent::model()->insert($eOutgoingEvent);

			$this->assertEquals(TRUE, $this->read($name, $eInvoicing, [])?->e->isApprovedPartially(), $name.' : la partielle en attente');

		}

		// Le geste se ferme dès qu'une approbation attend : son panneau ne s'ouvre que sans elle
		$this->assertEquals(FALSE, $this->read('changeStatus', $this->createReceived(), ['status' => InvoicingSetting::STATUS_DISPUTE])?->e->isApprovedPartially(), 'changeStatus : aucune approbation');

	}

	private function getPanel(Invoicing $eInvoicing, string $status): ?\Dom\HTMLDocument {

		$data = $this->read('changeStatus', $eInvoicing, ['status' => $status]);

		if($data === NULL) {
			return NULL;
		}

		// Le résumé de la facture nomme la structure, que la page rejouée ne lit pas
		\structure\Structure::setConnected(new \structure\Structure(['id' => $this->eStructure['id'], 'name' => 'Décor']));

		$panel = new EventUi()->add($data->e, $data->status, $data->partialApprovalAmounts);

		return \Dom\HTMLDocument::createFromString(new \ReflectionProperty(\Panel::class, 'body')->getValue($panel), LIBXML_NOERROR);

	}

	/** @return array{0: float, 1: float, 2: float} Le total approuvé, refusé et de la facture. */
	private function getTotals(array $amounts): array {
		return [$amounts['approved']['total'], $amounts['refused']['total'], $amounts['invoice']['total']];
	}

	private function readAmounts(string $name, Invoicing $eInvoicing, array $input): array {
		return $this->read($name, $eInvoicing, $input)?->partialApprovalAmounts ?? ['approved' => ['total' => NULL], 'refused' => ['total' => NULL], 'invoice' => ['total' => NULL]];
	}

	private function read(string $name, Invoicing $eInvoicing, array $input): ?\stdClass {

		$thrown = $this->play($name, 'GET', $eInvoicing, $input);

		if($this->assertTrue($thrown instanceof \ViewAction, $name.' : '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	private function play(string $name, string $method, Invoicing $eInvoicing, array $input): \Throwable {

		return $this->replayPage('invoicing/invoicing', $name, $method, \user\UserLib::getByEmail(self::EMAIL_ADMIN), $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eInvoicing['id'],
		]);

	}

	/** Une plateforme connectée qui accepte tout statut. Toute opération que l'approbation n'emploie pas lève. */
	private function setPlatform(): void {

		$this->sent = [];

		$operations = [];

		foreach(PlatformLib::OPERATIONS as $operation) {
			$operations[$operation] = fn() => throw new \LogicException('le cas n\'appelle pas la plateforme agréée : '.$operation);
		}

		$operations['getValidPartner'] = fn(): int => self::PARTNER;
		$operations['isConnectedPartner'] = fn(int $partner): bool => ($partner === self::PARTNER);
		$operations['getSynchronization'] = fn(): array => ['status' => PlatformLib::DONE, 'at' => \Clock::datetime()];
		$operations['sendEvent'] = function(int $partnerId, string $status, array $options, ?string $attachmentHash, ?string $attachmentFilename): array {
			$this->sent[] = ['status' => $status, 'reported_data' => $options['reported_data'] ?? []];
			return ['id' => random_int(990000000, 999999999), 'httpCode' => 200, 'message' => NULL];
		};
		$operations['afterSendEvent'] = fn() => NULL;
		$operations['synchronizeWithoutFail'] = fn() => NULL;
		$operations['forget'] = fn() => NULL;

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	/** Une facture reçue de 60,00 et 40,00 € à 20 %, avec 10,00 € de remise d'en-tête : 90,00 HT et 108,00 TTC. */
	private function createReceived(array $values = []): Invoicing {

		$partnerId = random_int(990000000, 999999999);

		// Sans build(), comme pour ses lignes : une facture reçue est recopiée de la plateforme, jamais saisie
		$eInvoicing = new Invoicing($values + [
			'partnerId' => $partnerId,
			'partner' => self::PARTNER,
			'direction' => Invoicing::IN,
			'processingRule' => InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => Invoicing::FINAL,
			'number' => 'AP-'.$partnerId,
			'type' => 380,
			'date' => \Clock::date(),
			'status' => Invoicing::SYNCHRONIZED,
			'pdpStatus' => InvoicingSetting::STATUS_RECEIVED,
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 90.0,
			'priceIncludingVat' => 108.0,
			'netPriceIncludingVat' => 108.0,
			'amountDueForPayment' => 108.0,
			'hasVat' => TRUE,
			'vat' => 18.0,
			'vatByRate' => [['vatRate' => 20.0, 'amount' => 90.0, 'vat' => 18.0]],
			'allowances' => [['amount' => 10.0, 'reason' => 'remise']],
			'createdAt' => \Clock::datetime(),
		]);

		InvoicingLib::create($eInvoicing);

		foreach([60.0, 40.0] as $position => $amount) {

			LineLib::createIgnore(new Line([
				'invoicing' => $eInvoicing,
				'identifier' => (string)($position + 1),
				'name' => 'Article '.($position + 1),
				'description' => '',
				'netPriceExcludingVat' => $amount,
				'netPriceIncludingVat' => $amount * 1.2,
				'vatRate' => 20.0,
			]));

		}

		return $eInvoicing;

	}

}
?>
