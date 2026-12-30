<?php
namespace product;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * « Modifier le stock », joué par ses pages : le formulaire s'ouvre sur le stock du moment, et une quantité laissée telle
 * quelle n'est pas une saisie. Le corps envoyé est celui du formulaire rendu, où le cas change ce que la personne touche,
 * et une vente s'enregistre entre l'ouverture et l'envoi. Le panneau se lit par sa vue, tel que le téléphone le montre.
 *
 * L'API, qui n'envoie pas de stock d'ouverture, est dans `StockApi`. Le rendu se juge dans Chrome.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=product file=StockUpdatePage
 */
class StockUpdatePageTest extends \catalog\CatalogFixtureTest {

	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	public function setUp(): void {
		parent::setUp();
		$this->setAdminOnline();
	}

	/** Un commentaire seul, après une vente de 2 passée sous le formulaire ouvert : elle reste comptée. */
	public function testACommentAloneKeepsTheSaleMadeSinceTheOpening(): void {

		$eProduct = $this->createStocked(10.0);
		$form = $this->openForm($eProduct);

		StockLib::decrement($this->reload($eProduct), 2.0);

		$this->send(['comment' => 'Chambre froide'] + $form);

		$this->assertState($eProduct, 8.0, ['quantity' => 0.0, 'balance' => 8.0, 'comment' => 'Chambre froide']);

	}

	/** Retapé à l'identique, le chiffre d'ouverture vaut un champ laissé tel quel : rien ne dit à la page qu'il l'a été. */
	public function testTheOpeningFigureRetypedKeepsTheSaleToo(): void {

		$eProduct = $this->createStocked(10.0);
		$form = $this->openForm($eProduct);

		StockLib::decrement($this->reload($eProduct), 2.0);

		$this->send(['quantity' => '10.00'] + $form);

		$this->assertState($eProduct, 8.0, ['quantity' => 0.0, 'balance' => 8.0, 'comment' => NULL]);

	}

	/** Le champ ne s'ouvre plus vide : sans y toucher, un stock connu ne devient pas illimité. */
	public function testACommentAloneKeepsAKnownStock(): void {

		$eProduct = $this->createStocked(10.0);

		$this->send(['comment' => 'Recompté'] + $this->openForm($eProduct));

		$this->assertState($eProduct, 10.0, ['quantity' => 0.0, 'balance' => 10.0, 'comment' => 'Recompté']);

	}

	/** Le producteur qui recompte sans rien changer a fait son inventaire : sa liste ne lui en réclame plus un. */
	public function testAnUntouchedFieldIsAnInventory(): void {

		$eProduct = $this->createStocked(10.0);

		// Sans build() ni Lib : la date d'un stock est celle de sa dernière écriture, que le produit ne laisse pas choisir
		$this->assertEquals(1, Product::model()->update($eProduct, ['stockUpdatedAt' => date('Y-m-d H:i:s', \Clock::shift('10 days ago'))]), 'le stock est daté');
		$this->assertTrue($this->reload($eProduct)['stockExpired'], 'dix jours après, l\'alarme est là');

		$this->send($this->openForm($eProduct));

		$this->assertFalse($this->reload($eProduct)['stockExpired'], 'l\'alarme est éteinte');

	}

	/** Les quatre décimales que porte une quantité, et le zéro, qui se lit comme un champ vide si l'on n'y prend garde. */
	public function testAnUntouchedFieldKeepsEveryDecimalAndZero(): void {

		foreach([0.3333, 1157.75, 0.0] as $stock) {

			$eProduct = $this->createStocked($stock);
			$form = $this->openForm($eProduct);

			StockLib::increment($this->reload($eProduct), 3.0);

			$this->send($form);

			$this->assertState($eProduct, round($stock + 3.0, 4), ['quantity' => 0.0, 'balance' => round($stock + 3.0, 4), 'comment' => NULL]);

		}

	}

	/** Vider le champ est le geste qui rend un stock illimité, vente entre-temps ou non. */
	public function testAClearedFieldMakesTheStockUnlimited(): void {

		$eProduct = $this->createStocked(10.0);
		$form = $this->openForm($eProduct);

		StockLib::decrement($this->reload($eProduct), 2.0);

		$this->send(['quantity' => ''] + $form);

		$this->assertState($eProduct, NULL, ['quantity' => NULL, 'balance' => NULL, 'comment' => NULL]);

	}

	/** Un stock illimité s'ouvre sur un champ vide, qu'un commentaire seul laisse illimité. */
	public function testAnUnlimitedStockStaysUnlimited(): void {

		$eProduct = $this->createStocked(NULL);
		$form = $this->openForm($eProduct);

		$this->assertEquals(['', ''], [$form['opening'], $form['quantity']], 'le champ s\'ouvre vide');

		$this->send(['comment' => 'Toujours illimité'] + $form);

		$this->assertState($eProduct, NULL, ['quantity' => NULL, 'balance' => NULL, 'comment' => 'Toujours illimité']);

	}

