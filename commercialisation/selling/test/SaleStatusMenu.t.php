<?php
namespace selling;

/**
 * Le menu d'état d'une vente (`SaleUi::getPreparationStatusForUpdate()`), sur sa fiche et dans les listes : l'état lu, et
 * chaque état où elle peut aller, avec la route, les valeurs envoyées et la confirmation de son entrée.
 *
 * - une vente ordinaire dans ses cinq états, et sa suppression ;
 * - un marché dont la date est venue ou non, et la confirmation qui l'ouvre ;
 * - la vente d'une livraison d'abonnement, dont Livré passe par la livraison : dans une liste, qui ne lit pas la livraison,
 *   puis sur sa fiche, avant sa date, le jour même, sans date, dans un exercice clos et une fois faite ;
 * - une souscription n'a aucun geste, ni une vente clôturée, ancienne, ou lue par qui n'écrit pas les ventes ;
 * - sans informations légales, Livré mène au formulaire qui les demande.
 *
 * L'état se pose en mémoire sur une vente relue : le menu ne fait que lire. « En vente », qui mène à la caisse, est dans
 * `MarketDeviceSettings`, la souscription que ses avoirs corrigent dans `SubscriptionCreditNoteName`.
 *
 * Lancement : dev/test package=selling file=SaleStatusMenu
 */
class SaleStatusMenuTest extends \pass\PassFixtureTest {

	const TODAY = '2026-12-10';
	const EVE = '2026-12-09';
	const SUBSCRIBED = '2026-12-05';
	const CLOSED = '2025-12-20';

	public function testOrdinarySale(): void {

		$eSale = $this->createSaleOfDay();

		$update = fn(string $status): array => ['/selling/sale:doUpdate'.$status.'Collection', ['ids' => (string)$eSale['id']], NULL];

		$draft = ['Brouillon', ...$update('Draft')];
		$confirmed = ['Confirmé', ...$update('Confirmed')];
		$prepared = ['Préparé', ...$update('Prepared')];
		$delivered = ['Livré', ...$update('Delivered')];
		$canceled = ['Annulé', ...$update('Canceled')];
		$delete = ['Supprimer la vente', '/selling/sale:doDelete', ['id' => (string)$eSale['id']], 'Confirmer la suppression de la vente ?'];

		foreach([
			Sale::DRAFT => ['Brouillon', [$delivered, $confirmed, $prepared, $delete]],
			Sale::CONFIRMED => ['Confirmé', [$delivered, $prepared, $draft, $canceled, $delete]],
			Sale::PREPARED => ['Préparé', [$delivered, $confirmed, $canceled, $delete]],
			Sale::DELIVERED => ['Livré', [$confirmed, $draft, $canceled]],
			Sale::CANCELED => ['Annulé', [$confirmed, $draft, $delete]],
		] as $status => [$label, $entries]) {
			$this->assertMenu([$label, 'menu', $entries], $this->with($eSale, ['preparationStatus' => $status]), $label);
		}

		$this->assertMenu(
			['Annulé', 'menu', [$confirmed, $draft]],
			$this->with($eSale, ['preparationStatus' => Sale::CANCELED, 'secured' => TRUE]),
			'une vente signée ne se supprime plus'
		);

	}

	public function testMarket(): void {

		$eSale = $this->with($this->createSaleOfDay(), ['profile' => Sale::MARKET]);

		$update = fn(string $status): array => ['/selling/sale:doUpdate'.$status.'Collection', ['ids' => (string)$eSale['id']]];

		$confirmed = ['Confirmé', ...$update('Confirmed'), NULL];
		$canceled = ['Annulé', ...$update('Canceled'), NULL];
		$selling = ['Caisse', ...$update('Selling'), 'Ouvrir le marché ? Les quantités saisies pour préparer la vente seront remises à zéro, et vous pourrez enregistrer les commandes des clients.'];

		$this->assertMenu(['Confirmé', 'menu', [$selling, $canceled]], $eSale, 'le jour du marché, il s\'ouvre après confirmation');
		$this->assertMenu(['Confirmé', 'menu', [$canceled]], $this->with($eSale, ['deliveredAt' => '2026-12-11']), 'la veille, il ne s\'ouvre pas');
		$this->assertMenu(['Brouillon', 'menu', [$confirmed]], $this->with($eSale, ['preparationStatus' => Sale::DRAFT]), 'en brouillon');
		$this->assertMenu(['Annulé', 'menu', [$confirmed]], $this->with($eSale, ['preparationStatus' => Sale::CANCELED]), 'annulé');

	}

