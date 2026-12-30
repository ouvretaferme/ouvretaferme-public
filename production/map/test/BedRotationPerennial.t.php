<?php
namespace map;

/**
 * Les retours de famille d'une planche (`BedLib::getFamilyReturns()`), que lit l'onglet Rotations, ne comparent jamais une
 * pérenne à elle-même. Chacune de ses saisons est une série à part, reliée aux autres par la première (`perennialFirst`) :
 * restée en place d'une saison à l'autre ou revenue après une saison d'absence, elle n'alerte pas, et une autre série de
 * sa famille qui la précède ou la suit alerte. Parmi les saisons où une culture arrive sur la planche
 * (`BedLib::getArrivals()`) figurent celle d'une culture posée à côté de la pérenne, celle où la pérenne revient après une
 * saison d'absence et celle d'une annuelle qui en remplace une autre.
 *
 * Les séries sont posées en mémoire, sans base. Le délai à la pose d'une série, un autre calcul, est éprouvé par
 * `ZoneRotation`, les espèces exclues et l'année d'implantation par `RotationExclude`.
 *
 * Lancement : dev/test package=map file=BedRotationPerennial
 */
class BedRotationPerennialTest extends \Test {

	const int SEASON = 2026;
	const int YEARS = 4;

	const int FAMILY = 501;
	const int FAMILY_OTHER = 502;

	const int PLANT = 601;

	const int RHUBARB = 9001;
	const int RHUBARB_OTHER = 9101;

	private int $seriesId = 1000;

	/** Une saison de la pérenne dont la première saison porte l'identifiant donné. */
	private function getPerennial(int $first, int $season, int $family = self::FAMILY): \series\Place {

		return $this->getPlace(new \series\Series([
			'id' => ++$this->seriesId,
			'cycle' => \series\Series::PERENNIAL,
			'perennialFirst' => new \series\Series(['id' => $first]),
		]), $season, $family);

	}

	private function getAnnual(int $season, int $family = self::FAMILY): \series\Place {

		return $this->getPlace(new \series\Series([
			'id' => ++$this->seriesId,
			'cycle' => \series\Series::ANNUAL,
			'perennialFirst' => new \series\Series(),
		]), $season, $family);

	}

	private function getPlace(\series\Series $eSeries, int $season, int $family): \series\Place {

		$eSeries['cCultivation'] = new \Collection([
			new \series\Cultivation([
				'season' => $season,
				'startWeek' => NULL,
				'plant' => new \plant\Plant(['id' => self::PLANT, 'family' => new \reference\PlantFamily(['id' => $family])]),
			])
		]);

		return new \series\Place(['series' => $eSeries]);

	}

	/** @return array<int, int> année => écart le plus court */
	private function getGaps(\series\Place ...$places): array {

		$returns = BedLib::getFamilyReturns(new \Collection($places), self::SEASON, self::YEARS, []);

		return array_map(fn(array $return) => $return['gap'], $returns);

	}

	public function testPerennialIsNotAReturnOfItself(): void {

		$this->assertEquals([], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 1),
			$this->getPerennial(self::RHUBARB, self::SEASON),
		), 'une pérenne restée en place deux saisons n\'alerte pas contre elle-même');

		$this->assertEquals([], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 3),
			$this->getPerennial(self::RHUBARB, self::SEASON - 2),
			$this->getPerennial(self::RHUBARB, self::SEASON - 1),
			$this->getPerennial(self::RHUBARB, self::SEASON),
		), 'ni sur quatre saisons');

		$this->assertEquals([], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 2),
			$this->getPerennial(self::RHUBARB, self::SEASON),
		), 'ni quand elle revient après une saison sans elle');

	}

	public function testPerennialFollowedBySameFamily(): void {

		$this->assertEquals([self::SEASON => 1], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 2),
			$this->getPerennial(self::RHUBARB, self::SEASON - 1),
			$this->getAnnual(self::SEASON),
		), 'une annuelle de la famille après la pérenne alerte à un an');

		$this->assertEquals([self::SEASON => 1], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 1),
			$this->getPerennial(self::RHUBARB_OTHER, self::SEASON),
		), 'une autre pérenne de la famille alerte, même plantée l\'année qui suit la dernière saison de la première');

	}

	public function testPerennialPrecededBySameFamily(): void {

		$this->assertEquals([self::SEASON - 1 => 1], $this->getGaps(
			$this->getAnnual(self::SEASON - 2),
			$this->getPerennial(self::RHUBARB, self::SEASON - 1),
			$this->getPerennial(self::RHUBARB, self::SEASON),
		), 'la pérenne qui arrive après une annuelle de sa famille alerte la saison où elle arrive, pas les suivantes');

	}

	public function testAnnualBesidePerennialInPlace(): void {

		$this->assertEquals([self::SEASON => 1], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 1),
			$this->getPerennial(self::RHUBARB, self::SEASON),
			$this->getAnnual(self::SEASON),
		), 'une annuelle de la famille posée à côté de la pérenne restée en place alerte');

	}

	public function testArrivalsBesideAndAfterAPerennial(): void {

		$this->assertEquals([self::SEASON - 2, self::SEASON], BedLib::getArrivals([
			self::SEASON - 2 => [self::RHUBARB => TRUE],
			self::SEASON - 1 => [self::RHUBARB => TRUE],
			self::SEASON => [self::RHUBARB => TRUE, self::RHUBARB_OTHER => TRUE],
		]), 'une autre culture posée à côté d\'elle arrive à sa saison');

		$this->assertEquals([self::SEASON - 2, self::SEASON], BedLib::getArrivals([
			self::SEASON - 2 => [self::RHUBARB => TRUE],
			self::SEASON => [self::RHUBARB => TRUE],
		]), 'une saison sans elle la fait arriver de nouveau');

	}

	public function testArrivalOfAnAnnualReplacingAnother(): void {

		$this->assertEquals([self::SEASON - 1, self::SEASON], BedLib::getArrivals([
			self::SEASON - 1 => [1001 => TRUE],
			self::SEASON => [1002 => TRUE],
		]), 'deux annuelles sur deux saisons arrivent deux fois');

	}

	public function testOtherFamilyIsNotAReturn(): void {

		$this->assertEquals([], $this->getGaps(
			$this->getPerennial(self::RHUBARB, self::SEASON - 1, self::FAMILY_OTHER),
			$this->getAnnual(self::SEASON),
		), 'une famille différente n\'alerte pas');

	}

}
?>
