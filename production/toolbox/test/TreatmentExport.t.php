<?php
namespace toolbox;

/**
 * La culture du registre phytosanitaire au référentiel du ministère (chantier prod, lot phyto-oepp) : une ligne par culture
 * traitée et par dénomination, la variété avant l'espèce, la surface d'une culture partagée selon la part de ses variétés
 * (décidé le 2026-12-18). Les traitements, les cultures et les tranches se montent à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=toolbox file=TreatmentExport
 */
class TreatmentExportTest extends \Test {

	const LAITUE = 1;
	const COURGE = 2;
	const VERVEINE = 3;

	// Ce que `\plant\VarietyLib::getOeppReference()` rendrait : la laitue et la courge au référentiel, la verveine hors
	// référentiel ; la variété 21 suit sa variété du référentiel, une laitue pommée.
	const OEPP = [
		'plant' => [
			self::LAITUE => 66002,
			self::COURGE => 67503,
			self::VERVEINE => NULL,
		],
		'variety' => [
			21 => 66001,
		],
	];

	private static function getTask(?int $area, array $properties = []): \series\Task {

		return new \series\Task($properties + [
			'id' => 1,
			'series' => new \series\Series(['id' => 1]),
			'cultivation' => new \series\Cultivation(),
			'plant' => new \plant\Plant(),
			'variety' => new \plant\Variety(),
			'area' => $area,
			'areaPlanned' => FALSE,
		]);

	}

	private static function getCultivation(int $id, int $plant, string $name, string $unit = \series\Cultivation::PERCENT): \series\Cultivation {

		return new \series\Cultivation([
			'id' => $id,
			'series' => new \series\Series(['id' => 1]),
			'plant' => new \plant\Plant(['id' => $plant, 'name' => $name]),
			'varietiesUnit' => $unit,
		]);

	}

	private static function getSlice(int $cultivation, int $variety, ?int $oepp, array $parts): \series\Slice {

		return new \series\Slice($parts + [
			'cultivation' => new \series\Cultivation(['id' => $cultivation]),
			'variety' => new \plant\Variety(['id' => $variety, 'oepp' => $oepp]),
			'partPercent' => NULL,
			'partArea' => NULL,
			'partLength' => NULL,
			'partPlant' => NULL,
			'partTray' => NULL,
		]);

	}

