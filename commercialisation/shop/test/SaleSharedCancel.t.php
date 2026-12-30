<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * La part vidée d'une commande sur une boutique collective (lot 11 du chantier commercialisation, recette du
 * 19/09) : le client qui retire au panier tous ses produits de chez un producteur annule sa commande chez lui
 * à la validation, les autres parts restent commandées. Il n'y a pas d'autre geste pour annuler chez un seul
 * producteur, il a été retiré comme confus.
 *
 * Décor : la boutique collective de `ShopSharedFixtureTest`, une date ouverte à la commande, une vente
 * partagée et une vente fille chez chacun des producteurs A et B. Aucun geste du produit ne pose une vente
 * fille sans passer par le panier : le profil, le parent et le compte client se posent par le modèle.
 *
 * Lancement : dev/test package=shop file=SaleSharedCancel
 */
class SaleSharedCancelTest extends ShopSharedFixtureTest {

	use \structure\StructureConnectionFixture;
	use \mail\RefusedMailFixture;

	private \user\User $eUserCustomer;

	public function init(): void {

		parent::init();

		\mail\MailSetting::$devSendOnly = [];

		$this->eUserCustomer = \user\UserLib::getById($this->getAdmin()['id'], \user\User::getSelection());

	}

	public function testEmptiedSharedIsCanceled(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, $eDate, $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);

		$eOffer = $this->createProducerOffer($this->eStructureA, $eDate);

		$eSaleReference->merge([
			'shop' => $eShop,
			'shopDate' => $eDate,
			'shopPoint' => new Point(),
			'basket' => [
				$eOffer['product']['id'] => ['offer' => $eOffer, 'number' => 2.0]
			]
		]);

