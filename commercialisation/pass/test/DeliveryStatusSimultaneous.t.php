<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/StatusMessageFixture.php';

/**
 * « Préparé » sur trois dates (`doUpdatePreparedCollection`), pendant que quelqu'un d'autre change la livraison de la deuxième : la route a
 * tout lu, elle écrit la première, et l'autre geste arrive avant la suite (`SimultaneousDatabaseFixture::play()`).
 *
 * - la livraison dont le client est désactivé entre-temps ne prend pas de vente, et n'arrête pas le geste ;
 * - celle décalée entre-temps garde sa nouvelle date ;
 * - celle préparée entre-temps ne prend pas de seconde vente ;
 * - dans les trois cas les autres dates sont préparées, et le message dit qu'une livraison a changé.
 *
 * « Annulé » sur les deux livraisons du 10 a la même fenêtre : celle décalée, livrée ou passée à l'autre pastille entre-temps
 * reste, et deux envois du même panneau n'annulent chaque livraison qu'une fois. Une panne au milieu laisse annulées
 * celles qui le sont, et la liste montre le reste. Un refus levé transaction ouverte défait la sienne et laisse passer la suivante.
 *
 * Deux autres gestes ont la même fenêtre : le panneau « Repasser à Confirmé », dont une préparée est livrée, et « Créer les
 * ventes », dont le client se désactive.
 *
 * « Préparé » et non « Livré », qui signerait les ventes et demande les informations légales, que cette structure n'a pas : les
 * deux gestes ont la même boucle. Le client désactivé avant l'envoi est dans `DeliverySaleStatus`.
 *
 * L'horloge est le jeudi 24 décembre 2026. Rose est livrée les 10, 24 et 31, ses ventes déjà créées, sans quoi le geste
 * tirerait des numéros de document. Le client du 17 n'a la sienne que là où sa livraison est préparée.
 *
 * Lancement : dev/test package=pass file=DeliveryStatusSimultaneous
 */
class DeliveryStatusSimultaneousTest extends SimultaneousFixtureTest {

	use \structure\PageReplayFixture;
	use StatusMessageFixture;

	const DECOR = 'Décor DeliveryStatus';

	const NOW = '2026-12-24 10:00:00';

	const DUE = ['2026-12-10', '2026-12-17', '2026-12-24'];

	/** Le client du 17 se désactive : sa vente ne peut plus naître. */
	public function testInactiveMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeTwo();

		$this->assertOthersPrepared(
			$ePass,
			// Sans CustomerLib::update(), qui désactiverait aussi le contact de cette adresse, que le décor ne remet pas
			fn() => \selling\Customer::model()->update($ePassOther['customer'], ['status' => \selling\Customer::INACTIVE])
		);