	/** Zéro saisi sur un stock illimité est une quantité, et non l'absence de saisie. */
	public function testZeroEndsAnUnlimitedStock(): void {

		$eProduct = $this->createStocked(NULL);

		$this->send(['quantity' => '0'] + $this->openForm($eProduct));

		$this->assertState($eProduct, 0.0, ['quantity' => NULL, 'balance' => 0.0, 'comment' => NULL]);

	}

	/** Une quantité changée est un inventaire : elle devient le stock, quoi qu'il se soit vendu depuis l'ouverture. */
	public function testAChangedQuantityIsTheNewStock(): void {

		$eProduct = $this->createStocked(10.0);
		$form = $this->openForm($eProduct);

		StockLib::decrement($this->reload($eProduct), 2.0);

		$this->send(['quantity' => '7.5'] + $form);

		$this->assertState($eProduct, 7.5, ['quantity' => -0.5, 'balance' => 7.5, 'comment' => NULL]);

	}

	/** Un formulaire ouvert avant la mise en ligne n'envoie pas de stock d'ouverture : sa quantité s'écrit, vide comprise. */
	public function testAFormWithoutOpeningWritesItsQuantity(): void {

		foreach(['10' => 10.0, '' => NULL] as $quantity => $expected) {

			$eProduct = $this->createStocked(10.0);
			$form = $this->openForm($eProduct);
			unset($form['opening']);

			StockLib::decrement($this->reload($eProduct), 2.0);

			$this->send(['quantity' => (string)$quantity] + $form);

			$this->assertState($eProduct, $expected, ['quantity' => ($expected === NULL) ? NULL : 2.0, 'balance' => $expected, 'comment' => NULL]);

		}

	}

	/** Le moins et le plus ajoutent et retirent toujours une quantité, sans jamais la prendre pour un stock d'ouverture. */
	public function testPlusAndMinusStillMoveTheStock(): void {

		foreach(['+' => 12.0, '-' => 8.0] as $sign => $expected) {

			$eProduct = $this->createStocked(10.0);

			$this->send(['id' => (string)$eProduct['id'], 'sign' => $sign, 'quantity' => '2', 'comment' => '']);

			$this->assertState($eProduct, $expected, ['quantity' => $expected - 10.0, 'balance' => $expected, 'comment' => NULL]);

		}

	}

	/** Ce que la tuile « Vendu aujourd'hui » compte : ce produit seul, ce jour seul, et une vente confirmée au moins. */
	public function testSoldTodayCountsThisProductAndThisDay(): void {

		$eProduct = $this->createStocked(50.0);
		$eProductOther = $this->createStocked(50.0);
		$yesterday = date('Y-m-d', \Clock::shift('yesterday'));

		$this->assertEquals(0.0, $this->getSold($eProduct), 'rien n\'est vendu');

		$this->createItem($this->createSale(), $eProduct, 3.0);
		$this->createItem($this->createSale(), $eProduct, 1.5);
		$this->createItem($this->createSale(), $eProductOther, 20.0);
		$this->createItem($this->createSale(properties: ['deliveredAt' => $yesterday]), $eProduct, 7.0);
		$this->createItem($this->createSale(properties: ['preparationStatus' => \selling\Sale::DRAFT]), $eProduct, 11.0);

		$this->assertEquals(4.5, $this->getSold($eProduct));
		$this->assertEquals(20.0, $this->getSold($eProductOther));

	}

	/** La version publique n'a pas la commercialisation : le panneau s'y ouvre, sans rien compter. */
	public function testNothingIsCountedWithoutTheCommercialisation(): void {

		$eProduct = $this->createStocked(50.0);
		$this->createItem($this->createSale(), $eProduct, 3.0);

		$apps = \Lime::getApps();
		\Lime::setApps(array_values(array_diff($apps, ['commercialisation'])));

		try {
			$sold = StockLib::getSoldToday($eProduct);
			$figures = $this->readFigures($eProduct);
		} finally {
			\Lime::setApps($apps);
		}

		$this->assertEquals([NULL, 3.0], [$sold, StockLib::getSoldToday($eProduct)], 'sans la commercialisation, puis avec elle');
		$this->assertEquals([NULL, '3 kg'], [$figures['Vendu aujourd\'hui'], $this->readFigures($eProduct)['Vendu aujourd\'hui']], 'ce que le panneau en dit');

	}

	/** Le panneau dit au téléphone ce qui s'est vendu dans la journée, et n'annonce pas une vente nulle. */
	public function testTheSalesOfTheDayShowOnlyWhenThereAreSome(): void {

		$eProduct = $this->createStocked(50.0);

		$figures = ['aucune' => $this->readFigures($eProduct)];

		$this->createItem($this->createSale(), $eProduct, 3.0);
		$this->createItem($this->createSale(), $eProduct, 1.5);

		$figures['des ventes'] = $this->readFigures($eProduct);

		$this->assertEquals([
			'aucune' => ['Stock actuel' => '50 kg', 'Vendu aujourd\'hui' => NULL],
			'des ventes' => ['Stock actuel' => '50 kg', 'Vendu aujourd\'hui' => '4,5 kg'],
		], $figures);

	}

