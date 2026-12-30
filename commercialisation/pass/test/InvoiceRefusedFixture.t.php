<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Décor des refus de facture : le refus est provoqué sans rien fausser hors de la transaction, par une facture de la
 * structure datée de demain, avant laquelle aucune autre ne se date (`Invoice::date.past`). Remise à sa date, la facture
 * passe. Les warnings du geste sont recueillis.
 */
abstract class InvoiceRefusedFixtureTest extends PassFixtureTest {

	private \user\User $eUserInitial;

	protected array $warnings = [];

	public function setUp(): void {

		parent::setUp();

		// `doUpdatePaymentCollection()` signe ses lignes de l'utilisateur connecté
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$this->warnings = [];

		set_error_handler(function(int $code, string $message): bool {
			$this->warnings[] = $message;
			return TRUE;
		}, E_USER_WARNING);

	}

	public function tearDown(): void {

		restore_error_handler();

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	protected function getSale(Pass|\selling\Sale $e): \selling\Sale {
		return \selling\SaleLib::getById(($e instanceof Pass) ? $e['sale']['id'] : $e['id']);
	}

	/**
	 * Une facture de la structure datée de demain, la suivante ne pouvant la précéder (`InvoiceLib::getLastDate()`) : celle
	 * d'un autre abonnement réglé à l'ajout, puis décalée sans build(), qui refuse une date future. C'est l'état que le
	 * test éprouve, annulé avec la transaction.
	 */
	protected function putInvoiceAhead(): \selling\Invoice {

		$eSaleOther = $this->getSale($this->subscribe($this->createOffer(), $this->getPaid(\Clock::date())));

		$eInvoice = \selling\Invoice::model()
			->select(['id', 'date'])
			->whereId($eSaleOther['invoice'])
			->get();

		\selling\Invoice::model()->update($eInvoice, ['date' => date('Y-m-d', \Clock::shift('+1 day'))]);

		return $eInvoice;

	}

	// Sans build(), comme `putInvoiceAhead()`, qui l'a décalée
	protected function restoreInvoice(\selling\Invoice $eInvoice): void {
		\selling\Invoice::model()->update($eInvoice, ['date' => $eInvoice['date']]);
	}

	protected function getEvent(): \selling\Event {
		return \selling\Event::model()->select('id')->whereFqn('pass-invoice-missing')->get();
	}

	protected function countHistory(\selling\Sale $eSale): int {

		return \selling\History::model()
			->whereSale($eSale)
			->whereEvent($this->getEvent())
			->count();

	}

	protected function countDeposits(\selling\Sale $eSale): int {
		return \selling\Invoice::model()->whereDepositSale($eSale)->count();
	}

	protected function addPayment(\selling\Sale $eSale, float $amount): void {

		$cMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer());

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => $cMethod->first(),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]));

	}

	// Les refus que l'écran de création de la facture rend, aucun quand il la crée
	protected function readInvoiceRefused(Pass $ePass): array {

		$action = $this->postInvoice($ePass['sale']);

		return ($action instanceof \FailAction) ? array_column($action->getFailWatch()->get(), 1) : [];

	}

	/**
	 * Le disque « Facturer » de la fiche, avec sa cause quand il est éteint, et s'il est ouvert. Vide quand la fiche ne l'a
	 * pas.
	 *
	 * @return array<string, bool>
	 */
	protected function readInvoiceDisc(Pass $ePass): array {

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		return array_filter($this->getDiscs($html), fn(string $label) => str_starts_with($label, s("Facturer")), ARRAY_FILTER_USE_KEY);

	}

	protected function countInvoiceLinks(Pass $ePass): int {

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		return self::parseRendered($html)->querySelectorAll('a[href="/selling/invoice:create?customer='.$ePass['customer']['id'].'&sale='.$ePass['sale']['id'].'"]')->length;

	}

	protected function assertInvoiceOpened(Pass $ePass, string $label): void {

		$this->assertEquals([[s("Facturer") => TRUE], 1], [$this->readInvoiceDisc($ePass), $this->countInvoiceLinks($ePass)], $label.', la fiche mène à l\'écran, à un seul endroit');
		$this->assertTrue($this->openInvoice($ePass['sale']) instanceof \ViewAction, $label.', l\'écran s\'ouvre');

	}

	/**
	 * La facture d'un abonnement, ou la facture d'avoir d'un avoir, refusée pour la même raison à l'ouverture de son écran, à
	 * son envoi et par l'API, sans rien écrire.
	 */
	protected function assertInvoiceRefused(Pass|\selling\Sale $e, string $refusal, string $label): void {

		$countInvoices = fn(): int => \selling\Invoice::model()->whereStructure($this->eStructure)->count();

		$eSale = $this->getSale($e);
		$invoices = $countInvoices();
		$refused = ['Invoice::sales.'.$refusal];

		$this->assertEquals([\FailAction::class, $refused], $this->describeAction($this->openInvoice($eSale)), $label.' : l\'écran est refusé');
		$this->assertEquals([\FailAction::class, $refused], $this->describeAction($this->postInvoice($eSale)), $label.' : l\'envoi est refusé');
		$this->assertEquals([400, $refused], $this->postInvoiceByApi($eSale), $label.' : l\'API le refuse aussi');
		$this->assertEquals([$invoices, TRUE], [$countInvoices(), $this->getSale($eSale)['invoice']->empty()], $label.' : rien n\'est écrit');

	}

	/** L'enregistrement ouvert chez le prestataire, tel que le navigateur du client le rend. */
	const SETUP = ['setupIntent' => 'seti_carte'];

	// `$run` avec le prestataire de carte et celui des liens de paiement des tests
	protected function runWithCards(\Closure $run): void {

		CardProviderFixture::install();
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

		try {
			$run();
		} finally {
			\payment\PartnerProviderFixture::uninstall();
			\payment\PartnerLib::clearCache();
			CardProviderFixture::uninstall();
		}

	}

	protected function saveCard(Pass $ePass): void {

		$fw = new \FailWatch();
		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));
		$this->assertTrue($fw->ok(), 'décor : la carte enregistrée : '.json_encode($fw->get()));

	}

	// Le formulaire des règlements tel qu'il se poste, une ligne payée, joué par l'action de la page (`PaymentPanel.t.php`)
	protected function postPanel(\selling\Sale $eSale, float $amount): \Action {

		$eMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first();

		$_POST = [
			'id' => $eSale['id'],
			'payment' => ['', ''],
			'method' => [$eMethod['id']],
			'status' => [\payment\Payment::PAID],
			'amountIncludingVat' => [$amount],
			'paidAt' => [\Clock::date()],
		];

		$data = new \stdClass();
		$data->e = \selling\SaleLib::getById($eSale['id']);

		try {
			\payment\PaymentPageLib::doUpdatePaymentCollection()->call(new class {}, $data);
		} catch(\Action $action) {
			return $action;
		} finally {
			$_POST = [];
		}

		throw new \Exception('No action');

	}

	// La fiche de l'abonnement, telle que sa vue la rend
	protected function renderRecord(Pass $ePass): string {
		return $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1];
	}

	/**
	 * Ce qui invite à enregistrer une carte. La demande par e-mail se refuse au geste, et l'e-mail du second refus se lit sans
	 * débit : la carte qu'il dit retirée n'a pas pu servir sur un abonnement facturé, ni où les cartes ne s'enregistrent pas.
	 *
	 * @return array<string, bool>
	 */
	protected function readInvitations(Pass $ePass): array {

		$ePassCard = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassCard);

		$ePayment = $ePassCard['cPayment']->first();
		$ePayment['cardFailure'] = Payment::DECLINED;

		[, $text] = $this->runOpen(fn() => MailUi::getCardFailedMail($ePassCard, $ePayment, new \payment\Link(), TRUE));

		return [
			'fiche' => str_contains($this->renderRecord($ePass), '/pass/pass:doRequestCard'),
			'commande' => str_contains($this->renderCustomer($ePass)[1], 'href="'.PassUi::urlCard($ePass).'"'),
			'page de la carte' => str_contains($this->renderCard($ePass), s("Enregistrer la carte").'</button>'),
			'e-mail du second refus' => str_contains(html_entity_decode($text, ENT_QUOTES), 'vous enregistrez une autre carte'),
		];

	}

	// La page de la carte telle que le client la lit, vide quand elle est introuvable
	protected function renderCard(Pass $ePass): string {

		[$page, $name, $input] = ['pass/card', '/commande/{id}/carte', ['id' => (string)$ePass['sale']['id']]];

		return $this->runAsCustomer(fn() => $this->withRequest('GET', $input, function() use($page, $name, $input) {

			$action = $this->runOpen(fn() => $this->runPage($page, $name, 'GET', $input));

			return ($action instanceof \NotExistsAction) ? '' : $this->renderAction($action, $page, $name)[1];

		}));

	}

	// Un geste de la page de la carte, envoyé par le client
	protected function postCard(Pass $ePass, string $action, array $input = []): \Action {
		return $this->runAsCustomer(fn() => $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/'.$action, 'POST', $input + ['id' => (string)$ePass['sale']['id']])));
	}

	protected function runAsCustomer(\Closure $run): mixed {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

		try {
			return $run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

}
?>
