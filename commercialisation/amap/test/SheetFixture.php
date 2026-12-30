<?php
namespace amap;

/**
 * La feuille de distribution telle que la page la rend et telle qu'un geste la réécrit, pour les classes qui
 * l'éprouvent. À employer sur `SubscriptionFixtureTest`.
 */
trait SheetFixture {

	/**
	 * Le second producteur du décor, sur une autre structure, qui tient toute la saison avec un contrat
	 * ouvert et sa formule, sans que personne n'y ait souscrit : `[producteur, contrat, formule]`.
	 */
	private function producerSecond(\structure\Structure $eStructureAmap, \Collection $cDistribution): array {

		$this->connect(self::USER);

		$eStructureSecond = $this->getStructure($this->structureSecond);
		$eProducerSecond = $this->link($this->structureSecond);

		$distributions = [];

		foreach($cDistribution as $eDistribution) {
			$distributions[] = $eDistribution;
		}

		$this->hold($eProducerSecond, $cDistribution, ...$distributions);

		$eContractSecond = $this->contract(
			$eProducerSecond,
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, $cDistribution->count() - 1))
		);

		$eCatalog = $this->ownCatalog($this->shop($eStructureAmap), $eStructureSecond);
		$eProductSecond = $this->product(4.5, $eStructureSecond);

		$this->offer($eCatalog, $eProductSecond, $eStructureSecond);
		$this->line($eContractSecond, $eProductSecond, $eCatalog);
		$this->open($eContractSecond);

		return [$eProducerSecond, $eContractSecond, $eProductSecond];

	}

	/**
	 * Le partage d'une souscription, à partir de cette date. Sans `build()`, comme dans
	 * `RemindDistributionTest` : il vérifierait que le second est une fiche de l'AMAP qui n'est pas le
	 * titulaire, ce que le décor pose déjà, et la désignation s'éprouve par sa route dans
	 * `SubscriptionSecondPickupTest`.
	 */
	private function share(Subscription $eSubscription, \selling\Customer $eCustomerSecond, string $secondPickup, Distribution $eDistributionFrom): void {

		$eSubscription['customerSecond'] = $eCustomerSecond;
		$eSubscription['secondPickup'] = $secondPickup;
		$eSubscription['secondFrom'] = $this->getDeliveryDate($eDistributionFrom);

		SubscriptionLib::update($eSubscription, ['customerSecond', 'secondPickup', 'secondFrom']);

	}

	private function sheetPath(Producer $eProducer, Distribution $eDistribution, string $origin): string {

		return ($origin === 'amap')
			? 'ferme/'.$eProducer['amap']['id'].'/distributions/'.$eDistribution['id'].'/feuille'
			: 'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille';

	}

	/** Ce que poste un geste de la feuille : les `post-*` du rang (`SheetUi::getPost()`). */
	private function input(Producer $eProducer, Distribution $eDistribution, Subscription $eSubscription, string $origin): array {

		return [
			'id' => ($origin === 'amap') ? $eProducer['amap']['id'] : $eProducer['producer']['id'],
			'origin' => $origin,
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id'],
			'subscription' => $eSubscription['id']
		];

	}

	/**
	 * La feuille rendue par sa vue. Les rattachements sont mémoïsés par processus
	 * (`ProducerLib::getMemorizedByProducer()`) : sans remise à zéro, la page relirait ceux d'une lecture
	 * précédente.
	 */
	private function sheetHtml(string $path): string {

		new \ReflectionProperty(ProducerLib::class, 'cProducerByProducer')->setValue(NULL, []);

		return $this->renderView($path, 'amap/sheet', 'get');

	}

	/** Ce que ces cellules contiennent sur la feuille rechargée, par sélecteur. */
	private function reloadCells(Producer $eProducer, Distribution $eDistribution, string $origin, array $selectors): array {

		$document = \Dom\HTMLDocument::createFromString($this->sheetHtml($this->sheetPath($eProducer, $eDistribution, $origin)), LIBXML_NOERROR);
		$cells = [];

		foreach($selectors as $selector) {
			$cells[$selector] = $document->querySelector($selector)?->innerHTML;
		}

		return $cells;

	}

	/** Ce que la réponse d'un geste écrit dans chaque cellule, par sélecteur, lu par le même analyseur que la feuille. */
	private function renderedCells(array $instructions): array {

		$cells = [];

		foreach($instructions as [$selector, $method, $html]) {
			$this->assertEquals('innerHtml', $method, 'la réponse remplace un rang au lieu d\'écrire dans sa cellule');
			$cells[$selector] = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div id="cell">'.$html.'</div>', LIBXML_NOERROR)->querySelector('#cell')->innerHTML;
		}

		return $cells;

	}

	/**
	 * Les instructions de la réponse d'un geste, chacune ramenée à son sélecteur, ou `js`, son geste et
	 * son premier argument.
	 */
	private function render(\ViewAction $action, string $name = 'doRows'): array {

		$view = $this->getView('amap/sheet', $name);
		$template = new \AjaxTemplate();
		$template->setData(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		return array_map(fn(array $instruction) => match($instruction[0]) {
			'js' => ['js', $instruction[1][0][0], $instruction[1][0][1][0] ?? NULL],
			default => [$instruction[1] ?? NULL, $instruction[2][0][0] ?? NULL, $instruction[2][0][1][0] ?? NULL]
		}, $template->formatInstructions());

	}

	/** Les ventes des deux dates, créées puis livrées, relues avec leur prix. */
	private function deliveredSales(Producer $eProducer, Distribution ...$distributions): array {

		$sales = [];

		foreach($distributions as $eDistribution) {

			SaleLib::createByDistribution($eProducer, $eDistribution);

			$eSale = \selling\Sale::model()
				->select(['id', 'priceIncludingVat'])
				->whereShopDate($eDistribution['shopDate'])
				->get();

			$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

			$sales[] = $eSale;

		}

		return $sales;

	}

	/** La cellule du compte des émargés au point de retrait de cette date, celle d'un producteur quand il est donné. */
	private function collectedId(Distribution $eDistribution, Producer $eProducer = new Producer()): string {

		$eDate = \shop\Date::model()
			->select('points')
			->whereId(DistributionLib::getById($eDistribution['id'])['shopDate'])
			->get();

		return 'amap-sheet-collected-'.$eDate['points'][0].($eProducer->empty() ? '' : '-'.$eProducer['id']);

	}

}
?>
