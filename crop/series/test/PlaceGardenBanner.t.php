<?php
namespace series;

/**
 * Le bandeau vert d'une parcelle, dans le Plan du panneau d'une intervention, colle sous les onglets, dont zone.js mesure la
 * hauteur. Un geste rend le Plan seul, sans les onglets qui portent la première mesure : le Plan qui a des bandeaux redemande
 * donc la mesure à son rendu. Le Plan sur l'axe continu, celui de la page et du panneau d'une série, n'a ni bandeau ni mesure.
 *
 * Décor : le plan de `SeriesFixtureTest`, posé dans la transaction de la méthode. La mesure elle-même est éprouvée par
 * `SoilViews` (package map).
 *
 * Lancement : dev/test package=series file=PlaceGardenBanner
 */
class PlaceGardenBannerTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new PlaceModel();
	}

	public function tearDown(): void {

		PlaceUi::setContinuous(FALSE);

		parent::tearDown();

	}

	public function testThePlanWithBannersMeasuresTheTabs(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eZone = $this->createZone();
		$this->createBed($this->createPlot($eZone));

		$plan = $this->render($eZone, FALSE);

		$this->assertTrue(str_contains($plan, 'class="place-zone-bar"'), 'le Plan d\'une intervention rend le bandeau de la parcelle');
		$this->assertEquals('MapZone.measureSoilViews()', $this->getRenderCall($plan), 'le Plan redemande la mesure des onglets à son rendu');

		$plan = $this->render($eZone, TRUE);

		$this->assertFalse(str_contains($plan, 'class="place-zone-bar"'), 'l\'axe continu n\'a pas de bandeau');
		$this->assertEquals(NULL, $this->getRenderCall($plan), 'ni de mesure à demander');

	}

	private function render(\map\Zone $eZone, bool $continuous): string {

		PlaceUi::setContinuous($continuous);

		$season = $this->getSeason();

		$cZone = \map\ZoneLib::getByStructure($this->eStructure, season: $season);
		\map\PlotLib::putFromZoneWithSeries($this->eStructure, $cZone, $season, [$season, $season - 1, $season + 1]);

		return new PlaceGardenUi()->getGarden($this->eStructure, $cZone->find(fn($eZoneFound) => $eZoneFound->is($eZone)), new \map\Zone(), $season);

	}

	private function getRenderCall(string $plan): ?string {

		preg_match('/<div id="zone-content-garden"[^>]*? onrender="([^"]*)"/', $plan, $matches);

		return $matches[1] ?? NULL;

	}

}
?>
