<?php
namespace selling;

/**
 * Un geste sur un lot de ventes cochées (« Marquer livrées », « Marquer préparées »…) juge chaque vente sur
 * `Sale::acceptStatus*()` avant la transaction, puis `SaleLib::updatePreparationStatusCollection()` verrouille le lot.
 * Une vente annulée sur un autre appareil entre les deux passait quand même dans le nouvel état.
 *
 * Décidé le 2026-12-20 : la vente qui a changé garde son état, les autres passent, et l'appelant apprend combien ont
 * été écartées (`$cSaleSkipped`). Si aucune ne passe, le lot est refusé.
 *
 * Le changement se joue en base entre la lecture du lot et l'appel, sur des ventes que l'appelant a lues avant lui.
 *
 * Quand l'écran est resté ouvert et que la vente avait déjà changé avant le geste, c'est la page qui répond : une vente
 * déjà dans l'état demandé recharge la page sans message, une vente passée dans un autre état se refuse par un message.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=SaleStatusCollectionChanged
 */
class SaleStatusCollectionChangedTest extends MarketDeviceFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	/** Trois ventes confirmées, lues comme la liste les lit avant le geste. */
	private function createSales(): \Collection {

		$ids = [];

		for($i = 0; $i < 3; $i++) {
			$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
			$this->createItem($eSale, $this->getProduct());
			$ids[] = $eSale['id'];
		}

		return SaleLib::getByIds($ids, index: 'id');

	}

	/** Change l'état de la vente en base, comme un autre appareil, sans toucher l'élément que tient l'appelant. */
	private function changeElsewhere(Sale $eSale, string $status): void {

		Sale::model()
			->whereId($eSale['id'])
			->update(['preparationStatus' => $status]);

	}

	private function cancelElsewhere(Sale $eSale): void {
		$this->changeElsewhere($eSale, Sale::CANCELED);
	}

	private function getStatus(Sale $eSale): string {
		return Sale::model()->whereId($eSale['id'])->getValue('preparationStatus');
	}

	/** Le geste de la page sur les ventes cochées : le nom du refus, ou la classe de l'action quand elle n'en lève pas. */
	private function play(string $page, array $ids, \user\User $eUser): string {

		$action = $this->executePage('/selling/sale:'.$page, ['ids' => $ids], $eUser);

		if($action instanceof \FailAction === FALSE) {
			return get_class($action);
		}

		return new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

	}

	/**
	 * Sur trois ventes cochées, l'une annulée entre-temps : les deux autres passent préparées, celle-ci reste annulée,
	 * et l'état se relit sous le verrou du lot, avant la première écriture.
	 */
	public function testChangedSaleIsSkipped(): void {

		$c = $this->createSales();
		$this->assertEquals(3, $c->count());

		$ids = array_keys($c->getArrayCopy());
		$eSaleChanged = $c[$ids[1]];

		$this->assertTrue($eSaleChanged->acceptStatusPrepared(), 'la vente accepte le geste à la lecture du lot');

		$this->cancelElsewhere($eSaleChanged);

		$cSaleSkipped = new \Collection();
		$fw = new \FailWatch();

		$queries = \Database::capture(function() use($c, $cSaleSkipped, &$updated) {
			$updated = SaleLib::updatePreparationStatusCollection($c, Sale::PREPARED, $cSaleSkipped);
		});

		$this->assertTrue($updated, 'le lot passe');
		$this->assertTrue($fw->ok(), 'aucun refus : '.$fw);

		$this->assertEquals(Sale::PREPARED, $this->getStatus($c[$ids[0]]), 'la première vente passe préparée');
		$this->assertEquals(Sale::PREPARED, $this->getStatus($c[$ids[2]]), 'la troisième vente passe préparée');
		$this->assertEquals(Sale::CANCELED, $this->getStatus($eSaleChanged), 'la vente annulée entre-temps reste annulée');

		$this->assertEquals([$eSaleChanged['id']], array_keys($cSaleSkipped->getArrayCopy()), 'seule la vente annulée est écartée');

		$lock = $this->findQuery($queries, fn(string $query) => (
			$this->isLock($query, new SaleModel()) and
			str_contains($query, '`preparationStatus`')
		));

		$update = $this->findQuery($queries, fn(string $query) => (
			str_starts_with(ltrim($query), 'UPDATE') and
			str_contains($query, 'sellingSale') and
			str_contains($query, 'preparationStatus')
		));

		$this->assertDiffer(NULL, $lock, 'l\'état du lot se relit sous verrou');
		$this->assertTrue($lock !== NULL and $update !== NULL and $lock < $update, 'le verrou qui relit l\'état précède la première écriture');

	}

	/** Les trois ventes annulées entre-temps : le lot est refusé, aucune n'est écrite, et le refus les compte. */
	public function testAllChangedRefused(): void {

		$c = $this->createSales();

		$ids = array_keys($c->getArrayCopy());

		foreach($c as $eSale) {
			$this->cancelElsewhere($eSale);
		}

		$cSaleSkipped = new \Collection();
		$fw = new \FailWatch();

		$updated = SaleLib::updatePreparationStatusCollection($c, Sale::PREPARED, $cSaleSkipped);

		$this->assertFalse($updated, 'le lot est refusé');
		$this->assertTrue($fw->has('Sale::statusChangedCollection'), 'le refus dit que les ventes ont changé : '.$fw);
		$this->assertEquals(3, $cSaleSkipped->count(), 'les trois ventes sont écartées');

		foreach($ids as $id) {
			$this->assertEquals(Sale::CANCELED, $this->getStatus(new Sale(['id' => $id])), 'la vente n°'.$id.' reste annulée');
		}

	}

	/**
	 * Le même geste joué par un autre appareil entre la lecture du lot et le verrou : la vente est dans l'état demandé,
	 * elle n'est ni refusée ni comptée comme écartée, et une vente annulée à côté d'elle le reste.
	 */
	public function testAlreadyInStatusIsNotSkipped(): void {

		$c = $this->createSales();

		foreach($c as $eSale) {
			$this->changeElsewhere($eSale, Sale::DELIVERED);
		}

		$cSaleSkipped = new \Collection();
		$fw = new \FailWatch();

		$this->assertTrue(SaleLib::updatePreparationStatusCollection($c, Sale::DELIVERED, $cSaleSkipped), 'le lot déjà livré passe');
		$this->assertTrue($fw->ok(), 'aucun refus : '.$fw);
		$this->assertEquals(0, $cSaleSkipped->count(), 'aucune vente n\'est écartée');

		$c = $this->createSales();
		$ids = array_keys($c->getArrayCopy());

		$this->changeElsewhere($c[$ids[0]], Sale::PREPARED);
		$this->cancelElsewhere($c[$ids[1]]);

		$cSaleSkipped = new \Collection();

		$this->assertTrue(SaleLib::updatePreparationStatusCollection($c, Sale::PREPARED, $cSaleSkipped), 'le lot mêlé passe');
		$this->assertEquals([$ids[1]], array_keys($cSaleSkipped->getArrayCopy()), 'seule la vente annulée est écartée');
		$this->assertEquals([Sale::PREPARED, Sale::CANCELED, Sale::PREPARED], array_map(fn(int $id) => $this->getStatus(new Sale(['id' => $id])), $ids), 'l\'état de chaque vente');

	}

	/**
	 * Un état cliqué deux fois : la première change la vente, la seconde la trouve dans cet état, recharge la page sans
	 * message et n'écrit rien, la date du changement comprise.
	 */
	public function testSecondClickReloads(): void {

		$gestures = [
			['doUpdatePreparedCollection', Sale::PREPARED],
			['doUpdateDeliveredCollection', Sale::DELIVERED],
			['doUpdateConfirmedCollection', Sale::CONFIRMED],
			['doUpdateCanceledCollection', Sale::CANCELED],
			['doUpdateDraftCollection', Sale::DRAFT],
		];

		$this->setClock('2026-12-22 10:00:00');

		$eSale = $this->createSales()->first();

		foreach($gestures as $position => [$page, $status]) {

			$changedAt = sprintf('2026-12-22 1%d:00:00', $position + 1);

			$this->setClock($changedAt);

			$this->assertEquals(\ReloadAction::class, $this->play($page, [$eSale['id']], $this->getAdmin()), $page.' passe la première fois');
			$this->assertEquals($status, $this->getStatus($eSale), $page.' change l\'état');

			$this->setClock(sprintf('2026-12-22 1%d:30:00', $position + 1));

			$this->assertEquals(\ReloadAction::class, $this->play($page, [$eSale['id']], $this->getAdmin()), $page.' recharge la seconde fois');
			$this->assertEquals($status, $this->getStatus($eSale), $page.' ne change plus rien');
			$this->assertEquals($changedAt, Sale::model()->whereId($eSale['id'])->getValue('statusAt'), $page.' garde la date du changement');

		}

	}

	/** Une vente déjà livrée dans une sélection ne bloque pas les autres, une vente annulée la refuse encore. */
	public function testSelectionWithASaleAlreadyInStatus(): void {

		$c = $this->createSales();
		$ids = array_keys($c->getArrayCopy());

		$this->changeElsewhere($c[$ids[0]], Sale::DELIVERED);
		$this->cancelElsewhere($c[$ids[1]]);

		$this->assertEquals('selling\Sale::statusDeliveredCollection', $this->play('doUpdateDeliveredCollection', $ids, $this->getAdmin()), 'la vente annulée refuse la sélection');
		$this->assertEquals([Sale::DELIVERED, Sale::CANCELED, Sale::CONFIRMED], array_map(fn(int $id) => $this->getStatus($c[$id]), $ids), 'aucune vente n\'est écrite');

		$this->assertEquals(\ReloadAction::class, $this->play('doUpdateDeliveredCollection', [$ids[0], $ids[2]], $this->getAdmin()), 'sans elle, la sélection passe');
		$this->assertEquals(Sale::DELIVERED, $this->getStatus($c[$ids[2]]), 'la vente restante est livrée');

	}

	/** Une vente passée ailleurs dans un état que le geste n'accepte pas se refuse par son message et ne change pas. */
	public function testAnotherStatusIsStillAnswered(): void {

		$eSale = $this->createSales()->first();

		$this->cancelElsewhere($eSale);

		foreach([
			'doUpdatePreparedCollection' => 'selling\Sale::statusPreparedCollection',
			'doUpdateDeliveredCollection' => 'selling\Sale::statusDeliveredCollection',
		] as $page => $fail) {
			$this->assertEquals($fail, $this->play($page, [$eSale['id']], $this->getAdmin()), $page.' répond');
		}

		$this->assertEquals(Sale::CANCELED, $this->getStatus($eSale), 'la vente reste annulée');

		$this->changeElsewhere($eSale, Sale::PREPARED);

		$this->assertEquals('selling\Sale::statusDraftCollection', $this->play('doUpdateDraftCollection', [$eSale['id']], $this->getAdmin()), 'une vente préparée ne revient pas en brouillon');
		$this->assertEquals(Sale::PREPARED, $this->getStatus($eSale), 'la vente reste préparée');

		$this->changeElsewhere($eSale, Sale::DRAFT);

		$this->assertEquals('selling\Sale::statusCanceledCollection', $this->play('doUpdateCanceledCollection', [$eSale['id']], $this->getAdmin()), 'un brouillon ne s\'annule pas');
		$this->assertEquals(Sale::DRAFT, $this->getStatus($eSale), 'la vente reste en brouillon');

	}

	/** Trois ventes cochées dont une annulée avant le geste : le refus est nommé et les deux autres ne bougent pas. */
	public function testSelectionWithAChangedSaleIsAnswered(): void {

		$c = $this->createSales();
		$ids = array_keys($c->getArrayCopy());

		$this->cancelElsewhere($c[$ids[2]]);

		foreach([
			'doUpdatePreparedCollection' => 'selling\Sale::statusPreparedCollection',
			'doUpdateDeliveredCollection' => 'selling\Sale::statusDeliveredCollection',
		] as $page => $fail) {

			$this->assertEquals($fail, $this->play($page, $ids, $this->getAdmin()), $page.' répond');

			$this->assertEquals(
				[Sale::CONFIRMED, Sale::CONFIRMED, Sale::CANCELED],
				array_map(fn(int $id) => $this->getStatus($c[$id]), $ids),
				$page.' n\'écrit aucune vente'
			);

		}

	}

	/** Le marché annulé sur un autre appareil ne s'ouvre pas et le dit ; confirmé, il s'ouvre. */
	public function testCanceledMarketIsAnswered(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::CONFIRMED]);

		$this->cancelElsewhere($eSaleMarket);

		$this->assertEquals('selling\Sale::statusSellingCollection', $this->play('doUpdateSellingCollection', [$eSaleMarket['id']], $this->getAdmin()), 'le marché annulé répond');
		$this->assertEquals(Sale::CANCELED, $this->getStatus($eSaleMarket), 'le marché reste annulé');

		$eSaleMarketConfirmed = $this->createMarket(['preparationStatus' => Sale::CONFIRMED]);

		$this->assertEquals(\RedirectAction::class, $this->play('doUpdateSellingCollection', [$eSaleMarketConfirmed['id']], $this->getAdmin()), 'le marché confirmé s\'ouvre');
		$this->assertEquals(Sale::SELLING, $this->getStatus($eSaleMarketConfirmed), 'le marché est ouvert');

		$this->assertEquals(\ReloadAction::class, $this->play('doUpdateSellingCollection', [$eSaleMarketConfirmed['id']], $this->getAdmin()), 'le marché déjà ouvert recharge la page');
		$this->assertEquals(Sale::SELLING, $this->getStatus($eSaleMarketConfirmed), 'le marché reste ouvert');

	}

	/** Le message ne prend pas la place du droit : un compte d'une autre structure n'apprend rien de l'état de la vente. */
	public function testAnotherStructureIsNotAnswered(): void {

		$eUserOther = \user\UserLib::getByEmail('decor.f2.admin@example.org');
		$this->assertTrue($eUserOther->notEmpty(), 'décor : le compte de l\'autre structure existe');

		$eSale = $this->createSales()->first();

		$this->cancelElsewhere($eSale);

		foreach(['doUpdatePreparedCollection', 'doUpdateDeliveredCollection', 'doUpdateConfirmedCollection', 'doUpdateSellingCollection'] as $page) {
			$this->assertEquals(\NotAllowedAction::class, $this->play($page, [$eSale['id']], $eUserOther), $page.' se refuse par le droit');
		}

		$this->assertEquals(\NotAllowedAction::class, $this->play('doUpdateCanceledCollection', [$eSale['id']], $eUserOther), 'une vente déjà dans l\'état demandé se refuse par le droit');

		$this->assertEquals(Sale::CANCELED, $this->getStatus($eSale), 'la vente ne change pas');

	}

}
?>
