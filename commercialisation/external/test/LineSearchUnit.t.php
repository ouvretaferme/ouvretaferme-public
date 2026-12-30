<?php
namespace external;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La recherche de produit d'une ligne montre les produits que leur seule unité écarte (R-16), après ceux qu'elle propose,
 * sous un intertitre et sans pouvoir être choisis. Un produit que le document ne reçoit pas reste absent, une commande
 * n'écarte aucun produit pour son unité, et le champ ouvert sans texte ne montre que la gamme proposée.
 *
 * Les produits du cas se cherchent par leur référence, comme dans le signalement : l'index plein texte de MySQL ne voit
 * pas les lignes que la transaction de la méthode n'a pas encore validées.
 *
 * Lancement : dev/test package=external file=LineSearchUnit
 */
class LineSearchUnitTest extends ImportFixtureTest {

	use \structure\PageReplayFixture;

	private string $reference;

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		$this->reference = 'ZU'.strtoupper(uniqid());

	}

	public function testOtherUnitFollowsTheProposed(): void {

		// Le produit au kilo est le premier par son nom : seul le rang des écartés le met après la botte
		$eProductKg = $this->createReferenced('Abricot du décor', 'kg', 'A');
		$eProductBunch = $this->createReferenced('Radis du décor', 'bunch', 'B');

		$eLine = $this->getLineByUnit($this->createDocument(settled: FALSE), 'one');

		$this->assertEquals([
			['value', $eProductBunch['id']],
			['title', NULL],
			['disabled', $eProductKg['id']],
			['link', NULL],
		], $this->search($eLine, $this->reference), 'la botte se choisit, le produit au kilo se montre sous l\'intertitre');

		$this->assertEquals([
			['title', NULL],
			['disabled', $eProductKg['id']],
			['link', NULL],
		], $this->search($eLine, $this->reference.'A'), 'le seul produit trouvé est au kilo');

		$this->assertEquals([
			['value', $eProductBunch['id']],
			['link', NULL],
		], $this->search($eLine, $this->reference.'B'), 'aucun produit écarté, aucun intertitre');

		$fw = new \FailWatch();

		$eLine->build(['product'], ['product' => $eProductKg['id']]);

		$this->assertEquals(['Line::product.unit'], array_column($fw->get(), 1), 'le produit au kilo posté reste refusé');

	}

	/** Une ligne au poids écarte aussi un produit sans unité, et l'unité du produit au kilo le propose. */
	public function testLineByWeight(): void {

		$eProductNone = $this->createReferenced('Abricot du décor', NULL, 'A');
		$eProductKg = $this->createReferenced('Radis du décor', 'kg', 'B');

		$this->assertEquals([
			['value', $eProductKg['id']],
			['title', NULL],
			['disabled', $eProductNone['id']],
			['link', NULL],
		], $this->search($this->getLineByUnit($this->createDocument(settled: FALSE), 'kg'), $this->reference));

	}

	/** Un produit que le document ne reçoit pas, ou désactivé, ne se montre pas, même quand son unité l'écarterait aussi. */
	public function testNotReceivedStaysAbsent(): void {

		$eProductBunch = $this->createReferenced('Radis du décor', 'bunch', 'A');
		$eProductService = $this->createReferenced('Atelier du décor', 'bunch', 'B');
		$eProductInactive = $this->createReferenced('Navet du décor', 'bunch', 'C');

		\product\Product::model()->update($eProductService, ['profile' => \product\Product::SERVICE]);
		\product\Product::model()->update($eProductInactive, ['status' => \product\Product::INACTIVE]);

		$this->assertEquals([
			['title', NULL],
			['disabled', $eProductBunch['id']],
			['link', NULL],
		], $this->search($this->getLineByUnit($this->createDocument(settled: FALSE), 'kg'), $this->reference));

	}

	public function testNothingSearched(): void {

		$eProductKg = $this->createReferenced('Abricot du décor', 'kg', 'A');
		$eProductBunch = $this->createReferenced('Radis du décor', 'bunch', 'B');

		$eLine = $this->getLineByUnit($this->createDocument(settled: FALSE), 'one');

		// `%` ne cherche rien : la recherche de la gamme retire le signe et rend tous les produits
		foreach(['', ' ', '%'] as $query) {

			$results = $this->search($eLine, $query);

			$this->assertTrue(in_array(['value', $eProductBunch['id']], $results, TRUE), '« '.$query.' » : la gamme est proposée');
			$this->assertFalse(in_array('title', array_column($results, 0), TRUE), '« '.$query.' » : aucun intertitre');
			$this->assertFalse(in_array($eProductKg['id'], array_column($results, 1), TRUE), '« '.$query.' » : aucun produit écarté');

		}

	}

	/** Une commande reçoit un produit dans n'importe quelle unité : la même ligne le propose. */
	public function testOrderProposesEveryUnit(): void {

		$eProductKg = $this->createReferenced('Abricot du décor', 'kg', 'A');

		$eDocument = $this->createDocument(settled: FALSE);
		$eLine = $this->getLineByUnit($eDocument, 'one');

		$this->assertEquals(['title', 'disabled', 'link'], array_column($this->search($eLine, $this->reference), 0), 'écarté sur un ticket');

		$this->assertEquals(1, Document::model()->update($eDocument, ['type' => Document::ORDER]));

		$this->assertEquals([
			['value', $eProductKg['id']],
			['link', NULL],
		], $this->search($eLine, $this->reference), 'proposé sur une commande');

	}

	/** Les frais de livraison d'une facture, que la recherche ajoute à part, suivent la même règle. */
	public function testShippingOfAnInvoice(): void {

		$eProductShipping = \product\Product::model()
			->select(\product\Product::getSelection())
			->whereStructure($this->eStructure)
			->whereProfile(\product\Product::SHIPPING)
			->get();

		$this->assertDecorPresent($eProductShipping->notEmpty(), 'la structure de décor a son produit des frais de livraison');
		$this->assertTrue($eProductShipping['unit']->empty(), 'les frais de livraison n\'ont pas d\'unité');

		$eDocument = $this->createTyped(Document::INVOICE, 'F-'.$this->reference, '2026-10-01');

		$this->assertTrue(in_array(['value', $eProductShipping['id']], $this->search($this->getLineByUnit($eDocument, 'one'), $eProductShipping['name']), TRUE), 'proposés sur une ligne à la pièce');
		$this->assertTrue(in_array(['disabled', $eProductShipping['id']], $this->search($this->getLineByUnit($eDocument, 'kg'), $eProductShipping['name']), TRUE), 'montrés sans pouvoir être choisis sur une ligne au kilo');

	}

	/** Le type et le produit de chaque rang que rend la page `line:query`, dans l'ordre de l'écran. */
	private function search(Line $eLine, string $query): array {

		$thrown = $this->replayPage('external/line', 'query', 'POST', $this->getAdmin(), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eLine['id'],
			'query' => $query,
		], rethrow: TRUE);

		$this->assertEquals(\ViewAction::class, get_class($thrown), $this->describeThrown($thrown));

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		$template = new \AjaxTemplate();
		$view = $this->getView('external/line', 'query');
		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		return array_map(fn(array $result) => [
			$result['type'] ?? 'value',
			$result['value'] ?? NULL
		], $template->getOutput()['results']);

	}

	private function createReferenced(string $name, ?string $unit, string $suffix): \product\Product {

		$eProduct = $this->createProduct($name, $unit);

		$this->assertEquals(1, \product\Product::model()->update($eProduct, ['reference' => $this->reference.$suffix]));

		return $eProduct;

	}

	private function getLineByUnit(Document $eDocument, string $fqn): Line {

		$cLine = LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['unit']->notEmpty() and $eLine['unit']['fqn'] === $fqn);

		$this->assertTrue($cLine->notEmpty(), 'une ligne du décor en '.$fqn);

		$eLine = $cLine->first();
		$eLine['document'] = $this->getDocument($eDocument);

		return $eLine;

	}

}
?>
