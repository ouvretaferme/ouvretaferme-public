<?php
namespace shop;

/**
 * La corbeille du résumé du panier retire son produit et garde les autres, que le client prépare une nouvelle commande
 * ou modifie une commande déjà passée.
 *
 * Le vrai `basket.js` est joué sous node, avec un stockage local et une page réduits à ce qu'il lit : le test juge le
 * panier gardé dans le navigateur et la requête qui part vers le résumé.
 *
 * Lancement : dev/test package=shop file=BasketDelete
 */
class BasketDeleteTest extends \Test {

	private const int DATE = 12;

	public function testDeleteKeepsTheOthersOfAnOrderBeingUpdated(): void {

		$result = $this->delete('vente-51');

		$this->assertEquals(['101', '103'], $result['products'] ?? NULL, 'les deux autres produits restent au panier');
		$this->assertEquals('vente-51', $result['saleReference'] ?? NULL, 'le panier modifie toujours la même commande');
		$this->assertEquals(['101', '103'], $result['sent'] ?? NULL, 'le résumé est demandé avec les deux produits restants');
		$this->assertEquals('/boutique/12/:getBasket?reference=vente-51', $result['url'] ?? NULL, 'le résumé est demandé pour la commande modifiée');

	}

	public function testDeleteKeepsTheOthersOfANewOrder(): void {

		$result = $this->delete(NULL);

		$this->assertEquals(['101', '103'], $result['products'] ?? NULL, 'les deux autres produits restent au panier');
		$this->assertTrue(array_key_exists('saleReference', $result) and $result['saleReference'] === NULL, 'le panier ne modifie aucune commande');
		$this->assertEquals(['101', '103'], $result['sent'] ?? NULL, 'le résumé est demandé avec les deux produits restants');
		$this->assertEquals('/boutique/12/:getBasket', $result['url'] ?? NULL, 'le résumé est demandé sans commande à modifier');

	}

	/** Le panier de trois produits après la corbeille du deuxième, et la requête partie vers le résumé. */
	private function delete(?string $saleReference): array {

		$file = \Package::getPath('shop').'/static/js/basket.js';

		return $this->evalNode('
			const stored = {};
			const query = {};

			globalThis.document = { delegateEventListener: () => {}, body: { dataset: { template: "shop" } } };
			globalThis.location = { pathname: "/boutique/12/panier", search: "" };
			globalThis.window = { location: globalThis.location };
			globalThis.localStorage = {
				getItem: key => stored[key] ?? null,
				setItem: (key, value) => { stored[key] = String(value); },
				removeItem: key => { delete stored[key]; },
				key: index => Object.keys(stored)[index] ?? null,
				get length() { return Object.keys(stored).length; }
			};
			globalThis.Ajax = { Query: class {
				url(url) { query.url = url; return this; }
				body(body) { query.body = body; return this; }
				fetch() { return new Promise(() => {}); }
			} };

			const BasketManage = new Function('.json_encode(file_get_contents($file)).' + "\nreturn BasketManage;")();

			BasketManage.setBasket('.self::DATE.', BasketManage.newBasket('.json_encode($saleReference).', {
				101: { number: 1 },
				102: { number: 2 },
				103: { number: 3 }
			}));

			BasketManage.deleteProduct('.self::DATE.', 102);

			const basket = JSON.parse(stored[BasketManage.key('.self::DATE.')]);

			process.stdout.write(JSON.stringify({
				products: Object.keys(basket.products),
				saleReference: basket.saleReference,
				sent: Object.keys(query.body.products),
				url: query.url
			}));
		') ?? [];

	}

}
?>
