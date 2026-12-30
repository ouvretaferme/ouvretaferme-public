<?php
namespace amap;

/**
 * La quantité d'une formule de panier de saison va jusqu'à la souscription, puis jusqu'à la vente.
 *
 * Une formule « POMME × 2 » à 3,50 € le kilo vaut 7,00 € la distribution : c'est ce que le contrat
 * annonce (`ContractProductLib::fillAmounts()`). La souscription retenait 1 × 3,50 €, et la
 * préparation du producteur un seul kilo (glaçon AMAP, souscriptions 190022 et 190026 en dev).
 *
 * Ce qui s'y prouve :
 * 1. une part d'une formule « × 2 » s'engage sur 2 unités du produit au prix du produit, et la
 *    vente de la distribution porte ces 2 unités ;
 * 2. le nombre de parts multiplie la quantité de la formule, et une formule qui laisse sa quantité à
 *    l'adhérent prend celle qu'il saisit ;
 * 3. la reconduction reprend le nombre de parts, et non la quantité de produit qu'il donnait ;
 * 4. un changement de formule prend les parts enregistrées, jamais déduites de la quantité, et la
 *    quantité de la nouvelle formule ;
 * 5. une quantité changée sur le contrat après la souscription ne change ni la souscription ni sa
 *    vente, qui gardent la quantité figée ;
 * 6. le formulaire annonce le prix d'une part, les écrans de la souscription le prix de la
 *    distribution, quantité comprise, et la formule telle que le producteur l'a créée, suivie des
 *    parts quand il y en a plusieurs ;
 * 7. le nombre se dit d'un seul mot pour tout le contrat : en parts quand chaque formule porte sa
 *    quantité, en quantité sinon ;
 * 8. chez un producteur assujetti, le changement de formule refuse une formule sans taux de TVA, et
 *    le refus demande le taux au producteur, qui le règle, et aux autres de le prévenir ;
 * 9. une formule qui laisse sa quantité à l'adhérent annonce le prix de l'unité, dans la liste des
 *    contrats ouverts et dans le formulaire, seule ou à côté d'une autre.
 *
 * Lancement : dev/test package=amap file=SubscriptionFormulaQuantity
 */
class SubscriptionFormulaQuantityTest extends SubscriptionFixtureTest {

	public function testOnePartOfAFormulaEngagesItsQuantity(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution);

		$eSubscription = SubscriptionLib::getById($eSubscription['id'], ['unitPrice', 'number']);

		$this->assertEquals(2.0, (float)$eSubscription['number'], 'une part d\'une formule « × 2 » ne s\'engage pas sur 2 unités du produit');
		$this->assertEquals(3.5, (float)$eSubscription['unitPrice'], 'le prix figé n\'est pas celui du produit');

		$eDistribution = $this->nth($cDistribution, 0);

		SaleLib::createByDistribution($this->producer($eContract), $eDistribution);

		$cItem = \selling\Item::model()
			->select(['number', 'unitPrice'])
			->whereShopDate($eDistribution['shopDate'])
			->whereProduct($eProductApple)
			->getCollection();

