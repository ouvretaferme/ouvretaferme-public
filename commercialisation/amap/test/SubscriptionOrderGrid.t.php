<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La grille d'une commande par date, telle que l'écran et ses scripts la lisent. Sous 768 px, chaque date y est un
 * bloc où une quantité n'a plus de colonne au-dessus d'elle : son produit doit être écrit devant.
 *
 * Ce qui s'y prouve :
 *
 * 1. chaque quantité est dans une cellule au nom de son produit, le total compris, le montant porte sa monnaie plutôt
 *    qu'un intitulé répété à chaque date, et le tableau est celui que le téléphone range en blocs ;
 * 2. chaque rangée remplit toutes les colonnes, celle d'une date annulée comprise, dont le jour s'écrit comme les autres ;
 * 3. « Recopier la première date partout » remplit chaque date ouverte, produit par produit, et le compte des
 *    dates commandées suit ;
 * 4. sur une commande déjà écrite, la recopie part de la première date encore ouverte, et le compte des dates à venir
 *    suit ;
 * 5. « Continuer » compte des dates et non des quantités : deux produits commandés le même jour ne font pas deux dates.
 *
 * Lancement : dev/test package=amap file=SubscriptionOrderGrid
 */
class SubscriptionOrderGridTest extends SubscriptionFixtureTest {

	use \util\ScreenNodeFixture;

	/** Le frère d'avant, que le bouton de la recopie lit et que l'écran simulé ne porte pas. */
	const string PREVIOUS = '
		Object.defineProperty(Element.prototype, "previousElementSibling", {get() {
			return this.parentNode.nodes.slice(0, this.parentNode.nodes.indexOf(this)).findLast(node => node instanceof Element) ?? null;
		}});
	';

	public function testEachQuantityIsNamedAfterItsProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, , $cDistribution] = $this->scene(3);
		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$names = [$eProduct['id'] => $eProduct['name'], $eProductSecond['id'] => $eProductSecond['name']];

		$table = $this->grid($this->subscribeForm($eStructureAmap, $eContract, FALSE));

		$this->assertTrue($table->classList->contains('util-table-cross'), 'le téléphone ne range pas la grille en un bloc par date');

		foreach($cDistribution as $eDistribution) {
			foreach($names as $productId => $name) {

				$field = $table->querySelector('input[name="number['.$eDistribution['id'].'_'.$productId.']"]');

				$this->assertEquals($name, $field?->closest('td')->getAttribute('data-label'), 'une quantité ne porte pas le nom de son produit');

			}
		}

		$total = $table->querySelector('#'.SubscriptionUi::getOrderTotalId(NULL));

		$this->assertEquals([NULL, ...array_values($names), NULL], $this->labels($total), 'le total ne nomme pas ce qu\'il compte');

		foreach($table->querySelectorAll('tbody > tr:not(#'.SubscriptionUi::getOrderTotalId(NULL).') > .amap-subscription-amount') as $cell) {
			$this->assertEquals([NULL, "0,00\u{a0}€"], [$cell->getAttribute('data-label'), trim($cell->textContent)], 'le montant d\'une date ne se lit pas seul');
		}

	}

	public function testACanceledDateFillsItsRow(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution, $eProduct] = $this->ordered();

		$eDistribution = $this->nth($cDistribution, 1);

		$this->connect(self::USER);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']], 'notify' => '0']), 'témoin : la distribution ne s\'annule pas');

		$this->connect($this->userProducer);

		$table = $this->grid($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE));

		$widths = [];

		foreach($table->querySelectorAll('tr') as $row) {

			$width = 0;

			foreach($row->querySelectorAll('th, td') as $cell) {
				$width += (int)($cell->getAttribute('colspan') ?? 1);
			}

			$widths[] = $width;

		}

		$this->assertEquals([4], array_values(array_unique($widths)), 'une rangée ne remplit pas les colonnes de la grille');

		$withdrawn = $table->querySelector('.amap-subscription-withdrawn')?->closest('tr');

		if($this->assertDecorPresent($withdrawn !== NULL, 'la rangée de la date annulée') === FALSE) {
			return;
		}

		$date = $this->getDeliveryDate($eDistribution);

		$this->assertEquals(
			\util\DateUi::getDayNameShort((int)date('N', strtotime($date))).' '.\util\DateUi::numeric($date, \util\DateUi::DAY_MONTH),
			trim($withdrawn->querySelector('td')->textContent),
			'le jour de la date annulée ne s\'écrit pas comme les autres'
		);

	}

	public function testTheRecopyFillsEveryDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract] = $this->scene(3);
		$this->orderByDate($eStructureAmap, $eContract);

		$this->assertEquals([['2', '5', '2', '5', '2', '5'], '3'], $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['form' => new SubscriptionUi()->getOrderFigures(3, 3).$this->subscribeForm($eStructureAmap, $eContract, FALSE)],
			[],
			self::PREVIOUS.'
				open(screens.form);

				const fields = [...document.querySelectorAll(".amap-subscription-grid input")];

				type(fields[0], "2");
				type(fields[1], "5");
				click(get(".amap-subscription-grid-copy"));

				return [fields.map(field => field.value), get("#subscription-figure-kept").textContent];
			'
		), 'la recopie ne remplit pas chaque date, ou le compte des dates commandées ne la suit pas');

	}

	public function testTheRecopyStartsFromTheFirstOpenDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->ordered();

		// La vente de la première date naît : elle se ferme, et sa quantité se lit sans champ
		SaleLib::createByDistribution($this->producer($eSubscription['contract']), $this->nth($cDistribution, 0));

		$this->assertEquals([['1', '', '1', ''], 1], $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['record' => '<span id="subscription-upcoming"></span>'.$this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE)],
			[],
			self::PREVIOUS.'
				open(screens.record);

				const before = parseInt(get("#subscription-order").dataset.upcoming);

				click(get(".amap-subscription-grid-copy"));

				return [
					[...document.querySelectorAll(".amap-subscription-grid input")].map(field => field.value ?? ""),
					parseInt(get("#subscription-upcoming").textContent) - before
				];
			'
		), 'la recopie ne part pas de la première date ouverte, ou le compte des dates à venir ne la suit pas');

	}

	public function testContinueCountsDatesAndNotQuantities(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract] = $this->scene(3);
		$this->orderByDate($eStructureAmap, $eContract);

		$document = \Dom\HTMLDocument::createFromString($this->subscribeForm($eStructureAmap, $eContract, TRUE), LIBXML_NOERROR);
		$order = $document->querySelector('[data-order-min="2"]');

		if($this->assertDecorPresent($order !== NULL, 'la grille de l\'inscription, à deux dates au moins') === FALSE) {
			return;
		}

		$this->assertEquals([0, ['Subscription::dates.minimum'], 1], $this->playScreen(
			['main/main/static/js/onboarding.js', 'commercialisation/amap/static/js/subscription.js', 'commercialisation/amap/static/js/subscriptionSteps.js'],
			['order' => '<section class="onboarding-step is-current">'.$document->saveHtml($order).'</section>'],
			[],
			'
				open(screens.order);

				// Seule la marche ouverte est à l\'écran : elle ne se rejoue pas, son compte seul est lu
				const steps = vm.runInContext("AmapSubscriptionSteps", context);
				const onboarding = vm.runInContext("MainOnboarding", context);
				const alert = vm.runInContext("Lime.Alert", context);

				let advanced = 0;
				const errors = [];

				onboarding.next = () => advanced++;
				alert.showErrors = (form, list) => errors.push(...list.map(error => error[0]));

				steps.root = {
					qs: selector => selector.includes(":invalid") ? null : document.body.qs(selector),
					qsa: (selector, callback) => document.body.qsa(selector, callback)
				};

				const fields = [...document.querySelectorAll(".amap-subscription-grid input")];

				type(fields[0], "2");
				type(fields[1], "5");
				steps.next();

				const refused = advanced;

				type(fields[2], "1");
				steps.next();

				return [refused, errors, advanced];
			'
		), '« Continuer » ne compte pas les dates commandées');

	}

	/**
	 * Une commande signée sur trois dates : la première et la deuxième commandent le premier produit, la troisième rien.
	 *
	 * @return array{0: Subscription, 1: \Collection, 2: \product\Product}
	 */
	private function ordered(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(3);
		[, $eCustomer] = $this->orderByDate($eStructureAmap, $eContract);

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, [
			$this->nth($cDistribution, 0)['id'].'_'.$eProduct['id'] => '2',
			$this->nth($cDistribution, 1)['id'].'_'.$eProduct['id'] => '1'
		]);

		return [$eSubscription, $cDistribution, $eProduct];

	}

	private function grid(string $html): \Dom\Element {
		return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('table.amap-subscription-grid');
	}

	/** Le nom que chaque cellule d'une rangée écrit devant sa valeur, NULL pour celle qui n'en a pas. */
	private function labels(\Dom\Element $row): array {
		return array_map(fn(\Dom\Element $cell) => $cell->getAttribute('data-label'), iterator_to_array($row->querySelectorAll('td'), FALSE));
	}

}
?>
