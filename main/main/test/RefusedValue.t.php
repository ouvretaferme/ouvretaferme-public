<?php
namespace main;

/**
 * Une valeur refusée rend son refus, jamais une erreur.
 *
 * `build()` ne pose pas sur l'élément une propriété refusée. Une étape d'une autre propriété qui la lit ensuite lève
 * donc sur un élément neuf : une page d'erreur au lieu du message du champ, ou un second refus sans objet. L'étape se
 * tait par `skipIfInvalid()`, ou par `isInvalid()` quand sa propre valeur doit tout de même être posée.
 *
 * Chaque cas construit un élément neuf, comme la page ou la route le fait, avec une seule valeur refusée et les
 * autres remplies. Les bornes et les adresses mal formées qui levaient de même sont éprouvées à la suite.
 *
 * Le même cas pour une aide est dans `aid\AidAmountRefusedTest`, et l'espèce de la carte dans `exploration\MapTest` : ces
 * deux paquets ne sont pas publiés.
 *
 * Décor : la ferme F3, sans comptabilité, et une livraison de boutique écrite dans la transaction, annulée.
 *
 * Lancement : dev/test package=main file=RefusedValue
 */
class RefusedValueTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \shop\Date::model();
	}

	public function testRefusedNeighbour(): void {

		// Sans comptabilité : un article ne fait pas ouvrir la base de sa structure
		$eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F3, 'type' => \structure\Structure::PRODUCER]);

		$this->assertRefused(
			new \selling\Archive(['structure' => $eStructure]),
			['from', 'to'],
			['from' => '', 'to' => '2020-12-31'],
			'Archive::from.check'
		);

		$this->assertRefused(
			new \selling\Grid(['structure' => $eStructure]),
			['price', 'priceInitial'],
			['price' => '-1', 'priceInitial' => '5'],
			'Grid::price.check'
		);

		$this->assertRefused(
			new \selling\Sale(['structure' => $eStructure, 'profile' => \selling\Sale::SALE]),
			['customer', 'shopDate'],
			['customer' => '', 'shopDate' => (string)$this->createShopDate($eStructure)['id']],
			'Sale::customer.required'
		);

		$this->assertRefused(
			new \selling\Item(['structure' => $eStructure, 'sale' => new \selling\Sale(['id' => 1, 'hasVat' => TRUE, 'taxes' => \selling\Sale::EXCLUDING, 'structure' => $eStructure]), 'deliveredAt' => \Clock::date()]),
			['vatRate', 'accountNumber'],
			['vatRate' => 'x', 'accountNumber' => '4110000'],
			'Item::vatRate.check'
		);

		foreach(['pro', 'private'] as $channel) {

			$this->assertRefused(
				new \product\Product(['structure' => $eStructure, 'profile' => \product\Product::COMPOSITION]),
				['pro', 'private', 'proOrPrivate', 'proPrice', 'privatePrice', 'proPriceDiscount', 'privatePriceDiscount'],
				['pro' => '1', 'private' => '1', 'proPrice' => '4', 'privatePrice' => '5', 'proPriceDiscount' => '3', 'privatePriceDiscount' => '4', $channel => 'oui'],
				'Product::'.$channel.'.check'
			);

		}

		$this->assertRefused(
			new \plant\Forecast(['structure' => $eStructure]),
			['privatePart', 'proPart'],
			['privatePart' => '150', 'proPart' => '50'],
			'Forecast::privatePart.check'
		);

		$this->assertRefused(
			new \work\Tool(['structure' => $eStructure]),
			['action', 'routineName'],
			['action' => 'x', 'routineName' => 'fertilizer'],
			'Tool::action.check'
		);

		$this->assertRefused(
			new \work\Tool(['structure' => $eStructure, 'action' => new \work\Action(['id' => 1, 'fqn' => 'recette'])]),
			['routineName', 'routineValue'],
			['routineName' => 'inconnue', 'routineValue' => ['major' => []]],
			'Tool::routineName.routine'
		);

		$this->assertRefused(
			new \hr\Absence(['structure' => $eStructure, 'unit' => \hr\Absence::DAY, 'user' => new \user\User()]),
			['from', 'to'],
			['from' => ['date' => ''], 'to' => ['date' => '2026-12-24']],
			'Absence::from.check'
		);

		$this->assertRefused(
			new \hr\Absence(['structure' => $eStructure, 'unit' => \hr\Absence::HOUR, 'user' => new \user\User()]),
			['from', 'to'],
			['from' => ['date' => ['2026-12-24'], 'time' => '08:00'], 'to' => ['time' => '12:00']],
			'Absence::from.check', 'Absence::to.check'
		);

	}

	/**
	 * Un filtre accentué ne trouve rien : la colonne est en ASCII, et MySQL lève quand on l'y compare. L'adresse d'une
	 * boutique s'éprouve dans `shop\ShopAddressTest`.
	 */
	public function testAccentedFilter(): void {

		$filters = \toolbox\CatalogLib::getFilters(new \structure\Structure(), ['plant' => 'épinard', 'product' => 'é']);

		$this->assertTrue($filters['plant']->empty(), 'une espèce');
		$this->assertTrue($filters['product']->empty(), 'un produit phytosanitaire');

	}

	/**
	 * Des bornes de recadrage mal nommées sont refusées.
	 */
	public function testCropBounds(): void {

		$media = new \media\UserVignetteLib();

		try {
			$media->crop(new \user\User(), 'zztestrecadrage0000j', ['top' => 0, 'left' => 0, 'width' => 10, 'heigth' => 10]);
			$this->assertFail('le recadrage passe');
		} catch(\NotExistsAction) {
			$this->assertPass();
		}

	}

	private function createShopDate(\structure\Structure $eStructure): \shop\Date {

		// Sans build() : la boutique n'existe pas, seule la livraison se relit
		$eDate = new \shop\Date([
			'shop' => new \shop\Shop(['id' => 1]),
			'structure' => $eStructure,
			'type' => \shop\Date::PRIVATE,
		]);

		\shop\Date::model()->insert($eDate);

		return $eDate;

	}

	private function assertRefused(\Element $e, array $properties, array $input, string ...$refusals): void {

		$fw = new \FailWatch();

		// Une propriété absente lue comme une clé n'est qu'un avertissement, qui ne ferait rougir aucun cas
		set_error_handler(fn(int $level, string $message) => throw new \ErrorException($message));

		try {
			$e->build($properties, $input);
		} catch(\Throwable $exception) {
			$this->assertFail(implode(', ', $refusals).' : '.$exception->getMessage());
			return;
		} finally {
			restore_error_handler();
		}

		$this->assertEquals($refusals, array_column($fw->get(), 1), 'le seul refus est celui du champ');

	}

}
?>