	/** L'évolution dit, du plus récent au plus ancien, le stock où chaque mouvement a mené, puis de combien il l'a changé. */
	public function testTheHistorySaysTheStockThenWhatChangedIt(): void {

		$eProduct = $this->createStocked(9757.0);

		StockLib::increment($this->reload($eProduct), 0.25, new Stock(['comment' => 'Retour du marché']));
		StockLib::decrement($this->reload($eProduct), 34.5);

		$this->send(['comment' => 'Chambre froide'] + $this->openForm($eProduct));
		$this->send(['quantity' => ''] + $this->openForm($eProduct));

		$document = $this->openPanel($eProduct);

		$movements = array_map(
			fn($row) => array_slice(array_map($this->getPhoneText(...), iterator_to_array($row->children)), 1, 3),
			iterator_to_array($document->querySelectorAll('tbody tr'))
		);

		$this->assertEquals([
			['Illimité', '', ''],
			['9 722,75', '', 'Chambre froide'],
			['9 722,75', '-34,5', ''],
			['9 757,25', '+0,25', 'Retour du marché'],
			['9 757', '', ''],
		], $movements, 'le stock, la variation et le commentaire de chaque mouvement');
		$this->assertTrue(str_contains($this->getPhoneText($document->querySelector('thead')), 'Stock kg'), 'l\'unité, dite une fois pour tous');

	}

	/** Un produit dont le suivi est ouvert, au stock donné. */
	private function createStocked(?float $stock): Product {

		$eProduct = $this->createProduct('Stock '.uniqid());

		StockLib::enable($eProduct);

		if($stock !== NULL) {
			StockLib::set($eProduct, $stock);
		}

		return $this->reload($eProduct);

	}

	private function reload(Product $eProduct): Product {
		return ProductLib::getById($eProduct['id']);
	}

	/** Ce que la page prépare du panneau, et la quantité vendue qu'elle y lit. */
	private function open(Product $eProduct): \stdClass {

		$thrown = $this->replayPage('product/stock', 'update', 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), ['id' => (string)$eProduct['id']]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('Le panneau ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	/** Le panneau que la vue rend de ce que la page a préparé, tel que le téléphone le montre. */
	private function openPanel(Product $eProduct): \Dom\HTMLDocument {

		$data = $this->open($eProduct);
		$view = $this->getView('product/stock', 'update');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

		// La vue rend un panneau sans rien imprimer, et renderReplayed() ne garde que ce qui s'imprime
		return $this->getPhoneDocument(new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template)->body);

	}

	/** La quantité que le panneau écrit sous chacun de ses deux intitulés : NULL s'il ne montre pas l'intitulé, vide s'il le montre sans quantité. */
	private function readFigures(Product $eProduct): array {

		$text = $this->getPhoneText($this->openPanel($eProduct)->querySelector('body'));
		$figures = [];

		foreach(['Stock actuel', 'Vendu aujourd\'hui'] as $label) {
			$figures[$label] = preg_match('/'.$label.'( ?[0-9 ,]+ kg)?/u', $text, $match) ? trim($match[1] ?? '') : NULL;
		}

		return $figures;

	}

	private function getSold(Product $eProduct): ?float {
		return $this->open($eProduct)->sold;
	}

	/** Ce que le navigateur enverrait du formulaire ouvert, sans rien y toucher. */
	private function openForm(Product $eProduct): array {

		$fields = [];

		foreach($this->openPanel($eProduct)->querySelectorAll('form input[name], form textarea[name]') as $field) {
			$fields[$field->getAttribute('name')] = ($field->localName === 'textarea') ? $field->textContent : (string)$field->getAttribute('value');
		}

		$this->assertEquals(['comment', 'id', 'opening', 'quantity'], $this->getSortedKeys($fields), 'les champs du formulaire');

		return $fields;

	}

	private function getSortedKeys(array $fields): array {

		ksort($fields);

		return array_keys($fields);

	}

	private function send(array $input): void {

		$thrown = $this->replayPage('product/stock', 'doUpdate', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), $input);

		$this->assertTrue($thrown instanceof \ReloadAction, 'l\'envoi est accepté : '.$this->describeThrown($thrown));

	}

	/** Le stock du produit et son dernier mouvement, tels que la base les porte. */
	private function assertState(Product $eProduct, ?float $stock, array $movement): void {

		$eStock = Stock::model()
			->select(['quantity', 'balance', 'comment'])
			->whereProduct($eProduct)
			->sort(['id' => SORT_DESC])
			->get();

		if($this->assertDecorPresent($eStock->notEmpty(), 'un mouvement de ce produit') === FALSE) {
			return;
		}

		$this->assertEquals([$stock, $movement], [$this->reload($eProduct)['stock'], $eStock->extracts(['quantity', 'balance', 'comment'])], 'le stock et son dernier mouvement');

	}

}
?>
