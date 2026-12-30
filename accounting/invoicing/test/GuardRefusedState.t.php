<?php
namespace invoicing;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Deux gardes d'état des factures électroniques, chacune jouée sur un élément qu'elle refuse, à côté d'un témoin
 * qu'elle laisse passer, et un geste que leur panneau des règlements ne propose pas : une régression qui les
 * affaiblit fait rougir ce fichier.
 *
 * - `Invoicing::acceptRead()` : une facture masquée (`visible`, une adresse qui n'est plus synchronisée) n'ouvre ni
 *   le panneau des règlements ni son envoi, qui la lisent par `acceptUpdatePayment()`.
 * - « Ne sera pas payée » : le geste est proposé sur une facture ordinaire, jamais sur une facture électronique, dont
 *   aucune route ne le reçoit. Il se lit dans le panneau rendu, sur la facture que sa route charge.
 * - Le titre de ce panneau : ouvert depuis la fiche d'un abonnement (`paymentOrigin`), il reprend le bouton qui l'ouvre.
 * - Les règlements changés depuis l'ouverture du panneau : son envoi est refusé, et celui d'un panneau rouvert passe.
 * - `Line::acceptUpdateAccountNumber()` : le compte ne se pose ni sur la ligne d'une facture d'acompte, ni sur une
 *   ligne de groupe, ni sur une ligne à zéro. La route le refuse, et rien n'est écrit.
 *
 * Sur F2 du décor, dans la transaction de la méthode. Les routes du panneau des règlements ne synchronisent pas la
 * facture avec la plateforme (`applyElement()` de leur page, `invoicing.p.php`), et celles du compte de ligne non plus.
 *
 * Lancement : dev/test package=invoicing file=GuardRefusedState
 */
class GuardRefusedStateTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_ADMIN = 'decor.f2.admin@example.org';

	const ACCOUNT_NUMBER = '606';

	public function testHiddenInvoicingRefusesPayments(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		if($this->assertDecorPresent($eMethod->notEmpty(), 'le moyen de règlement par virement de F2') === FALSE) {
			return;
		}

		// Le témoin : visible, la facture ouvre son panneau
		$eInvoicingVisible = $this->createInvoicing(Invoicing::OUT, Invoicing::FINAL, ['visible' => TRUE]);

		$thrown = $this->replayInvoicing('/@/invoicing/invoicing:updatePayment', 'GET', $eInvoicingVisible);
		$this->assertTrue($thrown instanceof \ViewAction, 'témoin : la facture visible ouvre le panneau des règlements, '.$this->describeThrown($thrown));

		// Masquée, elle n'ouvre ni le panneau ni son envoi
		$eInvoicingHidden = $this->createInvoicing(Invoicing::OUT, Invoicing::FINAL, ['visible' => FALSE]);

		$thrown = $this->replayInvoicing('/@/invoicing/invoicing:updatePayment', 'GET', $eInvoicingHidden);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'la facture masquée n\'ouvre pas le panneau des règlements, '.$this->describeThrown($thrown));

		// L'envoi du panneau, forgé : un virement reçu, puis la ligne vide que le formulaire poste en dernier
		$thrown = $this->replayInvoicing('/@/invoicing/invoicing:doUpdatePaymentCollection', 'POST', $eInvoicingHidden, [
			'payment' => ['', ''],
			'method' => [(string)$eMethod['id'], ''],
			'status' => [\payment\Payment::PAID, ''],
			'amountIncludingVat' => ['12', ''],
			'paidAt' => [\Clock::date(), ''],
		]);

		$this->assertTrue($thrown instanceof \NotExpectedAction, 'la facture masquée refuse l\'envoi du panneau, '.$this->describeThrown($thrown));
		$this->assertEquals(0, \payment\Payment::model()->whereStructure($this->eStructure)->whereInvoicing($eInvoicingHidden)->count(), 'la facture masquée ne reçoit aucun règlement');

	}

	public function testNeverPaidIsNotProposedOnInvoicing(): void {

		foreach([
			'pas encore payée' => Invoicing::NOT_PAID,
			'sans état de règlement' => NULL,
			'marquée « ne sera pas payée »' => Invoicing::NEVER_PAID,
		] as $case => $paymentStatus) {

			$eInvoicing = $this->createInvoicing(Invoicing::OUT, Invoicing::FINAL, ['paymentStatus' => $paymentStatus]);

			$thrown = $this->replayInvoicing('/@/invoicing/invoicing:updatePayment', 'GET', $eInvoicing);

			if($this->assertTrue($thrown instanceof \ViewAction, $case.' : le panneau des règlements s\'ouvre, '.$this->describeThrown($thrown)) === FALSE) {
				continue;
			}

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
			$body = new InvoicingUi()->updatePayment($data->e, $data->cInvoiceDeposit)->body;

			$this->assertEquals($paymentStatus, $data->e['paymentStatus'], $case.' : la route charge l\'état de règlement posé');
			$this->assertTrue(str_contains($body, '/invoicing/invoicing:doUpdatePaymentCollection'), $case.' : le panneau enregistre un règlement');
			$this->assertFalse(str_contains($body, 'doUpdateNeverPaid'), $case.' : le panneau ne propose pas « Ne sera pas payée »');

		}

		// Le témoin : la facture ordinaire garde le geste, dont la route existe (`selling/page/invoice.p.php`)
		$body = new \payment\PaymentTransactionUi()->getPaymentForm($this->createInvoiceUnpaid(), new \Collection());

		$this->assertTrue(str_contains($body, '/selling/invoice:doUpdateNeverPaid'), 'témoin : le panneau de la facture ordinaire propose « Ne sera pas payée »');

	}

	public function testPaymentPanelTitle(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		if($this->assertDecorPresent($eMethod->notEmpty(), 'le moyen de règlement par virement de F2') === FALSE) {
			return;
		}

		$eInvoicing = $this->createInvoicing(Invoicing::OUT, Invoicing::FINAL, ['paymentStatus' => Invoicing::NOT_PAID]);

		// L'adresse que rend le bouton de chaque écran, suivie telle quelle
		$url = $this->getPaymentBoxUrl(InvoicingLib::getById($eInvoicing['id']));
		$urlPass = $this->getPaymentBoxUrl(InvoicingLib::getById($eInvoicing['id']), 'pass');

		$this->assertEquals('/'.$this->eStructure['id'].'/invoicing/invoicing:updatePayment?id='.$eInvoicing['id'], $url, 'le lien depuis la facture');
		$this->assertEquals($url.'&paymentOrigin=pass', $urlPass, 'le lien depuis la fiche d\'un abonnement');

		$this->assertEquals('Choisir le règlement', $this->getPaymentPanelTitle($eInvoicing, $url), 'sans règlement, depuis la facture');
		$this->assertEquals('Noter le règlement', $this->getPaymentPanelTitle($eInvoicing, $urlPass), 'sans règlement, depuis la fiche d\'un abonnement');

		// La facture ordinaire, dont l'adresse n'est pas réécrite, garde `origin`, que l'envoi de son panneau relit
		$this->assertEquals('/selling/invoice:updatePayment?id=1&origin=pass', $this->getPaymentBoxUrl($this->createInvoiceUnpaid(), 'pass'), 'la facture ordinaire garde origin');

		// 5 € sur 12 : la facture reste à régler, et le panneau s'ouvre encore. Sans PaymentTransactionLib, qui déclare
		// l'encaissement à la plateforme : le titre ne lit que la présence d'un règlement
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::INVOICING,
			'invoicing' => $eInvoicing,
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'amountIncludingVat' => 5.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

		\payment\Payment::model()->insert($ePayment);

		$this->assertEquals('Changer le règlement', $this->getPaymentPanelTitle($eInvoicing, $url), 'un règlement noté, depuis la facture');
		$this->assertEquals('Noter le règlement', $this->getPaymentPanelTitle($eInvoicing, $urlPass), 'un règlement noté, depuis la fiche d\'un abonnement');

	}

	public function testPaymentsChangedSinceThePanelOpened(): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		if($this->assertDecorPresent($eMethod->notEmpty(), 'le moyen de règlement par virement de F2') === FALSE) {
			return;
		}

		$eInvoicing = $this->createInvoicing(Invoicing::OUT, Invoicing::FINAL, ['paymentStatus' => Invoicing::NOT_PAID]);

		$state = $this->getPaymentState($eInvoicing);

		// Une autre personne note 5 € pendant que le panneau est ouvert. Sans PaymentTransactionLib, qui déclare
		// l'encaissement à la plateforme : l'envoi ne lit que la présence de ce règlement
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::INVOICING,
			'invoicing' => $eInvoicing,
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'amountIncludingVat' => 5.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

		\payment\Payment::model()->insert($ePayment);

		$thrown = $this->sendPayments($eInvoicing, $state, $eMethod, ['' => '12']);

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Payment::concurrent'), 'le panneau ouvert avant ce règlement est refusé, '.$this->describeThrown($thrown));
		$this->assertEquals([$ePayment['id'] => 5.0], $this->getAmounts($eInvoicing), 'le règlement noté entre-temps reste seul');

		// Rouvert, le panneau montre ce règlement et l'envoi passe
		$thrown = $this->sendPayments($eInvoicing, $this->getPaymentState($eInvoicing), $eMethod, [$ePayment['id'] => '5', '' => '7']);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le panneau rouvert enregistre, '.$this->describeThrown($thrown));
		$this->assertEquals([5.0, 7.0], array_values($this->getAmounts($eInvoicing)), 'le règlement de l\'autre personne et le nouveau');

	}

	public function testLineAccountNumberRefusedState(): void {

		$this->setAccounting();

		// Le témoin : la ligne de détail d'une facture finale reçoit son compte
		$eLineDetail = $this->createLine($this->createInvoicing(Invoicing::IN, Invoicing::FINAL), NULL, 10.0);

		$thrown = $this->replayAccountNumber($eLineDetail);

		$this->assertTrue($thrown instanceof \ReloadAction, 'témoin : la ligne de détail d\'une facture finale reçoit son compte, '.$this->describeThrown($thrown));
		$this->assertEquals(self::ACCOUNT_NUMBER, $this->readAccountNumber($eLineDetail), 'témoin : le compte est écrit');

		foreach([
			'la ligne d\'une facture d\'acompte' => [Invoicing::DEPOSIT, NULL, 10.0],
			'une ligne de groupe' => [Invoicing::FINAL, Line::GROUP, 10.0],
			'une ligne à zéro' => [Invoicing::FINAL, NULL, 0.0],
		] as $case => [$profile, $subtype, $netPriceExcludingVat]) {

			$eLine = $this->createLine($this->createInvoicing(Invoicing::IN, $profile), $subtype, $netPriceExcludingVat);

			$thrown = $this->replayAccountNumber($eLine);

			$this->assertTrue($thrown instanceof \NotExpectedAction, $case.' : la route refuse le compte, '.$this->describeThrown($thrown));
			$this->assertEquals(NULL, $this->readAccountNumber($eLine), $case.' : aucun compte écrit');

		}

	}

	/**
	 * Le compte de ligne est le mode de la comptabilité complète (`Line::acceptAccountNumberByPayments()`) : au livre des
	 * recettes de F2, la route refuserait toute ligne, et la garde d'état ne se jugerait pas.
	 */
	private function setAccounting(): void {

		foreach(\financialYear\FinancialYearLib::getAll() as $eFinancialYear) {

			// Sans build() : l'écran de l'exercice ne change pas la tenue d'un exercice ouvert, le cas ne lit que le régime
			\financialYear\FinancialYear::model()->update($eFinancialYear, [
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
			]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function replayInvoicing(string $name, string $method, Invoicing $eInvoicing, array $input = []): \Throwable {

		return $this->replayPage('invoicing/invoicing', $name, $method, \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eInvoicing['id'],
		] + $input);

	}

	/** L'adresse du bouton que porte la zone de règlement d'une facture sans règlement. */
	private function getPaymentBoxUrl(\selling\Invoice|Invoicing $e, ?string $origin = NULL): ?string {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\UserLib::getByEmail(self::EMAIL_ADMIN));

		try {
			$box = \payment\PaymentTransactionUi::getPaymentBox($e, origin: $origin);
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		return (preg_match('/href="([^"]*)"/', $box, $match) === 1) ? $match[1] : NULL;

	}

	/**
	 * Le titre du panneau des règlements sur la facture que sa route charge, la vue lisant l'adresse de la requête.
	 * La réécriture des écrans de structure y ajoute `origin=internal`, qui recouvre celui d'un lien
	 * (main/main/conf/rewrite) : le rejeu ne passe pas par elle, l'appel l'ajoute donc de même.
	 */
	private function getPaymentPanelTitle(Invoicing $eInvoicing, string $url): ?string {

		parse_str((string)parse_url($url, PHP_URL_QUERY), $input);
		$input = ['origin' => 'internal'] + $input;

		$thrown = $this->replayInvoicing('/@/invoicing/invoicing:updatePayment', 'GET', $eInvoicing, $input);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau des règlements s\'ouvre, '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		// Le rejeu a rendu la requête d'avant : le titre se lit avec celle de la route
		$getInitial = $_GET;
		$_GET = $input;

		try {
			return new InvoicingUi()->updatePayment($data->e, $data->cInvoiceDeposit)->title;
		} finally {
			$_GET = $getInitial;
		}

	}

	/** L'empreinte des règlements que le panneau poste, lue dans son formulaire. */
	private function getPaymentState(Invoicing $eInvoicing): ?string {

		$thrown = $this->replayInvoicing('/@/invoicing/invoicing:updatePayment', 'GET', $eInvoicing);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau des règlements s\'ouvre, '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$body = new InvoicingUi()->updatePayment($data->e, $data->cInvoiceDeposit)->body;

		$this->assertEquals(1, preg_match('/<input[^>]*name="paymentState"[^>]*>/', $body, $input), 'le panneau poste l\'empreinte des règlements');

		return (preg_match('/value="([^"]*)"/', $input[0] ?? '', $value) === 1) ? $value[1] : NULL;

	}

	/** L'envoi du panneau : des virements reçus, par règlement (« '' » pour un nouveau), puis la ligne vide du formulaire. */
	private function sendPayments(Invoicing $eInvoicing, ?string $state, \payment\Method $eMethod, array $amounts): \Throwable {

		$n = count($amounts);

		return $this->replayInvoicing('/@/invoicing/invoicing:doUpdatePaymentCollection', 'POST', $eInvoicing, [
			'paymentState' => $state,
			'payment' => [...array_map(strval(...), array_keys($amounts)), ''],
			'method' => [...array_fill(0, $n, (string)$eMethod['id']), ''],
			'status' => [...array_fill(0, $n, \payment\Payment::PAID), ''],
			'amountIncludingVat' => [...array_values($amounts), ''],
			'paidAt' => [...array_fill(0, $n, \Clock::date()), ''],
		]);

	}

	private function getAmounts(Invoicing $eInvoicing): array {

		return \payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereStructure($this->eStructure)
			->whereInvoicing($eInvoicing)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id')
			->getColumn('amountIncludingVat', 'id');

	}

	private function replayAccountNumber(Line $eLine): \Throwable {

		return $this->replayPage('invoicing/line', 'doUpdateAccountNumberCollection', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'ids' => [(string)$eLine['id']],
			'accountNumber' => self::ACCOUNT_NUMBER,
		]);

	}

	private function readAccountNumber(Line $eLine): ?string {

		return Line::model()
			->select(['accountNumber'])
			->whereId($eLine['id'])
			->get()['accountNumber'];

	}

	/**
	 * Une facture comme la plateforme l'écrit à la synchronisation : build() n'a rien à y vérifier, aucun
	 * formulaire ne la pose.
	 */
	private function createInvoicing(string $direction, string $profile, array $values = []): Invoicing {

		$partnerId = 990000000 + mt_rand(0, 9999999);

		$eInvoicing = new Invoicing($values + [
			'partnerId' => $partnerId,
			'partner' => 1,
			'direction' => $direction,
			'processingRule' => InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => $profile,
			'number' => 'GR-'.$partnerId,
			'type' => 380,
			'date' => '2026-03-02',
			'status' => Invoicing::SYNCHRONIZED,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 12.0,
			'netPriceIncludingVat' => 12.0,
			'amountDueForPayment' => 12.0,
			'hasVat' => TRUE,
			'vat' => 2.0,
			'visible' => TRUE,
			'pdpStatus' => InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => \Clock::datetime(),
		]);

		InvoicingLib::create($eInvoicing);

		return $eInvoicing;

	}

	/** Une facture ordinaire générée, en mémoire : le panneau ne lit que l'élément qu'il reçoit. */
	private function createInvoiceUnpaid(): \selling\Invoice {

		return new \selling\Invoice([
			'id' => 1,
			'structure' => $this->eStructure,
			'customer' => new \selling\Customer(),
			'status' => \selling\Invoice::GENERATED,
			'profile' => \selling\Invoice::FINAL,
			'invoicing' => new Invoicing(),
			'date' => '2026-03-02',
			'paymentStatus' => \selling\Invoice::NOT_PAID,
			'priceIncludingVat' => 12.0,
			'netPriceIncludingVat' => 12.0,
			'paymentAmount' => NULL,
			'cPayment' => new \Collection(),
			'cPaymentMethod' => new \Collection(),
			// Posée par la page (`\payment\PaymentPageLib::updatePayment()`), que ce témoin ne traverse pas
			'paymentState' => '',
		]);

	}

	private function createLine(Invoicing $eInvoicing, ?string $subtype, float $netPriceExcludingVat): Line {

		$eLine = new Line([
			'invoicing' => $eInvoicing,
			'identifier' => '1',
			'subtype' => $subtype,
			'name' => 'Ligne',
			'description' => '',
			'netPriceExcludingVat' => $netPriceExcludingVat,
		]);

		// Sans build() : une ligne reçue naît de la synchronisation, avec sa facture
		Line::model()->insert($eLine);

		return $eLine;

	}

}
?>
