<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le panneau « Rapprocher » redemandé sur une opération déjà rapprochée. Un retour arrière, un onglet resté ouvert et le
 * rechargement que le navigateur fait après le geste mènent à la page de l'opération, et un second envoi est refusé par son
 * nom sans rien écrire.
 *
 * Lancement : dev/test package=bank file=ReconciliationBack
 */
class ReconciliationBackTest extends ReconciliationFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';
	const EMAIL_OBSERVER = 'decor.f1.observateur@example.org';

	private function hasDecor(): bool {

		return (
			$this->requirePartner() and
			$this->assertDecorPresent(\user\UserLib::getByEmail(self::EMAIL_ADMIN)->notEmpty(), 'le compte administrateur du décor')
		);

	}

	/** La page jouée comme un navigateur la demande, par un clic (`ajax`) ou en page entière (`http`). */
	private function replayWith(string $requestedWith, string $name, string $method, string $email, array $input): \Throwable {

		$property = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $property->getValue();

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose
		\session\SessionLib::set('userDeletedAt', NULL);
		$property->setValue(NULL, $requestedWith);

		try {
			return $this->replayPage('bank/reconciliation', $name, $method, \user\UserLib::getByEmail($email), $input);
		} finally {
			$property->setValue(NULL, $requestedWithInitial);
		}

	}

	private function open(string $requestedWith, Cashflow $eCashflow, array $input = [], string $email = self::EMAIL_ADMIN): \Throwable {

		return $this->replayWith($requestedWith, 'create', 'GET', $email, [
			'structure' => (string)$this->eStructure['id'],
			'cashflow' => (string)$eCashflow['id'],
		] + $input);

	}

	private function send(Cashflow $eCashflow, \invoicing\Invoicing $eInvoicing): \Throwable {

		return $this->replayWith('ajax', 'doCreate', 'POST', self::EMAIL_ADMIN, [
			'structure' => (string)$this->eStructure['id'],
			'cashflow' => (string)$eCashflow['id'],
			'thirdParty' => (string)$this->getThirdParty()['id'],
			'documents' => [Reconciliation::getCheckboxValue($eInvoicing)],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'amount' => (string)self::AMOUNT,
		]);

	}

	private function readStatus(Cashflow $eCashflow): ?string {

		return Cashflow::model()
			->select(['reconciliationStatus'])
			->whereId($eCashflow)
			->get()['reconciliationStatus'];

	}

	/** Une opération de `$amount` rapprochée par le panneau d'une facture émise de `AMOUNT`, vide si le geste échoue. */
	private function createReconciled(float $amount, string $statusExpected): Cashflow {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, $amount, 'Virement déjà rapproché');

		$this->assertTrue($this->open('http', $eCashflow) instanceof \ViewAction, 'avant le geste, le panneau s\'ouvre');

		$thrown = $this->send($eCashflow, $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT));

		if(
			$this->assertFalse($thrown instanceof \FailAction, 'le rapprochement est accepté : '.$this->describeThrown($thrown)) and
			$this->assertEquals($statusExpected, $this->readStatus($eCashflow), 'l\'état de l\'opération après le geste')
		) {
			return $eCashflow;
		}

		return new Cashflow();

	}

	private function checkWelcome(\Throwable $thrown, Cashflow $eCashflow, string $label): void {

		if($this->assertTrue($thrown instanceof \RedirectAction, $label.' : le panneau mène ailleurs qu\'à une erreur, '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$url = new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown);

		$this->assertTrue(str_ends_with($url, '/'.$this->eStructure['id'].'/banque/operation/'.$eCashflow['id']), $label.' : la page de l\'opération, et non '.$url);

		// La même adresse rouvre le panneau une fois le rapprochement annulé (`testPanelReopensOnceCanceled()`)
		$this->assertEquals('HTTP/1.1 302 Found', new \ReflectionProperty(\RedirectAction::class, 'httpStatus')->getValue($thrown), $label.' : une redirection provisoire');

		// `Ajax.Navigation` (framework/util/static/js/ajax.js) inscrit l'adresse du panneau dans l'historique avant de suivre la redirection
		$this->assertEquals('replace', new \ReflectionProperty(\RedirectAction::class, 'mode')->getValue($thrown), $label.' : le panneau ne reste pas dans l\'historique');

	}

	public function testBackOpensTheOperation(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createReconciled(self::AMOUNT, Cashflow::TOTAL);

		if($eCashflow->empty()) {
			return;
		}

		$this->checkWelcome($this->open('http', $eCashflow), $eCashflow, 'depuis l\'opération');
		$this->checkWelcome($this->open('http', $eCashflow, ['origin' => 'pending', 'month' => '2026-11']), $eCashflow, 'depuis l\'import des ventes');

		// La page où l'on arrive s'ouvre, sur la même opération
		$thrown = $this->replayPage('bank/cashflow', '/@/banque/operation/{id}', 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eCashflow['id'],
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'la page de l\'opération s\'ouvre : '.$this->describeThrown($thrown))) {
			$this->assertTrue($this->getElementReplayed()->is($eCashflow), 'la page est celle de l\'opération rapprochée');
		}

		// Importée en comptabilité depuis : sans l'import, seul son état change
		Cashflow::model()->whereId($eCashflow)->update(['status' => Cashflow::ALLOCATED]);
		$this->checkWelcome($this->open('http', $eCashflow), $eCashflow, 'une fois en comptabilité');

	}

	public function testPanelReopensOnceCanceled(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createReconciled(self::AMOUNT, Cashflow::TOTAL);

		if($eCashflow->empty()) {
			return;
		}

		$this->checkWelcome($this->open('http', $eCashflow), $eCashflow, 'avant l\'annulation');

		$cReconciliation = ReconciliationLib::getByCashflow($eCashflow);

		if($this->assertEquals(1, $cReconciliation->count(), 'le rapprochement à annuler') === FALSE) {
			return;
		}

		ReconciliationLib::delete($cReconciliation->first());

		$thrown = $this->open('http', $eCashflow);
		$this->assertTrue($thrown instanceof \ViewAction, 'une fois le rapprochement annulé, le panneau s\'ouvre de nouveau : '.$this->describeThrown($thrown));

	}

	public function testPartialOperationKeepsItsPanel(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createReconciled(3 * self::AMOUNT, Cashflow::PARTIAL);

		if($eCashflow->empty()) {
			return;
		}

		$thrown = $this->open('http', $eCashflow);
		$this->assertTrue($thrown instanceof \ViewAction, 'il reste à rapprocher, le panneau s\'ouvre : '.$this->describeThrown($thrown));

		$thrown = $this->send($eCashflow, $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT));
		$this->assertFalse($thrown instanceof \FailAction, 'un second document se rapproche du reste : '.$this->describeThrown($thrown));
		$this->assertEquals([self::AMOUNT, self::AMOUNT], array_map(fn($amount) => round((float)$amount, 2), array_values($this->getReconciliationAmounts($eCashflow))), 'les deux rapprochements sont écrits');

	}

	public function testReloadAfterTheGestureOpensTheOperation(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createReconciled(self::AMOUNT, Cashflow::TOTAL);

		if($eCashflow->empty()) {
			return;
		}

		// Un panneau ouvert seul (F5, onglet neuf) se redemande lui-même en ajax après l'envoi (`ajaxReload`, ajax.js)
		$this->checkWelcome($this->open('ajax', $eCashflow), $eCashflow, 'au rechargement');

	}

	public function testSecondSendIsRefusedByItsName(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createReconciled(self::AMOUNT, Cashflow::TOTAL);

		if($eCashflow->empty()) {
			return;
		}

		$reconciliations = $this->getReconciliationAmounts($eCashflow);
		$payments = $this->getPaymentAmounts($eCashflow);

		$this->assertEquals([1, 1], [count($reconciliations), count($payments)], 'le geste a écrit un rapprochement et un règlement');

		$eInvoicingOther = $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT);
		$thrown = $this->send($eCashflow, $eInvoicingOther);

		if($this->assertTrue($thrown instanceof \FailAction, 'le second envoi est refusé avec un message : '.$this->describeThrown($thrown))) {
			$this->assertTrue($thrown->getFailWatch()->has('Cashflow::reconciled'), 'le refus dit que l\'opération est déjà rapprochée');
		}

		$this->assertTrue(is_string(AlertUi::getError('Cashflow::reconciled')), 'le refus a son message');

		$this->assertEquals($reconciliations, $this->getReconciliationAmounts($eCashflow), 'aucun rapprochement de plus');
		$this->assertEquals($payments, $this->getPaymentAmounts($eCashflow), 'aucun règlement de plus');
		$this->assertTrue(ReconciliationLib::getByInvoicing($eInvoicingOther)->empty(), 'la seconde facture reste sans rapprochement');

	}

	public function testOnlyWhoSeesTheAccountsIsWelcomed(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createReconciled(self::AMOUNT, Cashflow::TOTAL);

		if($eCashflow->empty()) {
			return;
		}

		// Le rôle change dans les seules adhésions que ce processus garde en mémoire
		$eUser = \user\UserLib::getByEmail(self::EMAIL_OBSERVER);
		$cMember = \structure\MemberLib::getActiveByUser($eUser);

		if($this->assertDecorPresent($cMember->offsetExists($this->eStructure['id']), 'le compte '.self::EMAIL_OBSERVER.' de F1') === FALSE) {
			return;
		}

		$eRole = $cMember[$this->eStructure['id']]['role'];

		try {

			$eRole['accounting'] = \structure\Role::LIMITED;

			$this->checkWelcome($this->open('http', $eCashflow, email: self::EMAIL_OBSERVER), $eCashflow, 'en consultation');

			$thrown = $this->replayPage('bank/cashflow', '/@/banque/operation/{id}', 'GET', $eUser, [
				'structure' => (string)$this->eStructure['id'],
				'id' => (string)$eCashflow['id'],
			]);
			$this->assertTrue($thrown instanceof \ViewAction, 'en consultation, la page de l\'opération s\'ouvre : '.$this->describeThrown($thrown));

			$eRole['accounting'] = \structure\Role::DENIED;

			$thrown = $this->open('http', $eCashflow, email: self::EMAIL_OBSERVER);
			$this->assertTrue($thrown instanceof \NotAllowedAction, 'sans accès à la comptabilité, le panneau reste interdit : '.$this->describeThrown($thrown));

		} finally {
			\structure\MemberLib::clearCache();
		}

	}

	public function testOperationWrittenByHandIsStillRefused(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement écrit à la main');

		$this->assertTrue($this->open('http', $eCashflow) instanceof \ViewAction, 'en attente, le panneau s\'ouvre');

		// Sans les écritures : l'état seul ferme le panneau
		Cashflow::model()->whereId($eCashflow)->update(['status' => Cashflow::ALLOCATED]);

		$thrown = $this->open('http', $eCashflow);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'une opération jamais rapprochée garde son refus à l\'ouverture : '.$this->describeThrown($thrown));

		$thrown = $this->send($eCashflow, $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT));
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'et à l\'envoi : '.$this->describeThrown($thrown));
		$this->assertEquals([], array_values($this->getReconciliationAmounts($eCashflow)), 'rien n\'est rapproché');

	}

}
