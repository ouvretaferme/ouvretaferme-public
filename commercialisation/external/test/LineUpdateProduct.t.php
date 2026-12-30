<?php
namespace external;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Modifier une ligne » enregistre la ligne et son produit d'un même envoi, et le tableau des lignes les range par état.
 *
 * Le corps de chaque envoi est celui du formulaire que la page rend, où le cas ne change que ce que la personne change :
 * le produit montré reste à la ligne dont le libellé, le numéro ou l'unité change, même s'il n'était que suggéré, un
 * produit changé ne fige pas la TVA calculée au taux de l'ancien, un produit vidé, désactivé, vendu dans une autre unité
 * ou d'une autre structure est refusé sans rien écrire. Le registre s'écrit après la transaction du geste.
 *
 * Lancement : dev/test package=external file=LineUpdateProduct
 */
class LineUpdateProductTest extends ImportFixtureTest {

	use \structure\PageReplayFixture;

	const string EMAIL_OBSERVER = 'decor.f1.observateur@example.org';

	private bool $hasVat;

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		// Le décor déclare la structure assujettie (`FixtureLib::DECOR`), ce que la dev peut ne plus être : posé sur le mémo
		// des réglages, sans écrire en base, et rendu en fin de méthode
		$this->hasVat = $this->eStructure->conf()['hasVat'];
		$this->eStructure->conf()['hasVat'] = TRUE;

	}

	public function tearDown(): void {

		$this->eStructure->conf()['hasVat'] = $this->hasVat;

		parent::tearDown();

	}

	// Trois lignes au kilo, 10,55 €, 12,00 € et 12,50 €, sans TVA imprimée
	private function createTicket(): Document {
		return $this->createDocument(self::ARTICLES_WITHOUT_VAT, self::HEADER_WITHOUT_VAT, 1, FALSE);
	}

	// Une commande d'un professionnel d'une ligne au montant lu, qui se vend dans l'unité de son produit
	private function createOrder(string $label, string $unit = 'kg'): Document {

		return $this->readDocument([
			'type' => 'commande',
			'date_livraison' => '2026-10-15',
			'total' => NULL,
			'tva' => NULL,
			'especes' => NULL,
			'hors_especes' => NULL,
		], [
			['unite' => $unit, 'quantite' => 10] + $this->getArticle($label, 20.00, 5.5),
		], pdf: TRUE, eCustomer: $this->createCustomer(\selling\Customer::PRO, NULL));

	}

	private function getLine(Document $eDocument, string $label): Line {
		return LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === $label, limit: 1);
	}

	/** Ce que la base porte de chaque ligne du document, dans l'ordre du document. */
	private function describeLines(Document $eDocument): array {

		return LineLib::getByDocument($eDocument)->makeArray(fn(Line $eLine) => [
			$eLine['label'], $eLine['product']->empty() ? NULL : $eLine['product']['id'], $eLine['free'], $eLine['amountIncludingVat'], $eLine['vatDeduced']
		]);

	}

	private function replay(string $name, string $method, Line $eLine, array $input = [], \user\User $eUser = new \user\User()): \Throwable {

		return $this->replayPage('external/line', $name, $method, $eUser->empty() ? $this->getAdmin() : $eUser, $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eLine['id'],
		]);

	}

	/** Les champs que le navigateur envoie du formulaire de la ligne, dans leur forme de `$_POST`. */
	private function readForm(Line $eLine): array {

		$thrown = $this->replay('update', 'GET', $eLine);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('update : '.$this->describeThrown($thrown));
		}

		$eLineShown = $this->getElementReplayed();
		$panel = new LineUi()->update($eLineShown);

		$fields = [];

		foreach($this->parse($panel->body)->querySelectorAll('input[name], select[name]') as $node) {

			$value = ($node->localName === 'select') ?
				($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value') :
				$node->getAttribute('value');

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value ?? '');

		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

	private function parse(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
	}

	private function save(Line $eLine, array $input): void {

		$thrown = $this->replay('doUpdate', 'POST', $eLine, $input);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la ligne s\'enregistre : '.$this->describeThrown($thrown));

	}

	public function testASuggestionLeftAsShownIsNotAssociated(): void {

		$eProduct = $this->createProduct('Carotte');

		$eDocument = $this->createTicket();
		$eLine = $this->getLine($eDocument, 'Carotte Conservation');

		$input = $this->readForm($eLine);

		$this->assertEquals([(string)$eProduct['id'], '0.55'], [$input['product'], $input['vatAmount']], 'le formulaire montre le produit suggéré, et la TVA à son taux');

		$this->save($eLine, ['quantity' => '3'] + $input);

		$eLine = $this->getLine($eDocument, 'Carotte Conservation');

		$this->assertEquals(3.0, $eLine['quantity']);
		$this->assertEquals([TRUE, FALSE, TRUE], [$eLine['product']->empty(), $eLine['free'], $eLine['vatDeduced']], 'la suggestion reste une suggestion, la TVA reste calculée');

	}

	/**
	 * Le produit suggéré que le formulaire montre est celui de la ligne corrigée, même quand le nouveau libellé ou le
	 * nouveau numéro en ferait suggérer un autre.
	 */
	public function testTheSuggestionShownIsKeptByACorrectedLine(): void {

		$eProduct = $this->createProduct('Carotte');
		$eProductOther = $this->createProduct('Panais');

		// Le numéro 26 désigne le panais, comme après l'import d'un ticket qui l'y associe
		$cLine = $this->associate($this->createTicket(), ['Chou Fleur' => $eProductOther]);
		MappingLib::saveByLines($cLine->find(fn(Line $eLine) => $eLine['number'] === '26'));

		foreach([
			'le libellé' => ['label' => 'Panais en vrac'],
			'le numéro' => ['number' => '26'],
		] as $message => $changes) {

			$eDocument = $this->createTicket();
			$eLine = $this->getLine($eDocument, 'Carotte Conservation');

			$input = $changes + $this->readForm($eLine);

			$this->assertEquals((string)$eProduct['id'], $input['product'], 'prémisse : le formulaire montre la carotte');

			$this->save($eLine, $input);

			$this->assertEquals([$input['label'], $eProduct['id'], FALSE, 10.55, TRUE], $this->describeLines($eDocument)[0], $message.' change, la ligne garde le produit montré');

			// Le témoin : sans ce produit, la ligne corrigée se verrait suggérer l'autre
			$this->associate($eDocument, [$input['label'] => new \product\Product()]);

			$eLineControlled = LineLib::getControlled(\structure\StructureLib::getById($this->eStructure['id']), $eDocument, $this->getLine($eDocument, $input['label']));
			$this->assertEquals($eProductOther['id'], $eLineControlled['eProductShown']['id'], $message.' désigne un autre produit');

		}

	}

	/** Une ligne au kilo qui passe à la pièce ne garde pas le produit suggéré au kilo, que rien ne permettrait de vendre. */
	public function testTheSuggestionShownFollowsTheUnit(): void {

		$eProduct = $this->createProduct('Carotte');
		$eProductPiece = $this->createProduct('Salade', 'one');

		$unit = (string)$eProductPiece['unit']['id'];

		foreach([
			[['unit' => $unit], NULL, NULL, 'un produit au kilo ne va pas à une ligne à la pièce'],
			[['unit' => $unit, 'label' => 'Salade batavia'], NULL, $eProductPiece['id'], 'la ligne à la pièce se voit suggérer le produit à la pièce'],
			[['unit' => ''], $eProduct['id'], $eProduct['id'], 'une ligne sans unité prend un produit au kilo'],
		] as [$changes, $product, $productShown, $message]) {

			$eDocument = $this->createTicket();
			$eLine = $this->getLine($eDocument, 'Carotte Conservation');

			$input = $this->readForm($eLine);

			$this->assertEquals([(string)$eProduct['id'], (string)$eLine['unit']['id']], [$input['product'], $input['unit']], 'prémisse : le formulaire montre la carotte, au kilo');

			$this->save($eLine, $changes + $input);

			$eLine = $this->getLine($eDocument, $changes['label'] ?? 'Carotte Conservation');

			$this->assertEquals($changes['unit'], $eLine['unit']->empty() ? '' : (string)$eLine['unit']['id'], 'l\'unité est enregistrée');

			$eLineControlled = LineLib::getControlled(\structure\StructureLib::getById($this->eStructure['id']), $eDocument, $eLine);

			$this->assertEquals(
				[$product, FALSE, $productShown],
				[$eLine['product']->empty() ? NULL : $eLine['product']['id'], $eLine['free'], $eLineControlled['eProductShown']->empty() ? NULL : $eLineControlled['eProductShown']['id']],
				$message
			);

		}

	}

	/** Une commande se vend dans l'unité du produit : le produit montré reste, et un produit déjà associé garde son prix et sa quantité. */
	public function testAnOrderKeepsItsProductAndWhatIsEntered(): void {

		$eProduct = $this->createProduct('Laitue');
		$eUnitPiece = \product\UnitLib::getOneByStructure($this->eStructure, 'one');

		$eDocument = $this->createOrder('Laitue batavia');
		$eLine = $this->getLine($eDocument, 'Laitue batavia');

		$input = $this->readForm($eLine);

		$this->assertEquals([(string)$eProduct['id'], TRUE], [$input['product'], $eLine['product']->empty()], 'prémisse : la laitue est suggérée');

		$this->save($eLine, ['unit' => (string)$eUnitPiece['id']] + $input);

		$eLine = $this->getLine($eDocument, 'Laitue batavia');
		$this->assertEquals([$eUnitPiece['id'], $eProduct['id']], [$eLine['unit']['id'], $eLine['product']['id'] ?? NULL], 'le produit au kilo reste à la ligne à la pièce');

		$eLine->merge(['unitPrice' => 2.5, 'quantitySale' => 4.2]);
		LineLib::updateSale($eLine, new \product\Product());

		$this->save($eLine, ['label' => 'Laitue rouge'] + $this->readForm($this->getLine($eDocument, 'Laitue batavia')));

		$eLine = $this->getLine($eDocument, 'Laitue rouge');
		$this->assertEquals([$eProduct['id'], 2.5, 4.2], [$eLine['product']['id'], $eLine['unitPrice'], $eLine['quantitySale']], 'un libellé corrigé ne perd ni le prix ni la quantité saisis');

	}

	/** Un produit choisi puis effacé, sur une ligne à qui rien n'est suggéré : elle se corrige et reste sans produit. */
	public function testALineWithoutProductIsCorrected(): void {

		$this->createProduct('Carotte');

		$eDocument = $this->createTicket();
		$linesInitial = $this->describeLines($eDocument);

		$eLine = $this->getLine($eDocument, 'Fraises');
		$input = $this->readForm($eLine);

		$this->assertFalse(array_key_exists('product', $input), 'prémisse : le formulaire ne montre aucun produit');

		$this->save($eLine, ['label' => 'Fraises en vrac', 'product' => ''] + $input);

		$this->assertEquals([$linesInitial[0], $linesInitial[1], ['Fraises en vrac', NULL, FALSE, 12.50, TRUE]], $this->describeLines($eDocument));

	}

	/** Le champ laissé vide n'envoie aucun produit : celui qu'un collègue a associé depuis l'ouverture du formulaire reste. */
	public function testAProductAssociatedMeanwhileIsKept(): void {

		$eProduct = $this->createProduct('Panais');

		$eDocument = $this->createTicket();
		$eLine = $this->getLine($eDocument, 'Fraises');

		$input = $this->readForm($eLine);

		$this->assertFalse(array_key_exists('product', $input), 'prémisse : le formulaire ne montre aucun produit');

		$this->associate($eDocument, ['Fraises' => $eProduct]);

		$this->save($eLine, ['quantity' => '4'] + $input);

		$eLine = $this->getLine($eDocument, 'Fraises');

		$this->assertEquals([4.0, $eProduct['id'], FALSE], [$eLine['quantity'], $eLine['product']['id'] ?? NULL, $eLine['free']]);

	}

	public function testAnotherProductIsSavedWithTheLine(): void {

		$this->createProduct('Carotte');
		$eProductOther = $this->createProduct('Panais', vat: 4);

		$eDocument = $this->createTicket();
		$linesInitial = $this->describeLines($eDocument);

		$eLine = $this->getLine($eDocument, 'Carotte Conservation');

		$this->save($eLine, ['label' => 'Panais en vrac', 'product' => (string)$eProductOther['id']] + $this->readForm($eLine));

		$this->assertEquals(
			[['Panais en vrac', $eProductOther['id'], FALSE, 10.55, TRUE], $linesInitial[1], $linesInitial[2]],
			$this->describeLines($eDocument),
			'la ligne et son produit, sans toucher aux autres lignes'
		);

		// 10,55 € au taux de 20 % : la TVA montrée au taux de l'ancien produit ne s'est pas figée
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$eLineControlled = LineLib::getControlled($eStructure, $eDocument, $this->getLine($eDocument, 'Panais en vrac'));

		$this->assertEquals([1.76, $eProductOther['id']], [$eLineControlled['vatAmount'], $eLineControlled['eProductShown']['id']], 'la TVA suit le nouveau produit');

	}

	public function testWithoutProductIsSavedWithTheLine(): void {

		$eProduct = $this->createProduct('Panais');

		$eDocument = $this->createTicket();
		$this->associate($eDocument, ['Fraises' => $eProduct]);

		$linesInitial = $this->describeLines($eDocument);
		$eLine = $this->getLine($eDocument, 'Fraises');

		$this->assertEquals($eProduct['id'], $eLine['product']['id'], 'prémisse : la ligne a un produit');

		$this->save($eLine, ['label' => 'Fraises en barquette', 'free' => '1'] + $this->readForm($eLine));

		$this->assertEquals([$linesInitial[0], $linesInitial[1], ['Fraises en barquette', NULL, TRUE, 12.50, TRUE]], $this->describeLines($eDocument));

		// Une ligne sans produit que l'on associe ne l'est plus
		$eLine = $this->getLine($eDocument, 'Fraises en barquette');

		$this->save($eLine, ['product' => (string)$eProduct['id']] + $this->readForm($eLine));

		$this->assertEquals(['Fraises en barquette', $eProduct['id'], FALSE, 12.50, TRUE], $this->describeLines($eDocument)[2]);

	}

	public function testRefusesAProductTheLineCannotTake(): void {

		$eProduct = $this->createProduct('Panais');
		$eProductPiece = $this->createProduct('Salade', 'one');

		// Le même produit, passé à une autre structure
		$eProductOther = $this->createProduct('Panais primeur');
		\product\Product::model()->update($eProductOther, ['structure' => \structure\StructureLib::getById(\structure\FixtureLib::F2)]);

		$eProductInactive = $this->createProduct('Panais ancien');
		\product\Product::model()->update($eProductInactive, ['status' => \product\Product::INACTIVE]);

		$eDocument = $this->createTicket();
		$this->associate($eDocument, ['Fraises' => $eProduct]);

		$linesInitial = $this->describeLines($eDocument);
		$eLine = $this->getLine($eDocument, 'Fraises');

		$input = ['label' => 'Fraises en barquette'] + $this->readForm($eLine);

		foreach([
			['', 'Line::product.check', 'le produit vidé'],
			[(string)$eProductPiece['id'], 'Line::product.unit', 'un produit vendu à la pièce'],
			[(string)$eProductInactive['id'], 'Line::product.check', 'un produit désactivé'],
			[(string)$eProductOther['id'], 'Line::product.check', 'le produit d\'une autre structure'],
		] as [$product, $refusal, $message]) {

			$thrown = $this->replay('doUpdate', 'POST', $eLine, ['product' => $product] + $input);

			$this->assertEquals([$refusal], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), $message.' est refusé');
			$this->assertEquals($linesInitial, $this->describeLines($eDocument), $message.' ne laisse rien écrire, libellé compris');

		}

		$this->save($eLine, $input);

		$this->assertEquals('Fraises en barquette', $this->describeLines($eDocument)[2][0], 'le même envoi passe avec son produit');

	}

	/** Les ventes de la structure se consultent sans s'écrire : l'observateur n'enregistre ni la ligne ni son produit. */
	public function testRefusesAnObserver(): void {

		$eUser = \user\UserLib::getByEmail(self::EMAIL_OBSERVER);

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::EMAIL_OBSERVER.' de F1') === FALSE) {
			return;
		}

		$eProduct = $this->createProduct('Panais');

		$eDocument = $this->createTicket();
		$linesInitial = $this->describeLines($eDocument);
		$eLine = $this->getLine($eDocument, 'Fraises');

		$input = ['label' => 'Fraises en barquette', 'product' => (string)$eProduct['id']] + $this->readForm($eLine);

		$thrown = $this->replay('doUpdate', 'POST', $eLine, $input, $eUser);

		$this->assertTrue($thrown instanceof \NotAllowedAction, $this->describeThrown($thrown));
		$this->assertTrue(str_contains($this->getRefusedText($thrown) ?? '', 'canSelling'), 'refusé par son droit sur les ventes : '.$this->describeThrown($thrown));
		$this->assertEquals($linesInitial, $this->describeLines($eDocument));

		$this->save($eLine, $input);

		$this->assertEquals(['Fraises en barquette', $eProduct['id'], FALSE, 12.50, TRUE], $this->describeLines($eDocument)[2], 'le même envoi passe pour qui tient les ventes');

	}

	/**
	 * Le registre se tient hors de la transaction du geste (`ExternalRegisterLib::synchronizeDocument()`) : un interblocage y
	 * est avalé, alors que MySQL aurait défait la ligne avec lui. Il se lit donc après la dernière écriture de la ligne, son
	 * association comprise.
	 */
	public function testTheRegisterFollowsTheWholeCorrection(): void {

		$eProduct = $this->createProduct('Panais');

		$eDocument = $this->createTicket();

		$this->assertFalse($this->isCorrected($eDocument), 'prémisse : la ligne est celle que la lecture a rendue');

		$eLine = $this->getLine($eDocument, 'Fraises');
		$eLine['label'] = 'Fraises en barquette';
		$eLine['product'] = $eProduct;
		$eLine['vatAmount'] = NULL; // Ce que le formulaire reposte pour une ligne sans taux

		$queries = \Database::capture(fn() => LineLib::updateAssociated($eLine, 'product'));

		$this->assertEquals(['Fraises en barquette', $eProduct['id'], FALSE, 12.50, TRUE], $this->describeLines($eDocument)[2]);
		$this->assertTrue($this->isCorrected($eDocument), 'le registre dit la ligne corrigée');

		$isOn = fn(string $query, \ModuleModel $m): bool => str_contains($query, '`'.$m->getTable().'`');

		$ranksLine = array_keys(array_filter($queries, fn(string $query) => (str_starts_with($query, 'UPDATE') and $isOn($query, Line::model()))));
		$rankRegister = $this->findQuery($queries, fn(string $query) => $isOn($query, \selling\ExternalRegister::model()));

		$this->assertEquals(2, count($ranksLine), 'témoin : la ligne corrigée, puis son produit');
		$this->assertTrue($rankRegister !== NULL and $rankRegister > max($ranksLine), 'le registre ne se lit qu\'ensuite');

	}

	private function isCorrected(Document $eDocument): bool {

		return \selling\ExternalRegister::model()
			->select(['corrected'])
			->whereStructure($this->eStructure)
			->whereDocument($eDocument['id'])
			->get()['corrected']->value(\selling\ExternalRegister::LINES);

	}

	/** Un import fait entre la lecture de la page et l'écriture : le refus se dit une fois, et rien ne s'écrit. */
	public function testRefusesOnceAnImportedDocument(): void {

		$eProduct = $this->createProduct('Panais');

		$eDocument = $this->createTicket();
		$linesInitial = $this->describeLines($eDocument);

		$eLine = $this->getLine($eDocument, 'Fraises');
		$eLine['label'] = 'Fraises en barquette';
		$eLine['product'] = $eProduct;

		Document::model()->update($eDocument, ['status' => Document::IMPORTED]);

		$fw = new \FailWatch();

		LineLib::updateAssociated($eLine, 'product');

		$this->assertEquals(['Document::status'], array_column($fw->get(), 1));
		$this->assertEquals($linesInitial, $this->describeLines($eDocument));

	}

	/**
	 * Les lignes sous le titre de leur état, dans l'ordre où elles se traitent. `ExternalLine.arrange()` lit ces titres pour
	 * ranger une ligne qui change d'état : chacun est là, même sans ligne.
	 */
	public function testLinesAreRankedByState(): void {

		$this->createProduct('Carotte');
		$eProduct = $this->createProduct('Panais');
		$eProductPiece = $this->createProduct('Salade', 'one');

		$eDocument = $this->createDocument([
			['1', 'Carotte Conservation', 2.500, 'kg', 10.55, NULL, [1]],
			['2', 'Article du verger', 1.000, 'kg', 2.00, NULL, [1]],
			['3', 'Fraises', 1.000, 'kg', 12.50, NULL, [1]],
			['4', 'Chou Fleur', 2.000, 'kg', 12.00, NULL, [1]],
			['5', 'Bouquet', 1.000, 'kg', 3.00, NULL, [1]],
		], ['total' => 40.05] + self::HEADER_WITHOUT_VAT, 1, FALSE);

		$this->associate($eDocument, ['Bouquet' => $eProduct, 'Fraises' => $eProduct, 'Chou Fleur' => $eProductPiece]);

		$eDocument['customer'] = \selling\CustomerLib::getById($eDocument['customer']);

		DocumentLib::fillRead($eDocument, \structure\StructureLib::getById($this->eStructure['id']), LineLib::getByDocument($eDocument));

		$labels = $eDocument['cLine']->makeArray(fn(Line $eLine) => [$eLine['label'], $eLine['id']]);
		$labels = array_column($labels, 0, 1);

		$ranks = [];

		foreach($this->parse(new LineUi()->getTable($eDocument))->querySelectorAll('[data-external-title], [data-external-row]') as $node) {

			if($node->hasAttribute('data-external-title')) {
				preg_match('/\d+/', $node->textContent, $count);
				$ranks[$node->getAttribute('data-external-title')] = [(int)$count[0], []];
			} else {
				$ranks[$node->getAttribute('data-external-group')][1][] = $labels[$node->getAttribute('data-external-row')];
				$this->assertEquals(array_key_last($ranks), $node->getAttribute('data-external-group'), 'la ligne suit le titre de son état');
			}

		}

		$this->assertEquals([
			'error' => [1, ['Chou Fleur']],
			'todo' => [1, ['Article du verger']],
			'quantityMissing' => [0, []],
			'suggested' => [1, ['Carotte Conservation']],
			'done' => [2, ['Fraises', 'Bouquet']],
			'deducted' => [0, []],
		], $ranks);

	}

	/**
	 * La quantité saisie dans « Vente » complète la ligne de la commande : la réponse remplace ses cellules et lui donne son
	 * nouvel état. Le navigateur refuse d'un bloc une réponse dont un `outerHtml` n'est pas fait d'un seul nœud
	 * (`Element.prototype.renderOuter()`), et un rang de tableau hors du sien n'en est pas un.
	 */
	public function testAQuantityEnteredMovesTheLine(): void {

		$eProduct = $this->createProduct('Laitue');

		$eDocument = $this->createOrder('Batavia', 'pcs');
		$this->associate($eDocument, ['Batavia' => $eProduct]);

		$eLine = $this->getLine($eDocument, 'Batavia');

		$thrown = $this->replay('doUpdateQuantity', 'POST', $eLine, ['quantitySale' => '4.2']);

		if($this->assertDecorPresent($thrown instanceof \ViewAction, 'la quantité s\'enregistre : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals(4.2, $this->getLine($eDocument, 'Batavia')['quantitySale']);

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($this->getView('external/line', 'doUpdateQuantity'), $data, NULL);

		$instructions = [];
		$outer = 0;

		// Une instruction de script n'a pas de sélecteur
		foreach(array_filter($output['__instructions'], fn(array $instruction) => count($instruction) === 3) as [, $selector, $list]) {

			foreach($list as [$method, $arguments]) {

				$instructions[$selector][$method] = $arguments;

				if($method === 'outerHtml') {
					$this->assertEquals(1, $this->parse($arguments[0])->body->childNodes->length, $selector.' se remplace par un seul nœud');
					$outer++;
				}

			}

		}

		$this->assertTrue($outer > 0, 'témoin : la réponse remplace des blocs');

		$row = $instructions['[data-external-row="'.$eLine['id'].'"]'];

		$this->assertEquals(['data-external-group', 'done'], $row['setAttribute']);
		$this->assertTrue(str_starts_with($row['innerHtml'][0], '<td'), 'les cellules du rang, sans le rang');

	}

}
?>