		SaleLib::updateForShop($eSaleReference, $cSale, $this->eUserCustomer, []);

		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($cSale[$this->eStructureB['id']]), 'la part vidée est annulée');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getStatus($cSale[$this->eStructureA['id']]), 'l\'autre part reste commandée');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getStatus($eSaleReference), 'la commande reste ouverte');

		$this->assertEquals([$this->eStructureA['id']], $this->getKeys($this->getSales($eSaleReference)));

	}

	/**
	 * Le client vide sa part chez A pour commander chez B, où il n'avait plus de vente : la part de A s'annule
	 * après la création de celle de B, sans quoi la commande, un instant sans vente, s'annulerait avec elle.
	 */
	public function testMovedShareKeepsShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, $eDate, $eSaleReference] = $this->createOrder();

		\selling\SaleLib::delete($this->getSales($eSaleReference)[$this->eStructureB['id']]);

		$cSale = $this->getSales($eSaleReference);

		$eOffer = $this->createProducerOffer($this->eStructureB, $eDate);

		$eSaleReference->merge([
			'shop' => $eShop,
			'shopDate' => $eDate,
			'shopPoint' => new Point(),
			'basket' => [
				$eOffer['product']['id'] => ['offer' => $eOffer, 'number' => 2.0]
			]
		]);

		SaleLib::updateForShop($eSaleReference, $cSale, $this->eUserCustomer, []);

		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($cSale[$this->eStructureA['id']]), 'la part vidée est annulée');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getStatus($eSaleReference), 'la commande reste ouverte');
		$this->assertEquals([$this->eStructureB['id']], $this->getKeys($this->getSales($eSaleReference)));

		// Rétablie en fin de modification, une commande annulée en chemin aurait déjà annoncé son annulation
		$canceled = \selling\History::model()
			->whereSale($eSaleReference)
			->whereEvent(\selling\Event::model()->select('id')->whereFqn('sale-'.\selling\Sale::CANCELED)->get())
			->count();

		$this->assertEquals(0, $canceled, 'la commande n\'a pas été annulée en chemin');

	}

	/**
	 * Un producteur supprime sa vente depuis ses ventes, hors du panier du client (La Sauce Locale, 13/10) :
	 * la commande suit ce qui lui reste, et s'annule avec sa dernière vente au lieu de rester confirmée et vide.
	 */
	public function testDeletedShareSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);

		\selling\SaleLib::delete($cSale[$this->eStructureB['id']]);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(1, $eSaleShared['sharedSales'], 'la commande ne compte plus que la vente restante');
		$this->assertEquals(\selling\Sale::CONFIRMED, $eSaleShared['preparationStatus'], 'la commande reste ouverte tant qu\'une vente la porte');

		\selling\SaleLib::delete($cSale[$this->eStructureA['id']]);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(0, $eSaleShared['sharedSales'], 'la commande ne compte plus aucune vente');
		$this->assertEquals(\selling\Sale::CANCELED, $eSaleShared['preparationStatus'], 'la commande sans vente est annulée');

	}

	/**
	 * Un producteur annule sa vente au lieu de la supprimer : la commande suit de même, et ne reste pas
	 * confirmée sans vente.
	 */
	public function testCanceledShareSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$cSale[$this->eStructureB['id']]]), \selling\Sale::CANCELED);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(1, $eSaleShared['sharedSales'], 'la commande ne compte plus que la vente restante');
		$this->assertEquals(\selling\Sale::CONFIRMED, $eSaleShared['preparationStatus'], 'la commande reste ouverte tant qu\'une vente la porte');

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$cSale[$this->eStructureA['id']]]), \selling\Sale::CANCELED);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(0, $eSaleShared['sharedSales'], 'la commande ne compte plus aucune vente');
		$this->assertEquals(\selling\Sale::CANCELED, $eSaleShared['preparationStatus'], 'la commande sans vente est annulée');

	}

	/**
	 * Un producteur remet à confirmer la vente qu'il avait annulée : la commande la reprend dans ses montants, et se
	 * rouvre quand son annulation l'avait annulée.
	 */
	public function testConfirmedAgainShareSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);

		// Le décor pose les montants des ventes sans ceux de la commande : on la compare à la somme de ses ventes
		$priceShared = $this->getSale($cSale[$this->eStructureA['id']])['priceIncludingVat'] + $this->getSale($cSale[$this->eStructureB['id']])['priceIncludingVat'];

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$cSale[$this->eStructureB['id']]]), \selling\Sale::CANCELED);
		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getSale($cSale[$this->eStructureB['id']])]), \selling\Sale::CONFIRMED);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(2, $eSaleShared['sharedSales'], 'la commande compte de nouveau les deux ventes');
		$this->assertEquals($priceShared, $eSaleShared['priceIncludingVat'], 'la commande reprend le montant de la vente');

		foreach([$this->eStructureA, $this->eStructureB] as $eStructure) {
			\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getSale($cSale[$eStructure['id']])]), \selling\Sale::CANCELED);
		}

		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($eSaleReference), 'contrôle : la commande sans vente est annulée');

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getSale($cSale[$this->eStructureA['id']])]), \selling\Sale::CONFIRMED);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(\selling\Sale::CONFIRMED, $eSaleShared['preparationStatus'], 'la commande se rouvre avec la vente qui revient');
		$this->assertEquals(1, $eSaleShared['sharedSales'], 'la commande compte la vente qui revient');

	}

	/**
	 * Un producteur remet sa part en brouillon, puis la confirme de nouveau. Entre les deux, la commande a pu être
	 * recomptée sans elle, ou annulée avec la dernière des autres parts : la confirmation la lui rend.
	 */
	public function testShareConfirmedFromDraftSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);
		$eSaleA = $cSale[$this->eStructureA['id']];
		$eSaleB = $cSale[$this->eStructureB['id']];

		$setStatus = fn(\selling\Sale $eSale, string $status) => \selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getSale($eSale)]), $status);

		$setStatus($eSaleB, \selling\Sale::DRAFT);

		$this->createItem($eSaleA, 8.0);
		$this->assertOrder($eSaleReference, 1, 8.0, 'prémisse, la part de A recomptée laisse le brouillon dehors');

		$setStatus($eSaleB, \selling\Sale::CONFIRMED);
		$this->assertOrder($eSaleReference, 2, 20.0, 'la part confirmée de nouveau revient dans la commande');

		$setStatus($eSaleB, \selling\Sale::DRAFT);
		$setStatus($eSaleA, \selling\Sale::CANCELED);
		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($eSaleReference), 'prémisse, la commande sans autre part est annulée');

		$setStatus($eSaleB, \selling\Sale::CONFIRMED);
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getStatus($eSaleReference), 'elle se rouvre avec la part confirmée de nouveau');
		$this->assertOrder($eSaleReference, 1, 12.0, 'et en porte le montant');

	}

	/**
	 * Le panier du client a expiré avec ses parts, et un producteur confirme quand même la sienne : la commande se
	 * rouvre avec elle seule.
	 */
	public function testShareConfirmedFromExpiredReopensShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);

		// Sans `build()` : l'état que pose l'expiration d'un panier (`SharedPaymentLib::expire()`), que rien d'autre ne saisit
		foreach([...$cSale, $eSaleReference] as $eSale) {
			\selling\Sale::model()->update($eSale, ['preparationStatus' => \selling\Sale::EXPIRED]);
		}

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getSale($cSale[$this->eStructureB['id']])]), \selling\Sale::CONFIRMED);

		$this->assertEquals(\selling\Sale::EXPIRED, $this->getStatus($cSale[$this->eStructureA['id']]), 'prémisse, la part de A reste expirée');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getStatus($eSaleReference), 'la commande se rouvre avec la part confirmée');
		$this->assertOrder($eSaleReference, 1, 12.0, 'et en porte le montant');

	}

	/**
	 * La page de la date rattache à la commande du client une vente qu'un producteur y a posée, et crée la commande
	 * quand il n'y en a pas : son nombre et son total comptent ce qu'elle vient de réunir.
	 */
	public function testAttachedSalesEnterTheTotal(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, $eDate, $eSaleReference] = $this->createOrder();

		$eShop['ccPoint'] = PointLib::getByStructure($eShop['structure']);

		$cSale = $this->getSales($eSaleReference);
		$eSaleA = $cSale[$this->eStructureA['id']];
		$eSaleB = $cSale[$this->eStructureB['id']];

		$this->createItem($eSaleA, 8.0);

		$cCustomerExisting = new \Collection([
			$this->eStructureA['id'] => $eSaleA['customer'],
			$this->eStructureB['id'] => $eSaleB['customer']
		]);

		$attach = fn(\selling\Customer $eCustomer) => SaleLib::getCurrentSalesForDateShared($eShop, $eDate, $this->eUserCustomer, $eCustomer, $cCustomerExisting);

		// Sans `build()` : l'état d'une vente posée par un producteur sur la date, que rien n'a encore rattachée
		\selling\Sale::model()->update($eSaleB, ['sharedParent' => NULL]);
		SaleLib::synchronizeShared($this->getSale($eSaleA));
		$this->assertOrder($eSaleReference, 1, 8.0, 'prémisse, la commande ne porte que la part de A');

		$attach($eSaleReference['customer']);

		$this->assertTrue($this->getSale($eSaleB)['sharedParent']->is($eSaleReference), 'prémisse, la vente de B rejoint la commande');
		$this->assertOrder($eSaleReference, 2, 20.0, 'la commande compte la vente rattachée');

		foreach([$eSaleA, $eSaleB] as $eSale) {
			\selling\Sale::model()->update($eSale, ['sharedParent' => NULL]);
		}
		\selling\Sale::model()->update($eSaleReference, ['preparationStatus' => \selling\Sale::CANCELED]);

		$eSaleSharedNew = $attach(ShopLib::getOrAutocreateCustomer($this->eUserCustomer, $eShop['structure']))->first();

		$this->assertFalse($eSaleSharedNew->is($eSaleReference), 'prémisse, une commande neuve réunit les deux ventes');
		$this->assertOrder($eSaleSharedNew, 2, 20.0, 'la commande neuve porte leur total');

	}

	/**
	 * Un producteur qui a quitté la boutique garde ses ventes et annule la sienne, sous sa structure : la commande
	 * suit, sans que son départ fasse refuser le réalignement.
	 */
	public function testDepartedProducerCancelsItsSale(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, , $eSaleReference] = $this->createOrder();

		$eShare = Share::model()
			->select(Share::getSelection())
			->whereShop($eShop)
			->whereStructure($this->eStructureB)
			->get();

		ShareLib::delete($eShare);

		$eSaleB = $this->getSales($eSaleReference)[$this->eStructureB['id']];

		$this->inStructure($this->eStructureB, fn() => \selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleB]), \selling\Sale::CANCELED));

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(1, $eSaleShared['sharedSales'], 'la commande ne compte plus que la vente restante');
		$this->assertEquals(\selling\Sale::CONFIRMED, $eSaleShared['preparationStatus'], 'la commande reste ouverte tant qu\'une vente la porte');

	}

	/**
	 * Une vente retirée de sa boutique garde sa commande : son annulation, sous sa structure, la réaligne encore, la
	 * boutique se lisant alors sur la commande.
	 */
	public function testSaleWithoutShopSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$eSaleB = $this->getSales($eSaleReference)[$this->eStructureB['id']];

		// Sans `build()` ni Lib : l'état d'une vente fille retirée de sa boutique, qui garde sa commande (`SaleLib::dissociateShop()`)
		\selling\Sale::model()->update($eSaleB, ['shop' => NULL, 'shopDate' => NULL]);
		$eSaleB['shop'] = new Shop();
		$eSaleB['shopDate'] = new Date();

		$this->inStructure($this->eStructureB, fn() => \selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleB]), \selling\Sale::CANCELED));

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(1, $eSaleShared['sharedSales'], 'la commande ne compte plus que la vente restante');

	}

	/**
	 * Une vente fille rangée dans une autre boutique garde sa commande : son annulation la réaligne, sur la
	 * boutique de la commande et non sur la sienne.
	 */
	public function testSaleInAnotherShopSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$eShopOther = $this->createSharedShop();
		$eSaleB = $this->getSales($eSaleReference)[$this->eStructureB['id']];

		// Sans `build()` ni Lib : la vente fille garde sa commande et se range ici dans une autre boutique
		\selling\Sale::model()->update($eSaleB, ['shop' => $eShopOther]);
		$eSaleB['shop'] = $eShopOther;

		$this->inStructure($this->eStructureB, fn() => \selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleB]), \selling\Sale::CANCELED));

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(1, $eSaleShared['sharedSales'], 'la commande ne compte plus que la vente restante');

	}

	/**
	 * Un producteur duplique sa part. Pour un autre jour, le client n'a pas commandé la copie : sa commande garde son
	 * nombre de ventes et son total. Pour le même jour, la copie remplace la vente rendue par un avoir, et la commande
	 * compte l'une et l'autre.
	 */
	public function testCopiedShareFollowsItsDeliveryDay(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$eSaleA = $this->getSales($eSaleReference)[$this->eStructureA['id']];

		// Sans `build()` ni Lib : la page de la date pose ce client sur la vente fille (`SaleLib::updateSharedCustomer()`)
		\selling\Sale::model()->update($eSaleA, ['sharedCustomer' => $eSaleReference['customer']]);

		$this->createItem($eSaleA, 10.0, 2.0);

		$this->assertOrder($eSaleReference, 2, 32.0, 'prémisse, les 20 € de A et les 12 € de B');

		$eSaleOther = $this->copyShare($eSaleA, FALSE, date('Y-m-d', strtotime($eSaleA['deliveredAt'].' + 7 DAY')));

		$this->assertTrue($eSaleOther['sharedParent']->empty(), 'livrée un autre jour, la copie sort de la commande');
		$this->assertTrue($eSaleOther['sharedCustomer']->empty(), 'et du client de la boutique');
		$this->assertEquals($eSaleA['id'], $eSaleOther['duplicateOf']['id'], 'elle nomme la vente copiée');
		$this->assertOrder($eSaleReference, 2, 32.0, 'la commande ne change pas');

		$eSaleCredit = $this->copyShare($eSaleA, TRUE, $eSaleA['deliveredAt']);

		$this->assertEquals(-10.0, $eSaleCredit['priceIncludingVat'], 'l\'avoir rend une unité');
		$this->assertTrue($eSaleCredit['sharedParent']->is($eSaleReference), 'il reste dans la commande');
		$this->assertOrder($eSaleReference, 3, 22.0, 'qui diminue d\'autant');

		$eSaleSame = $this->copyShare($eSaleA, FALSE, $eSaleA['deliveredAt']);

		$this->assertTrue($eSaleSame['sharedParent']->is($eSaleReference), 'livrée le même jour, la copie reste dans la commande');
		$this->assertOrder($eSaleReference, 4, 32.0, 'qui compte l\'unité vendue de nouveau');

	}

	/**
	 * Le client a annulé sa commande, et un producteur duplique sa vente pour le même jour : la commande se rouvre avec
	 * la copie seule. Tant que la copie est au brouillon, la commande annulée garde ce que le client avait commandé.
	 */
	public function testCopyOfTheCanceledShareReopensShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, $eDate, $eSaleReference] = $this->createOrder();

		// La commande n'est annulable que par le client qui l'a passée
		\selling\Customer::model()->update($eSaleReference['customer'], ['user' => $this->eUserCustomer]);

		$eSaleA = $this->getSales($eSaleReference)[$this->eStructureA['id']];
		$this->createItem($eSaleA, 10.0);

		$eSaleReference = $this->getSale($eSaleReference);
		SaleLib::cancelForShop($eShop, $eDate, $eSaleReference, $this->getSales($eSaleReference));

		$this->copyShare($eSaleA, FALSE, $eSaleA['deliveredAt'], \selling\Sale::DRAFT);
		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($eSaleReference), 'une copie au brouillon ne rouvre rien');
		$this->assertOrder($eSaleReference, 2, 22.0, 'et la commande annulée garde ses 10 € de A et ses 12 € de B');

		$this->copyShare($eSaleA, FALSE, $eSaleA['deliveredAt']);
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getStatus($eSaleReference), 'la commande se rouvre avec la copie');
		$this->assertOrder($eSaleReference, 1, 10.0, 'et ne porte qu\'elle');

	}

	/**
	 * Le client annule sa commande : la vente commune s'annule avec ses ventes et garde ce qu'il avait commandé,
	 * au lieu d'être réalignée à zéro à mesure que ses ventes s'annulent.
	 */
	public function testCanceledByCustomerKeepsShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, $eDate, $eSaleReference] = $this->createOrder();

		// La commande n'est annulable que par le client qui l'a passée
		\selling\Customer::model()->update($eSaleReference['customer'], ['user' => $this->eUserCustomer]);

		SaleLib::synchronizeShared($this->getSales($eSaleReference)->first());

		$eSaleReference = $this->getSale($eSaleReference);

		$this->assertEquals(2, $eSaleReference['sharedSales'], 'la commande compte ses deux ventes');

		SaleLib::cancelForShop($eShop, $eDate, $eSaleReference, $this->getSales($eSaleReference));

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(\selling\Sale::CANCELED, $eSaleShared['preparationStatus'], 'la commande est annulée');
		$this->assertEquals(2, $eSaleShared['sharedSales'], 'la commande annulée compte encore ses deux ventes');
		$this->assertEquals($eSaleReference['priceIncludingVat'], $eSaleShared['priceIncludingVat'], 'la commande annulée garde son montant');

	}

	/**
	 * Une boutique collective qui vend en continu n'a pas de jour de livraison : l'e-mail d'annulation nomme la boutique
	 * au lieu du jour, et la commande s'annule.
	 */
	public function testCanceledByCustomerOnAContinuousSale(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eShop, $eDate, $eSaleReference] = $this->createOrder(NULL);

		$this->assertEquals(NULL, $eDate['deliveryDate'], 'la date du décor est en continu');

		// Le client n'annule que jusqu'à la fin des commandes (`Date::acceptCustomerUpdate()`)
		$this->updateOrder($eDate, -1, 5);

		\selling\Customer::model()->update($eSaleReference['customer'], ['user' => $this->eUserCustomer]);

		SaleLib::synchronizeShared($this->getSales($eSaleReference)->first());

		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

		// Une adresse hors de la liste de dev ne s'enregistre pas (`\main\MailLib::send()`), et rien ne sort de la machine
		\mail\MailSetting::$devSendOnly = ['zztest.client.collective@example.org'];
		\util\CurlLib::setLocked(TRUE);
		$this->expectRefusedMail();

		try {
			SaleLib::cancelForShop($eShop, $eDate, $this->getSale($eSaleReference), $this->getSales($eSaleReference));
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = [];
		}

		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($eSaleReference), 'la commande est annulée');

		$cEmail = \mail\Email::model()
			->select(['id', 'text'])
			->where('id', '>', $last)
			->whereTo('zztest.client.collective@example.org')
			->getCollection();

		$this->assertEquals(1, $cEmail->count(), 'le client reçoit l\'annulation');

		foreach($cEmail as $eEmail) {
			$this->assertTrue(str_contains($eEmail['text'], $eShop['name']), 'l\'e-mail nomme la boutique');
			$this->assertFalse(str_contains($eEmail['text'], 'Livraison initialement prévue'), 'et n\'annonce aucun jour de livraison');
		}

	}

	/**
	 * Un producteur reprend sa vente, une pesée, un article ajouté ou retiré : la commande du client suit son
	 * montant, au lieu de garder celui de la commande passée (886 commandes désalignées sur la copie du 15/10).
	 */
	public function testRecalculatedShareSynchronizesShared(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[, , $eSaleReference] = $this->createOrder();

		$cSale = $this->getSales($eSaleReference);
		$eSaleA = $cSale[$this->eStructureA['id']];

		$this->createItem($eSaleA, 8.4);

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(2, $eSaleShared['sharedSales'], 'la commande compte ses deux ventes');
		$this->assertEquals(20.4, $eSaleShared['priceIncludingVat'], 'la commande suit l\'article ajouté chez A');

		\selling\ItemLib::deleteCollection($eSaleA, \selling\ItemLib::getBySale($eSaleA));

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals(12.0, $eSaleShared['priceIncludingVat'], 'la commande suit la vente de A vidée de ses articles');

	}

	// ---- Décor

	/** Une date ouverte à la commande, ou une vente en continu sans `$days`, une vente partagée et une vente fille chez A et chez B. */
	private function createOrder(?int $days = 3): array {

		$eShop = $this->createSharedShop();
		$eDate = $this->createDate($eShop, $days);

		$eShop = ShopLib::getById($eShop['id']);
		$eShop['structure'] = \structure\StructureLib::getById($eShop['structure']);
		$eShop['cStructure'] = new \Collection([
			$this->eStructureA['id'] => $this->eStructureA,
			$this->eStructureB['id'] => $this->eStructureB
		]);

		$eShop['cShare'] = ShareLib::getByShop($eShop);

		$eDate = DateLib::getById($eDate['id']);

		$eSaleReference = $this->createSale($eShop, $eDate);
		\selling\Sale::model()->update($eSaleReference, ['profile' => \selling\Sale::SHARED]);
		\selling\Customer::model()->update($eSaleReference['customer'], ['email' => 'zztest.client.collective@example.org']);

		foreach([$this->eStructureA, $this->eStructureB] as $eStructure) {

			$eSale = $this->createSale($eShop, $eDate, \selling\Sale::CONFIRMED, $eStructure);

			\selling\Sale::model()->update($eSale, ['sharedParent' => $eSaleReference]);
			\selling\Customer::model()->update($eSale['customer'], ['user' => $this->eUserCustomer]);

		}

		return [$eShop, $eDate, $this->getSale($eSaleReference)];

	}

	private function createItem(\selling\Sale $eSale, float $unitPrice, float $number = 1.0): void {

		$fw = new \FailWatch();

		$cItem = \selling\ItemLib::buildFromInput($eSale, [
			'product' => [''], 'nature' => [\selling\Item::SERVICE], 'organic' => [\product\Product::NO], 'qualities' => [[]],
			'name' => ['Pesée'], 'packaging' => [''], 'locked' => [\selling\Item::PRICE], 'unit' => [''],
			'unitPrice' => [$unitPrice], 'unitPriceDiscount' => [''], 'number' => [$number], 'price' => [''], 'vatRate' => [5.5],
		], TRUE);

		$this->assertTrue($fw->ok(), 'l\'article du décor se construit : '.json_encode($fw->get()));

		\selling\ItemLib::createCollection($eSale, $cItem);

	}

	/** La copie ou l'avoir d'une vente fille, comme `sale:doDuplicate` et `sale:doCreditNote` les construisent, d'une unité de son premier article. */
	private function copyShare(\selling\Sale $eSale, bool $creditNote, string $deliveredAt, string $preparationStatus = \selling\Sale::CONFIRMED): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$eItem = ($creditNote ? \selling\ItemLib::getBySaleForCreditNote($eSale) : \selling\ItemLib::getBySaleForDuplicate($eSale))->first();

		$input = [
			'deliveredAt' => $deliveredAt,
			'preparationStatus' => $preparationStatus,
			'source' => 'sale-direct',
		];

		foreach([
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		if($creditNote) {

			$eSaleNew = \selling\SaleLib::buildCreditNote($eSale, $input);
			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('avoir refusé : '.json_encode($fw->get())));

			\selling\SaleLib::creditNote($eSaleNew);

		} else {

			$eSaleNew = \selling\SaleLib::buildDuplicate($eSale, $input);
			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('copie refusée : '.json_encode($fw->get())));

			\selling\SaleLib::duplicate($eSaleNew);

		}

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('écriture refusée : '.json_encode($fw->get())));

		return $this->getSale($eSaleNew);

	}

	/** Comme `getSalesByReference()`, que la page lit pour une commande collective. */
	private function getSales(\selling\Sale $eSaleReference): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereSharedParent($eSaleReference)
			->wherePreparationStatus('IN', SaleLib::getValidStatuses())
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'structure');

	}

	private function getSale(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale['id'])
			->get();

	}

	private function assertOrder(\selling\Sale $eSaleReference, int $sales, float $price, string $message): void {

		$eSaleShared = $this->getSale($eSaleReference);

		$this->assertEquals([$sales, $price], [$eSaleShared['sharedSales'], $eSaleShared['priceIncludingVat']], $message);

	}

	private function getStatus(\selling\Sale $eSale): string {
		return $this->getSale($eSale)['preparationStatus'];
	}

	/** Une offre directe d'un produit du producteur sur la date, enregistrée comme le panier la lit en base. */
	private function createProducerOffer(\structure\Structure $eStructure, Date $eDate): \catalog\Offer {

		$eProduct = new \product\Product([
			'structure' => $eStructure,
			'name' => 'zzTest produit collective '.uniqid(),
			'profile' => \product\Product::OTHER,
			'distribution' => \product\Product::PRODUCTION,
			'pro' => FALSE,
			'private' => TRUE,
			'privatePrice' => 6.0,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			// Une vente avec TVA refuse un produit au taux inconnu (`Product::acceptVatRate()`)
			'vat' => \product\ProductSetting::getStartVat($eStructure),
			'discountable' => TRUE,
			'duplicateOf' => new \product\Product()
		]);

		\product\ProductLib::create($eProduct);

		$eOffer = new \catalog\Offer([
			'structure' => $eStructure,
			'type' => $eDate['type'],
			'date' => $eDate,
			'catalog' => new \catalog\Catalog(),
			'product' => \product\ProductLib::getById($eProduct['id']),
			'packaging' => NULL,
			'price' => 6.0,
			'priceInitial' => NULL,
			'priceSteps' => []
		]);

		// Sans build() : une offre de date ne se construit pas seule (`getPropertiesCreate()` la refuse hors API), et
		// `Date::productsList`, qui la fait naître, refuserait ce décor, une offre directe de producteur sur une date de
		// boutique collective. Le test n'éprouve pas l'offre, il lui faut une ligne que l'enregistrement relit par son id
		\catalog\OfferLib::create($eOffer);

		return $eOffer;

	}

	private function getKeys(\Collection $c): array {
		return array_keys($c->getArrayCopy());
	}

}
?>
