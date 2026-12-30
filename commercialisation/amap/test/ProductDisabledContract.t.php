<?php
namespace amap;

/**
 * Un produit que le producteur désactive ne se prend plus par ses contrats, et ce qui est signé reste.
 *
 * Ce qui s'y prouve :
 * 1. une souscription de saison ne se pose plus sur ce produit, le refus le nomme avec le geste de
 *    celui qui lit, et le produit réactivé se reprend ;
 * 2. l'envoi d'un adhérent dont le produit est désactivé entre sa validation et le verrou du contrat
 *    n'écrit rien, en saison comme à la commande ;
 * 3. la grille d'une commande n'a plus de case pour ce produit, et une case postée quand même est
 *    refusée ;
 * 4. une commande signée garde ses cases au prix figé, les baisse et les vide, sans en augmenter une
 *    ni en ouvrir une autre ;
 * 5. une formule signée garde ses parts, les baisse, et ne les augmente pas ;
 * 6. un brouillon ne se signe plus, la fiche dit pourquoi à la place du bouton, et il se signe une
 *    fois le produit réactivé ou retiré de la commande, dont l'enregistrement recharge la page avec
 *    le bouton de la signature, chez l'adhérent comme chez le producteur ;
 * 7. une demande de changement ne se pose plus sur ce produit, celle qui attend ne s'accepte pas, et
 *    le changement accepté ne se signe pas ;
 * 8. le renouvellement écarte la souscription en disant le produit désactivé, sauf si un autre produit
 *    du même nom est en vente dans le contrat, et le panneau ne dit pas clos un contrat dont tout est
 *    désactivé ;
 * 9. un contrat dont tous les produits sont désactivés ne se rejoint plus, ne propose plus sa place
 *    libre, ne se publie pas et se montre clos, son écran vide disant pourquoi avec le geste de qui
 *    peut réactiver, ce qu'un seul produit réactivé rouvre ;
 * 10. l'étiquette se lit chez le producteur et au bureau, jamais chez l'adhérent.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=amap file=ProductDisabledContract
 */
class ProductDisabledContractTest extends SubscriptionFixtureTest {

	const LABEL = 'Produit désactivé';