	/**
	 * Une série de laitue et de courge. La laitue porte une batavia rattachée au référentiel (pommée) et une feuille de chêne
	 * que la structure a classée (non pommée), à 60 et 40 %. La courge porte le mélange de variétés, qui suit l'espèce.
	 */
	public function testCrops(): void {

		$cultivations = [1 => [
			self::getCultivation(10, self::LAITUE, 'Laitue'),
			self::getCultivation(11, self::COURGE, 'Courge'),
		]];

		$slices = [
			10 => [self::getSlice(10, 21, NULL, ['partPercent' => 60.0]), self::getSlice(10, 22, 66002, ['partPercent' => 40.0])],
			11 => [self::getSlice(11, \plant\PlantSetting::VARIETY_MIX, NULL, ['partPercent' => 100.0])],
		];

		$crops = TreatmentLib::getCrops(self::getTask(1000), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([
			['name' => 'Laitue pommée', 'area' => 600.0],
			['name' => 'Laitue non pommée', 'area' => 400.0],
			['name' => 'Potiron', 'area' => 1000.0],
		], $crops, 'une ligne par type de laitue, selon sa part ; la courge sur toute la surface, sous la dénomination de l\'espèce');

		$crops = TreatmentLib::getCrops(self::getTask(1000, ['cultivation' => new \series\Cultivation(['id' => 11])]), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([['name' => 'Potiron', 'area' => 1000.0]], $crops, 'un traitement qui vise une culture ne sort qu\'elle');

		$crops = TreatmentLib::getCrops(self::getTask(1000, ['plant' => new \plant\Plant(['id' => self::LAITUE]), 'variety' => new \plant\Variety(['id' => 22])]), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([['name' => 'Laitue non pommée', 'area' => 1000.0]], $crops, 'un traitement qui vise une variété sort sa dénomination, sur toute la surface');

		$crops = TreatmentLib::getCrops(self::getTask(1000, ['areaPlanned' => TRUE]), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([NULL, NULL, NULL], array_column($crops, 'area'), 'une surface prévue ne se partage pas : elle ne sort pas');

	}

	/**
	 * Les parts se lisent dans l'unité de la culture, et l'arrondi au centième tombe sur la dernière ligne. Deux variétés de
	 * même dénomination font une seule ligne.
	 */
	public function testShares(): void {

		$cultivations = [1 => [self::getCultivation(10, self::LAITUE, 'Laitue', \series\Cultivation::PLANT)]];

		$slices = [10 => [
			self::getSlice(10, 21, NULL, ['partPlant' => 100]),
			self::getSlice(10, 22, 66002, ['partPlant' => 100]),
			self::getSlice(10, 23, 66002, ['partPlant' => 100]),
			self::getSlice(10, 24, 66001, ['partPlant' => 100]),
		]];

		$crops = TreatmentLib::getCrops(self::getTask(100), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([
			['name' => 'Laitue pommée', 'area' => 50.0],
			['name' => 'Laitue non pommée', 'area' => 50.0],
		], $crops, 'les plants comptés par dénomination');

		$slices = [10 => [
			self::getSlice(10, 21, 66001, ['partPlant' => 1]),
			self::getSlice(10, 22, 66002, ['partPlant' => 1]),
			self::getSlice(10, 23, 67503, ['partPlant' => 1]),
		]];

		$crops = TreatmentLib::getCrops(self::getTask(100), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([33.33, 33.33, 33.34], array_column($crops, 'area'), 'la dernière ligne reçoit l\'arrondi');
		$this->assertEquals(100.0, round(array_sum(array_column($crops, 'area')), 2), 'la somme retombe sur la surface');

		$slices = [10 => [self::getSlice(10, 21, NULL, ['partPlant' => NULL])]];

		$crops = TreatmentLib::getCrops(self::getTask(100), new \plant\Plant(), $cultivations, $slices, new \Collection(), self::OEPP);

		$this->assertEquals([['name' => 'Laitue non pommée', 'area' => 100.0]], $crops, 'des parts qui ne disent rien laissent la culture à son espèce');

	}

	/**
	 * Une espèce hors référentiel sort sous son nom. Un traitement hors série sort son espèce, et sans espèce, rien : le
	 * CSV demande alors la culture en commentaire.
	 */
	public function testOutside(): void {

		$cultivations = [1 => [self::getCultivation(12, self::VERVEINE, 'Verveine officinale')]];

		$crops = TreatmentLib::getCrops(self::getTask(80), new \plant\Plant(), $cultivations, [], new \Collection(), self::OEPP);

		$this->assertEquals([['name' => 'Verveine officinale', 'area' => 80.0]], $crops, 'hors référentiel, le nom de l\'espèce');

		$ePlant = new \plant\Plant(['id' => self::COURGE, 'name' => 'Courge']);
		$eTask = self::getTask(25, ['series' => new \series\Series(), 'plant' => $ePlant]);

		$this->assertEquals([['name' => 'Potiron', 'area' => 25.0]], TreatmentLib::getCrops($eTask, $ePlant, [], [], new \Collection(), self::OEPP), 'hors série, l\'espèce de l\'intervention');

		$eTask = self::getTask(25, ['series' => new \series\Series()]);

		$this->assertEquals([], TreatmentLib::getCrops($eTask, new \plant\Plant(), [], [], new \Collection(), self::OEPP), 'hors série et sans espèce, aucune culture');

	}

	/**
	 * Le type qu'un nom de variété désigne, pour les seules espèces dont le référentiel distingue les types.
	 */
	public function testGuessVariety(): void {

		$this->assertEquals(66001, \reference\OeppLib::guessVariety('laitue', 'Batavia blonde de Paris'));
		$this->assertEquals(66002, \reference\OeppLib::guessVariety('laitue', 'Feuille de chêne rouge'));
		$this->assertEquals(66002, \reference\OeppLib::guessVariety('laitue', 'Laitue non pommée'), '« non pommée » ne se lit pas comme « pommée »');
		$this->assertEquals(NULL, \reference\OeppLib::guessVariety('laitue', 'Batavia à couper'), 'un nom qui désigne deux types reste à l\'espèce');
		$this->assertEquals(67504, \reference\OeppLib::guessVariety('courge', 'Butternut Waltham'));
		$this->assertEquals(67503, \reference\OeppLib::guessVariety('courge', 'Potimarron Red Kuri'));
		$this->assertEquals(NULL, \reference\OeppLib::guessVariety('courge', 'Delicata'), 'une pepo que « delica » rapprocherait du potiron');
		$this->assertEquals(NULL, \reference\OeppLib::guessVariety('tomate', 'Batavia'), 'une espèce sans types');

		foreach(\reference\OeppLib::VARIETY_TYPES as $types) {
			foreach(array_keys($types) as $code) {
				$this->assertTrue(isset(\reference\OeppLib::CULTURES[$code]), 'chaque type est une culture du référentiel');
			}
		}

	}

}
?>