		$this->assertTrue($this->getDelivery($ePassOther, 1)['sale']->empty(), 'la sienne n\'a pas de vente');

	}

	/** La livraison du 17 passe au 31. */
	public function testMovedMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeTwo();

		$eDelivery = $this->getDelivery($ePassOther, 1);
		$eDelivery['date'] = '2026-12-31';

		$this->assertOthersPrepared(
			$ePass,
			fn() => $this->assertTrue(DeliveryLib::move($eDelivery), 'témoin : la livraison est décalée')
		);

		$this->assertEquals(['2026-12-31', Delivery::PLANNED], $this->readDelivery($ePassOther, 1), 'la sienne reste à livrer, à sa nouvelle date');
		$this->assertTrue($this->getDelivery($ePassOther, 1)['sale']->empty(), 'sans vente');

	}

	/** Un collègue prépare celle du 17. */
	public function testPreparedMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeTwo();
		$this->createSold($ePassOther, 1);

		$eSale = $this->getDelivery($ePassOther, 1)['sale'];

		$this->assertOthersPrepared(
			$ePass,
			fn() => $this->assertTrue(DeliveryLib::updateSaleStatus($this->getDelivery($ePassOther, 1), \selling\Sale::PREPARED), 'témoin : le collègue la prépare')
		);

		$this->assertTrue($this->getDelivery($ePassOther, 1)['sale']->is($eSale), 'la sienne garde sa vente');
		$this->assertEquals(\selling\Sale::PREPARED, $this->readSale($ePassOther, 1), 'préparée');

	}

	/** Trois préparées, reprises par le panneau, et un collègue livre celle du 17. */
	public function testPreparedDeliveredMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeTwo();
		$this->createSold($ePassOther, 1);

		foreach([[$ePass, 1], [$ePass, 2], [$ePassOther, 1]] as [$ePassSold, $position]) {
			$this->assertTrue(DeliveryLib::updateSaleStatus($this->getDelivery($ePassSold, $position), \selling\Sale::PREPARED), 'décor : préparée');
		}

		$deliveries = $this->getPosted();
		$thrown = $this->playStatus('doUpdateConfirmedCollection', ['deliveries' => $deliveries, 'prepared' => implode(';', $deliveries)], fn() => $this->setDone($ePassOther, 1));

		if($this->assertTrue($thrown instanceof \ViewAction, 'le geste va au bout : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals([\selling\Sale::CONFIRMED, \selling\Sale::CONFIRMED], [$this->readSale($ePass, 1), $this->readSale($ePass, 2)], 'les deux autres sont confirmées');
		$this->assertEquals(Delivery::DONE, $this->getDelivery($ePassOther, 1)['status'], 'celle du 17 reste livrée');
		$this->assertEquals(['Les 2 livraisons sont repassées à Confirmé. Une livraison a changé entre-temps et n\'a pas été modifiée.'], array_map(self::getMessageText(...), $this->readStatusMessages($thrown, 'doUpdateConfirmedCollection')), 'le message la compte');

	}

	/** « Créer les ventes » du 17, dont le client se désactive après la lecture de la date et avant celle de sa fiche. */
	public function testCreateSalesInactiveMeanwhile(): void {

		[, $ePassOther] = $this->subscribeTwo();

		if($this->assertDecorPresent(DeliveryLib::getByDate($this->eStructure, self::DUE[1])->count() === 1, 'la livraison du cas, seule de la structure le '.self::DUE[1]) === FALSE) {
			return;
		}

		// La date se lit, puis le rang de ses livraisons : la première lecture de la fiche qui suit est celle de la vente
		$reads = 0;

		$isCustomerRead = function(string $query) use(&$reads): bool {

			$isFrom = fn(\ModuleModel $m): bool => str_contains($query, ' FROM `'.$m->getDatabase().'`.`'.$m->getTable().'`');

			if($isFrom(Delivery::model())) {
				$reads++;
			}

			return ($reads >= 2 and $isFrom(\selling\Customer::model()));

		};

		$thrown = SimultaneousDatabaseFixture::play(
			fn() => $this->replayPage('pass/delivery', 'doCreateSales', 'POST', \user\ConnectionLib::getOnline(), ['structure' => (string)$this->eStructure['id'], 'date' => self::DUE[1]]),
			$isCustomerRead,
			// Sans CustomerLib::update(), comme dans `testInactiveMeanwhile()`
			fn() => \selling\Customer::model()->update($ePassOther['customer'], ['status' => \selling\Customer::INACTIVE])
		);

		if($this->assertTrue($thrown instanceof \ReloadAction, 'le geste va au bout : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertTrue($this->getDelivery($ePassOther, 1)['sale']->empty(), 'aucune vente');
		$this->assertEquals(
			'La vente '.\entry\IntentionUi::of($ePassOther['customer']->getName(), lower: FALSE).' n\'a pas été créée, ce client est désactivé.',
			AlertUi::getSuccess('Delivery::salesCreated', new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($thrown)),
			'le message le nomme'
		);

	}

	/** La seconde livraison du 10 passe au 31 pendant que la première s'annule. */
	public function testCancelMovedMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();

		$eDelivery = $this->getDelivery($ePassOther, 1);
		$eDelivery['date'] = '2026-12-31';

		$this->assertFirstCanceled($ePass, fn() => $this->assertTrue(DeliveryLib::move($eDelivery), 'témoin : la livraison est décalée'));

		$this->assertEquals(['2026-12-31', Delivery::PLANNED], $this->readDelivery($ePassOther, 1), 'la sienne reste à livrer, à sa nouvelle date');

	}

	/** Un collègue livre la seconde. */
	public function testCancelDeliveredMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();

		$this->assertFirstCanceled($ePass, fn() => $this->setDone($ePassOther, 1));

		$this->assertEquals(Delivery::DONE, $this->getDelivery($ePassOther, 1)['status'], 'la sienne reste livrée');

	}

	/** Un collègue prépare la seconde : le geste de « Confirmé » la laisse, avec sa vente. */
	public function testCancelPreparedMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();
		$this->createSold($ePassOther, 1);

		$this->assertFirstCanceled($ePass, fn() => $this->assertTrue(DeliveryLib::updateSaleStatus($this->getDelivery($ePassOther, 1), \selling\Sale::PREPARED), 'témoin : le collègue la prépare'));

		$this->assertEquals([Delivery::PLANNED, \selling\Sale::PREPARED], [$this->getDelivery($ePassOther, 1)['status'], $this->readSale($ePassOther, 1)], 'la sienne reste préparée');

	}

	/** L'inverse : le geste de « Préparé » laisse celle qu'un collègue repasse à Confirmé. */
	public function testCancelConfirmedMeanwhile(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();

		foreach([$ePass, $ePassOther] as $ePassSold) {
			$this->createSold($ePassSold, 1);
			$this->assertTrue(DeliveryLib::updateSaleStatus($this->getDelivery($ePassSold, 1), \selling\Sale::PREPARED), 'décor : préparée');
		}

		$this->assertFirstCanceled(
			$ePass,
			fn() => $this->assertTrue(DeliveryLib::updateSaleStatus($this->getDelivery($ePassOther, 1), \selling\Sale::CONFIRMED), 'témoin : le collègue la repasse à Confirmé'),
			\selling\Sale::PREPARED
		);

		$this->assertEquals([Delivery::PLANNED, \selling\Sale::CONFIRMED], [$this->getDelivery($ePassOther, 1)['status'], $this->readSale($ePassOther, 1)], 'la sienne reste confirmée');

	}

	/** Le même panneau envoyé deux fois : le second envoi passe en entier avant que le premier prenne son premier verrou, la fiche. */
	public function testCancelTwice(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();

		$done = NULL;

		$input = $this->getPostedCancel();

		$thrown = $this->playCancel($input, \selling\Customer::model(), function() use($input, &$done) {
			$done = $this->getData($this->replayCancel($input))->done;
		});

		if($this->assertTrue($thrown instanceof \ViewAction, 'le geste va au bout : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals([2, 0, 2], [$done, $this->getData($thrown)->done, $this->getData($thrown)->skipped], 'l\'un annule les deux, l\'autre aucune');
		$this->assertEquals(['2 livraisons ont changé entre-temps et n\'ont pas été modifiées.'], array_map(self::getMessageText(...), $this->readStatusRefusals($thrown, 'doUpdateCanceledCollection')), 'et le dit');
		$this->assertEquals([Delivery::CANCELED, Delivery::CANCELED], [$this->getDelivery($ePass, 1)['status'], $this->getDelivery($ePassOther, 1)['status']], 'en base');

	}

	/** Une panne à la seconde livraison : la première reste annulée, et la liste rechargée n'a plus que la seconde. */
	public function testCancelStopped(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();

		$input = $this->getPostedCancel();

		$thrown = SimultaneousDatabaseFixture::play(
			fn() => $this->replayCancel($input),
			// Le premier verrou de la seconde : la fiche de son client
			fn(string $query) => $this->isLock($query, \selling\Customer::model()) and preg_match('/\b'.$ePassOther['customer']['id'].'\b/', $query) === 1,
			fn() => throw new \RuntimeException('Panne du cas')
		);

		$this->assertEquals([\RuntimeException::class, 'Panne du cas'], [$thrown::class, $thrown->getMessage()], 'témoin : le geste s\'arrête');
		$this->assertEquals([Delivery::CANCELED, Delivery::PLANNED], [$this->getDelivery($ePass, 1)['status'], $this->getDelivery($ePassOther, 1)['status']], 'la première reste annulée, la seconde à livrer');

		$read = function(): ?array {

			$action = $this->replayPage('pass/index', '/ferme/{id}/abonnements', 'GET', \user\ConnectionLib::getOnline(), ['tab' => 'deliveries'], ['id' => (string)$this->eStructure['id']]);

			if($this->assertTrue($action instanceof \ViewAction, 'la liste s\'ouvre : '.$this->describeThrown($action)) === FALSE) {
				return NULL;
			}

			$states = $this->getData($action)->states;

			// Celle du 24, qu'aucun geste ne touche, montre que la liste est lue
			return [
				array_map(fn(array $state) => [$state['count'], $state['ids']], $states[self::DUE[0]] ?? []),
				$states[self::DUE[2]][\selling\Sale::CONFIRMED]['count'] ?? NULL,
			];

		};

		$ids = DeliveryLib::encodeIds([$this->getDelivery($ePassOther, 1)['id']]);

		$this->assertEquals([[\selling\Sale::CONFIRMED => [1, $ids]], 2], $read(), 'la date ne montre que ce qui reste à annuler');

		$thrown = $this->replayCancel(['deliveries' => [self::DUE[0] => $ids]] + $input);

		$this->assertEquals([1, 0], [$this->getData($thrown)->done, $this->getData($thrown)->skipped], 'envoyé de nouveau, le reste s\'annule');
		$this->assertEquals([[], 2], $read(), 'et la date quitte la liste');

	}

	/** Un refus à la première, sa livraison déjà écrite et sa transaction ouverte, comme en lève l'ajout d'un paiement. */
	public function testCancelRefusedInTransaction(): void {

		[$ePass, $ePassOther] = $this->subscribeSameDate();

		$input = $this->getPostedCancel();
		$isWritten = FALSE;

		$thrown = SimultaneousDatabaseFixture::play(
			fn() => $this->replayCancel($input),
			// La requête qui suit l'écriture de la livraison
			function(string $query) use(&$isWritten): bool {

				if($isWritten) {
					return TRUE;
				}

				$isWritten = (str_starts_with(trim($query), 'UPDATE') and str_contains($query, '`'.Delivery::model()->getTable().'`'));

				return FALSE;

			},
			fn() => throw new \FailAction('pass\Delivery::sale')
		);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le geste va au bout : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals([1, 1, 0], [$this->getData($thrown)->done, $this->getData($thrown)->failed, $this->getData($thrown)->skipped], 'une refusée, une annulée');
		$this->assertEquals([Delivery::PLANNED, Delivery::CANCELED], [$this->getDelivery($ePass, 1)['status'], $this->getDelivery($ePassOther, 1)['status']], 'en base, la refusée défaite, la suivante validée');

	}

	/**
	 * Deux clients livrés le 10, réglés par la cagnotte : l'avoir d'une livraison hors cagnotte tirerait un numéro de document.
	 *
	 * @return array{0: Pass, 1: Pass}
	 */
	private function subscribeSameDate(): array {

		$this->setClock(self::NOW);

		$eOffer = $this->createOffer(['paymentMode' => Offer::WALLET]);

		return [
			$this->createPass($eOffer, [self::DUE[0], self::DUE[2]]),
			$this->createPass($eOffer, [self::DUE[0], self::DUE[2]], ['customer' => $this->createCustomer($this->eStructure)]),
		];

	}

	/** Les deux livraisons du 10, comme leur pastille les envoie. */
	private function getPostedCancel(string $from = \selling\Sale::CONFIRMED): array {

		$cDelivery = DeliveryLib::getByDate($this->eStructure, self::DUE[0]);

		// Le geste écrit pour de bon : une livraison d'ailleurs s'annulerait avec celles du cas
		if($this->assertDecorPresent($cDelivery->count() === 2, 'les deux livraisons du cas, seules de la structure le '.self::DUE[0]) === FALSE) {
			throw new \Exception('Le décor du '.self::DUE[0].' n\'est pas seul');
		}

		return ['structure' => (string)$this->eStructure['id'], 'deliveries' => [self::DUE[0] => DeliveryLib::encodeIds($cDelivery->getIds())], 'from' => $from];

	}

	private function replayCancel(array $input): mixed {
		return $this->replayPage('pass/delivery', 'doUpdateCanceledCollection', 'POST', \user\ConnectionLib::getOnline(), $input);
	}

	// `$other` joué quand la première livraison prend le verrou de la table de `$m`
	private function playCancel(array $input, \ModuleModel $m, \Closure $other): mixed {
		return SimultaneousDatabaseFixture::play(fn() => $this->replayCancel($input), fn(string $query) => $this->isLock($query, $m), $other);
	}

	private function getData(\ViewAction $action): \stdClass {
		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
	}

	private function assertFirstCanceled(Pass $ePass, \Closure $other, string $from = \selling\Sale::CONFIRMED): void {

		$thrown = $this->playCancel($this->getPostedCancel($from), Pass::model(), $other);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le geste va au bout : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals(Delivery::CANCELED, $this->getDelivery($ePass, 1)['status'], 'la première est annulée');
		$this->assertEquals(['La livraison du '.PassUi::getDate(self::DUE[0]).' est annulée. Une livraison a changé entre-temps et n\'a pas été modifiée.'], array_map(self::getMessageText(...), $this->readStatusMessages($thrown, 'doUpdateCanceledCollection')), 'le message dit ce qui a changé');

	}

	/** @return array{0: Pass, 1: Pass} Rose, puis le client du 17 */
	private function subscribeTwo(): array {

		$this->setClock(self::NOW);

		$eOffer = $this->createOffer();
		$ePass = $this->createPass($eOffer, [self::DUE[0], self::DUE[2], '2026-12-31']);

		foreach([1, 2] as $position) {
			$this->createSold($ePass, $position);
		}

		return [$ePass, $this->createPass($eOffer, [self::DUE[1]], ['customer' => $this->createCustomer($this->eStructure)])];

	}

	// La vente d'une livraison née de « Créer les ventes », sans numéro
	private function createSold(Pass $ePass, int $position): void {

		$eDelivery = $this->getDelivery($ePass, $position);

		$eSale = $this->createSale([
			'customer' => $ePass['customer'],
			'profile' => \selling\Sale::PASS,
			'preparationStatus' => \selling\Sale::CONFIRMED,
			'deliveredAt' => $eDelivery['date'],
			'priceIncludingVat' => 10.0,
			'priceExcludingVat' => 10.0,
		]);

		Delivery::model()->update($eDelivery, ['sale' => $eSale]);

	}

	private function readSale(Pass $ePass, int $position): string {
		return $this->getDelivery($ePass, $position)['sale']['preparationStatus'];
	}

	/** @return array<string, string> Les trois dates et leur livraison, comme l'écran les envoie */
	private function getPosted(): array {

		$deliveries = [];

		foreach(self::DUE as $date) {

			$cDelivery = DeliveryLib::getByDate($this->eStructure, $date);

			// Le geste écrit pour de bon : une livraison d'ailleurs changerait d'état avec celles du cas
			if($this->assertDecorPresent($cDelivery->count() === 1, 'la livraison du cas, seule de la structure le '.$date) === FALSE) {
				throw new \Exception('Le décor du '.$date.' n\'est pas seul');
			}

			$deliveries[$date] = DeliveryLib::encodeIds($cDelivery->getIds());

		}

		return $deliveries;

	}

	// `$other` joué quand la première livraison prend son verrou
	private function playStatus(string $route, array $input, \Closure $other): mixed {

		return SimultaneousDatabaseFixture::play(
			fn() => $this->replayPage('pass/delivery', $route, 'POST', \user\ConnectionLib::getOnline(), ['structure' => (string)$this->eStructure['id']] + $input),
			fn(string $query) => $this->isLock($query, Pass::model()),
			$other
		);

	}

	private function assertOthersPrepared(Pass $ePass, \Closure $other): void {

		$thrown = $this->playStatus('doUpdatePreparedCollection', ['deliveries' => $this->getPosted()], $other);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le geste va au bout : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals([\selling\Sale::PREPARED, \selling\Sale::PREPARED], [$this->readSale($ePass, 1), $this->readSale($ePass, 2)], 'la première et la dernière date sont préparées');
		$this->assertEquals(['Une livraison a changé entre-temps et n\'a pas été modifiée.'], array_map(self::getMessageText(...), $this->readStatusMessages($thrown, 'doUpdatePreparedCollection')), 'le message dit ce qui a changé');

	}

}
?>
