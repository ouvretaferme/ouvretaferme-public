<?php
namespace pass;

/**
 * Décor des abonnements sans facture que l'avoir d'une annulation corrige : souscrits, réglés et livrés sans que le décor
 * les facture, puis une livraison annulée ou l'abonnement résilié, tels que leurs panneaux le postent. La vente porte les
 * règlements du client, l'avoir ce qui lui est rendu.
 *
 * L'offre par défaut : 240 € pour vingt-quatre livraisons de 10 € à la demande, à 5,5 %, réglée en trois fois 80 €.
 */
abstract class CreditNoteFixtureTest extends InvoiceRefusedFixtureTest {

	const DELIVERIES = 24;
	const PRICE = 240.0;

	// Ce que l'appli de caisse demande pour écrire sur une vente
	const SCOPES = ['commercialisation.sales:read', 'commercialisation.sales:write'];

	protected function subscribeThree(): Pass {
		return $this->subscribeCount(self::PRICE, self::DELIVERIES, 3);
	}

	protected function subscribeCount(float $price, int $deliveries, int $payments): Pass {

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => $deliveries, 'price' => $price], [$this->getProduct()['id'] => 1]);

		return $this->subscribe($eOffer, ['startAt' => NULL] + (($payments > 1) ? ['payments' => $payments] : []), invoiced: FALSE);

	}

	// Les `$count` premières livraisons faites
	protected function done(Pass $ePass, int $count): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['position'] <= $count) as $eDelivery) {
			$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($eDelivery)), 'décor : une livraison faite');
		}

	}

	protected function cancelDelivery(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => DeliveryLib::cancel($this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['position'] === $position)->first()));
	}

	// « Résilier » après la dernière livraison faite, tel que son panneau le poste, qui rend `$refunded` au geste
	protected function assertCanceled(Pass $ePass, float $refunded, string $label): void {

		$cDeliveryDone = $this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE);

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCancel', 'POST', [
			'id' => (string)$ePass['id'],
			'end' => $cDeliveryDone->empty() ? '0' : (string)$cDeliveryDone->last()['id'],
			'canceledReason' => '',
		] + (($refunded > 0.0) ? $this->getRefundPosted($refunded) : [])));

		$this->assertTrue($action instanceof \ReloadAction, $label.' : résilié : '.json_encode($this->describeAction($action)));
		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], $label.' : l\'abonnement est résilié');

	}

	// « Noter le remboursement » de `$amount`, tel que son panneau le poste
	protected function refund(Pass $ePass, float $amount, string $paidAt): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getPaid($paidAt) + $this->getRefundPosted($amount)));
	}

	protected function assertRefunded(Pass $ePass, float $amount, string $label): void {

		$action = $this->refund($ePass, $amount, \Clock::date());
		$this->assertTrue($action instanceof \ReloadAction, $label.' : remboursé : '.json_encode($this->describeAction($action)));

	}

	protected function getCreditNotes(Pass $ePass): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereDuplicateOf($ePass['sale'])
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * 80 € reçus, trois livraisons faites, puis résilié : 30 € dus, et un avoir de 210 € dont 50 € sont à rendre. Avec
	 * `$invoiced`, l'abonnement est facturé avant la résiliation, et l'avoir a sa facture.
	 *
	 * @return array{0: Pass, 1: \Element} L'abonnement, puis la vente de l'avoir ou sa facture, où se note le remboursement
	 */
	protected function createRefundable(bool $invoiced): array {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 3);

		if($invoiced) {
			self::createInvoices($ePass['sale']);
		}

		$this->assertCanceled($ePass, 0.0, 'décor');
		$this->assertEquals([30.0, 0.0, 50.0], $this->readRecord($ePass), 'témoin : la fiche dit 30 € dus et 50 € à rendre');

		return [$ePass, $this->getCreditPiece($ePass, $invoiced)];

	}

	/**
	 * 80 € reçus sur 240 €, une livraison faite et une autre annulée : l'abonnement doit encore 150 €, et son avoir de 10 € en
	 * est déduit. Rien n'est à rendre au client.
	 *
	 * @return array{0: Pass, 1: \Element} Comme `createRefundable()`
	 */
	protected function createDeducted(bool $invoiced): array {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 1);

		if($invoiced) {
			self::createInvoices($ePass['sale']);
		}

		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');
		$this->assertEquals([230.0, 150.0, 0.0], $this->readRecord($ePass), 'témoin : la fiche dit 230 € dus, 150 € à régler, rien à rendre');

		return [$ePass, $this->getCreditPiece($ePass, $invoiced)];

	}

	// Le mode par défaut du client du décor, choisi sur sa fiche : toute vente neuve de ce client nait avec lui, celle d'un
	// abonnement et ses avoirs selon leur offre (`PaymentLib::getDefaultMethod()`)
	protected function setDefaultMethod(\payment\Method $eMethod): \selling\Customer {

		$eCustomer = \selling\CustomerLib::getById($this->getCustomer()['id']);

		$fw = new \FailWatch();

		$eCustomer->build(['defaultPaymentMethod'], ['defaultPaymentMethod' => $eMethod['id']], new \PropertyList('update'));
		$this->assertTrue($fw->ok(), 'décor : la fiche accepte ce mode par défaut, '.json_encode($fw->get()));

		\selling\CustomerLib::update($eCustomer, ['defaultPaymentMethod']);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	// La pièce du dernier avoir de l'abonnement
	private function getCreditPiece(Pass $ePass, bool $invoiced): \Element {

		$ePiece = $this->getPiece($this->getCreditNotes($ePass)->last());

		$this->assertEquals($invoiced, $ePiece instanceof \selling\Invoice, 'témoin : l\'avoir '.($invoiced ? 'a' : 'n\'a pas').' sa facture');

		return $ePiece;

	}

	/**
	 * La pièce qui porte les règlements d'une vente : elle-même, ou sa facture posée générée, que le panneau attend. La
	 * facture d'un avoir attend le numéro de celle qu'il corrige.
	 */
	protected function getPiece(\selling\Sale $eSale): \Element {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		if($eSale['invoice']->empty()) {
			return $eSale;
		}

		if($eSale['duplicateOf']->notEmpty()) {
			$this->getPiece($eSale['duplicateOf']);
		}

		$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

		if($eInvoice['status'] === \selling\Invoice::CONFIRMED) {
			self::setGenerated($eInvoice);
		}

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	// Le nom d'une pièce dans un refus qui en vise une parmi plusieurs
	protected function getPieceName(\Element $ePiece): string {
		return ($ePiece instanceof \selling\Invoice) ? $ePiece['number'] : 'n°'.$ePiece['document'];
	}

	protected function getPiecePage(\Element $ePiece): string {
		return ($ePiece instanceof \selling\Invoice) ? 'selling/invoice' : 'selling/sale';
	}

	protected function renderPiecePanel(\Element $ePiece): string {
		return $this->renderPanel($this->getPiecePage($ePiece), 'updatePayment', ['id' => (string)$ePiece['id']]);
	}

	protected function postPiecePanel(\Element $ePiece, array $input): \Action {
		return $this->runOpen(fn() => $this->runPage($this->getPiecePage($ePiece), 'doUpdatePaymentCollection', 'POST', $input));
	}

	protected function patchPiece(\Element $ePiece, array $payments): array {
		return ($ePiece instanceof \selling\Invoice) ? $this->patchInvoice('payments', $ePiece, ['payments' => $payments]) : $this->patchSale('payments', $ePiece, ['payments' => $payments]);
	}

	/**
	 * Ce que le panneau de « Payé » renvoie des pièces d'une même liste : leurs identifiants, et ce qu'il annonçait rendre
	 * sur chaque avoir de livraisons, en centimes (`amounts`, absent sans un tel avoir).
	 */
	protected function readPaidForm(\Element ...$pieces): array {

		$html = $this->renderPanel($this->getPiecePage($pieces[0]), 'updatePaymentStatusCollection', ['ids' => array_map(fn(\Element $ePiece) => (string)$ePiece['id'], $pieces)]);
		$fields = [];

		foreach(self::parseRendered($html)->querySelectorAll('form input[type="hidden"]') as $input) {

			$name = $input->getAttribute('name') ?? '';

			if(preg_match('/^(ids|amounts)\[/', $name) === 1) {
				$fields[] = urlencode($name).'='.urlencode($input->getAttribute('value') ?? '');
			}

		}

		parse_str(implode('&', $fields), $form);

		$this->assertDecorPresent(count($form['ids'] ?? []) === count($pieces), 'les pièces du panneau de « Payé »');

		return $form;

	}

	// Ce panneau enregistré à la date du jour
	protected function postPaidForm(\Element $ePiece, array $form): \Action {
		return $this->runOpen(fn() => $this->runPage($this->getPiecePage($ePiece), 'doUpdatePaymentStatusCollection', 'POST', $form + ['paidAt' => \Clock::date()]));
	}

	// Les lectures des avoirs de livraisons d'un abonnement (`PaymentLib::getCreditNotes()`) que coute `$gesture`
	protected function countCreditNoteReads(\Closure $gesture): int {
		return count(array_filter(\Database::capture($gesture), $this->isCreditNoteRead(...)));
	}

	// La lecture d'une charge de Stripe porte les deux motifs dans ses sous-requêtes, sans lire d'avoir d'abonnement : ceux
	// que la charge compte, et si elle règle un abonnement
	protected function isCreditNoteRead(string $query): bool {
		return (
			preg_match('/pass`? IS NOT NULL/', $query) === 1 and
			preg_match('/duplicateOf`? IN/', $query) === 1 and
			str_contains($query, '`stripeCharge` AS `m1`') === FALSE
		);
	}

	// Lus sur la fiche : le dû (`PaymentLib::getDue()`), ce qu'il reste à régler et ce qui est à rendre au client
	protected function readRecord(Pass $ePass): array {

		$ePassRecord = $this->getRecordData($ePass);

		return [$ePassRecord['due'], $ePassRecord->getSettledRemaining(), $ePassRecord['overpaid']];

	}

	// Les règlements payés de la souscription, puis ceux de ses avoirs, dans l'ordre où ils ont été notés
	protected function readAmounts(Pass $ePass): array {

		$amounts = [[], []];

		foreach($this->readPaymentsOn($ePass) as [, $saleId, $amount]) {
			$amounts[($saleId === $ePass['sale']['id']) ? 0 : 1][] = $amount;
		}

		return $amounts;

	}

	/**
	 * Ce que « Noter le règlement » ouvre sur la vente : le montant de sa ligne neuve, la dernière avant la ligne modèle, et
	 * le total que les règlements doivent atteindre.
	 *
	 * @return array{0: float, 1: ?float}
	 */
	protected function readNoted(Pass $ePass): array {

		$html = $this->renderSalePanel($ePass['sale'], ['new' => '1']);
		$amounts = $this->readPanelForm($html)['amountIncludingVat'];

		return [(float)$amounts[count($amounts) - 2], $this->readPanelAmounts($html)[1]];

	}

	protected function readPaymentsOn(Pass $ePass): array {

		// Lus avant la requête : la lecture des avoirs passe par le même modèle de règlement
		$sales = [$ePass['sale']['id'], ...$this->getCreditNotes($ePass)->getIds()];

		return \payment\Payment::model()
			->select(['id', 'sale', 'amountIncludingVat', 'paidAt', 'accountingHash'])
			->whereSale('IN', $sales)
			->whereStatus(\payment\Payment::PAID)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['id'], $ePayment['sale']['id'], $ePayment['amountIncludingVat'], $ePayment['paidAt'], $ePayment['accountingHash']]);

	}

	// Un virement du jour, tel que l'API le reçoit
	protected function getApiPayment(float $amount): array {
		return ['method' => $this->getTransfer()['id'], 'amountIncludingVat' => $amount, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];
	}

	// La liste des ventes, bornée à celle-ci, telle que sa vue la rend : c'est elle qui demande le suivi du TPE, sans lequel un
	// lien de paiement se propose pendant que la carte est attendue
	protected function renderSaleList(\selling\Sale $eSale): string {

		$action = $this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$eSale['id']]));

		[$data, $html] = $this->renderAction($action, 'selling/index', 'sellingSales');

		$this->assertEquals([$eSale['id']], $data->cSale->getIds(), 'témoin : la liste des ventes porte la vente');

		return $html;

	}

	// La fiche du client d'une vente, où ses ventes sont listées
	protected function renderCustomerRecord(\selling\Sale $eSale): string {
		return $this->renderView('selling/customer', '/client/{id}', ['id' => (string)$this->getSale($eSale)['customer']['id']])[1];
	}

	protected function renderSalePage(\selling\Sale $eSale): string {

		$data = $this->getViewData($this->runPageAs('http', 'selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSale['id']]));

		return $this->runOpen(fn() => new \selling\SaleUi()->getHeader($data->e).new \selling\SaleUi()->getPresentation($data->e, $data->ccPdf));

	}

	// La page de la vente entière, avec les alertes de ses règlements et ses liens de paiement
	protected function renderSalePlain(\selling\Sale $eSale): string {

		$action = $this->runOpen(fn() => $this->runPage('selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSale['id']]));

		return $this->renderAction($action, 'selling/sale', 'salePlain')[1];

	}

	// L'écran où une vente se lit et se règle : la fiche de l'abonnement pour sa souscription, la page de la vente pour toute autre
	protected function renderSaleOrRecord(\selling\Sale $eSale): string {
		return $eSale->isPassSubscription() ? $this->renderRecord($eSale['pass']) : $this->renderSalePage($eSale);
	}

	// La 1re échéance, notée au panneau de la vente ou de la facture
	protected function payPiece(Pass $ePass): \payment\Payment {

		$ePiece = $this->getPiece($this->getSale($ePass));

		$this->assertSaved($this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($ePiece)), 80.0)), 'décor : 80 €');

		return \payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereSale($ePass['sale'])
			->get();

	}

	// Le client enregistre sa carte la veille de l'échéance `$position`
	protected function saveCardBefore(Pass $ePass, int $position = 1): void {

		$this->setClock(self::addDays(PaymentLib::getByPass($ePass)[$position]['dueAt'], -1).' 18:00:00');

		if($this->getSale($ePass)['invoice']->empty()) {
			$this->saveCard($ePass);
		} else {
			$this->putCardInvoiced($ePass);
		}

	}

	// Le débit de l'échéance `$position`, le matin de sa date, dont l'issue `$outcome` laisse la carte à `$card`
	protected function debitCard(Pass $ePass, string $outcome, string $card, int $position = 1): void {

		CardProviderFixture::$outcome = $outcome;

		$this->setClock(PaymentLib::getByPass($ePass)[$position]['dueAt'].' '.PaymentLib::CARD_HOUR.':00');
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::debitCards()));

		$this->assertDecorPresent(PaymentLib::getByPass($ePass)[$position]['card'] === $card, 'le débit de l\'échéance '.$position.' à l\'état '.$card);

	}

	// La carte retirée pendant son débit, l'échéance `$position` passe d'un jour sans être réglée
	protected function letLate(Pass $ePass, int $position): void {

		$this->assertTrue($this->runOpen(fn() => PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection()))), 'décor : la carte retirée');
		$this->setClock(self::addDays(PaymentLib::getByPass($ePass)[$position]['dueAt'], 1).' 12:00:00');

		$this->assertDecorPresent($this->getRecordData($ePass)['owedLate'] > 0.0, 'l\'échéance '.$position.' en retard');

	}

	protected static function addDays(string $date, int $days): string {
		return date('Y-m-d', strtotime($date.' '.sprintf('%+d', $days).' days'));
	}

	// Une écriture de la vente par l'API, comme `patchInvoice()`
	protected function patchSale(string $gesture, \selling\Sale $eSale, array $body = []): array {
		return $this->patchApi('sale/{id}/'.$gesture, $eSale['id'], $body);
	}

	/**
	 * `patchSale()` sous le jeton de l'appli de caisse, au nom du compte connecté, la structure du décor nommée par l'en-tête.
	 * Un vendeur n'a que cette voie de l'API : une clé ne sert qu'un administrateur.
	 */
	protected function patchSaleByApp(string $gesture, \selling\Sale $eSale, array $body = []): array {

		$eUser = \user\UserLib::getById(\user\ConnectionLib::getOnline()['id']);

		\api\ApiSetting::$devScopes = self::SCOPES;
		\api\ApiSetting::$devAccessToken = fn() => $this->getDevOfficialAccessToken($eUser);
		$_SERVER['HTTP_X_STRUCTURE'] = (string)$this->eStructure['id'];

		try {
			return $this->patchSale($gesture, $eSale, $body);
		} finally {
			\api\ApiSetting::$devScopes = NULL;
			\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($this->eStructure['id']);
			unset($_SERVER['HTTP_X_STRUCTURE']);
		}

	}

}
?>
