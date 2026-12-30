<?php
namespace quotation;

/**
 * Une ferme qui prévoit un prix sur plusieurs espèces rattachées à la même espèce de référence entre dans un arrêté
 * avec leur moyenne, quel que soit l'ordre où ses prévisions se lisent (`ReferenceLib::averageForecasts()`).
 *
 * Les prévisions sont données à la méthode sans passer par la base : `buildForecasts()` lit celles des fermes
 * installées, chacune dans sa base, et aucune ferme du décor n'en est une. La lecture n'est donc pas jouée ici.
 *
 * Lancement : dev/test package=quotation file=ForecastAverage
 */
class ForecastAverageTest extends \Test {

	/** L'espèce de référence, et deux espèces que la ferme y a rattachées */
	const REFERENCE = 10;
	const PLANT = 11;
	const PLANT_OTHER = 12;

	const QUOTATION = 100;

	/** Au-delà de `RealStructureSentinel::FICTITIOUS_FROM` : aucune ferme ne porte ces identifiants */
	const STRUCTURE = 999751;
	const STRUCTURE_OTHER = 999752;

	/** L'espèce du catalogue et une espèce rattachée : « Échalote » et « Échalion » */
	public function testReferenceAndAttachedPlant(): void {

		$this->assertForecasts(
			[self::STRUCTURE.'|100|private' => 5.0, self::STRUCTURE.'|100|pro' => 3.0],
			[
				$this->getForecast(self::STRUCTURE, self::REFERENCE, NULL, 4.0, 2.0),
				$this->getForecast(self::STRUCTURE, self::PLANT, self::REFERENCE, 6.0, 4.0),
			],
			'une espèce du catalogue et une espèce rattachée',
		);

	}

	/** Deux espèces rattachées, sans celle du catalogue : « Radicchio » et « Pain de sucre » */
	public function testTwoAttachedPlants(): void {

		$this->assertForecasts(
			[self::STRUCTURE.'|100|private' => 5.0, self::STRUCTURE.'|100|pro' => 3.0],
			[
				$this->getForecast(self::STRUCTURE, self::PLANT, self::REFERENCE, 4.0, 2.0),
				$this->getForecast(self::STRUCTURE, self::PLANT_OTHER, self::REFERENCE, 6.0, 4.0),
			],
			'deux espèces rattachées',
		);

	}

	/** Un prix absent ou hors bornes n'entre pas dans la moyenne : l'autre prix reste tel quel */
	public function testUnusablePriceStaysOut(): void {

		foreach([NULL, QuotationSetting::MIN_PRICE / 2, QuotationSetting::MAX_PRICE + 1] as $unusable) {

			$this->assertForecasts(
				[self::STRUCTURE.'|100|private' => 4.0, self::STRUCTURE.'|100|pro' => 3.0],
				[
					$this->getForecast(self::STRUCTURE, self::PLANT, self::REFERENCE, 4.0, 2.0),
					$this->getForecast(self::STRUCTURE, self::PLANT_OTHER, self::REFERENCE, $unusable, 4.0),
				],
				'un prix aux particuliers à '.var_export($unusable, TRUE),
			);

		}

	}

	/** Une ferme à une seule espèce garde son prix, à côté d'une ferme qui en a deux */
	public function testSinglePlantKeepsItsPrice(): void {

		$this->assertForecasts(
			[self::STRUCTURE.'|100|private' => 5.0, self::STRUCTURE.'|100|pro' => 3.0, self::STRUCTURE_OTHER.'|100|private' => 9.0, self::STRUCTURE_OTHER.'|100|pro' => 7.0],
			[
				$this->getForecast(self::STRUCTURE, self::PLANT, self::REFERENCE, 4.0, 2.0),
				$this->getForecast(self::STRUCTURE_OTHER, self::PLANT, self::REFERENCE, 9.0, 7.0),
				$this->getForecast(self::STRUCTURE, self::PLANT_OTHER, self::REFERENCE, 6.0, 4.0),
			],
			'deux fermes',
		);

	}

	/** Le prix à la botte d'une espèce ne se mêle pas au prix au kilo d'une autre */
	public function testUnitsStayApart(): void {

		$this->assertForecasts(
			[self::STRUCTURE.'|100|private' => 4.0, self::STRUCTURE.'|100|pro' => 2.0],
			[
				$this->getForecast(self::STRUCTURE, self::PLANT, self::REFERENCE, 4.0, 2.0),
				$this->getForecast(self::STRUCTURE, self::PLANT_OTHER, self::REFERENCE, 6.0, 4.0, \plant\Forecast::BUNCH),
			],
			'deux unités',
		);

	}

	/** Le même résultat est attendu dans les deux ordres de lecture */
	private function assertForecasts(array $expected, array $forecasts, string $case): void {

		foreach(['dans l\'ordre' => $forecasts, 'à l\'envers' => array_reverse($forecasts)] as $order => $list) {

			$actual = new \ReflectionMethod(ReferenceLib::class, 'averageForecasts')->invoke(NULL, new \Collection($list), [
				self::REFERENCE => ['weight' => [self::QUOTATION]],
			]);

			ksort($actual);

			$this->assertEquals($expected, $actual, $case.', prévisions lues '.$order);

		}

	}

	private function getForecast(int $structureId, int $plantId, ?int $referenceId, ?float $privatePrice, ?float $proPrice, string $unit = \plant\Forecast::KG): \plant\Forecast {

		return new \plant\Forecast([
			'structure' => new \structure\Structure(['id' => $structureId]),
			'plant' => new \plant\Plant([
				'id' => $plantId,
				'reference' => ($referenceId === NULL) ? new \reference\Plant() : new \reference\Plant(['id' => $referenceId]),
			]),
			'unit' => $unit,
			'privatePrice' => $privatePrice,
			'proPrice' => $proPrice,
		]);

	}

}
?>