	public function testASeasonProductDisabledIsNotTakenAnymore(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		$eProductOther = $this->formula($eContract, 5.0);
		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));

		$input = $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds());

		$this->disable($eProduct);

		$this->assertEquals(
			['Subscription::product.disabled', 'Le produit '.$eProduct['name'].' est désactivé. Réactivez-le ou choisissez un autre produit.'],
			$this->refusal('amap/subscription:doCreate', $input),
			'le producteur souscrit un produit désactivé, ou lit un autre refus'
		);

		$this->connect($this->userEmployee);

		$this->assertEquals(
			['Subscription::product.disabled', 'Le producteur ne propose plus '.$eProduct['name'].' pour le moment. Choisissez un autre produit.'],
			$this->refusal('amap/subscription:doCreate', $input),
			'l\'adhérent souscrit un produit désactivé, ou lit le geste du producteur'
		);

		$this->assertEquals([$eProductOther['id']], $this->offered($eStructureAmap, $eContract), 'le formulaire propose encore le produit désactivé, ou ne propose plus l\'autre');
		$this->assertEquals(0, $this->countSubscriptions($eContract), 'un refus a écrit une souscription');

		$this->disable($eProduct, \product\Product::ACTIVE);

		$this->assertEquals([$eProduct['id'], $eProductOther['id']], $this->offered($eStructureAmap, $eContract), 'le produit réactivé ne revient pas dans le formulaire');
		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/subscription:doCreate', $input)[0], 'le produit réactivé ne se souscrit pas');

	}

	public function testAProductDisabledDuringTheWaitWritesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);
		$this->tune($eContract, ['profile' => Contract::SEASON_BASKET]);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));

		// Le brouillon que le producteur pose pour quelqu'un ne prend pas le verrou, sa signature le
		// relira : c'est l'adhérent qui souscrit.
		$this->connect($this->userEmployee);

		$eSubscription = $this->built($eStructureAmap, ContractLib::getById($eContract['id']), $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds()));

		$this->disable($eProduct);

		$this->assertEquals(['Subscription::product.disabled'], $this->fails(fn() => SubscriptionLib::create($eSubscription)), 'le produit désactivé pendant l\'attente se souscrit');
		$this->assertEquals(0, $this->countSubscriptions($eContract), 'le refus sous verrou a écrit la souscription');

		$this->disable($eProduct, \product\Product::ACTIVE);

		$this->tune($eContract, ['profile' => Contract::ORDER_BY_DATE]);
		$eContract = ContractLib::getById($eContract['id']);

		$eDistribution = $this->nth($cDistribution, 0);

		$eSubscription = $this->built($eStructureAmap, $eContract, $this->postGrid($eContract, $eCustomer, $ePoint, [
			$eDistribution['id'].'_'.$eProduct['id'] => '1',
			$eDistribution['id'].'_'.$eProductSecond['id'] => '1'
		]));

		$this->disable($eProductSecond);

		$this->assertEquals(['SubscriptionDistributionProduct::number.disabled'], $this->fails(fn() => SubscriptionLib::create($eSubscription)), 'le produit désactivé pendant l\'attente se commande');
		$this->assertEquals(0, $this->countSubscriptions($eContract), 'le refus sous verrou a écrit la commande');

	}

	public function testAnOrderHasNoCellForAProductDisabled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);
		[$eProductSecond, $eCustomer] = $this->orderByDate($eStructureAmap, $eContract);
		$eContract = ContractLib::getById($eContract['id']);

		$eDistribution = $this->nth($cDistribution, 0);

		$this->disable($eProductSecond);

		$cell = $eDistribution['id'].'_'.$eProductSecond['id'];
		$input = $this->postGrid($eContract, $eCustomer, $ePoint, [
			$eDistribution['id'].'_'.$eProduct['id'] => '1',
			$cell => '2'
		]);

		$this->assertEquals(
			['SubscriptionDistributionProduct::number.disabled', 'Le produit '.$eProductSecond['name'].' est désactivé. Réactivez-le pour en commander, ou laissez la case vide.'],
			$this->refusal('amap/subscription:doCreate', $input),
			'une case remplie sur un produit désactivé passe, ou se refuse autrement'
		);

		$html = $this->subscribeForm($eStructureAmap, $eContract, TRUE);

		$this->assertTrue(str_contains($html, '_'.$eProduct['id'].']"'), 'témoin : la grille n\'a pas de case pour le produit en vente');
		$this->assertFalse(str_contains($html, '_'.$eProductSecond['id'].']"'), 'la grille garde une case pour le produit désactivé');
		$this->assertFalse(str_contains($html, $eProductSecond['name']), 'la grille garde la colonne du produit désactivé');

		$input['number'][$cell] = '';

		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/subscription:doCreate', $input)[0], 'la case laissée vide d\'un produit désactivé refuse la commande');

	}

	public function testASignedOrderKeepsWhatItTookOfAProductDisabled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);
		[$eProductSecond, $eCustomer] = $this->orderByDate($eStructureAmap, $eContract);
		$eContract = ContractLib::getById($eContract['id']);

		$first = $this->nth($cDistribution, 0)['id'];
		$second = $this->nth($cDistribution, 1)['id'];
		$third = $this->nth($cDistribution, 2)['id'];

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, [
			$first.'_'.$eProduct['id'] => '1',
			$first.'_'.$eProductSecond['id'] => '2',
			$second.'_'.$eProduct['id'] => '1',
			$third.'_'.$eProduct['id'] => '1',
			$third.'_'.$eProductSecond['id'] => '1'
		]);

		// Le tarif bouge après la signature : la case gardée doit rester au prix signé.
		$eCatalog = ContractProductLib::getByContract($eContract)->first()['catalog'];
		\catalog\Offer::model()
			->whereCatalog($eCatalog)
			->whereProduct($eProductSecond)
			->update(['price' => 9.0]);

		$this->disable($eProductSecond);

		$post = fn(array $number) => ['id' => $eSubscription['id'], 'number' => $number];
		$kept = [$first.'_'.$eProduct['id'] => '1', $second.'_'.$eProduct['id'] => '1', $third.'_'.$eProduct['id'] => '1'];

		$html = $this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE);

		$this->assertTrue(str_contains($html, 'number['.$first.'_'.$eProductSecond['id'].']'), 'la case signée d\'un produit désactivé ne se modifie plus');
		$this->assertFalse(str_contains($html, 'number['.$second.'_'.$eProductSecond['id'].']'), 'une date qui n\'en porte pas offre une case du produit désactivé');
		$this->assertEquals(2, substr_count($html, 'amap-subscription-number-disabled'), 'la recopie de la première date atteint une case du produit désactivé');

		$this->assertEquals(
			['SubscriptionDistributionProduct::number.disabledMore', 'Le produit '.$eProductSecond['name'].' est désactivé. Réactivez-le pour pouvoir augmenter la quantité.'],
			$this->refusal('amap/subscription:doUpdateOrder', $post($kept + [$first.'_'.$eProductSecond['id'] => '3', $third.'_'.$eProductSecond['id'] => '1'])),
			'une quantité signée d\'un produit désactivé augmente'
		);

		$this->assertEquals(
			'SubscriptionDistributionProduct::number.disabled',
			$this->refusal('amap/subscription:doUpdateOrder', $post($kept + [$first.'_'.$eProductSecond['id'] => '2', $second.'_'.$eProductSecond['id'] => '1', $third.'_'.$eProductSecond['id'] => '1']))[0],
			'un produit désactivé se commande sur une date de plus'
		);

		$this->assertEquals([$first => [2.0, 5.0], $third => [1.0, 5.0]], $this->cellsOf($eSubscription, $eProductSecond), 'un refus a changé la commande');

		// La même commande renvoyée, une case du produit en vente changée : ce qui est signé reste, au prix signé.
		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/subscription:doUpdateOrder', $post(array_replace($kept, [$second.'_'.$eProduct['id'] => '4']) + [$first.'_'.$eProductSecond['id'] => '2', $third.'_'.$eProductSecond['id'] => '1'])), 'une case gardée d\'un produit désactivé refuse la commande');
		$this->assertEquals([$first => [2.0, 5.0], $third => [1.0, 5.0]], $this->cellsOf($eSubscription, $eProductSecond), 'la case gardée a changé de quantité ou de prix');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/subscription:doUpdateOrder', $post($kept + [$first.'_'.$eProductSecond['id'] => '1', $third.'_'.$eProductSecond['id'] => ''])), 'une case d\'un produit désactivé ne se baisse ni ne se vide');
		$this->assertEquals([$first => [1.0, 5.0]], $this->cellsOf($eSubscription, $eProductSecond), 'la baisse et la case vidée ne sont pas écrites, ou pas au prix signé');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/subscription:doUpdateOrder', $post($kept + [$first.'_'.$eProductSecond['id'] => ''])), 'la dernière case d\'un produit désactivé ne se vide pas');
		$this->assertFalse(str_contains($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), $eProductSecond['name']), 'la grille garde la colonne d\'un produit désactivé dont plus aucune date ne porte');

	}

	public function testASignedFormulaKeepsItsPartsOfAProductDisabled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);
		$eProductOther = $this->formula($eContract, 5.0);

		$input = $this->post($eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution->getIds());
		$input['number'] = '2';

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $input);
		SubscriptionLib::sign($eSubscription, $this->consent());

		$this->disable($eProduct);

		// Le panneau garde le produit que la souscription tient : retiré de la liste, enregistrer sans rien
		// changer demanderait un autre produit.
		$cContractProductOffered = $this->viewData('amap/subscription:updateProduct', ['id' => $eSubscription['id']])->e['cContractProductOffered'];
		$this->assertTrue($cContractProductOffered->offsetExists($eProduct['id']), 'le panneau perd le produit désactivé de la souscription signée');

		$post = fn(\product\Product $eProductPosted, string $number) => ['id' => $eSubscription['id'], 'product' => $eProductPosted['id'], 'number' => $number];

		$this->assertEquals(
			['Subscription::number.disabled', 'Le produit '.$eProduct['name'].' est désactivé. Réactivez-le pour pouvoir augmenter la quantité.'],
			$this->refusal('amap/subscription:doUpdateProduct', $post($eProduct, '3')),
			'les parts signées d\'un produit désactivé augmentent'
		);
		$this->assertEquals([$eProduct['id'], 2.0], $this->formulaTaken($eSubscription), 'le refus a changé la formule');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateProduct', $post($eProduct, '2')), 'une formule signée ne garde pas son produit désactivé');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateProduct', $post($eProduct, '1')), 'les parts d\'un produit désactivé ne se baissent pas');
		$this->assertEquals([$eProduct['id'], 1.0], $this->formulaTaken($eSubscription), 'la baisse n\'est pas écrite');

		// Le produit quitté ne se reprend plus.
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateProduct', $post($eProductOther, '1')), 'témoin : la formule ne change pas de produit');
		$this->assertFalse($this->viewData('amap/subscription:updateProduct', ['id' => $eSubscription['id']])->e['cContractProductOffered']->offsetExists($eProduct['id']), 'le panneau propose le produit désactivé que la souscription a quitté');
		$this->assertEquals('Subscription::product.disabled', $this->refusal('amap/subscription:doUpdateProduct', $post($eProduct, '1'))[0], 'une formule revient au produit désactivé qu\'elle a quitté');

	}

	public function testADraftOfAProductDisabledIsNotSigned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);
		$this->formula($eContract, 5.0);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));
		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds()));

		$url = SubscriptionUi::urlSign($eSubscription);
		$path = ltrim(SubscriptionUi::url($this->getStructure($this->structureFirst), $eSubscription), '/');

		$this->assertTrue(str_contains($this->renderRoute($path), $url), 'témoin : la fiche d\'un brouillon n\'offre pas la signature');

		$this->disable($eProduct);

		$text = 'Le produit '.$eProduct['name'].' est désactivé. Réactivez-le ou changez de produit pour permettre la signature.';

		$this->assertEquals(['Subscription::product.signDisabled', $text], $this->refusal('amap/subscription:doSign', ['id' => $eSubscription['id']] + $this->consent()), 'un brouillon au produit désactivé se signe, ou se refuse autrement');
		$this->assertEquals(Subscription::DRAFT, $this->statusOf($eSubscription), 'le refus a signé le brouillon');

		$html = $this->renderRoute($path);

		$this->assertFalse(str_contains($html, $url), 'la fiche du producteur offre une signature qui sera refusée');
		$this->assertTrue(str_contains($this->flatten($html), $text), 'la fiche du producteur ne dit pas pourquoi le brouillon ne se signe pas');

		$this->connect($this->userEmployee);
		$html = $this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id']);

		$this->assertFalse(str_contains($html, $url), 'la fiche de l\'adhérent offre une signature qui sera refusée');
		$this->assertTrue(str_contains($this->flatten($html), 'Le producteur ne propose plus '.$eProduct['name'].' pour le moment, cette souscription ne peut pas être signée.'), 'la fiche de l\'adhérent ne dit pas pourquoi le brouillon ne se signe pas');

		$this->connect($this->userProducer);
		$this->disable($eProduct, \product\Product::ACTIVE);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscription['id']] + $this->consent()), 'le produit réactivé, le brouillon ne se signe pas');

	}

	public function testADraftOrderIsSignedOnceTheProductDisabledIsRemoved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);
		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);
		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));
		$eContract = ContractLib::getById($eContract['id']);

		$first = $this->nth($cDistribution, 0)['id'];

		[$eSubscription] = $this->subscribeGrid($eStructureAmap, $eContract, $this->postGrid($eContract, $eCustomer, $ePoint, [
			$first.'_'.$eProduct['id'] => '1',
			$first.'_'.$eProductSecond['id'] => '2'
		]));

		$this->disable($eProductSecond);

		$this->assertEquals(
			['Subscription::product.signDisabled', 'Le produit '.$eProductSecond['name'].' est désactivé. Réactivez-le ou retirez-le de la commande pour permettre la signature.'],
			$this->refusal('amap/subscription:doSign', ['id' => $eSubscription['id']] + $this->consent()),
			'une commande en brouillon au produit désactivé se signe, ou se refuse autrement'
		);

		$this->assertEquals('SubscriptionDistributionProduct::number.disabled', $this->refusal('amap/subscription:doUpdateOrder', ['id' => $eSubscription['id'], 'number' => [
			$first.'_'.$eProduct['id'] => '1',
			$first.'_'.$eProductSecond['id'] => '2'
		]])[0], 'un brouillon garde sa case d\'un produit désactivé comme une commande signée');

		$order = fn(string $number) => ['id' => $eSubscription['id'], 'number' => [
			$first.'_'.$eProduct['id'] => '1',
			$first.'_'.$eProductSecond['id'] => $number
		]];

		// La tête de la fiche, que la réponse d'une commande signée ne refait pas, porte la signature d'un brouillon.
		foreach([
			[$this->userProducer, 'ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/souscriptions/'.$eSubscription['id'], 'Signer pour l\'adhérent'],
			[$this->userEmployee, 'amap/'.$eStructureAmap['id'].'/souscriptions/'.$eSubscription['id'], 'Signer ma souscription']
		] as [$user, $path, $label]) {

			$this->connect($user);

			$this->disable($eProductSecond, \product\Product::ACTIVE);
			$this->executePage('amap/subscription:doUpdateOrder', $order('2'));
			$this->disable($eProductSecond);

			$this->assertFalse(str_contains($this->flatten($this->renderRoute($path)), $label), 'la commande au produit désactivé offre sa signature ('.$label.')');
			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateOrder', $order('')), 'le produit désactivé ne se retire pas d\'un brouillon, ou la page garde sa tête ('.$label.')');
			$this->assertTrue(str_contains($this->flatten($this->renderRoute($path)), $label), 'la commande sans le produit désactivé n\'offre pas sa signature ('.$label.')');

		}

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscription['id']] + $this->consent()), 'la commande sans le produit désactivé ne se signe pas');

	}

	public function testAChangeToAProductDisabledIsHeld(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 20, privatePrice: 12.5);

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eProductOther = $this->formula($eContract, 10.0);
		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$input = ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']];

		$this->disable($eProductOther);
		$this->connect($this->userEmployee);

		$this->assertDiffer([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', $input), 'l\'adhérent demande un produit désactivé');
		$this->assertTrue(SubscriptionRequestLib::getWaitingBySubscription($eSubscription)->empty(), 'le refus a posé la demande');

		$this->disable($eProductOther, \product\Product::ACTIVE);
		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', $input), 'le produit réactivé ne se demande pas');

		$this->disable($eProductOther);
		$this->connect($this->userProducer);

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);
		$text = 'Ce produit est désactivé. Réactivez-le pour accepter la demande.';

		// La fiche et la page du contrat côté AMAP, qui ne portent plus que « Refuser ».
		$cards = fn(): array => array_map(
			fn(string $html) => [str_contains($this->flatten($html), $text), str_contains($html, 'subscriptionRequest:doAccept'), str_contains($html, SubscriptionRequestUi::urlRefuse($eSubscriptionRequest, 'subscription'))],
			[$this->producerPage($eSubscription), new SubscriptionRequestUi()->getProducer(SubscriptionRequestLib::getWaitingByProducer($this->producer($eContract)))]
		);

		$this->assertEquals([[TRUE, FALSE, TRUE], [TRUE, FALSE, TRUE]], $cards(), 'la demande en attente ne dit pas que son produit est désactivé, ou propose de l\'accepter');
		$this->assertEquals(['SubscriptionRequest::product.disabled', $text], $this->refusal('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'une demande au produit désactivé s\'accepte, ou se refuse autrement');

		$this->disable($eProductOther, \product\Product::ACTIVE);
		$this->assertEquals([[FALSE, TRUE, TRUE], [FALSE, TRUE, TRUE]], $cards(), 'le produit réactivé, la demande ne propose pas de l\'accepter');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'le produit réactivé, la demande ne s\'accepte pas');

		$eSubscriptionNew = Subscription::model()
			->select(['id'])
			->whereContract($eContract)
			->whereStatus(Subscription::DRAFT)
			->get();

		$this->disable($eProductOther);
		$this->connect($this->userEmployee);

		$eSubscriptionNew = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());

		// L'écran rechargé n'offre plus la signature, et celui qui est resté ouvert la voit refusée.
		$this->assertTrue(str_contains($this->flatten($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscriptionNew['id'])), 'Le producteur ne propose plus le nouveau produit pour le moment, vous ne pouvez pas la signer.'), 'la fiche du changement accepté ne dit pas pourquoi il ne se signe pas');
		$this->assertDiffer([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()), 'le changement accepté se signe sur un produit désactivé');
		$this->assertEquals(Subscription::DRAFT, $this->statusOf($eSubscriptionNew), 'le changement refusé est signé');
		$this->assertEquals(Subscription::SIGNED, $this->statusOf($eSubscription), 'le refus a fermé la souscription en cours');

	}

	public function testARenewalSaysTheProductIsDisabled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContractFrom, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		$eProducer = $this->producer($eContractFrom);
		$eCatalog = ContractProductLib::getByContract($eContractFrom)->first()['catalog'];

		$eContractTo = $this->contract(
			$eProducer,
			$this->getDeliveryDate($this->nth($cDistribution, 1)),
			$this->getDeliveryDate($this->nth($cDistribution, $cDistribution->count() - 1))
		);

		$this->line($eContractTo, $eProduct, $eCatalog);
		$eProductOther = $this->formula($eContractTo, 5.0);
		$this->open($eContractTo);

		$this->engage($eStructureAmap, $eContractFrom, $this->customer($eStructureAmap, 'Agathe', email: 'zzdisabled.agathe@example.org'), $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([SubscriptionLib::RENEWAL_DISABLED => 0, 'ready' => 1], $this->renewal($eContractTo), 'témoin : la souscription ne se renouvelle pas');

		$this->disable($eProduct);

		$this->assertEquals([SubscriptionLib::RENEWAL_DISABLED => 1, 'ready' => 0], $this->renewal($eContractTo), 'la souscription au produit désactivé se renouvelle, ou s\'écarte pour une autre raison');

		// Un produit du même nom en vente dans le contrat remplace celui qui est désactivé.
		$eProductSame = $this->product(4.0);
		$eProductSame['name'] = $eProduct['name'];
		$this->inStructure($eProductSame['structure'], fn() => \product\Product::model()->select(['name'])->update($eProductSame));

		$this->offer($eCatalog, $eProductSame);
		$this->line($eContractTo, $eProductSame, $eCatalog);

		$this->assertEquals([SubscriptionLib::RENEWAL_DISABLED => 0, 'ready' => 1], $this->renewal($eContractTo), 'le produit du même nom en vente ne remplace pas celui qui est désactivé');

		$this->disable($eProductSame);
		$this->disable($eProductOther);

		$action = $this->executePageAction('amap/contract:renew', ['id' => $eContractTo['id']], 'GET');

		$this->assertEquals(SubscriptionLib::RENEW_DISABLED, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->refusal, 'le panneau dit clos un contrat dont tous les produits sont désactivés');

	}

	public function testAContractWhoseProductsAreAllDisabledIsNotJoined(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4);

		$eProductOther = $this->formula($eContract, 5.0);

		$this->tune($eContract, ['places' => 1]);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);
		$this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));

		$this->connect($this->userEmployee);
		$this->executePage('amap/contractWaiting:doCreate', ['contract' => $eContract['id']]);

		$this->connect($this->userProducer);
		$this->tune($eContract, ['places' => 2]);

		$offer = ['id' => ContractWaiting::model()->select('id')->whereContract($eContract)->get()['id']];

		$this->disable($eProduct);

		$this->assertEquals([TRUE, NULL, NULL, 1], $this->joinable($eStructureAmap, $eContract), 'un seul produit désactivé ferme le contrat');

		$this->disable($eProductOther);

		$this->assertEquals(
			[FALSE, SubscriptionLib::REFUSED_PRODUCTS_DISABLED, SubscriptionLib::REFUSED_PRODUCTS_DISABLED, 0],
			$this->joinable($eStructureAmap, $eContract),
			'un contrat dont tous les produits sont désactivés se rejoint ou propose sa place'
		);

		$path = 'ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/contrats/'.$eContract['id'].'/attente';
		$text = 'mais tous les produits de ce contrat sont désactivés.';

		$this->assertTrue(str_contains($this->flatten($this->renderRoute($path)), $text), 'la liste d\'attente ne dit pas pourquoi la place ne se propose pas');
		$this->assertEquals([\NotExpectedAction::class, 'acceptOffer'], $this->executePage('amap/contractWaiting:doOffer', $offer), 'la place d\'un contrat dont tous les produits sont désactivés se propose');

		$this->disable($eProductOther, \product\Product::ACTIVE);

		$this->assertEquals([TRUE, NULL, NULL, 1], $this->joinable($eStructureAmap, $eContract), 'un produit réactivé ne rouvre pas le contrat');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/contractWaiting:doOffer', $offer), 'un produit réactivé ne rouvre pas la proposition de la place');

	}

	public function testAContractWhoseProductsAreAllDisabledIsShownClosed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct] = $this->scene(4);

		$eProductOther = $this->formula($eContract, 5.0);

		$paths = [
			Contract::PRODUCER => 'ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/contrats/'.$eContract['id'],
			Contract::AMAP => 'ferme/'.$eStructureAmap['id'].'/producteurs/'.$this->producer($eContract)['id'].'/contrats/'.$eContract['id']
		];

		$state = 'Tous les produits de ce contrat sont désactivés.';
		$gesture = 'Réactivez-en un pour rouvrir les souscriptions.';

		$read = function(string $side) use ($paths, $state, $gesture): array {

			$this->connect($side === Contract::PRODUCER ? $this->userProducer : self::USER);

			$html = $this->renderRoute($paths[$side]);
			$h = $this->flatten($html);

			// Le lien entier : la roue écrit, elle, aux seuls adhérents du contrat.
			return [...array_map(fn(string $text) => str_contains($h, $text), [
				'Souscriptions ouvertes', 'Souscriptions closes', 'Aucune souscription pour l\'instant', $state, $gesture, 'Réactiver un produit', 'Aucun e-mail n\'annonce ce contrat'
			]), str_contains($html, 'Écrire aux adhérents</a>')];

		};

		$this->disable($eProduct);

		$this->assertEquals([TRUE, FALSE, TRUE, FALSE, FALSE, FALSE, TRUE, FALSE], $read(Contract::PRODUCER), 'témoin : un seul produit désactivé change l\'écran du producteur');
		$this->assertEquals([TRUE, FALSE, TRUE, FALSE, FALSE, FALSE, TRUE, TRUE], $read(Contract::AMAP), 'témoin : un seul produit désactivé change l\'écran du bureau');

		$this->disable($eProductOther);

		$this->assertEquals([FALSE, TRUE, TRUE, TRUE, TRUE, TRUE, FALSE, FALSE], $read(Contract::PRODUCER), 'le producteur lit ouvert un contrat dont tous les produits sont désactivés, ou n\'a pas le geste qui le rouvre');
		$this->assertEquals([FALSE, TRUE, TRUE, TRUE, FALSE, FALSE, FALSE, FALSE], $read(Contract::AMAP), 'le bureau lit ouvert un contrat dont tous les produits sont désactivés, ou un geste qui n\'est pas le sien');

		// Réactiver un produit ne rouvre rien une fois les souscriptions closes : l'écran ne le promet plus.
		$this->tune($eContract, ['subscriptionEndAt' => $this->day(-1), 'subscriptionDelay' => NULL]);

		$this->assertFalse($read(Contract::PRODUCER)[4], 'l\'écran promet de rouvrir des souscriptions que leur clôture ferme');

	}

	public function testAContractWhoseProductsAreAllDisabledIsNotPublished(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContractScene, $eProduct, , $cDistribution] = $this->scene(4);

		$eProducer = $this->producer($eContractScene);

		$eContract = $this->contract($eProducer, $eContractScene['startAt'], $eContractScene['endAt']);
		$eCatalog = ContractProductLib::getByContract($eContractScene)->first()['catalog'];
		$this->line($eContract, $eProduct, $eCatalog);
		$eProductOther = $this->formula($eContract, 5.0);

		$this->disable($eProduct);
		$this->disable($eProductOther);

		$this->assertEquals(
			['Contract::products.disabled', 'Tous les produits de ce contrat sont désactivés. Réactivez-en un avant de publier le contrat.'],
			$this->refusal('amap/contract:doPublish', ['id' => $eContract['id']]),
			'un contrat dont tous les produits sont désactivés se publie, ou se refuse autrement'
		);

		$this->disable($eProductOther, \product\Product::ACTIVE);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/contract:doPublish', ['id' => $eContract['id']]), 'un seul produit désactivé empêche la publication');

	}

	public function testOnlyTheProducerAndTheBoardReadTheLabel(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct] = $this->scene(4);

		$eProductOther = $this->formula($eContract, 5.0);
		$this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));

		$producer = $this->producer($eContract)['id'];
		$pathProducer = 'ferme/'.$this->structureFirst.'/amap/'.$producer.'/contrats/'.$eContract['id'].'/produits';
		$pathBoard = 'ferme/'.$this->amap.'/producteurs/'.$producer.'/contrats/'.$eContract['id'].'/produits';

		$this->assertFalse(str_contains($this->renderRoute($pathProducer), self::LABEL), 'témoin : l\'étiquette se lit sur un produit en vente');

		$this->disable($eProduct);

		foreach(['producteur' => [$this->userProducer, $pathProducer], 'bureau' => [self::USER, $pathBoard]] as $actor => [$user, $path]) {

			$this->connect($user);
			$html = $this->flatten($this->renderRoute($path));

			// La liste des produits et les conditions du contrat.
			$this->assertEquals(2, substr_count($html, $eProduct['name'].' '.self::LABEL), 'le '.$actor.' ne lit pas l\'étiquette sous le produit désactivé');
			$this->assertFalse(str_contains($html, $eProductOther['name'].' '.self::LABEL), 'le '.$actor.' lit l\'étiquette sous un produit en vente');

		}

		// La marche des produits d'un brouillon a ses propres rangs, dont ceux des produits à cocher.
		$this->connect($this->userProducer);
		$this->tune($eContract, ['status' => Contract::DRAFT]);

		$html = $this->flatten($this->renderRoute($pathProducer));

		$this->assertEquals(1, substr_count($html, $eProduct['name'].' '.self::LABEL), 'la marche des produits ne porte pas l\'étiquette sous le produit désactivé');
		$this->assertFalse(str_contains($html, $eProductOther['name'].' '.self::LABEL), 'la marche des produits porte l\'étiquette sous un produit en vente');

		$this->tune($eContract, ['status' => Contract::OPEN]);

		$this->connect($this->userEmployee);
		$html = $this->contractCards($eStructureAmap, new \selling\Customer());

		$this->assertFalse(str_contains($html, self::LABEL), 'l\'adhérent lit l\'étiquette');
		$this->assertFalse(str_contains($html, $eProduct['name']), 'la carte du contrat propose encore le produit désactivé');

	}

	/** Le premier refus d'un envoi, `[nom, message en texte]`, ou ce que la page a rendu à la place. */
	private function refusal(string $path, array $input): array {

		$action = $this->executePageAction($path, $input);

		if(($action instanceof \FailAction) === FALSE) {
			return [$action === NULL ? 'aucune action' : get_class($action), NULL];
		}

		$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

		if(is_string($fail)) {
			return [$fail, NULL];
		}

		[$name, $message] = $fail->format()[0];

		return [$name, ($message === NULL) ? NULL : $this->flatten($message)];

	}

	/** Les noms des refus levés par ce geste. */
	private function fails(\Closure $callback): array {

		$fw = new \FailWatch();
		$callback();

		return array_column($fw->format(), 0);

	}

	/** La souscription validée comme la page la valide, pas encore écrite. */
	private function built(\structure\Structure $eStructureAmap, Contract $eContract, array $input): Subscription {

		$eSubscription = SubscriptionLib::getNew($eContract);

		$fw = new \FailWatch();

		SubscriptionLib::prepareCreate($eSubscription, $eStructureAmap);
		SubscriptionLib::prepareStart($eSubscription, $this->getCustomerPosted($eSubscription, $input));
		SubscriptionLib::prepareKept($eSubscription, $input);

		$eSubscription->build(SubscriptionLib::getPropertiesCreateByContract($eContract), $input);

		$this->assertEquals([], $fw->format(), 'témoin : la souscription est refusée avant que le produit soit désactivé');

		return $eSubscription;

	}

	/** Les produits que le formulaire de souscription propose. */
	private function offered(\structure\Structure $eStructureAmap, Contract $eContract): array {

		$eSubscription = SubscriptionLib::getNew($eContract);
		SubscriptionLib::prepareCreate($eSubscription, $eStructureAmap);

		$products = $eSubscription['cContractProductOffered']->getColumnCollection('product')->getIds();
		sort($products);

		return $products;

	}

	/** Ce que le contrat laisse prendre : dans les contrats à rejoindre, le refus d'une souscription, celui d'une place, les places à proposer. */
	private function joinable(\structure\Structure $eStructureAmap, Contract $eContract): array {

		$eContract = ContractLib::getById($eContract['id'], Contract::getSelection());

		return [
			SubscriptionLib::getSubscribableByAmap($eStructureAmap)->offsetExists($eContract['id']),
			SubscriptionLib::getRefusal($eContract),
			$eContract->getOfferClosed(),
			array_sum(array_column(ContractWaitingLib::getPlacesToOffer($this->producer($eContract)), 'offerable'))
		];

	}

	/** Les souscriptions que le panneau de renouvellement écarte pour un produit désactivé, et celles qu'il reprend. */
	private function renewal(Contract $eContract): array {

		$action = $this->executePageAction('amap/contract:renew', ['id' => $eContract['id']], 'GET');
		$cSubscription = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cSubscriptionSource;

		return [
			SubscriptionLib::RENEWAL_DISABLED => $cSubscription->find(fn(Subscription $eSubscription) => $eSubscription['renewal'] === SubscriptionLib::RENEWAL_DISABLED)->count(),
			'ready' => $cSubscription->find(fn(Subscription $eSubscription) => $eSubscription['renewal'] === SubscriptionLib::RENEWAL_READY)->count()
		];

	}

	private function countSubscriptions(Contract $eContract): int {

		return Subscription::model()
			->whereContract($eContract)
			->count();

	}

	private function statusOf(Subscription $eSubscription): string {

		return Subscription::model()
			->select(['status'])
			->whereId($eSubscription)
			->get()['status'];

	}

	/** Le produit et les parts d'une formule, relus. */
	private function formulaTaken(Subscription $eSubscription): array {

		$eSubscription = SubscriptionLib::getById($eSubscription['id'], ['id', 'product', 'parts']);

		return [$eSubscription['product']['id'], (float)$eSubscription['parts']];

	}

	/** Par distribution, la quantité et le prix figé de ce produit dans la commande. */
	private function cellsOf(Subscription $eSubscription, \product\Product $eProduct): array {

		$cSubscriptionDistributionProduct = SubscriptionDistributionProduct::model()
			->select([
				'subscriptionDistribution' => ['distribution'],
				'number', 'unitPrice'
			])
			->whereProduct($eProduct)
			->whereSubscriptionDistribution('IN', SubscriptionDistribution::model()
				->select(['id'])
				->whereSubscription($eSubscription)
				->getCollection())
			->getCollection();

		$cells = [];

		foreach($cSubscriptionDistributionProduct as $eSubscriptionDistributionProduct) {
			$cells[$eSubscriptionDistributionProduct['subscriptionDistribution']['distribution']['id']] = [(float)$eSubscriptionDistributionProduct['number'], (float)$eSubscriptionDistributionProduct['unitPrice']];
		}

		ksort($cells);

		return $cells;

	}

}
