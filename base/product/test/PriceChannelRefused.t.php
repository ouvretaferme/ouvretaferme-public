<?php
namespace product;

/**
 * Un canal de vente refusé (`private`, `pro`) fait abandonner son prix, que rien ne pose alors sur le produit. Ce qui se
 * compare à ce prix, son barème et son prix d'avant remise, s'abandonne avec lui : le seul refus est celui du canal, sans
 * avertissement PHP. L'écran ne poste jamais cette valeur, un envoi écrit à la main le peut.
 *
 * Lancement : dev/test package=product file=PriceChannelRefused
 */
class PriceChannelRefusedTest extends \Test {

	const CHANNELS = [
		'private' => ['privatePrice', 'privatePriceSteps', 'privatePriceInitial'],
		'pro' => ['proPrice', 'proPriceSteps', 'proPriceInitial'],
	];

	public function testARefusedChannelIsTheOnlyRefusal(): void {

		foreach(self::CHANNELS as $channel => $properties) {

			$this->assertEquals([['Product::'.$channel.'.check'], []], $this->build($channel, $properties, 'zz'), $channel.' : le canal se refuse seul');

		}

	}

	/** Témoin : avec un canal admis, le barème et le prix d'avant remise se jugent. */
	public function testAnAcceptedChannelIsCompared(): void {

		foreach(self::CHANNELS as $channel => $properties) {

			[$fails, $warnings] = $this->build($channel, $properties, '1');

			$this->assertEquals(['Product::'.$properties[1].'.consistency', 'Product::'.$properties[2].'.discount'], $fails, $channel.' : un palier plus cher et un prix d\'avant remise plus bas se refusent');
			$this->assertEquals([], $warnings);

		}

	}

	/** @return array{0: string[], 1: string[]} Les refus, puis les avertissements PHP */
	private function build(string $channel, array $properties, string $value): array {

		[$price, $steps, $initial] = $properties;

		$eProduct = new Product([
			'structure' => \structure\StructureLib::getById(\structure\FixtureLib::F1),
			'profile' => Product::OTHER,
			'variantOf' => new Product(),
			'vat' => 2,
		]);

		$warnings = [];
		set_error_handler(function(int $number, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		$fw = new \FailWatch();

		try {
			$eProduct->build([$channel, $price, $steps, $initial], [
				$channel => $value,
				$price => '3',
				$steps => [['from' => '5', 'price' => '4']],
				$initial => '2',
			], new \PropertyList('create'));
		} finally {
			restore_error_handler();
		}

		return [array_column($fw->get(), 1), $warnings];

	}

}
?>
