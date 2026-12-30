<?php
namespace amap;

/**
 * Le décor partagé par `DistributionShopOrder.t.php` et `ProducerRetireOrder.t.php` : la scène de
 * `SubscriptionFixtureTest`, la boutique collective de l'AMAP et la commande qu'un client y passe chez le
 * producteur.
 */
abstract class ShopOrderFixtureTest extends SaleCreatedFixtureTest {

	protected Contract $eContract;
	protected \product\Product $eProduct;
	protected \shop\Point $ePoint;
	protected \Collection $cDistribution;

	/** La saison de l'AMAP et sa boutique, où le producteur peut vendre. */
	protected function orderScene(): bool {

		if($this->assertFixtures() === FALSE) {
			return FALSE;
		}

		$this->connect(self::USER);

		[, $this->eContract, $this->eProduct, $this->ePoint, $this->cDistribution] = $this->scene();

		// Sans `build()`, qui vérifierait la forme de l'identité légale : la scène veut seulement un
		// producteur qui peut vendre.
		\structure\Structure::model()->update($this->getStructure($this->structureFirst), [
			'legalName' => 'zzTest '.$this->structureFirst,
			'legalCity' => 'Auch',
			'siret' => '00000000000000'
		]);

		$this->setClock($this->during($this->nth($this->cDistribution, 0)));

		return TRUE;

	}

	/**
	 * La commande que le client passe lui-même sur la boutique collective, un produit du producteur : la
	 * vente mère, tenue chez l'AMAP, et la vente fille chez le producteur.
	 *
	 * @return array{0: \selling\Sale, 1: \selling\Sale}
	 */
	protected function order(Distribution $eDistribution, \structure\Structure $eStructure = new \structure\Structure()): array {

		$this->connect($this->userProducer);

		$eStructureAmap = \structure\StructureLib::getById($this->amap);
		$eStructureSeller = \structure\StructureLib::getById($eStructure->empty() ? $this->structureFirst : $eStructure['id']);

		$eShop = \shop\ShopLib::getById($this->shop($eStructureAmap)['id']);
		$eShop['structure'] = $eStructureAmap;

		// Les participations sont mémoïsées par processus, celles d'un test précédent comprises
		\shop\ShareLib::clearCache($eShop);
		$eShop['cShare'] = \shop\ShareLib::getByShop($eShop);
		$eShop['cStructure'] = new \Collection([
			$eStructureAmap['id'] => $eStructureAmap,
			$eStructureSeller['id'] => $eStructureSeller
		]);

		$eDate = $this->shopDate($eDistribution);

		$eProduct = $this->product(6.0, $eStructureSeller);
		$eCatalog = $this->ownCatalog($eShop, $eStructureSeller);
		$eOffer = $this->offer($eCatalog, $eProduct, $eStructureSeller);
		$eOffer['product'] = $eProduct;

		\shop\DateLib::updateCatalog($eDate, $eCatalog, TRUE);

		$eSaleCreate = new \selling\Sale([
			'shop' => $eShop,
			'shopDate' => $eDate,
			'shopShared' => $eShop['shared'],
			'shopPoint' => new \shop\Point(),
			'type' => $eDate['type'],
			'basket' => [$eProduct['id'] => ['offer' => $eOffer, 'number' => 1.0]]
		]);
		$eSaleCreate['taxes'] = $eSaleCreate->getTaxesFromType();

		// L'auteur de la vente est le compte connecté : la commande d'un client est la sienne
		$this->connect($this->userEmployee);

		// Pendant la période de commande de cette date, hors de laquelle la boutique refuse
		$now = \Clock::datetime();
		$this->setClock($this->during($eDistribution));

		\shop\SaleLib::createForShop($eSaleCreate, $this->getUser($this->userEmployee), []);

		$this->setClock($now);

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->join(\selling\Item::model(), 'm1.id = m2.sale')
			->where('m2.product', $eProduct['id'])
			->get();

		$this->assertTrue($eSale['customer']['user']->is($eSale['createdBy']), 'le client a passé lui-même sa commande');

		return [$this->saleRead($eSale['sharedParent']), $eSale];

	}

	protected function saleRead(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale)
			->get();

	}

	/** Un adhérent engagé sur toute la saison, sans compte quand l'utilisateur est vide. */
	protected function member(string $firstName, \user\User $eUser, string $email): Subscription {

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);
		$eCustomer = $this->customer($eStructureAmap, $firstName, $eUser, $email);

		$this->connect($this->userProducer);

		return $this->engage($eStructureAmap, $this->eContract, $eCustomer, $this->eProduct, $this->ePoint, $this->cDistribution);

	}

	protected function shopDate(Distribution $eDistribution): \shop\Date {
		return \shop\DateLib::getById($eDistribution['shopDate']['id']);
	}

	/** Une heure après l'ouverture des commandes de la date. */
	protected function during(Distribution $eDistribution): string {
		return new \DateTimeImmutable($this->shopDate($eDistribution)['orderStartAt'])->modify('+1 hour')->format('Y-m-d H:i:s');
	}

	/** La feuille d'une date telle que la rend sa vue, chez le bureau ou chez un producteur. */
	protected function sheetOf(Distribution $eDistribution, Producer $eProducer = new Producer()): string {

		$this->connect($eProducer->empty() ? self::USER : $this->userProducer);

		// Les rattachements sont mémoïsés par processus, et la page relirait ceux d'une lecture précédente
		new \ReflectionProperty(ProducerLib::class, 'cProducerByProducer')->setValue(NULL, []);

		return $this->textOf($this->renderView(
			$eProducer->empty() ?
				'ferme/'.$this->amap.'/distributions/'.$eDistribution['id'].'/feuille' :
				'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille',
			'amap/sheet',
			'get'
		));

	}

	protected function textOf(string $html): string {
		return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES));
	}

}
?>
