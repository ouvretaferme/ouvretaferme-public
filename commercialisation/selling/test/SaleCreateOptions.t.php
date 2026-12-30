<?php
namespace selling;

/**
 * La « Nouvelle vente » (`sale:doCreateCollection`) choisit son mode de règlement et porte un commentaire interne.
 *
 * Le mode choisi devient un règlement non payé de chaque vente créée, à la place du mode de la fiche du client
 * (`SaleLib::create()`). Un mode que la structure n'accepte pas pour le client est refusé : un effet de commerce,
 * réservé aux professionnels, pour un particulier.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=SaleCreateOptions
 */
class SaleCreateOptionsTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/** L'action que lève la route, puis ce qu'elle dit d'un refus, `NULL` quand elle n'en est pas un. */
	private function post(array $input): array {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input];

		$level = ob_get_level();
		ob_start();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'selling/sale:doCreateCollection'), new \stdClass());
			return ['aucune action', NULL];
		} catch(\NotAction $action) {

			// Le message d'un refus ne sort que dans l'erreur de développement que l'action garde
			preg_match('/Payment method not accepted for customer #\d+/', (string)new \ReflectionProperty(\NotAction::class, 'wrong')->getValue($action), $matches);

			return [get_class($action), $matches[0] ?? 'un autre refus'];

		} catch(\Action $action) {
			return [get_class($action), NULL];
		} finally {
			while(ob_get_level() > $level) {
				ob_end_clean();
			}
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

	}

	/** Le formulaire de la « Nouvelle vente » pour ces clients. */
	private function getInput(\Collection $cCustomer, \payment\Method $eMethod = new \payment\Method()): array {

		return [
			'structure' => $this->eStructure['id'],
			'customers' => $cCustomer->getIds(),
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::CONFIRMED,
			'paymentMethod' => $eMethod->empty() ? '' : $eMethod['id'],
			'comment' => 'Livrer au portail',
		];

	}

	/** Le mode de la structure du décor, actif. */
	private function getMethod(string $fqn): \payment\Method {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $fqn);

		$this->assertTrue($eMethod->notEmpty() and $eMethod['status'] === \payment\Method::ACTIVE, 'prémisse : la structure a le mode '.$fqn.', actif');

		return $eMethod;

	}

	/** Le client du décor, dont la fiche porte le virement par défaut. */
	private function getCustomerTransfer(): Customer {

		$eCustomer = $this->getCustomer();
		$eCustomer['defaultPaymentMethod'] = $this->getMethod(\payment\MethodLib::TRANSFER);

		// Sans build() : il jugerait que le mode est à la structure et ouvert au client, ce que getMethod() et le virement tiennent
		CustomerLib::update($eCustomer, ['defaultPaymentMethod']);

		return $eCustomer;

	}

	/** Les ventes de ce client, neuf dans la transaction du cas. */
	private function getSales(Customer $eCustomer): \Collection {

		return Sale::model()
			->select(Sale::getSelection())
			->whereStructure($this->eStructure)
			->whereCustomer($eCustomer)
			->getCollection();

	}

	/** Le règlement non payé de chaque vente porte le mode choisi, même quand la fiche du client en porte un autre. */
	public function testMethodChosen(): void {

		$cCustomer = new \Collection([$this->getCustomerTransfer(), $this->getCustomerOther()]);

		$this->assertEquals([\RedirectAction::class, NULL], $this->post($this->getInput($cCustomer, $this->getMethod(\payment\MethodLib::CHECK))), 'les ventes sont créées');

		foreach($cCustomer as $position => $eCustomer) {

			$cSale = $this->getSales($eCustomer);

			$this->assertEquals(1, $cSale->count(), 'une vente pour le client '.$position);

			$eSale = $cSale->first();

			$this->assertEquals('Livrer au portail', $eSale['comment'], 'le commentaire interne est écrit sur la vente du client '.$position);
			$this->assertEquals([[\payment\MethodLib::CHECK, \payment\Payment::NOT_PAID]], $this->getPayments($eSale), 'un seul règlement, par chèque et non payé, pour le client '.$position);

		}

	}

	/** Sans choix, chaque vente prend le mode de la fiche de son client, et aucun quand la fiche n'en porte pas. */
	public function testMethodFromCustomer(): void {

		$eCustomer = $this->getCustomerTransfer();
		$eCustomerNone = $this->getCustomerOther();

		$this->assertTrue($eCustomerNone['defaultPaymentMethod']->empty(), 'prémisse : la fiche du second client ne porte pas de mode');

		$this->assertEquals([\RedirectAction::class, NULL], $this->post($this->getInput(new \Collection([$eCustomer, $eCustomerNone]))), 'les ventes sont créées');

		$this->assertEquals([[\payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID]], $this->getPayments($this->getSales($eCustomer)->first()), 'la vente prend le virement de la fiche');
		$this->assertEquals([], $this->getPayments($this->getSales($eCustomerNone)->first()), 'la vente d\'un client sans mode n\'a pas de règlement');

	}

	public function testMethodRefusedForCustomer(): void {

		$eMethod = $this->getMethod(\payment\MethodLib::BILL_EXCHANGE);

		$this->assertEquals(\payment\Method::PRO, $eMethod['customerType'], 'prémisse : l\'effet de commerce est réservé aux professionnels');

		$eCustomer = $this->getCustomer();

		$this->assertEquals([\NotExpectedAction::class, 'Payment method not accepted for customer #'.$eCustomer['id']], $this->post($this->getInput(new \Collection([$eCustomer]), $eMethod)), 'le mode est refusé pour un particulier');
		$this->assertEquals(0, $this->getSales($eCustomer)->count(), 'aucune vente n\'est écrite');

		$eCustomerPro = $this->getCustomerPro();

		$this->assertEquals([\RedirectAction::class, NULL], $this->post($this->getInput(new \Collection([$eCustomerPro]), $eMethod)), 'témoin : le même mode passe pour un professionnel');
		$this->assertEquals([[\payment\MethodLib::BILL_EXCHANGE, \payment\Payment::NOT_PAID]], $this->getPayments($this->getSales($eCustomerPro)->first()), 'la vente du professionnel est à régler par effet de commerce');

	}

	/** Le mode et l'état de chaque règlement de la vente. */
	private function getPayments(Sale $eSale): array {
		return \payment\PaymentTransactionLib::getAll($eSale)->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['method']['fqn'], $ePayment['status']]);
	}

}