		$this->assertEquals(1, $cItem->count(), 'la distribution n\'a pas de ligne de vente pour la formule');
		$this->assertEquals(2.0, (float)$cItem->first()['number'], 'la vente ne porte pas les 2 unités de la formule');
		$this->assertEquals(3.5, (float)$cItem->first()['unitPrice'], 'la vente ne porte pas le prix du produit');

	}

	public function testThePartsMultiplyTheQuantityOfTheFormula(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);
		$eProductFree = $this->formulaOf($eContract, 4.0, NULL);

		// Lou saisit une quantité et demie, que seule une formule au poids admet.
		$this->weigh($eProductFree);

		$input = $this->post($eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution->getIds());
		$input['number'] = '3';

		$eSubscriptionApple = $this->subscribe($eStructureAmap, $eContract, $input);

		$input = $this->post($eContract, $this->customer($eStructureAmap, 'Lou'), $eProductFree, $ePoint, $cDistribution->getIds());
		$input['number'] = '1.5';

		$eSubscriptionFree = $this->subscribe($eStructureAmap, $eContract, $input);

		$eSubscriptionApple = SubscriptionLib::getById($eSubscriptionApple['id'], ['number', 'parts']);
		$eSubscriptionFree = SubscriptionLib::getById($eSubscriptionFree['id'], ['number', 'parts']);

		$this->assertEquals(6.0, $eSubscriptionApple['number'], 'trois parts d\'une formule « × 2 » ne font pas 6 unités');
		$this->assertEquals(3.0, $eSubscriptionApple['parts'], 'la souscription ne garde pas les trois parts choisies');
		$this->assertEquals(1.5, $eSubscriptionFree['number'], 'une formule sans quantité ne prend pas celle que l\'adhérent saisit');
		$this->assertEquals(1.5, $eSubscriptionFree['parts'], 'une formule sans quantité ne garde pas la quantité saisie comme parts');

	}

	public function testARenewalTakesThePartsAndNotTheQuantity(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContractFrom, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContractFrom, 3.5, 2.0);

		$this->engage($eStructureAmap, $eContractFrom, $this->customer($eStructureAmap, 'Noé', email: 'zzrenew.noe@example.org'), $eProductApple, $ePoint, $cDistribution);

		$eProducer = $this->producer($eContractFrom);

		$eContractTo = $this->contract(
			$eProducer,
			$this->getDeliveryDate($this->nth($cDistribution, 1)),
			$this->getDeliveryDate($this->nth($cDistribution, $cDistribution->count() - 1))
		);

		$this->line($eContractTo, $eProductApple, ContractProductLib::getByContract($eContractFrom)->first()['catalog'], 2.0);
		$this->open($eContractTo);

		$eContractTo = ContractLib::getByProducerAndId($eProducer, $eContractTo['id']);

		$cSubscriptionFrom = SubscriptionLib::getRenewal($eContractFrom, SubscriptionLib::getNewForRenewal($eContractTo));

		$this->assertEquals([SubscriptionLib::RENEWAL_READY], array_values(array_unique($cSubscriptionFrom->getColumn('renewal'))), 'la souscription de la source n\'est pas reconductible, la suite ne prouverait rien');

		SubscriptionLib::renew($cSubscriptionFrom, $cSubscriptionFrom->getIds());

		$cSubscriptionTo = Subscription::model()
			->select(['number', 'parts'])
			->whereContract($eContractTo)
			->getCollection();

		$this->assertEquals(1, $cSubscriptionTo->count(), 'la reconduction n\'a pas créé le brouillon');
		$this->assertEquals(1.0, $cSubscriptionTo->first()['parts'], 'la reconduction ne reprend pas les parts de la source');
		$this->assertEquals(2.0, $cSubscriptionTo->first()['number'], 'la reconduction a multiplié une seconde fois la quantité de la formule');

	}

	public function testAFormulaChangeKeepsTheParts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);
		$eProductPear = $this->formulaOf($eContract, 2.0, 3.0);

		$input = $this->post($eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution->getIds());
		$input['number'] = '2';

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $input);

		// Le producteur passe la formule de × 2 à × 3 : une division de la quantité figée (4) par la
		// quantité du jour rendrait 1,33 part au lieu de 2.
		$this->quantityOf($eContract, $eProductApple, 3.0);

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		// Ce que la route pose avant l'action (`cContractProduct`, les places), que `update()` lit.
		SubscriptionLib::prepareUpdate($eSubscriptionRead);

		// Ce que poste le panneau : la formule choisie et les parts, préremplies avec celles enregistrées.
		// Sans `build()` : ses étapes jugent la formule sur les lignes que la route pose, et ce test
		// éprouve le calcul de la quantité, pas ce refus.
		$eSubscriptionRead['product'] = $eProductPear;
		$eSubscriptionRead['number'] = $eSubscriptionRead['parts'];

		SubscriptionLib::update($eSubscriptionRead, ['product', 'number']);

		$eSubscriptionAfter = SubscriptionLib::getById($eSubscription['id'], ['unitPrice', 'number', 'parts']);

		$this->assertEquals(2.0, $eSubscriptionAfter['parts'], 'le changement de formule n\'a pas gardé les parts enregistrées');
		$this->assertEquals(6.0, $eSubscriptionAfter['number'], 'deux parts d\'une formule « × 3 » ne font pas 6 unités après le changement');
		$this->assertEquals(2.0, $eSubscriptionAfter['unitPrice'], 'le prix n\'a pas suivi la nouvelle formule');

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());
		SubscriptionLib::prepareUpdate($eSubscriptionRead);
		$eSubscriptionRead['product'] = $eProductApple;

		SubscriptionLib::update($eSubscriptionRead, ['product']);

		$this->assertEquals(6.0, SubscriptionLib::getById($eSubscription['id'], ['number'])['number'], 'sans parts postées, le changement de formule ne reprend pas les parts enregistrées');

	}

	/**
	 * Chez un producteur assujetti, le panneau « Changer de formule » refuse une formule sans taux de
	 * TVA, comme la souscription la refuse : chaque panier deviendrait une ligne de vente sans taux.
	 */
	public function testAFormulaChangeRefusesAProductWithoutVatRate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);
		$eProductPear = $this->formulaOf($eContract, 2.0, 3.0);

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution->getIds()));

		$eStructureProducer = \structure\StructureLib::getById($eProductPear['structure']['id']);

		// `conf()` rend l'instance partagée du processus : elle se remet en place pour les cas suivants
		$hasVat = $this->inStructure($eStructureProducer, fn() => $eStructureProducer->conf()['hasVat']);
		$this->inStructure($eStructureProducer, fn() => $eStructureProducer->conf()['hasVat'] = TRUE);

		try {

			$fw = new \FailWatch();

			$this->changeFormula($eSubscription, $eProductPear);

			$this->assertFalse($fw->has('Subscription::product.vat'), 'le changement de formule refuse une formule dont le taux est renseigné');

			// Sans `build()` : le produit passe au taux inconnu que la fiche produit permet de garder, et
			// c'est la souscription qui doit le refuser
			$this->inStructure($eProductPear['structure'], fn() => \product\Product::model()->update($eProductPear, ['vat' => \product\ProductSetting::VAT_UNKNOWN]));

			$fw = new \FailWatch();

			$this->changeFormula($eSubscription, $eProductPear);

			$this->assertTrue($fw->has('Subscription::product.vat'), 'le changement de formule accepte une formule sans taux de TVA');

			// Seul qui administre la structure productrice règle le taux. Le message se compose pour la
			// personne en ligne, donc le même refus se relit sous chaque compte.
			$ask = 'Vous ne pouvez pas souscrire ce produit pour le moment, prévenez le producteur.';

			$this->connect(self::USER);
			$this->assertEquals([['Subscription::product.vat', $ask, 'product']], $fw->format(), 'le bureau ne lit pas qui prévenir');

			$this->connect($this->userEmployee);
			$this->assertEquals([['Subscription::product.vat', $ask, 'product']], $fw->format(), 'un adhérent ne lit pas qui prévenir');

			// Un salarié de la structure productrice la lit sans l'administrer : il ne règle pas le taux.
			\structure\MemberLib::create(new \structure\Member([
				'user' => $this->getUser($this->userEmployee),
				'structure' => $eStructureProducer,
				'role' => \structure\RoleLib::getByStructure($eStructureProducer, withAdmin: FALSE)->find(fn(\structure\Role $eRole) => $eRole['name'] === 'Salarié')->first(),
				'status' => \structure\Member::IN
			]));

			$this->connect($this->userEmployee);

			$this->assertTrue($eStructureProducer->canRead(), 'témoin : le salarié ne lit pas la structure productrice');
			$this->assertEquals([['Subscription::product.vat', $ask, 'product']], $fw->format(), 'un salarié sans gestion lit un geste qu\'il ne peut pas faire');

			$this->connect($this->userProducer);
			$this->assertEquals([['Subscription::product.vat', 'Indiquez le taux de TVA de ce produit pour pouvoir le souscrire.', 'product']], $fw->format(), 'le producteur ne lit pas le taux à indiquer');

		} finally {
			$this->inStructure($eStructureProducer, fn() => $eStructureProducer->conf()['hasVat'] = $hasVat);
		}

	}

	/**
	 * Le producteur retire le taux de la formule pendant que le panneau est ouvert : la vente déjà faite
	 * se relit au moment d'écrire, et ses lignes refaites n'auraient plus de taux.
	 */
	public function testARateRemovedBeforeTheWriteRefusesTheFormulaChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$this->connect(self::USER);

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);
		$eProductPear = $this->formulaOf($eContract, 2.0, 3.0);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution);

		SaleLib::createByDistribution($this->producer($eContract), $this->nth($cDistribution, 0));

		$this->connect(self::USER);

		$eStructureProducer = \structure\StructureLib::getById($eProductPear['structure']['id']);

		$hasVat = $this->inStructure($eStructureProducer, fn() => $eStructureProducer->conf()['hasVat']);
		$this->inStructure($eStructureProducer, fn() => $eStructureProducer->conf()['hasVat'] = TRUE);

		try {

			$fw = new \FailWatch();

			$eSubscriptionRead = $this->changeFormula($eSubscription, $eProductPear);

			$this->assertTrue($fw->ok(), 'témoin : la formule est refusée avant le retrait de son taux : '.json_encode($fw->get()));

			$this->inStructure($eProductPear['structure'], fn() => \product\Product::model()->update($eProductPear, ['vat' => \product\ProductSetting::VAT_UNKNOWN]));

			$refusal = NULL;

			try {
				SubscriptionLib::update($eSubscriptionRead, ['product', 'number']);
			} catch(\FailAction $e) {
				$refusal = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e)->format();
			}

			$this->assertEquals([['Subscription::product.vat', 'Vous ne pouvez pas souscrire ce produit pour le moment, prévenez le producteur.', 'product']], $refusal, 'le changement de formule refait les lignes d\'une vente sans taux de TVA');
			$this->assertEquals($eProductApple['id'], SubscriptionLib::getById($eSubscription['id'], ['product'])['product']['id'], 'le refus a changé la formule');

		} finally {
			$this->inStructure($eStructureProducer, fn() => $eStructureProducer->conf()['hasVat'] = $hasVat);
		}

	}

	/** Ce que construit la route du panneau « Changer de formule », sur l'élément que `prepareUpdate()` prépare. */
	private function changeFormula(Subscription $eSubscription, \product\Product $eProduct): Subscription {

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		SubscriptionLib::prepareUpdate($eSubscriptionRead);

		$eSubscriptionRead->build(['product', 'number'], ['product' => $eProduct['id'], 'number' => '1'], new \PropertyList('update'));

		return $eSubscriptionRead;

	}

	public function testAQuantityChangedOnTheContractLeavesTheSubscription(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);

		$input = $this->post($eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution->getIds());
		$input['number'] = '2';

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $input);

		SubscriptionLib::sign($eSubscription, $this->consent());

		$this->quantityOf($eContract, $eProductApple, 3.0);

		$eSubscriptionAfter = SubscriptionLib::getById($eSubscription['id'], ['number', 'parts']);

		$this->assertEquals(4.0, $eSubscriptionAfter['number'], 'la quantité figée à la souscription a suivi celle que le contrat porte depuis');
		$this->assertEquals(2.0, $eSubscriptionAfter['parts'], 'les parts ont suivi la quantité que le contrat porte depuis');

		$eDistribution = $this->nth($cDistribution, 0);

		SaleLib::createByDistribution($this->producer($eContract), $eDistribution);

		$eItem = \selling\Item::model()
			->select(['number', 'unitPrice'])
			->whereShopDate($eDistribution['shopDate'])
			->whereProduct($eProductApple)
			->get();

		$this->assertEquals(4.0, (float)$eItem['number'], 'la vente ne porte pas les 4 unités figées à la souscription');
		$this->assertEquals(3.5, (float)$eItem['unitPrice'], 'la vente ne porte pas le prix figé à la souscription');

	}

	public function testTheScreensSayThePriceOfADistribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);

		$form = $this->subscribeForm($eStructureAmap, $eContract, TRUE);

		$this->assertEquals(7.0, SubscriptionLib::getProductsByContract($eContract)[$eProductApple['id']]['pricePartShown'], 'le choix de la formule n\'annonce pas le prix d\'une part, quantité comprise');
		$this->assertFalse(str_contains($form, 'data-price'), 'le formulaire porte un prix que le navigateur multiplierait, le montant se chiffrant au serveur (G10-15)');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution);

		// Les écrans de la souscription annoncent `amountDistribution` comme prix de la distribution :
		// la fiche, son en-tête, la carte de « Mes contrats », le panneau de signature et le document
		// d'engagement.
		$eSubscriptionAmounts = SubscriptionLib::getById($eSubscription['id'], ['unitPrice', 'number', 'paymentMode', 'invoicing', 'contract' => ['profile', 'absence', 'paymentMode', 'invoicing']]);

		SubscriptionLib::fillAmounts($eSubscriptionAmounts, $cDistribution->count(), 0);

		$this->assertEquals(7.0, round($eSubscriptionAmounts['amountDistribution'], 2), 'le prix de la distribution n\'est pas celui de la formule, quantité comprise');

		$input = $this->post($eContract, $this->customer($eStructureAmap, 'Lou'), $eProductApple, $ePoint, $cDistribution->getIds());
		$input['number'] = '3';

		$eSubscriptionThree = $this->subscribe($eStructureAmap, $eContract, $input);

		$cSubscription = new \Collection([
			SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()),
			SubscriptionLib::getById($eSubscriptionThree['id'], Subscription::getSelection())
		]);

		SubscriptionLib::fillContractProducts($cSubscription);

		$this->assertEquals([TRUE, 2.0, 1.0], $this->formulaEngaged($cSubscription[0], $eProductApple), 'une part n\'engage pas la formule du producteur');
		$this->assertEquals([TRUE, 2.0, 3.0], $this->formulaEngaged($cSubscription[1], $eProductApple), 'trois parts n\'engagent pas trois fois la formule du producteur');
		$this->assertEquals(7.0 * $cDistribution->count(), round($eSubscriptionAmounts['amount'], 2), 'le montant de la saison n\'est pas celui de la formule, quantité comprise');

	}

	/**
	 * Le défaut corrigé : « 2,35 € par distribution » pour un produit au kilo dont l'adhérent choisit la
	 * quantité, alors que sa distribution coûte 2,35 € fois cette quantité.
	 */
	public function testAFreeQuantityAnnouncesThePriceOfTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProductFree] = $this->scene(8, 2.35);

		$this->weigh($eProductFree);
		$this->quantityOf($eContract, $eProductFree, NULL);

		$this->customer($eStructureAmap, 'Lison', $this->getUser($this->userEmployee));

		$paths = [
			'la liste des contrats ouverts' => ltrim(SubscriptionUi::urlContracts($eStructureAmap), '/'),
			'le formulaire' => ltrim(SubscriptionUi::urlSubscribe($eStructureAmap, $eContract), '/')
		];

		$assertUnit = function(string $case) use($eContract, $eProductFree, $paths): array {

			$price = ContractProductUi::getPrice(SubscriptionLib::getProductsByContract($eContract)[$eProductFree['id']]);

			$this->assertEquals(\util\TextUi::money(2.35).\product\UnitUi::getBy('kg'), $price, 'témoin : '.$case.', la ligne du contrat n\'a pas le prix du kilo');

			$this->connect($this->userEmployee);
			$this->forgetSeed();

			$pages = array_map(fn(string $path) => $this->renderRoute($path), $paths);

			foreach($pages as $screen => $html) {
				$this->assertTrue(str_contains($html, $price), $case.', '.$screen.' tait le prix du kilo');
			}

			return $pages;

		};

		$assertUnit('seule');

		$this->connect(self::USER);

		$this->formulaOf($eContract, 3.5, 2.0);

		foreach($assertUnit('à côté d\'une autre') as $screen => $html) {
			$this->assertTrue(str_contains($html, \util\TextUi::money(7.0)), 'témoin : '.$screen.' tait le prix d\'une part de la formule à quantité fixée');
		}

	}

	/**
	 * Le nombre se dit d'un seul mot pour tout le contrat, quel que soit le produit coché (glaçon du
	 * 21/11) : en parts quand chaque produit porte sa quantité, en quantité sinon. Sans quantité à
	 * elle, la formule se nomme avec celle que l'adhérent a saisie (`SubscriptionUi::getFormula()`).
	 */
	public function testTheNumberSaysOneWordForTheContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		$eProductApple = $this->formulaOf($eContract, 3.5, 2.0);
		$eProductFree = $this->formulaOf($eContract, 2.0, NULL);

		$eSubscriptionApple = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductApple, $ePoint, $cDistribution);
		$eSubscriptionFree = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Lou'), $eProductFree, $ePoint, $cDistribution);

		$this->assertEquals([$eProductFree['id']], $this->productsWithoutQuantity($eSubscriptionApple), 'la souscription d\'un produit qui porte sa quantité ne lit pas la formule sans quantité du même contrat');
		$this->assertEquals([$eProductFree['id']], $this->productsWithoutQuantity($eSubscriptionFree), 'la souscription d\'une formule sans quantité ne lit pas les formules du contrat');

		$eSubscriptionFreeRead = SubscriptionLib::getById($eSubscriptionFree['id'], Subscription::getSelection());

		SubscriptionLib::fillContractProducts(new \Collection([$eSubscriptionFreeRead]));

		$this->assertEquals([TRUE, NULL, 1.0], [$eSubscriptionFreeRead['product']->is($eProductFree), $eSubscriptionFreeRead['eContractProduct']['number'], (float)$eSubscriptionFreeRead['number']], 'une formule sans quantité ne garde pas la quantité saisie');

		foreach(ContractProductLib::getByContract($eContract) as $eContractProduct) {
			$this->quantityOf($eContract, $eContractProduct['product'], 1.0);
		}

		$this->assertEquals([], $this->productsWithoutQuantity($eSubscriptionFree), 'un contrat dont chaque produit porte sa quantité garde une formule sans quantité');

	}

	/**
	 * Les produits sans quantité parmi les formules que le panneau « Changer de produit » lit, sur
	 * l'élément que sa route prépare (`prepareUpdate()`) : le nombre se dit en parts quand il n'y en a
	 * aucun (`SubscriptionUi::getNumberLabel()`).
	 *
	 * @return list<int>
	 */
	private function productsWithoutQuantity(Subscription $eSubscription): array {

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		SubscriptionLib::prepareUpdate($eSubscriptionRead);

		return array_values($eSubscriptionRead['cContractProduct']
			->find(fn(ContractProduct $eContractProduct) => $eContractProduct['number'] === NULL)
			->getColumnCollection('product')
			->getIds());

	}

	/** La formule d'une souscription : son produit, la quantité d'une part, et le nombre de parts. */
	private function formulaEngaged(Subscription $eSubscription, \product\Product $eProduct): array {
		return [$eSubscription['product']->is($eProduct), (float)$eSubscription['eContractProduct']['number'], (float)$eSubscription['parts']];
	}

	/** Le producteur change la quantité d'une formule du contrat, après les souscriptions. */
	private function quantityOf(Contract $eContract, \product\Product $eProduct, ?float $number): void {

		$eContractProduct = ContractProduct::model()
			->select(ContractProduct::getSelection())
			->whereContract($eContract)
			->whereProduct($eProduct)
			->get();

		$eContractProduct['number'] = $number;

		ContractProductLib::update($eContractProduct, ['number']);

	}

	/** Une formule de ce contrat, au prix et à la quantité donnés, dans le catalogue que le décor emploie. */
	private function formulaOf(Contract $eContract, float $price, ?float $number): \product\Product {

		$eCatalog = ContractProductLib::getByContract($eContract)->first()['catalog'];

		$eProduct = $this->product($price);

		$this->offer($eCatalog, $eProduct);
		$this->line($eContract, $eProduct, $eCatalog, $number);

		return $eProduct;

	}

}
?>