	/** La vente d'une livraison, comme une liste la lit, puis comme sa fiche, qui lui attache sa livraison. */
	public function testPassDelivery(): void {

		[$ePass, $eSale] = $this->createPassSale();

		$done = ['Livré', '/pass/delivery:doDoneSale', ['sale' => (string)$eSale['id']], NULL];
		$undo = ['Confirmé', '/pass/delivery:undoSale?sale='.$eSale['id'], [], NULL];
		$confirmed = ['Confirmé', '/selling/sale:doUpdateConfirmedCollection', ['ids' => (string)$eSale['id']], NULL];
		$prepared = ['Préparé', '/selling/sale:doUpdatePreparedCollection', ['ids' => (string)$eSale['id']], NULL];

		$eSalePrepared = $this->with($eSale, ['preparationStatus' => Sale::PREPARED]);

		$this->assertMenu(['Confirmé', 'menu', [$done, $prepared]], $eSale, 'dans une liste, confirmée');
		$this->assertMenu(['Préparé', 'menu', [$done, $confirmed]], $eSalePrepared, 'dans une liste, préparée');
		$this->assertMenu(['Livré', 'menu', [$undo]], $this->with($eSale, ['preparationStatus' => Sale::DELIVERED]), 'dans une liste, livrée');
		$this->assertMenu(['Annulé', 'lecture', []], $this->with($eSale, ['preparationStatus' => Sale::CANCELED]), 'annulée, elle ne se rétablit pas');

		$delivery = ['ePassDelivery' => \pass\DeliveryLib::getForSale($eSale)];

		$this->setClock(self::EVE);

		$this->assertMenu(['Confirmé', 'menu', [$prepared]], $this->with($eSale, $delivery), 'sur sa fiche, la veille : pas encore Livré');

		$this->setClock(self::TODAY);

		$this->assertMenu(['Confirmé', 'menu', [$done, $prepared]], $this->with($eSale, $delivery), 'sur sa fiche, le jour même');
		$this->assertMenu(['Préparé', 'menu', [$done, $confirmed]], $this->with($eSalePrepared, $delivery), 'sur sa fiche, préparée');

		$withDate = fn(?string $date): array => ['ePassDelivery' => (clone $delivery['ePassDelivery'])->merge(['date' => $date])];

		$this->assertMenu(['Confirmé', 'menu', [$done, $prepared]], $this->with($eSale, $withDate(NULL)), 'une livraison sans date se livre le jour du geste');

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::CLOSED, \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->isClosed(), 'un exercice clos le '.self::CLOSED) === FALSE) {
			return;
		}

		$this->assertMenu(['Confirmé', 'menu', [$prepared]], $this->with($eSale, $withDate(self::CLOSED)), 'dans un exercice clos, elle ne se livre pas');

		$eDelivery = $this->getDeliveries($ePass)->find(fn(\pass\Delivery $e) => $e['date'] === self::TODAY)->first();

		if($this->assertDecorPresent(\pass\DeliveryLib::done($eDelivery), 'la livraison faite') === FALSE) {
			return;
		}

		$eSaleDone = SaleLib::getById($eSale['id']);

		$this->assertMenu(['Livré', 'menu', [$undo]], $this->with($eSaleDone, ['ePassDelivery' => \pass\DeliveryLib::getForSale($eSaleDone)]), 'sur sa fiche, livrée');

		$eDeliveryRefused = \pass\DeliveryLib::getForSale($eSaleDone);
		$eDeliveryRefused['status'] = \pass\Delivery::CANCELED;

		$this->assertMenu(['Livré', 'lecture', []], $this->with($eSaleDone, ['ePassDelivery' => $eDeliveryRefused]), 'une livraison qui refuse le geste n\'a pas d\'entrée');

	}

	public function testNoGesture(): void {

		$eSale = $this->createSaleOfDay();

		$this->assertMenu(['Clôturé', 'verrou', []], $this->with($eSale, ['closed' => TRUE]), 'clôturée');
		$this->assertMenu(['Confirmé', 'verrou', []], $this->with($eSale, ['deliveredAt' => '2024-12-10', 'statusAt' => '2024-12-10 08:00:00']), 'livrée il y a deux ans');

		[$ePass] = $this->createPassSale();

		$this->assertMenu(['Souscrit', 'lecture', []], SaleLib::getById($ePass['sale']['id']), 'une souscription');

		$this->runAsReader(fn() => $this->assertMenu(['Confirmé', 'lecture', []], $eSale, 'pour qui n\'écrit pas les ventes'));

		$this->assertEquals('menu', $this->readMenu($eSale)[1], 'témoin : la même vente, pour qui les écrit');

	}

	public function testWithoutLegalInfo(): void {

		$legal = ['Livré', '/structure/structure:updateLegal?id='.$this->eStructure['id'], [], NULL];

		foreach(['legalName', 'legalCity'] as $property) {

			$eSale = $this->createSaleOfDay();
			$eSale['structure'] = clone $eSale['structure'];
			$eSale['structure'][$property] = NULL;

			$this->assertEquals($legal, $this->readMenu($eSale)[2][0] ?? NULL, 'sans '.$property.', Livré mène au formulaire');
			$this->assertEquals('/selling/sale:doUpdatePreparedCollection', $this->readMenu($eSale)[2][1][1] ?? NULL, 'sans '.$property.', Préparé reste ouvert');

		}

	}

	// Une vente confirmée du jour, d'une structure qui a ses informations légales
	private function createSaleOfDay(): Sale {

		$this->setClock(self::TODAY);

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);

		return $this->setLegal($eSale);

	}

	/** @return array{0: \pass\Pass, 1: Sale} L'abonnement et la vente de sa première livraison, au 10 décembre */
	private function createPassSale(): array {

		$this->setClock(self::SUBSCRIBED);

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 4, 'weekday' => 4]), ['startAt' => self::TODAY] + $this->getPaid(self::SUBSCRIBED));

		$this->assertDecorPresent(\pass\DeliveryLib::createSales($this->eStructure, self::TODAY) === 1, 'la vente du '.self::TODAY);

		$this->setClock(self::TODAY);

		$eDelivery = $this->getDeliveries($ePass)->find(fn(\pass\Delivery $e) => $e['date'] === self::TODAY)->first();

		return [$ePass, $this->setLegal(SaleLib::getById($eDelivery['sale']['id']))];

	}

	private function setLegal(Sale $eSale): Sale {

		$eSale['structure'] = clone $eSale['structure'];
		$eSale['structure']->merge(['legalName' => 'Producteur du décor', 'legalCity' => 'Riom', 'siret' => '00000005900014']);

		return $eSale;

	}

	private function with(Sale $eSale, array $values): Sale {
		return (clone $eSale)->merge($values);
	}

	private function assertMenu(array $expected, Sale $eSale, string $message): void {
		$this->assertEquals($expected, $this->readMenu($eSale), $message);
	}

	/**
	 * L'état affiché, sa forme (`menu`, `verrou` quand plus rien ne le change, `lecture` sinon), et ses entrées dans l'ordre :
	 * libellé, route ou lien, valeurs envoyées, confirmation.
	 *
	 * @return array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: array<string, string>, 3: ?string}>}
	 */
	private function readMenu(Sale $eSale): array {

		$document = self::parseRendered(new SaleUi()->getPreparationStatusForUpdate($eSale));
		$button = $document->querySelector('.badge');

		if($document->querySelector('.dropdown-list') !== NULL) {
			$form = 'menu';
		} else {
			$form = ($button->querySelector('svg') !== NULL) ? 'verrou' : 'lecture';
		}

		$entries = [];

		foreach($document->querySelectorAll('.dropdown-list a') as $entry) {

			$posted = [];

			foreach($entry->attributes as $attribute) {
				if(str_starts_with($attribute->name, 'post-')) {
					$posted[substr($attribute->name, 5)] = $attribute->value;
				}
			}

			$entries[] = [self::readTrimmed($entry), $entry->getAttribute('data-ajax') ?? $entry->getAttribute('href'), $posted, $entry->getAttribute('data-confirm')];

		}

		return [self::readTrimmed($button), $form, $entries];

	}

	// Les espaces insécables autour d'une icône ne sont pas du texte
	private static function readTrimmed(\Dom\Element $element): string {
		return trim(self::readRendered($element->innerHTML));
	}

}
?>
