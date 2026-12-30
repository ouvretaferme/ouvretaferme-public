<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le choix d'une opération pour un règlement venu des règlements sans trace : le lien « Rapprocher »
 * de chaque ligne ramène le mois que la précomptabilité régularise (`month=AAAA-MM`), seul que
 * `ResumeLib::getPendingPeriod()` reconnaisse au retour du rapprochement.
 *
 * Le paramètre de la liste portait aussi l'intertitre du mois, écrit dans la même variable au premier
 * intertitre (« Janvier 2026 ») : le lien ramenait ce libellé, et le retour après l'enregistrement
 * tombait sur « La page que vous avez demandée n'existe pas ». Vu le 27/11/2026 en dev.
 *
 * Le mois ne passe qu'au format AAAA-MM (`ResumeLib::readPendingMonth()`) et s'encode dans l'adresse de retour.
 *
 * Une fois le règlement rapproché, la grille de ce mois prend la place du panneau dans l'historique du navigateur : un
 * retour arrière redemandait le panneau sur une opération déjà rapprochée.
 *
 * Lancement : dev/test package=bank file=CashflowPendingMonth
 */
class CashflowPendingMonthTest extends BankFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	const AMOUNT = 42.0;

	const MONTH = '2026-01';

	public function init(): void {

		parent::init();

		// Le lien suit canManageAccounting() de la structure connectée, dont la base de test ne charge que
		// id et version
		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	public function testReconciliateLinkKeepsTheRequestedMonth(): void {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date());
		$ePayment = $this->getPaymentForReconciliation($eSale);

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor bancaire', \Clock::date());

		// Le lien ne s'offre qu'à qui gère la comptabilité : l'administrateur du décor, connecté avant
		// les attaches de la page, qui suivent elles aussi ses droits (canProof())
		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		try {

			// Ce que cashflow.p.php pose sur chaque ligne avant la liste
			$cCashflow = new \Collection([$eCashflow['id'] => $eCashflow]);
			CashflowLib::attachAccountingGap($cCashflow);
			AnnotationLib::attach($cCashflow);
			MemoLib::attach($this->eStructure, $cCashflow);
			ReconciliationLib::attachInvoicingAccounted($cCashflow);
			\cash\SuggestionLib::attachStripePayout($cCashflow);

			if($this->eStructure->canProof()) {
				\proof\CashflowLib::fillCashflows($cCashflow);
			}

			$eCashflow['eLoan'] = new \loan\Loan();
			$eCashflow['reconciliateConfidence'] = NULL;

			if($this->assertDecorPresent($eCashflow->acceptReconciliate(), 'une opération en attente que le lien propose de rapprocher') === FALSE) {
				return;
			}

			// Le tri par date est celui de la page, et lui seul pose les intertitres de mois
			$h = new CashflowUi()->list(
				$this->eStructure, $cCashflow, $this->getBankAccount(), new Import(), new \Search(sort: 'date-'),
				FALSE, FALSE, new \Collection(), $ePayment, self::MONTH
			);

		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		$link = '&cashflow='.$eCashflow['id'].'&payment='.$ePayment['id'].'&origin=pending&month=';

		$this->assertTrue(str_contains(html_entity_decode($h), $link.self::MONTH.'"'), 'le lien « Rapprocher » ramène le mois reçu');

	}

	/**
	 * Le mois repart dans des adresses (`urlMonth()`, le lien « Rapprocher ») : un guillemet lu dans l'URL
	 * fermait l'attribut et posait une balise dans la page de qui ouvrait le lien.
	 */
	public function testAMonthThatIsNotAMonthIsDropped(): void {

		$attack = '"><img src=x onerror=alert(1)>';

		$this->assertEquals(self::MONTH, \preaccounting\ResumeLib::readPendingMonth(self::MONTH), 'un mois AAAA-MM passe');
		$this->assertEquals(NULL, \preaccounting\ResumeLib::readPendingMonth($attack), 'un guillemet suivi d\'une balise ne passe pas');
		$this->assertEquals(NULL, \preaccounting\ResumeLib::readPendingMonth(self::MONTH.'"'), 'un mois suivi d\'un guillemet ne passe pas');
		$this->assertEquals(NULL, \preaccounting\ResumeLib::readPendingMonth(NULL), 'sans mois, rien');

		$this->assertFalse(str_contains(\preaccounting\PreaccountingUi::urlMonth($this->eStructure, $attack), '"'), 'l\'adresse de retour encode ce qu\'elle reçoit');

	}

	/** Depuis l'opération bancaire choisie, puis depuis le règlement réparti sur ses opérations. */
	public function testTheMonthReplacesThePanelInTheHistory(): void {

		if($this->assertDecorPresent(\user\UserLib::getByEmail(self::EMAIL_ADMIN)->notEmpty(), 'le compte administrateur du décor') === FALSE) {
			return;
		}

		$gestures = [
			'doCreate' => fn(\payment\Payment $ePayment, Cashflow $eCashflow) => [
				'cashflow' => (string)$eCashflow['id'],
				'customer' => (string)$ePayment['sale']['customer']['id'],
				'documents' => [Reconciliation::getCheckboxValue($ePayment)],
				'paymentMethod' => (string)$ePayment['method']['id'],
				'amount' => (string)self::AMOUNT,
			],
			'doCreateForPayment' => fn(\payment\Payment $ePayment, Cashflow $eCashflow) => [
				'payment' => (string)$ePayment['id'],
				'cashflow' => [(string)$eCashflow['id']],
			],
		];

		foreach($gestures as $name => $getInput) {

			$ePayment = $this->getPaymentForReconciliation($this->createSaleForExport(self::AMOUNT, \Clock::date()));
			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor bancaire', \Clock::date());

			$thrown = $this->replayPage('bank/reconciliation', $name, 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
				'structure' => (string)$this->eStructure['id'],
				'origin' => 'pending',
				'month' => self::MONTH,
			] + $getInput($ePayment, $eCashflow));

			if($this->assertTrue($thrown instanceof \RedirectAction, $name.' : le geste ramène au mois, '.$this->describeThrown($thrown)) === FALSE) {
				continue;
			}

			$status = Cashflow::model()->select(['reconciliationStatus'])->whereId($eCashflow)->get()['reconciliationStatus'];

			$this->assertEquals(Cashflow::TOTAL, $status, $name.' : l\'opération est rapprochée');

			$url = new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown);

			$this->assertEquals(\preaccounting\PreaccountingUi::urlMonth($this->eStructure, self::MONTH, success: 'bank\\Reconciliation::created'), $url, $name.' : la grille du mois reçu');
			$this->assertEquals('replace', new \ReflectionProperty(\RedirectAction::class, 'mode')->getValue($thrown), $name.' : à la place du panneau dans l\'historique');

		}

	}

}
?>
