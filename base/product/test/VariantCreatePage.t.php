<?php
namespace product;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * « Ajouter une variante », joué par ses pages : ce qui est saisi est ce qui est enregistré, et un formulaire périmé
 * ou forgé est refusé sans rien écrire.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=product file=VariantCreatePage
 */
class VariantCreatePageTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	private function replay(string $name, string $method, array $input, string $email = self::EMAIL_ADMIN): \Throwable {
		return $this->replayPage('product/product', $name, $method, \user\UserLib::getByEmail($email), $input);
	}

	/**
	 * Ce que le navigateur posterait du formulaire ouvert sur « Ajouter une variante », sans rien y toucher : les champs
	 * rendus avec leur valeur, sans ceux d'un onglet désactivé.
	 */
	private function openForm(Product $eProduct): array {

		$thrown = $this->replay('create', 'GET', ['structure' => (string)$this->eStructure['id'], 'variantOf' => (string)$eProduct['id']]);

		$this->assertEquals(\ViewAction::class, get_class($thrown), 'le formulaire s\'ouvre : '.$this->describeThrown($thrown));

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.new ProductUi()->create($this->getElementReplayed())->body, LIBXML_NOERROR);

		$fields = [];

		foreach(new \DOMXPath($document)->query('//*[self::input or self::select or self::textarea][@name][not(ancestor::fieldset[@disabled])]') as $node) {

			if($node->nodeName === 'select') {

				$value = '';

				foreach($node->getElementsByTagName('option') as $option) {
					if($option->hasAttribute('selected')) {
						$value = $option->getAttribute('value');
					}
				}

			} else if($node->nodeName === 'textarea') {
				$value = $node->textContent;
			} else if(in_array($node->getAttribute('type'), ['radio', 'checkbox']) and $node->hasAttribute('checked') === FALSE) {
				continue;
			} else {
				$value = $node->getAttribute('value');
			}

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value);

		}

		parse_str(implode('&', $fields), $input);

		// L'éditeur de texte poste son contenu par script, vide ici
		return $input + ['description' => ''];

	}

	/** Le refus est exactement celui-ci, et la structure garde les mêmes produits, à la valeur près. */
	private function assertRefused(array $fails, array $before, \Throwable $thrown, string $case): void {

		$this->assertEquals($fails, ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), $case.' : refus');
		$this->assertEquals([], $this->getChanges($before), $case.' : rien n\'est écrit');

	}

	/** Tous les produits de F1 tels que la base les porte, par identifiant. */
	private function getRows(): array {

		$rows = [];

		foreach(Product::model()->select(Product::model()->getProperties())->whereStructure($this->eStructure)->sort(['id' => SORT_ASC])->getCollection() as $eProduct) {

			foreach(Product::model()->getProperties() as $property) {

				$value = $eProduct[$property];

				if($value instanceof \Element) {
					$value = $value->empty() ? NULL : $value['id'];
				} else if($value instanceof \Set) {
					$value = $value->get();
				}

				$rows[$eProduct['id']][$property] = $value;

			}

		}

		return $rows;

	}

	/** Ce qui a changé en base depuis `$before`, ligne par ligne et champ par champ. */
	private function getChanges(array $before): array {

		$after = $this->getRows();
		$changes = [];

		foreach($before + $after as $id => $row) {

			if(isset($before[$id]) === FALSE) {
				$changes[$id] = 'née : '.$row['name'];
			} else if(isset($after[$id]) === FALSE) {
				$changes[$id] = 'effacée : '.$row['name'];
			} else {

				foreach($row as $property => $value) {
					if($value !== $after[$id][$property]) {
						$changes[$id][$property] = $after[$id][$property];
					}
				}

			}

		}

		return $changes;

	}

	private function getRow(Product $eProduct): array {
		return $this->getRows()[$eProduct['id']] ?? [];
	}

	/** Les lignes nées depuis `$before`, têtes de famille et produits à part. */
	private function getBorn(array $before): array {

		$rows = array_values(array_diff_key($this->getRows(), $before));

		return [
			array_values(array_filter($rows, fn(array $row) => $row['variantOf'] === NULL)),
			array_values(array_filter($rows, fn(array $row) => $row['variantOf'] !== NULL)),
		];

	}

	private function extract(array $row, array $properties): array {

		$extract = [];

		foreach($properties as $property) {
			$extract[$property] = array_key_exists($property, $row) ? $row[$property] : 'aucune ligne';
		}

		return $extract;

	}

	private function getAttachInput(Product $eProduct, int|string $attached): array {

		// Les champs de l'onglet « Nouveau produit », désactivé, ne partent pas
		return [
			'structure' => (string)$eProduct['structure']['id'], 'id' => (string)$eProduct['id'], 'variantOf' => (string)$eProduct['id'], 'duplicateOf' => '',
			'profile' => $eProduct['profile'], 'name' => ['family' => 'Tomates'], 'variantSource' => 'attach', 'product' => (string)$attached
		];

	}

	/** Le formulaire s'ouvre avec la promotion du produit : vidée, la variante n'est pas en promotion. */
	public function testClearedPromotionIsNotKept(): void {

		$properties = ['privatePrice' => 3.0, 'privatePriceInitial' => 4.0, 'proPrice' => 2.0, 'proPriceInitial' => 2.5];
		$typed = ['privatePrice' => '8', 'privatePriceDiscount' => '', 'proPrice' => '7', 'proPriceDiscount' => ''];
		$expected = ['privatePrice' => 8.0, 'privatePriceInitial' => NULL, 'proPrice' => 7.0, 'proPriceInitial' => NULL];

		$eProduct = $this->createProduct('Tomate', $properties);

		$form = $this->openForm($eProduct);
		$this->assertEquals([4.0, 3.0], [(float)$form['privatePrice'], (float)$form['privatePriceDiscount']], 'le formulaire propose le prix et le prix remisé du produit');

		$before = $this->getRows();
		$this->replay('doCreateFirstVariant', 'POST', array_replace($form, $typed, ['name' => ['family' => 'Tomates', 'new' => 'Cerise']]));
		$row = $this->getBorn($before)[1][0] ?? [];
		$this->assertEquals($expected, $this->extract($row, array_keys($expected)), 'produit seul : aucun prix barré');

		$eProductPrincipal = VariantLib::enable($this->createProduct('Tomate', $properties), Product::VARIANT, 'Tomates');

		$before = $this->getRows();
		$this->replay('doCreate', 'POST', array_replace($this->openForm($eProductPrincipal), $typed, ['name' => 'Cerise']));
		$row = $this->getBorn($before)[1][0] ?? [];
		$this->assertEquals($expected, $this->extract($row, array_keys($expected)), 'famille : aucun prix barré');

	}

	/** Au même prix et à la même unité, le produit et la variante n'ont pas forcément le même colis. */
	public function testSamePriceKeepsThePackagingTyped(): void {

		$eProduct = $this->createProduct('Tomate', ['proPackaging' => 10.0]);
		$before = $this->getRows();

		$thrown = $this->replay('doCreateFirstVariant', 'POST', array_replace($this->openForm($eProduct), [
			'name' => ['family' => 'Tomates', 'new' => 'Tomate petit colis'],
			'proPackaging' => '5',
		]));
		$this->assertEquals(\RedirectAction::class, get_class($thrown), $this->describeThrown($thrown));

		$this->assertEquals(
			['privatePrice' => 3.0, 'proPrice' => 2.0, 'proPackaging' => 5.0],
			$this->extract($this->getBorn($before)[1][0] ?? [], ['privatePrice', 'proPrice', 'proPackaging']),
			'le colis saisi est celui de la variante'
		);
		$this->assertEquals(10.0, $this->getRow($eProduct)['proPackaging'], 'celui du produit ne bouge pas');

	}

	/** La famille est dissoute pendant que le formulaire est ouvert : un refus, pas une erreur. */
	public function testFamilyDissolvedWhileTheFormWasOpen(): void {

		$eProductPrincipal = VariantLib::enable($this->createProduct('Poivron'), Product::VARIANT, 'Poivrons');
		$form = array_replace($this->openForm($eProductPrincipal), ['name' => 'Corne', 'privatePrice' => '6']);

		$fw = new \FailWatch();
		VariantLib::disable(ProductLib::getById($eProductPrincipal['id']));
		$this->assertTrue($fw->ok(), 'la famille se dissout : '.json_encode($fw->get()));

		$this->assertRefused(['Product::variantOf.check'], $this->getRows(), $this->replay('doCreate', 'POST', $form), 'famille dissoute');

	}

	/** Le produit a pris ses variantes dans un autre onglet : l'envoi dit pourquoi il est refusé, et le panneau aussi. */
	public function testProductGotItsVariantsWhileTheFormWasOpen(): void {

		$eProduct = $this->createProduct('Courgette');
		$form = array_replace($this->openForm($eProduct), ['name' => ['family' => 'Courgettes', 'new' => 'Ronde']]);

		$this->assertTrue(VariantLib::enable(ProductLib::getById($eProduct['id']), Product::VARIANT, 'Courgettes')->notEmpty(), 'le produit prend ses variantes');

		$before = $this->getRows();

		$this->assertRefused(['Product::enableVariants'], $before, $this->replay('doCreateFirstVariant', 'POST', $form), 'produit devenu variante');
		$this->assertRefused(['Product::enableVariants'], $before, $this->replay('create', 'GET', ['structure' => (string)$this->eStructure['id'], 'variantOf' => (string)$eProduct['id']]), 'panneau du produit devenu variante');

	}

	/** Le produit désigné comme sa propre variante, que la recherche du formulaire ne propose pas. */
	public function testProductIsNotAttachedToItself(): void {

		$eProduct = $this->createProduct('Tomate');

		$this->assertRefused(['Product::attachFirst.product'], $this->getRows(), $this->replay('doCreateFirstVariant', 'POST', $this->getAttachInput($eProduct, $eProduct['id'])), 'le produit lui-même');

	}

}
