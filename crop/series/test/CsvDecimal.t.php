<?php
namespace series;

/**
 * Un nombre écrit avec une virgule dans un fichier de plan de culture garde sa valeur à l'import.
 *
 * Un tableur français écrit `0,8`, que PHP lit comme 0 : la valeur disparaissait du plan sans
 * qu'aucun message le dise, et `12,5` était tronqué à 12. Les deux formats de fichier, celui de
 * Ouvretaferme et celui de Brinjel, passent ici par leur convertisseur.
 *
 * Lancement : dev/test package=series file=CsvDecimal
 */
class CsvDecimalTest extends \Test {

	const SEASON = '2026';

	private function convertOtf(array $values): array {

		$line = $values + ['series_name' => 'Plan', 'species' => 'Carotte'];
		$import = CsvLib::convertFromOtf([array_keys($line), array_values($line)]);

		return $import[0]['series'] + $import[0]['cultivations'][0];

	}

	private function convertBrinjel(array $values): array {

		$line = $values + ['crop' => 'Carotte', 'length' => '10', 'sowing_date' => self::SEASON.'-03-10', 'in_greenhouse' => 'false', 'unit' => 'kg'];
		$import = array_values(CsvLib::convertFromBrinjel([array_keys($line), array_values($line)]));

		return $import[0]['cultivations'][0];

	}

	public function testOtfKeepsNumbersUnderOne(): void {

		foreach(['block_density', 'bed_density', 'block_spacing_rows', 'block_spacing_plants', 'bed_spacing_plants', 'yield_expected_area'] as $property) {

			$this->assertEquals(0.8, $this->convertOtf([$property => '0,8'])[$property], $property." garde 0,8");
			$this->assertEquals(0.8, $this->convertOtf([$property => '0.8'])[$property], $property." garde 0.8");
			$this->assertEquals(2.35, $this->convertOtf([$property => '2,35'])[$property], $property." garde ses deux décimales");

		}

	}

	public function testOtfKeepsVarietyParts(): void {

		$import = CsvLib::convertFromOtf([
			['series_name', 'species', 'variety_name', 'variety_part', 'variety_name', 'variety_part'],
			['Plan', 'Carotte', 'Nantaise', '33,333', 'Touchon', '66.667']
		]);

		$this->assertEquals(['Nantaise' => 33.333, 'Touchon' => 66.667], array_column($import[0]['cultivations'][0]['varieties'], 'part', 'variety'));

	}

	public function testOtfRoundsWholeNumbers(): void {

		foreach(['bed_length', 'block_area', 'bed_rows'] as $property) {

			$this->assertEquals(13, $this->convertOtf([$property => '12,5'])[$property], $property." arrondit 12,5");
			$this->assertEquals(1, $this->convertOtf([$property => '0,8'])[$property], $property." arrondit 0,8");
			$this->assertEquals(12, $this->convertOtf([$property => '12'])[$property], $property." garde un nombre entier");

		}

	}

	/**
	 * Deux lignes d'une même série passent par l'autre branche du convertisseur, celle qui
	 * rassemble les cultures par `series_id`.
	 */
	public function testOtfRoundsWholeNumbersOfAnIdentifiedSeries(): void {

		$line = $this->convertOtf(['series_id' => '7', 'bed_length' => '12,5', 'block_area' => '0,8']);

		$this->assertEquals(13, $line['bed_length'], "la longueur de la série est arrondie");
		$this->assertEquals(1, $line['block_area'], "la surface de la série est arrondie");

	}

	/**
	 * Une colonne vide, à zéro ou absente reste sans valeur : c'est ce que dit un plan qui ne
	 * renseigne ni rendement ni densité, et `NULL` arrive ainsi d'un plan copié.
	 */
	public function testNoValueStaysEmpty(): void {

		foreach(['', '0', '0,0', NULL] as $value) {
			foreach(['block_density', 'yield_expected_area', 'bed_length', 'block_area', 'block_spacing_rows', 'bed_rows'] as $property) {
				$this->assertEquals(NULL, $this->convertOtf([$property => $value])[$property], $property." reste vide pour ".var_export($value, TRUE));
			}
		}

		$this->assertEquals(NULL, $this->convertOtf([])['yield_expected_area'], "une colonne absente reste vide");
		$this->assertEquals(NULL, \main\CsvLib::formatFloat(NULL), "aucun nombre ne se lit comme un zéro");

	}

	/** Un tableur sépare les milliers par une espace, insécable ou non : le nombre ne s'arrête pas à elle. */
	public function testThousandsAreReadWhole(): void {

		foreach(['1234,5', '1 234,5', "1\u{A0}234,5", "1\u{202F}234,5", '1234.5', 1234.5] as $value) {
			$this->assertEquals(1234.5, \main\CsvLib::formatFloat($value), var_export($value, TRUE).' se lit en entier');
		}

	}

	public function testBrinjelKeepsNumbersUnderOne(): void {

		$cultivation = $this->convertBrinjel(['yield_per_bed_meter' => '0,8', 'spacing_plants' => '0,5']);

		$this->assertEquals(0.8, $cultivation['yield_expected_length'], "le rendement au mètre est gardé");
		$this->assertEquals(0.5, $cultivation['bed_spacing_plants'], "l'espacement est gardé");

		$cultivation = $this->convertBrinjel(['yield_per_bed_meter' => '0', 'spacing_plants' => '']);

		$this->assertEquals(NULL, $cultivation['yield_expected_length'], "un rendement à zéro reste vide");
		$this->assertEquals(NULL, $cultivation['bed_spacing_plants'], "un espacement vide reste vide");

	}

	/**
	 * Deux planches d'une même série ne se séparent que si leur espacement diffère vraiment.
	 */
	public function testBrinjelSeparatesSpacings(): void {

		$season = self::SEASON;
		$head = ['crop', 'length', 'spacing_plants', 'sowing_date', 'in_greenhouse', 'unit'];
		$getBed = fn(string $spacing) => ['Carotte', '10', $spacing, $season.'-03-10', 'false', 'kg'];

		$this->assertEquals(1, count(CsvLib::convertFromBrinjel([$head, $getBed('2,5'), $getBed('2.5')])), "le même espacement fait une série");
		$this->assertEquals(2, count(CsvLib::convertFromBrinjel([$head, $getBed('2,5'), $getBed('2,8')])), "deux espacements font deux séries");

	}

}
?>
